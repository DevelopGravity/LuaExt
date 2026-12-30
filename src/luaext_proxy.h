/*
 * luaext — PHP object proxies.
 *
 * A host registers a class per sandbox with Sandbox::registerClass(); from
 * then on instances of that class (or its subclasses) cross into Lua as full
 * userdata proxies instead of being refused by the conversion layer. This
 * header owns the registry of registered classes; the proxy userdata itself,
 * its metatables and its dispatch closures build on these records.
 *
 * Trust model, kept narrow on purpose so nobody widens it by accident:
 * registration is the grant, is per sandbox, and is one-way for the sandbox's
 * lifetime. Attributes on a class are configuration carriers, never grants.
 */

#ifndef LUAEXT_PROXY_H
#define LUAEXT_PROXY_H

#include "luaext_types.h"

/*
 * Lua operator slots a mapped method may back. Mirrors the Operator enum in
 * the stub; luaext_proxy.c owns the name table that ties the two together.
 */
typedef enum {
	LUAEXT_PROXY_OP_LT = 0,
	LUAEXT_PROXY_OP_LE,
	LUAEXT_PROXY_OP_EQ,
	LUAEXT_PROXY_OP_ADD,
	LUAEXT_PROXY_OP_SUB,
	LUAEXT_PROXY_OP_MUL,
	LUAEXT_PROXY_OP_DIV,
	LUAEXT_PROXY_OP_MOD,
	LUAEXT_PROXY_OP_POW,
	LUAEXT_PROXY_OP_UNM,
	LUAEXT_PROXY_OP_CONCAT,
	LUAEXT_PROXY_OP__COUNT
} luaext_proxy_op;

/*
 * One registered class. Everything in here is persistent (pemalloc'd, or
 * persistent zend_strings, or engine-owned pointers): the registry is torn
 * down by luaext_proxy_shutdown() on the close path, which can run from the
 * RSHUTDOWN sweep.
 *
 * The zend_function pointers are borrowed from the class's own function
 * table, which outlives every sandbox on the thread; the zend_class_entry is
 * borrowed the same way.
 */
struct luaext_proxy_class {
	zend_class_entry *ce;

	/* The global-table name. Always recorded — collision checks apply even to
	 * a class that plants no table — but a table is only created when statics
	 * or a constructor exist. */
	zend_string *lua_name;

	/* lua name (persistent zend_string) -> zend_function*, no value dtor. */
	HashTable *instance_methods;
	HashTable *static_methods;

	/* NULL unless exposed. */
	zend_function *constructor;
	zend_string *constructor_lua_name; /* "new" or the #[LuaMethod] override */

	/* NULL unless __toString is marked or allowlisted. */
	zend_function *to_string;

	/* NULL = slot unmapped. Filled by operator validation. */
	zend_function *op_methods[LUAEXT_PROXY_OP__COUNT];

	/*
	 * Reclamation bookkeeping. A record unregister() retires is freed the
	 * moment its LAST proxy dies (its metatable scrubbed from the registry
	 * alongside it), so swap loops cannot grow the retired chain without
	 * bound — a retired record lives exactly as long as something still
	 * dispatches through it.
	 */
	bool retired;
	size_t live_proxies;

	/* Builds in progress. A proxy is built in two halves with Lua allocation
	 * (a collector step, so a script finaliser) and sometimes host PHP between
	 * them; either can reach unregister(). A record pinned for the build is
	 * retired like any other but not freed until the last pin drops, exactly
	 * as if a live proxy held it. Pins and payload are separate concerns: the
	 * count says nothing about what the userdata holds. An uncatchable raise
	 * inside the build (a memory fatal, or an interrupt or latched fatal the
	 * collector rethrows from a finaliser) longjmps past the unpin and leaves
	 * the pin set; the record then lives until luaext_proxy_shutdown(), which
	 * frees both chains and is safe. */
	size_t pins;

