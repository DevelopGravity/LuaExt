/*
 * luaext — errors across the PHP/Lua boundary.
 *
 * One rule shapes everything here: a script may catch its own mistakes and
 * nothing else. If pcall could swallow a CPU-limit or memory-limit error, every
 * limit in this extension would be advisory, so the value that carries a fatal
 * error has to be one Lua code can neither forge nor disarm.
 *
 * That value is a full userdata. Lua has no way to construct userdata, and the
 * metatable that identifies ours is stored only in the registry and sets
 * __metatable, so getmetatable() cannot reach it and setmetatable() cannot
 * copy it onto a value a script made itself. Recognising a fatal error is then
 * a pointer comparison against the registry's copy, not a convention a script
 * could imitate.
 *
 * The second rule is that nothing degrades on the way out. A PHP callback that
 * throws has its exception object retained, not its message text, so the host
 * catches the class it threw rather than a string carrying only its message.
 */

#include "luaext_error.h"

#include "luaext_alloc.h"
#include "luaext_defer.h"
#include "luaext_timers.h"

#include <lauxlib.h>
#include <lua.h>

#include <stdarg.h>
#include <stdint.h>
#include <stdio.h>
#include <string.h>

#include <Zend/zend_exceptions.h>
#include <Zend/zend_object_handlers.h>
#include <Zend/zend_operators.h>

/*
 * Raise sites format into this rather than onto the heap. lua_error() longjmps,
 * so a heap buffer would need to be freed before the raise and could not be
 * freed if building the error value itself failed; a stack buffer removes the
 * window entirely.
 */
#define LUAEXT_ERROR_MESSAGE_MAX 512

/*
 * Innermost frames kept in a traceback.
 *
 * Runaway recursion stacks thousands of near-identical frames and the host has
 * to materialise every captured one as a PHP array. The innermost handful are
 * the only ones that ever explain anything, so the tail is dropped rather than
 * turned into a second denial of service on the way out of the first.
 */
#define LUAEXT_ERROR_TRACE_FRAMES 64

/*
 * Headroom while an error is described, and the ceiling on how much of a
 * script-supplied message is kept.
 *
 * Reporting an exhausted budget must not itself fail for want of memory, but
 * the handler calls luaL_tolstring(), which runs the error value's __tostring
 * -- script code, needing no capability. An unlimited ceiling there hands a
 * script the primitive it was being stopped for. The headroom covers what
 * describing an error costs, at most LUAEXT_ERROR_TRACE_FRAMES frames plus one
 * clamped message, and nothing beyond it.
 */
#define LUAEXT_ERROR_REPORT_HEADROOM ((size_t)256 * 1024)
#define LUAEXT_ERROR_SCRIPT_MESSAGE_MAX ((size_t)8 * 1024)

/*
 * The message a host error keeps when the sandbox cannot afford to retain its
 * exception. Small next to the userdata that carries it, so the uncharged
 * fallback below stays proportional to the Lua heap that bounds the count.
 */
#define LUAEXT_ERROR_DEGRADED_MESSAGE_MAX ((size_t)128)

/*
 * What a script reads in place of the text of a host exception that is not a
 * RuntimeError of this extension. That text is the host's: it may hold a
 * credential or a path. The host still gets the exception itself, and the
 * message of an error it reads again keeps the original text.
 */
#define LUAEXT_ERROR_HOST_TEXT_GENERIC "a host callback failed"

/* How many exceptions thrown by destructors a dropped host error drains. */
#define LUAEXT_ERROR_DRAIN_LIMIT 16

/*
 * What a kept exception object leaves free in PHP's memory_limit beyond its own
 * cost: one ZendMM chunk, since real usage grows chunk-wise and the next host
 * call's own check works on the same figure, plus a frame's worth. With less, a
 * single chunk could carry usage past both checks at once and the loop of
 * caught errors would meet a refused call before the degraded message.
 */
#define LUAEXT_ERROR_HOST_HEADROOM_SLACK ((size_t)2 * 1024 * 1024 + (size_t)64 * 1024)

/*
 * Where the Lua context lives on a thrown exception: two DECLARED private
 * properties on LuaException and LuaLogicException, addressed by property
 * offset.
 *
 * Declared, because declared is what the engine's access control actually
 * covers. Hand-mangled dynamic keys naming a class that does not exist get no
 * such cover: zend_check_property_access() short-circuits to SUCCESS for a
 * dynamic property whose name starts with NUL, so get_object_vars() from any
 * scope returns both entries, live Sandbox included, with NUL bytes embedded
 * in the array keys. A real private property is invisible outside its class,
 * and PHP still has no syntax that lets a host forge or strip one on these
 * final classes.
 */
#define LUAEXT_KEY_TRACE "luaTrace"
#define LUAEXT_KEY_TRACE_LEN (sizeof(LUAEXT_KEY_TRACE) - 1)
#define LUAEXT_KEY_SANDBOX "luaSandbox"
#define LUAEXT_KEY_SANDBOX_LEN (sizeof(LUAEXT_KEY_SANDBOX) - 1)

static int luaext_error_capture(lua_State *L);

/* -------------------------------------------------------------------------
 * The error metatable
 * ---------------------------------------------------------------------- */

/*
 * Release what the userdata owns outside the Lua heap.
 *
 * Runs from the collector and from lua_close(), including the request-shutdown
 * sweep, which is why the message is allocated persistently: a request-arena
 * string could already have been reclaimed by the time this runs.
 */
static void luaext_error_release_payload(luaext_sandbox *sandbox, luaext_error_ud *error)
{
	/* A settled error is no longer one of ours, even if it is resurrected. */
	error->magic = 0;

	if (error->message != NULL) {
		zend_string_release(error->message);
		error->message = NULL;
	}

	if (Z_TYPE(error->php_exception) == IS_OBJECT) {
		/*
		 * Deferred rather than released here: this is the last reference to a
		 * host exception object, and dropping it runs that object's __destruct
		 * inside the collector of the state the destructor may call back into.
		 * See luaext_defer.h. With no sandbox left to drain a queue, release
		 * directly and accept the narrow window -- leaking would be worse.
		 *
		 * The message above needs no such care -- a zend_string has no
		 * destructor and releasing one cannot run user code.
		 */
		if (sandbox != NULL) {
			/* The retention charge travels with the object and is given back
			 * by the drain, when the object is really released. Discharging
			 * here would let a script drop, collect and re-keep errors while
			 * every dropped exception still sat in the queue, uncharged. */
			luaext_defer_zval_charged(sandbox, &error->php_exception, error->retained_bytes);
		} else {
			zval_ptr_dtor(&error->php_exception);
		}
	} else if (error->retained_bytes != 0 && sandbox != NULL) {
		/* No object to wait for: the charge covered only persistent bytes. */
		luaext_alloc_discharge(sandbox, error->retained_bytes);
	}

	ZVAL_UNDEF(&error->php_exception);

	error->retained_bytes = 0;
}

/*
 * The box's own magic. The payload (luaext_error_ud) is not in the userdata but
 * on the sandbox's ledger, so a script that strips this metatable's __gc cannot
 * make it outlive the sandbox. See luaext_owned in luaext_types.h.
 */
#define LUAEXT_ERROR_BOX_MAGIC 0x4C584562u /* "LXEb" */

/*
 * The box is padded to the size the payload used to take inside the userdata.
 * The payload is billed to the ledger now, so the padding no longer carries any
 * bill; it keeps the Lua heap's allocation pattern what it was, which the
 * collector pacing that the error paths are steered against depends on.
 */
#define LUAEXT_ERROR_BOX_SIZE                                                                      \
	(sizeof(luaext_error_ud) > sizeof(luaext_owned_box) ? sizeof(luaext_error_ud)                  \
														: sizeof(luaext_owned_box))

/*
 * The payload behind the error box at `index`, or NULL for anything else. Under
 * debugMutate a finaliser or metamethod can be handed ANY value, so the type,
 * the size, the box magic and the owning sandbox are proved, in that order,
 * before the entry is followed, and the payload's own magic before it is read.
 * The metatable is not consulted, and must not be: a script can remove or replace the registry
 * entry at any moment (debugMutate), also in the middle of the allocation that builds the value,
 * and what the extension raised must stay what it was. Nothing in a box or its payload is
 * writable by a script. Other userdata can have this size (an open file handle does); they
 * are told apart by the magic, which is the first field of every box type.
 */
static luaext_error_ud *luaext_error_payload(lua_State *L, int index)
{
	const luaext_owned_box *box;
	luaext_error_ud *error;

	if (lua_type(L, index) != LUA_TUSERDATA || lua_rawlen(L, index) != LUAEXT_ERROR_BOX_SIZE) {
		return NULL;
	}

	box = (const luaext_owned_box *)lua_touserdata(L, index);

	if (box == NULL || box->magic != LUAEXT_ERROR_BOX_MAGIC || box->sandbox == NULL ||
		box->sandbox != LUAEXT_SB(L) || box->node == NULL) {
		return NULL;
	}

	error = (luaext_error_ud *)box->node->payload;

	if (error == NULL || error->magic != LUAEXT_ERROR_MAGIC) {
		return NULL;
	}

	return error;
}

/* The ledger's release for an error payload: what it owns, then the payload. */
static void luaext_error_release_entry(luaext_sandbox *sandbox, void *payload, bool run_host_code)
{
	luaext_error_ud *error = (luaext_error_ud *)payload;

	if (run_host_code) {
		luaext_error_release_payload(sandbox, error);
	} else {
		/* A bailout is unwinding: no host code may run. The retained exception
		 * is request memory the engine reclaims; only persistent memory is ours. */
		if (error->message != NULL) {
			zend_string_release(error->message);
		}

		ZVAL_UNDEF(&error->php_exception);
	}

	pefree(error, 1);
}

/* Release the entry of the box at `index` once, whoever asks first. */
static void luaext_error_settle(luaext_sandbox *sandbox, lua_State *L, int index)
{
	luaext_owned_box *box = (luaext_owned_box *)lua_touserdata(L, index);
	luaext_owned *node = box->node;

	box->node = NULL;
	luaext_owned_release(sandbox, node, true);
}

/* __gc of an error value. See luaext_finalizer_is_host_only(). */
int luaext_error_gc(lua_State *L)
{
	if (luaext_error_payload(L, 1) != NULL) {
		luaext_error_settle(LUAEXT_SB(L), L, 1);
	}

	return 0;
}

void luaext_error_strip(luaext_sandbox *sandbox, lua_State *L, int index)
{
	if (!luaext_error_is_ours(L, index)) {
		return;
	}

	luaext_error_settle(sandbox, L, index);
}

/*
 * Give naive handlers something sensible. A script that does
 * `print(select(2, pcall(f)))` should see the message, not "userdata: 0x…" —
 * which would also hand it a heap address the rest of the sandbox works to keep
 * hidden.
 */
static int luaext_error_tostring(lua_State *L)
{
	const luaext_error_ud *error = luaext_error_payload(L, 1);

	/* Under debugMutate this metamethod can be handed any value, a light
	 * userdata (whose "pointer" is an address) included: only a box that
	 * names a live payload is read. */
	if (error == NULL || error->message == NULL) {
		lua_pushliteral(L, "luaext error");
		return 1;
	}

	/* The only reader of the message a script has: the text of a host failure that is
	 * not the host speaking to the script stays with the host. */
	if (error->host_text) {
		lua_pushliteral(L, LUAEXT_ERROR_HOST_TEXT_GENERIC);
		return 1;
	}

	lua_pushlstring(L, ZSTR_VAL(error->message), ZSTR_LEN(error->message));

	return 1;
}

bool luaext_error_is_ready(const luaext_sandbox *sandbox)
{
	lua_State *L;
	bool ready;

	if (sandbox == NULL || sandbox->L == NULL) {
		return false;
	}

	L = sandbox->L;

	if (!lua_checkstack(L, 2)) {
		return false;
	}

	lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_errmt);
	ready = lua_type(L, -1) == LUA_TTABLE;
	lua_pop(L, 1);

	return ready;
}

static int luaext_error_init_protected(lua_State *L)
{
	lua_createtable(L, 0, 3);

	lua_pushcfunction(L, luaext_error_tostring);
	lua_setfield(L, -2, "__tostring");

	lua_pushcfunction(L, luaext_error_gc);
	lua_setfield(L, -2, "__gc");

	/*
	 * getmetatable(err) yields false instead of the table, and setmetatable()
	 * on one of these userdata raises. Between them a script can neither read
	 * __gc/__tostring back out, nor replace them, nor stamp this metatable onto
	 * a value of its own to make a forgery pass the identity check below.
	 */
	lua_pushboolean(L, 0);
	lua_setfield(L, -2, "__metatable");

	lua_rawsetp(L, LUA_REGISTRYINDEX, &luaext_key_errmt);

	return 0;
}

void luaext_error_init(luaext_sandbox *sandbox)
{
	lua_State *L;

	if (sandbox == NULL || sandbox->L == NULL) {
		return;
	}

	L = sandbox->L;

	if (!lua_checkstack(L, 4)) {
		LUAEXT_ASSERT(0 && "luaext: no stack to install the error metatable");
		return;
	}

	lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_errmt);

	if (lua_type(L, -1) == LUA_TTABLE) {
		lua_pop(L, 1);
		return;
	}

	lua_pop(L, 1);

	/*
	 * Under pcall, because this runs at construction where no handler exists
	 * yet: the build allocates, a tiny Limits::$memoryBytes can refuse the
	 * very first table, and an unprotected LUA_ERRMEM here would land in the
	 * panic handler. A failed build leaves readiness false, and construction
	 * refuses on that rather than continuing with forgeable errors.
	 */
	lua_pushcfunction(L, luaext_error_init_protected);

	if (lua_pcall(L, 0, 0, 0) != LUA_OK) {
		lua_pop(L, 1);
	}
}

/* -------------------------------------------------------------------------
 * Building error values
 * ---------------------------------------------------------------------- */

