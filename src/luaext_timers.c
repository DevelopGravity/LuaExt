/*
 * luaext — the PHP-facing half of the CPU and wall-clock limits.
 *
 * The impure layer. Everything here may touch zvals, the sandbox and the
 * interpreter; nothing here runs on the watchdog thread. Its counterpart,
 * luaext_watchdog.c, cannot include php.h or lua.h and therefore cannot reach a
 * zend_object even by accident. See luaext_timers.h for the four tiers of
 * interrupt delivery and why tier 4 makes the CPU limit independent of the
 * watchdog thread.
 */

#include "luaext_timers.h"

#include "luaext_corolib.h"
#include "luaext_profiler.h"
#include "luaext_watchdog.h"

#include <Zend/zend_exceptions.h>

/*
 * The pure layer writes luaext_irq::reason as a bare number, because the enum
 * lives in a header it may not include. If these ever drift, a CPU breach
 * surfaces as a WallClockLimitError -- so they are checked here, where both
 * definitions are visible, rather than trusted.
 */
_Static_assert((unsigned)LUAEXT_IRQ_NONE == LUAEXT_WATCH_REASON_NONE,
			   "luaext_irq_reason and LUAEXT_WATCH_REASON_* must agree");
_Static_assert((unsigned)LUAEXT_IRQ_CPU == LUAEXT_WATCH_REASON_CPU,
			   "luaext_irq_reason and LUAEXT_WATCH_REASON_* must agree");
_Static_assert((unsigned)LUAEXT_IRQ_WALL == LUAEXT_WATCH_REASON_WALL,
			   "luaext_irq_reason and LUAEXT_WATCH_REASON_* must agree");

_Static_assert((unsigned)LUAEXT_TIMER_CPU == LUAEXT_WATCH_CPU,
			   "LUAEXT_TIMER_* and LUAEXT_WATCH_* must agree");
_Static_assert((unsigned)LUAEXT_TIMER_WALL == LUAEXT_WATCH_WALL,
			   "LUAEXT_TIMER_* and LUAEXT_WATCH_* must agree");

/*
 * A CPU clock this coarse or coarser makes every CPU limit a platform-level
 * approximation rather than an enforced one. One millisecond puts Linux (1 ns)
 * and macOS (1 us) on the Enforced side and Windows (~15.6 ms) on the Degraded
 * side, which is exactly the distinction Sandbox::features() exists to report.
 */
#define LUAEXT_TIMERS_FINE_NS UINT64_C(1000000)

/* Probed once at MINIT; every features() answer is derived from these. */
static bool luaext_timers_have_cpu = false;
static uint64_t luaext_timers_resolution_ns = 0;

/* -------------------------------------------------------------------------
 * Module lifecycle
 * ---------------------------------------------------------------------- */

void luaext_timers_startup(void)
{
	/* Before the watchdog exists: the clock's one-time probe must finish while
	 * this is still the only thread that can reach it. */
	luaext_clock_startup();

	luaext_watchdog_startup();

	luaext_timers_have_cpu = luaext_clock_cpu_available();
	luaext_timers_resolution_ns = luaext_timers_have_cpu ? luaext_clock_cpu_resolution_ns() : 0;

	/*
	 * PHP_INI_SYSTEM, so one process-wide value is the whole story. Pushed down
	 * rather than pulled, because the watchdog cannot see an INI entry.
	 */
	luaext_watchdog_set_resolution_ns(
		(uint64_t)(LUAEXT_G(watchdog_resolution_us) > 0 ? LUAEXT_G(watchdog_resolution_us) : 0) *
		UINT64_C(1000));
}

void luaext_timers_shutdown(void)
{
	luaext_watchdog_shutdown();
}

/* -------------------------------------------------------------------------
 * What features() reports
 * ---------------------------------------------------------------------- */

static bool luaext_timers_hook_armed(void)
{
	return LUAEXT_G(hook_count) > 0;
}

/*
 * Whether ANYTHING can notice a limit breach.
 *
 * The interpreter's own checks (LUAEXT_VMCHECK at the back edges of the
 * vendored lvm.c, and the call-entry check in ldo.c) observe the interrupt
 * flag without a hook, so luaext.hook_count does not decide whether a limit can
 * be enforced at all -- it decides only whether the fallback self-check exists.
 *
 * Those checks only OBSERVE the flag, though; something still has to SET it.
 * Normally that is the watchdog thread. If the thread could not be started, the
 * only remaining writer is the strided clock self-check inside the count hook
 * -- so with no thread AND no hook, a script that spins past its budget is
 * noticed by nobody. That combination, and only that combination, is honestly
 * unsupported.
 */
static bool luaext_timers_can_enforce(void)
{
	return !luaext_watchdog_thread_failed() || luaext_timers_hook_armed();
}

const char *luaext_limit_support_name(luaext_limit_support support)
{
	static const char *const names[] = {"Enforced", "Degraded", "Unsupported"};

	if ((size_t)support >= sizeof(names) / sizeof(names[0])) {
		return "Unsupported";
	}

	return names[support];
}

