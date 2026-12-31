/*
 * luaext — the PHP-facing half of the CPU and wall-clock limits.
 *
 * This is the impure layer: it may touch zvals, the sandbox and the
 * interpreter. The pure half lives in luaext_watchdog.c, which cannot include
 * php.h or lua.h and therefore cannot reach a zend_object, module globals or a
 * TSRM context even by accident. The split is the enforcement mechanism for
 * "nothing on the watchdog thread calls into PHP", not a stylistic preference.
 *
 * What actually stops a runaway script, in the order it fires:
 *
 *   1. An always-armed count hook on the interpreter. This is the correctness
 *      mechanism and the only thing that covers lvm.c's dispatch loop.
 *   2. The LUAEXT_CHECK sites patched into the vendored C library loops, which
 *      cover the long-running C functions no hook can interrupt.
 *   3. The PHP-callback boundary.
 *   4. A strided clock self-check inside the count hook.
 *
 * Tier 4 is why the CPU limit does not depend on the watchdog thread at all:
 * CPU can only be consumed where Lua instructions execute, so the thread that
 * is executing them can notice its own overrun. The watchdog thread is strictly
 * required only for the WALL limit while the owner is blocked OUTSIDE the VM --
 * a sleeping callback, a slow filesystem backend. Worth stating plainly,
 * because it means a failure to start the thread degrades one limit rather than
 * silently voiding both.
 *
 * There is deliberately no cross-thread lua_sethook. Upstream's "may be called
 * from a signal handler" means same-thread signal safety; from another thread it
 * writes L->hook and L->hookmask non-atomically and walks the CallInfo chain
 * that the owner is pushing and popping. It would be a data race, and it would
 * buy microseconds against a watchdog whose own resolution floor is coarser.
 */

#ifndef LUAEXT_TIMERS_H
#define LUAEXT_TIMERS_H

#include "luaext_defer.h"
#include "luaext_types.h"
#include "luaext_watchdog.h"

#include <zend_exceptions.h>

#include <lua.h>

/* -------------------------------------------------------------------------
 * Module lifecycle
 * ---------------------------------------------------------------------- */

/* MINIT: probe the clocks, initialise the slot pool and its locks. Does NOT
 * start the watchdog thread -- that is lazy, on the first armed limit. */
void luaext_timers_startup(void);

/* MSHUTDOWN: stop the thread, join it, then free the pool. In that order: the
 * join is what guarantees nothing is reading a slot as it is released. */
void luaext_timers_shutdown(void);

/* -------------------------------------------------------------------------
 * What Sandbox::features() reports
 *
 * These are PLATFORM statements, not per-sandbox ones. features() is static --
 * it has no sandbox and no configured limit -- so the rule "degrade when the
 * limit is close to the clock resolution" cannot live here. It belongs to
 * luaext_timers_set_cpu_limit(), which knows the limit.
 * ---------------------------------------------------------------------- */

luaext_limit_support luaext_timers_cpu_support(void);
luaext_limit_support luaext_timers_wall_support(void);
double luaext_timers_cpu_resolution_seconds(void);

/*
 * The name of a support level: "Enforced", "Degraded", "Unsupported".
 *
 * Shared rather than spelled out twice, because both readers are public claims
 * about the same fact -- features() builds the LimitSupport enum case from it,
 * and phpinfo() prints it -- and two tables would eventually disagree. An
 * unrecognised value reads as "Unsupported": over-reporting enforcement is the
 * one direction either caller must never fail in.
 */
const char *luaext_limit_support_name(luaext_limit_support support);

/* -------------------------------------------------------------------------
 * Per-sandbox lifecycle. Owner thread only.
 * ---------------------------------------------------------------------- */

/* Take a slot and capture this thread's CPU clock. Called at construction, not
 * at first arm, so the clock is captured on the owning thread while it
 * demonstrably exists. */
bool luaext_timers_attach(luaext_sandbox *sandbox);

/*
 * Release the slot and RAISE the interrupt. Idempotent, and safe on every
 * teardown path including the RSHUTDOWN sweep. Must run before lua_close().
 *
 * Raises the interrupt rather than clearing it, and the .c file carries the
 * argument. In short: lua_close() runs every pending __gc
 * finaliser with nothing left measuring anything, so a script-defined finaliser
 * that loops would hang the process. A C finaliser never ticks the count hook
 * and is unaffected.
 */
