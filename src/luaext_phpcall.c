/*
 * luaext — the PHP side of the boundary.
 *
 * One rule shapes this file, and it is the one the docs promise: a callback
 * that throws a RuntimeError is the host saying "the script is meant to handle
 * this", so the script may catch it; a callback that throws anything else is a
 * failure the script had no part in and must not be able to swallow. Both
 * travel as the *exception object*, never as its message text, so the host
 * catches the class it threw rather than a string that merely carries its
 * message. Matching on message text cannot tell a database outage from a
 * validation failure.
 *
 * The second rule is about unwinding. lua_error() is a longjmp: it runs no C
 * cleanup, so a frame holding a zval, an emalloc'd array or a borrowed
 * fcall_info_cache must release all of it before raising. Every function here
 * is arranged so that the raise is the last thing it does, and debug builds
 * assert it through LUAEXT_NO_RAISE_BEGIN/END.
 *
 * The third is ownership. A registered callable outlives the call that
 * registered it, so its fcall_info_cache lives in the closure's own userdata
 * and is released by that userdata's __gc. Lua decides when a closure dies;
 * borrowing the caller's fcc would be a use-after-free the first time it did.
 */

#include "luaext_phpcall.h"

#include "luaext_alloc.h"
#include "luaext_convert.h"
#include "luaext_defer.h"
#include "luaext_error.h"
#include "luaext_openlibs.h"
#include "luaext_sandbox.h"
#include "luaext_clock.h"
#include "luaext_exec.h"
#include "luaext_timers.h"

#include <lauxlib.h>
#include <lua.h>

#include <string.h>

#include <Zend/zend_attributes.h>
#include <Zend/zend_closures.h>
#include <Zend/zend_exceptions.h>
#include <Zend/zend_smart_str.h>

/*
 * Identifies the closure storage. Read before anything else in the userdata is
 * touched, so a userdata belonging to some other subsystem is left alone rather
 * than reinterpreted.
 */
#define LUAEXT_PHPCALL_MAGIC 0x4C58436Bu /* "LXCk" */

/* Stack slots any one step here needs: a function, two arguments, a result. */
#define LUAEXT_PHPCALL_SLOTS 8

/* What an unnamed callable is called in a message. */
#define LUAEXT_PHPCALL_ANONYMOUS "an anonymous host callback"

/* How long a callback must have run before its boundary samples the deadline
 * directly; see the comment at the check. One scheduler quantum, roughly. */
#define LUAEXT_PHPCALL_SAMPLE_AFTER_NS ((uint64_t)1000000)

/* -------------------------------------------------------------------------
 * Closure storage
 *
 * A full userdata rather than a light one: only a full userdata can carry a
 * __gc, and __gc is the only thing that can tell us when Lua has finished with
 * a callable the host handed over.
 * ---------------------------------------------------------------------- */

typedef struct {
	uint32_t magic;

	/*
	 * Owned. zend_fcc_dup() takes references on the bound object and closure
	 * and copies a trampoline out of EG(trampoline) if the callable resolved to
	 * one, so this survives the call that registered it and stays valid across
	 * repeated invocations.
	 */
	zend_fcall_info_cache fcc;

	/*
	 * The name the host gave this callable, for messages. Persistent rather
	 * than request-allocated for the same reason the error subsystem's message
	 * is: __gc also runs from lua_close() during the request-shutdown sweep.
	 */
	zend_string *name;
} luaext_phpcall_ud;

/*
 * What the closure's userdata holds: a box naming an entry on the sandbox's
 * ledger (luaext_owned in luaext_types.h), whose payload is the storage above.
 * The storage lives in persistent memory the sandbox owns, so a script that
 * strips the metatable's __gc cannot make it outlive the sandbox: whatever the
 * finaliser never reached is released at close.
 */
#define LUAEXT_PHPCALL_BOX_MAGIC 0x4C584362u /* "LXCb" */

/*
 * The storage behind the box at `index` (a stack index or an upvalue index), or
 * NULL for anything else. A finaliser can be handed any value under
 * debugMutate, so the type, the size, the box magic and the owning sandbox are
 * proved before the entry is followed, and the storage's own magic before it is
 * read.
 */
static luaext_phpcall_ud *luaext_phpcall_storage(lua_State *L, int index)
{
	const luaext_owned_box *box;
	luaext_phpcall_ud *slot;

	if (lua_type(L, index) != LUA_TUSERDATA || lua_rawlen(L, index) != sizeof(luaext_owned_box)) {
		return NULL;
	}

	box = (const luaext_owned_box *)lua_touserdata(L, index);

	if (box == NULL || box->magic != LUAEXT_PHPCALL_BOX_MAGIC || box->sandbox == NULL ||
		box->sandbox != LUAEXT_SB(L) || box->node == NULL) {
		return NULL;
	}

	slot = (luaext_phpcall_ud *)box->node->payload;

	if (slot == NULL || slot->magic != LUAEXT_PHPCALL_MAGIC) {
		return NULL;
	}

	return slot;
}

/*
 * The ledger's release for the storage: what it owns, then the storage.
 *
 * Releasing the fcc can drop the last reference to the bound object and
 * therefore run a PHP destructor; see the note on re-entrancy in
 * luaext_phpcall_metatable().
 */
static void luaext_phpcall_release_entry(luaext_sandbox *sandbox, void *payload, bool run_host_code)
{
	luaext_phpcall_ud *slot = (luaext_phpcall_ud *)payload;

	/* A released storage is no longer one of ours. */
	slot->magic = 0;

	if (run_host_code && ZEND_FCC_INITIALIZED(slot->fcc)) {
		/*
		 * Handed to the deferred queue, not released here: a destructor is arbitrary host
		 * code and this frame may be inside the collector (see luaext_defer.h). Drained at
		 * the next window or the outermost return. With no host code allowed, a bailout is
		 * unwinding and the references are request memory.
		 */
		luaext_defer_fcc(sandbox, &slot->fcc);
	}

	if (slot->name != NULL) {
		zend_string_release(slot->name);
		slot->name = NULL;
	}

	pefree(slot, 1);
}

/* __gc: release the entry once, whoever asks first. See luaext_finalizer_is_host_only(). */
int luaext_phpcall_release(lua_State *L)
{
	if (luaext_phpcall_storage(L, 1) != NULL) {
		luaext_owned_box *box = (luaext_owned_box *)lua_touserdata(L, 1);
		luaext_owned *node = box->node;

		box->node = NULL;
		luaext_owned_release(LUAEXT_SB(L), node, true);
	}

	return 0;
}

/*
 * Push the metatable shared by every closure storage in this state, creating it
 * on first use.
 *
 * A metatable *is* its __gc, so the registry key names one payload type: a
 * userdata carrying this metatable must be a luaext_phpcall_ud. A subsystem
 * that wants to hang a different payload off Lua's collector needs its own key,
 * because handing its userdata this __gc would silently leak whatever that
 * payload owns.
 *
 * __metatable is set for the same reason the error subsystem sets it: a script
 * that could read this table back out could replace __gc, and a script that
 * could stamp it onto a value of its own could hand the collector a pointer to
 * memory we never allocated.
 */
static void luaext_phpcall_metatable(lua_State *L)
{
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_zvalmt) == LUA_TTABLE) {
		return;
	}

	lua_pop(L, 1);
	lua_createtable(L, 0, 2);

	lua_pushcfunction(L, luaext_phpcall_release);
	lua_setfield(L, -2, "__gc");

	lua_pushboolean(L, 0);
	lua_setfield(L, -2, "__metatable");

	lua_pushvalue(L, -1);
	lua_rawsetp(L, LUA_REGISTRYINDEX, &luaext_key_zvalmt);
}

/* What to call this callable in a message. Never NULL. */
static const char *luaext_phpcall_label(const luaext_phpcall_ud *slot)
{
	if (slot == NULL || slot->name == NULL || ZSTR_LEN(slot->name) == 0) {
		return LUAEXT_PHPCALL_ANONYMOUS;
	}

	return ZSTR_VAL(slot->name);
}

/* -------------------------------------------------------------------------
 * Calling PHP from Lua
 * ---------------------------------------------------------------------- */

/*
 * Convert the callback's return value onto the Lua stack, under a protected
 * call.
 *
 * luaext_convert_push_zval() reports failure by raising, and the caller is
 * still holding the return value and the argument array when it does. Running
 * it here means that raise unwinds no further than the caller's own lua_pcall,
 * which then releases everything and re-raises deliberately.
 *
 * Arguments: 1 = the owning sandbox, 2 = the zval to convert.
 */
static int luaext_phpcall_push_result(lua_State *L)
{
	luaext_sandbox *sandbox = (luaext_sandbox *)lua_touserdata(L, 1);
	zval *result = (zval *)lua_touserdata(L, 2);

	LUAEXT_INTERNAL_ONLY(L, 2);
	lua_settop(L, 0);
	luaext_convert_push_zval_for_script(sandbox, L, result);

	return 1;
}

/* -------------------------------------------------------------------------
 * The strict argument gate
 *
 * Arguments a script hands a typed PHP callable are held to the callee's
 * declared signature under strict_types=1 semantics BEFORE the call — the
 * engine's own coercion never runs for internal-origin calls under the
 * caller's strictness, so without this gate the boundary silently juggles
 * ("42" becomes int, 1 becomes "1") depending on nothing the script or the
 * callee wrote. Two deliberate tightenings beyond the engine: surplus
 * arguments to a non-variadic callee are refused rather than parked in
 * func_get_args(), and every contract mismatch is a CATCHABLE Lua error —
 * the script's mistake, named where the script can adapt to it.
 * ---------------------------------------------------------------------- */

typedef enum {
	LUAEXT_PHPCALL_ARGS_OK,
	LUAEXT_PHPCALL_ARGS_MISMATCH,  /* message formatted; raise after cleanup */
	LUAEXT_PHPCALL_ARGS_EXCEPTION, /* defensive: exception already pending; never produced here */
	LUAEXT_PHPCALL_ARGS_NO_MEMORY, /* PHP's memory_limit cannot take the dispatch; raise after cleanup */
} luaext_phpcall_args_verdict;

/*
 * self/parent in a parameter type resolve against the DECLARING function's
 * scope: a plain class's `self` is already compile-time resolved to its name,
 * but one declared in a trait stays literal. Everything else is a no-autoload
 * lookup — an instance of a class that is not loaded cannot exist, so a
 * failed lookup IS a mismatch, and no user PHP runs deciding it.
 */