luaext_limit_support luaext_timers_cpu_support(void)
{
	if (!luaext_timers_can_enforce() || !luaext_timers_have_cpu) {
		return LUAEXT_LIMIT_UNSUPPORTED;
	}

	return luaext_timers_resolution_ns <= LUAEXT_TIMERS_FINE_NS ? LUAEXT_LIMIT_ENFORCED
																: LUAEXT_LIMIT_DEGRADED;
}

luaext_limit_support luaext_timers_wall_support(void)
{
	if (!luaext_timers_can_enforce()) {
		return LUAEXT_LIMIT_UNSUPPORTED;
	}

	/*
	 * Without the watchdog thread the wall limit still fires -- but only once
	 * Lua next executes an instruction, so a callback blocked in a slow host
	 * backend runs as long as it likes. That is a real degradation and saying so
	 * is the point of this method.
	 *
	 * Keyed on "was tried and refused", not on "is running": the thread is
	 * created lazily on the first armed limit, so a process that has not armed
	 * one yet has no thread and is not degraded. Reporting Degraded there would
	 * be wrong on every fresh process and would train hosts to ignore the field.
	 */
	return luaext_watchdog_thread_failed() ? LUAEXT_LIMIT_DEGRADED : LUAEXT_LIMIT_ENFORCED;
}

double luaext_timers_cpu_resolution_seconds(void)
{
	return (double)luaext_timers_resolution_ns / 1e9;
}

/* -------------------------------------------------------------------------
 * Per-sandbox lifecycle
 * ---------------------------------------------------------------------- */

/*
 * The fallback decision, shared by attach, the two limit setters and the
 * profiler's disable path: the count hook is armed only when the watchdog
 * thread could not be started, where its strided clock self-check becomes the
 * only thing that can notice an overrun. Re-decided at every arming point
 * because the thread starts lazily -- a sandbox whose first limit arrives
 * through setLimits() would otherwise be left with neither enforcer.
 * Re-installing the same hook is a no-op, so calling this again costs nothing
 * on the healthy path.
 */
void luaext_timers_install_fallback_hook(luaext_sandbox *sandbox)
{
	if (!luaext_timers_hook_armed() || !luaext_watchdog_thread_failed()) {
		return;
	}

	/*
	 * The profiler owns the hook slot while it is enabled. Overwriting its
	 * hook here would end the profile mid-window, and clearing ours on
	 * disableProfiler() would end the limit -- so the slot is left alone, the
	 * profiler's own hook mirrors these enforcement checks so the deferral
	 * loses nothing, and luaext_profiler_disable() calls back in here the
	 * moment the slot is free again.
	 */
	if (luaext_profiler_active(sandbox)) {
		return;
	}

	/*
	 * Every live thread, not just the main one: lua_sethook() is per-state,
	 * and a coroutine copies its creator's hook exactly once, at
	 * lua_newthread() time. Armed on sandbox->L alone, a coroutine that
	 * already existed when the watchdog failed would run the rest of its life
	 * with no enforcer at all.
	 */
	luaext_corolib_set_hook_all(sandbox, luaext_timers_hook, LUA_MASKCOUNT,
								(int)LUAEXT_G(hook_count));
}

/*
 * Called after every owner-side watchdog call that may have tried to restart the
 * thread (arm, resume, host_returned). In a forked child a failed restart leaves
 * a sandbox that was built BEFORE the fork with a deadline nobody services and
 * no count hook, because the hook is otherwise decided only at attach and in the
 * limit setters. Follow the parent's refuse-or-hook rule here: arm the hook, and
 * if luaext.hook_count is 0 so there is nothing to arm, stop the call -- the
 * child cannot refuse a sandbox that already exists, but it must not run it
 * unbounded. The interrupt is sticky until the call ends, and every later call
 * re-finds the failure at arm(), so the sandbox stays stopped.
 *
 * Untested: forcing pthread_create or the condvar re-init to fail inside a
 * forked child needs an interposed libpthread, and the extension carries no
 * failure-injection seam by design.
 */
static void luaext_timers_settle_enforcer(luaext_sandbox *sandbox)
{
	if (!luaext_watchdog_take_restart_failure(sandbox->slot)) {
		return;
	}

	if (!luaext_timers_hook_armed()) {
		luaext_timers_request(sandbox, LUAEXT_IRQ_ABORT);

		return;
	}

	luaext_timers_install_fallback_hook(sandbox);
}