/*
 * Push an error userdata carrying `message`.
 *
 * Returns NULL, having pushed the message as a plain Lua string instead, if
 * this state never received its metatable. The caller still has a raisable
 * value, but there is nothing to hang a retained exception or a traceback on —
 * and the error is catchable, so luaext_error_init() failing is a real loss of
 * guarantee rather than a cosmetic one.
 */
static luaext_error_ud *luaext_error_push(lua_State *L, luaext_err_kind kind, bool fatal,
										  const char *message, size_t message_len)
{
	luaext_error_ud *error;
	luaext_owned_box *box;
	size_t charged;

	/*
	 * Only a bounded prefix of the text becomes the script-visible message,
	 * whatever the host's exception said: the full text stays on the retained
	 * exception object, which is charged separately.
	 */
	if (message_len > LUAEXT_ERROR_SCRIPT_MESSAGE_MAX) {
		message_len = LUAEXT_ERROR_SCRIPT_MESSAGE_MAX;
	}

	/*
	 * Lua guarantees a C function LUA_MINSTACK free slots and keeps a further
	 * reserve for error handling, so this only fails when the stack cannot grow
	 * at all — at which point nothing can be described.
	 */
	if (!lua_checkstack(L, 4)) {
		LUAEXT_ASSERT(0 && "luaext: no stack to build an error value");
		lua_pushlstring(L, message, message_len);
		return NULL;
	}

	/*
	 * A plain string once the state is closing, because a userdata built here
	 * would never be finalised.
	 *
	 * lua_close() sets GCSTPCLS for its whole run, and luaC_checkfinalizer()
	 * returns early when that bit is set -- so an object created inside a
	 * finaliser is never added to the finobj list and its __gc NEVER RUNS. The
	 * persistent zend_string below would then never be released. That is not a
	 * corner case: teardown deliberately raises ABORT so a spinning __gc cannot
	 * hang close(), which means a sandbox running untrusted finalisers leaks one
	 * string on every close, and a worker SAPI accumulates them.
	 *
	 * Nothing is lost by the downgrade. An error raised during lua_close() is
	 * caught by GCTM's own protected call and warned away; no script can catch
	 * it, and nothing inspects its kind. The unforgeable userdata exists so a
	 * script cannot fake or swallow a fatal, and by this point there is no script
	 * left to try.
	 */
	{
		const luaext_sandbox *owner = LUAEXT_SB(L);

		if (owner == NULL || owner->closed) {
			lua_pushlstring(L, message, message_len);
			return NULL;
		}
	}

	lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_errmt);

	if (lua_type(L, -1) != LUA_TTABLE) {
		lua_pop(L, 1);
		lua_pushlstring(L, message, message_len);
		return NULL;
	}

	/*
	 * The box first, empty, then its metatable, then the entry: a refused allocation or a
	 * collector step in between leaves a box that names nothing. The payload is
	 * persistent and listed on the sandbox, so close releases it even if this metatable's
	 * __gc is stripped. What the entry and payload weigh is billed to the ledger when
	 * listed and given back when released, and may take the ledger over the limit: an
	 * error must reach the script or the host whatever the budget says.
	 */
	/*
	 * With the ledger near the limit the errors still waiting on their finalisers are
	 * collected first (each gives its bill back when released), or a loop that raises and
	 * catches errors would pile them up faster than the collector's pacing frees them. A
	 * fatal collects nothing: a finaliser that ran before the latch could latch a fatal first.
	 */
	if (!fatal && luaext_alloc_under_pressure(LUAEXT_SB(L)) && lua_gc(L, LUA_GCCOLLECT) != -1) {
		/* Only a collection that really ran moves the floor; inside a finaliser
		 * lua_gc refuses and the next error asks again. */
		luaext_alloc_pressure_collected(LUAEXT_SB(L));
	}

	box = (luaext_owned_box *)lua_newuserdatauv(L, LUAEXT_ERROR_BOX_SIZE, 1);
	box->magic = LUAEXT_ERROR_BOX_MAGIC;
	box->node = NULL;
	box->sandbox = LUAEXT_SB(L);

	lua_pushvalue(L, -2);
	lua_setmetatable(L, -2);

	/*
	 * Nothing from here to the listing can raise or run Lua. Billed past the limit as
	 * above, and given back exactly when the entry is released, even if a script stripped
	 * the finaliser. A message the host retains instead (luaext_error_raise_from_exception)
	 * is billed by its own retention charge.
	 */
	charged = luaext_owned_cost(sizeof(*error) + _ZSTR_STRUCT_SIZE(message_len));
	luaext_alloc_charge_over(box->sandbox, charged);

	error = (luaext_error_ud *)pecalloc(1, sizeof(*error), 1);
	error->magic = LUAEXT_ERROR_MAGIC;
	error->kind = (uint8_t)kind;
	error->fatal = fatal;
	ZVAL_UNDEF(&error->php_exception);
	box->node = luaext_owned_add(box->sandbox, error, luaext_error_release_entry, charged);

	/*
	 * Persistent rather than request-allocated: __gc can run from lua_close()
	 * during request shutdown, and a string from the request arena would be
	 * released after the arena had gone.
	 */
	error->message = zend_string_init(message, message_len, 1);

	lua_remove(L, -2);

	return error;
}

/* -------------------------------------------------------------------------
 * Raising
 * ---------------------------------------------------------------------- */

#ifdef LUAEXT_DEBUG
/*
 * lua_error() unwinds the C stack without running any cleanup. A frame that
 * still owns a zval or a zend_string therefore leaks it, silently, on a path
 * that only executes when something has already gone wrong. Debug builds refuse
 * to let that ship: bracket such a region with LUAEXT_NO_RAISE_BEGIN/END and
 * this fires the moment a raise escapes it.
 */
static void luaext_error_assert_may_raise(lua_State *L)
{
	const luaext_sandbox *sandbox = LUAEXT_SB(L);

	LUAEXT_ASSERT((sandbox == NULL || sandbox->no_raise_depth == 0) &&
				  "luaext: raising a Lua error while a frame still owns a resource");
}
#else
#define luaext_error_assert_may_raise(L) ((void)(L))
#endif

/* Whether a fatal raised now would be latched: inside a call, none latched yet. */
static bool luaext_fatal_latch_available(const luaext_sandbox *sandbox)
{
	return sandbox != NULL && !sandbox->closed && sandbox->in_lua > 0 && !sandbox->fatal.set;
}

/*
 * Record the fatal at the top of the stack as the call's first breach.
 *
 * The status of a fatal travels as the error VALUE, and Lua's own unwind can
 * replace it (a __close handler's error) or drop it (a finaliser's error
 * becomes a warning) before any boundary sees it. This is the copy that cannot
 * be replaced. Called immediately before lua_error(), so it must allocate
 * nothing and raise nothing: the message is a reference to the userdata's
 * persistent string and the exception another reference to the retained object.
 *
 * Only while a call into Lua is open: host-side work outside the timed bracket
 * keeps reporting from the value, and the latch's lifetime mirrors the CPU
 * interrupt flag's -- set inside the bracket, gone when the outermost call
 * returns. The first breach wins, because it is the root cause.
 */
/* Returns true iff this call latched the value on top of the stack. */
static bool luaext_fatal_latch_top(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	const luaext_error_ud *error;

	/* The payload's own flag, not the metatable: building the value can run a finaliser that
	 * removes the registry entry, and a fatal must be latched whatever a script did meanwhile. */
	error = luaext_error_payload(L, -1);

	if (!luaext_fatal_latch_available(sandbox) || error == NULL || !error->fatal) {
		return false;
	}

	sandbox->fatal.error.magic = LUAEXT_ERROR_MAGIC;
	sandbox->fatal.error.kind = error->kind;
	sandbox->fatal.error.fatal = true;
	sandbox->fatal.error.host_text = error->host_text;
	sandbox->fatal.error.message = error->message != NULL ? zend_string_copy(error->message) : NULL;

	if (Z_TYPE(error->php_exception) == IS_OBJECT) {
		ZVAL_COPY(&sandbox->fatal.error.php_exception, &error->php_exception);
	} else {
		ZVAL_UNDEF(&sandbox->fatal.error.php_exception);
	}

	sandbox->fatal.set = true;

	return true;
}

ZEND_COLD ZEND_NORETURN void luaext_error_raise(lua_State *L, luaext_err_kind kind, bool fatal,
												const char *format, ...)
{
	char message[LUAEXT_ERROR_MESSAGE_MAX];
	va_list arguments;
	luaext_error_ud *error;
	int length;

	luaext_error_assert_may_raise(L);

	va_start(arguments, format);
	length = vsnprintf(message, sizeof(message), format, arguments);
	va_end(arguments);

	if (length < 0) {
		length = 0;
	} else if ((size_t)length >= sizeof(message)) {
		length = (int)sizeof(message) - 1;
	}

	error = luaext_error_push(L, kind, fatal, message, (size_t)length);

	/*
	 * No error value could be built (its metatable is gone, or no stack): the string on the
	 * stack is all a script gets, and a fatal must not depend on a value a script can have
	 * stripped of its meaning. It is latched from the text, as the value would have been.
	 */
	if (!luaext_fatal_latch_top(L) && fatal && error == NULL) {
		luaext_sandbox *sandbox = LUAEXT_SB(L);

		if (luaext_fatal_latch_available(sandbox)) {
			sandbox->fatal.error.magic = LUAEXT_ERROR_MAGIC;
			sandbox->fatal.error.kind = (uint8_t)kind;
			sandbox->fatal.error.fatal = true;
			sandbox->fatal.error.host_text = false;
			sandbox->fatal.error.message = zend_string_init(message, (size_t)length, 1);
			ZVAL_UNDEF(&sandbox->fatal.error.php_exception);
			sandbox->fatal.error.retained_bytes = 0;
			sandbox->fatal.set = true;
		}
	}

	lua_error(L);
	ZEND_UNREACHABLE();
}

/*
 * Read a throwable's message without caring which of the two engine roots
 * declares it. `message` is protected, so the scope has to be a class that can
 * see it, and Error and Exception declare their own.
 *
 * Returns an OWNED copy the caller releases, or NULL. Owned because a
 * subclass can redeclare $message with a hook, and a hooked read materialises
 * into the scratch zval -- a borrowed pointer would alias storage this frame
 * is about to release, and never releasing the scratch leaked the hooked
 * message on every raise.
 */
static zend_string *luaext_error_exception_message(luaext_sandbox *sandbox, zend_object *exception)
{
	zend_class_entry *scope =
		instanceof_function(exception->ce, zend_ce_error) ? zend_ce_error : zend_ce_exception;
	zval holder;
	zval *message;
	zend_string *copy = NULL;
	luaext_host_crossing crossing;

	ZVAL_UNDEF(&holder);

	/* Counted as a host frame as defence: the exception is still pending, so the engine
	 * does not run a hook here today, but releasing what the read returned may. */
	luaext_host_frame_enter(sandbox, &crossing);
	message = zend_read_property_ex(scope, exception, ZSTR_KNOWN(ZEND_STR_MESSAGE), true, &holder);

	if (message != NULL && Z_TYPE_P(message) == IS_STRING) {
		copy = zend_string_copy(Z_STR_P(message));
	}

	zval_ptr_dtor(&holder);
	luaext_host_frame_leave(sandbox, &crossing);

	return copy;
}

/* Bounds on what the retained-cost estimate inspects. */
#define LUAEXT_ERROR_RETAINED_BASE ((size_t)1024)
#define LUAEXT_ERROR_RETAINED_TRACE_FRAMES 64
#define LUAEXT_ERROR_RETAINED_PREVIOUS_LINKS 8
#define LUAEXT_ERROR_RETAINED_ARG_ELEMENT ((size_t)16)

static size_t luaext_error_saturating_add(size_t left, size_t right)
{
	return left > SIZE_MAX - right ? SIZE_MAX : left + right;
}

/*
 * What keeping `exception` alive on an error value costs the host: a fixed
 * object overhead, the message, the top level of the argument
 * values in at most LUAEXT_ERROR_RETAINED_TRACE_FRAMES frames (host frames
 * below the sandbox are not the script's to drive, so they are not walked
 * deeply), and the messages along getPrevious() for a bounded number of links.
 *
 * `argument_bytes` is the exact cost the converter billed for the failed
 * callback's own arguments, discharged as the call unwinds. It describes the
 * same values the head trace's first frame (the callback's) holds, so it
 * replaces that frame's shallow walk when larger rather than adding to it, and
 * only when that frame really carries an `args` key: under
 * zend.exception_ignore_args=1 the trace pins nothing and nothing is charged.
 * An estimate that errs low is acceptable; one a script can drive unbounded
 * is not, so every walk here has a fixed ceiling and the sums saturate.
 */