static zend_class_entry *luaext_phpcall_resolve_type_name(const zend_function *fn,
														  zend_string *name)
{
	if (zend_string_equals_literal_ci(name, "self")) {
		return fn->common.scope;
	}

	if (zend_string_equals_literal_ci(name, "parent")) {
		return fn->common.scope != NULL ? fn->common.scope->parent : NULL;
	}

	return zend_lookup_class_ex(name, NULL, ZEND_FETCH_CLASS_NO_AUTOLOAD);
}

/*
 * Render a declared type for a refusal message, with `self`/`parent` resolved
 * against the callee's scope the way the engine's own TypeError names them.
 *
 * The engine's resolved renderer (zend_type_to_string_resolved) carries no
 * ZEND_API marker, so an extension cannot rely on the symbol -- macOS loads it
 * as NULL under -undefined suppress, and a Windows DLL will not link at all.
 * Resolved here instead, on the rendered form: the two words are reserved, so
 * a whole segment spelling one can only be the type token, never a class name.
 */
static zend_string *luaext_phpcall_type_string(const zend_function *fn, zend_type type)
{
	zend_string *rendered = zend_type_to_string(type);
	const zend_class_entry *scope = fn->common.scope;
	const char *cursor = ZSTR_VAL(rendered);
	const char *end = cursor + ZSTR_LEN(rendered);
	smart_str out = {0};

	if (scope == NULL || (strstr(ZSTR_VAL(rendered), "self") == NULL &&
						  strstr(ZSTR_VAL(rendered), "parent") == NULL)) {
		return rendered;
	}

	while (cursor < end) {
		const char *start = cursor;
		size_t token_len;

		while (cursor < end && *cursor != '|' && *cursor != '&' && *cursor != '?' &&
			   *cursor != '(' && *cursor != ')') {
			cursor++;
		}

		token_len = (size_t)(cursor - start);

		if (token_len == 4 && zend_binary_strcasecmp(start, 4, "self", 4) == 0) {
			smart_str_append(&out, scope->name);
		} else if (token_len == 6 && zend_binary_strcasecmp(start, 6, "parent", 6) == 0 &&
				   scope->parent != NULL) {
			smart_str_append(&out, scope->parent->name);
		} else {
			smart_str_appendl(&out, start, token_len);
		}

		if (cursor < end) {
			smart_str_appendc(&out, *cursor);
			cursor++;
		}
	}

	zend_string_release(rendered);
	smart_str_0(&out);

	return out.s != NULL ? out.s : ZSTR_EMPTY_ALLOC();
}

/* One union member (a class name, or an intersection list of them) against
 * the argument's class. DNF shapes nest exactly one level. */
static bool luaext_phpcall_type_member_matches(const zend_function *fn, const zend_type *member,
											   zend_class_entry *object_ce)
{
	if (ZEND_TYPE_HAS_LIST(*member)) {
		const zend_type *sub;

		ZEND_TYPE_LIST_FOREACH(ZEND_TYPE_LIST(*member), sub)
		{
			if (!luaext_phpcall_type_member_matches(fn, sub, object_ce)) {
				return false;
			}
		}
		ZEND_TYPE_LIST_FOREACH_END();

		return true;
	}

	if (ZEND_TYPE_HAS_NAME(*member)) {
		zend_class_entry *ce = luaext_phpcall_resolve_type_name(fn, ZEND_TYPE_NAME(*member));

		return ce != NULL && instanceof_function(object_ce, ce);
	}

	if (ZEND_TYPE_HAS_LITERAL_NAME(*member)) {
		/* Internal/frameless shapes carry the name as a C string. */
		const char *raw = ZEND_TYPE_LITERAL_NAME(*member);
		zend_string *name = zend_string_init(raw, strlen(raw), 0);
		zend_class_entry *ce = luaext_phpcall_resolve_type_name(fn, name);

		zend_string_release(name);

		return ce != NULL && instanceof_function(object_ce, ce);
	}

	return false;
}

/* An object argument against the declared class portion of a type. */
static bool luaext_phpcall_object_matches(const zend_function *fn, const zend_type *type,
										  zend_class_entry *object_ce)
{
	if (!ZEND_TYPE_IS_COMPLEX(*type)) {
		return false;
	}

	if (ZEND_TYPE_HAS_LIST(*type)) {
		const zend_type *member;

		if (ZEND_TYPE_IS_INTERSECTION(*type)) {
			ZEND_TYPE_LIST_FOREACH(ZEND_TYPE_LIST(*type), member)
			{
				if (!luaext_phpcall_type_member_matches(fn, member, object_ce)) {
					return false;
				}
			}
			ZEND_TYPE_LIST_FOREACH_END();

			return true;
		}

		ZEND_TYPE_LIST_FOREACH(ZEND_TYPE_LIST(*type), member)
		{
			if (luaext_phpcall_type_member_matches(fn, member, object_ce)) {
				return true;
			}
		}
		ZEND_TYPE_LIST_FOREACH_END();

		return false;
	}

	return luaext_phpcall_type_member_matches(fn, type, object_ce);
}

/*
 * One argument against one declared type, strictly.
 *
 * The scalar tail is OURS on purpose: zend_check_user_type_slow()'s fallback
 * reads the AMBIENT frame's strict_types — whichever host file happened to
 * call eval() — and this boundary's strictness must not depend on that.
 * zend_verify_scalar_type_hint(strict=true) is the engine's exact
 * strict_types=1 rule, including its one sanctioned widening (int -> float,
 * converted in place; the result is a non-refcounted double, so a LATER
 * argument refusing strands nothing).
 *
 * The `callable` member of a type admits only a LuaFunction object (the one
 * callable a script can supply) or, defensively, a Closure -- a script cannot
 * pass a Closure today, as it fails to convert to Lua. Pure C, no PHP runs
 * here. A Lua string or table is never resolved as a callable, however PHP
 * would read it ("shell_exec", {"Class", "method"}): the script must not be
 * able to name a host function and have it called. A union that also lists
 * `string` / `array` still takes that text or table through the declared
 * member, which ZEND_TYPE_CONTAINS_CODE settles in the caller before this
 * runs -- the host that wrote `string` asked for the data.
 */
static bool luaext_phpcall_arg_matches(const zend_function *fn, const zend_type *type, zval *arg)
{
	uint32_t mask = ZEND_TYPE_FULL_MASK(*type);

	if (Z_TYPE_P(arg) == IS_OBJECT) {
		if (luaext_phpcall_object_matches(fn, type, Z_OBJCE_P(arg))) {
			return true;
		}

		/* The Closure branch is defensive: a script cannot supply one. */
		return (mask & MAY_BE_CALLABLE) != 0 &&
			   (instanceof_function(Z_OBJCE_P(arg), zend_ce_closure) ||
				instanceof_function(Z_OBJCE_P(arg), luaext_ce_lua_function));
	}

	return zend_verify_scalar_type_hint(mask, arg, true, false);
}

/* The parameter's Lua-facing name, mindful of the arg_info union. From PHP 8.6
 * the engine converts every internal function's arg_info to zend_arg_info at
 * registration, so all names are zend_strings; before that, internal
 * functions carry C-string names. Returns a pointer borrowed from the
 * function's arg_info (never NULL); the caller must not free it. */
static const char *luaext_phpcall_arg_name(const zend_function *fn, const zend_arg_info *info)
{
#if PHP_VERSION_ID >= 80600
	(void)fn;
	return info->name != NULL ? ZSTR_VAL(info->name) : "?";
#else
	if (fn->type == ZEND_USER_FUNCTION) {
		return info->name != NULL ? ZSTR_VAL(info->name) : "?";
	}

	{
		const char *name = ((const zend_internal_arg_info *)info)->name;

		return name != NULL ? name : "?";
	}
#endif
}

/*
 * Whether `function` declares no signature at all, so that the engine hands every
 * argument on to something that takes any number: the trampoline of a __call or
 * __callStatic method, and the closure PHP builds from one (Closure::fromCallable()
 * leaves it an internal function with no argument information, neither variadic nor
 * typed, where the first-class callable syntax keeps a variadic one). An extension
 * function registered without argument information has the same shape, and
 * accepting every argument is right for it too.
 *
 * A user function with no parameters does not match: its arg_info is empty too, but
 * it declares that it takes none and owes exact arity. Only an internal function
 * can have no arg_info and still be callable with arguments.
 */
static bool luaext_phpcall_forwards_all_arguments(const zend_function *function)
{
	if ((function->common.fn_flags & ZEND_ACC_CALL_VIA_TRAMPOLINE) != 0) {
		return true;
	}

	return function->type == ZEND_INTERNAL_FUNCTION && function->common.arg_info == NULL;
}

/*
 * The function whose signature a call is held to. Almost always the one the engine will
 * call; `[$closure, '__invoke']` is the exception: PHP builds a trampoline for it (flagged
 * like a __call trampoline, with no signature of its own) that forwards to the closure, so
 * the closure's own function is what declares the parameters.
 */
static const zend_function *luaext_phpcall_signature_function(const luaext_phpcall_target *target)
{
	const zend_function *function =
		target->fcc != NULL ? target->fcc->function_handler : target->fn;

	if (target->fcc != NULL && target->fcc->object != NULL &&
		target->fcc->object->ce == zend_ce_closure &&
		(function->common.fn_flags & ZEND_ACC_CALL_VIA_TRAMPOLINE) != 0 &&
		function->common.scope == zend_ce_closure) {
		return zend_get_closure_method_def(target->fcc->object);
	}

	return function;
}

/*
 * Arity and per-argument types for the call about to be made. On MISMATCH the
 * refusal is formatted into `message` and raised by the caller once the frame
 * owns nothing; nothing here raises. Pure C: no user PHP runs, and the
 * EXCEPTION verdict is never returned from here.
 */
