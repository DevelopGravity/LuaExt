/*
 * luaext — running Lua and reading its results.
 *
 * Two rules shape this file.
 *
 * The first is that every entry into the interpreter is protected and carries
 * the traceback handler. A script is untrusted, so an error it raises has to
 * arrive back here as a status code rather than as a longjmp past a PHP method
 * body, and it has to arrive with the stack it failed on already recorded --
 * that stack no longer exists by the time the host asks about it.
 *
 * The second is that nothing here indexes a table through a metamethod. Reading
 * a global, walking a dotted path and converting a result all happen after the
 * script has nominally finished, and running its __index there would hand
 * control back to untrusted code outside the call that was bounding it. Every
 * lookup below is raw for that reason, which is the same reason the conversion
 * subsystem walks tables raw.
 *
 * The stack contract is written on each function and holds on both paths: a
 * failure leaves the interpreter exactly as it was found, so a refused
 * conversion costs a value and never a usable sandbox.
 */

#include "luaext_exec.h"

#include "luaext_convert.h"
#include "luaext_corolib.h"
#include "luaext_defer.h"
#include "luaext_error.h"
#include "luaext_openlibs.h"
#include "luaext_sandbox.h"
#include "luaext_alloc.h"
#include "luaext_timers.h"
#include "luaext_vfs.h"

#include <lauxlib.h>
#include <lua.h>

#include <limits.h>
#include <string.h>

#include <Zend/zend_exceptions.h>

/*
 * Bytes of a dotted path echoed into an error message.
 *
 * A path is host-supplied rather than script-supplied, so this is not a
 * disclosure boundary; it exists because the raise buffer is fixed and a
 * precision argument to "%.*s" is an int.
 */
#define LUAEXT_EXEC_PATH_SHOWN 96

/* -------------------------------------------------------------------------
 * Shared guards
 * ---------------------------------------------------------------------- */

/* The body of luaext_exec_collect_protected(): a full collection, inside a protected call. */
static int luaext_exec_collect_trampoline(lua_State *L)
{
	(void)lua_gc(L, LUA_GCCOLLECT);

	return 0;
}

/*
 * A full collection at the outermost return, where no protected call is open and
 * so no error handler: the collector throws a finaliser's error when a breach is
 * flagged or latched (it checks errorJmp, but L's own stack room here is only what
 * the last call left). The trampoline gives it a handler and a fresh C frame; the
 * outcome is not needed, because a latched breach is read from the latch and a
 * flagged one from the flag afterwards. A stack that cannot take the frame skips
 * the collection.
 */
static void luaext_exec_collect_protected(lua_State *L)
{
	if (!lua_checkstack(L, 3)) {
		return;
	}

	lua_pushcfunction(L, luaext_exec_collect_trampoline);

	if (lua_pcall(L, 0, 0, 0) != LUA_OK) {
		lua_pop(L, 1);
	}
}

/* The body of luaext_exec_recover_budget(): the waiting finalisers, then what they freed. */
static int luaext_exec_recover_trampoline(lua_State *L)
{
	/*
	 * The first cycle calls the finalisers that were left waiting (the collector asks
	 * and, with the call armed and no host frame open, is told yes); what they and the
	 * script's own garbage held is freed by the next cycle, since an object is collected
	 * after its finaliser has run and not in the same cycle.
	 */
	(void)lua_gc(L, LUA_GCCOLLECT);
	(void)lua_gc(L, LUA_GCCOLLECT);

	return 0;
}

/*
 * At an outermost entry, when the ledger stands near its limit and finalisers are
 * waiting, run them first, with the limits live and the budget raised by a fixed
 * reserve for this run only.
 *
 * This answers the state a loop in one long host callback leaves: the script's
 * finalisers could not run while it was open, their objects hold the budget, and every
 * allocation of the next call is refused. No collection could start, because starting
 * one needs memory.
 *
 *   - Nothing runs where the limits are not live: this is inside the entry's armed
 *     window and fatal scope, so a finaliser that loops is stopped by the limit. Nothing
 *     runs with a host frame open, an interrupt flagged, a fatal latched or the
 *     collector stopped by the script.
 *   - The reserve is a field the ceiling adds, not a change to the limit, so
 *     Sandbox::setLimits() from a finaliser's host call is not overwritten; it is
 *     dropped on every path out of the protected call and does not stack between runs.
 *   - Once per public entry, at its very start, before it reads the interpreter or
 *     pushes anything: the drain below runs host code in the middle of nothing. A
 *     nested entry never runs it.
 *
 * What the finalisers queued is released here, after the window is closed and the latch
 * cleared, as at the end of any outermost call (the items stay billed until then, and a
 * call refused straight after would leave the budget as full as it found it). A
 * destructor is host code: what it throws is the exception the host receives (validate()
 * included) and the call is not run; it may close the sandbox (the call ends with the
 * closed-sandbox error), enter it again, on this fibre or another (this entry holds
 * nothing on the stack, so a suspended fibre leaves nothing half done), or call exit()
 * (the drain stops, the rest stays queued, the call is not run).
 *
 * Returns false with an exception pending when the run, or what it released, ended in
 * one, or when the sandbox is no longer usable by this fibre afterwards
 * (luaext_sandbox_check_usable()).
 */