static size_t luaext_error_retained_cost(luaext_sandbox *sandbox, zend_object *exception,
										 size_t message_len, size_t argument_bytes)
{
	size_t cost = luaext_error_saturating_add(LUAEXT_ERROR_RETAINED_BASE, message_len);
	zend_object *current = exception;
	luaext_host_crossing crossing;

	/* Counted as a host frame as defence: the exception is still pending, so the engine
	 * runs no property hook here today, but releasing a result may run host PHP. */
	luaext_host_frame_enter(sandbox, &crossing);

	for (int link = 0; current != NULL && link <= LUAEXT_ERROR_RETAINED_PREVIOUS_LINKS; link++) {
		zend_class_entry *scope =
			instanceof_function(current->ce, zend_ce_error) ? zend_ce_error : zend_ce_exception;
		zval holder;
		zval *property;
		zend_object *next = NULL;

		if (link > 0) {
			zval message_holder;
			zval *message;

			ZVAL_UNDEF(&message_holder);
			message = zend_read_property_ex(scope, current, ZSTR_KNOWN(ZEND_STR_MESSAGE), true,
											&message_holder);

			if (message != NULL && Z_TYPE_P(message) == IS_STRING) {
				cost = luaext_error_saturating_add(
					cost,
					luaext_error_saturating_add(LUAEXT_ERROR_RETAINED_BASE, Z_STRLEN_P(message)));
			}

			zval_ptr_dtor(&message_holder);
		}

		/* The trace of the head exception and of each link pins its arguments. */
		ZVAL_UNDEF(&holder);
		property = zend_read_property_ex(scope, current, ZSTR_KNOWN(ZEND_STR_TRACE), true, &holder);

		if (property != NULL && Z_TYPE_P(property) == IS_ARRAY) {
			zval *frame;
			int frames = 0;

			ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(property), frame)
			{
				zval *arguments;

				if (frames++ >= LUAEXT_ERROR_RETAINED_TRACE_FRAMES) {
					break;
				}

				if (Z_TYPE_P(frame) != IS_ARRAY) {
					continue;
				}

				arguments = zend_hash_str_find(Z_ARRVAL_P(frame), "args", sizeof("args") - 1);

				if (arguments == NULL || Z_TYPE_P(arguments) != IS_ARRAY) {
					continue;
				}

				zval *argument;
				size_t frame_cost = 0;

				ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(arguments), argument)
				{
					frame_cost =
						luaext_error_saturating_add(frame_cost, LUAEXT_ERROR_RETAINED_ARG_ELEMENT);

					if (Z_TYPE_P(argument) == IS_STRING) {
						frame_cost = luaext_error_saturating_add(frame_cost, Z_STRLEN_P(argument));
					} else if (Z_TYPE_P(argument) == IS_ARRAY) {
						frame_cost = luaext_error_saturating_add(
							frame_cost,
							(size_t)zend_hash_num_elements(Z_ARRVAL_P(argument)) * sizeof(Bucket));
					}
				}
				ZEND_HASH_FOREACH_END();

				/* The callback's own frame: charge its arguments once. */
				if (link == 0 && frames == 1 && argument_bytes > frame_cost) {
					frame_cost = argument_bytes;
				}

				cost = luaext_error_saturating_add(cost, frame_cost);
			}
			ZEND_HASH_FOREACH_END();
		}

		zval_ptr_dtor(&holder);

		/* Walk to the previous exception, if any. */
		ZVAL_UNDEF(&holder);
		property =
			zend_read_property_ex(scope, current, ZSTR_KNOWN(ZEND_STR_PREVIOUS), true, &holder);

		if (property != NULL && Z_TYPE_P(property) == IS_OBJECT) {
			next = Z_OBJ_P(property);
		}

		/* `next` stays valid: the exception being measured owns the reference. */
		zval_ptr_dtor(&holder);
		current = next;
	}

	luaext_host_frame_leave(sandbox, &crossing);

	return cost;
}

/*
 * How a host exception travels from the raise to whoever delivers it.
 *
 * CHARGED: the userdata carries the object, billed (every catchable exception,
 * and a fatal outside a call, where the userdata is the only way to deliver).
 * VIA_LATCH: the per-call latch delivers it; the userdata keeps no object.
 * NONE: a fatal is already latched, which outranks every later value, so this
 * object can never reach the host and is released at once.
 */
typedef enum {
	LUAEXT_RETENTION_CHARGED,
	LUAEXT_RETENTION_VIA_LATCH,
	LUAEXT_RETENTION_NONE,
} luaext_error_retention;

/*
 * Bill the persistent copy of the message, which lives outside the Lua heap and
 * outside memory_limit. When the charge is refused the message is shortened and
 * charged again; if even that is refused it becomes the interned empty string,
 * which costs nothing, so no refused error ever pins uncharged malloc memory.
 * `full_length_refused` is set by a caller that already tried and failed to
 * charge the full-length message together with an object, so it starts at the
 * shortened one. Released in luaext_error_release_payload.
 */
static void luaext_error_charge_message(luaext_sandbox *sandbox, luaext_error_ud *error,
										bool full_length_refused)
{
	size_t persistent_cost = _ZSTR_STRUCT_SIZE(ZSTR_LEN(error->message));

	if (!full_length_refused && luaext_alloc_charge(sandbox, persistent_cost)) {
		error->retained_bytes = persistent_cost;
		return;
	}

	zend_string *shortened = error->message;

	if (ZSTR_LEN(shortened) > LUAEXT_ERROR_DEGRADED_MESSAGE_MAX) {
		shortened = zend_string_init(ZSTR_VAL(shortened), LUAEXT_ERROR_DEGRADED_MESSAGE_MAX, 1);
		zend_string_release(error->message);
		error->message = shortened;
	}

	persistent_cost = _ZSTR_STRUCT_SIZE(ZSTR_LEN(error->message));

	if (luaext_alloc_charge(sandbox, persistent_cost)) {
		error->retained_bytes = persistent_cost;
	} else {
		zend_string_release(error->message);
		error->message = ZSTR_EMPTY_ALLOC();
	}
}

/* What luaext_error_raise_from_exception() asks the protected push for. */
typedef struct {
	luaext_err_kind kind;
	bool fatal;
} luaext_error_push_request;

/*
 * The push, under lua_pcall: argument 1 is a luaext_error_push_request. Leaves the
 * error value (the userdata, or a plain string when there is no metatable) on top.
 */
static int luaext_error_push_protected(lua_State *L)
{
	const luaext_error_push_request *request;

	LUAEXT_INTERNAL_ONLY(L, 1);
	request = (const luaext_error_push_request *)lua_touserdata(L, 1);
	lua_settop(L, 0);
	(void)luaext_error_push(L, request->kind, request->fatal, "", 0);

	return 1;
}

/* Whether the pending exception is the engine's exit sentinel, which is not ours to clear. */
static bool luaext_error_exit_pending(void)
{
	return EG(exception) != NULL &&
		   (zend_is_unwind_exit(EG(exception)) || zend_is_graceful_exit(EG(exception)));
}

/*
 * Whether what is pending ends the call and must not be cleared: the exit sentinel
 * (clearing it would cancel the exit) or a fatal exception, one that is not a
 * RuntimeError (clearing it would let a script that catches the failure it was
 * dropped beside go on, and nobody would receive it).
 */
bool luaext_error_pending_is_final(void)
{
	return EG(exception) != NULL &&
		   (luaext_error_exit_pending() ||
			!instanceof_function(EG(exception)->ce, luaext_ce_runtime_error));
}

/*
 * Clear what is pending and a script may catch, running its destructors as host
 * code and draining what they leave behind, up to the bound used everywhere an
 * exception is dropped. Whether what is pending is final (luaext_error_pending_is_final)
 * is asked again before every clear, because the destructor of the one just cleared
 * can leave a fatal exception or an exit behind: that one is left pending where it
 * is. Returns true when what is pending afterwards is final; false with an exception
 * still pending means the bound was reached on catchable ones.
 */
bool luaext_error_drain_pending(luaext_sandbox *sandbox)
{
	for (int drain = 0; EG(exception) != NULL && drain <= LUAEXT_ERROR_DRAIN_LIMIT; drain++) {
		if (luaext_error_pending_is_final()) {
			return true;
		}

		luaext_host_exception_clear(sandbox);
	}

	return luaext_error_pending_is_final();
}

/*
 * Give back this frame's reference to the host exception, which is never the last one
 * released in the open: a destructor that throws would leave another exception pending
 * or, under an exit, replace the exit. The frame owns exactly one reference, taken
 * before the protected push, and this function consumes it:
 *   1. the exception is still the pending one: only the count drops, and the clear
 *      that follows does the last release;
 *   2. something else is pending (an exit, or an exception past the drain bound): the
 *      reference goes to the deferred queue, released at a drain, never on top of what
 *      is pending; the queue cannot fail or run anything here;
 *   3. nothing is pending: released as a host frame (luaext_host_zval_release).
 * Callers drain first, so 3 is the usual way. Called only with a sandbox: the protected
 * push that takes the reference exists only then.
 */
static void luaext_error_give_back(luaext_sandbox *sandbox, zend_object *exception)
{
	zval holder;

	if (EG(exception) == exception) {
		GC_DELREF(exception);
		return;
	}

	ZVAL_OBJ(&holder, exception);

	if (EG(exception) != NULL) {
		luaext_defer_zval(sandbox, &holder);
	} else {
		luaext_host_zval_release(sandbox, &holder);
	}
}

/*
 * Record a fatal host exception on the sandbox's latch directly, the way the
 * latch does for an error value, but with no Lua allocation: the caller has just
 * seen the push that would have made the value fail, and nothing script-side may
 * run between the host's failure and the latch, or the script could catch the
 * failure and go on. The latch takes its own reference to `exception`.
 */
static void luaext_error_latch_host_exception(luaext_sandbox *sandbox, zend_object *exception)
{
	zend_string *message = luaext_error_exception_message(sandbox, exception);
	size_t length = message != NULL ? MIN(ZSTR_LEN(message), LUAEXT_ERROR_SCRIPT_MESSAGE_MAX) : 0;

	sandbox->fatal.error.magic = LUAEXT_ERROR_MAGIC;
	sandbox->fatal.error.kind = (uint8_t)LUAEXT_ERR_ABORT;
	sandbox->fatal.error.fatal = true;
	sandbox->fatal.error.host_text = true;
	sandbox->fatal.error.message =
		zend_string_init(message != NULL ? ZSTR_VAL(message) : "", length, 1);
	sandbox->fatal.error.retained_bytes = 0;
	ZVAL_OBJ_COPY(&sandbox->fatal.error.php_exception, exception);
	sandbox->fatal.set = true;

	if (message != NULL) {
		zend_string_release(message);
	}
}

/*
 * Ends the call, past any pcall, for a final pending exception
 * (luaext_error_pending_is_final). An exit stays pending: PHP finishes it. A fatal
 * exception is latched as the call's first breach (the host receives that very
 * object; nothing is allocated in Lua first, and the latch's own reference means the
 * clear below runs no destructor of it). When an earlier breach holds the latch it is
 * what the host receives, and this exception stays pending to be chained beneath it
 * by the throw that delivers it. A fatal that itself arrives while the latch is held
 * never gets here: it is released at once (luaext_error_raise_from_exception) and is
 * not chained, by decision: chaining would keep it, and its destructor waiting, for as
 * long as the host keeps the first (a-second-fatal-in-a-call-is-never-retained.phpt).
 */
static ZEND_NORETURN void luaext_error_raise_final_pending(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);

	if (luaext_error_exit_pending()) {
		luaext_error_raise(L, LUAEXT_ERR_ABORT, true, "%s",
						   "the host ended the request from inside a callback");
	}

	if (luaext_fatal_latch_available(sandbox)) {
		luaext_error_latch_host_exception(sandbox, EG(exception));
		luaext_host_exception_clear(sandbox);
	}

	luaext_error_raise(L, LUAEXT_ERR_ABORT, true, "%s",
					   "a host exception ended the call while another failure was being reported");
}

/*
 * The protected push of the error value failed: Lua's error is on top of the
 * stack, and this frame owns one reference to `exception`. Settled here, in this
 * order, and never returns:
 *   1. the exit sentinel is pending: it is left alone and the abort is raised;
 *   2. a fatal is already latched (a finaliser's, a memory error): it is
 *      re-raised, with the host's exception still pending to be chained to it;
 *   3. the host's exception is fatal: it is latched here without allocating,
 *      then Lua's error is re-raised, so no boundary can catch it;
 *   4. the host's exception is catchable: it is cleared, and Lua's own error is
 *      the one that reaches the script.
 * Every exit gives the reference back before it raises. With no sandbox there is no latch
 * and nothing to clear against: Lua's error is simply re-raised.
 */
ZEND_NORETURN void luaext_error_raise_after_failed_push(lua_State *L, luaext_sandbox *sandbox,
														zend_object *exception, bool fatal)
{
	if (luaext_error_pending_is_final()) {
		luaext_error_give_back(sandbox, exception);
		luaext_error_raise_final_pending(L);
	}

	if (sandbox == NULL || sandbox->fatal.set) {
		luaext_error_give_back(sandbox, exception);
		lua_error(L);
		ZEND_UNREACHABLE();
	}

	if (fatal && luaext_fatal_latch_available(sandbox)) {
		luaext_error_latch_host_exception(sandbox, exception);

		(void)luaext_error_drain_pending(sandbox);
		luaext_error_give_back(sandbox, exception);
		(void)luaext_error_drain_pending(sandbox);

		if (luaext_error_pending_is_final()) {
			luaext_error_raise_final_pending(L);
		}

		lua_error(L);
		ZEND_UNREACHABLE();
	}

	(void)luaext_error_drain_pending(sandbox);
	luaext_error_give_back(sandbox, exception);
	(void)luaext_error_drain_pending(sandbox);

	if (luaext_error_pending_is_final()) {
		luaext_error_raise_final_pending(L);
	}

	lua_error(L);
	ZEND_UNREACHABLE();
}

/*
 * The protected push succeeded; this frame owns one reference to `exception`.
 * The finalisers it ran can have taken, cleared or replaced the pending exception
 * (rule 5): whatever else is pending is drained, the sentinel is looked for again
 * (and wins), and only then is the original put back, the reference becoming the
 * pending exception's. If something else stays pending past the drain bound the
 * original is given up and the failure is raised as it stands.
 */
static void luaext_error_restore_pending(lua_State *L, luaext_sandbox *sandbox,
										 zend_object *exception, bool fatal)
{
	if (EG(exception) == exception) {
		GC_DELREF(exception);
		return;
	}

	if (EG(exception) != NULL) {
		(void)luaext_error_drain_pending(sandbox);
	}

	if (EG(exception) != NULL) {
		bool final_pending = luaext_error_pending_is_final();

		luaext_error_give_back(sandbox, exception);

		if (final_pending) {
			luaext_error_raise_final_pending(L);
		}

		luaext_error_raise(L, fatal ? LUAEXT_ERR_ABORT : LUAEXT_ERR_RUNTIME, fatal, "%s",
						   "a host callback failed and its exception was replaced");
	}

	zend_throw_exception_internal(exception);
}