bool luaext_timers_attach(luaext_sandbox *sandbox)
{
	atomic_store_explicit(&sandbox->irq.reason, (unsigned char)LUAEXT_IRQ_NONE,
						  memory_order_relaxed);
	atomic_store_explicit(&sandbox->irq.interrupted, (unsigned char)0, memory_order_relaxed);

	sandbox->slot = luaext_watchdog_acquire(&sandbox->irq);

	/*
	 * The count hook is a FALLBACK, not the primary mechanism.
	 *
	 * The interpreter itself carries the interrupt check at its four back edges
	 * (see LUAEXT_VMCHECK in the vendored lvm.c) and at every Lua function
	 * call entry (the vendored ldo.c), so a runaway script is stopped
	 * without a hook at all -- and without the cost of one. Any non-zero
	 * hookmask forces ci->u.l.trap, which makes vmfetch call luaG_traceexec on
	 * EVERY instruction; measured at ~2.7x on dispatch-bound code, and
	 * independent of luaext.hook_count, which throttles only the hook body.
	 *
	 * What the back-edge checks cannot do is notice a breach while the owner is
	 * blocked OUTSIDE the interpreter -- a sleeping callback, a slow host
	 * backend. That is the watchdog thread's job. So the hook is armed only
	 * when the thread could not be started, where its strided clock self-check
	 * becomes the only thing that can notice a CPU overrun at all.
	 *
	 * Installed before any script can exist either way, so there is never a
	 * window in which something ran unwatched.
	 */
	/*
	 * Before the decision below, not after it. The thread starts lazily on the
	 * first armed limit -- which the two setters at the end of this function do
	 * -- so asking thread_failed() first would ask a process that had not tried
	 * yet. It answers false, no fallback hook is installed, and if the start
	 * then fails this sandbox is left with neither enforcer.
	 */
	if (sandbox->policy.limits.cpu_ns != 0 || sandbox->policy.limits.wall_ns != 0) {
		luaext_watchdog_prime();
	}

	luaext_timers_install_fallback_hook(sandbox);

	/*
	 * The limits the host configured take effect from construction, not from
	 * the first setLimits() call. A SandboxConfig carrying cpuSeconds that
	 * nothing ever armed would be the exact failure this extension exists to
	 * eliminate -- a limit accepted and not enforced -- and it would be
	 * invisible, because the sandbox would work perfectly right up until a
	 * script decided not to stop.
	 *
	 * Both setters refuse rather than silently degrade, so a config asking for a
	 * limit this build cannot honour fails CONSTRUCTION. That is deliberate: the
	 * alternative is handing back a sandbox that quietly enforces less than it
	 * was asked to.
	 */
	if (!luaext_timers_set_cpu_limit(sandbox, sandbox->policy.limits.cpu_ns) ||
		!luaext_timers_set_wall_limit(sandbox, sandbox->policy.limits.wall_ns)) {
		return false;
	}

	return true;
}

void luaext_timers_detach(luaext_sandbox *sandbox)
{
	luaext_watch_slot *slot = sandbox->slot;

	sandbox->slot = NULL;

	luaext_watchdog_release(slot);

	/*
	 * Teardown runs with the interrupt RAISED, which is the opposite of what it
	 * looks like it should do, so here is the reasoning.
	 *
	 * lua_close() runs every pending __gc finaliser. Those are untrusted Lua,
	 * and by this point the slot has gone, so nothing is measuring anything: a
	 * script that registers
	 *
	 *     setmetatable({}, {__gc = function() while true do end end})
	 *
	 * and is then stopped by its CPU limit would hang close() forever. That is a
	 * denial of service against the whole PHP process, reachable from one line
	 * of sandboxed code, and it is worse than anything it would be trading away.
	 *
	 * What it trades away is small. A finaliser written in C -- which is every
	 * finaliser the extension itself installs, including the VFS handles -- never
	 * ticks the count hook and is not affected at all. Only a script-defined
	 * finaliser is cut short, and only at a point where the interpreter and
	 * everything it could still touch are being destroyed in the same call.
	 *
	 * The error raised inside a finaliser here is caught by GCTM's own protected
	 * call and, because lua_close() has no error handler above it, warned away
	 * rather than propagated -- so the collector finishes its list and the state
	 * closes. See the vendored patch, which checks L->errorJmp for exactly this.
	 */
	luaext_timers_request(sandbox, LUAEXT_IRQ_ABORT);
}

/* -------------------------------------------------------------------------
 * Limits
 * ---------------------------------------------------------------------- */

/*
 * Names the FIELD, not the method that carried it.
 *
 * Both doors lead here -- construction arms a SandboxConfig's Limits, and
 * Sandbox::setLimits() arms a new one -- so a message naming a method would be
 * wrong down one of them. The field is the thing that could not be honoured
 * either way, and it is what the caller has to change.
 */
static bool luaext_timers_refuse(const char *field, const char *why)
{
	zend_throw_exception_ex(luaext_ce_configuration_error, 0,
							"DevelopGravity\\LuaExt\\Limits::$%s cannot be honoured: %s. "
							"Sandbox::features() reports the same thing before you get here.",
							field, why);

	return false;
}