bool luaext_exec_recover_budget(luaext_sandbox *sandbox)
{
	lua_State *L;
	luaext_watch_frame frame;
	luaext_fatal_scope latch_scope;
	int status = LUA_OK;
	bool interrupted;
	bool latched = false;
	bool ran = false;

	if (sandbox->in_lua != 0 || sandbox->closed || sandbox->L == NULL || EG(exception) != NULL ||
		!luaext_alloc_above_reserve_line(sandbox)) {
		return true;
	}

	L = luaext_exec_state(sandbox);

	if (!luaext_gc_finalizers_pending(L) || !lua_checkstack(L, 3)) {
		return true;
	}

	luaext_fatal_scope_enter(sandbox, &latch_scope);
	luaext_timers_enter_lua(sandbox, &frame);

	if (!luaext_finalizers_would_defer(sandbox) && !sandbox->fatal.set &&
		!luaext_timers_interrupt_flagged(sandbox) && lua_gc(L, LUA_GCISRUNNING) == 1 &&
		luaext_alloc_recovery_begin(sandbox)) {
		int outer_no_raise_depth = sandbox->no_raise_depth;

		ran = true;
		sandbox->no_raise_depth = 0;
		lua_pushcfunction(L, luaext_exec_recover_trampoline);
		status = lua_pcall(L, 0, 0, 0);
		sandbox->no_raise_depth = outer_no_raise_depth;
		luaext_alloc_recovery_end(sandbox);
	}

	interrupted = status == LUA_OK && luaext_timers_throw_if_interrupted(sandbox);
	latched = status == LUA_OK && !interrupted && luaext_fatal_throw_latched(sandbox, L, LUA_OK);
	luaext_timers_leave_lua(sandbox, &frame);

	if (status != LUA_OK) {
		luaext_error_throw_from_lua(sandbox, L, status);
	}

	luaext_fatal_scope_leave(sandbox, &latch_scope);
	luaext_fatal_clear(sandbox);

	if (ran) {
		/* Outermost, no Lua running: the exception this run ended with, if any, stays
		 * on top of what a destructor throws. */
		luaext_defer_drain(sandbox);

		/*
		 * A destructor is host code: it can have closed the sandbox, and it can have
		 * suspended its fibre and let another one in, which is now inside a call
		 * (a host callback that suspended). With an exception pending the entry ends
		 * and nothing here reads the interpreter. Without, the guards every entry
		 * passes are asked again, so the state is reported as it is: closed, or busy
		 * in another fibre. Nothing else needs asking: no Lua was running, so the
		 * state this entry will resolve is the main one, which only a close changes.
		 */
		if (EG(exception) != NULL || !luaext_sandbox_check_usable(sandbox)) {
			return false;
		}
	}

	return status == LUA_OK && !interrupted && !latched && EG(exception) == NULL;
}

/*
 * Openness is a property of the sandbox's main state, so this asks about that
 * one; which state the work then runs on is luaext_exec_state()'s question.
 */
static bool luaext_exec_ready(const luaext_sandbox *sandbox)
{
	if (sandbox == NULL || sandbox->closed || sandbox->L == NULL) {
		zend_throw_exception(luaext_ce_closed_sandbox_error, "The sandbox has been closed", 0);
		return false;
	}

	return true;
}

/*
 * The state this call should run on: whichever one is executing, not always the
 * main thread.
 *
 * Outside a coroutine these are the same object and nothing changes. Inside one
 * they differ, and the difference matters. A host callback invoked from a
 * coroutine runs on THAT coroutine's C stack, so when it calls back into Lua the
 * re-entrant call belongs there too -- a C function calling lua_pcall on the
 * state it was itself called from is the ordinary, documented pattern.
 *
 * Using the main thread instead would push a call onto a state that is sitting
 * inside lua_resume, and lua_resume transfers the C-call budget with
 * `L->nCcalls = getCcalls(from)`. Spending more of that budget on `from` while
 * the resume is outstanding makes the accounting that guards against a genuine
 * C-stack overflow wrong, which turns a Lua error into a crash. Lua's API
 * checker does not object to it, which is precisely why it is worth writing
 * down rather than leaving to be rediscovered.
 *
 * running_L is set at construction and maintained by the coroutine wrapper
 * around every resume, so it is never null for an open sandbox.
 */
lua_State *luaext_exec_state(const luaext_sandbox *sandbox)
{
	return sandbox->running_L != NULL ? sandbox->running_L : sandbox->L;
}

static int luaext_exec_shown(size_t length)
{
	return length > LUAEXT_EXEC_PATH_SHOWN ? LUAEXT_EXEC_PATH_SHOWN : (int)length;
}

/* -------------------------------------------------------------------------
 * Loading
 * ---------------------------------------------------------------------- */

