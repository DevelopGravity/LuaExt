/*
 * luaext — PHP object proxies: the class registry.
 *
 * Registration is where every rule is enforced, so nothing downstream has to
 * re-check: by the time a record exists, its method tables hold only public,
 * non-abstract zend_functions, its table names cannot collide, and its class
 * is a concrete, nameable one. A refusal here leaves the script's view of the
 * world untouched — selection happens entirely before anything is stored.
 *
 * Storage is persistent (pemalloc, persistent strings): the registry is torn
 * down on the close path, which can run from the RSHUTDOWN sweep after the
 * request allocator's arena is on its way out.
 */

#include "luaext_proxy.h"

#include "luaext_alloc.h"
#include "luaext_defer.h"
#include "luaext_error.h"
#include "luaext_openlibs.h"
#include "luaext_exec.h"
#include "luaext_phpcall.h"
#include "luaext_sandbox.h"
#include "luaext_timers.h"

#include <lauxlib.h>
#include <lua.h>

#include <string.h>

#include <Zend/zend_attributes.h>
#include <Zend/zend_enum.h>
#include <Zend/zend_exceptions.h>

/* -------------------------------------------------------------------------
 * Operator slots
 *
 * The single source of truth tying the PHP Operator enum, Lua's metamethod
 * names, and validation rules together. EQ carries no metamethod name: value
 * equality is a step inside the __eq chain, never a separate handler.
 * ---------------------------------------------------------------------- */

static const struct {
	const char *case_name;	/* the PHP enum case */
	const char *metamethod; /* Lua event key; NULL for EQ */
	const char *symbol;		/* how messages spell the operator */
	bool comparison;		/* one required parameter + declared bool return */
	bool unary;				/* no required parameters */
} luaext_proxy_ops[LUAEXT_PROXY_OP__COUNT] = {
	[LUAEXT_PROXY_OP_LT] = {"LessThan", "__lt", "<", true, false},
	[LUAEXT_PROXY_OP_LE] = {"LessThanOrEqual", "__le", "<=", true, false},
	[LUAEXT_PROXY_OP_EQ] = {"Equality", NULL, "==", true, false},
	[LUAEXT_PROXY_OP_ADD] = {"Add", "__add", "+", false, false},
	[LUAEXT_PROXY_OP_SUB] = {"Subtract", "__sub", "-", false, false},
	[LUAEXT_PROXY_OP_MUL] = {"Multiply", "__mul", "*", false, false},
	[LUAEXT_PROXY_OP_DIV] = {"Divide", "__div", "/", false, false},
	[LUAEXT_PROXY_OP_MOD] = {"Modulo", "__mod", "%", false, false},
	[LUAEXT_PROXY_OP_POW] = {"Power", "__pow", "^", false, false},
	[LUAEXT_PROXY_OP_UNM] = {"UnaryMinus", "__unm", "-", false, true},
	[LUAEXT_PROXY_OP_CONCAT] = {"Concatenate", "__concat", "..", false, false},
};

/* -------------------------------------------------------------------------
 * Small helpers
 * ---------------------------------------------------------------------- */

/* The two halves of pushing a proxy; defined beside luaext_proxy_try_push. */
static luaext_proxy_box *luaext_proxy_push_shell(luaext_sandbox *sandbox, lua_State *L,
												 luaext_proxy_class *cls);
static bool luaext_proxy_bind(luaext_sandbox *sandbox, luaext_proxy_box *box,
							  luaext_proxy_class *cls, zend_object *object);

/* Retired-record reclamation and record teardown; defined further down. */
static void luaext_proxy_discard(luaext_sandbox *sandbox, lua_State *L, luaext_proxy_class *record);
static void luaext_proxy_pin(luaext_proxy_class *record);
static void luaext_proxy_unpin(luaext_sandbox *sandbox, lua_State *L, luaext_proxy_class *record);
static void luaext_proxy_reserve_stack(lua_State *L);
static void luaext_proxy_class_free(luaext_proxy_class *record);

/* A persistent copy of a (possibly request-allocated) string. */
static zend_string *luaext_proxy_pstr(const zend_string *source)
{
	return zend_string_init(ZSTR_VAL(source), ZSTR_LEN(source), 1);
}

/*
 * Why a method cannot be exposed, or NULL. Deliberately NOT the phpcall
 * version: statics are first-class citizens here (they land on the class
 * table), while registerObject() has no receiver-free surface to put one on.
 */
static const char *luaext_proxy_method_refusal(const zend_function *method)
{
	const zend_string *method_name = method->common.function_name;

	if (!(method->common.fn_flags & ZEND_ACC_PUBLIC)) {
		return "it is not public";
	}

	if (method->common.fn_flags & ZEND_ACC_ABSTRACT) {
		return "it is abstract";
	}

	/*
	 * Magic methods are refused for the same reason the phpcall boundary
	 * refuses them wholesale: exposing __call would turn one selection into
	 * every name the class can be asked for. The two the collectors route to
	 * dedicated slots — __construct becomes .new, __toString becomes the
	 * metamethod — are the deliberate exceptions, vetted here like any other.
	 */
	if (method_name != NULL && ZSTR_LEN(method_name) >= 2 && ZSTR_VAL(method_name)[0] == '_' &&
		ZSTR_VAL(method_name)[1] == '_' &&
		!zend_string_equals_literal_ci(method_name, "__construct") &&
		!zend_string_equals_literal_ci(method_name, "__toString")) {
		return "it is a magic method, and magic methods are never exposed";
	}

	return NULL;
}

/*
 * The one shape rule for every name published on a class table or metatable:
 * the interpreter half writes C strings, so a name that smuggles a NUL would
 * be published truncated while every uniqueness check saw the full bytes.
 */
static bool luaext_proxy_name_publishable(const zend_class_entry *ce, const zend_string *lua_name)
{
	if (ZSTR_LEN(lua_name) == 0 || memchr(ZSTR_VAL(lua_name), '\0', ZSTR_LEN(lua_name)) != NULL) {
		zend_throw_exception_ex(
			luaext_ce_configuration_error, 0,
			"A Lua method name on %s must be a non-empty string without NUL bytes",
			ZSTR_VAL(ce->name));
		return false;
	}

	return true;
}

/*
 * Add one selected method under its Lua name, refusing a duplicate key. The
 * instance and static tables are separate namespaces (metatable __index vs
 * the class table), so only same-table duplicates are collisions.
 */
static bool luaext_proxy_table_add(HashTable *table, const zend_class_entry *ce,
								   zend_string *lua_name, zend_function *method)
{
	zend_string *key;

	if (!luaext_proxy_name_publishable(ce, lua_name)) {
		return false;
	}

	key = luaext_proxy_pstr(lua_name);

	if (zend_hash_add_ptr(table, key, method) == NULL) {
		zend_string_release(key);
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"Two exposures of %s both want the Lua name \"%s\"",
								ZSTR_VAL(ce->name), ZSTR_VAL(lua_name));
		return false;
	}

	/* The table holds its own reference now. */
	zend_string_release(key);

	return true;
}

/* -------------------------------------------------------------------------
 * Selection
 *
 * Two routes, mirroring registerObject(): an explicit allowlist overrides
 * every attribute. Constructors and __toString are routed to their dedicated
 * fields rather than the method tables, whichever route selected them.
 * ---------------------------------------------------------------------- */

/* Record an exposed constructor under `name`, refusing a class-table clash. */
static bool luaext_proxy_set_constructor(luaext_proxy_class *record, const zend_class_entry *ce,
										 zend_function *constructor, zend_string *name)
{
	if (!luaext_proxy_name_publishable(ce, name)) {
		return false;
	}

	record->constructor = constructor;
	record->constructor_lua_name = luaext_proxy_pstr(name);

	if (zend_hash_exists(record->static_methods, record->constructor_lua_name)) {
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"Two exposures of %s both want the Lua name \"%s\"",
								ZSTR_VAL(ce->name), ZSTR_VAL(name));
		return false;
	}

	return true;
}

/* Every method carrying #[LuaMethod], honouring the name it asks for. */
static bool luaext_proxy_collect_attributed(luaext_proxy_class *record, zend_class_entry *ce)
{
	zend_string *marker = zend_string_tolower(luaext_ce_lua_method_attribute->name);
	zend_function *method;
	zend_function *constructor = NULL;
	zend_string *constructor_name = NULL;
	bool collected = true;

	ZEND_HASH_MAP_FOREACH_PTR(&ce->function_table, method)
	{
		zend_attribute *attribute = zend_get_attribute(method->common.attributes, marker);
		zend_string *lua_name;
		const char *refusal;
		bool overridden;

		if (attribute == NULL) {
			continue;
		}

		refusal = luaext_proxy_method_refusal(method);

		if (refusal != NULL) {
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

		/* An attribute with no name override resolves to the method's own. */
		overridden = !zend_string_equals(lua_name, method->common.function_name);

		if (method == ce->constructor) {
			constructor = method;

			if (overridden) {
				constructor_name = lua_name;
			} else {
				zend_string_release(lua_name);
				constructor_name = ZSTR_INIT_LITERAL("new", 0);
			}

			continue;
		}

		if (ce->__tostring != NULL && method == ce->__tostring) {
			/* Marking __toString activates the metamethod; a name override
			 * additionally exposes it as an ordinary method. */
			record->to_string = method;

			if (overridden) {
				collected = luaext_proxy_table_add(record->instance_methods, ce, lua_name, method);
			}

			zend_string_release(lua_name);

			if (!collected) {
				break;
			}

			continue;
		}

		if (method->common.fn_flags & ZEND_ACC_STATIC) {
			collected = luaext_proxy_table_add(record->static_methods, ce, lua_name, method);
		} else {
			collected = luaext_proxy_table_add(record->instance_methods, ce, lua_name, method);
		}

		zend_string_release(lua_name);

		if (!collected) {
			break;
		}
	}
	ZEND_HASH_FOREACH_END();

	zend_string_release(marker);

	if (collected && constructor != NULL) {
		collected = luaext_proxy_set_constructor(record, ce, constructor, constructor_name);
	}

	if (constructor_name != NULL) {
		zend_string_release(constructor_name);
	}

	return collected;
}

/* The caller's explicit allowlist, which overrides every attribute. */
static bool luaext_proxy_collect_allowlist(luaext_proxy_class *record, zend_class_entry *ce,
										   HashTable *allowlist)
{
	zval *entry;
	zend_function *constructor = NULL;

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

		/* Looked up in the class's own table, not resolved as a callable: a
		 * name the class does not declare must be an error, never a detour
		 * through __call. _lc because function_table keys are lowercase. */
		method = (zend_function *)zend_hash_str_find_ptr_lc(
			&ce->function_table, ZSTR_VAL(requested), ZSTR_LEN(requested));

		if (method == NULL) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"%s has no method %s() to expose to Lua", ZSTR_VAL(ce->name),
									ZSTR_VAL(requested));
			return false;
		}

		/* Eligibility before routing, matching the attribute route: the
		 * constructor and __toString earn their dedicated slots only when
		 * they would have been exposable as ordinary methods. */
		refusal = luaext_proxy_method_refusal(method);

		if (refusal != NULL) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"%s::%s() cannot be exposed to Lua: %s", ZSTR_VAL(ce->name),
									ZSTR_VAL(requested), refusal);
			return false;
		}

		if (method == ce->constructor) {
			constructor = method;
			continue;
		}

		if (ce->__tostring != NULL && method == ce->__tostring) {
			record->to_string = method;
			continue;
		}

		if (method->common.fn_flags & ZEND_ACC_STATIC) {
			if (!luaext_proxy_table_add(record->static_methods, ce, requested, method)) {
				return false;
			}
		} else {
			if (!luaext_proxy_table_add(record->instance_methods, ce, requested, method)) {
				return false;
			}
		}
	}
	ZEND_HASH_FOREACH_END();

	if (constructor != NULL) {
		zend_string *name = ZSTR_INIT_LITERAL("new", 0);
		bool added = luaext_proxy_set_constructor(record, ce, constructor, name);

		zend_string_release(name);

		if (!added) {
			return false;
		}
	}

	return true;
}