bool luaext_timers_set_cpu_limit(luaext_sandbox *sandbox, uint64_t ns)
{
	if (ns != 0) {
		/*
		 * The thread starts lazily, so prime it NOW and re-decide the
		 * fallback: can_enforce() below must judge a process that has
		 * actually tried, and a failure must leave this sandbox with the
		 * hook rather than with nothing. Construction did the same; a limit
		 * first armed through setLimits() reaches only this path.
		 */
		luaext_watchdog_prime();
		luaext_timers_install_fallback_hook(sandbox);

		if (!luaext_timers_can_enforce()) {
			return luaext_timers_refuse(
				"cpuSeconds", "the watchdog thread could not be started and luaext.hook_count is "
							  "0, so nothing is left that could notice the budget running out");
		}

		if (!luaext_timers_have_cpu) {
			return luaext_timers_refuse("cpuSeconds",
										"this platform exposes no per-thread CPU clock");
		}

		if (sandbox->slot == NULL) {
			return luaext_timers_refuse("cpuSeconds",
										"no watchdog slot could be allocated for this sandbox");
		}
	}

	if (sandbox->slot != NULL) {
		/*
		 * The degraded decision is made HERE, not in features(): that method is
		 * static and has no limit to judge. A limit close to the clock's own
		 * resolution gets a wall-clock companion deadline so the script still
		 * stops -- and when that companion trips it reports CpuLimitError,
		 * because the host asked for a CPU limit and was told the platform is
		 * coarse.
		 */
		luaext_watchdog_set_cpu_limit(sandbox->slot, ns, luaext_timers_resolution_ns);

		/*
		 * A limit set from inside a host callback has to take effect for the
		 * call that is already running, not merely the next one. Without this,
		 * a sandbox constructed with no limit could be handed one mid-run and
		 * still finish unbounded. Arming is idempotent, so this is a no-op on
		 * the ordinary path where the limit was set before the call.
		 */
		if (sandbox->in_lua > 0) {
			luaext_watchdog_arm(sandbox->slot);
		}
	}

	return true;
}

bool luaext_timers_set_wall_limit(luaext_sandbox *sandbox, uint64_t ns)
{
	if (ns != 0) {
		/* Prime and re-decide the fallback first; see the CPU setter. */
		luaext_watchdog_prime();
		luaext_timers_install_fallback_hook(sandbox);

		if (!luaext_timers_can_enforce()) {
			return luaext_timers_refuse(
				"wallClockSeconds",
				"the watchdog thread could not be started and luaext.hook_count is 0, so nothing "
				"is left that could notice the deadline passing");
		}

		if (sandbox->slot == NULL) {
			return luaext_timers_refuse("wallClockSeconds",
										"no watchdog slot could be allocated for this sandbox");
		}
	}

	if (sandbox->slot != NULL) {
		luaext_watchdog_set_wall_limit(sandbox->slot, ns);

		/* Takes effect for the call already running; see the CPU setter. */
		if (sandbox->in_lua > 0) {
			luaext_watchdog_arm(sandbox->slot);
		}
	}

	return true;
}

/* -------------------------------------------------------------------------
 * The bracket around every entry into the interpreter
 * ---------------------------------------------------------------------- */

void luaext_timers_gc_park(luaext_sandbox *sandbox)
{
	sandbox->gc_parked = true;
}

void luaext_timers_gc_unpark(luaext_sandbox *sandbox)
{
	sandbox->gc_parked = false;
}

bool luaext_finalizers_would_defer(const luaext_sandbox *sandbox)
{
	/* Read only by the one frame that parks around a callback's result push. */
	if (sandbox->gc_parked) {
		return true;
	}

	/*
	 * A host frame is open between the running Lua and the outermost call: a
	 * callback (billHostTime: true parks nothing across it), or a FileSystem or
	 * resolver call. Anything nested that the host enters from there opens its
	 * own fatal scope, so a finaliser run in that window would latch its fatal
	 * on the nested call and the host could catch it, leaving the outer script
	 * to carry on. Finalisers wait until the frame has returned into the
	 * outermost window, where they latch on the call that owns them. Releasing
	 * what the frame returned counts as the frame (luaext_host_zval_release),
	 * since a destructor there can re-enter. With no Lua call open at all, as
	 * when flush() invokes the output callback, an eval() from that callback is
	 * itself outermost and still defers for its whole window.
	 */
	if (sandbox->in_php > 0 || sandbox->in_host_service > 0) {
		return true;
	}

	/*
	 * A nested scope is open whatever host code got us there. The engine runs
	 * destructors of its own accord (the cycle collector fires when a reference
	 * is dropped, an autoloader runs mid-instantiation), and one of them can
	 * enter the sandbox with none of the frames above counted. The scope itself
	 * is the one thing every nested entry that swaps the latch passes through.
	 */
	return sandbox->nested_scope_depth > 0 || sandbox->host_entry_depth > 0;
}

void luaext_finalizers_note_start(luaext_sandbox *sandbox)
{
	sandbox->finalizer_starts++;

	/*
	 * A finaliser is about to run as script code, in the outermost window. The
	 * epoch check restarts the watchdog thread here if a fork happened since the
	 * slot last looked (one relaxed load when none did): cheap defence for a
	 * window whose own return-from-callback check did not run.
	 */
	luaext_watchdog_host_returned(sandbox->slot);
	luaext_timers_settle_enforcer(sandbox);
}

/*
 * The question the patched collector asks before it calls a finaliser (vendored
 * patch 0015). Parking does not stop the collector: it keeps reclaiming host
 * garbage, which is what keeps a host loop bounded when there is no memory
 * ceiling to force an emergency collection. It only defers the finalisers,
 * which are script code, to the next window, and every refusal says so, so the
 * next callback return that may run them does.
 */