ZEND_COLD ZEND_NORETURN void luaext_error_raise_from_exception(lua_State *L)
{
	zend_object *exception = EG(exception);
	zend_string *message;
	luaext_error_ud *error;
	bool fatal;
	bool latched;
	luaext_sandbox *sandbox;
	luaext_error_retention retention;
	size_t retained_cost;
	size_t message_length = 0;
	size_t argument_bytes = 0;

	luaext_error_assert_may_raise(L);

	/*
	 * One-shot on every path: the count belongs to the callback that just
	 * failed, so it is taken before the exit-sentinel and NULL branches too.
	 * A graceful exit (a Fiber destroyed inside a callback) leaves the
	 * sandbox alive, and a count left behind would be billed to the next,
	 * unrelated raise.
	 */
	{
		luaext_sandbox *failed_owner = LUAEXT_SB(L);

		if (failed_owner != NULL) {
			argument_bytes = failed_owner->failed_call_argument_bytes;
			failed_owner->failed_call_argument_bytes = 0;
		}
	}

	/*
	 * exit() IS A PENDING EXCEPTION THAT IS NOT A THROWABLE.
	 *
	 * When a host callback calls exit() or die() from inside an internal call,
	 * PHP does not bail out through this frame -- it cannot, because an internal
	 * function is on the stack. It sets EG(exception) to a sentinel built by
	 * zend_create_unwind_exit(), whose only job is to unwind the VM, and which
	 * implements nothing.
	 *
	 * It must not be treated as a host exception. Retaining it on the Lua error
	 * value and re-throwing it fails with "Cannot throw objects that do not
	 * implement Throwable", and clearing it with zend_clear_exception() below
	 * would cancel the exit, so the host would not exit.
	 *
	 * So: unwind Lua, because the interpreter cannot be left mid-call, but leave
	 * the sentinel exactly where it is. luaext_error_throw_from_lua() sees it
	 * still pending and declines to convert it, Sandbox::eval() does
	 * RETURN_THROWS(), and PHP finishes the exit it started.
	 */
	if (exception != NULL && (zend_is_unwind_exit(exception) || zend_is_graceful_exit(exception))) {
		luaext_error_raise(L, LUAEXT_ERR_ABORT, true, "%s",
						   "the host ended the request from inside a callback");
	}

	if (exception == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false, "%s",
						   "a host callback failed without reporting an exception");
	}

	/*
	 * The contract the whole PHP-callback boundary rests on. A RuntimeError is
	 * the host saying "the script is meant to handle this", so it stays
	 * catchable. Anything else — a TypeError in the callback, a database driver
	 * failing, an engine Error — is not the script's to swallow.
	 */
	fatal = !instanceof_function(exception->ce, luaext_ce_runtime_error);

	/*
	 * PUSH FIRST, WITH NO MESSAGE.
	 *
	 * The push allocates a userdata, and any Lua allocation can run a collector
	 * step and with it a __gc finaliser. A finaliser that raises a fatal latches
	 * it, and GCTM then re-throws instead of warning, so the push can longjmp out
	 * of this frame. Whatever this frame owns at that moment is lost, so a held
	 * refcounted message (uncapped, up to the host's whole text) would leak once
	 * per call. So nothing refcounted is held across the push: the message,
	 * the retention class and the charge are all decided after it. What can still
	 * raise afterwards (the no-userdata fallback's push, the drain's exit re-raise)
	 * does so only once this frame has given up everything it owns.
	 */
	sandbox = LUAEXT_SB(L);

	/*
	 * The push can run a finaliser, and a finaliser can call the host: whatever
	 * that does with the pending exception (take it into an error value of its
	 * own, clear it, replace it) must not leave `exception` pointing at freed
	 * memory. So this frame holds a reference of its own across the push, and the
	 * push runs protected so that the reference is given back whether it returns
	 * or raises. What happens to the exception afterwards is settled in one place
	 * for each outcome (luaext_error_raise_after_failed_push and
	 * luaext_error_restore_pending). Everything past that uses `exception` and owns
	 * nothing else. With no sandbox nothing can run in the push, so it is plain.
	 */
	if (sandbox == NULL) {
		error = luaext_error_push(L, fatal ? LUAEXT_ERR_ABORT : LUAEXT_ERR_RUNTIME, fatal, "", 0);
	} else {
		luaext_error_push_request request;
		const void *armed;
		int status;

		request.kind = fatal ? LUAEXT_ERR_ABORT : LUAEXT_ERR_RUNTIME;
		request.fatal = fatal;

		GC_ADDREF(exception);

		if (!lua_checkstack(L, 3)) {
			GC_DELREF(exception);
			luaext_error_raise(L, LUAEXT_ERR_MEMORY, true, "%s",
							   "no stack to describe a host failure");
		}

		lua_pushcfunction(L, luaext_error_push_protected);
		lua_pushlightuserdata(L, &request);
		armed = luaext_internal_arm(sandbox, &request);
		status = lua_pcall(L, 1, 1, 0);
		luaext_internal_disarm(sandbox, armed);

		if (status != LUA_OK) {
			luaext_error_raise_after_failed_push(L, sandbox, exception, fatal);
		}

		luaext_error_restore_pending(L, sandbox, exception, fatal);
		error = luaext_error_payload(L, -1);
	}

	/*
	 * Decided by the class alone, never by what the message turns out to hold: an
	 * empty one is the host's too, and so is one the later steps shorten or drop.
	 */
	if (error != NULL) {
		error->host_text = fatal;
	}

	message = luaext_error_exception_message(sandbox, exception);

	if (message != NULL) {
		message_length = ZSTR_LEN(message);
	}

	if (error != NULL) {
		/* Persistent and capped: the script-visible text, replacing the empty one. */
		size_t kept_length = MIN(message_length, LUAEXT_ERROR_SCRIPT_MESSAGE_MAX);

		if (kept_length > 0) {
			zend_string_release(error->message);
			error->message = zend_string_init(ZSTR_VAL(message), kept_length, 1);
		}
	} else {
		/*
		 * No metatable, or the state is closing: the top of the stack is a plain
		 * empty string. Copy the capped text out before releasing, then replace it;
		 * the push below may raise, and by then this frame owns nothing.
		 */
		char plain[LUAEXT_ERROR_SCRIPT_MESSAGE_MAX];
		size_t plain_length = MIN(message_length, sizeof(plain));

		if (fatal) {
			/* No payload to mark: the string is all the script can get, and the
			 * exception stays pending for the host. */
			plain_length = sizeof(LUAEXT_ERROR_HOST_TEXT_GENERIC) - 1;
			memcpy(plain, LUAEXT_ERROR_HOST_TEXT_GENERIC, plain_length);
		} else if (plain_length > 0) {
			memcpy(plain, ZSTR_VAL(message), plain_length);
		}

		if (message != NULL) {
			zend_string_release(message);
			message = NULL;
		}

		lua_pop(L, 1);
		lua_pushlstring(L, plain, plain_length);
	}

	if (message != NULL) {
		zend_string_release(message);
	}

	/*
	 * Classified after the push, because the push can run a finaliser that
	 * latches a fatal of its own. Only a retention that keeps the object on the
	 * error value is billed for it.
	 */
	retention = !fatal									   ? LUAEXT_RETENTION_CHARGED
				: luaext_fatal_latch_available(sandbox)	   ? LUAEXT_RETENTION_VIA_LATCH
				: (sandbox != NULL && sandbox->in_lua > 0) ? LUAEXT_RETENTION_NONE
														   : LUAEXT_RETENTION_CHARGED;
	retained_cost =
		retention != LUAEXT_RETENTION_CHARGED
			? 0
			: luaext_error_retained_cost(sandbox, exception, message_length, argument_bytes);

	if (error != NULL) {
		bool retain = false;

		/*
		 * Retain the object, not its text: this is the whole reason the host
		 * gets its own exception class back on the other side rather than a
		 * plain string.
		 *
		 * Who delivers decides who keeps it. A catchable exception is carried by
		 * the userdata and charged against the sandbox's memory limit (message,
		 * trace arguments, previous chain), so a script that keeps many errors
		 * alive exhausts its own budget rather than the host's; when the charge
		 * is refused the error degrades to a plain error: the capped message,
		 * no object. A fatal exception is delivered by the per-call latch, which
		 * takes its own reference below, so the error value a script can stash
		 * keeps only its charged message. A fatal arriving while one is already
		 * latched can never be delivered and is dropped. A fatal outside a call
		 * has no latch: the userdata is the sole carrier, so it is billed like a
		 * catchable one rather than trusted; no test entry point reaches that case
		 * today.
		 */
		if (sandbox == NULL) {
			retain = true;
		} else if (retention == LUAEXT_RETENTION_CHARGED) {
			size_t persistent_cost = _ZSTR_STRUCT_SIZE(ZSTR_LEN(error->message));
			size_t total_cost = luaext_error_saturating_add(retained_cost, persistent_cost);

			/* Only while the ledger stays out of the last eighth of the limit: objects
			 * the errors keep must not fill the budget to its last byte, or the
			 * degraded errors that are meant to follow have nothing left. The same
			 * goes for PHP's own memory_limit, which memoryBytes may exceed or not
			 * set at all; the slack keeps the next host call's own check passing. */
			if (luaext_alloc_within_reserve(sandbox, total_cost) &&
				luaext_alloc_host_headroom(total_cost + LUAEXT_ERROR_HOST_HEADROOM_SLACK) &&
				luaext_alloc_charge(sandbox, total_cost)) {
				error->retained_bytes = total_cost;
				retain = true;
			} else {
				/* Degrade: no object, a short message that is itself charged. */
				luaext_error_charge_message(sandbox, error, true);
			}
		} else {
			luaext_error_charge_message(sandbox, error, false);
			retain = retention == LUAEXT_RETENTION_VIA_LATCH;
		}

		if (retain) {
			ZVAL_OBJ(&error->php_exception, exception);
			GC_ADDREF(exception);

			/* From here the error travels as a Lua value. */
			luaext_host_exception_clear(sandbox);
		} else {
			/*
			 * The object is dropped, and released right here so its memory
			 * (possibly megabytes of message and trace the budget could not
			 * afford) is never pinned: deferring it would keep that uncharged
			 * memory alive until the next callback window, per raise.
			 *
			 * Releasing can run user code -- the exception's own __destruct,
			 * or one on an object it owns through getPrevious() or a
			 * property. A destructor that throws would leave EG(exception)
			 * pending while lua_error() raises a catchable error, so the
			 * script's next host call would be skipped. Drain whatever the
			 * release left pending; the failure being raised already reports
			 * this call as failed, so a catchable exception from a destructor is
			 * dropped with the one it outlived. The drain is bounded so destructors
			 * that keep throwing cannot loop here forever: past
			 * LUAEXT_ERROR_DRAIN_LIMIT the next exception is left pending and
			 * surfaces from the call like any other uncleared host exception.
			 */
			luaext_host_exception_clear(sandbox);

			/*
			 * A destructor that called exit() leaves PHP's unwind sentinel
			 * pending. Clearing it would cancel the exit, so the drain stops at
			 * it and leaves it where it is. It stops at a fatal exception too,
			 * which the script must not outlive.
			 */
			for (int drain = 0; EG(exception) != NULL && drain < LUAEXT_ERROR_DRAIN_LIMIT &&
								!luaext_error_pending_is_final();
				 drain++) {
				luaext_host_exception_clear(sandbox);
			}

			/* Route it as the exit case above does: a fatal abort, so the script
			 * cannot pcall its way past the exit the host asked for or past the
			 * fatal exception, which is what the host then receives. */
			if (luaext_error_pending_is_final()) {
				luaext_error_raise_final_pending(L);
			}
		}
	}

	/*
	 * No error value to carry it (its metatable is gone, or the state is closing): a fatal
	 * exception goes to the latch all the same, as when the push fails, and is cleared from
	 * the engine, so the script cannot catch it and the host receives the original object.
	 * A catchable one deliberately stays pending: with no value to retain it on, leaving it
	 * in flight at least chains it onto whatever this unwind eventually throws instead of
	 * discarding it.
	 */
	if (error == NULL && fatal && luaext_fatal_latch_available(sandbox)) {
		luaext_error_latch_host_exception(sandbox, exception);
		luaext_host_exception_clear(sandbox);
	}

	latched = luaext_fatal_latch_top(L);

	if (retention == LUAEXT_RETENTION_VIA_LATCH && latched && error != NULL &&
		Z_TYPE(error->php_exception) == IS_OBJECT) {
		/* The latch took its own reference above; this one only pins the object
		 * (and everything its trace holds) for as long as the script keeps the value.
		 * Dropping it cannot run a destructor, because the latch still owns one.
		 * Only done when the latch really took the object: otherwise this userdata
		 * holds the sole reference and keeps it. */
		LUAEXT_ASSERT(GC_REFCOUNT(Z_OBJ(error->php_exception)) > 1);
		GC_DELREF(Z_OBJ(error->php_exception));
		ZVAL_UNDEF(&error->php_exception);
	}

	lua_error(L);
	ZEND_UNREACHABLE();
}

/*
 * The raise behind the patched ldebug.c's withheld-feature classification.
 *
 * Fatal on purpose: a script cannot pcall its way into discovering policy by
 * probing calls, exactly as it cannot pcall past a limit. Kept here rather
 * than in the patch so the vendored tree stays free of the error subsystem's
 * internals; the longjmp discipline is luaG_runerror's own -- the caller was
 * about to raise anyway and owns nothing.
 */
ZEND_COLD ZEND_NORETURN void luaext_raise_withheld(lua_State *L, const char *name,
												   const char *capability)
{
	luaext_error_raise(L, LUAEXT_ERR_FEATURE, true,
					   "The script used %s, which needs the %s capability this sandbox was not "
					   "granted",
					   name, capability);
	ZEND_UNREACHABLE();
}