static luaext_phpcall_args_verdict luaext_phpcall_check_args(const luaext_phpcall_target *target,
															 zval *params, uint32_t argc,
															 const char *label, char *message,
															 size_t message_size)
{
	const zend_function *fn = luaext_phpcall_signature_function(target);
	uint32_t required = fn->common.required_num_args;
	uint32_t declared = fn->common.num_args;
	bool variadic = (fn->common.fn_flags & ZEND_ACC_VARIADIC) != 0;
	uint32_t index;

	if (argc < required) {
		snprintf(message, message_size, "%s expects at least %u argument(s), %u given", label,
				 (unsigned int)required, (unsigned int)argc);
		return LUAEXT_PHPCALL_ARGS_MISMATCH;
	}

	/* A function with no signature is excused from everything below: the floor
	 * above is all there is to hold the call to. Types, by-reference parameters
	 * and named arguments need a declared parameter to apply to, and the
	 * boundary passes none by name. */
	if (luaext_phpcall_forwards_all_arguments(fn)) {
		return LUAEXT_PHPCALL_ARGS_OK;
	}

	if (!variadic && argc > declared) {
		snprintf(message, message_size, "%s expects at most %u argument(s), %u given", label,
				 (unsigned int)declared, (unsigned int)argc);
		return LUAEXT_PHPCALL_ARGS_MISMATCH;
	}

	/* Nothing declared, nothing to type-check: arity above was the whole
	 * contract, and the loop below has no slots to read. */
	if (fn->common.arg_info == NULL) {
		return LUAEXT_PHPCALL_ARGS_OK;
	}

	for (index = 0; index < argc; index++) {
		/* Surplus args of a variadic callee validate against its slot. */
		const zend_arg_info *info = &fn->common.arg_info[index < declared ? index : declared];

		/* Only a hard by-ref parameter cannot cross. Prefer-ref (array_multisort's
		 * arrays, sort's array) accepts a plain value, which is exactly what
		 * zend_call_function passes for a non-reference -- refusing those would
		 * turn callables the engine happily runs into boundary errors. */
		if (ZEND_ARG_SEND_MODE(info) == ZEND_SEND_BY_REF) {
			snprintf(message, message_size,
					 "%s: argument #%u ($%s) is passed by reference, which cannot cross from "
					 "Lua",
					 label, (unsigned int)(index + 1), luaext_phpcall_arg_name(fn, info));
			return LUAEXT_PHPCALL_ARGS_MISMATCH;
		}

		if (!ZEND_TYPE_IS_SET(info->type) ||
			ZEND_TYPE_CONTAINS_CODE(info->type, Z_TYPE(params[index]))) {
			continue;
		}

		if (luaext_phpcall_arg_matches(fn, &info->type, &params[index])) {
			continue;
		}

		{
			/* Resolved against the callee's scope, so a method typed `self`
			 * names its class the way the engine's own TypeError would. */
			zend_string *expected = luaext_phpcall_type_string(fn, info->type);

			bool named_callable =
				(ZEND_TYPE_FULL_MASK(info->type) & MAY_BE_CALLABLE) != 0 &&
				(Z_TYPE(params[index]) == IS_STRING || Z_TYPE(params[index]) == IS_ARRAY);

			snprintf(message, message_size, "%s: argument #%u ($%s) must be of type %s, %s given%s",
					 label, (unsigned int)(index + 1), luaext_phpcall_arg_name(fn, info),
					 ZSTR_VAL(expected), zend_zval_value_name(&params[index]),
					 named_callable ? " (a Lua string or table never satisfies callable; pass a "
									  "function)"
									: "");
			zend_string_release(expected);
		}

		return LUAEXT_PHPCALL_ARGS_MISMATCH;
	}

	return LUAEXT_PHPCALL_ARGS_OK;
}

/*
 * What the engine allocates to make the call itself, beyond the argument array
 * the boundary already holds: the VM stack frame the arguments are copied into
 * (which also holds the callee's variables and temporaries), and, for a
 * variadic callee or one that forwards every argument, the packed array the surplus
 * arguments are collected into, rounded up to a power of two with a minimum of
 * eight slots. All of it is ZendMM memory sized by how many arguments the script
 * passed, and an emalloc past memory_limit ends the process instead of failing.
 */
static size_t luaext_phpcall_dispatch_demand(const luaext_phpcall_target *target, uint32_t argc)
{
	zend_function *fn = target->fcc != NULL ? target->fcc->function_handler : target->fn;
	size_t demand = (size_t)zend_vm_calc_used_stack(argc, fn);
	const zend_function *signature = luaext_phpcall_signature_function(target);

	if ((signature->common.fn_flags & ZEND_ACC_VARIADIC) != 0 ||
		luaext_phpcall_forwards_all_arguments(signature)) {
		size_t slots = 8;

		while (slots < argc) {
			slots *= 2;
		}

		/* The slots plus the hash header; the engine's own page-size rounding
		 * of a frame is covered by the headroom's chunk of reserve. */
		demand += slots * sizeof(zval) + 64;
	}

	return demand;
}

/*
 * Raises the memory error for a host call the memory limits cannot take. Does
 * not return. `host_refused` says whether PHP's memory_limit refused it rather
 * than the sandbox's own budget. A call without arguments has none to count,
 * so its message does not mention them.
 */
static ZEND_NORETURN void luaext_phpcall_raise_refused(lua_State *L, const char *label, int argc,
													   bool host_refused)
{
	if (argc > 0) {
		luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
						   "The host callback %s was refused: its %d argument(s) do not fit in %s",
						   label, argc, luaext_alloc_refusal_name(host_refused));
	}

	luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
					   "The host callback %s was refused: the call does not fit in %s", label,
					   luaext_alloc_refusal_name(host_refused));
}

/* What the window asks of the collector, handed to the protected call by pointer. */
typedef struct {
	luaext_sandbox *sandbox;
	/* Run only the finalisers of the extension's own that touch no script value. */
	bool host_only;
	bool lua_short;
	bool host_short;
	/* Out: a full collection was made. */
	bool collected;
} luaext_phpcall_window_request;

/*
 * The collector's part of the window. Can raise: a finaliser stopped by a flagged
 * interrupt or a latched fatal throws out of the collection (GCTM).
 */
static void luaext_phpcall_window_collect(lua_State *L, luaext_phpcall_window_request *request)
{
	luaext_sandbox *sandbox = request->sandbox;

	if (request->host_only) {
		if (!sandbox->fatal.set) {
			luaext_finalizers_run_host_only(L, sandbox);
		}

		return;
	}

	if ((request->lua_short || request->host_short) && lua_gc(L, LUA_GCISRUNNING) == 1) {
		/*
		 * Near a limit the window collects in full instead of waiting for the collector's
		 * pacing, so the next callback starts with the room back; a collector the script
		 * stopped is left alone. The floors are set before the collection so that one that
		 * queues nothing, ends in an exception or latches a fatal never leaves the next
		 * callback to collect again at once.
		 */
		luaext_alloc_host_pressure_collected(sandbox, LUAEXT_HOST_PRESSURE_WINDOW);

		if (request->lua_short) {
			luaext_alloc_pressure_collected(sandbox);
		}

		(void)lua_gc(L, LUA_GCCOLLECT);
		request->collected = true;
		sandbox->finalizers_awaiting_window = false;
		sandbox->host_finalizers_awaiting = false;
	} else if (sandbox->finalizers_awaiting_window) {
		/*
		 * The collector declined finalisers it had queued, and the note outlives
		 * the frame that was refused. The queue is run here without the collector,
		 * so the start is counted here. The call itself declines while the
		 * collector is mid-cycle, and the note then stays for the next window.
		 */
		luaext_finalizers_note_start(sandbox);
		sandbox->finalizers_awaiting_window = luaext_gc_call_pending_finalizers(L) == 0;
		/* The whole queue was asked, the host-only ones included: one answer for both. */
		sandbox->host_finalizers_awaiting = sandbox->finalizers_awaiting_window;
	}
}

/* The body of the protected call below: argument 1 is a luaext_phpcall_window_request. */
static int luaext_phpcall_window_collect_protected(lua_State *L)
{
	LUAEXT_INTERNAL_ONLY(L, 1);
	luaext_phpcall_window_collect(L, (luaext_phpcall_window_request *)lua_touserdata(L, 1));

	return 0;
}

/*
 * Runs the collector's part. With a host exception held aside (`held`, owned by the
 * caller until this returns) the part runs in a protected call: what it raises would
 * otherwise unwind past the caller's frame, the only owner of `held`, and keep the
 * exception alive until the request ends, outside every budget. Settled as for a failed
 * push of an error value (luaext_error_raise_after_failed_push, which does not return):
 * Lua's error is what the script and host receive, and `held` is released once. A stack
 * that cannot take the frame skips the collection and false is returned.
 */
static bool luaext_phpcall_window_run(lua_State *L, luaext_phpcall_window_request *request,
									  zend_object *held)
{
	luaext_sandbox *sandbox = request->sandbox;
	const void *armed;
	int status;

	if (held == NULL) {
		luaext_phpcall_window_collect(L, request);

		return true;
	}

	if (!lua_checkstack(L, 3)) {
		return false;
	}

	lua_pushcfunction(L, luaext_phpcall_window_collect_protected);
	lua_pushlightuserdata(L, request);
	armed = luaext_internal_arm(sandbox, request);
	status = lua_pcall(L, 1, 0, 0);
	luaext_internal_disarm(sandbox, armed);

	if (status != LUA_OK) {
		luaext_error_raise_after_failed_push(L, sandbox, held, false);
	}

	return true;
}

/*
 * Puts the failed callback's exception back after the collector's part of the window.
 * What a finaliser left pending that a script could catch is dropped first, up to the
 * usual bound, as when the same finaliser runs while the error value is built: chained
 * beneath the callback's exception its destructors would run again on its release and
 * could replace an exit(). A fatal exception or an exit left pending is never dropped:
 * it stays pending and ends the call, and the callback's own (always catchable here)
 * goes to the deferred queue, released once. Returns false then, and the window ends
 * with the queue left to the outermost drain.
 */
static bool luaext_phpcall_window_restore(luaext_sandbox *sandbox, zend_object *held,
										  const zend_op *held_opline)
{
	zval holder;

	if (held == NULL) {
		return true;
	}

	if (EG(exception) != NULL) {
		(void)luaext_error_drain_pending(sandbox);
	}

	if (EG(exception) != NULL) {
		ZVAL_OBJ(&holder, held);
		luaext_defer_zval(sandbox, &holder);

		return false;
	}

	luaext_exception_put_back(sandbox, held, held_opline, true);

	return true;
}