/* -------------------------------------------------------------------------
 * The proxy userdata
 *
 * One metatable per registered class, built on first push and interned twice
 * in the registry: class record -> metatable (for pushing) and, inside the
 * luaext_key_proxymts map, metatable -> class record (for the identity test).
 * A metatable *is* its __gc, so each map entry vouches that a userdata
 * carrying that metatable is a luaext_proxy_ud — the same one-key-one-payload
 * rule luaext_phpcall_metatable() documents.
 * ---------------------------------------------------------------------- */

/*
 * The marker a charged shell's box holds until it is bound. Only its address
 * matters; nothing ever reads it, so it can never pass for a payload.
 */
static luaext_proxy_ud luaext_proxy_unbound_shell;

/*
 * Hand a live payload back: cut the magic, delist it, defer the PHP
 * reference, settle the class record's reclamation accounting, and free the
 * payload with its charge. The two moments a proxy stops being one of ours
 * share this — the __gc finaliser, and debug.setmetatable detaching the
 * metatable that finaliser rides on.
 *
 * The box is emptied FIRST, so a second call through the same box (the
 * finaliser invoked by hand, then by the collector) finds nothing to do, and
 * the payload is freed here and nowhere else: its list entry goes with it.
 * Safe inside a collector: the release is deferred, the rest is pure C work.
 *
 * Ownership: frees the box's payload; the object reference moves to the defer
 * queue. `box` must hold a bound payload.
 */
static void luaext_proxy_settle(luaext_sandbox *sandbox, lua_State *L, luaext_proxy_box *box)
{
	luaext_proxy_ud *payload = box->payload;
	luaext_proxy_class *cls;
	zval carrier;

	box->payload = NULL;

	/* A settled payload is no longer one of ours. */
	payload->magic = 0;

	/* Swap-remove from the live list, keeping the moved entry's index true. */
	if (sandbox != NULL && payload->gc_index < sandbox->proxy_gc_count &&
		sandbox->proxy_gc_items[payload->gc_index] == payload) {
		size_t last = --sandbox->proxy_gc_count;

		sandbox->proxy_gc_items[payload->gc_index] = sandbox->proxy_gc_items[last];
		sandbox->proxy_gc_items[payload->gc_index]->gc_index = payload->gc_index;
	}

	if (payload->object != NULL) {
		ZVAL_OBJ(&carrier, payload->object);
		payload->object = NULL;

		if (sandbox != NULL) {
			luaext_defer_zval(sandbox, &carrier);
		} else {
			/* No sandbox means no queue to drain: release directly and
			 * accept the narrow re-entrancy window; leaking would be worse. */
			zval_ptr_dtor(&carrier);
		}
	}

	cls = payload->cls;

	/* Freed before the record can be: nothing below reads it. */
	pefree(payload, 1);

	if (sandbox != NULL) {
		luaext_alloc_discharge(sandbox, sizeof(luaext_proxy_ud));
	}

	/* The last proxy of a retired class takes the record with it; both the
	 * scrub and the free are pure C work, safe inside a finaliser. */
	if (cls != NULL) {
		if (cls->live_proxies > 0) {
			cls->live_proxies--;
		}

		if (cls->retired && cls->live_proxies == 0 && cls->pins == 0 && sandbox != NULL) {
			luaext_proxy_discard(sandbox, L, cls);
		}
	}
}

/*
 * The box at `index` once it is provably one of ours: a userdata of exactly a
 * box's size that wears a proxy metatable. Reads nothing out of the box. NULL
 * for anything else. The metatable is the real proof — a box is one pointer,
 * a common size, and under debugMutate a script can stamp a proxy metatable
 * onto another userdata — so no caller follows `payload` before this answers.
 * Never raises.
 */
static luaext_proxy_box *luaext_proxy_box_at(lua_State *L, int index)
{
	bool ours;

	index = lua_absindex(L, index);

	if (lua_type(L, index) != LUA_TUSERDATA) {
		return NULL;
	}

	if (lua_rawlen(L, index) != sizeof(luaext_proxy_box) ||
		((const luaext_proxy_box *)lua_touserdata(L, index))->magic != LUAEXT_PROXY_BOX_MAGIC) {
		return NULL;
	}

	if (!lua_getmetatable(L, index)) {
		return NULL;
	}

	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_proxymts) != LUA_TTABLE) {
		lua_pop(L, 2);
		return NULL;
	}

	lua_pushvalue(L, -2);
	lua_rawget(L, -2);
	ours = lua_type(L, -1) == LUA_TLIGHTUSERDATA;
	lua_pop(L, 3);

	return ours ? (luaext_proxy_box *)lua_touserdata(L, index) : NULL;
}

/*
 * The __gc finaliser. Runs inside the collector, so the PHP reference is
 * handed to the defer queue rather than released here — releasing could run
 * an arbitrary __destruct against the very state being swept. See
 * luaext_defer.h; the timing of the release is all that is given up.
 *
 * Reachable by hand under debugMutate, with any value and any number of
 * times: size and metatable are checked before the box is followed, and a box
 * already settled holds NULL.
 */
int luaext_proxy_release(lua_State *L)
{
	luaext_proxy_box *box;

	if (lua_type(L, 1) != LUA_TUSERDATA || lua_rawlen(L, 1) != sizeof(luaext_proxy_box)) {
		return 0;
	}

	box = (luaext_proxy_box *)lua_touserdata(L, 1);

	/* Nothing is followed before the box's own magic: another userdata of the
	 * same size may be handed here by hand. */
	if (box->magic != LUAEXT_PROXY_BOX_MAGIC || box->sandbox != LUAEXT_SB(L)) {
		return 0;
	}

	/* A shell that was never bound gives its charge back. The marker is
	 * compared by address, never followed, and needs no metatable proof: the
	 * metatable a discarded class scrubbed may be the very one it wears. */
	if (box->payload == &luaext_proxy_unbound_shell) {
		luaext_sandbox *sandbox = LUAEXT_SB(L);

		box->payload = NULL;

		if (sandbox != NULL) {
			luaext_alloc_discharge(sandbox, sizeof(luaext_proxy_ud));
		}

		return 0;
	}

	/* The same proof luaext_proxy_test() demands, so a payload is only
	 * settled where it would also have been used. */
	if (luaext_proxy_test(LUAEXT_SB(L), L, 1) == NULL) {
		return 0;
	}

	luaext_proxy_settle(LUAEXT_SB(L), L, box);

	return 0;
}

/*
 * The zend_function to actually call on `object`: the registered method, or
 * the object's own override of it. The record's pointer is the REGISTERED
 * class's implementation, and a subclass instance wrapping as its nearest
 * registered ancestor must still run its own overrides — exactly as a bound
 * callable from registerObject() would. PHP forbids narrowing visibility, so
 * an override of a vetted public method is itself public.
 */
static zend_function *luaext_proxy_resolve_method(zend_object *object,
												  const luaext_proxy_class *cls,
												  zend_function *method)
{
	zend_function *override;

	if (object->ce == cls->ce) {
		return method;
	}

	override = (zend_function *)zend_hash_str_find_ptr_lc(&object->ce->function_table,
														  ZSTR_VAL(method->common.function_name),
														  ZSTR_LEN(method->common.function_name));

	return override != NULL ? override : method;
}

/*
 * The registration numbers. A number is drawn from the sandbox's counter,
 * which only rises, and entered in the sandbox's table with its record;
 * withdrawing it removes the entry. Nothing here allocates Lua memory or
 * raises: the table is persistent, and a persistent allocation that fails
 * ends the process instead.
 *
 * Returns the new number, which is never 0 and never one handed out before.
 */
static uint64_t luaext_proxy_number_assign(luaext_sandbox *sandbox, luaext_proxy_class *record)
{
	uint64_t number = ++sandbox->proxy_next_number;

	if (sandbox->proxy_registrations == NULL) {
		sandbox->proxy_registrations = (HashTable *)pemalloc(sizeof(HashTable), 1);
		zend_hash_init(sandbox->proxy_registrations, 8, NULL, NULL, 1);
	}

	zend_hash_index_add_new_ptr(sandbox->proxy_registrations, (zend_ulong)number, record);

	return number;
}