int luaext_finalizers_deferred(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);

	if (sandbox == NULL) {
		return 0;
	}

	if (luaext_finalizers_would_defer(sandbox)) {
		if (sandbox->gc_parked) {
			sandbox->finalizers_refused = true;
		}

		sandbox->finalizers_awaiting_window = true;
		sandbox->host_finalizers_awaiting = true;
		return 1;
	}

	luaext_finalizers_note_start(sandbox);

	return 0;
}

/*
 * The question the patched collector asks after a refusal, to decide whether the
 * finalisers of the extension's own that run no script code and no host PHP may
 * run anyway (vendored patch 0022). The only thing that stops them is the park:
 * an argument or result walk in progress, or no call at all. A host frame does
 * not, because what they do (hand a reference to the queue, give a charge back)
 * is what the frame itself may already cause the collector to do. No effect of
 * its own: nothing is counted, since no script code runs.
 */
int luaext_host_finalizers_allowed(lua_State *L)
{
	const luaext_sandbox *sandbox = LUAEXT_SB(L);

	return sandbox != NULL && !sandbox->gc_parked && !sandbox->closed;
}

void luaext_timers_enter_lua(luaext_sandbox *sandbox, luaext_watch_frame *frame)
{
	frame->gc_was_parked = sandbox->gc_parked;
	frame->outer_fiber = sandbox->lua_fiber;
	sandbox->lua_fiber = EG(active_fiber);
	frame->prev_allow_pause = (uint8_t)(sandbox->allow_pause ? 1 : 0);
	frame->was_paused = luaext_watchdog_pause_mask(sandbox->slot);

	if (sandbox->in_lua == 0) {
		/*
		 * The outermost entry, and the ONLY one that arms. A nested call made
		 * from inside a host callback must not restart the clock, or a script
		 * could reset its own budget by bouncing through PHP.
		 */
		luaext_watchdog_arm(sandbox->slot);
		luaext_timers_settle_enforcer(sandbox);

		/*
		 * After the arm, so the first collector step, and any finaliser it
		 * runs, happens with the limits live.
		 */
		luaext_timers_gc_unpark(sandbox);
		sandbox->allow_pause = true;
	} else {
		/*
		 * A nested entry, i.e. the host called back into Lua from inside a
		 * callback. Two things happen, and together they are the nesting rule
		 * the reference implementation pins down.
		 *
		 * First, Lua time always counts: whatever the enclosing callback paused
		 * is reopened for the duration of this call. A script must not be able
		 * to run unbilled just because the PHP frame above it paused.
		 *
		 * Second, whether the code below may pause AT ALL is decided by whether
		 * the chain above it did. If any enclosing frame chose not to pause,
		 * then it is being billed, and a deeper frame must not un-bill it. That
		 * is what makes "paused-PHP to PHP to paused-PHP" count while
		 * "paused-PHP to paused-PHP" does not.
		 */
		sandbox->allow_pause = frame->was_paused != 0;

		if (frame->was_paused != 0) {
			(void)luaext_watchdog_resume(sandbox->slot, frame->was_paused);
			luaext_timers_settle_enforcer(sandbox);

			/*
			 * The park the callback's pause made is lifted for this entry, and
			 * put back by leave_lua. The clocks run again here, so the park no
			 * longer says "nothing bounds the code"; what it would still guard
			 * (an argument or result walk) is parked by its own frame, and a
			 * walk cannot be open here, because it runs no script code.
			 * Finalisers of the script still wait, whatever the park says: this
			 * entry sits inside a host frame, so luaext_finalizers_would_defer()
			 * answers yes and one that ran here would latch its fatal on this
			 * nested call's scope instead of the outer call's. They run once the
			 * frame has returned into the outermost window. What the park keeps
			 * from the collector is only the finalisers of the extension's own
			 * that touch no script value (vendored patch 0022), which is
			 * what keeps one long callback from filling the budget.
			 */
			luaext_timers_gc_unpark(sandbox);
		} else {
			/*
			 * Nothing was paused (billHostTime), so resume() did not run. If the
			 * enclosing callback forked, the child has no watchdog thread yet and
			 * this nested call would run unwatched: restart it here.
			 */
			luaext_watchdog_host_returned(sandbox->slot);
			luaext_timers_settle_enforcer(sandbox);
		}
	}

	sandbox->in_lua++;
}