/*
 * The pair behind the patched lstring.c's string-length gate (vendored patch
 * 0011). The reader answers with the policy ceiling; the raise refuses.
 */
size_t luaext_string_limit(lua_State *L)
{
	const luaext_sandbox *sandbox = LUAEXT_SB(L);

	return sandbox != NULL ? sandbox->policy.limits.max_string_length : 0;
}

/*
 * Catchable: nothing was allocated
 * and nothing is held, so a script that pcalls this and retries smaller has
 * defeated nothing.
 *
 * THE MESSAGE MUST STAY UNDER LUAI_MAXSHORTLEN (40) BYTES. The error value
 * proper carries it as a zend_string, but luaext_error_push() falls back to
 * lua_pushlstring() when the state is closing or the metatable never
 * arrived -- and a fallback message long enough to be a Lua LONG string
 * would re-enter the very gate that is raising. Short strings never visit
 * the gate, so a sub-40-byte message is recursion-proof by construction.
 */
ZEND_COLD ZEND_NORETURN void luaext_raise_string_too_long(lua_State *L, size_t len)
{
	(void)len;

	luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false, "%s",
					   "string exceeds Limits::$maxStringLength");
	ZEND_UNREACHABLE();
}

/* -------------------------------------------------------------------------
 * Identifying our errors
 * ---------------------------------------------------------------------- */

bool luaext_error_is_ours(lua_State *L, int index)
{
	/*
	 * Full userdata, size, box magic, sandbox and a live payload. The metatable is not part of
	 * the proof: a script can remove it from the registry or replace it on the value, and a
	 * value the extension raised would then no longer be recognised, a fatal one included.
	 */
	return luaext_error_payload(L, index) != NULL;
}

bool luaext_error_is_fatal(lua_State *L, int index)
{
	const luaext_error_ud *error = luaext_error_payload(L, index);

	return error != NULL && error->fatal;
}

/* -------------------------------------------------------------------------
 * Capturing a traceback
 * ---------------------------------------------------------------------- */

/*
 * True while walking the frames this subsystem itself put on the stack.
 *
 * Found rather than counted: the handler runs the capture inside a nested
 * protected call, and hard-coding how many frames that adds would be a silent
 * off-by-one the day the arrangement changes.
 */
static bool luaext_error_is_own_frame(lua_State *L, lua_Debug *frame)
{
	lua_CFunction function;

	lua_getinfo(L, "f", frame);
	function = lua_tocfunction(L, -1);
	lua_pop(L, 1);

	return function == luaext_error_capture || function == luaext_error_traceback_handler;
}

/*
 * Integer keys of one frame table in the traceback kept on an error value.
 */
enum luaext_trace_field {
	LUAEXT_TRACE_SOURCE = 1,
	LUAEXT_TRACE_WHAT,
	LUAEXT_TRACE_CURRENT_LINE,
	LUAEXT_TRACE_NAME,
	LUAEXT_TRACE_NAME_WHAT,
	LUAEXT_TRACE_LINE_DEFINED,
};

/*
 * Record the erroring stack on the error value, innermost frame first, in the
 * shape LuaThrowable::getLuaTrace() documents.
 *
 * Kept as a Lua table in uservalue 1 rather than as C memory: it is then plain
 * garbage-collected data with no ownership to get wrong on an unwind path.
 */
static void luaext_error_attach_trace(lua_State *L, int error_index)
{
	lua_Debug frame;
	int level = 0;
	int captured = 0;

	error_index = lua_absindex(L, error_index);

	/*
	 * An error re-raised across a coroutine boundary passes here twice; the
	 * first traceback is the one taken where the failure happened.
	 */
	if (lua_getiuservalue(L, error_index, 1) != LUA_TNIL) {
		lua_pop(L, 1);
		return;
	}

	lua_pop(L, 1);

	while (lua_getstack(L, level, &frame) && luaext_error_is_own_frame(L, &frame)) {
		level++;
	}

	lua_newtable(L);

	while (captured < LUAEXT_ERROR_TRACE_FRAMES && lua_getstack(L, level, &frame)) {
		lua_getinfo(L, "Slnt", &frame);

		lua_createtable(L, 6, 0);

		/*
		 * Integer keys, not names: the host reads the frame back outside any
		 * protected call, where a name that is not already interned would have
		 * to be allocated, and a refused allocation there reaches the panic
		 * handler. A raw integer lookup allocates nothing.
		 *
		 * short_src, not source: the raw source of a chunk loaded from a string
		 * is the script text itself, and a traceback is not the place to hand
		 * the host a megabyte of it.
		 */
		lua_pushstring(L, frame.short_src);
		lua_rawseti(L, -2, LUAEXT_TRACE_SOURCE);

		lua_pushstring(L, frame.what != NULL ? frame.what : "");
		lua_rawseti(L, -2, LUAEXT_TRACE_WHAT);

		lua_pushinteger(L, frame.currentline);
		lua_rawseti(L, -2, LUAEXT_TRACE_CURRENT_LINE);

		if (frame.name != NULL) {
			lua_pushstring(L, frame.name);
			lua_rawseti(L, -2, LUAEXT_TRACE_NAME);
		}

		lua_pushstring(L, frame.namewhat != NULL ? frame.namewhat : "");
		lua_rawseti(L, -2, LUAEXT_TRACE_NAME_WHAT);

		lua_pushinteger(L, frame.linedefined);
		lua_rawseti(L, -2, LUAEXT_TRACE_LINE_DEFINED);

		lua_rawseti(L, -2, ++captured);
		level++;
	}

	lua_setiuservalue(L, error_index, 1);
}

/*
 * The part of the message handler that is allowed to fail. Runs inside a nested
 * protected call so that failing costs a traceback and nothing else.
 */
static int luaext_error_capture(lua_State *L)
{
	luaL_checkstack(L, 8, "luaext: no stack for a traceback");

	if (luaext_error_is_ours(L, 1)) {
		lua_pushvalue(L, 1);
	} else {
		size_t length = 0;
		const char *message;

		/*
		 * Nothing assumes a string. Lua 5.5 substitutes one for a nil error
		 * object, but a script can still raise a table, a number, or a value
		 * whose __tostring misbehaves — which is exactly why this runs
		 * protected.
		 */
		message = luaL_tolstring(L, 1, &length);

		/*
		 * Whatever __tostring returned is the script's, and luaext_error_push()
		 * copies it into a persistent allocation that is billed to the sandbox's
		 * memory ledger when the error is made. Keeping a bounded prefix is what
		 * stops one error from taking megabytes of the budget the host set.
		 */
		if (length > LUAEXT_ERROR_SCRIPT_MESSAGE_MAX) {
			length = LUAEXT_ERROR_SCRIPT_MESSAGE_MAX;
		}

		if (luaext_error_push(L, LUAEXT_ERR_RUNTIME, false, message, length) == NULL) {
			return 1;
		}

		lua_remove(L, -2);
	}

	luaext_error_attach_trace(L, -1);

	return 1;
}

int luaext_error_traceback_handler(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	size_t saved_limit = 0;
	bool lifted = false;

	if (lua_gettop(L) == 0) {
		lua_pushnil(L);
	}

	/*
	 * Reporting that a script ran out of memory must not itself fail for want
	 * of memory, so the ceiling is raised by a fixed headroom for the duration
	 * -- raised, not removed: luaL_tolstring() below runs the error value's own
	 * __tostring, and that is script code. See LUAEXT_ERROR_REPORT_HEADROOM.
	 *
	 * A sandbox that is already unlimited stays unlimited; there is nothing to
	 * grant and nothing to restore.
	 *
	 * The allocator subsystem owns luaext_alloc.c; this deliberately writes the
	 * field rather than calling luaext_alloc_set_limit(), because that call is
	 * also where GC re-tuning lives and re-tuning the collector in the middle of
	 * an unwind is not something this path should be doing.
	 */
	if (sandbox != NULL && sandbox->alloc.limit != 0) {
		saved_limit = sandbox->alloc.limit;

		sandbox->alloc.limit = saved_limit > SIZE_MAX - LUAEXT_ERROR_REPORT_HEADROOM
								   ? SIZE_MAX
								   : saved_limit + LUAEXT_ERROR_REPORT_HEADROOM;
		lifted = true;
	}

	/*
	 * Everything that can fail runs inside the nested protected call, so the
	 * ceiling is always restored. lua_pcall catches even an error raised while
	 * handling this error, and every operation outside it — gettop, pushing nil,
	 * checkstack, pushing a light C function, pushvalue, replace, settop —
	 * allocates nothing and cannot raise.
	 */
	if (lua_checkstack(L, 4)) {
		lua_pushcfunction(L, luaext_error_capture);
		lua_pushvalue(L, 1);

		if (lua_pcall(L, 1, 1, 0) == LUA_OK) {
			lua_replace(L, 1);
		} else {
			/*
			 * A secondary failure is noise -- unless it was a breach, in which case
			 * luaext_error_raise() or the memory hook has already latched it and
			 * luaext_error_throw_from_lua() reports the latch, not this value.
			 */
			lua_pop(L, 1);
		}
	}

	if (lifted) {
		sandbox->alloc.limit = saved_limit;
	}

	lua_settop(L, 1);

	return 1;
}

/* -------------------------------------------------------------------------
 * Surfacing the traceback to PHP
 * ---------------------------------------------------------------------- */

/*
 * Read one string field of a frame table into the PHP frame under `name`.
 *
 * Runs outside any protected call, so it only raw-reads an integer key and
 * only takes a value that is already a string: lua_tolstring on a number would
 * convert it in place and allocate.
 */
static void luaext_error_copy_string_field(lua_State *L, int frame_index,
										   enum luaext_trace_field field, const char *name,
										   zval *target, bool nullable)
{
	if (lua_rawgeti(L, frame_index, field) == LUA_TSTRING) {
		size_t length = 0;
		const char *value = lua_tolstring(L, -1, &length);

		add_assoc_stringl(target, name, value, length);
	} else if (nullable) {
		add_assoc_null(target, name);
	} else {
		add_assoc_string(target, name, "");
	}

	lua_pop(L, 1);
}

/* Read one integer field of a frame table; anything but a number reads as 0. */
static void luaext_error_copy_long_field(lua_State *L, int frame_index,
										 enum luaext_trace_field field, const char *name,
										 zval *target)
{
	zend_long value = 0;

	if (lua_rawgeti(L, frame_index, field) == LUA_TNUMBER) {
		value = (zend_long)lua_tointeger(L, -1);
	}

	add_assoc_long(target, name, value);
	lua_pop(L, 1);
}

void luaext_error_trace_to_zval(lua_State *L, int index, zval *out)
{
	int position;

	ZVAL_NULL(out);

	if (!luaext_error_is_ours(L, index) || !lua_checkstack(L, 4)) {
		return;
	}

	index = lua_absindex(L, index);

	if (lua_getiuservalue(L, index, 1) != LUA_TTABLE) {
		lua_pop(L, 1);
		return;
	}

	array_init(out);

	for (position = 1;; position++) {
		zval php_frame;
		int frame_index;

		if (lua_rawgeti(L, -1, position) != LUA_TTABLE) {
			lua_pop(L, 1);
			break;
		}

		frame_index = lua_gettop(L);

		array_init_size(&php_frame, 6);
		luaext_error_copy_string_field(L, frame_index, LUAEXT_TRACE_SOURCE, "source", &php_frame,
									   false);
		luaext_error_copy_string_field(L, frame_index, LUAEXT_TRACE_WHAT, "what", &php_frame,
									   false);
		luaext_error_copy_long_field(L, frame_index, LUAEXT_TRACE_CURRENT_LINE, "currentLine",
									 &php_frame);
		luaext_error_copy_string_field(L, frame_index, LUAEXT_TRACE_NAME, "name", &php_frame, true);
		luaext_error_copy_string_field(L, frame_index, LUAEXT_TRACE_NAME_WHAT, "nameWhat",
									   &php_frame, false);
		luaext_error_copy_long_field(L, frame_index, LUAEXT_TRACE_LINE_DEFINED, "lineDefined",
									 &php_frame);

		add_next_index_zval(out, &php_frame);
		lua_pop(L, 1);
	}

	lua_pop(L, 1);
}

/* -------------------------------------------------------------------------
 * Throwing into PHP
 * ---------------------------------------------------------------------- */

/*
 * The property slot behind one of the two context keys, or NULL for an
 * exception class that does not carry them. Private properties live in their
 * DECLARING class's properties_info under their plain name; every concrete
 * exception descends from exactly one of the two roots, so the root decides
 * the offset.
 */
static zval *luaext_error_context_slot(zend_object *exception, const char *key, size_t key_len)
{
	zend_class_entry *base;
	const zend_property_info *info;

	if (instanceof_function(exception->ce, luaext_ce_lua_exception)) {
		base = luaext_ce_lua_exception;
	} else if (instanceof_function(exception->ce, luaext_ce_lua_logic_exception)) {
		base = luaext_ce_lua_logic_exception;
	} else {
		return NULL;
	}

	info = zend_hash_str_find_ptr(&base->properties_info, key, key_len);

	if (info == NULL) {
		return NULL;
	}

	return OBJ_PROP(exception, info->offset);
}

/* Consumes `value`: its reference moves into the slot, or is released. */
static void luaext_error_store(zend_object *exception, const char *key, size_t key_len, zval *value)
{
	zval *slot = luaext_error_context_slot(exception, key, key_len);

	if (slot == NULL) {
		zval_ptr_dtor(value);
		return;
	}

	zval_ptr_dtor(slot);
	ZVAL_COPY_VALUE(slot, value);
}

static zval *luaext_error_fetch(zend_object *exception, const char *key, size_t key_len)
{
	zval *slot = luaext_error_context_slot(exception, key, key_len);

	/* The declared default is null, so null IS "never attached". */
	if (slot == NULL || Z_ISUNDEF_P(slot) || Z_TYPE_P(slot) == IS_NULL) {
		return NULL;
	}

	return slot;
}

