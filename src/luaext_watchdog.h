/*
 * luaext — the deadline watchdog.
 *
 * THIS HEADER AND ITS IMPLEMENTATION ARE PHP-FREE AND LUA-FREE, and that is a
 * security property rather than a matter of taste.
 *
 * The watchdog runs on a thread that PHP did not create. Under a worker SAPI
 * like FrankenPHP there are many PHP threads, each with its own module globals,
 * and the watchdog belongs to none of them: it has no TSRM context. A
 * LUAEXT_G(...) from here would not fail to compile and would not crash -- it
 * would quietly read some other thread's globals. That is worse than a crash.
 *
 * So the slot holds a `luaext_irq *`, never a `luaext_sandbox *`. The watchdog
 * is then physically incapable of reaching a zend_object, the live-sandbox
 * list, a class entry or the interpreter, because none of those types are in
 * scope. The CI grep in lint.yml is a second, independent check on the same
 * property.
 *
 * How it sleeps: thread CPU time advances no faster than wall time, so a
 * sandbox's remaining CPU budget is a valid lower bound on the earliest moment
 * it could possibly trip. The watchdog sleeps exactly that long rather than
 * polling. A CPU-bound one-second limit therefore costs about one wakeup.
 */

#ifndef LUAEXT_WATCHDOG_H
#define LUAEXT_WATCHDOG_H

#include "luaext_clock.h"
#include "luaext_thread.h"

#include "luaext_lua_hooks.h" /* luaext_irq only -- no lua.h, no php.h */

#include <stdatomic.h>
#include <stdbool.h>
#include <stdint.h>

typedef struct luaext_watch_slot luaext_watch_slot;

/* Which budgets a pause covers. Mirrors LUAEXT_TIMER_* in luaext_timers.h;
 * duplicated rather than shared because that header includes php.h. */
#define LUAEXT_WATCH_CPU (1u << 0)
#define LUAEXT_WATCH_WALL (1u << 1)

/*
 * What the watchdog writes into luaext_irq::reason.
 *
 * Mirrors luaext_irq_reason from luaext_types.h for the same reason as above:
 * that header includes php.h, and this one may not. luaext_timers.c carries a
 * _Static_assert that the two agree, so a renumbering there is a build failure
 * here rather than a sandbox reporting the wrong limit.
 */
#define LUAEXT_WATCH_REASON_NONE 0u
#define LUAEXT_WATCH_REASON_CPU 1u
#define LUAEXT_WATCH_REASON_WALL 2u

/* -------------------------------------------------------------------------
 * Module lifecycle
 * ---------------------------------------------------------------------- */

void luaext_watchdog_startup(void);

/*
 * Floor on wake-ups, from luaext.watchdog_resolution_us.
 *
 * Set at startup rather than read where it is used: an INI value is a PHP
 * concept and this side of the split cannot see one. Zero restores the
 * default, and anything past one second is clamped to it -- the floor bounds
 * limit-delivery latency, so it must never be able to dwarf the limits.
 */
void luaext_watchdog_set_resolution_ns(uint64_t ns);

/*
 * Stop the thread, JOIN it, and only then release the pool.
 *
 * The ordering is the point: after the join, no thread can be reading a slot,
 * so releasing the backing store is safe. Reversing it turns a clean shutdown
 * into a use-after-free that only shows up under load.
 */
void luaext_watchdog_shutdown(void);

/* -------------------------------------------------------------------------
 * Slots
 *
 * A slot is taken at sandbox construction and returned at close. The backing
 * store is never freed before shutdown: the deadline heap holds raw slot
 * pointers, so a freed slot would leave a window no amount of generation
 * checking could close -- you cannot read a generation counter out of memory
 * that has been handed back. Keeping the store alive turns a lifetime problem
 * into a validity problem, which a generation counter does solve.
 * ---------------------------------------------------------------------- */

/* Capture the CALLING thread's CPU clock into the slot; must run on the thread
 * that will own the sandbox. */
luaext_watch_slot *luaext_watchdog_acquire(luaext_irq *irq);

/* Detach and return the slot. Idempotent. Never takes the watchdog lock: this
 * runs on every sandbox teardown, and making the request path contend for a
 * process-wide lock would be a real bottleneck under a worker SAPI. Any
 * outstanding heap entry is invalidated by the generation bump and reaped
 * lazily when it surfaces. */
void luaext_watchdog_release(luaext_watch_slot *slot);

/* -------------------------------------------------------------------------
 * Limits and accounting. Nanoseconds; 0 means no limit.
 * ---------------------------------------------------------------------- */

/*
 * Whether a CPU limit of `limit_ns` is too fine for a clock that resolves to
 * `resolution_ns` to measure meaningfully.
 *
 * Exported so the PHP-facing layer decides what to REPORT and this one decides
 * what to ARM from a single definition. A degraded limit gets a wall-clock
 * companion deadline, so a script still stops -- but it stops on a quantity the
 * host did not ask for, which is why the breach is still reported as a CPU one.
 */
bool luaext_watchdog_cpu_is_degraded(uint64_t limit_ns, uint64_t resolution_ns);

void luaext_watchdog_set_cpu_limit(luaext_watch_slot *slot, uint64_t ns, uint64_t resolution_ns);
void luaext_watchdog_set_wall_limit(luaext_watch_slot *slot, uint64_t ns);

/* Open both segments and publish a deadline. Only the outermost entry into the
 * interpreter calls this. */
void luaext_watchdog_arm(luaext_watch_slot *slot);
void luaext_watchdog_disarm(luaext_watch_slot *slot);