/* Withdraw the number in `*number` and clear it. A no-op for 0. */
static void luaext_proxy_number_withdraw(luaext_sandbox *sandbox, uint64_t *number)
{
	if (*number != 0 && sandbox->proxy_registrations != NULL) {
		zend_hash_index_del(sandbox->proxy_registrations, (zend_ulong)*number);
	}

	*number = 0;
}

/*
 * The record behind the registration number in the running closure's upvalue
 * `upvalue`, or NULL when the upvalue is anything but a positive integer or
 * no number of that value is registered any more. The upvalue is the
 * closure's own and a script cannot replace it; the type check is kept
 * because the value is used as a key, and a refusal here is the same
 * "withdrawn" error a retired class gives. The record is valid until the
 * closure next calls anything that can run Lua or PHP: a caller reads what it
 * needs first, or pins the record.
 */
static luaext_proxy_class *luaext_proxy_resolve(lua_State *L, int upvalue)
{
	const luaext_sandbox *sandbox = LUAEXT_SB(L);
	lua_Integer number;

	if (lua_type(L, lua_upvalueindex(upvalue)) != LUA_TNUMBER ||
		!lua_isinteger(L, lua_upvalueindex(upvalue))) {
		return NULL;
	}

	number = lua_tointeger(L, lua_upvalueindex(upvalue));

	if (number <= 0 || sandbox == NULL || sandbox->proxy_registrations == NULL) {
		return NULL;
	}

	return (luaext_proxy_class *)zend_hash_index_find_ptr(sandbox->proxy_registrations,
														  (zend_ulong)number);
}

/*
 * Instance dispatch. Upvalues: (1) the dispatch registration number, (2) the vetted
 * zend_function, (3) the Lua-visible name. Colon convention: the first
 * argument must be a proxy of this exact class — subclass instances already
 * wrapped as their nearest registered ancestor, so one identity check covers
 * the hierarchy. Everything past self converts through the shared boundary,
 * which is what makes chaining work: a returned registered instance wraps on
 * the way back out.
 */
static int luaext_proxy_method_call(lua_State *L)
{
	luaext_proxy_class *cls = luaext_proxy_resolve(L, 1);
	zend_function *method = (zend_function *)lua_touserdata(L, lua_upvalueindex(2));
	const char *name = lua_tostring(L, lua_upvalueindex(3));
	luaext_proxy_ud *self = luaext_proxy_test(LUAEXT_SB(L), L, 1);
	luaext_phpcall_target target = {0};

	/* A saved `obj.method` can outlive the registration: its number stops
	 * resolving once the record is discarded. */
	if (cls == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "'%s' cannot run: its registration was withdrawn", name);
	}

	if (self == NULL || self->cls != cls) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "method '%s' must be called with a colon (obj:%s(...))", name, name);
	}

	target.fcc = NULL;
	target.fn = luaext_proxy_resolve_method(self->object, cls, method);
	target.bound = self->object;
	target.scope = self->object->ce;
	target.label = name;
	target.first_arg = 2;

	return luaext_phpcall_invoke_target(L, &target);
}

/*
 * Static dispatch. Upvalues: (1) the class registration number, (2) the vetted
 * zend_function, (3) the Lua-visible name, (4) the class table itself — the
 * colon guard: `money:zero()` desugars to `money.zero(money)`, so a first
 * argument that IS the table is that mistake, named with its fix.
 */
static int luaext_proxy_static_call(lua_State *L)
{
	luaext_proxy_class *cls = luaext_proxy_resolve(L, 1);
	zend_function *method = (zend_function *)lua_touserdata(L, lua_upvalueindex(2));
	const char *name = lua_tostring(L, lua_upvalueindex(3));
	luaext_phpcall_target target = {0};

	/* Retirement withdrew the class number, so a stale alias of the table
	 * refuses here. */
	if (cls == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "'%s' cannot run: its registration was withdrawn", name);
	}

	if (lua_gettop(L) >= 1 && lua_rawequal(L, 1, lua_upvalueindex(4))) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "static '%s' is called with a dot (%s.%s(...))", name,
						   ZSTR_VAL(cls->lua_name), name);
	}

	target.fcc = NULL;
	target.fn = method;
	target.bound = NULL;
	target.scope = cls->ce;
	target.label = name;
	target.first_arg = 1;

	return luaext_phpcall_invoke_target(L, &target);
}

/*
 * The exposed constructor, published as `.new` (or its override). Upvalues:
 * (1) the class registration number, (2) the printable "Class.new" name.
 *
 * The proxy is pushed BEFORE the constructor runs, deliberately: from that
 * moment the new object is Lua-owned, so this frame owns nothing across the
 * boundary call and a constructor that throws raises with nothing to leak —
 * the discarded proxy releases the half-constructed object through the
 * ordinary __gc/defer path. (The alternative — holding the object in a local
 * zval across a call that can raise — is exactly the leak the NO_RAISE
 * discipline exists to forbid.)
 */
static int luaext_proxy_new_call(lua_State *L)
{
	luaext_proxy_class *cls = luaext_proxy_resolve(L, 1);
	const char *name = lua_tostring(L, lua_upvalueindex(2));
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_phpcall_target target = {0};
	luaext_proxy_box *box;
	zend_object *object;
	zval instance;
	zend_result init_status;
	luaext_host_crossing instantiation_crossing;

	/* Retirement withdrew the class number, so a stale alias refuses here. */
	if (cls == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "%s cannot run: its registration was withdrawn", name);
	}

	/* The colon guard statics carry, for the same desugaring: `money:new(x)`
	 * is `money.new(money, x)`, and without the check the table crossed as a
	 * shifted first argument into a misleading arity or type refusal. */
	if (lua_gettop(L) >= 1 && lua_rawequal(L, 1, lua_upvalueindex(3))) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "constructor '%s' is called with a dot (%s(...))", name, name);
	}

	if (sandbox == NULL || sandbox->closed || sandbox->L == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_ABORT, true, "%s cannot run: its sandbox is gone", name);
	}

	if (EG(exception) != NULL) {
		luaext_error_raise_from_exception(L);
	}

	/*
	 * Lua-side allocation FIRST, while this frame owns nothing: the shell's
	 * userdata, metatable and GC-list growth are every step of a push that
	 * can raise (a billed allocator hitting memoryBytes longjmps), and a
	 * raise past a freshly-created object's sole reference would leak it.
	 * Only once the shell exists is the PHP object created — object_init_ex()
	 * cannot longjmp, a FAILURE leaves the zval undef — and the two are
	 * married by the binding half, which cannot raise at all.
	 */
	luaext_proxy_reserve_stack(L);
	luaext_proxy_pin(cls);
	box = luaext_proxy_push_shell(sandbox, L, cls);

	luaext_host_frame_enter(sandbox, &instantiation_crossing);
	init_status = object_init_ex(&instance, cls->ce);
	luaext_host_frame_leave(sandbox, &instantiation_crossing);

	if (init_status == FAILURE) {
		/* The shell is collected as any garbage and its finaliser gives the
		 * charge back. Nothing is owned but the pin. */
		luaext_proxy_unpin(sandbox, L, cls);
		luaext_error_raise_from_exception(L);
	}

	if (EG(exception) != NULL) {
		/* Init SUCCEEDED, so the zval holds a fresh object this raise would
		 * strand; the defer queue carries it to the next callback window or the
		 * outermost drain. */
		zend_object_store_ctor_failed(Z_OBJ(instance));
		luaext_defer_zval(sandbox, &instance);
		luaext_proxy_unpin(sandbox, L, cls);
		luaext_error_raise_from_exception(L);
	}

	/*
	 * object_init_ex() cannot longjmp, but it is not free of HOST code: the
	 * first instantiation runs zend_update_class_constants(), whose constant
	 * and default-property ASTs can name a class constant and reach the
	 * autoloader. That PHP may re-enter this sandbox and unregister() the very
	 * class being constructed — which retires the record. The pin taken
	 * before the shell keeps the record's memory valid across that, but the
	 * class itself is withdrawn, so the number is resolved again exactly as at
	 * entry and the build abandoned if it no longer answers (or answers with
	 * another record, which a number never does: it is not reused).
	 */
	if (luaext_proxy_resolve(L, 1) != cls) {
		zend_object_store_ctor_failed(Z_OBJ(instance));
		luaext_defer_zval(sandbox, &instance);
		luaext_proxy_unpin(sandbox, L, cls);
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "%s cannot run: its registration was withdrawn", name);
	}

	if (sandbox->closed || sandbox->L == NULL) {
		/* Effectively unreachable from a script: close() is refused while
		 * the sandbox is inside Lua. Kept as defence, and marked like every
		 * other abandoned instantiation so no destructor runs on it. */
		zend_object_store_ctor_failed(Z_OBJ(instance));
		luaext_defer_zval(sandbox, &instance);
		luaext_proxy_unpin(sandbox, L, cls);
		luaext_error_raise(L, LUAEXT_ERR_ABORT, true, "%s cannot run: its sandbox is gone", name);
	}

	/* The pin kept `cls` valid through the call above, so the re-resolution
	 * is the only question left: whether the class may still be used. The
	 * shell can have been given up meanwhile (see luaext_proxy_bind). */
	object = Z_OBJ(instance);

	if (!luaext_proxy_bind(sandbox, box, cls, object)) {
		zend_object_store_ctor_failed(object);
		luaext_defer_zval(sandbox, &instance);
		luaext_proxy_unpin(sandbox, L, cls);
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "%s cannot run: its proxy was finalised while it was being built", name);
	}

	/* The proxy now holds the record; the build is over. Unpinning cannot
	 * free it, so `cls` stays readable below. */
	luaext_proxy_unpin(sandbox, L, cls);

	/* Lua owns it now; the local reference goes before anything can raise. The drop
	 * registers a collector root, and a full root buffer runs destructors here. */
	luaext_host_zval_release(sandbox, &instance);

	/* Stack: [arg1..argN, proxy] -> [proxy, arg1..argN], so the arguments sit
	 * above first_arg and the proxy survives the call as slot 1. */
	lua_insert(L, 1);

	target.fcc = NULL;
	target.fn = cls->constructor;
	target.bound = object;
	target.scope = cls->ce;
	target.label = ZSTR_VAL(cls->constructor_lua_name);
	target.first_arg = 2;

	/* The engine marks an object whose constructor did not complete so its
	 * destructor never runs. Mark first; the invoke clears the mark itself the
	 * moment the constructor returns without an exception, so a raise that
	 * comes after that (an interrupt delivered at the boundary) still leaves a
	 * healthy object. A throw, a gate refusal or a conversion failure raises
	 * before the constructor completes and leaves the mark in place. */
	zend_object_store_ctor_failed(object);
	target.is_constructor = true;
	(void)luaext_phpcall_invoke_target(L, &target);

	/* Drop the constructor's nil result; the proxy is the value of `.new`. */
	lua_settop(L, 1);

	return 1;
}