void luaext_timers_leave_lua(luaext_sandbox *sandbox, const luaext_watch_frame *frame)
{
	sandbox->lua_fiber = frame->outer_fiber;

	if (sandbox->in_lua > 0) {
		sandbox->in_lua--;
	}

	if (sandbox->in_lua == 0) {
		luaext_watchdog_disarm(sandbox->slot);

		/*
		 * Where the sticky interrupt flag is finally dropped, and the reason it
		 * happens here rather than inside disarm(): Sandbox::interrupt() can
		 * raise the flag on a sandbox that has no limit and was never armed, and
		 * a flag left standing after the call it aborted would poison every
		 * subsequent one. Unconditional, because "was this armed?" is not the
		 * question -- "has this call finished?" is.
		 */
		atomic_store_explicit(&sandbox->irq.interrupted, (unsigned char)0, memory_order_relaxed);
		atomic_store_explicit(&sandbox->irq.reason, (unsigned char)LUAEXT_IRQ_NONE,
							  memory_order_relaxed);

		/*
		 * Only the outermost exit parks. A nested exit is still inside an
		 * enclosing window, and lua_gc() answers -1 while a finaliser runs.
		 */
		luaext_timers_gc_park(sandbox);
	} else {
		uint8_t live = luaext_watchdog_pause_mask(sandbox->slot);
		uint8_t restore = (uint8_t)(frame->was_paused & ~live);
		uint8_t release = (uint8_t)(live & ~frame->was_paused);

		/*
		 * Put the pause state back exactly as this frame found it. A callback
		 * deeper in that paused and never resumed does not get to leak its pause
		 * outward, and one that resumed something its caller had paused does not
		 * get to leave its caller billed.
		 */
		if (release != 0) {
			(void)luaext_watchdog_resume(sandbox->slot, release);
			luaext_timers_settle_enforcer(sandbox);
		}

		if (restore != 0) {
			luaext_watchdog_pause(sandbox->slot, restore);
		}

		/* Finalisers are deferred again exactly where this frame found them. */
		sandbox->gc_parked = frame->gc_was_parked;
	}

	sandbox->allow_pause = frame->prev_allow_pause != 0;
}

/* -------------------------------------------------------------------------
 * Pausing
 * ---------------------------------------------------------------------- */

bool luaext_timers_may_pause(const luaext_sandbox *sandbox)
{
	return sandbox->allow_pause;
}

void luaext_timers_read_clocks(const luaext_sandbox *sandbox, luaext_watch_reading *reading)
{
	luaext_watchdog_read(sandbox->slot, reading);
}

const luaext_watch_reading *luaext_timers_way_out(const luaext_sandbox *sandbox,
												  const uint32_t *depth, uint8_t mask,
												  luaext_watch_reading *storage)
{
	/* Used by the span when it is the outermost one, and by the pause when the
	 * crossing really pauses (the same test luaext_timers_pause_at() makes). */
	if (*depth != 0 && (mask == 0 || !sandbox->allow_pause)) {
		return NULL;
	}

	luaext_timers_read_clocks(sandbox, storage);

	return storage;
}

const luaext_watch_reading *luaext_timers_way_back(const luaext_sandbox *sandbox,
												   const struct luaext_host_span *span,
												   luaext_watch_reading *storage)
{
	/* Used by the span when it is the outermost one, and by the reopen when
	 * anything is paused. The mask is read now, after the host code, which may
	 * have changed it. */
	if (!span->outermost && luaext_watchdog_pause_mask(sandbox->slot) == 0) {
		return NULL;
	}

	luaext_timers_read_clocks(sandbox, storage);

	return storage;
}

bool luaext_timers_pause(luaext_sandbox *sandbox, uint8_t mask)
{
	return luaext_timers_pause_at(sandbox, mask, NULL);
}

bool luaext_timers_pause_at(luaext_sandbox *sandbox, uint8_t mask,
							const luaext_watch_reading *reading)
{
	if (!sandbox->allow_pause || mask == 0) {
		return false;
	}

	luaext_watchdog_pause_at(sandbox->slot, mask, reading);

	/*
	 * With the clocks stopped nothing can bound a finaliser, and the host
	 * code running now may well allocate in this very sandbox (a callback that
	 * calls setGlobal, getGlobal, wrapCallable ...), which is a collector step.
	 * Finalisers wait until the clocks reopen.
	 */
	luaext_timers_gc_park(sandbox);

	return true;
}

void luaext_timers_resume(luaext_sandbox *sandbox, uint8_t mask)
{
	luaext_timers_resume_at(sandbox, mask, NULL);
}

void luaext_timers_resume_at(luaext_sandbox *sandbox, uint8_t mask,
							 const luaext_watch_reading *reading)
{
	if (mask == 0) {
		return;
	}

	/*
	 * The return says the budget was ALREADY spent when the segment reopened,
	 * and it is discarded on purpose: the watchdog has by then raised the
	 * interrupt itself, with the reason it actually measured. Re-raising here
	 * would mean guessing between CPU and wall and getting it wrong half the
	 * time. Delivery is the next hook tick or LUAEXT_CHECK, which is also the
	 * only safe answer -- this is reachable from a PHP method body, where a
	 * longjmp has nothing to unwind to.
	 */
	(void)luaext_watchdog_resume_at(sandbox->slot, mask, reading);
	luaext_timers_settle_enforcer(sandbox);

	/*
	 * Only inside a window, and only once nothing is paused any more. Inside a
	 * host frame the finaliser question is answered by luaext_finalizers_deferred
	 * whatever this flag says.
	 */
	if (sandbox->in_lua > 0 && luaext_watchdog_pause_mask(sandbox->slot) == 0) {
		luaext_timers_gc_unpark(sandbox);
	}
}