/*
 * Attach the Lua context to a thrown exception. Consumes `trace`.
 */
static void luaext_error_attach(zend_object *exception, luaext_sandbox *sandbox, zval *trace)
{
	if (!instanceof_function(exception->ce, luaext_ce_lua_throwable)) {
		/*
		 * A host exception of an unrelated class is rethrown exactly as it was.
		 * It has no accessor that could report a Lua traceback, and hanging one
		 * off it would show up nowhere but var_dump.
		 */
		zval_ptr_dtor(trace);
		ZVAL_UNDEF(trace);
		return;
	}

	luaext_error_store(exception, LUAEXT_KEY_TRACE, LUAEXT_KEY_TRACE_LEN, trace);
	ZVAL_UNDEF(trace);

	if (sandbox != NULL && !sandbox->closed) {
		zval owner;

		ZVAL_OBJ_COPY(&owner, &sandbox->std);
		luaext_error_store(exception, LUAEXT_KEY_SANDBOX, LUAEXT_KEY_SANDBOX_LEN, &owner);
	}
}

/*
 * The name Lua would DISPLAY for a chunk, which is what its messages are
 * prefixed with and what a traceback frame's `source` holds.
 *
 * Lua's own luaO_chunkid: '=' means "use the rest verbatim", '@' means "a file
 * name", and anything else is source text it wraps as [string "..."]. Only the
 * first two produce a prefix we can match against a message, so the third
 * reports no name rather than a guessed one.
 */
static const char *luaext_error_display_chunk_name(const char *chunk_name)
{
	if (chunk_name == NULL) {
		return NULL;
	}

	if (chunk_name[0] == '=' || chunk_name[0] == '@') {
		return chunk_name + 1;
	}

	return NULL;
}

/*
 * The line a compile error names, from the message Lua produced.
 *
 * Its format is "<display name>:<line>: <what went wrong>", so the known name
 * is stripped rather than searching for the first ':' -- a chunk name may
 * contain one, and splitting on it would read the wrong number or none at all.
 *
 * Returns 0 when the message is not in that shape, which is the honest answer
 * for the errors that have no line: the maxSourceBytes refusal is a SyntaxError
 * about a limit, and inventing line 1 for it would be worse than saying nothing.
 */
static zend_long luaext_error_line_from_message(const char *message, const char *display_name)
{
	size_t name_len;
	const char *cursor;
	zend_long line = 0;

	if (message == NULL || display_name == NULL) {
		return 0;
	}

	name_len = strlen(display_name);

	if (name_len == 0 || strncmp(message, display_name, name_len) != 0 ||
		message[name_len] != ':') {
		return 0;
	}

	cursor = message + name_len + 1;

	if (*cursor < '0' || *cursor > '9') {
		return 0;
	}

	while (*cursor >= '0' && *cursor <= '9') {
		/* A line number past this is a malformed message, not a real line. */
		if (line > (ZEND_LONG_MAX - 9) / 10) {
			return 0;
		}

		line = line * 10 + (*cursor - '0');
		cursor++;
	}

	/* The digits must actually be the line field, not the start of the text. */
	return *cursor == ':' ? line : 0;
}

/*
 * Give a compile failure the context a runtime failure already carries.
 *
 * A syntax error has no traceback, because the chunk never ran -- so the error
 * value is a bare string, luaext_error_trace_to_zval finds nothing, and
 * getLuaLine()/getChunkName() both answer null. That left the single most
 * useful line number in the whole extension reachable only by parsing
 * getMessage() in userland.
 *
 * The frame is synthesised on the PHP side rather than in Lua: there is no
 * stack to walk, and the shape is the one the capture path emits, so
 * getLuaTrace(), getLuaTraceAsString() and the serialization validator all read
 * it without a special case. `what` is "main" and not "C" -- luaext_this_lua_frame
 * skips C frames, and a frame it skips would report nothing.
 */
void luaext_error_attach_compile_context(const char *chunk_name)
{
	zend_object *exception = EG(exception);
	const char *display_name;
	const zval *message;
	const zval *existing;
	zval frame;
	zval trace;

	if (exception == NULL || !instanceof_function(exception->ce, luaext_ce_lua_throwable)) {
		return;
	}

	/*
	 * Never clobber a real traceback. Loading bytecode can fail inside a chunk
	 * that did run, and that trace is the better one.
	 *
	 * Tested for an ARRAY rather than mere presence: the attach path stores the
	 * result of luaext_error_trace_to_zval unconditionally, and that is a null
	 * zval when there was no stack to walk -- so the key is always there by the
	 * time this runs, and a presence check would decline every single time.
	 */
	existing = luaext_error_fetch(exception, LUAEXT_KEY_TRACE, LUAEXT_KEY_TRACE_LEN);

	if (existing != NULL && Z_TYPE_P(existing) == IS_ARRAY) {
		return;
	}

	display_name = luaext_error_display_chunk_name(chunk_name);

	if (display_name == NULL) {
		return;
	}

	/* A real scratch, not NULL: the class here is whatever the host threw,
	 * and a hooked $message materialises through the last argument. */
	{
		zval message_holder;

		ZVAL_UNDEF(&message_holder);
		message = zend_read_property_ex(exception->ce, exception, ZSTR_KNOWN(ZEND_STR_MESSAGE),
										true, &message_holder);

		array_init_size(&frame, 6);
		add_assoc_string(&frame, "source", display_name);
		add_assoc_string(&frame, "what", "main");
		add_assoc_long(&frame, "currentLine",
					   (message != NULL && Z_TYPE_P(message) == IS_STRING)
						   ? luaext_error_line_from_message(Z_STRVAL_P(message), display_name)
						   : 0);

		zval_ptr_dtor(&message_holder);
	}

	add_assoc_null(&frame, "name");
	add_assoc_string(&frame, "nameWhat", "");
	add_assoc_long(&frame, "lineDefined", 0);

	array_init_size(&trace, 1);
	add_next_index_zval(&trace, &frame);

	luaext_error_store(exception, LUAEXT_KEY_TRACE, LUAEXT_KEY_TRACE_LEN, &trace);
}

static zend_class_entry *luaext_error_class_for(const luaext_error_ud *error, int status)
{
	zend_class_entry *ce;

	if (error == NULL) {
		/*
		 * Errors Lua raised itself, where the status is the only classification
		 * available: the value is a bare string the interpreter produced.
		 */
		switch (status) {
		case LUA_ERRSYNTAX:
			return luaext_ce_syntax_error;
		case LUA_ERRMEM:
			return luaext_ce_memory_limit_error;
		default:
			/*
			 * LUA_ERRERR is among them, on purpose. The handler over a call is ours, and
			 * whatever of its work can raise (building the trace, the error value's
			 * __tostring) runs in a protected call of its own, so the one way it fails is
			 * that too little C stack was left to run it (see luaext_cstack.c): an
			 * ordinary error of the script's, whose description could not be made. It
			 * is a catchable RuntimeError, latches nothing, and ErrorHandlerError
			 * stays reserved.
			 */
			return luaext_ce_runtime_error;
		}
	}

	switch ((luaext_err_kind)error->kind) {
	case LUAEXT_ERR_SYNTAX:
		ce = luaext_ce_syntax_error;
		break;
	case LUAEXT_ERR_MEMORY:
		ce = luaext_ce_memory_limit_error;
		break;
	case LUAEXT_ERR_CPU:
		ce = luaext_ce_cpu_limit_error;
		break;
	case LUAEXT_ERR_WALL:
		ce = luaext_ce_wall_clock_limit_error;
		break;
	case LUAEXT_ERR_OUTPUT:
		ce = luaext_ce_output_limit_error;
		break;
	case LUAEXT_ERR_COROUTINE:
		ce = luaext_ce_coroutine_limit_error;
		break;
	case LUAEXT_ERR_ABORT:
		ce = luaext_ce_host_abort_error;
		break;
	case LUAEXT_ERR_HANDLER:
		ce = luaext_ce_error_handler_error;
		break;
	case LUAEXT_ERR_PANIC:
		ce = luaext_ce_panic_error;
		break;
	case LUAEXT_ERR_CONVERSION:
		ce = luaext_ce_conversion_error;
		break;
	case LUAEXT_ERR_VFS:
		ce = luaext_ce_vfs_error;
		break;
	case LUAEXT_ERR_MODULE:
		ce = luaext_ce_module_not_found_error;
		break;
	case LUAEXT_ERR_FEATURE:
		ce = luaext_ce_feature_not_granted_error;
		break;
	case LUAEXT_ERR_RUNTIME:
	default:
		ce = luaext_ce_runtime_error;
		break;
	}

	/*
	 * The fatal flag wins over the kind. A fatal error surfacing as a class the
	 * hierarchy calls catchable would be a lie to the host and, worse, an
	 * invitation for a future pcall replacement to decide it was catchable
	 * after all.
	 */
	if (error->fatal && !instanceof_function(ce, luaext_ce_fatal_error)) {
		ce = luaext_ce_host_abort_error;
	}

	return ce;
}

static zend_string *luaext_error_message_for(lua_State *L, int index, const luaext_error_ud *error,
											 int status)
{
	if (error != NULL && error->message != NULL) {
		return zend_string_init(ZSTR_VAL(error->message), ZSTR_LEN(error->message), 0);
	}

	/*
	 * LUA_ERRERR with no error value of ours: Lua's own "error in error handling"
	 * string says nothing the host can use. What it means here is that the error was
	 * raised with too little C stack left to run the handler that describes it.
	 */
	if (error == NULL && status == LUA_ERRERR) {
		return zend_string_init(
			ZEND_STRL("An error was raised with too little C stack left to describe it (the C "
					  "stack of this thread or Fiber is nearly used up)"),
			0);
	}

	/*
	 * Only a genuine string is read back. Converting a number would make Lua
	 * allocate, and LUA_ERRMEM is precisely the case where it cannot — which is
	 * why this path exists at all rather than calling luaL_tolstring.
	 */
	if (lua_type(L, index) == LUA_TSTRING) {
		size_t length = 0;
		const char *value = lua_tolstring(L, index, &length);

		return zend_string_init(value, length, 0);
	}

	switch (status) {
	case LUA_ERRMEM:
		return zend_string_init(ZEND_STRL("The script exhausted its memory budget"), 0);
	default:
		break;
	}

	return zend_strpprintf(0, "Lua raised a %s error value", lua_typename(L, lua_type(L, index)));
}

/*
 * The latch's accessors. See luaext_fatal_latch.
 */
int luaext_fatal_pending(lua_State *L)
{
	const luaext_sandbox *sandbox = LUAEXT_SB(L);

	return sandbox != NULL && !sandbox->closed && sandbox->fatal.set;
}

/*
 * Lua raises LUA_ERRMEM itself, from luaM_error, and nowhere else (the shrink
 * paths return NULL without throwing, and the emergency collection runs before
 * the throw), so luaD_throw is the one place a refused allocation can be seen.
 * The extension never produces that error value, so there is nothing to latch
 * from: record the kind alone.
 *
 * No marker is built here. Building one needs the memory that was just
 * refused, which is the reason this allocates nothing, calls no Lua API and
 * cannot raise. Delivery supplies the message. Idempotent, so the re-throw
 * luaD_throw makes onto the main thread is harmless.
 */
void luaext_note_memory_error(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);

	if (sandbox == NULL || sandbox->closed || sandbox->in_lua <= 0 || sandbox->fatal.set) {
		return;
	}

	sandbox->fatal.error.magic = LUAEXT_ERROR_MAGIC;
	sandbox->fatal.error.kind = LUAEXT_ERR_MEMORY;
	sandbox->fatal.error.fatal = true;
	sandbox->fatal.error.message = NULL;
	ZVAL_UNDEF(&sandbox->fatal.error.php_exception);
	sandbox->fatal.set = true;
}

ZEND_COLD ZEND_NORETURN void luaext_fatal_reraise(lua_State *L)
{
	const luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_err_kind kind = LUAEXT_ERR_ABORT;

	if (sandbox != NULL && sandbox->fatal.set) {
		kind = sandbox->fatal.error.kind;
	}

	/* The latch is taken, so this only supplies a marker for the unwind. */
	luaext_error_raise(L, kind, true, "%s",
					   "the call already hit a limit that scripts may not catch");
}

void luaext_fatal_clear(luaext_sandbox *sandbox)
{
	if (!sandbox->fatal.set) {
		return;
	}

	if (sandbox->fatal.error.message != NULL) {
		zend_string_release(sandbox->fatal.error.message);
	}

	/*
	 * A still-owned host exception is the last reference the latch holds, and
	 * releasing it runs that object's __destruct -- host code -- so it is
	 * deferred exactly as luaext_error_release_payload() defers the same thing.
	 */
	if (Z_TYPE(sandbox->fatal.error.php_exception) == IS_OBJECT) {
		luaext_defer_zval(sandbox, &sandbox->fatal.error.php_exception);
	}

	memset(&sandbox->fatal, 0, sizeof(sandbox->fatal));
}

void luaext_fatal_scope_enter(luaext_sandbox *sandbox, luaext_fatal_scope *scope)
{
	scope->nested = sandbox->in_lua > 0;

	if (scope->nested) {
		scope->outer = sandbox->fatal;
		memset(&sandbox->fatal, 0, sizeof(sandbox->fatal));

		/* Finalisers wait for this scope to close (luaext_finalizers_deferred). */
		sandbox->nested_scope_depth++;
	}
}

void luaext_fatal_scope_leave(luaext_sandbox *sandbox, luaext_fatal_scope *scope)
{
	if (!scope->nested) {
		return;
	}

	/* Whatever the inner call latched and did not deliver ends with it. */
	luaext_fatal_clear(sandbox);
	sandbox->fatal = scope->outer;
	sandbox->nested_scope_depth--;
}