/* Operand description for an operator error: class name or Lua type name. */
static const char *luaext_proxy_operand_name(luaext_sandbox *sandbox, lua_State *L, int index)
{
	const luaext_proxy_ud *proxy = luaext_proxy_test(sandbox, L, index);

	return proxy != NULL ? ZSTR_VAL(proxy->cls->lua_name) : luaL_typename(L, index);
}

/*
 * Dispatch a binary metamethod: `method` (or the left operand's override of
 * it) on the left operand, with the right operand as its one argument.
 *
 * Keeps BOTH operands anchored on the stack: removing the left proxy's only
 * anchor would let a mid-call GC finalise it while its zend_object is in use
 * as the receiver — survivable only because the defer queue holds the
 * reference until a drain, and the callback window that drains it runs after
 * the dispatch has finished with the receiver, which is nothing to lean on.
 * The right operand converts from a pushed copy instead;
 * slots 1-2 stay put.
 */
static int luaext_proxy_call_binary(lua_State *L, luaext_proxy_ud *left, zend_function *method,
									const char *label)
{
	luaext_phpcall_target target = {0};

	target.fcc = NULL;
	target.fn = luaext_proxy_resolve_method(left->object, left->cls, method);
	target.bound = left->object;
	target.scope = left->object->ce;
	target.label = label;

	lua_settop(L, 2);
	lua_pushvalue(L, 2);
	target.first_arg = 3;

	return luaext_phpcall_invoke_target(L, &target);
}

/*
 * Binary operator dispatch. Upvalues: (1) the dispatch number, (2) the slot.
 *
 * Both operands must be proxies of the same registered class — one identity
 * check, since subclasses already wrapped as their nearest registered
 * ancestor. Any other shape raises the operator's own catchable error; mixed
 * forms stay named method calls when the wrapper exposes one. Loosening this
 * later is backward-compatible; tightening never would be.
 */
static int luaext_proxy_binop(lua_State *L)
{
	luaext_proxy_class *cls = luaext_proxy_resolve(L, 1);
	int slot = (int)lua_tointeger(L, lua_upvalueindex(2));
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_proxy_ud *left = luaext_proxy_test(sandbox, L, 1);
	luaext_proxy_ud *right = luaext_proxy_test(sandbox, L, 2);

	if (cls == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "'%s' cannot run: its registration was withdrawn",
						   luaext_proxy_ops[slot].symbol);
	}

	if (left == NULL || right == NULL || left->cls != cls || right->cls != cls) {
		const char *first = luaext_proxy_operand_name(sandbox, L, 1);
		const char *second = luaext_proxy_operand_name(sandbox, L, 2);

		if (luaext_proxy_ops[slot].comparison) {
			luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false, "cannot compare %s with %s", first,
							   second);
		}

		if (slot == LUAEXT_PROXY_OP_CONCAT) {
			luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false, "cannot concatenate %s and %s", first,
							   second);
		}

		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false, "cannot apply '%s' to %s and %s",
						   luaext_proxy_ops[slot].symbol, first, second);
	}

	return luaext_proxy_call_binary(L, left, cls->op_methods[slot], luaext_proxy_ops[slot].symbol);
}

/* Unary minus. Upvalue: the dispatch number. Lua passes the operand twice. */
static int luaext_proxy_unop(lua_State *L)
{
	luaext_proxy_class *cls = luaext_proxy_resolve(L, 1);
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_proxy_ud *self = luaext_proxy_test(sandbox, L, 1);
	luaext_phpcall_target target = {0};

	if (cls == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "'-' cannot run: its registration was withdrawn");
	}

	if (self == NULL || self->cls != cls) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false, "cannot apply unary '-' to %s",
						   luaext_proxy_operand_name(sandbox, L, 1));
	}

	lua_settop(L, 1);

	target.fcc = NULL;
	target.fn =
		luaext_proxy_resolve_method(self->object, cls, cls->op_methods[LUAEXT_PROXY_OP_UNM]);
	target.bound = self->object;
	target.scope = self->object->ce;
	target.label = "-";
	target.first_arg = 2;

	return luaext_phpcall_invoke_target(L, &target);
}

/*
 * The __eq metamethod, on every proxy metatable: an equality that tells the
 * truth and can never abort a script. Lua selects __eq for ANY userdata pair
 * (and, under debugMutate, for tables wearing a stolen metatable), so the
 * chain runs in a fixed order, each step making the next sound:
 *
 *   1. both operands are this sandbox's live proxies — else false, without
 *      ever dereferencing foreign memory (luaext_proxy_test guarantees it);
 *   2. pointer-equal objects — true, no PHP call: the same object is always
 *      equal to itself, and `a == a` stays free;
 *   3. proxies of different registered classes — false, no PHP call, which
 *      also keeps `a == b` and `b == a` in agreement across classes;
 *   4. a mapped Equality method, when the class configured one — else false:
 *      the default is pointer semantics.
 */
static int luaext_proxy_eq(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_proxy_ud *left = luaext_proxy_test(sandbox, L, 1);
	luaext_proxy_ud *right = luaext_proxy_test(sandbox, L, 2);

	if (left == NULL || right == NULL) {
		lua_pushboolean(L, 0);
		return 1;
	}

	if (left->object == right->object) {
		lua_pushboolean(L, 1);
		return 1;
	}

	if (left->cls != right->cls || left->cls->op_methods[LUAEXT_PROXY_OP_EQ] == NULL) {
		lua_pushboolean(L, 0);
		return 1;
	}

	return luaext_proxy_call_binary(L, left, left->cls->op_methods[LUAEXT_PROXY_OP_EQ], "==");
}

/*
 * The __tostring metamethod, present only when __toString() was marked.
 * Upvalues: (1) the dispatch number, (2) the class's Lua name — the refusal
 * messages read the STRING, never the record: a forged value (or a saved
 * alias) can reach this closure after its record was reclaimed, and the
 * number resolving is what proves the record is still there to dereference.
 */
static int luaext_proxy_tostring(lua_State *L)
{
	luaext_proxy_class *cls = luaext_proxy_resolve(L, 1);
	luaext_proxy_ud *self = luaext_proxy_test(LUAEXT_SB(L), L, 1);
	luaext_phpcall_target target = {0};

	if (cls == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "'%s' cannot run: its registration was withdrawn",
						   lua_tostring(L, lua_upvalueindex(2)));
	}

	if (self == NULL || self->cls != cls) {
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "tostring() received a value that is not a %s proxy",
						   lua_tostring(L, lua_upvalueindex(2)));
	}

	/* Lua calls __tostring with just the value; drop anything above it so the
	 * boundary converts no stray arguments. */
	lua_settop(L, 1);

	target.fcc = NULL;
	/* The actual class's __toString, when it overrode the registered one. */
	target.fn =
		self->object->ce->__tostring != NULL ? self->object->ce->__tostring : cls->to_string;
	target.bound = self->object;
	target.scope = self->object->ce;
	target.label = "__toString";
	target.first_arg = 2;

	return luaext_phpcall_invoke_target(L, &target);
}

/*
 * The allocating half of planting a class table, run under lua_pcall: every
 * step can raise on a memory error, and the caller is a PHP method body where
 * a raise has nothing to unwind to. Argument 1: the class record, whose
 * class_number the caller assigned before the call and withdraws if it fails.
 */
static int luaext_proxy_plant_table(lua_State *L)
{
	luaext_proxy_class *cls = (luaext_proxy_class *)lua_touserdata(L, 1);
	zend_string *name;
	zend_function *method;

	LUAEXT_INTERNAL_ONLY(L, 1);
	lua_settop(L, 0);
	luaL_checkstack(L, 8, "luaext: no stack to build a class table");

	lua_createtable(L, 0, (int)zend_hash_num_elements(cls->static_methods) + 1);

	ZEND_HASH_MAP_FOREACH_STR_KEY_PTR(cls->static_methods, name, method)
	{
		lua_pushinteger(L, (lua_Integer)cls->class_number);
		lua_pushlightuserdata(L, method);
		lua_pushlstring(L, ZSTR_VAL(name), ZSTR_LEN(name));
		lua_pushvalue(L, 1); /* the table itself, for the colon guard */
		lua_pushcclosure(L, luaext_proxy_static_call, 4);
		lua_setfield(L, 1, ZSTR_VAL(name));
	}
	ZEND_HASH_FOREACH_END();

	if (cls->constructor != NULL) {
		lua_pushinteger(L, (lua_Integer)cls->class_number);
		lua_pushfstring(L, "%s.%s", ZSTR_VAL(cls->lua_name), ZSTR_VAL(cls->constructor_lua_name));
		lua_pushvalue(L, 1); /* the table itself, for the colon guard */
		lua_pushcclosure(L, luaext_proxy_new_call, 3);
		lua_setfield(L, 1, ZSTR_VAL(cls->constructor_lua_name));
	}

	/* Raw, like every host-side write into the globals table: a script-
	 * installed _G metamethod must not run unmetered inside a host call. */
	luaext_sandbox_push_globals(L);
	lua_pushlstring(L, ZSTR_VAL(cls->lua_name), ZSTR_LEN(cls->lua_name));
	lua_pushvalue(L, 1);
	lua_rawset(L, 2);

	return 0;
}