/*
 * The callback window: the end of a host callback when no other host frame is open.
 * Called as the last act of the invoke, where this frame owns nothing, so it may raise.
 *
 * Releases the PHP objects the script dropped (finalised and handed to the deferred
 * queue), so a loop over host objects frees them as it goes. What a destructor throws
 * is raised here under the ordinary rule (a RuntimeError the script may catch, anything
 * else ends the call) and so reported as the failure of the callback that was returning,
 * though it succeeded. The objects wait for the outermost drain or a later window when:
 *   - a fatal is latched: the call is ending and the outermost drain delivers;
 *   - a finaliser of the script is running (lua_gc answers -1): what is raised there
 *     would be dropped as a warning;
 *   - a coroutine sweep is running, which delivers nothing to a script;
 *   - luaext_finalizers_would_defer() answers yes (a host frame, a nested scope or a
 *     parked collector), so a destructor's nested call cannot latch its fatal on a
 *     call the host may catch.
 *
 * The same window runs the finalisers the collector had to leave (every refusal is
 * noted in finalizers_awaiting_window) and collects in full first when the Lua ledger
 * or PHP's memory is short. The question it asks has no effect of its own: a finaliser
 * start is counted just before it runs a queue the collector did not.
 *
 * A callback that failed opens the window too (a loop of failing calls makes the same
 * garbage): its exception is held aside while finalisers and destructors run, and put
 * back through luaext_defer_drain_nested's rules. The caller raises what is pending. A
 * callback whose exception ends the call leaves the queue to the outermost drain.
 *
 * Nothing here or above reads an object that can be in the queue: the receiver and the
 * callable are used only before the engine call, and a frame that still uses one has
 * a host frame open, which closes the window.
 */
static void luaext_phpcall_window(lua_State *L, luaext_sandbox *sandbox, bool callback_failed)
{
	luaext_phpcall_window_request request;
	bool queued = sandbox->deferred.count != 0;
	const zend_op *held_opline = NULL;
	zend_object *held = NULL;

	request.sandbox = sandbox;
	request.host_only = false;
	request.lua_short = luaext_alloc_under_pressure(sandbox);
	request.host_short = luaext_alloc_host_under_pressure(sandbox, LUAEXT_HOST_PRESSURE_WINDOW);
	request.collected = false;

	/* The common case: nothing queued, nothing waiting, no memory pressure. */
	if (!queued && !sandbox->finalizers_awaiting_window && !sandbox->host_finalizers_awaiting &&
		!request.lua_short && !request.host_short) {
		return;
	}

	if (callback_failed) {
		const zend_object *failure = EG(exception);

		/* The call ends with this exception, or the host ends the request. */
		if (failure == NULL || zend_is_unwind_exit(failure) || zend_is_graceful_exit(failure) ||
			!instanceof_function(failure->ce, luaext_ce_runtime_error)) {
			return;
		}

		held = luaext_exception_hold_aside(sandbox, &held_opline);

		if (held == NULL) {
			return;
		}
	}

	/*
	 * Another host frame is open (a callback that called into Lua, which called this
	 * one): nothing of the script's may run and no object is released here, since the
	 * frames above may still use theirs. The finalisers of the extension's own that
	 * touch no script value may, and the ledger is brought down by them if it is short.
	 */
	if (luaext_finalizers_would_defer(sandbox)) {
		request.host_only = true;
		(void)luaext_phpcall_window_run(L, &request, held);
		luaext_phpcall_window_restore(sandbox, held, held_opline);

		return;
	}

	/*
	 * A flagged interrupt (a limit, interrupt(), a host abort) is delivered as the
	 * callback returns into Lua, and no finaliser may start after it.
	 */
	if (sandbox->fatal.set || sandbox->co_sweeping || luaext_timers_interrupt_flagged(sandbox) ||
		lua_gc(L, LUA_GCCOUNT) == -1) {
		luaext_phpcall_window_restore(sandbox, held, held_opline);

		return;
	}

	if (!luaext_phpcall_window_run(L, &request, held)) {
		luaext_phpcall_window_restore(sandbox, held, held_opline);

		return;
	}

	if (!luaext_phpcall_window_restore(sandbox, held, held_opline)) {
		return;
	}

	/* A finaliser that latched a fatal ends the call; the outermost drain delivers. */
	if (sandbox->fatal.set) {
		return;
	}

	/*
	 * Nothing is queued, but a finaliser the window ran can still have left an
	 * exception pending: it is raised as the failure of this callback, as below,
	 * and not carried back into Lua as if the callback had succeeded.
	 */
	if (sandbox->deferred.count == 0) {
		if (!callback_failed && EG(exception) != NULL) {
			sandbox->failed_call_argument_bytes = 0;
			luaext_error_raise_from_exception(L);
		}

		return;
	}

	if (callback_failed) {
		luaext_defer_drain_nested(sandbox);
	} else {
		luaext_defer_drain_in_call(sandbox);
	}

	if (request.collected) {
		luaext_alloc_host_pressure_collected(sandbox, LUAEXT_HOST_PRESSURE_WINDOW);
	}

	if (!callback_failed && EG(exception) != NULL) {
		/* The raise consumes it; no arguments are pinned by an exception this late. */
		sandbox->failed_call_argument_bytes = 0;
		luaext_error_raise_from_exception(L);
	}
}

/*
 * Give back one reference this call took on an object it runs on. Always as a host
 * frame, even when another reference exists: dropping a reference registers the
 * object as a possible garbage cycle root (gc_check_possible_root), and with the
 * root buffer full that runs PHP's cycle collector, whose destructors of unrelated
 * objects can re-enter the sandbox. A destructor's exception stays pending and is
 * raised by the caller as the failure of this callback, as for its arguments.
 */
static void luaext_phpcall_drop_held(luaext_sandbox *sandbox, zend_object **held)
{
	zval carrier;

	if (*held == NULL) {
		return;
	}

	ZVAL_OBJ(&carrier, *held);
	*held = NULL;
	luaext_host_zval_release(sandbox, &carrier);
}

/*
 * The boundary core every host call goes through — registered callables via
 * the closure below it, proxy dispatch (methods, statics, operators)
 * directly. Exactly one of target->fcc / target->fn is set.
 *
 * One PHP return value becomes one Lua value: a string returns a string, an
 * array returns a table. A single result is not wrapped in an array, so the
 * common case is the simple one; a script that genuinely wants several values
 * out of one call unpacks the table it was given.
 */