void luaext_timers_php_returned(luaext_sandbox *sandbox, const luaext_watch_reading *reading)
{
	/*
	 * A callback that paused and forgot to resume does not get to keep the
	 * pause. Everything is reopened unconditionally: the callback was entered
	 * from Lua, and Lua time always counts, so there is no earlier pause state
	 * worth preserving here. The nesting cases where there IS one are handled by
	 * leave_lua, which knows what its own frame found.
	 *
	 * With billHostTime: true nothing was paused, and a callback that forked is
	 * the one place the child learns it has no watchdog thread.
	 */
	uint8_t paused = luaext_watchdog_pause_mask(sandbox->slot);

	if (paused != 0) {
		luaext_timers_resume_at(sandbox, paused, reading);
	}

	luaext_watchdog_host_returned(sandbox->slot);
	luaext_timers_settle_enforcer(sandbox);
}

void luaext_timers_crossing_begin(luaext_sandbox *sandbox, uint8_t timers_to_pause,
								  luaext_host_crossing *crossing)
{
	luaext_timers_crossing_begin_at(sandbox, timers_to_pause, crossing, NULL);
}

void luaext_timers_crossing_begin_at(luaext_sandbox *sandbox, uint8_t timers_to_pause,
									 luaext_host_crossing *crossing,
									 const luaext_watch_reading *reading)
{
	crossing->paused_on_entry = luaext_watchdog_pause_mask(sandbox->slot);

	if (timers_to_pause != 0) {
		(void)luaext_timers_pause_at(sandbox, timers_to_pause, reading);
	}
}

void luaext_timers_crossing_end(luaext_sandbox *sandbox, const luaext_host_crossing *crossing)
{
	luaext_timers_crossing_end_at(sandbox, crossing, NULL);
}

void luaext_timers_crossing_end_at(luaext_sandbox *sandbox, const luaext_host_crossing *crossing,
								   const luaext_watch_reading *reading)
{
	uint8_t live = luaext_watchdog_pause_mask(sandbox->slot);
	uint8_t release = (uint8_t)(live & ~crossing->paused_on_entry);
	uint8_t restore = (uint8_t)(crossing->paused_on_entry & ~live);

	/*
	 * What the host code paused, or what this crossing paused for it, reopens.
	 * Bits that were already paused on the way in are left to whoever paused
	 * them.
	 */
	if (release != 0) {
		luaext_timers_resume_at(sandbox, release, reading);
	}

	/*
	 * A timer an outer frame had paused and this host code resumed goes back to
	 * paused: that frame's host code is still running and expects the pause.
	 */
	if (restore != 0) {
		luaext_watchdog_pause(sandbox->slot, restore);
		luaext_timers_gc_park(sandbox);
	}

	luaext_timers_host_returned(sandbox);
}

void luaext_timers_host_returned(luaext_sandbox *sandbox)
{
	luaext_watchdog_host_returned(sandbox->slot);
	luaext_timers_settle_enforcer(sandbox);
}

/* -------------------------------------------------------------------------
 * Timing a host crossing, for stats
 * ---------------------------------------------------------------------- */

void luaext_timers_span_begin(luaext_sandbox *sandbox, uint32_t *depth, luaext_host_span *span,
							  const luaext_watch_reading *reading)
{
	luaext_watch_reading fresh;

	span->outermost = ((*depth)++ == 0);

	if (!span->outermost) {
		return;
	}

	if (reading == NULL) {
		luaext_timers_read_clocks(sandbox, &fresh);
		reading = &fresh;
	}

	span->wall_start = reading->wall_ns;
	span->cpu_start = reading->cpu_ns;
	span->cpu_ok = reading->cpu_ok;
}

void luaext_timers_span_end(luaext_sandbox *sandbox, uint32_t *depth, luaext_host_span *span,
							const luaext_watch_reading *reading, uint64_t *wall_ns,
							uint64_t *cpu_ns)
{
	luaext_watch_reading fresh;

	if (*depth != 0) {
		(*depth)--;
	}

	if (!span->outermost) {
		return;
	}

	if (reading == NULL) {
		luaext_timers_read_clocks(sandbox, &fresh);
		reading = &fresh;
	}

	/* Guarded like the CPU half below: a failed or regressed clock read would
	 * wrap the subtraction and poison the accumulated stat permanently. A span
	 * the clock cannot measure contributes nothing rather than everything. */
	if (reading->wall_ns >= span->wall_start) {
		*wall_ns += reading->wall_ns - span->wall_start;
	}

	if (span->cpu_ok && reading->cpu_ok && reading->cpu_ns >= span->cpu_start) {
		*cpu_ns += reading->cpu_ns - span->cpu_start;
	}
}

/* -------------------------------------------------------------------------
 * Usage
 * ---------------------------------------------------------------------- */

double luaext_timers_cpu_seconds(const luaext_sandbox *sandbox)
{
	return (double)luaext_watchdog_cpu_ns(sandbox->slot) / 1e9;
}

double luaext_timers_wall_seconds(const luaext_sandbox *sandbox)
{
	return (double)luaext_watchdog_wall_ns(sandbox->slot) / 1e9;
}

/* -------------------------------------------------------------------------
 * Interrupt request
 * ---------------------------------------------------------------------- */