/* Push the proxymts map (metatable -> class light ud), creating it lazily. */
static void luaext_proxy_mts_map(lua_State *L)
{
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_proxymts) == LUA_TTABLE) {
		return;
	}

	lua_pop(L, 1);
	lua_createtable(L, 0, 2);
	lua_pushvalue(L, -1);
	lua_rawsetp(L, LUA_REGISTRYINDEX, &luaext_key_proxymts);
}

/* Push `cls`'s metatable, building and interning it on first use. */
static void luaext_proxy_push_metatable(lua_State *L, luaext_proxy_class *cls)
{
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, cls) == LUA_TTABLE) {
		return;
	}

	lua_pop(L, 1);

	/* The number every dispatch closure below captures as its first upvalue.
	 * Drawn once per record and kept: a rebuilt metatable (the registry entry
	 * was deleted) captures the same number, which is withdrawn only when the
	 * record is discarded. Nothing here can raise. */
	if (cls->dispatch_number == 0) {
		cls->dispatch_number = luaext_proxy_number_assign(LUAEXT_SB(L), cls);
	}

	lua_createtable(L, 0, 4);

	lua_pushcfunction(L, luaext_proxy_release);
	lua_setfield(L, -2, "__gc");

	/* Locked for the same reason every subsystem locks it: a script that
	 * could read this table back out could replace __gc, and one that could
	 * stamp it onto its own value could hand the collector a forged payload. */
	lua_pushboolean(L, 0);
	lua_setfield(L, -2, "__metatable");

	lua_pushcfunction(L, luaext_proxy_eq);
	lua_setfield(L, -2, "__eq");

	/* __index: one shared closure per exposed instance method. A missing
	 * name reads as nil and fails the standard Lua way. */
	{
		zend_string *method_name;
		zend_function *method;

		lua_createtable(L, 0, (int)zend_hash_num_elements(cls->instance_methods));

		ZEND_HASH_MAP_FOREACH_STR_KEY_PTR(cls->instance_methods, method_name, method)
		{
			lua_pushinteger(L, (lua_Integer)cls->dispatch_number);
			lua_pushlightuserdata(L, method);
			lua_pushlstring(L, ZSTR_VAL(method_name), ZSTR_LEN(method_name));
			lua_pushcclosure(L, luaext_proxy_method_call, 3);
			lua_setfield(L, -2, ZSTR_VAL(method_name));
		}
		ZEND_HASH_FOREACH_END();

		lua_setfield(L, -2, "__index");
	}

	if (cls->to_string != NULL) {
		lua_pushinteger(L, (lua_Integer)cls->dispatch_number);
		lua_pushlstring(L, ZSTR_VAL(cls->lua_name), ZSTR_LEN(cls->lua_name));
		lua_pushcclosure(L, luaext_proxy_tostring, 2);
		lua_setfield(L, -2, "__tostring");
	}

	/* A slot's metamethod exists only when mapped; EQ lives inside __eq. */
	{
		int slot;

		for (slot = 0; slot < LUAEXT_PROXY_OP__COUNT; slot++) {
			if (cls->op_methods[slot] == NULL || luaext_proxy_ops[slot].metamethod == NULL) {
				continue;
			}

			lua_pushinteger(L, (lua_Integer)cls->dispatch_number);

			if (slot == LUAEXT_PROXY_OP_UNM) {
				lua_pushcclosure(L, luaext_proxy_unop, 1);
			} else {
				lua_pushinteger(L, slot);
				lua_pushcclosure(L, luaext_proxy_binop, 2);
			}

			lua_setfield(L, -2, luaext_proxy_ops[slot].metamethod);
		}
	}

	/*
	 * Intern map-first: the guard above keys on registry[cls], so that write
	 * must come LAST. Either interning step can raise on memory pressure, and
	 * a raise after registry[cls] existed would hand every later push a
	 * metatable the identity map never learned — permanently refusing the
	 * class's proxies. Torn the other way round, the next push simply builds
	 * afresh and the orphaned map entry is inert.
	 */
	luaext_proxy_mts_map(L);
	lua_pushvalue(L, -2);
	lua_pushlightuserdata(L, cls);
	lua_rawset(L, -3);
	lua_pop(L, 1);

	lua_pushvalue(L, -1);
	lua_rawsetp(L, LUA_REGISTRYINDEX, cls);
}

/*
 * The allocating half of pushing a proxy: a shell wearing `cls`'s
 * metatable. EVERY step that can raise lives here, and the shell owns
 * nothing but a charge — a raise leaves a userdata whose NULL payload makes
 * the finaliser a no-op, and the charge is taken last. The split exists for
 * .new, which must run all raising allocation BEFORE it creates the PHP object
 * whose sole reference would otherwise be stranded by the longjmp.
 *
 * The GC list is deliberately NOT grown here. A reservation this half made
 * would be a promise the caller cannot keep: .new runs object_init_ex()
 * between the halves, that can autoload, and host PHP is free to re-enter the
 * sandbox and push a proxy of its own — which would consume the slack and
 * leave the outer bind writing one past the end. The binding half grows the
 * list itself, against the count it is about to consume.
 */
static luaext_proxy_box *luaext_proxy_push_shell(luaext_sandbox *sandbox, lua_State *L,
												 luaext_proxy_class *cls)
{
	luaext_proxy_box *box;

	/* The caller reserved stack (luaext_proxy_reserve_stack) before pinning
	 * the record: that raise is catchable, so it must precede the pin. */
	box = (luaext_proxy_box *)lua_newuserdatauv(L, sizeof(*box), 0);
	box->magic = LUAEXT_PROXY_BOX_MAGIC;
	box->payload = NULL;
	box->sandbox = sandbox;

	luaext_proxy_push_metatable(L, cls);
	lua_setmetatable(L, -2);

	/* The payload's bytes are the sandbox's memory as much as the box is, and
	 * the charge is taken here, where a refusal can still raise. Last, so a
	 * raise leaves a box with a NULL payload (nothing to give back) rather
	 * than one holding a charge no finaliser would return. From the marker
	 * on, the box is a shell: its finaliser owes the charge back until bind()
	 * takes it over. */
	if (!luaext_alloc_charge(sandbox, sizeof(luaext_proxy_ud))) {
		luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
						   "A %s proxy does not fit in the sandbox's memory budget",
						   ZSTR_VAL(cls->ce->name));
	}

	box->payload = &luaext_proxy_unbound_shell;

	return box;
}

/*
 * The binding half: no step in here can raise. Allocates the payload with a
 * persistent allocation (which ends the process rather than raising on true
 * exhaustion) and lists it; the shell's charge now stands for it.
 *
 * Returns false, binding nothing, when the shell is no longer the one pushed:
 * host PHP ran between the halves (an autoloader inside object_init_ex) and a
 * script may, through the debug library, have reached the shell's box and
 * called its finaliser by hand. The caller treats that as an abandoned build.
 *
 * Ownership: on success the list owns the payload and the object reference
 * taken here; `box` keeps only the pointer.
 */
static bool luaext_proxy_bind(luaext_sandbox *sandbox, luaext_proxy_box *box,
							  luaext_proxy_class *cls, zend_object *object)
{
	luaext_proxy_ud *payload;

	if (box->payload != &luaext_proxy_unbound_shell) {
		return false;
	}

	payload = (luaext_proxy_ud *)pemalloc(sizeof(*payload), 1);

	if (sandbox->proxy_gc_count == sandbox->proxy_gc_cap) {
		size_t cap = sandbox->proxy_gc_cap == 0 ? 8 : sandbox->proxy_gc_cap * 2;

		/* pemalloc never raises: on true OOM it ends the process rather than
		 * longjmping, so growing here keeps this half raise-free. Grown
		 * against the count consumed below, so no window between the test
		 * and the write can widen the gap. */
		sandbox->proxy_gc_items = (luaext_proxy_ud **)perealloc(
			sandbox->proxy_gc_items, cap * sizeof(*sandbox->proxy_gc_items), 1);
		sandbox->proxy_gc_cap = cap;
	}

	payload->magic = 0;
	payload->object = object;
	GC_ADDREF(object);
	payload->cls = cls;
	cls->live_proxies++;
	payload->gc_index = sandbox->proxy_gc_count;
	sandbox->proxy_gc_items[sandbox->proxy_gc_count++] = payload;

	/* Last: only a fully-listed, reference-holding payload is a live proxy. */
	payload->magic = LUAEXT_PROXY_MAGIC;
	box->payload = payload;

	return true;
}

/*
 * Remove a record's metatable from the registry: the class -> metatable
 * interning and the metatable's entry in the proxymts identity map. Called
 * only when no live proxy wears the metatable, so the one thing that can
 * still hold it afterwards is a debugMutate-forged value — which the map
 * removal demotes to the refuse-everywhere shape a stripped proxy already
 * has. No step here allocates, so it is safe from a finaliser.
 */
static void luaext_proxy_scrub_metatable(lua_State *L, luaext_proxy_class *record)
{
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, record) == LUA_TTABLE) {
		if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_proxymts) == LUA_TTABLE) {
			lua_pushvalue(L, -2);
			lua_pushnil(L);
			lua_rawset(L, -3);
		}

		lua_pop(L, 1);
	}

	lua_pop(L, 1);
	lua_pushnil(L);
	lua_rawsetp(L, LUA_REGISTRYINDEX, record);
}

/*
 * Free a retired record whose last proxy has died: unlink it from the
 * retired chain (retire-with-none-alive never linked it), scrub its
 * metatable, release its storage. Frees only C memory, so it is safe from a
 * finaliser too.
 */
static void luaext_proxy_discard(luaext_sandbox *sandbox, lua_State *L, luaext_proxy_class *record)
{
	luaext_proxy_class **link = &sandbox->proxy_retired;

	/* First: from here the record is memory, and a saved dispatch closure
	 * must refuse rather than find it. */
	luaext_proxy_number_withdraw(sandbox, &record->dispatch_number);

	while (*link != NULL) {
		if (*link == record) {
			*link = record->next;
			break;
		}

		link = &(*link)->next;
	}

	luaext_proxy_scrub_metatable(L, record);
	luaext_proxy_class_free(record);
}