void luaext_timers_detach(luaext_sandbox *sandbox);

/* -------------------------------------------------------------------------
 * Limits. Nanoseconds; 0 lifts.
 * ---------------------------------------------------------------------- */

/*
 * Setting a limit does NOT reset what has already been consumed -- the new
 * budget is limit-minus-used.
 *
 * A deliberate divergence from the extension this replaces, which reset the
 * counter and so let a host callback call setCPULimit() in a loop and run
 * forever. It also keeps stats()->cpuSeconds and the limit describing the same
 * quantity, which is what makes them comparable.
 *
 * Return false with a PHP exception already thrown when the limit cannot be
 * honoured. Accepting one silently and not enforcing it is the failure mode
 * this extension exists to eliminate.
 */
bool luaext_timers_set_cpu_limit(luaext_sandbox *sandbox, uint64_t ns);
bool luaext_timers_set_wall_limit(luaext_sandbox *sandbox, uint64_t ns);

/*
 * (Re-)arm the fallback count hook on every live thread, when it is needed at
 * all: the hook exists only when luaext.hook_count is non-zero AND the
 * watchdog thread could not be started. A no-op while the profiler owns the
 * hook slot -- the profiler's hook mirrors the enforcement checks for exactly
 * that window, and its disable path calls back in here to hand the slot back.
 */
void luaext_timers_install_fallback_hook(luaext_sandbox *sandbox);

/* -------------------------------------------------------------------------
 * The bracket around every entry into the interpreter
 * ---------------------------------------------------------------------- */

typedef struct {
	uint8_t was_paused;
	uint8_t prev_allow_pause;
	bool gc_was_parked;

	/* sandbox->lua_fiber as this entry found it; compared, never dereferenced. */
	const void *outer_fiber;
} luaext_watch_frame;

/*
 * Only the OUTERMOST entry arms and disarms. A nested call made from inside a
 * PHP callback must not restart the clock or un-bill its caller's time.
 *
 * The nesting rule the reference implementation pins down: in a nested
 * PHP -> Lua -> PHP chain, any frame that did not explicitly pause makes the
 * whole chain count. That lives in sandbox->allow_pause, set here; the
 * accounting itself just bills whatever segments are open.
 */
void luaext_timers_enter_lua(luaext_sandbox *sandbox, luaext_watch_frame *frame);
void luaext_timers_leave_lua(luaext_sandbox *sandbox, const luaext_watch_frame *frame);

/*
 * Defer finalisers while the host is working, and release them on the outermost
 * entry into Lua. A finaliser is script code, so it must only ever run where the
 * limits are armed. The collector itself is NOT stopped: it keeps reclaiming
 * host garbage (patch 0015 only holds back the finaliser calls), so a host loop
 * stays bounded with no memory ceiling set. Parking also covers a host callback
 * that has paused the clocks, which is host PHP with nothing timing it.
 */
void luaext_timers_gc_park(luaext_sandbox *sandbox);
void luaext_timers_gc_unpark(luaext_sandbox *sandbox);

/* -------------------------------------------------------------------------
 * Pausing, for the PHP-callback boundary and the VFS bracket
 * ---------------------------------------------------------------------- */

#define LUAEXT_TIMER_CPU (1u << 0)
#define LUAEXT_TIMER_WALL (1u << 1)

bool luaext_timers_may_pause(const luaext_sandbox *sandbox);
bool luaext_timers_pause(luaext_sandbox *sandbox, uint8_t mask);
void luaext_timers_resume(luaext_sandbox *sandbox, uint8_t mask);

/*
 * One reading of the CPU and wall clocks, for the two moments of a crossing:
 * the script leaving Lua, and the host handing control back. The pause, the start
 * of the span and the way out share the first; the end of the span, the reopen
 * and the budget check share the second. A reading may be passed only to the
 * operations of the boundary it was taken at, and only when nothing runs between
 * the reading and its use that could run host PHP, convert a value, collect, or
 * run Lua. Anywhere else a fresh one is taken, which is what the variants without
 * a reading do. See luaext_watchdog.h.
 */