int luaext_phpcall_invoke_target(lua_State *L, const luaext_phpcall_target *target)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	const char *label = target->label != NULL ? target->label : LUAEXT_PHPCALL_ANONYMOUS;
	uint32_t depth_limit;
	zval *params = NULL;
	size_t params_bytes = 0;
	size_t content_bytes = 0;
	zval result;
	int argc = lua_gettop(L) - (target->first_arg - 1);
	int index;
	int status = LUA_OK;
	bool converted = true;
	bool arguments_gc_was_parked;
	bool result_gc_was_parked;
	bool result_push_refused_finalizers = false;
	luaext_phpcall_args_verdict verdict = LUAEXT_PHPCALL_ARGS_OK;
	char gate_message[384];
	uint64_t call_started_ns = 0;
	luaext_host_span host_span;
	luaext_watch_reading way_out_storage;
	luaext_watch_reading way_back_storage;
	const luaext_watch_reading *way_out = NULL;
	const luaext_watch_reading *way_back;
	bool way_out_decided = false;
	zend_object *held_object = NULL;
	zend_object *held_closure = NULL;

	/*
	 * Everything up to the argument loop owns nothing, so it may raise freely.
	 * Past it, the frame owns zvals and host memory and must not.
	 */

	if (argc < 0) {
		argc = 0;
	}

	if (sandbox == NULL || sandbox->closed || sandbox->L == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_ABORT, true,
						   "The host callback %s cannot run: its sandbox is gone", label);
	}

	/*
	 * An exception already in flight would be indistinguishable from one this
	 * callback threw, and calling PHP with one pending is undefined anyway.
	 * Converting it here keeps the classification honest.
	 */
	if (EG(exception) != NULL) {
		luaext_error_raise_from_exception(L);
	}

	/*
	 * Bounds how deeply Lua and PHP may call each other. The interpreter's own
	 * C-call ceiling would eventually stop unbounded recursion as an untyped
	 * "C stack overflow", so this is not the only guard -- but it is the one the
	 * host configured, and it names what actually happened.
	 */
	depth_limit = sandbox->policy.limits.max_call_depth;

	if (depth_limit != 0 && sandbox->in_php >= 0 && (uint32_t)sandbox->in_php >= depth_limit) {
		luaext_error_raise(L, LUAEXT_ERR_ABORT, true,
						   "The host callback %s was refused: calls across the PHP boundary are "
						   "already nested %u deep",
						   label, depth_limit);
	}

	if (!lua_checkstack(L, LUAEXT_PHPCALL_SLOTS)) {
		luaext_error_raise(L, LUAEXT_ERR_ABORT, true,
						   "The host callback %s was refused: the interpreter stack cannot grow",
						   label);
	}

	/*
	 * The argument array is host memory the script caused to be allocated, and
	 * lua_Alloc never sees it. Billing it against the same ceiling is what stops
	 * a script from spending host memory it has no budget for by calling out
	 * with an enormous argument list.
	 */
	if (argc > 0) {
		params_bytes = (size_t)argc * sizeof(zval);

		/*
		 * Asked for the whole call, not just the array: the engine copies the
		 * arguments to a frame as large again and a variadic callee collects
		 * them in one more. Asked again right before the dispatch, since
		 * converting the arguments uses memory in between.
		 */
		bool host_refused = !luaext_alloc_host_headroom(
			params_bytes + luaext_phpcall_dispatch_demand(target, (uint32_t)argc));

		if (host_refused || !luaext_alloc_charge(sandbox, params_bytes)) {
			luaext_phpcall_raise_refused(L, label, argc, host_refused);
		}

		params = (zval *)safe_emalloc((size_t)argc, sizeof(zval), 0);
	} else if (!luaext_alloc_host_headroom(luaext_phpcall_dispatch_demand(target, 0))) {
		/* No arguments to bill, but the engine still allocates the call's frame. */
		luaext_phpcall_raise_refused(L, label, 0, true);
	}

	ZVAL_UNDEF(&result);

	LUAEXT_NO_RAISE_BEGIN(L);

	/* Valid before anything can fail, so every slot is releasable either way. */
	for (index = 0; index < argc; index++) {
		ZVAL_UNDEF(&params[index]);
	}

	/*
	 * Billed, unlike the conversions that hand a value onward to PHP: these
	 * zvals are ours and are released below, so the charge has somewhere to be
	 * given back. Without it a script can hand a callback a large string or
	 * table and make the process hold a second copy that memoryBytes never saw.
	 */
	/*
	 * Finalisers wait for the walk, as they do for a result's. Converting a
	 * function or userdata argument creates the registry's refs table the first
	 * time one crosses, and those Lua allocations are collector steps: a
	 * finaliser that ran then could rehash the table being walked, and the
	 * "invalid key to next" it provoked would raise past frames that own zvals
	 * and memory charges. The prior state comes back afterwards, so a nested
	 * call made from a callback stays parked as its enclosing frame left it.
	 */
	arguments_gc_was_parked = sandbox->gc_parked;
	luaext_timers_gc_park(sandbox);

	for (index = 0; index < argc && converted; index++) {
		size_t billed = 0;

		converted = luaext_convert_to_zval_billed(sandbox, L, target->first_arg + index,
												  &params[index], &billed);

		/* Accumulated even when that call failed: a partial conversion has
		 * already charged for the part it built. */
		content_bytes += billed;
	}

	sandbox->gc_parked = arguments_gc_was_parked;

	/*
	 * The strict gate, between conversion and dispatch: arity and each
	 * argument's declared type, under strict_types=1 semantics. A refused
	 * call is skipped entirely — never billed as a crossing, never counted.
	 */
	if (converted) {
		bool gate_paused = false;

		/*
		 * The gate runs no host PHP today: the callable check is pure C and
		 * class-name resolution never autoloads. The in_php frame and
		 * billHostTime pause are kept only as cheap defence, in case a future
		 * check does run PHP, and to match the dispatch below.
		 */
		sandbox->in_php++;

		if (!sandbox->policy.limits.bill_host_time) {
			/*
			 * The reading of the way out, taken here and not earlier: the arguments
			 * were converted above, and that is the script's time up to this point.
			 * It serves this pause and, below, the start of the span. What lies
			 * between is the gate itself, the memory check and the reference
			 * counting -- no Lua, no host PHP, no conversion. The pause closes the
			 * segments at this reading, and the span starts at it too, so the
			 * host-time stat includes the gate and nobody is billed for it.
			 */
			way_out = luaext_timers_way_out(sandbox, &sandbox->php_span_depth,
											LUAEXT_TIMER_CPU | LUAEXT_TIMER_WALL, &way_out_storage);
			way_out_decided = true;
			gate_paused =
				luaext_timers_pause_at(sandbox, LUAEXT_TIMER_CPU | LUAEXT_TIMER_WALL, way_out);
		}

		verdict = luaext_phpcall_check_args(target, params, (uint32_t)argc, label, gate_message,
											sizeof(gate_message));

		sandbox->in_php--;

		/*
		 * Defensive: the gate runs no PHP today, so it cannot raise. Should an
		 * exception ever be pending anyway (a future check that runs PHP), the
		 * engine refuses to run anything with one pending, so that crossing
		 * will never happen and must not be billed as one.
		 */
		if (verdict == LUAEXT_PHPCALL_ARGS_OK && EG(exception) != NULL) {
			verdict = LUAEXT_PHPCALL_ARGS_EXCEPTION;
		}

		/*
		 * The last look before the engine allocates the frame: converting the
		 * arguments took memory the first check could not know about, and the
		 * array is already held, so only the frame and the collected arguments
		 * are asked for here.
		 */
		if (verdict == LUAEXT_PHPCALL_ARGS_OK &&
			!luaext_alloc_host_headroom(luaext_phpcall_dispatch_demand(target, (uint32_t)argc))) {
			verdict = LUAEXT_PHPCALL_ARGS_NO_MEMORY;
		}

		/*
		 * An OK verdict hands its pause straight to the dispatch below — the
		 * pause there is an idempotent flag, and luaext_timers_php_returned
		 * reopens it as always. Any other verdict skips dispatch, so the
		 * clocks reopen here.
		 */
		if (gate_paused && verdict != LUAEXT_PHPCALL_ARGS_OK) {
			luaext_timers_resume(sandbox, LUAEXT_TIMER_CPU | LUAEXT_TIMER_WALL);
		}
	}

	if (converted && verdict == LUAEXT_PHPCALL_ARGS_OK) {
		/*
		 * The boundary counters. in_php is the host nesting depth, which nested
		 * callback depth accounting and the finaliser deferral in
		 * luaext_timers.c both read; php_calls_out is what stats() reports.
		 */
		sandbox->php_calls_out++;
		sandbox->in_php++;
		LUAEXT_G(host_callbacks_open)++;

		/*
		 * Limits::$billHostTime off means every crossing pauses both clocks,
		 * the same pause the callback could take itself with pauseTimers() and
		 * under the same rules. Nothing here resumes: luaext_timers_php_returned
		 * below reopens whatever is paused, exactly as it already does for a
		 * callback that paused and forgot.
		 */
		if (!sandbox->policy.limits.bill_host_time) {
			(void)luaext_timers_pause_at(sandbox, LUAEXT_TIMER_CPU | LUAEXT_TIMER_WALL, way_out);
		}

		/* With billHostTime on nothing was paused and no reading decided yet: this one
		 * only starts the span, and only the outermost span has any use for it. */
		if (!way_out_decided) {
			way_out = luaext_timers_way_out(sandbox, &sandbox->php_span_depth, 0, &way_out_storage);
		}

		/* A wall time in every case, so the boundary below knows whether this call
		 * ran long enough to have plausibly crossed a deadline inside it. */
		call_started_ns = way_out != NULL ? way_out->wall_ns : luaext_clock_monotonic_ns();

		/*
		 * This call's own references to what it runs on: the receiver, or the
		 * callable's bound object and closure. What the pointers in `target` name
		 * is kept alive by the script's proxy or closure storage, and a script that
		 * hand-finalises that value while the callback runs (debugMutate) hands
		 * the reference to the queue, which a nested call returning into this
		 * callback now releases. The engine's own call keeps the closure, and the
		 * object only from PHP 8.6 on, so both are held here. Released below, after
		 * the call and before anything reads the result.
		 */
		held_object = target->fcc != NULL ? target->fcc->object : target->bound;
		held_closure = target->fcc != NULL ? target->fcc->closure : NULL;

		if (held_object != NULL) {
			GC_ADDREF(held_object);
		}

		if (held_closure != NULL) {
			GC_ADDREF(held_closure);
		}

		luaext_timers_span_begin(sandbox, &sandbox->php_span_depth, &host_span, way_out);

		/*
		 * zend_call_known_fcc() rather than zend_call_function(): it copies a
		 * trampoline before calling, because zend_call_function() frees the one
		 * it is given, and the fcc it would be given here is the closure's own
		 * long-lived copy. The fn branch is the proxy path: a vetted
		 * zend_function on a known receiver needs no callable resolution at all.
		 */
		if (target->fcc != NULL) {
			zend_call_known_fcc(target->fcc, &result, (uint32_t)argc, params, NULL);
		} else {
			zend_call_known_function(target->fn, target->bound, target->scope, &result,
									 (uint32_t)argc, params, NULL);

			/* The constructor has completed the moment the engine call returns
			 * without an exception, so the object is healthy from here: every
			 * later raise (interrupt delivery, the boundary check) happens to
			 * a fully built object that must still destruct. */
			if (target->is_constructor && EG(exception) == NULL) {
				GC_DEL_FLAGS(target->bound, IS_OBJ_DESTRUCTOR_CALLED);
			}
		}

		/* The reading of the way back serves the end of the span and the reopen; the
		 * two counters below are all that runs between them. */
		way_back = luaext_timers_way_back(sandbox, &host_span, &way_back_storage);
		luaext_timers_span_end(sandbox, &sandbox->php_span_depth, &host_span, way_back,
							   &sandbox->php_time_wall_ns, &sandbox->php_time_cpu_ns);

		sandbox->in_php--;
		LUAEXT_G(host_callbacks_open)--;

		/*
		 * A callback that paused its own billing and forgot to resume does not
		 * get to keep the pause. Whether the call was billed at all is
		 * Limits::$billHostTime (off by default, paused above); when it is on,
		 * only an explicit pauseTimers() un-bills a crossing, and only when
		 * every enclosing frame paused too.
		 *
		 * A zend_bailout inside the callback longjmps past this, leaving the
		 * pause outstanding as well as the in_php increment the same bailout
		 * already stranded. A leaked pause errs towards NOT billing, which is
		 * the one direction worth naming out loud.
		 *
		 * THERE IS DELIBERATELY NO zend_try AROUND THIS CALL, and the reason is
		 * not that the hazard was overlooked.
		 *
		 * Catching the bailout would let this frame put in_lua and in_php back.
		 * That is exactly the wrong thing to do. luaext_sandbox_close() uses
		 * `in_lua > 0` as its evidence that a call was abandoned mid-flight, and
		 * refuses to lua_close() a state in that condition -- so "restoring" the
		 * counter would erase the only signal that teardown has, and hand the
		 * collector a state whose C frames are gone. The bookkeeping being
		 * stranded is what makes the shutdown path safe.
		 *
		 * Nor is there anything else to recover. The watchdog slot is released
		 * by luaext_timers_detach() during close, which runs before that guard.
		 * A poisoned-sandbox flag would have nothing to protect. A shutdown
		 * function can still call into the sandbox after a bailout, and that
		 * call is safe without one: it opens its own protected call above the
		 * abandoned frames and never returns into them (the PHP stack that held
		 * them is gone), and close() leaves the state unclosed while in_lua is
		 * above zero, so nothing ever walks the abandoned frames. The state's
		 * L->errorJmp still points into the dead stack until the next protected
		 * call replaces it: that call chains its own handler in front, so an error
		 * raised inside one is caught as usual, but a raise outside any would jump
		 * into the dead frames instead of reaching the panic handler.
		 *
		 * Checked under a debug PHP with assertions on, across six bailout
		 * shapes -- E_USER_ERROR and max_execution_time, each with an
		 * open VFS handle, a suspended
		 * coroutine, a nested Lua->PHP->Lua chain, and pending finalisers. All
		 * end the request cleanly. exit() is a separate mechanism entirely and
		 * is handled in luaext_error.c; it is not a bailout at all. PHP's
		 * memory_limit is not a bailout either in PHP 8.5 and 8.6: it is a
		 * delayed error that unwinds like exit() (zend_handle_delayed_oom()),
		 * and only the hard limit past it is one.
		 */
		luaext_timers_php_returned(sandbox, way_back);
	}

	/*
	 * A thrown exception is the answer, so there is nothing to convert. Checked
	 * explicitly rather than inferred from the return value: an exception must
	 * never reach the interpreter as anything but a deliberate conversion.
	 */
	if (EG(exception) == NULL && converted && verdict == LUAEXT_PHPCALL_ARGS_OK) {
		lua_pushcfunction(L, luaext_phpcall_push_result);
		lua_pushlightuserdata(L, sandbox);
		lua_pushlightuserdata(L, &result);

		/*
		 * Lifted for exactly the length of the protected call. A raise inside it
		 * unwinds to this lua_pcall and no further, so it strands nothing this
		 * frame owns -- which is precisely what the assertion exists to check
		 * everywhere else.
		 */
		LUAEXT_NO_RAISE_END(L);
		/*
		 * Finalisers wait for the push, as they do for the argument walk. The
		 * clocks reopened above, which unparks the collector, and the push's own
		 * Lua allocations are collector steps: a finaliser that ran then could
		 * call a host function that writes the array being walked and move its
		 * storage. The prior state comes back on every path out of the call,
		 * success or error, before anything else here can run script code.
		 */
		result_gc_was_parked = sandbox->gc_parked;
		luaext_timers_gc_park(sandbox);
		sandbox->finalizers_refused = false;
		const void *armed = luaext_internal_arm(sandbox, &result);
		status = lua_pcall(L, 2, 1, 0);
		luaext_internal_disarm(sandbox, armed);
		sandbox->gc_parked = result_gc_was_parked;

		/*
		 * Whether the collector was refused a finaliser by this push, and only
		 * by it: the push runs no script code and so no nested callback, which
		 * means nothing else can have set or cleared the flag between the two
		 * statements around the call. Cleared again so it never outlives this
		 * frame.
		 */
		result_push_refused_finalizers = sandbox->finalizers_refused;
		sandbox->finalizers_refused = false;
		LUAEXT_NO_RAISE_BEGIN(L);
	}

	/* Still a host frame: a destructor these releases run can re-enter the sandbox. */
	if (Z_TYPE(result) != IS_UNDEF) {
		luaext_host_zval_release(sandbox, &result);
		ZVAL_UNDEF(&result);
	}

	for (index = 0; index < argc; index++) {
		luaext_host_zval_release(sandbox, &params[index]);
	}

	luaext_phpcall_drop_held(sandbox, &held_closure);
	luaext_phpcall_drop_held(sandbox, &held_object);

	/*
	 * An exception pending here will pin these arguments through its trace once
	 * the discharge below hands the budget back: tell the raise what they cost.
	 * Held in a local and stored only immediately before the exception raise
	 * below, so no earlier raise (interrupt delivery) can leave it behind.
	 */
	size_t failed_argument_bytes = EG(exception) != NULL ? content_bytes : 0;

	/* Unconditional, and separate from params_bytes: a conversion that failed
	 * part-way still charged for what it built, and argc==0 charges nothing but
	 * a refused first argument is not argc==0. */
	if (content_bytes > 0) {
		luaext_alloc_discharge(sandbox, content_bytes);
		content_bytes = 0;
	}

	if (params != NULL) {
		efree(params);
		params = NULL;
		luaext_alloc_discharge(sandbox, params_bytes);
	}

	LUAEXT_NO_RAISE_END(L);

	/* Nothing is owned from here down, so raising is finally safe. */

	/*
	 * The callback boundary, tier 3 of interrupt delivery. A limit that expired
	 * while the host was working gets delivered here rather than waiting for the
	 * script to execute another instruction -- which matters most for the
	 * callback that never returns to Lua at all because it is the last thing the
	 * script does.
	 *
	 * Sampled as well as flag-checked, for the same reason the return boundary
	 * is: the flag is set by the watchdog thread, whose wakeup can land after a
	 * breach inside this callback has already been crossed. No back edge runs
	 * inside PHP, so without the sample a breach here waits for the thread --
	 * and the return boundary, if the thread never wakes in time.
	 *
	 * Gated on the call having run for a millisecond, because the sample is a
	 * mutex and a clock syscall and this crossing is otherwise ~0.3us: sampling
	 * an unconditional sample costs 2.9x on a trivial callback. A callback shorter
	 * than the gate cannot have overshot by more than the gate, and a breach
	 * crossed inside one is still delivered at the next back edge or the return
	 * boundary -- the same bounded lateness every VM instruction already has.
	 * Long callbacks, the only ones that can meaningfully overshoot, pay one
	 * sample against work that dwarfs it.
	 */
	if (call_started_ns != 0) {
		/* Same regression guard as the span accounting: a failed clock read
		 * here only makes the sampling predicate spuriously true, but the two
		 * subtractions should not disagree about whether that can happen. */
		uint64_t now = luaext_clock_monotonic_ns();

		if (now >= call_started_ns && now - call_started_ns >= LUAEXT_PHPCALL_SAMPLE_AFTER_NS &&
			luaext_timers_final_check(sandbox)) {
			luaext_raise_interrupt(L);
		}
	}

	LUAEXT_CHECK(L);

	if (EG(exception) != NULL) {
		/* Before the count is set: a finaliser's own failed callback would take it. */
		luaext_phpcall_window(L, sandbox, true);

		/* Consumed by the raise on the very next statement. */
		sandbox->failed_call_argument_bytes = failed_argument_bytes;
		/*
		 * Retains the object and decides catchable versus fatal from its class.
		 * Does not return.
		 */
		luaext_error_raise_from_exception(L);
	}

	if (verdict == LUAEXT_PHPCALL_ARGS_NO_MEMORY) {
		luaext_phpcall_raise_refused(L, label, argc, true);
	}

	/* After the exception routing on purpose: a real exception outranks the gate's message. */
	if (verdict == LUAEXT_PHPCALL_ARGS_MISMATCH) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false, "%s", gate_message);
	}

	if (status != LUA_OK) {
		/* The failed conversion left its error value on top; re-raise it
		 * unchanged so the host sees the ConversionError it describes. */
		return lua_error(L);
	}

	/*
	 * Unreachable while the conversion subsystem keeps its promise to throw on
	 * every failure. Returning here would hand the script the last argument as
	 * though it were the result, so the promise is checked rather than trusted.
	 */
	if (!converted) {
		luaext_error_raise(L, LUAEXT_ERR_CONVERSION, true,
						   "The arguments to the host callback %s could not be converted", label);
	}

	/*
	 * The finalisers the collector was refused during this callback's own result
	 * push wait for the window below. A scripted loop whose allocation comes
	 * mostly from callback results would otherwise have every collector step land
	 * inside a push and never reach the queue. Only where nothing here is owned
	 * any more (the result sits on the Lua stack, and the run works above it) may
	 * the window run them, and only when no other host frame is open, so the
	 * limits can stop a finaliser and a fatal in it latches on the call that owns
	 * it. Costs a few loads when nothing waits.
	 */
	if (result_push_refused_finalizers) {
		sandbox->finalizers_awaiting_window = true;
	}

	luaext_phpcall_window(L, sandbox, false);

	return 1;
}