	/*
	 * What a dispatch closure captures instead of a pointer: a registration
	 * number, a lua_Integer drawn from the sandbox's counter. The counter only
	 * rises, so a number is never handed out twice and a stale closure can never
	 * be answered by another class's record. The sandbox keeps a persistent table
	 * from number to record (proxy_registrations); a closure resolves its number
	 * on every call and refuses when nothing answers. Nothing Lua owns is
	 * pointed at, so a script that rewrites the registry, a metatable or a
	 * closure's neighbours cannot leave the record or the closure holding memory
	 * that is gone.
	 *
	 * Each record owns up to two numbers with different lifetimes. The class
	 * table's closures capture `class_number`, withdrawn when the class is
	 * unregistered. The metatable's instance-dispatch closures capture
	 * `dispatch_number`, withdrawn only when the record is discarded: a held
	 * proxy keeps dispatching through a retired record, and a saved `obj.method`
	 * refuses the moment the record is gone.
	 */
	/* The registration number the planted class table's closures capture; 0
	 * when no table was planted, and again once unregistration withdrew it. */
	uint64_t class_number;

	/* The registration number the metatable's instance-dispatch closures
	 * capture. Unregistration leaves it valid (proxies a script already holds
	 * keep dispatching through the retired record); discarding the record
	 * withdraws it. 0 until the metatable is first built. */
	uint64_t dispatch_number;

	struct luaext_proxy_class *next;
};

/*
 * The proxy payload: one PHP object and the bookkeeping around it.
 *
 * The payload is persistent memory owned by the sandbox's live-proxy list, NOT
 * by Lua: a script with debugMutate can strip a metatable's __gc, and Lua then
 * frees the userdata with no finaliser to tell the list. Everything the list
 * points at must therefore live outside the Lua heap. The userdata holds only
 * a luaext_proxy_box naming the payload, and the payload is freed by whoever
 * delists it: the finaliser (or a strip), or luaext_proxy_release_abandoned() /
 * luaext_proxy_shutdown() for whatever the finaliser never reached.
 *
 * `object` holds one refcount from the moment the proxy is bound; __gc hands
 * it to the defer queue rather than releasing in the collector. `gc_index` is
 * the payload's slot in the sandbox's live-proxy list, which is what get_gc
 * reports to PHP's cycle collector and stats() counts.
 */
#define LUAEXT_PROXY_MAGIC 0x4C585072u /* "LXPr" */

struct luaext_proxy_ud {
	uint32_t magic;
	zend_object *object;	 /* NULL once finalised */
	luaext_proxy_class *cls; /* the nearest registered ancestor it wrapped as */
	size_t gc_index;
};

/*
 * What the Lua userdata holds: a pointer to its payload and a magic of its
 * own. The magic is what tells a box from another userdata of the same size
 * (a script with debugMutate can hand any finaliser or metamethod any
 * userdata): no pointer is followed before it has been read, and no script can
 * write it. Every struct that lives in a userdata has a distinct magic.
 *
 * `payload` is NULL once the proxy was settled (finalised, stripped or
 * released by hand) and the address of a private marker between the moment the
 * shell is charged and the moment it is bound; neither is a live proxy.
 * Ownership of a bound payload is the sandbox's list, never this box.
 */
#define LUAEXT_PROXY_BOX_MAGIC 0x4C584278u /* "LXBx" */

typedef struct luaext_proxy_box {
	uint32_t magic; /* LUAEXT_PROXY_BOX_MAGIC, written once at creation */
	luaext_proxy_ud *payload;
	luaext_sandbox *sandbox; /* the sandbox whose list owns the payload */
} luaext_proxy_box;

_Static_assert(
	offsetof(luaext_proxy_box, magic) == 0,
	"the magic is the first field, so the box types that share a size are told apart by it");

/*
 * Push a proxy for `object` if its class (or an ancestor) is registered.
 * Returns false — pushing nothing — when unregistered, so the caller falls
 * through to the conversion layer's refusal. May raise on memory pressure;
 * callers are already inside a raise-safe conversion context.
 */
bool luaext_proxy_try_push(luaext_sandbox *sandbox, lua_State *L, zend_object *object);