bool luaext_exec_load(luaext_sandbox *sandbox, const char *code, size_t code_len,
					  const char *chunk_name, bool allow_binary)
{
	lua_State *L;
	size_t max_source;
	int status;
	int outer_no_raise_depth;
	bool interrupted;
	luaext_watch_frame frame;
	luaext_fatal_scope latch_scope;

	if (!luaext_exec_ready(sandbox)) {
		return false;
	}

	L = luaext_exec_state(sandbox);
	max_source = sandbox->policy.limits.max_source_bytes;

	/*
	 * Before the parser sees a byte of it. The parser is bounded twice: by this
	 * byte ceiling, which caps the memory a hostile source can make it build,
	 * and by the armed window below, inside which the lexer observes the
	 * interrupt flag once per token. Truncating to fit would compile something
	 * the caller did not write, which is worse than refusing.
	 */
	if (max_source != 0 && code_len > max_source) {
		/* SourceLimitError, not SyntaxError: the source is not malformed. It
		 * exceeded a limit before the parser saw it, so there is no line to
		 * point at. */
		zend_throw_exception_ex(luaext_ce_source_limit_error, 0,
								"The chunk is %zu bytes, which exceeds the %zu byte source limit "
								"this sandbox was configured with",
								code_len, max_source);
		return false;
	}

	/* Not a SyntaxError: nothing is wrong with the chunk, and saying otherwise
	 * would send whoever reads the log looking at the wrong thing. */
	if (!lua_checkstack(L, 4)) {
		zend_throw_exception(luaext_ce_memory_limit_error,
							 "Cannot compile a chunk: the interpreter stack cannot grow", 0);
		return false;
	}

	/* Timed like every other way into the interpreter: a parse is a loop no
	 * script instruction ever reaches, so without a window nothing could stop
	 * it. A breach inside it surfaces as the fatal userdata (status != OK); one
	 * that lands as the parse finishes is reported here instead. */
	/* The parse is a protected entry into the interpreter, and a host callback
	 * can reach it while an outer call carries a latched breach (a <close>
	 * handler or finaliser compiling during the unwind). Without a scope,
	 * luaext_error_throw_from_lua() would deliver that outer breach to this
	 * caller and clear it. See luaext_fatal_scope. It comes before
	 * luaext_timers_enter_lua(), which raises the in_lua count the scope reads
	 * to decide whether it is nested. */
	luaext_fatal_scope_enter(sandbox, &latch_scope);
	luaext_timers_enter_lua(sandbox, &frame);

	/*
	 * The security boundary of the whole extension sits in this one argument.
	 * Lua has no bytecode verifier and has never claimed one: a crafted binary
	 * chunk is arbitrary native execution, not a parse error. "t" makes that
	 * unreachable from a string an untrusted caller supplied; "bt" is only
	 * reached once the caller has checked the loadBytecode capability.
	 */
	/* A raise inside the parser unwinds only as far as luaD_protectedparser, so
	 * a no-raise bracket held by an outer frame (a resolver or an autoloader
	 * that re-entered compile()) is not at risk. Set its depth aside exactly as
	 * luaext_exec_pcall does, or the debug assertion reports a violation that
	 * is not one. */
	outer_no_raise_depth = sandbox->no_raise_depth;
	sandbox->no_raise_depth = 0;
	status = luaL_loadbufferx(L, code, code_len, chunk_name, allow_binary ? "bt" : "t");
	sandbox->no_raise_depth = outer_no_raise_depth;
	interrupted = status == LUA_OK && luaext_timers_throw_if_interrupted(sandbox);
	luaext_timers_leave_lua(sandbox, &frame);

	if (interrupted) {
		lua_pop(L, 1);
		luaext_fatal_scope_leave(sandbox, &latch_scope);
		return false;
	}

	if (status != LUA_OK) {
		/* Pops the message the loader pushed, so the stack is as we found it. */
		luaext_error_throw_from_lua(sandbox, L, status);
		luaext_fatal_scope_leave(sandbox, &latch_scope);

		/* A syntax error means the chunk never ran, so there is no stack behind
		 * it. This is the only place that knows the name it was compiled under.
		 * Any other failure is a fatal a finaliser raised during the parse, which
		 * has nothing to do with the chunk being compiled: no frame is invented. */
		if (status == LUA_ERRSYNTAX) {
			luaext_error_attach_compile_context(chunk_name);
		}

		return false;
	}

	luaext_fatal_scope_leave(sandbox, &latch_scope);
	return true;
}

/* -------------------------------------------------------------------------
 * Pushing PHP values under protection
 * ---------------------------------------------------------------------- */

typedef struct {
	zval *values;
	uint32_t count;
} luaext_exec_values;

/* Argument 1 is the descriptor; every converted value comes back as a result. */
static int luaext_exec_push_trampoline(lua_State *L)
{
	const luaext_exec_values *request;
	uint32_t index;

	LUAEXT_INTERNAL_ONLY(L, 1);
	request = (const luaext_exec_values *)lua_touserdata(L, 1);
	lua_settop(L, 0);

	if (!lua_checkstack(L, (int)request->count + LUA_MINSTACK)) {
		luaext_error_raise(L, LUAEXT_ERR_CONVERSION, true, "%s",
						   "Cannot convert PHP values to Lua: the interpreter stack cannot grow "
						   "far enough to hold them");
	}

	for (index = 0; index < request->count; index++) {
		luaext_convert_push_zval(LUAEXT_SB(L), L, &request->values[index]);
	}

	return (int)request->count;
}

/*
 * Convert `count` PHP values onto the stack, leaving exactly that many on
 * success and nothing on failure.
 *
 * Deliberately a separate protected call from the one that runs the function.
 * Folding the two together would leave this frame sitting underneath the
 * script's own, and every traceback the host ever sees would carry a C frame
 * from the plumbing beneath its main chunk.
 */
static bool luaext_exec_push_values(luaext_sandbox *sandbox, zval *values, uint32_t count)
{
	luaext_exec_values request;
	lua_State *L;
	int top;
	int handler;
	int status;
	luaext_fatal_scope latch_scope;

	if (!luaext_exec_ready(sandbox)) {
		return false;
	}

	L = luaext_exec_state(sandbox);
	top = lua_gettop(L);

	if (count > (uint32_t)INT_MAX - LUA_MINSTACK || !lua_checkstack(L, (int)count + LUA_MINSTACK)) {
		zend_throw_exception(luaext_ce_conversion_error,
							 "Cannot convert PHP values to Lua: the interpreter stack cannot grow",
							 0);
		return false;
	}

	request.values = values;
	request.count = count;

	lua_pushcfunction(L, luaext_error_traceback_handler);
	handler = lua_gettop(L);

	lua_pushcfunction(L, luaext_exec_push_trampoline);
	lua_pushlightuserdata(L, &request);

	luaext_fatal_scope_enter(sandbox, &latch_scope);
	{
		const void *armed = luaext_internal_arm(sandbox, &request);
		status = luaext_pcall_host(sandbox, L, 1, (int)count, handler);
		luaext_internal_disarm(sandbox, armed);
	}

	if (status != LUA_OK) {
		luaext_error_throw_from_lua(sandbox, L, status);
		luaext_fatal_scope_leave(sandbox, &latch_scope);
		lua_settop(L, top);
		return false;
	}

	luaext_fatal_scope_leave(sandbox, &latch_scope);

	/* Leaves only the converted values where the caller expects them. */
	lua_remove(L, handler);

	return true;
}