/*
 * Reserve the stack a push needs. A first push builds the metatable, whose
 * __index table and per-method upvalues need more room than the conversion
 * layer's per-level reservation was sized for. Both call sites run under a
 * protected frame, so raising is the refusal. This raise is one a script can
 * catch and repeat, so it runs BEFORE the record is pinned.
 *
 * Nothing a script can catch may be raised between luaext_proxy_pin() and
 * luaext_proxy_unpin(): each attempt that did would leave a pin, and a pin
 * keeps a retired record (outside the Lua budget) until the sandbox closes.
 * What runs in that window, and what each step can raise:
 *   - luaext_proxy_push_shell(): lua_newuserdatauv, the metatable build
 *     (lua_createtable, lua_pushcclosure, lua_setfield, lua_rawset, plus the
 *     record's number, which is drawn from a persistent table and cannot
 *     raise) and lua_setmetatable allocate Lua memory, so each can raise a
 *     memory error. The extension turns every memory error into its fatal,
 *     which pcall does not catch. An allocation can also run a collector step,
 *     and so a finaliser: its ordinary error becomes a warning, but an
 *     interrupt or a latched fatal is rethrown (GCTM does so when either is
 *     set, so a CPU or wall limit counts), which is uncatchable as well.
 *     luaext_alloc_charge() refusing raises the memory fatal itself.
 *   - object_init_ex() (new_call only) raises nothing: a PHP exception is
 *     left pending and the caller unpins before it rethrows it, and a PHP
 *     fatal or exit() is a bailout that ends the request.
 *   - luaext_host_frame_enter()/leave(), the registration lookup, the
 *     re-check against `retired`, luaext_proxy_bind() and every defer call
 *     allocate only persistent memory and raise nothing.
 * The uncatchable raises leave the pin set and the record alive until
 * luaext_proxy_shutdown(), which frees both chains and is safe. Every other
 * refusal (a withdrawn registration, a finalised shell, a pending exception)
 * unpins first and raises after.
 */
static void luaext_proxy_reserve_stack(lua_State *L)
{
	luaL_checkstack(L, 8, "luaext: no stack to push a proxy");
}

/* Hold `record` against reclamation while a proxy is built from it. */
static void luaext_proxy_pin(luaext_proxy_class *record)
{
	record->pins++;
}

/*
 * Drop a pin. A retired record nothing else holds is freed here, so the
 * caller must not read it afterwards unless a live proxy still holds it. Pure C
 * work, safe wherever a pin was taken.
 */
static void luaext_proxy_unpin(luaext_sandbox *sandbox, lua_State *L, luaext_proxy_class *record)
{
	if (record->pins > 0) {
		record->pins--;
	}

	if (record->retired && record->pins == 0 && record->live_proxies == 0) {
		luaext_proxy_discard(sandbox, L, record);
	}
}

bool luaext_proxy_try_push(luaext_sandbox *sandbox, lua_State *L, zend_object *object)
{
	luaext_proxy_class *cls = luaext_proxy_find(sandbox, object->ce);
	luaext_proxy_box *box;

	if (cls == NULL) {
		return false;
	}

	/*
	 * Defence in depth, not exercised by any test: both callers of this
	 * function run with the collector's finalisers parked (a callback's result
	 * is pushed under luaext_timers_gc_park, and the host-to-Lua argument push
	 * runs outside a window or inside a host frame, where
	 * luaext_finalizers_deferred answers yes), and no host PHP runs between the
	 * halves, so nothing can unregister the class here today. The pin and the
	 * `retired` check below keep that true if either guard is ever relaxed.
	 */
	luaext_proxy_reserve_stack(L);
	luaext_proxy_pin(cls);
	box = luaext_proxy_push_shell(sandbox, L, cls);

	/* The build allocated, so a finaliser may have unregistered the class. A
	 * retired record must not gain a proxy: refuse; the shell is garbage
	 * whose finaliser gives its charge back. */
	if (cls->retired) {
		zend_string *class_name = object->ce->name;

		luaext_proxy_unpin(sandbox, L, cls);
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "a %s cannot cross into Lua: its registration was withdrawn",
						   ZSTR_VAL(class_name));
	}

	/* Nothing runs between the halves here, so the shell is the one pushed. */
	if (!luaext_proxy_bind(sandbox, box, cls, object)) {
		zend_string *class_name = object->ce->name;

		luaext_proxy_unpin(sandbox, L, cls);
		luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
						   "a %s cannot cross into Lua: its proxy was finalised while it was being "
						   "built",
						   ZSTR_VAL(class_name));
	}

	luaext_proxy_unpin(sandbox, L, cls);

	return true;
}

luaext_proxy_ud *luaext_proxy_test(luaext_sandbox *sandbox, lua_State *L, int index)
{
	const luaext_proxy_box *box = luaext_proxy_box_at(L, index);
	luaext_proxy_ud *payload;

	(void)sandbox;

	/* Gates 1-3 (type, size, metatable) have answered; only now is the box's
	 * first word followed, and then not blindly. */
	if (box == NULL) {
		return NULL;
	}

	payload = box->payload;

	if (payload == NULL || payload == &luaext_proxy_unbound_shell ||
		payload->magic != LUAEXT_PROXY_MAGIC || payload->object == NULL) {
		return NULL;
	}

	return payload;
}

void luaext_proxy_strip(luaext_sandbox *sandbox, lua_State *L, int index)
{
	luaext_proxy_box *box;

	if (luaext_proxy_test(sandbox, L, index) == NULL) {
		return;
	}

	box = (luaext_proxy_box *)lua_touserdata(L, index);
	luaext_proxy_settle(sandbox, L, box);
}

void luaext_proxy_add_gc(const luaext_sandbox *sandbox, zend_get_gc_buffer *buffer)
{
	size_t index;

	for (index = 0; index < sandbox->proxy_gc_count; index++) {
		zend_get_gc_buffer_add_obj(buffer, sandbox->proxy_gc_items[index]->object);
	}
}

/* -------------------------------------------------------------------------
 * Operator mapping
 *
 * PHP has no operator protocol, so operators are mapped, never inferred: the
 * $operators parameter (which overrides everything), else per-method
 * #[LuaOperator] attributes. A mapping is granted for its operator only —
 * being mapped does not make a method callable by name.
 * ---------------------------------------------------------------------- */

/* Which slot an Operator enum case names. -1 is unreachable while the enum
 * and luaext_proxy_ops agree; guarded anyway. */
static int luaext_proxy_op_slot(zend_object *case_object)
{
	zend_string *case_name = Z_STR_P(zend_enum_fetch_case_name(case_object));
	int slot;

	for (slot = 0; slot < LUAEXT_PROXY_OP__COUNT; slot++) {
		if (zend_string_equals_cstr(case_name, luaext_proxy_ops[slot].case_name,
									strlen(luaext_proxy_ops[slot].case_name))) {
			return slot;
		}
	}

	return -1;
}

/* Validate one mapping and store it, or throw and return false. */
static bool luaext_proxy_map_operator(luaext_proxy_class *record, zend_class_entry *ce,
									  const zend_string *method_name, int slot)
{
	zend_function *method;

	if (slot < 0) {
		zend_throw_exception_ex(
			luaext_ce_configuration_error, 0,
			"The operator map for %s names an Operator this build does not know",
			ZSTR_VAL(ce->name));
		return false;
	}

	method = (zend_function *)zend_hash_str_find_ptr_lc(&ce->function_table, ZSTR_VAL(method_name),
														ZSTR_LEN(method_name));

	if (method == NULL) {
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"%s has no method %s() to map to an operator", ZSTR_VAL(ce->name),
								ZSTR_VAL(method_name));
		return false;
	}

	/* Before the method's own checks: a second mapping to a taken slot is a
	 * duplicate whatever the second method looks like. */
	if (record->op_methods[slot] != NULL) {
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"Operator %s is mapped to two methods of %s",
								luaext_proxy_ops[slot].case_name, ZSTR_VAL(ce->name));
		return false;
	}

	{
		/* Static is the one refusal method exposure does not share: statics
		 * back the class table happily, but an operator needs a receiver. */
		const char *refusal = (method->common.fn_flags & ZEND_ACC_STATIC)
								  ? "it is static"
								  : luaext_proxy_method_refusal(method);

		if (refusal != NULL) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"%s::%s() cannot back an operator: %s", ZSTR_VAL(ce->name),
									ZSTR_VAL(method_name), refusal);
			return false;
		}
	}

	if (luaext_proxy_ops[slot].unary) {
		if (method->common.required_num_args != 0) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"%s::%s() must take no required parameters to back unary minus",
									ZSTR_VAL(ce->name), ZSTR_VAL(method_name));
			return false;
		}
	} else if (method->common.required_num_args != 1) {
		zend_throw_exception_ex(
			luaext_ce_configuration_error, 0,
			"%s::%s() must take exactly one required parameter to back a binary operator",
			ZSTR_VAL(ce->name), ZSTR_VAL(method_name));
		return false;
	}

	/*
	 * Comparisons must DECLARE bool: the metamethod's answer becomes control
	 * flow, and a mapping that could return anything else is a mistake best
	 * refused at registration. A vendor method without the declaration is
	 * mapped through a wrapper-subclass override that adds it.
	 */
	if (luaext_proxy_ops[slot].comparison) {
		bool declared = (method->common.fn_flags & ZEND_ACC_HAS_RETURN_TYPE) != 0;

		if (declared) {
			zend_type return_type = method->common.arg_info[-1].type;

			declared = !ZEND_TYPE_IS_COMPLEX(return_type) &&
					   ZEND_TYPE_PURE_MASK(return_type) == MAY_BE_BOOL;
		}

		if (!declared) {
			zend_throw_exception_ex(
				luaext_ce_configuration_error, 0,
				"%s::%s() must declare a bool return to back a comparison operator",
				ZSTR_VAL(ce->name), ZSTR_VAL(method_name));
			return false;
		}
	}

	record->op_methods[slot] = method;

	return true;
}