/*
 * Close or reopen the segments named by `mask`.
 *
 * Nothing can expire while paused, because while paused nothing is measured --
 * which is why this design needs none of the "the limit went off while we were
 * not looking" reconstruction the extension it replaces carries.
 *
 * luaext_watchdog_resume() returns true when the budget is ALREADY spent, and
 * the caller must trip immediately rather than waiting for a wakeup that would
 * grant the script a whole extra budget.
 */
void luaext_watchdog_pause(luaext_watch_slot *slot, uint8_t mask);
bool luaext_watchdog_resume(luaext_watch_slot *slot, uint8_t mask);

/*
 * One reading of both clocks, for a boundary that does several things at one
 * instant: close what the host leaves and time the crossing; or time the
 * crossing's end, reopen, and ask whether the budget is spent. A thread CPU read
 * is a system call, so the boundary reads once and shares it.
 *
 * `cpu_ok` is false when the CPU clock could not be read (or the slot has none);
 * `cpu_ns` then means nothing and nothing may use it as a time. Everything a
 * reading is handed to treats a failed one exactly as it treats a failed read of
 * its own: a segment that cannot open is flagged, one that cannot close is not
 * billed.
 *
 * A reading belongs to the thread and clock it was taken on. It may be passed
 * only to the next boundary operation, with nothing between that can run host
 * PHP, convert a value, collect, or run Lua. Anything else takes a fresh one.
 */
typedef struct luaext_watch_reading {
	uint64_t cpu_ns;
	uint64_t wall_ns;
	bool cpu_ok;
} luaext_watch_reading;

/* Owner thread only. Lock-free: the clock handle is written only at acquire,
 * release and in the fork child, all on this thread. A NULL slot gives a reading
 * with a wall time and no CPU. */
void luaext_watchdog_read(const luaext_watch_slot *slot, luaext_watch_reading *reading);

/*
 * pause() and resume() at a reading the caller already holds. With a NULL
 * reading, pause_at() takes one if there is a segment to close, and resume_at()
 * if the slot is armed. resume_at() also takes a fresh one when a fork happened
 * since the slot last looked: the fork's child handler has recaptured the clock,
 * so this is a second line of defence for a reading held across the callback.
 */
void luaext_watchdog_pause_at(luaext_watch_slot *slot, uint8_t mask,
							  const luaext_watch_reading *reading);
bool luaext_watchdog_resume_at(luaext_watch_slot *slot, uint8_t mask,
							   const luaext_watch_reading *reading);

/*
 * A host callback has returned with nothing paused. If a fork has happened since
 * this slot last looked, restart the watchdog thread if the process has none and
 * republish the slot's current deadline. Owner thread only. Costs one relaxed
 * atomic load when no fork has happened.
 */
void luaext_watchdog_host_returned(luaext_watch_slot *slot);

/*
 * Whether an arm(), resume() or host_returned() on this slot found the watchdog
 * thread unable to run (in a forked child: the restart failed). Returns true
 * once per finding and clears it. The caller must then make sure something else
 * enforces the slot's limits -- the count-hook fallback, or a stop if there is
 * none -- because the deadline it just tried to publish was dropped. Owner
 * thread only.
 */
bool luaext_watchdog_take_restart_failure(luaext_watch_slot *slot);

uint8_t luaext_watchdog_pause_mask(const luaext_watch_slot *slot);

uint64_t luaext_watchdog_cpu_ns(const luaext_watch_slot *slot);
uint64_t luaext_watchdog_wall_ns(const luaext_watch_slot *slot);

/*
 * Evaluate this slot from the owning thread and trip it if it is over budget.
 *
 * Called from the count hook on every tick; the stride is applied INSIDE, since
 * the per-sandbox tick counter has to live in the slot and the slot is the only
 * per-sandbox storage this side of the split owns. This is what makes the CPU
 * limit independent of the watchdog thread: CPU is only consumed where
 * instructions execute, so the thread executing them can notice its own
 * overrun.
 *
 * Returns true when the caller must raise. It must do so AFTER this returns --
 * raising is a longjmp, and the slot lock is held inside.
 */
bool luaext_watchdog_self_check(luaext_watch_slot *slot);

/*
 * The self-check without the stride, for the return boundary: sample once and
 * raise the flag if a budget is spent, so a breach the watchdog thread was too
 * late to service is still delivered before the call reports success. Same
 * raise-after-return contract as the self-check.
 */
bool luaext_watchdog_final_check(luaext_watch_slot *slot);

/* True when the watchdog thread is running. False means the wall limit
 * degrades to "trips when Lua next executes an instruction", which
 * Sandbox::features() must report rather than conceal. */
bool luaext_watchdog_thread_running(void);

/*
 * True when starting the thread was ATTEMPTED and the platform refused.
 *
 * Distinct from "not running", which is also what a process that has simply
 * never armed a limit looks like -- the thread is created lazily. features()
 * needs the difference: "we have not needed it yet" is not a degradation, and
 * reporting one would train hosts to ignore the field.
 */
bool luaext_watchdog_thread_failed(void);

/*
 * Make the one lazy start attempt now, so thread_failed() answers about a
 * decision already taken.
 *
 * The thread is created on the first armed limit, which means a sandbox that
 * decides how to enforce its limits BEFORE arming them reads thread_failed()
 * from a process that has not tried yet -- it answers false, the count-hook
 * fallback is not installed, and if the start then fails that sandbox has
 * neither enforcer. Priming first collapses the window.
 */
void luaext_watchdog_prime(void);

#endif /* LUAEXT_WATCHDOG_H */
