/*
 * luaext — releasing PHP references outside Lua's collector.
 *
 * Hazard: a Lua __gc finaliser runs inside the collector, and
 * several of ours drop the last reference to a PHP object. Dropping it calls
 * that object's __destruct, which is arbitrary user code, and arbitrary user
 * code may call back into the very sandbox whose collector is mid-sweep.
 * Re-entering a lua_State from inside its own GC is undefined behaviour: the
 * collector is walking structures the re-entrant call is free to mutate.
 *
 * It is not hypothetical. Any host that writes
 *
 *     $sandbox->registerLibrary('svc', ['go' => [$service, 'method']]);
 *
 * hands the closure storage a reference to $service. When Lua collects the
 * closure, zend_fcc_dtor() may run ~Service::__destruct(), and nothing stops
 * that destructor touching the sandbox.
 *
 * Approach: finalisers hand ownership to this queue instead of releasing it.
 * The queue drains at a point where no Lua execution is in progress. What the
 * finaliser gives up is only the *timing* of the release, which nothing depends
 * on -- Lua already made no promise about when __gc runs.
 *
 * Drain points:
 *   - the outermost return from Lua, where in_lua falls to zero (luaext_exec.c),
 *     except while an unwind or graceful exit is pending: a throwing destructor
 *     would replace the exit, so the queue is left intact and drains at the next
 *     outermost call or in luaext_defer_shutdown()
 *   - immediately after lua_close(), where the state no longer exists at all
 *     (luaext_sandbox.c)
 *
 * The queue is persistent (pemalloc) rather than request-allocated, for the same
 * reason the closure's name is: __gc also runs from lua_close() during the
 * request-shutdown sweep, by which point the request allocator is gone.
 */

#ifndef LUAEXT_DEFER_H
#define LUAEXT_DEFER_H

#include "luaext_types.h"

/*
 * Take ownership of `fcc` and release it at the next drain. `sandbox` must not
 * be NULL -- a finaliser that can run without one releases directly instead.
 *
 * Cannot fail: the queue grows with the persistent allocator, which ends the
 * process on true exhaustion rather than returning. A degraded release-anyway
 * path here would be the exact re-entrancy this queue exists to prevent.
 */
void luaext_defer_fcc(luaext_sandbox *sandbox, zend_fcall_info_cache *fcc);

/*
 * Take ownership of `value` and release it at the next drain. `value` is left
 * UNDEF, so the caller cannot double-release it.
 *
 * Same contract as above.
 */
void luaext_defer_zval(luaext_sandbox *sandbox, zval *value);

/*
 * As luaext_defer_zval(), for a value whose retention was charged against the
 * sandbox budget. The `charge` stays held while the value sits in the queue and
 * is given back by the drain once the value is really released -- discharging
 * at queue time would let a script recycle the budget while the object (and
 * everything it pins) is still alive.
 */
void luaext_defer_zval_charged(luaext_sandbox *sandbox, zval *value, size_t charge);

/*
 * Release everything queued so far.
 *
 * Re-entrant by construction: the pending items are detached before any of them
 * is released, so a destructor that calls back into this sandbox and triggers
 * another drain finds an empty queue rather than the list it is being released
 * from.
 */
void luaext_defer_drain(luaext_sandbox *sandbox);

/* Release the queue's own storage. Drains first. */
void luaext_defer_shutdown(luaext_sandbox *sandbox);

/*
 * Free the queue's storage after a bailout WITHOUT releasing what it holds: no
 * host code may run once a bailout is unwinding. The queued host values are
 * request memory the engine reclaims wholesale.
 */
void luaext_defer_discard(luaext_sandbox *sandbox);

/*
 * The ledger of host resources a userdata stands for (see luaext_owned in
 * luaext_types.h).
 *
 * luaext_owned_add() lists `payload`, which the caller allocated persistently
 * and which `release` will free. It cannot fail: the persistent allocator ends
 * the process on true exhaustion. `charged` is what the caller already billed to
 * the sandbox's memory ledger for the entry and everything it owns, taken with
 * luaext_owned_cost() BEFORE the payload was allocated (a refusal can still
 * raise there); the release gives exactly that back.
 *
 * luaext_owned_cost() is the size of an entry plus `payload_bytes`.
 *
 * luaext_owned_release() unlinks `node`, calls its release function and frees
 * it. The caller clears the box's `node` first, so a second finaliser finds
 * nothing.
 *
 * luaext_owned_release_all() releases every entry still listed, each unlinked
 * before its release runs so a destructor that re-enters cannot meet it twice.
 * With `run_host_code` false it runs no PHP code (the bailout path).
 */
luaext_owned *luaext_owned_add(luaext_sandbox *sandbox, void *payload,
							   luaext_owned_release_fn release, size_t charged);
size_t luaext_owned_cost(size_t payload_bytes);
void luaext_owned_release(luaext_sandbox *sandbox, luaext_owned *node, bool run_host_code);
void luaext_owned_release_all(luaext_sandbox *sandbox, bool run_host_code);

#endif /* LUAEXT_DEFER_H */