bool luaext_exec_push_value(luaext_sandbox *sandbox, zval *value)
{
	return luaext_exec_push_values(sandbox, value, 1);
}

/* -------------------------------------------------------------------------
 * Calling
 * ---------------------------------------------------------------------- */

bool luaext_exec_pcall(luaext_sandbox *sandbox, int func_index, zval *args, uint32_t argc,
					   zval *return_value)
{
	luaext_watch_frame frame;
	lua_State *L;
	int base;
	int handler;
	int status;
	int outer_no_raise_depth;
	bool converted;
	bool interrupted;
	bool latched;
	bool host_collected = false;
	zend_object *flush_failure = NULL;
	const zend_op *flush_failure_opline = NULL;
	luaext_fatal_scope latch_scope;

	if (!luaext_exec_ready(sandbox)) {
		return false;
	}

	L = luaext_exec_state(sandbox);
	func_index = lua_absindex(L, func_index);

	/*
	 * A relative index that resolves below the stack means the caller pushed
	 * the function onto a different state than this one -- the two differ
	 * whenever a coroutine is running. Refusing here is what keeps that a
	 * reported error rather than a call through whatever the slot happens to
	 * hold, since api_check is compiled out of a release build.
	 */
	if (func_index < 1) {
		zend_throw_exception(luaext_ce_runtime_error,
							 "Cannot call a Lua function: it is not on this interpreter's stack",
							 0);
		return false;
	}

	/* Everything at or above the function belongs to this call and goes with
	 * it, which is what "leaving nothing on the stack" means. */
	base = func_index - 1;

	if (!lua_checkstack(L, LUA_MINSTACK)) {
		lua_settop(L, base);
		zend_throw_exception(luaext_ce_conversion_error,
							 "Cannot call a Lua function: the interpreter stack cannot grow", 0);
		return false;
	}

	/*
	 * The handler goes on before the call, not after the failure: it runs while
	 * the erroring stack still exists, and that stack is the only thing that can
	 * say where the script went wrong.
	 */
	lua_pushcfunction(L, luaext_error_traceback_handler);
	handler = lua_gettop(L);

	lua_pushvalue(L, func_index);

	if (argc > 0 && !luaext_exec_push_values(sandbox, args, argc)) {
		lua_settop(L, base);
		return false;
	}

	sandbox->lua_calls_in++;

	/* The latch is this call's own; see luaext_fatal_scope. */
	luaext_fatal_scope_enter(sandbox, &latch_scope);

	/*
	 * VfsQuota::$maxOperations is a budget PER SANDBOX CALL, so it resets here.
	 *
	 * luaext_vfs_begin_call() performs the reset, so a host that runs many calls
	 * does not find the hundredth refused because the first ninety-nine spent
	 * the budget. Without the reset the counter only climbs, and a long-lived
	 * sandbox refuses every filesystem call from some point on. The error
	 * message a script sees ("this call has already made N operations") is
	 * accurate only because the count restarts here.
	 *
	 * Guarded on the OUTERMOST entry for the same reason the timers are: a nested
	 * call reached through a host callback is part of the call already running,
	 * and handing it a fresh budget would let a script reset its own quota by
	 * bouncing through the host.
	 */
	if (sandbox->in_lua == 0) {
		luaext_vfs_begin_call(sandbox);
	}

	/*
	 * The one bracket that arms the timing limits. It also owns in_lua, because
	 * only the OUTERMOST entry may arm and the depth is how that is known: a
	 * nested call made from inside a host callback must not restart the clock.
	 */
	luaext_timers_enter_lua(sandbox, &frame);

	/*
	 * Entering the interpreter starts a NEW frame for the no-raise discipline,
	 * so the outer frame's depth is set aside for the duration.
	 *
	 * That discipline says: do not raise while THIS frame still owns a zval or
	 * an allocation, because lua_error() longjmps past C cleanup. A nested entry
	 * is reached through a host callback, and luaext_phpcall_invoke holds the
	 * bracket across that callback because it owns the converted arguments --
	 * but a raise from inside this pcall unwinds only as far as this pcall, and
	 * cannot reach those arguments at all. Inheriting the outer depth would
	 * therefore report a violation that is not one, and the assertion would be
	 * describing something untrue rather than protecting anything.
	 */
	outer_no_raise_depth = sandbox->no_raise_depth;
	sandbox->no_raise_depth = 0;

	status = lua_pcall(L, (int)argc, LUA_MULTRET, handler);

	sandbox->no_raise_depth = outer_no_raise_depth;

	/*
	 * Asked BEFORE leaving, because leaving is where the sticky interrupt flag
	 * is cleared and the slot disarmed. A call that came back with LUA_OK while
	 * in breach did not succeed -- whether something inside it caught the
	 * breach and carried on, or the budget ran out too close to the end for the
	 * watchdog thread to have delivered it yet -- and its results are not
	 * results.
	 */
	/*
	 * INSIDE the bracket, and BEFORE the interrupt is examined. Both halves of
	 * that placement are load bearing.
	 *
	 * Inside, because closing a coroutine runs its <close> variables -- untrusted
	 * Lua -- and the outermost leave_lua below disarms the watchdog and clears
	 * the sticky interrupt flag. Sweeping after it would run those handlers
	 * unmetered and uninterruptible, so `while true do end` in a <close> body
	 * would hang the process: the denial of service luaext_timers_detach()
	 * already defends close() against.
	 *
	 * Before, because a handler that burns the remaining budget raises the flag
	 * during the sweep. Asking about the interrupt first would read it too early
	 * and report a clean return for a call that overran inside its own cleanup.
	 * lua_closethread's status is not consulted for this: it reports what one
	 * thread did, whereas the flag is what the whole call did.
	 */
	if (sandbox->in_lua == 1) {
		luaext_corolib_sweep(sandbox);

		/*
		 * Open files go the same way, and after the coroutines rather than
		 * before: a <close> handler running in the sweep above may still write to
		 * a file, and flushing first would drop exactly the bytes the handler was
		 * there to produce.
		 */
		flush_failure = luaext_vfs_sweep(sandbox, &flush_failure_opline);
	}

	/*
	 * PHP's own memory is checked here too, at the outermost return and while the
	 * clocks still run, for a call that ended in an error as much as one that
	 * returned: the objects behind proxies the script dropped but Lua has not
	 * collected are freed only after a collection, and nothing else would give
	 * the host that room back before its next call. The drain below frees what
	 * the collection queues. A breach that is latched (PHP's own memory limit
	 * refusing a callback is one) does not stop it, since the call has ended and
	 * the first breach stays the report whatever a finaliser does; one that is
	 * flagged against the clocks does, as does an exception pending (an exit among
	 * them) or one the call-end flush kept. The script's finalisers run only where the limits can still stop
	 * them, and nothing here may add to or replace what the call ends with. A
	 * collection runs no host code itself.
	 */
	if (sandbox->in_lua == 1 && EG(exception) == NULL && flush_failure == NULL &&
		!luaext_finalizers_would_defer(sandbox) && !luaext_timers_interrupt_flagged(sandbox) &&
		luaext_alloc_host_under_pressure(sandbox, LUAEXT_HOST_PRESSURE_RETURN) &&
		!luaext_timers_final_check(sandbox) && lua_gc(L, LUA_GCISRUNNING) == 1) {
		/* Set first, so no path below can leave the next call to collect again at once. */
		luaext_alloc_host_pressure_collected(sandbox, LUAEXT_HOST_PRESSURE_RETURN);
		luaext_exec_collect_protected(L);
		host_collected = true;
	}

	/*
	 * A breach the unwind swallowed: a finaliser or a swept coroutine's <close>
	 * handler can raise a fatal that no status reports, so the call returns
	 * LUA_OK. The latch still knows. It outranks the interrupt, being the first
	 * breach.
	 */
	latched = status == LUA_OK && luaext_fatal_throw_latched(sandbox, L, LUA_OK);

	/*
	 * An exit the sweep left pending (a flush's write() called exit(), or the
	 * fiber running it was destroyed) ends the request, and nothing may throw
	 * over it. A graceful exit is REPLACED by a new exception, and an unwind exit
	 * is released when a destructor's exception is chained onto it (see the drain
	 * below); zend_throw_exception alone keeps an unwind exit, but nothing here
	 * relies on that. The interrupt check and the conversion are skipped the same
	 * way a latched breach skips them.
	 */
	latched =
		latched || (status == LUA_OK && EG(exception) != NULL &&
					(zend_is_unwind_exit(EG(exception)) || zend_is_graceful_exit(EG(exception))));
	interrupted = !latched && status == LUA_OK && luaext_timers_throw_if_interrupted(sandbox);

	converted = false;

	/*
	 * Nothing is converted once a fatal was delivered: the call failed, and a
	 * result that cannot cross the boundary would otherwise throw ConversionError
	 * over the latched breach -- letting the script choose the class the host
	 * sees, and making the host walk its result for nothing.
	 */
	if (!latched && !interrupted && status == LUA_OK && flush_failure == NULL) {
		/*
		 * Conversion happens INSIDE the window, while the clocks keep running and
		 * the watchdog stays armed, so the host's time walking a large result is
		 * billed to the call. The strided interrupt check in the converter polls
		 * a flag that leave_lua clears, so it can fire only inside the window.
		 *
		 * The collector is parked first (idempotent) because the window is still
		 * armed, and a finaliser must not run script code in the middle of a
		 * conversion -- the allocations the walk makes would otherwise reach
		 * luaC_checkGC.
		 */
		luaext_timers_gc_park(sandbox);

		converted = luaext_convert_stack_to_array(sandbox, L, handler + 1, lua_gettop(L) - handler,
												  return_value);

		/*
		 * A conversion the strided check aborted, or one that finished just as the
		 * budget ran out, is a breach: the host sees the limit error, with any
		 * ConversionError left as its previous exception, and nothing half built.
		 *
		 * The exception is a refusal for memory only when the converter itself
		 * threw MemoryLimitError, which the strided abort never does (it throws
		 * ConversionError). That refusal is the first breach detected, so it is the
		 * report: the interrupt check would otherwise throw the CPU error over it
		 * and chain it as previous, naming the breach that came second.
		 */
		if (!(!converted && EG(exception) != NULL &&
			  instanceof_function(EG(exception)->ce, luaext_ce_memory_limit_error)) &&
			luaext_timers_throw_if_interrupted(sandbox)) {
			if (converted) {
				zval_ptr_dtor(return_value);
				ZVAL_UNDEF(return_value);
			}
			converted = false;
			interrupted = true;
		}
	}

	luaext_timers_leave_lua(sandbox, &frame);

	if (latched || interrupted) {
		lua_settop(L, base);
		converted = false;
	} else if (status != LUA_OK) {
		/*
		 * Classification stays in the error subsystem. It is the only place
		 * that knows a fatal error must not surface as a class the host would
		 * read as catchable, and duplicating that judgement here is how a limit
		 * breach eventually becomes a RuntimeError somebody swallows.
		 */
		luaext_error_throw_from_lua(sandbox, L, status);
		lua_settop(L, base);
		converted = false;
	} else {
		lua_settop(L, base);
	}

	/*
	 * What the call-end flush failed with (luaext_vfs_sweep), set aside so that the
	 * breach, the interrupt and the script's own error above were settled as they
	 * would be without it, and a result is not converted for a call that failed.
	 *   - Nothing else ended the call: the host receives that very exception.
	 *   - Anything else did (a script's error, a latched breach, an interrupt, an
	 *     exception a callback left): that stays on top, as at every outermost
	 *     return, and the flush's exception is chained beneath it, reachable with
	 *     getPrevious() and released with it. When the two share a previous exception
	 *     it cannot be chained and is queued, released once at the drain below; when it
	 *     holds the call's own on its chain it is the one thrown.
	 *   - An exit: it replaces everything, and the flush's exception is queued.
	 * Both are decided by luaext_exception_meet(); no destructor runs on the way.
	 */
	if (flush_failure != NULL) {
		converted = false;

		if (EG(exception) == NULL) {
			EG(exception) = flush_failure;
			EG(opline_before_exception) = flush_failure_opline;
		} else {
			/* Nothing is pending while the two meet; what the call ended with stays on top. */
			zend_object *top = EG(exception);
			const zend_op *top_opline = EG(opline_before_exception);

			EG(exception) = NULL;
			luaext_exception_meet(sandbox, &top, flush_failure,
								  LUAEXT_MEET_TOP_STAYS_UNLESS_CHAINED);
			EG(exception) = top;
			EG(opline_before_exception) = top == flush_failure ? flush_failure_opline : top_opline;
		}
	}

	luaext_fatal_scope_leave(sandbox, &latch_scope);

	/*
	 * The latch's end of life, mirroring luaext_timers_leave_lua() clearing the
	 * interrupt flag: whatever C code converted a failed status to an exception
	 * without delivering the latch, it does not survive the outermost call.
	 */
	if (sandbox->in_lua == 0) {
		luaext_fatal_clear(sandbox);
	}

	/*
	 * The routine drain point, and it comes after the LAST use of L rather than
	 * before, which is the part that matters: a __destruct released here is
	 * arbitrary host code, and with in_lua already back to zero nothing stops
	 * it calling close() -- which lua_close()es the very state the three
	 * branches above were still settling. See luaext_defer.h for why the drain
	 * belongs at an outermost return at all.
	 *
	 * Draining on every outermost return, not only at close, keeps the queue
	 * from growing across a long-lived sandbox's many calls.
	 *
	 * Not while an exit is pending (unwind or graceful): a throwing __destruct
	 * run now would set the exit aside, chain it as the new exception's previous
	 * and so release it, replacing the exit with the destructor's exception and
	 * letting host code run after exit(). The queue is left intact; the next
	 * outermost call drains it, or luaext_defer_final_drain() does at close or
	 * request end, where every item is still released exactly once and its
	 * charge discharged. Any other exception the call ended with is held aside by
	 * the drain itself (see luaext_defer_drain), so a destructor's exception is
	 * chained beneath it. The one exception is a call open elsewhere on the thread
	 * (an enclosing sandbox's, or one suspended in a Fiber): what leaves this call
	 * reaches that script, so a fatal exception from a destructor is then placed
	 * above a catchable one (luaext_exception_meet).
	 */
	if (sandbox->in_lua == 0 &&
		!(EG(exception) != NULL &&
		  (zend_is_unwind_exit(EG(exception)) || zend_is_graceful_exit(EG(exception))))) {
		luaext_defer_drain(sandbox);
	} else if (sandbox->in_lua > 0 && sandbox->deferred.count != 0 && !latched && !interrupted &&
			   luaext_nested_drain_allowed(sandbox, L)) {
		/*
		 * A nested call returning into the host callback that made it, with the
		 * callback still running. The objects the script dropped meanwhile are released
		 * here, because a callback that calls back into Lua many times (array_map, a
		 * sort with a Lua comparator, an event loop) never reaches the window at its
		 * own return, and what waits would hold the whole budget. What the callback and
		 * the frames above it hold is their own reference (luaext_phpcall_invoke_target),
		 * not the queue's. A destructor's exception is thrown by this call, whose result
		 * is then not one; an exception the call itself ended with stays on top, unless a
		 * destructor's is fatal and it is not (the script catches only what is on top).
		 */
		bool call_failed = EG(exception) != NULL;

		luaext_defer_drain_nested(sandbox);

		if (!call_failed && EG(exception) != NULL && converted) {
			luaext_host_zval_release(sandbox, return_value);
			ZVAL_UNDEF(return_value);
			converted = false;
		}
	}

	if (host_collected) {
		luaext_alloc_host_pressure_collected(sandbox, LUAEXT_HOST_PRESSURE_RETURN);
	}

	return converted;
}