void luaext_timers_read_clocks(const luaext_sandbox *sandbox, luaext_watch_reading *reading);

/*
 * The readings of a crossing, taken only where somebody uses them, since a CPU
 * read is a system call and a crossing inside another crossing that is billed
 * has nothing to time and nothing to pause.
 *
 * way_out() is for before the pause and the start of the span: it reads when
 * the span is the outermost one (`*depth` is still zero) or when `mask` will
 * really pause. way_back() is for after the host code, when the end of the span
 * and the reopen share one reading: it reads when the span is the outermost one
 * or something is paused, which it looks at now, since the host code can change
 * it. Both fill `storage` and return it, or return NULL when no reading is
 * wanted; every consumer takes NULL as "take your own if you need one".
 */
struct luaext_host_span;

const luaext_watch_reading *luaext_timers_way_out(const luaext_sandbox *sandbox,
												  const uint32_t *depth, uint8_t mask,
												  luaext_watch_reading *storage);
const luaext_watch_reading *luaext_timers_way_back(const luaext_sandbox *sandbox,
												   const struct luaext_host_span *span,
												   luaext_watch_reading *storage);

/* pause() and resume() at a reading, or a NULL one for them to take their own. */
bool luaext_timers_pause_at(luaext_sandbox *sandbox, uint8_t mask,
							const luaext_watch_reading *reading);
void luaext_timers_resume_at(luaext_sandbox *sandbox, uint8_t mask,
							 const luaext_watch_reading *reading);

/*
 * One crossing from Lua into host PHP that the extension brackets itself: a
 * file system method, a module resolver, an output callback, and the releases
 * and instantiations below that can run a destructor or an autoloader.
 *
 * The host code in between may call pauseTimers() and may call resumeTimers(),
 * and neither is allowed to change what the caller of the crossing sees once it
 * returns. begin() records which timers were paused on the way in and pauses
 * the ones asked for (0 pauses none); end() puts the pause state back exactly
 * as begin() found it -- it resumes whatever the host left paused and re-pauses
 * whatever an outer frame had paused and the host resumed -- then lets the
 * watchdog notice a fork. Crossings nest, and each level restores its own entry
 * state, so an inner level never resumes what an outer one paused.
 *
 * end() must run on every way out of the crossing that does not bail out: a
 * normal return, a PHP exception, a refused result. A zend_bailout skips it, and
 * then nothing restores the timers: the request is ending, and the next arm of
 * the slot clears the pause.
 */
typedef struct {
	uint8_t paused_on_entry;
} luaext_host_crossing;

void luaext_timers_crossing_begin(luaext_sandbox *sandbox, uint8_t timers_to_pause,
								  luaext_host_crossing *crossing);
void luaext_timers_crossing_end(luaext_sandbox *sandbox, const luaext_host_crossing *crossing);

/* The same with the reading of the way out (begin) or the way back (end), which
 * the caller's span shares. A NULL reading is the variants above. */
void luaext_timers_crossing_begin_at(luaext_sandbox *sandbox, uint8_t timers_to_pause,
									 luaext_host_crossing *crossing,
									 const luaext_watch_reading *reading);
void luaext_timers_crossing_end_at(luaext_sandbox *sandbox, const luaext_host_crossing *crossing,
								   const luaext_watch_reading *reading);

/*
 * Releases a zval the host handed back (a callback's, FileSystem's or resolver's
 * result) while still counting as a host frame. Dropping the last reference runs
 * host PHP -- a destructor -- which can re-enter the sandbox; with no frame open
 * that nested entry would let the outer script's finalisers run in its window and
 * latch their fatal on the nested call instead of the outer one
 * (luaext_finalizers_deferred).
 */