/*
 * The C closure every registered callable is reached through.
 *
 * THE STORAGE IS ONLY TO BE READ BEFORE THE DISPATCH. A script that replaced the
 * metatable's __gc with a Lua function of its own can finalise this closure's box
 * while the callback runs (a finaliser it keeps the closure in, called by hand),
 * and that releases the storage the pointer below names: the fcc is handed to the
 * deferred queue, which drains at a callback window, at the return of a nested call
 * (which can run during this dispatch, so the call holds its own references) or at the
 * outermost return, but the name and the storage itself are freed. So everything the closure needs (the fcc, the label) is taken
 * from the storage first, and nothing reads `slot`, `target.fcc` or the label
 * once the arguments are released.
 */
static int luaext_phpcall_invoke(lua_State *L)
{
	luaext_phpcall_ud *slot = luaext_phpcall_storage(L, lua_upvalueindex(1));
	luaext_phpcall_target target = {0};

	/* Only read out of the storage once the storage has been vouched for: a
	 * userdata that is not ours has no name field to read. */
	if (slot == NULL || !ZEND_FCC_INITIALIZED(slot->fcc)) {
		luaext_error_raise(L, LUAEXT_ERR_ABORT, true,
						   "A host callback was invoked after its storage was released");
	}

	target.fcc = &slot->fcc;
	target.fn = NULL;
	target.bound = NULL;
	target.scope = NULL;
	target.label = luaext_phpcall_label(slot);
	target.first_arg = 1;

	return luaext_phpcall_invoke_target(L, &target);
}

/* -------------------------------------------------------------------------
 * Exposing a callable
 * ---------------------------------------------------------------------- */

typedef struct {
	zend_fcall_info_cache fcc;
	const char *name;
	size_t name_len;
} luaext_phpcall_build;

/*
 * The allocating half of building a closure, run under lua_pcall.
 *
 * Every step here can raise on a memory error, and the callers are PHP method
 * bodies where a raise has nothing to unwind to -- it would reach lua_atpanic
 * and take the request with it. Protecting the whole build turns that into a
 * thrown exception.
 *
 * Argument 1: the build request.
 */
static int luaext_phpcall_build_closure(lua_State *L)
{
	luaext_phpcall_build *build;
	luaext_phpcall_ud *slot;
	luaext_owned_box *box;
	size_t charged;

	LUAEXT_INTERNAL_ONLY(L, 1);
	build = (luaext_phpcall_build *)lua_touserdata(L, 1);
	lua_settop(L, 0);
	luaL_checkstack(L, LUAEXT_PHPCALL_SLOTS, "luaext: no stack to build a host callback");

	box = (luaext_owned_box *)lua_newuserdatauv(L, sizeof(*box), 0);
	box->magic = LUAEXT_PHPCALL_BOX_MAGIC;
	box->node = NULL;
	box->sandbox = LUAEXT_SB(L);

	/* The metatable before the storage exists: a raise here leaves a box that
	 * names nothing, whose finaliser does nothing. */
	luaext_phpcall_metatable(L);
	lua_setmetatable(L, -2);

	/* Billed before anything is allocated, where a refusal can still raise: the
	 * entry, the storage and the name. Given back when the entry is released. */
	charged = luaext_owned_cost(sizeof(*slot) + (build->name != NULL && build->name_len > 0
													 ? _ZSTR_STRUCT_SIZE(build->name_len)
													 : 0));

	if (!luaext_alloc_charge(box->sandbox, charged)) {
		luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
						   "A host callback does not fit in the sandbox's memory budget");
	}

	/* From here nothing can raise until the closure is made: the storage is
	 * persistent and listed on the sandbox, which releases it at close however
	 * the box ends. */
	slot = (luaext_phpcall_ud *)pecalloc(1, sizeof(*slot), 1);
	slot->magic = LUAEXT_PHPCALL_MAGIC;
	slot->fcc = empty_fcall_info_cache;
	box->node = luaext_owned_add(box->sandbox, slot, luaext_phpcall_release_entry, charged);

	zend_fcc_dup(&slot->fcc, &build->fcc);

	if (build->name != NULL && build->name_len > 0) {
		slot->name = zend_string_init(build->name, build->name_len, 1);
	}

	lua_pushcclosure(L, luaext_phpcall_invoke, 1);

	return 1;
}