/*
 * The full mapping pass. Two sources MERGE, and that is deliberate: the map
 * (the $operators parameter, else the #[LuaClass] field) exists to reach
 * inherited vendor methods that cannot carry attributes, while a class's own
 * methods speak for themselves with #[LuaOperator] — a wrapper subclass
 * routinely needs both at once. A slot claimed by both sources is refused as
 * the duplicate it is.
 */
static bool luaext_proxy_collect_operators(luaext_proxy_class *record, zend_class_entry *ce,
										   HashTable *operators)
{
	zend_string *marker;
	zend_function *method;
	bool mapped = true;

	if (operators != NULL) {
		zend_string *method_name;
		zval *op_value;

		ZEND_HASH_FOREACH_STR_KEY_VAL(operators, method_name, op_value)
		{
			ZVAL_DEREF(op_value);

			if (method_name == NULL || ZSTR_LEN(method_name) == 0 ||
				Z_TYPE_P(op_value) != IS_OBJECT ||
				!instanceof_function(Z_OBJCE_P(op_value), luaext_ce_operator)) {
				zend_throw_exception_ex(
					luaext_ce_configuration_error, 0,
					"The operator map for %s must map method names to Operator cases",
					ZSTR_VAL(ce->name));
				return false;
			}

			if (!luaext_proxy_map_operator(record, ce, method_name,
										   luaext_proxy_op_slot(Z_OBJ_P(op_value)))) {
				return false;
			}
		}
		ZEND_HASH_FOREACH_END();
	}

	marker = zend_string_tolower(luaext_ce_lua_operator_attribute->name);

	ZEND_HASH_MAP_FOREACH_PTR(&ce->function_table, method)
	{
		zend_attribute *attribute = zend_get_attribute(method->common.attributes, marker);
		/* The DECLARING class, not the registering one, mirroring
		 * luaext_phpcall_attribute_name(): the attribute's arguments are
		 * constant expressions whose self::/private-constant lookups must
		 * resolve where the attribute was written — function_table carries
		 * inherited methods, and a parent's attribute evaluated in the
		 * child's scope would resolve them wrongly or not at all. */
		zend_class_entry *scope = method->common.scope != NULL ? method->common.scope : ce;
		zend_string *filename = NULL;
		zval marker_object;
		zval holder;
		zval *configured;
		int slot = -1;

		if (attribute == NULL) {
			continue;
		}

		if (scope->type == ZEND_USER_CLASS) {
			filename = scope->info.user.filename;
		}

		if (zend_get_attribute_object(&marker_object, luaext_ce_lua_operator_attribute, attribute,
									  scope, filename) != SUCCESS) {
			mapped = false;
			break;
		}

		ZVAL_UNDEF(&holder);
		configured = zend_read_property(luaext_ce_lua_operator_attribute, Z_OBJ(marker_object),
										ZEND_STRL("operator"), true, &holder);

		if (configured != NULL && Z_TYPE_P(configured) == IS_OBJECT) {
			slot = luaext_proxy_op_slot(Z_OBJ_P(configured));
		}

		zval_ptr_dtor(&holder);
		zval_ptr_dtor(&marker_object);

		mapped = luaext_proxy_map_operator(record, ce, method->common.function_name, slot);

		if (!mapped) {
			break;
		}
	}
	ZEND_HASH_FOREACH_END();

	zend_string_release(marker);

	return mapped;
}

/* -------------------------------------------------------------------------
 * The registry
 * ---------------------------------------------------------------------- */

static void luaext_proxy_class_free(luaext_proxy_class *record)
{
	if (record->instance_methods != NULL) {
		zend_hash_destroy(record->instance_methods);
		pefree(record->instance_methods, 1);
	}

	if (record->static_methods != NULL) {
		zend_hash_destroy(record->static_methods);
		pefree(record->static_methods, 1);
	}

	if (record->lua_name != NULL) {
		zend_string_release(record->lua_name);
	}

	if (record->constructor_lua_name != NULL) {
		zend_string_release(record->constructor_lua_name);
	}

	pefree(record, 1);
}

/* The pipeline past class resolution: everything that needs a vetted ce. */
static bool luaext_proxy_register_with(luaext_sandbox *sandbox, zend_class_entry *ce,
									   HashTable *allowlist, zend_string *lua_name,
									   HashTable *operators)
{
	luaext_proxy_class *walk;
	luaext_proxy_class *record;
	zend_string *resolved_name;
	bool collected;

	/*
	 * Re-checked here, not only at the method boundary: resolving the class
	 * ran the autoloader and evaluating #[LuaClass] instantiated its carrier —
	 * both arbitrary PHP that may have closed this very sandbox.
	 */
	if (!luaext_sandbox_check_building(sandbox)) {
		return false;
	}

	for (walk = sandbox->proxy_classes; walk != NULL; walk = walk->next) {
		if (walk->ce == ce) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"%s is already registered on this sandbox", ZSTR_VAL(ce->name));
			return false;
		}
	}

	/*
	 * The Lua name: parameter, else the unqualified class name. Recorded even
	 * for a class that plants no table, so name collisions are refused by one
	 * rule regardless of what a later registration exposes.
	 */
	if (lua_name != NULL) {
		if (ZSTR_LEN(lua_name) == 0 ||
			memchr(ZSTR_VAL(lua_name), '\0', ZSTR_LEN(lua_name)) != NULL) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"The Lua name for %s must be a non-empty string without NUL "
									"bytes",
									ZSTR_VAL(ce->name));
			return false;
		}

		resolved_name = luaext_proxy_pstr(lua_name);
	} else {
		const char *backslash =
			(const char *)zend_memrchr(ZSTR_VAL(ce->name), '\\', ZSTR_LEN(ce->name));
		const char *short_name = backslash != NULL ? backslash + 1 : ZSTR_VAL(ce->name);

		resolved_name = zend_string_init(
			short_name, ZSTR_LEN(ce->name) - (size_t)(short_name - ZSTR_VAL(ce->name)), 1);
	}

	/*
	 * The claim table covers every registrar — registerLibrary(),
	 * registerObject(), and this — so no registration can ever silently
	 * overwrite another's global. Checked here, claimed only at the very end:
	 * a refused registration must burn nothing.
	 */
	if (!luaext_sandbox_global_available(sandbox, ZSTR_VAL(resolved_name),
										 ZSTR_LEN(resolved_name))) {
		zend_string_release(resolved_name);
		return false;
	}

	record = pecalloc(1, sizeof(*record), 1);
	record->ce = ce;
	record->lua_name = resolved_name;
	record->instance_methods = pemalloc(sizeof(HashTable), 1);
	zend_hash_init(record->instance_methods, 8, NULL, NULL, 1);
	record->static_methods = pemalloc(sizeof(HashTable), 1);
	zend_hash_init(record->static_methods, 8, NULL, NULL, 1);

	if (allowlist != NULL) {
		collected = luaext_proxy_collect_allowlist(record, ce, allowlist);
	} else {
		collected = luaext_proxy_collect_attributed(record, ce);
	}

	/*
	 * Instances of an abstract class cannot exist, so an exposed constructor
	 * on one is a mistake stored — and the class may still register for
	 * proxying, since concrete subclasses wrap as their nearest registered
	 * ancestor.
	 */
	if (collected && record->constructor != NULL &&
		(ce->ce_flags & ZEND_ACC_EXPLICIT_ABSTRACT_CLASS)) {
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"Cannot expose the constructor of abstract %s", ZSTR_VAL(ce->name));
		collected = false;
	}

	if (collected) {
		collected = luaext_proxy_collect_operators(record, ce, operators);
	}

	if (collected && zend_hash_num_elements(record->instance_methods) == 0 &&
		zend_hash_num_elements(record->static_methods) == 0 && record->constructor == NULL &&
		record->to_string == NULL) {
		bool has_operator = false;
		int slot;

		for (slot = 0; slot < LUAEXT_PROXY_OP__COUNT; slot++) {
			if (record->op_methods[slot] != NULL) {
				has_operator = true;
				break;
			}
		}

		if (!has_operator) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"Nothing of %s is exposed: no method carries #[LuaMethod], no "
									"allowlist was given, and no operator is mapped",
									ZSTR_VAL(ce->name));
			collected = false;
		}
	}

	/*
	 * The usability check at the top of this function covered resolving the
	 * class and instantiating the #[LuaClass] carrier, but both collection
	 * passes above materialise attribute objects of their own, and evaluating
	 * an attribute argument that names a class constant reaches the
	 * autoloader. That host PHP may have closed the sandbox out from under a
	 * registration that is otherwise complete -- and unlike an argument whose
	 * type is wrong, a class constant SUCCEEDS, so nothing else here would
	 * notice. Re-check before anything is committed: this gates the plant
	 * step AND the link-and-claim tail below, because an instance-only class
	 * plants no table and would otherwise claim a name on a dead sandbox.
	 */
	if (collected && !luaext_sandbox_check_building(sandbox)) {
		collected = false;
	}

	if (!collected) {
		luaext_proxy_class_free(record);
		return false;
	}

	/*
	 * Plant the class table before the record is linked, so a refusal here is
	 * atomic: on failure the record (and the dead closures inside the
	 * never-published table, which reference it but can never run) is freed
	 * and the script's view of the world is untouched. A class exposing only
	 * instance methods plants nothing and simply becomes eligible to cross.
	 */
	if (zend_hash_num_elements(record->static_methods) > 0 || record->constructor != NULL) {
		lua_State *L = luaext_exec_state(sandbox);
		int status;
		luaext_fatal_scope latch_scope;

		/* The running state can be a coroutine with no ambient slack; refuse
		 * like the sibling registrars rather than trust it. */
		if (!lua_checkstack(L, 4)) {
			zend_throw_exception(luaext_ce_memory_limit_error,
								 "Cannot register a class: the interpreter stack cannot grow", 0);
			luaext_proxy_class_free(record);
			return false;
		}

		/* Committed before the build so the closures can capture it; a
		 * refusal below withdraws it with the record it names. */
		record->class_number = luaext_proxy_number_assign(sandbox, record);

		lua_pushcfunction(L, luaext_proxy_plant_table);
		lua_pushlightuserdata(L, record);
		luaext_fatal_scope_enter(sandbox, &latch_scope);
		const void *armed = luaext_internal_arm(sandbox, record);
		status = luaext_pcall_host(sandbox, L, 1, 0, 0);
		luaext_internal_disarm(sandbox, armed);

		if (status != LUA_OK) {
			luaext_error_throw_from_lua(sandbox, L, status);
			luaext_fatal_scope_leave(sandbox, &latch_scope);
			/* The half-built table is garbage, but its closures hold the
			 * number: withdraw it with the record they name. */
			luaext_proxy_number_withdraw(sandbox, &record->class_number);
			luaext_proxy_class_free(record);
			return false;
		}

		luaext_fatal_scope_leave(sandbox, &latch_scope);
	}

	record->next = sandbox->proxy_classes;
	sandbox->proxy_classes = record;

	/* The name is reserved whether or not a table was planted: an
	 * instance-only class still owns its identity. */
	luaext_sandbox_global_claim(sandbox, ZSTR_VAL(record->lua_name), ZSTR_LEN(record->lua_name));

	return true;
}