int luaext_pcall_internal(luaext_sandbox *sandbox, lua_State *L, int argument_count,
						  int result_count)
{
	bool latched_before = sandbox->fatal.set;
	uint64_t finalizers_before = sandbox->finalizer_starts;
	int outer_no_raise_depth = sandbox->no_raise_depth;
	int status;

	/*
	 * Lifted for exactly the length of the protected call, as luaext_pcall_host() does: a
	 * raise inside it ends at this lua_pcall and strands nothing the frames above own. A
	 * host callback that makes one of these calls (a nested eval(), a registration) is
	 * itself inside a frame that owns values, and the interpreter raises in here for the
	 * string limit as much as for the memory one.
	 */
	sandbox->no_raise_depth = 0;
	status = lua_pcall(L, argument_count, result_count, 0);
	sandbox->no_raise_depth = outer_no_raise_depth;

	/*
	 * Only a memory latch this call's own allocation set is this call's to clear. One
	 * a finaliser set belongs to the call that owns the finaliser. Most internal calls
	 * are made from a gated method, where none runs, but one reached from a C function
	 * Lua called in the outermost window is not gated and a finaliser can start in it:
	 * the count says so, and the latch is then kept, which fails closed.
	 */
	if (status == LUA_ERRMEM && !latched_before && sandbox->fatal.set &&
		sandbox->finalizer_starts == finalizers_before &&
		sandbox->fatal.error.kind == LUAEXT_ERR_MEMORY) {
		luaext_fatal_clear(sandbox);
	}

	return status;
}

int luaext_pcall_host(luaext_sandbox *sandbox, lua_State *L, int argument_count, int result_count,
					  int handler_index)
{
	int outer_no_raise_depth = sandbox->no_raise_depth;
	int status;

	sandbox->no_raise_depth = 0;
	status = lua_pcall(L, argument_count, result_count, handler_index);
	sandbox->no_raise_depth = outer_no_raise_depth;

	return status;
}

/*
 * Throws the object in `rethrown` (one reference, consumed) as what the call ends with.
 * Whatever is pending is taken off the engine first and meets it afterwards, the call's
 * own on top: zend_throw_exception_object() chains what is pending beneath the new
 * exception, and when the chains share any exception (a cached connection error wrapped
 * anew) the engine releases the pending one while it is still EG(exception), which ends
 * the request with "Attempt to destruct pending exception" if its class has a destructor.
 */
static void luaext_error_throw_over_pending(luaext_sandbox *sandbox, zval *rethrown)
{
	zend_object *pending = EG(exception);
	const zend_op *pending_opline = EG(opline_before_exception);
	zend_object *top;

	if (pending == NULL) {
		zend_throw_exception_object(rethrown);

		return;
	}

	EG(exception) = NULL;
	zend_throw_exception_object(rethrown);
	top = EG(exception);

	if (top == NULL) {
		/* Not a Throwable: nothing was thrown, and what was pending stays. */
		EG(exception) = pending;
		EG(opline_before_exception) = pending_opline;

		return;
	}

	EG(exception) = NULL;
	luaext_exception_meet(sandbox, &top, pending, LUAEXT_MEET_TOP_STAYS);
	EG(exception) = top;
}

bool luaext_fatal_throw_latched(luaext_sandbox *sandbox, lua_State *L, int status)
{
	luaext_error_ud *error = &sandbox->fatal.error;
	zend_object *thrown;
	zval trace;

	if (!sandbox->fatal.set) {
		return false;
	}

	/* The host ended the request: the pending sentinel is not ours to replace. */
	if (EG(exception) != NULL &&
		(zend_is_unwind_exit(EG(exception)) || zend_is_graceful_exit(EG(exception)))) {
		luaext_fatal_clear(sandbox);
		return true;
	}

	/*
	 * A host exception is already pending on the success path: a sink or
	 * callback threw during the end-of-call sweep and the unwind left it for the
	 * host. It is the report; the latch neither replaces nor chains onto it.
	 */
	if (status == LUA_OK && EG(exception) != NULL) {
		luaext_fatal_clear(sandbox);
		return true;
	}

	/*
	 * The value in flight may be anything -- a __close handler's replacement
	 * string, nothing at all -- so the trace comes from it only when it is one of
	 * ours, and never on the LUA_OK path where there is no error value.
	 */
	if (status != LUA_OK && lua_gettop(L) > 0) {
		luaext_error_trace_to_zval(L, -1, &trace);
	} else {
		ZVAL_NULL(&trace);
	}

	if (Z_TYPE(error->php_exception) == IS_OBJECT) {
		zval rethrown;

		/* Move the latch's reference to the engine, so clearing does not release it. */
		ZVAL_COPY_VALUE(&rethrown, &error->php_exception);
		ZVAL_UNDEF(&error->php_exception);
		thrown = Z_OBJ(rethrown);

		luaext_error_attach(thrown, sandbox, &trace);
		luaext_error_throw_over_pending(sandbox, &rethrown);
	} else {
		zend_string *message;

		if (error->message != NULL) {
			message = zend_string_init(ZSTR_VAL(error->message), ZSTR_LEN(error->message), 0);
		} else if (error->kind == LUAEXT_ERR_MEMORY) {
			message = zend_string_init(ZEND_STRL("The script exhausted its memory budget"), 0);
		} else {
			message = zend_string_init(ZEND_STRL("The script raised a fatal error"), 0);
		}

		thrown = zend_throw_exception(luaext_error_class_for(error, status), ZSTR_VAL(message), 0);
		zend_string_release(message);

		if (thrown != NULL) {
			luaext_error_attach(thrown, sandbox, &trace);
		} else {
			zval_ptr_dtor(&trace);
		}
	}

	luaext_fatal_clear(sandbox);

	return true;
}

bool luaext_error_throw_unless_memory(luaext_sandbox *sandbox, lua_State *L, int status,
									  const char *what)
{
	const char *message;

	if (status == LUA_ERRMEM) {
		return false;
	}

	/*
	 * A breach the sandbox has latched, or an error value of the extension's own (a
	 * string above maxStringLength, a refused feature, a host exception) keeps the class
	 * and the fatal flag it carries: it goes the ordinary way. Only Lua's plain strings
	 * are a generic RuntimeError. The callers hold a latch scope, so a latch seen here is
	 * this operation's and not an outer call's.
	 */
	if ((sandbox != NULL && sandbox->fatal.set) ||
		(lua_gettop(L) > 0 && luaext_error_is_ours(L, -1))) {
		luaext_error_throw_from_lua(sandbox, L, status);

		return true;
	}

	/* lua_tostring(), not luaL_tolstring(): there is no protected call around this. */
	message = lua_gettop(L) > 0 ? lua_tostring(L, -1) : NULL;
	zend_throw_exception_ex(luaext_ce_runtime_error, 0, "%s: %s", what,
							message != NULL ? message : "the interpreter failed");

	if (lua_gettop(L) > 0) {
		lua_pop(L, 1);
	}

	return true;
}

void luaext_error_throw_from_lua(luaext_sandbox *sandbox, lua_State *L, int status)
{
	const luaext_error_ud *error = NULL;
	zend_object *thrown;
	zval trace;

	if (L == NULL) {
		return;
	}

	/*
	 * The request is already ending, and it is not ours to describe.
	 *
	 * A host callback that called exit() left PHP's unwind sentinel pending;
	 * luaext_error_raise_from_exception() deliberately raised through Lua without
	 * disturbing it, so that the interpreter unwinds and this frame is reached
	 * with the sentinel still in flight. Throwing anything here would replace it
	 * -- turning the host's exit into an exception it never asked for -- so the
	 * only correct move is to leave it alone and let the caller's RETURN_THROWS()
	 * carry it onward.
	 */
	if (EG(exception) != NULL &&
		(zend_is_unwind_exit(EG(exception)) || zend_is_graceful_exit(EG(exception)))) {
		return;
	}

	/*
	 * A latched breach is the truth, whatever value Lua's unwind left in flight.
	 * "Then pop it" still holds: the value is dropped, the latch delivered.
	 */
	if (luaext_fatal_throw_latched(sandbox, L, status)) {
		if (lua_gettop(L) > 0) {
			lua_pop(L, 1);
		}

		return;
	}

	if (lua_gettop(L) == 0) {
		zend_throw_exception(luaext_error_class_for(NULL, status),
							 "The Lua interpreter failed without producing an error value", 0);
		return;
	}

	if (luaext_error_is_ours(L, -1)) {
		error = luaext_error_payload(L, -1);
	}

	luaext_error_trace_to_zval(L, -1, &trace);

	if (error != NULL && Z_TYPE(error->php_exception) == IS_OBJECT) {
		zval rethrown;

		/*
		 * The host gets back the object it threw: same class, same code, same
		 * properties. zend_throw_exception_object() chains whatever was already
		 * in flight as the previous exception and takes this reference.
		 */
		ZVAL_COPY(&rethrown, &error->php_exception);
		thrown = Z_OBJ(rethrown);

		luaext_error_attach(thrown, sandbox, &trace);
		luaext_error_throw_over_pending(sandbox, &rethrown);
	} else {
		zend_string *message = luaext_error_message_for(L, -1, error, status);

		thrown = zend_throw_exception(luaext_error_class_for(error, status), ZSTR_VAL(message), 0);
		zend_string_release(message);

		if (thrown != NULL) {
			luaext_error_attach(thrown, sandbox, &trace);
		} else {
			zval_ptr_dtor(&trace);
		}
	}

	lua_pop(L, 1);
}

/* -------------------------------------------------------------------------
 * LuaThrowable accessors
 *
 * Shared by both exception roots: a failure carries the same Lua context
 * whether it was the script's fault or the host's.
 * ---------------------------------------------------------------------- */

static const char *luaext_frame_string(const HashTable *frame, const char *key, size_t key_len,
									   const char *fallback)
{
	const zval *value = zend_hash_str_find(frame, key, key_len);

	if (value == NULL || Z_TYPE_P(value) != IS_STRING) {
		return fallback;
	}

	return Z_STRVAL_P(value);
}

static zend_long luaext_frame_long(const HashTable *frame, const char *key, size_t key_len)
{
	const zval *value = zend_hash_str_find(frame, key, key_len);

	if (value == NULL || Z_TYPE_P(value) != IS_LONG) {
		return 0;
	}

	return Z_LVAL_P(value);
}

static zval *luaext_this_trace(zval *this_zv)
{
	zval *trace = luaext_error_fetch(Z_OBJ_P(this_zv), LUAEXT_KEY_TRACE, LUAEXT_KEY_TRACE_LEN);

	if (trace == NULL || Z_TYPE_P(trace) != IS_ARRAY) {
		return NULL;
	}

	return trace;
}

/* The innermost frame that is not a C function, for an exception object. */
static const HashTable *luaext_lua_frame_of(zend_object *exception)
{
	zval *trace = luaext_error_fetch(exception, LUAEXT_KEY_TRACE, LUAEXT_KEY_TRACE_LEN);
	zval *frame;

	if (trace == NULL || Z_TYPE_P(trace) != IS_ARRAY) {
		return NULL;
	}

	ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(trace), frame)
	{
		if (Z_TYPE_P(frame) != IS_ARRAY) {
			continue;
		}

		if (strcmp(luaext_frame_string(Z_ARRVAL_P(frame), ZEND_STRL("what"), "C"), "C") != 0) {
			return Z_ARRVAL_P(frame);
		}
	}
	ZEND_HASH_FOREACH_END();

	return NULL;
}

/*
 * Where an exception says the failure was, for callers outside this file.
 *
 * Sandbox::validate() reports a parse failure as data rather than throwing it,
 * and reads the position from the exception the load path already built instead
 * of parsing the message a second time.
 */
void luaext_error_lua_position(zend_object *exception, const char **chunk_name, zend_long *line)
{
	const HashTable *frame = luaext_lua_frame_of(exception);

	*chunk_name = NULL;
	*line = 0;

	if (frame == NULL) {
		return;
	}

	*chunk_name = luaext_frame_string(frame, ZEND_STRL("source"), NULL);
	*line = luaext_frame_long(frame, ZEND_STRL("currentLine"));
}

/* The innermost frame that is not a C function, which is where a Lua-level
 * failure is reported from. */
static const HashTable *luaext_this_lua_frame(zval *this_zv)
{
	zval *trace = luaext_this_trace(this_zv);
	zval *frame;

	if (trace == NULL) {
		return NULL;
	}

	ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(trace), frame)
	{
		if (Z_TYPE_P(frame) != IS_ARRAY) {
			continue;
		}

		if (strcmp(luaext_frame_string(Z_ARRVAL_P(frame), ZEND_STRL("what"), "C"), "C") != 0) {
			return Z_ARRVAL_P(frame);
		}
	}
	ZEND_HASH_FOREACH_END();

	return NULL;
}

/* One traceback line, in the interpreter's own layout. */
static void luaext_append_frame(smart_str *buffer, const HashTable *frame)
{
	const char *source = luaext_frame_string(frame, ZEND_STRL("source"), "?");
	const char *what = luaext_frame_string(frame, ZEND_STRL("what"), "");
	const char *name = luaext_frame_string(frame, ZEND_STRL("name"), NULL);
	const char *name_what = luaext_frame_string(frame, ZEND_STRL("nameWhat"), "");
	zend_long current_line = luaext_frame_long(frame, ZEND_STRL("currentLine"));

	smart_str_appends(buffer, "\n\t");
	smart_str_appends(buffer, source);
	smart_str_appendc(buffer, ':');

	if (current_line > 0) {
		smart_str_append_long(buffer, current_line);
		smart_str_appendc(buffer, ':');
	}

	smart_str_appends(buffer, " in ");

	if (name != NULL && name_what[0] != '\0') {
		smart_str_appends(buffer, name_what);
		smart_str_appends(buffer, " '");
		smart_str_appends(buffer, name);
		smart_str_appendc(buffer, '\'');
	} else if (strcmp(what, "main") == 0) {
		smart_str_appends(buffer, "main chunk");
	} else if (strcmp(what, "C") != 0) {
		smart_str_appends(buffer, "function <");
		smart_str_appends(buffer, source);
		smart_str_appendc(buffer, ':');
		smart_str_append_long(buffer, luaext_frame_long(frame, ZEND_STRL("lineDefined")));
		smart_str_appendc(buffer, '>');
	} else {
		smart_str_appendc(buffer, '?');
	}
}