/*
 * Turn the Lua error a protected build failed with into a thrown PHP exception.
 *
 * A refused allocation is a MemoryLimitError; any other failure keeps its own class
 * (see luaext_error_throw_unless_memory). lua_tostring() rather than luaL_tolstring(): this runs
 * outside any protected call, and a __tostring metamethod must not be given the
 * chance to raise where nothing would catch it.
 */
static void luaext_phpcall_throw_lua_failure(lua_State *L, int status, const char *what,
											 const char *name)
{
	const char *message;
	char described[256];

	/* Anything but a refused allocation (too little C stack, say) is classed as what it
	 * is: a RuntimeError, or the breach the sandbox has latched. */
	snprintf(described, sizeof(described), "Cannot %s \"%s\"", what,
			 name != NULL ? name : LUAEXT_PHPCALL_ANONYMOUS);

	if (luaext_error_throw_unless_memory(LUAEXT_SB(L), L, status, described)) {
		return;
	}

	message = lua_tostring(L, -1);

	zend_throw_exception_ex(luaext_ce_memory_limit_error, 0, "Cannot %s \"%s\": %s", what,
							name != NULL ? name : LUAEXT_PHPCALL_ANONYMOUS,
							message != NULL ? message : "the interpreter ran out of memory");

	lua_pop(L, 1);
}

/* Reject a sandbox that cannot be registered into. */
static bool luaext_phpcall_usable(const luaext_sandbox *sandbox)
{
	if (sandbox == NULL || sandbox->closed || sandbox->L == NULL) {
		zend_throw_exception(luaext_ce_closed_sandbox_error, "The sandbox has been closed", 0);
		return false;
	}

	return true;
}

/*
 * Resolve `callable` into `fcc`, throwing a ConfigurationError naming `name` if
 * it is not callable.
 *
 * The engine's own wording is reused for the reason, so a host reads the same
 * explanation it would get from any other callable parameter.
 */
static bool luaext_phpcall_resolve(zval *callable, const char *name, zend_fcall_info_cache *fcc)
{
	char *reason = NULL;
	bool callable_ok;

	*fcc = empty_fcall_info_cache;
	callable_ok = zend_is_callable_ex(callable, NULL, 0, NULL, fcc, &reason);

	if (!callable_ok) {
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"Cannot expose \"%s\" to Lua: to be a valid callback, %s",
								name != NULL ? name : LUAEXT_PHPCALL_ANONYMOUS,
								reason != NULL ? reason : "it must be callable");
	}

	/* Set on some successful resolutions too, as a deprecation note. */
	if (reason != NULL) {
		efree(reason);
	}

	return callable_ok;
}

bool luaext_phpcall_push(luaext_sandbox *sandbox, lua_State *L, zval *callable, const char *name)
{
	luaext_phpcall_build build;

	if (!luaext_phpcall_usable(sandbox)) {
		return false;
	}

	if (callable == NULL) {
		zend_throw_exception(luaext_ce_configuration_error, "Cannot expose a missing value to Lua",
							 0);
		return false;
	}

	if (!luaext_phpcall_resolve(callable, name, &build.fcc)) {
		return false;
	}

	/*
	 * Resolving can autoload a class, which is host code: it may have closed the
	 * sandbox, or let another fibre in. `L` was read before it, so it is read again.
	 */
	if (!luaext_sandbox_check_usable(sandbox)) {
		return false;
	}

	L = luaext_exec_state(sandbox);
	build.name = name;
	build.name_len = name != NULL ? strlen(name) : 0;

	if (!lua_checkstack(L, LUAEXT_PHPCALL_SLOTS)) {
		zend_throw_exception(
			luaext_ce_memory_limit_error,
			"Cannot expose a PHP callable to Lua: the interpreter stack cannot grow", 0);
		return false;
	}

	lua_pushcfunction(L, luaext_phpcall_build_closure);
	lua_pushlightuserdata(L, &build);

	/* From a host callback an outer call may carry a breach: it is not this build's. */
	luaext_fatal_scope latch_scope;

	luaext_fatal_scope_enter(sandbox, &latch_scope);
	const void *armed = luaext_internal_arm(sandbox, &build);
	int status = luaext_pcall_internal(sandbox, L, 1, 1);
	luaext_internal_disarm(sandbox, armed);

	if (status != LUA_OK) {
		luaext_phpcall_throw_lua_failure(L, status, "expose a PHP callable to Lua as", name);
		luaext_fatal_scope_leave(sandbox, &latch_scope);
		return false;
	}

	luaext_fatal_scope_leave(sandbox, &latch_scope);

	return true;
}

/* -------------------------------------------------------------------------
 * Exposing a table of callables
 * ---------------------------------------------------------------------- */

typedef struct {
	luaext_sandbox *sandbox;
	const char *name;
	size_t name_len;
	HashTable *functions;

	/* A PHP exception was thrown inside the protected build; the Lua side
	 * returned normally, so the status alone would not show it. */
	bool failed;
} luaext_phpcall_table;

/*
 * Build the library table and publish it, under lua_pcall.
 *
 * Argument 1: the registration request.
 */
static int luaext_phpcall_build_table(lua_State *L)
{
	luaext_phpcall_table *build;
	zend_string *key;
	zval *entry;

	LUAEXT_INTERNAL_ONLY(L, 1);
	build = (luaext_phpcall_table *)lua_touserdata(L, 1);
	lua_settop(L, 0);
	luaL_checkstack(L, LUAEXT_PHPCALL_SLOTS, "luaext: no stack to build a library table");

	/*
	 * Raw access throughout. The globals table may later carry a metatable that
	 * a script is not allowed to see through, and a host registering a library
	 * is not the caller that metatable exists to constrain.
	 */
	luaext_sandbox_push_globals(L);
	lua_pushlstring(L, build->name, build->name_len);
	lua_rawget(L, -2);

	/* Adding to an existing table rather than replacing it. The claim table
	 * upstream refuses duplicate registrations, so the only table this can
	 * meet is one the host planted with setGlobal(). That write stays
	 * free-form by design; anything that is not a table is replaced. */
	if (!lua_istable(L, -1)) {
		lua_pop(L, 1);
		lua_createtable(L, 0, (int)zend_hash_num_elements(build->functions));
	}

	ZEND_HASH_FOREACH_STR_KEY_VAL(build->functions, key, entry)
	{
		/* This frame's own state: the closure is rawset into the table below,
		 * so it has to land on the stack this function is building on. */
		if (!luaext_phpcall_push(build->sandbox, L, entry, ZSTR_VAL(key))) {
			/* The global is assigned last, so abandoning here leaves the
			 * interpreter without a half-built library in it. */
			build->failed = true;
			return 0;
		}

		lua_pushlstring(L, ZSTR_VAL(key), ZSTR_LEN(key));
		lua_insert(L, -2);
		lua_rawset(L, -3);
	}
	ZEND_HASH_FOREACH_END();

	lua_pushlstring(L, build->name, build->name_len);
	lua_insert(L, -2);
	lua_rawset(L, -3);

	return 0;
}

/*
 * Refuse a table of callables before a single Lua object is built for it, so a
 * rejected registration leaves the interpreter exactly as it was.
 */
static bool luaext_phpcall_check_functions(HashTable *functions)
{
	zend_string *key;
	zval *entry;

	if (functions == NULL || zend_hash_num_elements(functions) == 0) {
		zend_throw_exception(luaext_ce_configuration_error,
							 "A Lua library must expose at least one callable", 0);
		return false;
	}

	ZEND_HASH_FOREACH_STR_KEY_VAL(functions, key, entry)
	{
		if (key == NULL || ZSTR_LEN(key) == 0) {
			zend_throw_exception(
				luaext_ce_configuration_error,
				"Every entry of a Lua library must be keyed by the non-empty name Lua will see", 0);
			return false;
		}

		if (!zend_is_callable(entry, 0, NULL)) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"The Lua library entry \"%s\" is not a valid callback",
									ZSTR_VAL(key));
			return false;
		}
	}
	ZEND_HASH_FOREACH_END();

	return true;
}

bool luaext_phpcall_register_table(luaext_sandbox *sandbox, const char *name, size_t name_len,
								   HashTable *functions)
{
	luaext_phpcall_table build;
	lua_State *L;

	if (!luaext_phpcall_usable(sandbox)) {
		return false;
	}

	if (name == NULL || name_len == 0) {
		zend_throw_exception(luaext_ce_configuration_error,
							 "A Lua library needs a name for scripts to reach it by", 0);
		return false;
	}

	if (!luaext_phpcall_check_functions(functions)) {
		return false;
	}

	/* Checking a callable can autoload a class, which is host code that may have closed
	 * the sandbox or let another fibre in: asked again before the interpreter is read. */
	if (!luaext_sandbox_check_usable(sandbox)) {
		return false;
	}

	build.sandbox = sandbox;
	build.name = name;
	build.name_len = name_len;
	build.functions = functions;
	build.failed = false;

	/* The running state, not the main thread: a registration made from inside
	 * a coroutine's host callback would otherwise run this pcall on a stack
	 * whose C-call budget lua_resume lent to the coroutine. */
	L = luaext_exec_state(sandbox);

	if (!lua_checkstack(L, LUAEXT_PHPCALL_SLOTS)) {
		zend_throw_exception(luaext_ce_memory_limit_error,
							 "Cannot register a Lua library: the interpreter stack cannot grow", 0);
		return false;
	}

	lua_pushcfunction(L, luaext_phpcall_build_table);
	lua_pushlightuserdata(L, &build);

	/*
	 * A registration can be made from a host callback while an outer call
	 * carries a latched breach (a <close> handler or finaliser calling the host
	 * during the unwind). The latch is that call's, so the scope moves it aside:
	 * delivering it here would let the callback's own catch consume it and the
	 * script go on. Plain lua_pcall, as in unregister(), not
	 * luaext_pcall_internal(): inside the scope the latch is this call's own and
	 * luaext_error_throw_from_lua() needs it to classify a memory refusal, and
	 * leaving the scope drops whatever this call latched and restores the
	 * outer one, so nothing it set outlives it.
	 */
	luaext_fatal_scope latch_scope;

	luaext_fatal_scope_enter(sandbox, &latch_scope);
	const void *armed = luaext_internal_arm(sandbox, &build);
	int status = luaext_pcall_host(sandbox, L, 1, 0, 0);
	luaext_internal_disarm(sandbox, armed);

	if (status != LUA_OK) {
		/* Classified like every other host-side pcall: a memory refusal is a
		 * MemoryLimitError, any other failure (a replaced globals table, say)
		 * a RuntimeError that says what happened. */
		luaext_error_throw_from_lua(sandbox, L, status);
		luaext_fatal_scope_leave(sandbox, &latch_scope);
		return false;
	}

	luaext_fatal_scope_leave(sandbox, &latch_scope);

	return !build.failed;
}