bool luaext_proxy_register(luaext_sandbox *sandbox, zend_string *class_name, HashTable *allowlist,
						   zend_string *lua_name, HashTable *operators)
{
	zend_class_entry *ce;
	zval carrier;
	zval holder;
	bool registered;

	ce = zend_lookup_class(class_name);

	if (ce == NULL) {
		/* An autoloader that threw already explains the failure better. */
		if (EG(exception) == NULL) {
			zend_throw_exception_ex(luaext_ce_configuration_error, 0,
									"Cannot register %s: the class does not exist",
									ZSTR_VAL(class_name));
		}

		return false;
	}

	if (ce->ce_flags & ZEND_ACC_INTERFACE) {
		zend_throw_exception_ex(
			luaext_ce_configuration_error, 0,
			"Cannot register interface %s: only classes have instances to proxy",
			ZSTR_VAL(ce->name));
		return false;
	}

	if (ce->ce_flags & ZEND_ACC_TRAIT) {
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"Cannot register trait %s: only the classes that use it have "
								"instances to proxy",
								ZSTR_VAL(ce->name));
		return false;
	}

	if (ce->ce_flags & ZEND_ACC_ENUM) {
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"Cannot register enum %s: enum cases are process-lifetime "
								"singletons, not instances a proxy can own",
								ZSTR_VAL(ce->name));
		return false;
	}

	if (ce->ce_flags & ZEND_ACC_ANON_CLASS) {
		zend_throw_exception(luaext_ce_configuration_error,
							 "Cannot register an anonymous class: it has no usable Lua name", 0);
		return false;
	}

	/*
	 * The #[LuaClass] carrier: each explicit argument that was NOT given falls
	 * back to the attribute's field. A carrier, never a grant — an annotated
	 * class still crosses nothing until a sandbox reaches this function. The
	 * attribute object owns the fallback values, so it stays alive across the
	 * whole pipeline below.
	 */
	ZVAL_UNDEF(&carrier);

	/* One scratch for all three attribute reads, released with the carrier
	 * below -- after register_with, because the values read out of it are
	 * borrowed until then. The attribute class is final with plain
	 * properties, so nothing ever materialises into it; the discipline is
	 * kept anyway so no future property shape can turn these reads into a
	 * leak. */
	ZVAL_UNDEF(&holder);

	{
		zend_string *marker = zend_string_tolower(luaext_ce_lua_class_attribute->name);
		zend_attribute *attribute = zend_get_attribute(ce->attributes, marker);

		zend_string_release(marker);

		if (attribute != NULL) {
			zend_string *filename = ce->type == ZEND_USER_CLASS ? ce->info.user.filename : NULL;
			zval *field;

			if (zend_get_attribute_object(&carrier, luaext_ce_lua_class_attribute, attribute, ce,
										  filename) != SUCCESS) {
				return false;
			}

			if (lua_name == NULL) {
				field = zend_read_property(luaext_ce_lua_class_attribute, Z_OBJ(carrier),
										   ZEND_STRL("luaName"), true, &holder);

				if (field != NULL && Z_TYPE_P(field) == IS_STRING) {
					lua_name = Z_STR_P(field);
				}
			}

			if (allowlist == NULL) {
				field = zend_read_property(luaext_ce_lua_class_attribute, Z_OBJ(carrier),
										   ZEND_STRL("methods"), true, &holder);

				if (field != NULL && Z_TYPE_P(field) == IS_ARRAY) {
					allowlist = Z_ARRVAL_P(field);
				}
			}

			if (operators == NULL) {
				field = zend_read_property(luaext_ce_lua_class_attribute, Z_OBJ(carrier),
										   ZEND_STRL("operators"), true, &holder);

				if (field != NULL && Z_TYPE_P(field) == IS_ARRAY) {
					operators = Z_ARRVAL_P(field);
				}
			}
		}
	}

	registered = luaext_proxy_register_with(sandbox, ce, allowlist, lua_name, operators);

	zval_ptr_dtor(&holder);

	if (!Z_ISUNDEF(carrier)) {
		zval_ptr_dtor(&carrier);
	}

	return registered;
}

luaext_proxy_class *luaext_proxy_find(const luaext_sandbox *sandbox, const zend_class_entry *ce)
{
	const zend_class_entry *ancestor;

	/*
	 * Nearest registered ancestor: the instance's own class first, then each
	 * parent in turn. Interfaces are never consulted — "nearest" has no
	 * meaning across a lattice.
	 */
	for (ancestor = ce; ancestor != NULL; ancestor = ancestor->parent) {
		luaext_proxy_class *record;

		for (record = sandbox->proxy_classes; record != NULL; record = record->next) {
			if (record->ce == ancestor) {
				return record;
			}
		}
	}

	return NULL;
}

void luaext_proxy_retire_name(luaext_sandbox *sandbox, lua_State *L, const zend_string *lua_name)
{
	luaext_proxy_class **link = &sandbox->proxy_classes;

	while (*link != NULL) {
		luaext_proxy_class *record = *link;

		if (zend_string_equals(record->lua_name, lua_name)) {
			*link = record->next;
			record->retired = true;

			/* First, so a stale class-table alias refuses from this instant
			 * and the record's fate stops depending on who still holds one. */
			luaext_proxy_number_withdraw(sandbox, &record->class_number);

			if (record->live_proxies == 0 && record->pins == 0) {
				/* Nothing dispatches through it: gone now, metatable and
				 * all, so swap loops cannot accumulate dead records. The
				 * dispatch number goes too — a saved `obj.method` outliving
				 * every proxy must refuse, not find the freed record. */
				record->next = NULL;
				luaext_proxy_number_withdraw(sandbox, &record->dispatch_number);
				luaext_proxy_scrub_metatable(L, record);
				luaext_proxy_class_free(record);
				return;
			}

			/* Retired, not freed: the metatable's closures still reference
			 * this record through light userdata, and proxies a script
			 * already holds keep dispatching through them. The last such
			 * proxy's finaliser reclaims it. A record only a build pins
			 * waits here too, and the build's unpin reclaims it. */
			record->next = sandbox->proxy_retired;
			sandbox->proxy_retired = record;
			return;
		}

		link = &record->next;
	}
}

/*
 * Delist and free every payload still listed. With `run_destructors` each
 * object is then released directly (no collector can run in a state that will
 * never execute again, so the defer queue has nothing to protect); without it
 * the objects are left to the request's own memory, which is the only thing
 * safe once a bailout is propagating.
 *
 * The entry is popped, discharged and freed BEFORE its object is released: a
 * destructor may exit (a bailout lands in the close path, which frees what is
 * left through luaext_proxy_shutdown), throw, or close the sandbox, and none
 * of those can meet this entry again.
 */
static void luaext_proxy_free_listed(luaext_sandbox *sandbox, bool run_destructors)
{
	while (sandbox->proxy_gc_count > 0) {
		luaext_proxy_ud *payload = sandbox->proxy_gc_items[--sandbox->proxy_gc_count];
		zend_object *object = payload->object;

		payload->magic = 0;
		payload->object = NULL;
		payload->cls = NULL;
		pefree(payload, 1);
		luaext_alloc_discharge(sandbox, sizeof(luaext_proxy_ud));

		if (run_destructors && object != NULL) {
			zval carrier;

			/* Queued, one by one, so each destructor's exception meets the rest under the rule
			 * for the order, whatever the state of the collector (the close's last drain
			 * releases them). */
			ZVAL_OBJ(&carrier, object);
			luaext_defer_zval(sandbox, &carrier);
		}
	}
}

void luaext_proxy_release_abandoned(luaext_sandbox *sandbox)
{
	luaext_proxy_free_listed(sandbox, true);
}

static void luaext_proxy_free_chain(luaext_proxy_class *record)
{
	while (record != NULL) {
		luaext_proxy_class *next = record->next;

		luaext_proxy_class_free(record);
		record = next;
	}
}

void luaext_proxy_shutdown(luaext_sandbox *sandbox)
{
	/* Whatever a finaliser never reached: no host code, see the header. */
	luaext_proxy_free_listed(sandbox, false);

	luaext_proxy_free_chain(sandbox->proxy_classes);
	sandbox->proxy_classes = NULL;

	luaext_proxy_free_chain(sandbox->proxy_retired);
	sandbox->proxy_retired = NULL;

	/* With the records: the table only points at them, and by now the state
	 * is closed or abandoned, so no closure can resolve a number again. */
	if (sandbox->proxy_registrations != NULL) {
		zend_hash_destroy(sandbox->proxy_registrations);
		pefree(sandbox->proxy_registrations, 1);
		sandbox->proxy_registrations = NULL;
	}

	/* The list is empty now; the storage is what remains. */
	if (sandbox->proxy_gc_items != NULL) {
		pefree(sandbox->proxy_gc_items, 1);
		sandbox->proxy_gc_items = NULL;
	}

	sandbox->proxy_gc_count = 0;
	sandbox->proxy_gc_cap = 0;
}