/* -------------------------------------------------------------------------
 * Dotted paths
 *
 * "a.b.c" names c inside b inside a inside the globals table. Traversal is raw
 * for the reason given at the top of this file: a host reading a global must
 * not be a way to run script code at a moment nothing is bounding it.
 *
 * Neither of the two entry points below carries the luaext_timers_enter_lua
 * bracket, and that is a decision rather than an omission. Both run inside a
 * lua_pcall trampoline, so they do execute interpreter code -- but every lookup
 * is raw, no metamethod can run, and the work is bounded by the length of the
 * path. They also run with finalisers deferred, so no finaliser can run either:
 * outside a window the collector is parked, and inside one each opens a nested
 * fatal scope, which luaext_finalizers_deferred treats as a reason to wait
 * however the host got there (a callback, a FileSystem or resolver call, or a
 * destructor the engine ran of its own accord). Arming them would put a lock
 * acquisition and
 * a clock read on every getGlobal() and setGlobal() to bound something that
 * cannot run away. The rawness and the deferred finalisers are what make that
 * safe: if a future change ever lets a metamethod run here, the bracket has to
 * come back with it.
 * ---------------------------------------------------------------------- */

typedef struct {
	const char *path;
	size_t len;
} luaext_exec_path;

/*
 * Reject a path that names nothing: "", "a.", ".a", "a..b".
 *
 * Checked before the interpreter is entered, because it is a mistake in the
 * calling PHP rather than anything the script did -- and because the walk below
 * would otherwise have to decide what an empty key means.
 *
 * Reported against argument 1, which is where the path sits in every method
 * that takes one.
 */
