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
 *   - the end of a host callback that leaves no other host frame open and no
 *     finaliser running (luaext_phpcall.c, the callback window), so a loop over host
 *     objects releases them as it goes
 *   - the return of a nested call into the host callback that made it, while that callback
 *     is still running and no frame below holds what the queue could release
 *     (luaext_exec.c, luaext_nested_drain_allowed)
 *   - the outermost return from Lua, where in_lua falls to zero (luaext_exec.c), not
 *     while an exit is pending: the queue is then left for the next outermost call
 *     or the final drain
 *   - the final drain of a closed sandbox, after lua_close() (luaext_defer_final_drain)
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

/* Why a pass over the queue stops early. */
typedef enum {
	/* At the engine's exit sentinel: nothing may run after exit(). */
	LUAEXT_DEFER_STOP_AT_EXIT,
	/* At any pending exception, which the caller will raise. */
	LUAEXT_DEFER_STOP_AT_ANY_PENDING,
} luaext_defer_stop;

/*
 * The outermost drain, run when the outermost call has returned. Releases what is
 * queued; stops at an exit a destructor asks for, leaving the rest queued (a pass that
 * starts with an exit already pending does nothing). The exception pending on entry
 * is held aside and stays on top of what the destructors throw; an exit they ask for
 * replaces it. Re-entrant: the items are detached before any is released, so a
 * destructor that re-enters finds an empty queue. If the sandbox was closed meanwhile
 * the pass ends with the final drain.
 */
void luaext_defer_drain(luaext_sandbox *sandbox);

/*
 * The callback window: releases what is queued at the end of a host callback while
 * the script still runs. Only for a moment when no host frame is open, no finaliser
 * runs and no fatal is latched; the caller checks. Does nothing with an exception
 * pending. One item at a time, each taken off the queue first, at most as many as
 * were queued on entry; stops at the first release that leaves anything pending
 * (the caller raises it, luaext_error_raise_from_exception) and keeps the rest queued.
 * Bracketed as a host crossing: with billHostTime off both clocks pause for the time
 * the destructors take, it is recorded as host time, and no finaliser of the script
 * runs inside it.
 */
void luaext_defer_drain_in_call(luaext_sandbox *sandbox);

/*
 * Releases what is queued as a nested call returns to a host callback that is still
 * running, or after a callback that failed; the caller has checked
 * luaext_nested_drain_allowed() or the window's own conditions. With nothing pending
 * it is luaext_defer_drain_in_call(). With an exception pending (the call failed) it
 * is held aside and every item is released; it stays on top of what the destructors
 * throw, except that Lua still runs, so a fatal exception from a destructor goes above
 * a catchable one (luaext_exception_put_back). An exit pending or asked for stops the
 * pass.
 */
void luaext_defer_drain_nested(luaext_sandbox *sandbox);

/*
 * Whether a nested call that has just returned into a host callback may release the
 * queue now: inside a callback (in_php above zero) with no FileSystem, resolver or
 * release frame open (in_host_service zero), no latched fatal, no interrupt flagged, no
 * coroutine sweep, and no finaliser of the script running (lua_gc answers -1: what a
 * destructor threw there would be dropped as a warning).
 */
bool luaext_nested_drain_allowed(luaext_sandbox *sandbox, lua_State *L);

/*
 * The window a host callback's return gives the finalisers that were refused inside a
 * host frame (luaext_finalizers_would_defer). With the ledger near its limit a full
 * collection is made first, so the garbage that holds the budget is finalised and, by
 * the next cycle, freed. A few loads when nothing waits.
 */
void luaext_finalizers_run_host_only(lua_State *L, luaext_sandbox *sandbox);

/*
 * Whether `finalizer`, the C function a light C value gives as __gc, is one of
 * the extension's own that runs neither script code nor host PHP and may
 * therefore run inside a host frame: an error value's, a callable's and a
 * proxy's. They hand what they hold to this queue and touch nothing else.
 * Decided by the function's address alone, never by a name, a field or a
 * metatable, which a debugMutate script can rewrite. The VFS file's and the io
 * library's finalisers call the FileSystem, the VFS string box's and the
 * conversion's reference owner gain nothing from it: none are in the set.
 */
bool luaext_finalizer_is_host_only(lua_CFunction finalizer);

/*
 * Sets the pending exception aside for a release that can run a destructor while Lua
 * still runs (in_lua above zero), and returns it: NULL when none is pending, no Lua
 * runs, or it is an exit sentinel. The caller owns it until it hands it to
 * luaext_exception_put_back() on the same path; `*opline` is what the engine needs back
 * with it. Lua running changes the rule: the chain goes on into the script, where only
 * the class on top decides whether pcall may catch it, so a fatal exception goes above
 * a catchable one instead of PHP's "the newest on top".
 */
zend_object *luaext_exception_hold_aside(luaext_sandbox *sandbox, const zend_op **opline);

/*
 * Puts `held` (from luaext_exception_hold_aside(), or NULL) back against whatever the
 * release threw, through luaext_exception_meet(): nothing thrown, `held` is pending
 * again; a fatal one (not a RuntimeError) is above a catchable one; of the same kind
 * the one thrown is on top, or `held` with `held_wins_ties` (the call's own, as at a drain).
 */
void luaext_exception_put_back(luaext_sandbox *sandbox, zend_object *held, const zend_op *opline,
							   bool held_wins_ties);