static void luaext_return_trace(zval *this_zv, zval *return_value)
{
	zval *trace = luaext_this_trace(this_zv);

	if (trace == NULL) {
		RETURN_NULL();
	}

	RETURN_COPY(trace);
}

static void luaext_return_trace_string(zval *this_zv, zval *return_value)
{
	zval *trace = luaext_this_trace(this_zv);
	smart_str buffer = {0};
	zval *frame;

	if (trace == NULL || zend_hash_num_elements(Z_ARRVAL_P(trace)) == 0) {
		RETURN_EMPTY_STRING();
	}

	smart_str_appends(&buffer, "stack traceback:");

	ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(trace), frame)
	{
		if (Z_TYPE_P(frame) == IS_ARRAY) {
			luaext_append_frame(&buffer, Z_ARRVAL_P(frame));
		}
	}
	ZEND_HASH_FOREACH_END();

	RETURN_STR(smart_str_extract(&buffer));
}

static void luaext_return_sandbox(zval *this_zv, zval *return_value)
{
	zval *owner = luaext_error_fetch(Z_OBJ_P(this_zv), LUAEXT_KEY_SANDBOX, LUAEXT_KEY_SANDBOX_LEN);

	if (owner == NULL || Z_TYPE_P(owner) != IS_OBJECT ||
		!instanceof_function(Z_OBJCE_P(owner), luaext_ce_sandbox)) {
		RETURN_NULL();
	}

	/* Documented as null once the sandbox is closed: the handle is still here,
	 * but there is no interpreter behind it to ask anything of. */
	if (Z_LUAEXT_SANDBOX_P(owner)->closed) {
		RETURN_NULL();
	}

	RETURN_COPY(owner);
}

static void luaext_return_chunk_name(zval *this_zv, zval *return_value)
{
	const HashTable *frame = luaext_this_lua_frame(this_zv);
	const zval *source;

	if (frame == NULL) {
		RETURN_NULL();
	}

	source = zend_hash_str_find(frame, ZEND_STRL("source"));

	if (source == NULL || Z_TYPE_P(source) != IS_STRING) {
		RETURN_NULL();
	}

	RETURN_STR_COPY(Z_STR_P(source));
}

static void luaext_return_lua_line(zval *this_zv, zval *return_value)
{
	const HashTable *frame = luaext_this_lua_frame(this_zv);
	zend_long line;

	if (frame == NULL) {
		RETURN_NULL();
	}

	line = luaext_frame_long(frame, ZEND_STRL("currentLine"));

	if (line <= 0) {
		RETURN_NULL();
	}

	RETURN_LONG(line);
}

/* -------------------------------------------------------------------------
 * Serialization
 *
 * Sandbox exceptions have to survive a queue. A host that runs Lua from a job
 * gets its failures reported through whatever the framework does with an
 * exception, and several of those paths serialize the object -- so an exception
 * that refuses to serialize breaks the reporting rather than the sandbox.
 *
 * It cannot simply be allowed, either. The Lua context lives under mangled keys
 * that no PHP syntax can write, which is what stops a host forging a traceback
 * onto an exception it made itself -- but unserialize() is not PHP syntax. It
 * writes straight into the property table, so a crafted payload could produce a
 * working getLuaTrace(), getLuaLine() and rendered traceback out of nothing.
 *
 * Owning both directions closes that: __serialize decides what
 * leaves, and __unserialize decides what is allowed back in. THE INPUT IS
 * HOSTILE. Every frame and every field is checked, and anything that does not
 * match the shape luaext_error_capture() produces is discarded WHOLE rather than
 * partially honoured -- a half-validated traceback is a type confusion waiting
 * to happen, in the one code path that only runs when something already failed.
 * ---------------------------------------------------------------------- */

/* The serialized form's keys. Deliberately ordinary names: the mangled keys are
 * an internal storage detail and are never accepted from a payload. */
#define LUAEXT_SER_MESSAGE "message"
#define LUAEXT_SER_CODE "code"
#define LUAEXT_SER_FILE "file"
#define LUAEXT_SER_LINE "line"
#define LUAEXT_SER_TRACE "luaTrace"

/* Copy one declared property of the base Exception into the outgoing array. */
static void luaext_ser_put_base(zval *out, zend_object *exception, const char *name, const char *as)
{
	zval scratch;
	zval *value;

	ZVAL_UNDEF(&scratch);
	value = zend_read_property(zend_get_exception_base(exception), exception, name, strlen(name), 1,
							   &scratch);

	if (value != NULL && Z_TYPE_P(value) != IS_UNDEF) {
		Z_TRY_ADDREF_P(value);
		add_assoc_zval(out, as, value);
	}

	zval_ptr_dtor(&scratch);
}

/*
 * Whether `frame` is shaped like something luaext_error_capture() produced.
 *
 * Field-by-field rather than "is an array", because the readers downstream index
 * it by name and assume the type: luaext_frame_string() would hand a caller an
 * integer's bytes if a payload put an integer under "source".
 *
 * Unknown keys are refused too. A frame carrying anything the capture path does
 * not emit did not come from the capture path, and guessing which extras are
 * harmless is exactly the judgement this function exists to avoid making.
 */
static bool luaext_ser_frame_ok(const zval *frame)
{
	zend_string *key;
	zval *value;

	if (Z_TYPE_P(frame) != IS_ARRAY) {
		return false;
	}

	ZEND_HASH_FOREACH_STR_KEY_VAL(Z_ARRVAL_P(frame), key, value)
	{
		if (key == NULL) {
			/* An integer key: the capture path emits only named fields. */
			return false;
		}

		if (zend_string_equals_literal(key, "source") || zend_string_equals_literal(key, "what") ||
			zend_string_equals_literal(key, "name") ||
			zend_string_equals_literal(key, "nameWhat")) {
			/* Null is what capture writes for a frame with no name. */
			if (Z_TYPE_P(value) != IS_STRING && Z_TYPE_P(value) != IS_NULL) {
				return false;
			}
		} else if (zend_string_equals_literal(key, "currentLine") ||
				   zend_string_equals_literal(key, "lineDefined")) {
			if (Z_TYPE_P(value) != IS_LONG) {
				return false;
			}
		} else {
			/*
			 * Refuses "lastLineDefined" and "isTailCall" too:
			 * luaext_error_trace_to_zval() copies exactly the six fields above
			 * and nothing produces either, so accepting them would contradict
			 * the rule this function is built on. Both are type-checked and
			 * nothing reads them, so they are harmless in themselves, but a
			 * validator that documents "refuse what the capture path does not
			 * emit" and then does not is how the next stray key gets waved
			 * through on precedent.
			 */
			return false;
		}
	}
	ZEND_HASH_FOREACH_END();

	return true;
}

/*
 * Validate a whole incoming traceback. All or nothing, deliberately.
 *
 * Bounded by the same ceiling the capture path uses: a payload claiming ten
 * thousand frames did not come from a sandbox, and honouring it would let a
 * serialized blob decide how much work every later getLuaTraceAsString() does.
 */
static bool luaext_ser_trace_ok(const zval *trace)
{
	zval *frame;
	uint32_t count = 0;

	if (Z_TYPE_P(trace) != IS_ARRAY) {
		return false;
	}

	if (zend_hash_num_elements(Z_ARRVAL_P(trace)) > LUAEXT_ERROR_TRACE_FRAMES) {
		return false;
	}

	ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(trace), frame)
	{
		if (!luaext_ser_frame_ok(frame)) {
			return false;
		}

		count++;
	}
	ZEND_HASH_FOREACH_END();

	return count > 0;
}

static void luaext_error_serialize(zval *this_zv, zval *return_value)
{
	zend_object *exception = Z_OBJ_P(this_zv);
	zval *trace;

	array_init(return_value);

	luaext_ser_put_base(return_value, exception, "message", LUAEXT_SER_MESSAGE);
	luaext_ser_put_base(return_value, exception, "code", LUAEXT_SER_CODE);
	luaext_ser_put_base(return_value, exception, "file", LUAEXT_SER_FILE);
	luaext_ser_put_base(return_value, exception, "line", LUAEXT_SER_LINE);

	/*
	 * The Lua traceback goes; the sandbox does not. Nothing else from the object
	 * travels either -- see the header comment on getTrace()/getPrevious().
	 */
	trace = luaext_error_fetch(exception, LUAEXT_KEY_TRACE, LUAEXT_KEY_TRACE_LEN);

	if (trace != NULL && Z_TYPE_P(trace) == IS_ARRAY) {
		Z_TRY_ADDREF_P(trace);
		add_assoc_zval(return_value, LUAEXT_SER_TRACE, trace);
	}
}

static void luaext_error_unserialize(zval *this_zv, HashTable *data)
{
	zend_object *exception = Z_OBJ_P(this_zv);
	zend_class_entry *base = zend_get_exception_base(exception);
	zval *value;

	value = zend_hash_str_find(data, ZEND_STRL(LUAEXT_SER_MESSAGE));

	if (value != NULL && Z_TYPE_P(value) == IS_STRING) {
		zend_update_property_ex(base, exception, ZSTR_KNOWN(ZEND_STR_MESSAGE), value);
	}

	value = zend_hash_str_find(data, ZEND_STRL(LUAEXT_SER_CODE));

	if (value != NULL && Z_TYPE_P(value) == IS_LONG) {
		zend_update_property_ex(base, exception, ZSTR_KNOWN(ZEND_STR_CODE), value);
	}

	value = zend_hash_str_find(data, ZEND_STRL(LUAEXT_SER_FILE));

	if (value != NULL && Z_TYPE_P(value) == IS_STRING) {
		zend_update_property(base, exception, ZEND_STRL("file"), value);
	}

	value = zend_hash_str_find(data, ZEND_STRL(LUAEXT_SER_LINE));

	if (value != NULL && Z_TYPE_P(value) == IS_LONG) {
		zend_update_property(base, exception, ZEND_STRL("line"), value);
	}

	/*
	 * The traceback, and the only place a payload can reach the Lua context.
	 * Stored only when it matches the shape a real capture produces; otherwise
	 * nothing is stored at all, so getLuaTrace() answers null and every accessor
	 * built on it answers null too.
	 *
	 * No sandbox is ever restored. There is no lua_State on this side of the
	 * boundary, and a payload naming one would be describing an object it does
	 * not have.
	 */
	value = zend_hash_str_find(data, ZEND_STRL(LUAEXT_SER_TRACE));

	if (value != NULL && luaext_ser_trace_ok(value)) {
		zval copy;

		ZVAL_COPY(&copy, value);
		luaext_error_store(exception, LUAEXT_KEY_TRACE, LUAEXT_KEY_TRACE_LEN, &copy);
	}
}

#define LUAEXT_DEFINE_TRACE_ACCESSORS(base_class)                                                  \
	ZEND_METHOD(base_class, getLuaTrace)                                                           \
	{                                                                                              \
		ZEND_PARSE_PARAMETERS_NONE();                                                              \
		luaext_return_trace(ZEND_THIS, return_value);                                              \
	}                                                                                              \
                                                                                                   \
	ZEND_METHOD(base_class, getLuaTraceAsString)                                                   \
	{                                                                                              \
		ZEND_PARSE_PARAMETERS_NONE();                                                              \
		luaext_return_trace_string(ZEND_THIS, return_value);                                       \
	}                                                                                              \
                                                                                                   \
	ZEND_METHOD(base_class, getSandbox)                                                            \
	{                                                                                              \
		ZEND_PARSE_PARAMETERS_NONE();                                                              \
		luaext_return_sandbox(ZEND_THIS, return_value);                                            \
	}                                                                                              \
                                                                                                   \
	ZEND_METHOD(base_class, getChunkName)                                                          \
	{                                                                                              \
		ZEND_PARSE_PARAMETERS_NONE();                                                              \
		luaext_return_chunk_name(ZEND_THIS, return_value);                                         \
	}                                                                                              \
                                                                                                   \
	ZEND_METHOD(base_class, getLuaLine)                                                            \
	{                                                                                              \
		ZEND_PARSE_PARAMETERS_NONE();                                                              \
		luaext_return_lua_line(ZEND_THIS, return_value);                                           \
	}                                                                                              \
                                                                                                   \
	ZEND_METHOD(base_class, __serialize)                                                           \
	{                                                                                              \
		ZEND_PARSE_PARAMETERS_NONE();                                                              \
                                                                                                   \
		luaext_error_serialize(ZEND_THIS, return_value);                                           \
	}                                                                                              \
                                                                                                   \
	ZEND_METHOD(base_class, __unserialize)                                                         \
	{                                                                                              \
		HashTable *data;                                                                           \
                                                                                                   \
		ZEND_PARSE_PARAMETERS_START(1, 1)                                                          \
		Z_PARAM_ARRAY_HT(data)                                                                     \
		ZEND_PARSE_PARAMETERS_END();                                                               \
                                                                                                   \
		luaext_error_unserialize(ZEND_THIS, data);                                                 \
	}

/*
 * BOTH roots, through one macro, so they cannot drift. Logic exceptions can
 * carry a traceback and a sandbox too: one thrown from inside a host callback
 * crosses the Lua boundary like any other host exception and picks up both,
 * and the non-serializable Sandbox in $luaSandbox would make serialize() throw.
 * The redaction therefore applies to whichever root the exception has.
 */
LUAEXT_DEFINE_TRACE_ACCESSORS(DevelopGravity_LuaExt_Exception_LuaException)
LUAEXT_DEFINE_TRACE_ACCESSORS(DevelopGravity_LuaExt_Exception_LuaLogicException)