static inline void luaext_host_zval_release(luaext_sandbox *sandbox, zval *value)
{
	luaext_host_crossing crossing;
	const zend_op *held_opline = NULL;
	zend_object *held = NULL;

	/* With an exception pending the chain goes on into the script, so a fatal one a
	 * destructor throws is ranked above a catchable one (luaext_exception_put_back).
	 * Asked inline: nothing is pending on almost every release. */
	if (UNEXPECTED(EG(exception) != NULL)) {
		held = luaext_exception_hold_aside(sandbox, &held_opline);
	}

	luaext_timers_crossing_begin(sandbox, 0, &crossing);
	sandbox->in_host_service++;
	zval_ptr_dtor(value);
	sandbox->in_host_service--;
	luaext_timers_crossing_end(sandbox, &crossing);

	if (UNEXPECTED(held != NULL)) {
		luaext_exception_put_back(sandbox, held, held_opline, false);
	}
}

/*
 * Clears the pending host exception while still counting as a host frame. Dropping
 * the last reference runs host PHP -- the exception's own __destruct, or one on an
 * object it owns through getPrevious() or a property -- which can re-enter the
 * sandbox; with no frame open that nested entry would let the outer script's
 * finalisers run in its window and latch their fatal on the nested call
 * (luaext_finalizers_deferred). The clear itself cannot longjmp. A NULL sandbox
 * (none left to defer for) just clears.
 */
static inline void luaext_host_exception_clear(luaext_sandbox *sandbox)
{
	if (sandbox == NULL) {
		zend_clear_exception();
		return;
	}

	luaext_host_crossing crossing;

	luaext_timers_crossing_begin(sandbox, 0, &crossing);
	sandbox->in_host_service++;
	zend_clear_exception();
	sandbox->in_host_service--;
	luaext_timers_crossing_end(sandbox, &crossing);
}

/*
 * Brackets host PHP the engine may run of its own accord, where no zval of ours
 * is being released and so luaext_host_zval_release does not fit: an
 * instantiation that autoloads or evaluates class constants, or a property read
 * that runs a hook. Anything that code does to the sandbox is a nested entry, and
 * with no frame open the outer script's finalisers would run in its window
 * (luaext_finalizers_deferred). A NULL sandbox is a no-op. Neither half can
 * longjmp, and a zend_bailout between them strands the count, which only ever
 * defers finalisers further. The crossing carries the pause state across the
 * pair, so a pauseTimers() in that host code does not outlive it.
 */
static inline void luaext_host_frame_enter(luaext_sandbox *sandbox, luaext_host_crossing *crossing)
{
	crossing->paused_on_entry = 0;

	if (sandbox != NULL) {
		luaext_timers_crossing_begin(sandbox, 0, crossing);
		sandbox->in_host_service++;
	}
}

static inline void luaext_host_frame_leave(luaext_sandbox *sandbox,
										   const luaext_host_crossing *crossing)
{
	if (sandbox != NULL) {
		sandbox->in_host_service--;
		luaext_timers_crossing_end(sandbox, crossing);
	}
}

/* A callback that paused and forgot to resume does not get to keep the pause.
 * Called as a PHP callback returns. */
void luaext_timers_php_returned(luaext_sandbox *sandbox, const luaext_watch_reading *reading);

/* The light half of the above, for crossings that pair their own pause and
 * resume: re-arms the watchdog after a fork inside billed host time. */
void luaext_timers_host_returned(luaext_sandbox *sandbox);

/* -------------------------------------------------------------------------
 * Timing a host crossing, for stats
 * ---------------------------------------------------------------------- */

/*
 * One bracketed measurement of a call out of Lua, feeding the phpWallClock /
 * vfsWallClock family in SandboxStats. This is measurement, not billing: it
 * accumulates whether or not the limits counted the same interval, which is
 * what lets a host with Limits::$billHostTime off still see what its callbacks
 * cost.
 *
 * `depth` is the per-bucket nesting counter on the sandbox. Only the outermost
 * span records: a crossing that re-enters Lua and crosses again is already
 * inside the first span, and counting it twice would report more host time
 * than elapsed. A zend_bailout inside the crossing skips the end exactly as it
 * strands in_php; the span is then simply lost, erring towards under-reporting.
 */
typedef struct luaext_host_span {
	uint64_t wall_start;
	uint64_t cpu_start;
	bool cpu_ok;
	bool outermost;
} luaext_host_span;

/*
 * Both take the reading of their moment: begin the one the crossing's pause was
 * made at (or a fresh one when nothing was paused), end the one the crossing's
 * resume will be made at. The span then covers exactly what the pause and the
 * reopen cover, which is what the billing and the stats are meant to agree on.
 */