/*
 * Where two exceptions meet: the one function every such place uses (the drains, the
 * callback window, the call-end flush, the end of a call, the delivery of a latched
 * breach). `*top` is the exception the caller holds, `later` the one that met it; each
 * is one reference owned by the caller, `*top` is set to what the caller holds
 * afterwards and `later` is consumed. Nothing is pending while it runs, and it runs no
 * destructor and throws nothing: zend_exception_set_previous() releases the exception
 * it is asked to add when the chains share any exception or the top is an exit, and
 * that release can run a destructor whose exception or exit() would be lost. Rules:
 *   1. the same object: the extra reference is dropped;
 *   2. an exit replaces everything: an unwind exit before a graceful exit before
 *      anything else, the first of two of a kind staying; what loses is given up;
 *   3. the policy decides which is above; the other is chained beneath it only when
 *      the chains have nothing in common (a chain past a bound counts as sharing);
 *   4. what is not chained is given up: an exit sentinel is released, anything else is
 *      queued and released once at a drain. With TOP_STAYS_UNLESS_CHAINED a `later`
 *      that holds the top on its own chain becomes the top, the old top beneath it.
 */
typedef enum {
	/* The caller's top stays on top. */
	LUAEXT_MEET_TOP_STAYS,
	/* As above, but a later one that holds the top on its chain becomes the top (no script runs after). */
	LUAEXT_MEET_TOP_STAYS_UNLESS_CHAINED,
	/* A fatal exception (anything but a RuntimeError) is above a catchable one; equal kinds: the top stays. */
	LUAEXT_MEET_FATAL_ABOVE_TOP_TIES,
	/* The same, but between equal kinds `later` is above. */
	LUAEXT_MEET_FATAL_ABOVE_LATER_TIES,
	/*
	 * The order of what a sandbox's teardown throws while an exception is under way: the
	 * later one is above, as plain PHP chains what destructors throw, unless a call into
	 * Lua is open in any sandbox of the thread (luaext_sandbox_any_call_open): the script
	 * there catches only what is on top, so a fatal exception (not a RuntimeError) is
	 * above a catchable one whichever came first, and of equal kinds the later is above.
	 * Decided when the two meet. A later one that holds the top on its own chain leaves
	 * the top where it is, as with TOP_STAYS_UNLESS_CHAINED.
	 */
	LUAEXT_MEET_DESTRUCTION_ORDER,
} luaext_meet_policy;

void luaext_exception_meet(luaext_sandbox *sandbox, zend_object **top, zend_object *later,
						   luaext_meet_policy policy);

/*
 * The engine's protocol for running a destructor from a PHP user frame, for code that
 * releases host objects with its own exception set aside. USE IT whenever extension code
 * can run host destructors (or other host code) directly in the current PHP user frame
 * (a dtor_obj or free_obj handler, so a sandbox released by `unset()` or a function's end)
 * AND takes the pending exception off the engine while it does: without it the frame's
 * opline is left at the exception handler of a throw that is no longer pending, and an
 * exception a destructor throws is looked for a handler at an opline of another function,
 * so the caller's catch and finally are skipped. What zend_objects_destroy_object() does
 * for one destructor, done once for a series:
 *   - begin(): before the pending exception is taken off. Remembers the frame's real
 *     opline (the frame's own, or EG(opline_before_exception) when the frame is already at
 *     the exception handler) and puts it back in the frame. Does nothing when the current
 *     frame is not PHP user code (an internal method such as close(), or no frame).
 *   - rearm(): before every destructor run: the engine's rethrow after a call that threw
 *     records the frame's opline only when the frame is not already at the handler.
 *   - end(): when the exception is pending again: the frame is put at the handler and
 *     EG(opline_before_exception) is the remembered opline, whichever exception is on top.
 *     With nothing pending the frame gets its real opline back.
 * Fibers and generators need nothing more: their frame is the current one.
 */
typedef struct {
	zend_execute_data *frame;
	const zend_op *opline;
} luaext_user_frame_guard;

void luaext_user_frame_begin(luaext_user_frame_guard *guard);
void luaext_user_frame_rearm(const luaext_user_frame_guard *guard);
void luaext_user_frame_end(const luaext_user_frame_guard *guard);

/*
 * The last drain, for a closed sandbox: releases every queued object, in at most a few
 * passes, and frees the queue's storage. Called by the close, and by the outermost drain
 * when its sandbox was closed meanwhile (a destructor closed it, or a destroyed Fiber
 * ended the pass). What is pending, an exit included, is set aside while the
 * destructors run and meets what they throw (luaext_exception_meet), so an exit stays
 * on top and a destructor's own exit() is not lost; the result is pending again on
 * return. An exit does not stop the passes: nothing would release what is left.
 * Anything a destructor still queues after the last pass is not released.
 */
void luaext_defer_final_drain(luaext_sandbox *sandbox);

/*
 * A bailout (a fatal error, a hard exit) unwinding through a drain or a close that holds an
 * exception aside drops it: not released (no destructor may run during a bailout) and not
 * given back to the engine (a pending exception makes PHP refuse calls during shutdown, so
 * shutdown functions would not run). PHP does the same with the exception it sets aside
 * around a destructor: it stays in the cut-off C frame, and the object store frees the object
 * at the end of the request without running a destructor.
 */

/*
 * The same, for a sandbox destroyed while an exception is under way: what the destructors
 * throw is chained as plain PHP does, each later one above the earlier ones and the one
 * pending (the exception under way, set aside by the caller and put back here) at the bottom.
 */
void luaext_defer_final_drain_later_above(luaext_sandbox *sandbox);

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