static bool luaext_exec_path_valid(const char *path, size_t path_len)
{
	size_t start = 0;
	size_t index;

	if (path_len == 0) {
		zend_argument_value_error(1, "must name a Lua global, optionally with dotted components");
		return false;
	}

	for (index = 0; index <= path_len; index++) {
		if (index == path_len || path[index] == '.') {
			if (index == start) {
				zend_argument_value_error(1, "must not contain an empty path component");
				return false;
			}

			start = index + 1;
		}
	}

	return true;
}

/*
 * An intermediate that exists but is not a table.
 *
 * Distinct from a missing one: `a.b.c` where a.b is nil describes a value that
 * is simply not there, while a.b being a number describes a path that cannot
 * mean anything. Answering the second with null would report absence where the
 * real answer is that the caller is asking the wrong question.
 */
ZEND_COLD ZEND_NORETURN static void
luaext_exec_path_refuse(lua_State *L, const luaext_exec_path *request, size_t prefix_len)
{
	luaext_error_raise(L, LUAEXT_ERR_RUNTIME, false,
					   "Cannot resolve the Lua path \"%.*s\": \"%.*s\" is a %s, which cannot be "
					   "indexed",
					   luaext_exec_shown(request->len), request->path,
					   luaext_exec_shown(prefix_len), request->path, luaL_typename(L, -1));
}