void luaext_timers_span_begin(luaext_sandbox *sandbox, uint32_t *depth, luaext_host_span *span,
							  const luaext_watch_reading *reading);
void luaext_timers_span_end(luaext_sandbox *sandbox, uint32_t *depth, luaext_host_span *span,
							const luaext_watch_reading *reading, uint64_t *wall_ns,
							uint64_t *cpu_ns);

/* -------------------------------------------------------------------------
 * Usage. Owner thread; safe at any time, including mid-call.
 * ---------------------------------------------------------------------- */

/* Also what os.clock() returns: the sandbox's own billed CPU, so a script
 * timing itself measures exactly the quantity its limit enforces. */
double luaext_timers_cpu_seconds(const luaext_sandbox *sandbox);
double luaext_timers_wall_seconds(const luaext_sandbox *sandbox);

/* -------------------------------------------------------------------------
 * Asking for an interrupt without being able to raise one
 * ---------------------------------------------------------------------- */

/*
 * Sets the flag and returns. The next hook tick or LUAEXT_CHECK raises it.
 *
 * For callers holding unreleased zvals, where a lua_error() longjmp would leak
 * -- the output sink overflowing inside a frame that still owns its arguments,
 * and Sandbox::interrupt() from a foreign thread. A caller that CAN raise
 * should call luaext_error_raise() directly instead: one fewer tick of latency
 * and a traceback from the real failure point.
 *
 * Safe from any thread. Touches nothing but the two interrupt atomics.
 */
void luaext_timers_request(luaext_sandbox *sandbox, luaext_irq_reason reason);

/*
 * Whether a finaliser of the script must wait where it is asked: the collector is
 * parked around a callback's result push, a host frame or nested scope is open. The
 * question luaext_finalizers_deferred() answers, with no effect, for the callback
 * window.
 */
bool luaext_finalizers_would_defer(const luaext_sandbox *sandbox);

/*
 * Count a finaliser start and look after the watchdog, as the collector does when
 * it is allowed one. Called by whoever runs the queue other than through the
 * collector, immediately before it does, so luaext_pcall_internal sees every start.
 */
void luaext_finalizers_note_start(luaext_sandbox *sandbox);

/* The always-armed count hook. Installed at construction, never removed. */
void luaext_timers_hook(lua_State *L, lua_Debug *ar);

/*
 * The last line of defence, called where a call into Lua returns successfully.
 *
 * Two checks in one. Lua has places the sandbox cannot patch away where an
 * error stops travelling -- a stock pcall catches one, and GCTM turns one into
 * a warning -- and the interrupt flag is sticky exactly so a breach outlives
 * all of them. But the flag is set by the watchdog thread, whose wakeup can
 * land after a call that breached near its end has already returned; so this
 * also samples the deadline directly, once, before reading the flag. A call
 * that returns in breach did NOT succeed, whichever way the breach is noticed.
 *
 * Returns true with a PHP exception already thrown, in which case the caller
 * discards the results. Must be called BEFORE luaext_timers_leave_lua(), which
 * is where the flag is finally cleared and the slot disarmed. Independent of
 * the sandbox's pcall replacement rather than a substitute for it: that stops
 * the script at the pcall, with the right traceback; this catches whatever
 * gets past.
 */
bool luaext_timers_throw_if_interrupted(luaext_sandbox *sandbox);

/*
 * Whether the sticky interrupt flag is already raised, by the watchdog thread,
 * interrupt(), an output limit or a host abort, and not yet thrown. One relaxed
 * load. luaext_timers_final_check() does not report it: it asks the clocks only.
 */
bool luaext_timers_interrupt_flagged(const luaext_sandbox *sandbox);

/*
 * Sample the deadline once, raising the sticky flag if a budget is spent.
 * For the boundaries that deliver into LUA rather than throwing into PHP --
 * the callback return is the one today. True means a breach is now flagged;
 * the caller delivers it with LUAEXT_CHECK or luaext_raise_interrupt.
 */
bool luaext_timers_final_check(luaext_sandbox *sandbox);

#endif /* LUAEXT_TIMERS_H */