/*
 * The live proxy at `index`, or NULL for anything else. Never raises and
 * never dereferences foreign memory. Metamethods hand this ANY value — under
 * debugMutate a script can stamp a real proxy metatable onto a plain table —
 * so the gates run in this order, each one making the next read sound:
 *   1. lua_type(L, index) == LUA_TUSERDATA
 *   2. lua_rawlen(L, index) == sizeof(luaext_proxy_box) and the box's own
 *      magic is LUAEXT_PROXY_BOX_MAGIC
 *   3. the value's metatable answers in the luaext_key_proxymts map
 *   4. the box's payload is neither NULL nor the unbound marker
 *   5. payload->magic == LUAEXT_PROXY_MAGIC and object != NULL
 * The size alone proves little (a box is one pointer, a common size): the
 * metatable is the proof that the first word is ours to follow.
 *
 * Returns the payload, which the sandbox's list owns. It stays valid only
 * until the proxy is next settled — by a finaliser, a strip, or a script
 * calling __gc by hand — so a caller reads what it needs BEFORE any call that
 * can run Lua or PHP and never holds the pointer across one.
 */
luaext_proxy_ud *luaext_proxy_test(luaext_sandbox *sandbox, lua_State *L, int index);

/* The __gc of a proxy, exposed for luaext_finalizer_is_host_only() to compare by address. */
int luaext_proxy_release(lua_State *L);

/*
 * Release the payload of the live proxy at `index`, if it is one: cut from
 * the live list, PHP reference deferred, record accounting settled. The Lua
 * value itself is untouched — it simply stops being one of ours. This is for
 * debug.setmetatable under debugMutate, which detaches the metatable the
 * finaliser rides on: the shell would never be finalised as a proxy again,
 * and its wrapped object would leak for the request. A no-op for anything
 * that is not a live proxy.
 */
void luaext_proxy_strip(luaext_sandbox *sandbox, lua_State *L, int index);

/*
 * Report every live proxy's wrapped object to the cycle collector. Without
 * this, a script-held proxy of an object that (transitively) references its
 * own Sandbox is a cycle no collector can see, and the whole sandbox leaks
 * until process end.
 */
void luaext_proxy_add_gc(const luaext_sandbox *sandbox, zend_get_gc_buffer *buffer);

/*
 * Resolve, validate and store a registration.
 *
 * `class_name` is looked up (autoloading applies); `allowlist` overrides
 * method attributes exactly as registerObject()'s does; `lua_name` overrides
 * the default unqualified class name; `operators` maps method names to
 * Operator enum cases. NULL means "not given" for each.
 *
 * Returns false with a ConfigurationError (or the autoloader's own
 * exception) thrown; on refusal nothing is stored and the script-visible
 * world is untouched.
 */
bool luaext_proxy_register(luaext_sandbox *sandbox, zend_string *class_name, HashTable *allowlist,
						   zend_string *lua_name, HashTable *operators);

/*
 * The record a crossing instance wraps as: the class itself, or its nearest
 * registered ancestor walking the parent chain. NULL when unregistered —
 * the caller falls through to the conversion layer's refusal.
 */
luaext_proxy_class *luaext_proxy_find(const luaext_sandbox *sandbox, const zend_class_entry *ce);

/*
 * Retire the class registered under `lua_name`, if any: unlink it from the
 * find chain so NEW instances stop wrapping, while proxies a script already
 * holds keep working — an object a script was given cannot be taken back.
 * The record is freed (and its metatable scrubbed from the registry) once no
 * live proxy references it: immediately when none do, else when the last one
 * dies. A no-op for non-class names.
 */
void luaext_proxy_retire_name(luaext_sandbox *sandbox, lua_State *L, const zend_string *lua_name);

/*
 * Release every payload the list still holds, running PHP destructors as
 * ordinary host code. Used where finalisers did not run for a proxy: an
 * abandoned state (in_lua above zero), where lua_close() is refused and the
 * heap is lost, and the close of a state whose proxies had their __gc
 * stripped. Each entry is delisted and its payload freed BEFORE its object is
 * released, so a destructor that exits, throws or closes the sandbox cannot
 * meet an entry twice; the sandbox is already marked closed, so one that
 * re-enters meets a ClosedSandboxError. Safe to call twice.
 */
void luaext_proxy_release_abandoned(luaext_sandbox *sandbox);

/*
 * Free the registry — live and retired — and everything the records own,
 * including any payload still listed. Runs no host code, so it is safe on the
 * bailout path: a payload freed here has its object left to the request's own
 * memory, never destructed. The normal close path calls
 * luaext_proxy_release_abandoned() first, which is what runs the destructors.
 */
void luaext_proxy_shutdown(luaext_sandbox *sandbox);

#endif /* LUAEXT_PROXY_H */