/* Argument 1 is the path descriptor; the value it names is the single result. */
static int luaext_exec_path_reader(lua_State *L)
{
	const luaext_exec_path *request;
	size_t cursor = 0;

	LUAEXT_INTERNAL_ONLY(L, 1);
	request = (const luaext_exec_path *)lua_touserdata(L, 1);
	lua_settop(L, 0);
	luaext_sandbox_push_globals(L);

	for (;;) {
		const char *component = request->path + cursor;
		const char *dot = (const char *)memchr(component, '.', request->len - cursor);
		size_t component_len = dot != NULL ? (size_t)(dot - component) : request->len - cursor;

		/*
		 * Nothing below a missing table exists either, so the walk stops with
		 * nil rather than asking the interpreter to index it. That is what makes
		 * getGlobal("a.b.c") null for an unset `a` instead of an error.
		 */
		if (lua_isnil(L, -1)) {
			break;
		}

		if (!lua_istable(L, -1)) {
			luaext_exec_path_refuse(L, request, cursor > 0 ? cursor - 1 : 0);
		}

		lua_pushlstring(L, component, component_len);
		lua_rawget(L, -2);
		lua_remove(L, -2);

		if (dot == NULL) {
			break;
		}

		cursor += component_len + 1;
	}

	return 1;
}

bool luaext_exec_push_path(luaext_sandbox *sandbox, const char *path, size_t path_len)
{
	luaext_exec_path request;
	lua_State *L;
	int top;
	int handler;
	int status;
	luaext_fatal_scope latch_scope;

	if (!luaext_exec_ready(sandbox) || !luaext_exec_path_valid(path, path_len)) {
		return false;
	}

	L = luaext_exec_state(sandbox);
	top = lua_gettop(L);

	if (!lua_checkstack(L, 8)) {
		zend_throw_exception(luaext_ce_runtime_error,
							 "Cannot read a Lua global: the interpreter stack cannot grow", 0);
		return false;
	}

	request.path = path;
	request.len = path_len;

	lua_pushcfunction(L, luaext_error_traceback_handler);
	handler = lua_gettop(L);

	lua_pushcfunction(L, luaext_exec_path_reader);
	lua_pushlightuserdata(L, &request);

	luaext_fatal_scope_enter(sandbox, &latch_scope);
	{
		const void *armed = luaext_internal_arm(sandbox, &request);
		status = luaext_pcall_host(sandbox, L, 1, 1, handler);
		luaext_internal_disarm(sandbox, armed);
	}

	if (status != LUA_OK) {
		luaext_error_throw_from_lua(sandbox, L, status);
		luaext_fatal_scope_leave(sandbox, &latch_scope);
		lua_settop(L, top);
		return false;
	}

	luaext_fatal_scope_leave(sandbox, &latch_scope);

	lua_remove(L, handler);

	return true;
}