void luaext_timers_request(luaext_sandbox *sandbox, luaext_irq_reason reason)
{
	/*
	 * Reachable from a FOREIGN thread through Sandbox::interrupt(), so it may
	 * touch nothing but these two atomics -- not a lock, not the slot, not even
	 * `closed`. Reason first and relaxed, then the flag with release, so a
	 * reader that observes the flag also observes the reason.
	 */
	atomic_store_explicit(&sandbox->irq.reason, (unsigned char)reason, memory_order_relaxed);
	atomic_store_explicit(&sandbox->irq.interrupted, (unsigned char)1, memory_order_release);
}

/* -------------------------------------------------------------------------
 * The always-armed count hook
 * ---------------------------------------------------------------------- */

/*
 * Whether the state's current hook is ours.
 *
 * Asked by the vendored lgc.c, which disables hooks around every __gc finaliser
 * because an arbitrary Lua hook function may allocate, yield or re-enter the
 * collector. Ours is a C function that allocates nothing and either returns or
 * raises, so upstream's reason does not apply to it -- and with hooks off there
 * is nothing in the interpreter that can interrupt a finaliser's dispatch loop
 * at all, which makes an infinite __gc unstoppable.
 *
 * Declared in the vendored luaext_lua_hooks.h, which knows nothing about PHP.
 */
int luaext_hook_is_ours(lua_State *L)
{
	return lua_gethook(L) == luaext_timers_hook;
}

/*
 * The last line of defence, at the boundary where a call into Lua returns.
 *
 * Lua has places the sandbox cannot patch away where an error simply stops
 * travelling: a stock pcall catches one, and GCTM turns one into a warning. The
 * interrupt flag is sticky precisely so that a breach survives all of them -- so
 * a call that returns "successfully" with the flag still raised did not succeed,
 * and saying otherwise would report a limit that was in fact escaped.
 *
 * This is independent of the sandbox's pcall replacement rather than a
 * substitute for it: the replacement stops the script AT the pcall, which is
 * both faster and gives the right traceback. This catches whatever gets past.
 */
bool luaext_timers_final_check(luaext_sandbox *sandbox)
{
	return luaext_watchdog_final_check(sandbox->slot);
}

bool luaext_timers_interrupt_flagged(const luaext_sandbox *sandbox)
{
	return atomic_load_explicit(&sandbox->irq.interrupted, memory_order_relaxed);
}

bool luaext_timers_throw_if_interrupted(luaext_sandbox *sandbox)
{
	zend_class_entry *ce;
	const char *what;

	/*
	 * Sample before reading the flag, because the flag alone is a race the
	 * watchdog thread can lose: a script that crosses its deadline just before
	 * returning is back here before the thread's next wakeup, and the caller is
	 * about to disarm the slot -- after which the wakeup finds nothing to
	 * service and a measured breach reports success. One direct evaluation
	 * makes the verdict depend on the clock, not on thread latency.
	 */
	(void)luaext_watchdog_final_check(sandbox->slot);

	if (!atomic_load_explicit(&sandbox->irq.interrupted, memory_order_relaxed)) {
		return false;
	}

	atomic_thread_fence(memory_order_acquire);

	switch ((luaext_irq_reason)atomic_load_explicit(&sandbox->irq.reason, memory_order_relaxed)) {
	case LUAEXT_IRQ_CPU:
		ce = luaext_ce_cpu_limit_error;
		what = "CPU limit";
		break;

	case LUAEXT_IRQ_WALL:
		ce = luaext_ce_wall_clock_limit_error;
		what = "wall-clock limit";
		break;

	case LUAEXT_IRQ_OUTPUT:
		ce = luaext_ce_output_limit_error;
		what = "output limit";
		break;

	default:
		ce = luaext_ce_host_abort_error;
		what = "host interrupt";
		break;
	}

	/*
	 * Two ways to arrive here, deliberately not distinguished: the script
	 * caught a breach mid-run and carried on to the end, or the budget ran out
	 * so close to the end that this boundary's own sample is what noticed.
	 * Either way the call finished in breach and its result is not returned.
	 */
	zend_throw_exception_ex(ce, 0,
							"The script reached the end of the call with its %s exceeded. The "
							"result is discarded: a limit a script can outrun or outlive is not "
							"a limit.",
							what);

	return true;
}

void luaext_timers_hook(lua_State *L, lua_Debug *ar)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);

	(void)ar;

	if (sandbox == NULL) {
		return;
	}

	/*
	 * The flag first, because it is a relaxed load of one byte and covers every
	 * writer: the watchdog thread, Sandbox::interrupt() from a foreign thread,
	 * and the output sink overflowing inside a frame that could not raise.
	 */
	LUAEXT_CHECK(L);

	/*
	 * Then the strided clock self-check. This is what makes the CPU limit
	 * independent of the watchdog thread entirely: CPU can only be consumed
	 * where instructions execute, so the thread executing them is in the best
	 * position to notice its own overrun. Failing to start the watchdog thread
	 * therefore degrades the WALL limit and leaves this one intact.
	 */
	if (luaext_watchdog_self_check(sandbox->slot)) {
		luaext_raise_interrupt(L);
	}
}