/* -------------------------------------------------------------------------
 * Selecting an object's methods
 *
 * Explicit only, in both directions. A host that adds a public method to a
 * class it happens to have registered must not thereby widen what untrusted
 * code may call, which is why there is no "expose everything public" mode and
 * why a class with neither an allowlist nor an attribute is an error rather
 * than an empty table.
 * ---------------------------------------------------------------------- */

/* Why a method cannot be exposed, or NULL when it can. */
static const char *luaext_phpcall_method_refusal(const zend_function *method)
{
	uint32_t flags = method->common.fn_flags;
	const zend_string *method_name = method->common.function_name;

	if ((flags & ZEND_ACC_PUBLIC) == 0) {
		return "it is not public";
	}

	if ((flags & ZEND_ACC_STATIC) != 0) {
		return "it is static, and only bound instance methods cross this boundary";
	}

	if ((flags & ZEND_ACC_ABSTRACT) != 0) {
		return "it is abstract";
	}

	/*
	 * Magic methods are refused wholesale, and __call is the reason. Exposing it
	 * would turn one entry in an allowlist into every name the class can be
	 * asked for, which is exactly the implicit surface this bridge exists to
	 * avoid. The others -- __get, __destruct, __toString -- are no better as
	 * script-callable entry points.
	 */
	if (method_name != NULL && ZSTR_LEN(method_name) >= 2 && ZSTR_VAL(method_name)[0] == '_' &&
		ZSTR_VAL(method_name)[1] == '_') {
		return "it is a magic method, and magic methods are never exposed";
	}

	return NULL;
}

/*
 * Add `method`, bound to `instance`, under the name Lua will see.
 *
 * The callable is an array pair rather than a closure: the pair is what the
 * header promises, it keeps the instance alive by ordinary refcounting, and it
 * resolves to the exact zend_function this selection already vetted.
 */
static bool luaext_phpcall_add_method(HashTable *methods, zval *instance, zend_function *method,
									  zend_string *lua_name)
{
	const zend_class_entry *scope = method->common.scope;
	zval callable;
	zval bound;

	array_init_size(&callable, 2);

	ZVAL_COPY(&bound, instance);
	add_next_index_zval(&callable, &bound);
	add_next_index_str(&callable, zend_string_copy(method->common.function_name));

	if (zend_hash_add(methods, lua_name, &callable) == NULL) {
		zval_ptr_dtor(&callable);
		zend_throw_exception_ex(
			luaext_ce_configuration_error, 0, "Two methods of %s both want the Lua name \"%s\"",
			scope != NULL ? ZSTR_VAL(scope->name) : "the object", ZSTR_VAL(lua_name));
		return false;
	}

	return true;
}

/*
 * The name #[LuaMethod] asks for, or the method's own name.
 *
 * The attribute is instantiated rather than read out of its argument list, so
 * `#[LuaMethod('query')]` and `#[LuaMethod(name: 'query')]` and a constant
 * expression all behave the way the host wrote them.
 *
 * Returns a reference the caller releases, or false with an exception thrown.
 */
bool luaext_phpcall_attribute_name(zend_attribute *attribute, zend_function *method,
								   zend_string **out)
{
	zend_class_entry *scope = method->common.scope;
	zend_string *filename = NULL;
	zval marker;
	zval holder;
	zval *configured;

	if (scope != NULL && scope->type == ZEND_USER_CLASS) {
		filename = scope->info.user.filename;
	}

	if (zend_get_attribute_object(&marker, luaext_ce_lua_method_attribute, attribute, scope,
								  filename) != SUCCESS) {
		return false;
	}

	ZVAL_UNDEF(&holder);
	configured = zend_read_property(luaext_ce_lua_method_attribute, Z_OBJ(marker),
									ZEND_STRL("name"), true, &holder);

	if (configured != NULL && Z_TYPE_P(configured) == IS_STRING) {
		if (Z_STRLEN_P(configured) == 0) {
			zval_ptr_dtor(&holder);
			zval_ptr_dtor(&marker);
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"%s::%s() carries a #[LuaMethod] with an empty name",
									scope != NULL ? ZSTR_VAL(scope->name) : "?",
									ZSTR_VAL(method->common.function_name));
			return false;
		}

		/* Copied before the marker is released: it owns the string. */
		*out = zend_string_copy(Z_STR_P(configured));
	} else {
		*out = zend_string_copy(method->common.function_name);
	}

	zval_ptr_dtor(&holder);
	zval_ptr_dtor(&marker);

	return true;
}

/* The caller's explicit allowlist, which overrides every attribute. */
static bool luaext_phpcall_collect_allowlist(HashTable *methods, zval *instance,
											 zend_class_entry *ce, HashTable *allowlist)
{
	zval *entry;

	ZEND_HASH_FOREACH_VAL(allowlist, entry)
	{
		zend_string *requested;
		zend_function *method;
		const char *refusal;

		ZVAL_DEREF(entry);

		if (Z_TYPE_P(entry) != IS_STRING || Z_STRLEN_P(entry) == 0) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"The method allowlist for %s must hold non-empty method names",
									ZSTR_VAL(ce->name));
			return false;
		}

		requested = Z_STR_P(entry);

		/*
		 * Looked up in the class's own table rather than resolved as a callable:
		 * a name the class does not declare must be an error, not a silent
		 * detour through __call.
		 *
		 * _lc() because a function_table is keyed lowercase, and because it
		 * hashes case-insensitively off the bytes rather than building a lowered
		 * copy to throw away. Building that copy is the shape
		 * tools/check-banned-idioms.sh refuses, because it is easy to get wrong.
		 */
		method = (zend_function *)zend_hash_str_find_ptr_lc(
			&ce->function_table, ZSTR_VAL(requested), ZSTR_LEN(requested));

		if (method == NULL) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"%s has no method %s() to expose to Lua", ZSTR_VAL(ce->name),
									ZSTR_VAL(requested));
			return false;
		}

		refusal = luaext_phpcall_method_refusal(method);

		if (refusal != NULL) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"%s::%s() cannot be exposed to Lua: %s", ZSTR_VAL(ce->name),
									ZSTR_VAL(requested), refusal);
			return false;
		}

		/* The name as the host wrote it, so an allowlist reads the same on both
		 * sides of the boundary. */
		if (!luaext_phpcall_add_method(methods, instance, method, requested)) {
			return false;
		}
	}
	ZEND_HASH_FOREACH_END();

	if (zend_hash_num_elements(methods) == 0) {
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"The method allowlist for %s selects no method, so there would be "
								"nothing for a script to call",
								ZSTR_VAL(ce->name));
		return false;
	}

	return true;
}

/* Every method carrying #[LuaMethod], honouring the name it asks for. */
static bool luaext_phpcall_collect_attributed(HashTable *methods, zval *instance,
											  zend_class_entry *ce)
{
	zend_string *marker_name = zend_string_tolower(luaext_ce_lua_method_attribute->name);
	zend_function *method;
	bool collected = true;

	ZEND_HASH_MAP_FOREACH_PTR(&ce->function_table, method)
	{
		zend_attribute *attribute = zend_get_attribute(method->common.attributes, marker_name);
		zend_string *lua_name;
		const char *refusal;

		if (attribute == NULL) {
			continue;
		}

		refusal = luaext_phpcall_method_refusal(method);

		if (refusal != NULL) {
			/* Marked but unexposable is a host mistake, and a silently missing
			 * function is a worse way to find out about it than an exception. */
			zend_throw_exception_ex(
				luaext_ce_configuration_error, 0,
				"%s::%s() carries #[LuaMethod] but cannot be exposed to Lua: %s",
				ZSTR_VAL(ce->name), ZSTR_VAL(method->common.function_name), refusal);
			collected = false;
			break;
		}

		if (!luaext_phpcall_attribute_name(attribute, method, &lua_name)) {
			collected = false;
			break;
		}

		collected = luaext_phpcall_add_method(methods, instance, method, lua_name);
		zend_string_release(lua_name);

		if (!collected) {
			break;
		}
	}
	ZEND_HASH_FOREACH_END();

	zend_string_release(marker_name);

	if (!collected) {
		return false;
	}

	if (zend_hash_num_elements(methods) == 0) {
		zend_throw_exception_ex(
			luaext_ce_configuration_error, 0,
			"No method of %s carries #[LuaMethod] and no allowlist was given, so nothing would be "
			"exposed; selection is always explicit",
			ZSTR_VAL(ce->name));
		return false;
	}

	return true;
}

HashTable *luaext_phpcall_collect_methods(zval *instance, HashTable *allowlist)
{
	zend_class_entry *ce;
	HashTable *methods;
	bool collected;

	if (instance == NULL || Z_TYPE_P(instance) != IS_OBJECT) {
		zend_throw_exception(luaext_ce_configuration_error,
							 "Only an object's methods can be exposed to Lua", 0);
		return NULL;
	}

	ce = Z_OBJCE_P(instance);
	methods = zend_new_array(allowlist != NULL ? zend_hash_num_elements(allowlist) : 8);

	if (allowlist != NULL) {
		collected = luaext_phpcall_collect_allowlist(methods, instance, ce, allowlist);
	} else {
		collected = luaext_phpcall_collect_attributed(methods, instance, ce);
	}

	if (!collected) {
		zend_array_destroy(methods);
		return NULL;
	}

	return methods;
}