/* Argument 1 is the path descriptor, argument 2 the value to store. */
static int luaext_exec_path_writer(lua_State *L)
{
	const luaext_exec_path *request;
	size_t cursor = 0;

	LUAEXT_INTERNAL_ONLY(L, 1);
	request = (const luaext_exec_path *)lua_touserdata(L, 1);
	lua_settop(L, 2);
	luaext_sandbox_push_globals(L);

	for (;;) {
		const char *component = request->path + cursor;
		const char *dot = (const char *)memchr(component, '.', request->len - cursor);
		size_t component_len = dot != NULL ? (size_t)(dot - component) : request->len - cursor;

		if (dot == NULL) {
			lua_pushlstring(L, component, component_len);
			lua_pushvalue(L, 2);

			/*
			 * Raw, so a table carrying __newindex cannot intercept a host
			 * assignment -- and so that storing nil deletes the key, which is
			 * the only way to express "unset" from PHP.
			 */
			lua_rawset(L, -3);
			break;
		}

		lua_pushlstring(L, component, component_len);
		lua_rawget(L, -2);

		if (lua_isnil(L, -1)) {
			/* Intermediates are created rather than refused: setGlobal("a.b", 1)
			 * on a fresh sandbox is a reasonable thing for a host to write. */
			lua_pop(L, 1);
			lua_createtable(L, 0, 1);
			lua_pushlstring(L, component, component_len);
			lua_pushvalue(L, -2);
			lua_rawset(L, -4);
		} else if (!lua_istable(L, -1)) {
			/* `cursor` still points at the start of this component, so the
			 * prefix that names the offending value runs through the end of it
			 * -- not up to it, the way it does on the read side. */
			luaext_exec_path_refuse(L, request, cursor + component_len);
		}

		lua_remove(L, -2);
		cursor += component_len + 1;
	}

	return 0;
}

bool luaext_exec_assign_path(luaext_sandbox *sandbox, const char *path, size_t path_len)
{
	luaext_exec_path request;
	lua_State *L;
	int value_index;
	int base;
	int handler;
	int status;
	luaext_fatal_scope latch_scope;

	if (!luaext_exec_ready(sandbox)) {
		return false;
	}

	L = luaext_exec_state(sandbox);
	value_index = lua_gettop(L);
	base = value_index - 1;

	/* Popped on every path, including this one: the caller pushed a value and
	 * is entitled to a balanced stack whatever the answer turns out to be. */
	if (!luaext_exec_path_valid(path, path_len)) {
		lua_settop(L, base);
		return false;
	}

	if (!lua_checkstack(L, 8)) {
		lua_settop(L, base);
		zend_throw_exception(luaext_ce_runtime_error,
							 "Cannot write a Lua global: the interpreter stack cannot grow", 0);
		return false;
	}

	request.path = path;
	request.len = path_len;

	lua_pushcfunction(L, luaext_error_traceback_handler);
	handler = lua_gettop(L);

	lua_pushcfunction(L, luaext_exec_path_writer);
	lua_pushlightuserdata(L, &request);
	lua_pushvalue(L, value_index);

	luaext_fatal_scope_enter(sandbox, &latch_scope);
	{
		const void *armed = luaext_internal_arm(sandbox, &request);
		status = luaext_pcall_host(sandbox, L, 2, 0, handler);
		luaext_internal_disarm(sandbox, armed);
	}

	if (status != LUA_OK) {
		luaext_error_throw_from_lua(sandbox, L, status);
		luaext_fatal_scope_leave(sandbox, &latch_scope);
		lua_settop(L, base);
		return false;
	}

	luaext_fatal_scope_leave(sandbox, &latch_scope);

	lua_settop(L, base);

	return true;
}

/* -------------------------------------------------------------------------
 * Function handles
 * ---------------------------------------------------------------------- */

void luaext_exec_make_function(luaext_sandbox *sandbox, zval *sandbox_zv, zval *return_value)
{
	luaext_function_obj *function;
	lua_State *L;
	int ref;

	if (!luaext_exec_ready(sandbox)) {
		return;
	}

	L = luaext_exec_state(sandbox);

	if (!lua_isfunction(L, -1)) {
		zend_throw_exception_ex(luaext_ce_conversion_error, 0,
								"Cannot build a LuaFunction from a %s", luaL_typename(L, -1));
		lua_pop(L, 1);
		return;
	}

	/*
	 * The slot is taken before the PHP object exists. Reserving it runs an
	 * allocation inside the interpreter, and doing that while holding a
	 * half-built zend_object would leave the object owning a slot it never
	 * learned the number of.
	 */
	ref = luaext_convert_ref_create(sandbox, L, -1);
	lua_pop(L, 1);

	/* Slots are numbered from one; zero belongs to the freelist's own owner. */
	if (ref <= 0) {
		return;
	}

	object_init_ex(return_value, luaext_ce_lua_function);

	function = Z_LUAEXT_FUNCTION_P(return_value);
	function->ref = ref;

	/*
	 * The handle keeps its sandbox alive: the slot it names lives in that
	 * sandbox's registry, and the freelist it is returned to lives in the
	 * sandbox struct, so the handle must not be able to outlive either.
	 */
	ZVAL_COPY(&function->sandbox_zv, sandbox_zv);
}
