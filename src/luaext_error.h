/*
 * luaext — errors across the PHP/Lua boundary.
 *
 * The load-bearing distinction is fatal vs catchable. A script may catch its
 * own mistakes with pcall; it must never be able to catch a limit breach or a
 * host failure, or every guarantee this sandbox makes becomes advisory.
 *
 * That is enforced by representing errors as a full userdata with a private,
 * __metatable-protected metatable. Lua code cannot construct userdata, so a
 * fatal error cannot be forged, and it cannot be stripped of its marker to
 * look catchable.
 */

#ifndef LUAEXT_ERROR_H
#define LUAEXT_ERROR_H

#include "luaext_types.h"

/* -------------------------------------------------------------------------
 * Raising is a longjmp
 *
 * lua_error() unwinds the C stack without running any cleanup, so a frame that
 * still owns a zval, a zend_string or any other resource whose release is not
 * itself on the Lua stack must not raise. Bracket such a region with these:
 * debug builds then assert, at the raise site, that nothing is being leaked.
 *
 * Release builds compile both to nothing.
 * ---------------------------------------------------------------------- */

#ifdef LUAEXT_DEBUG
#define LUAEXT_NO_RAISE_BEGIN(L)                                                                   \
	do {                                                                                           \
		luaext_sandbox *luaext_no_raise_sandbox_ = LUAEXT_SB(L);                                   \
		if (luaext_no_raise_sandbox_ != NULL) {                                                    \
			luaext_no_raise_sandbox_->no_raise_depth++;                                            \
		}                                                                                          \
	} while (0)

#define LUAEXT_NO_RAISE_END(L)                                                                     \
	do {                                                                                           \
		luaext_sandbox *luaext_no_raise_sandbox_ = LUAEXT_SB(L);                                   \
		if (luaext_no_raise_sandbox_ != NULL) {                                                    \
			LUAEXT_ASSERT(luaext_no_raise_sandbox_->no_raise_depth > 0);                           \
			luaext_no_raise_sandbox_->no_raise_depth--;                                            \
		}                                                                                          \
	} while (0)
#else
#define LUAEXT_NO_RAISE_BEGIN(L) ((void)(L))
#define LUAEXT_NO_RAISE_END(L) ((void)(L))
#endif

/*
 * Whether an interrupt is pending, without raising one.
 *
 * For code that holds PHP state and therefore must not longjmp -- the Lua -> PHP
 * conversion loops. Defined in luaext_interrupt.c beside luaext_raise_interrupt.
 */
bool luaext_interrupt_pending(lua_State *L);

/*
 * There is deliberately no luaext_error_throw() counterpart to the raise
 * functions below. Host-side failures call zend_throw_exception_ex() directly,
 * and a wrapper would elide exactly one literal argument (the zero code) while
 * having to restate ZEND_ATTRIBUTE_FORMAT(printf, 3, 4) to keep the format
 * checking the Zend function already provides. Where a subsystem genuinely
 * shares more than that -- rendering a conversion path into the message, say --
 * it has its own helper (luaext_convert_to_fail), which is the right size for
 * the duplication that actually exists.
 */

/* Install the error metatable in the registry. Called once per lua_State. */
void luaext_error_init(luaext_sandbox *sandbox);

/*
 * Whether the metatable is installed, i.e. whether an error raised now would be
 * a real unforgeable userdata rather than the plain-string fallback.
 *
 * That fallback is CATCHABLE, so a sandbox that skipped luaext_error_init()
 * silently loses the guarantee that a script cannot pcall its way past its own
 * limits. Construction asserts on this rather than letting it pass unnoticed.
 */
bool luaext_error_is_ready(const luaext_sandbox *sandbox);

/*
 * The __gc of an error value, exposed for luaext_finalizer_is_host_only() to
 * compare by address. Never call it: the collector does, and a script under
 * debugMutate can by hand with any value, which it proves its own before use.
 */
int luaext_error_gc(lua_State *L);

/*
 * Push a luaext_error_ud describing `kind` and raise it with lua_error().
 * Does not return.
 *
 * `fatal` decides whether the sandbox's own pcall/xpcall/coroutine.resume are
 * permitted to catch it. Limits, host failures and conversion faults are
 * always fatal.
 */
ZEND_COLD ZEND_NORETURN void luaext_error_raise(lua_State *L, luaext_err_kind kind, bool fatal,
												const char *format, ...)
	ZEND_ATTRIBUTE_FORMAT(printf, 4, 5);

/*
 * Wrap a pending PHP exception as a Lua error and raise it. Does not return.
 *
 * A RuntimeError (or subclass) becomes catchable; anything else becomes fatal.
 * Either way the original exception object is retained on the error userdata,
 * so if it reaches PHP uncaught it is rethrown unchanged rather than degraded
 * to its message text.
 *
 * Clears EG(exception): from here the error travels as a Lua value.
 */
ZEND_COLD ZEND_NORETURN void luaext_error_raise_from_exception(lua_State *L);

/*
 * Whether the value at `index` is one of our error userdata, and if so whether
 * it is fatal. Never allocates and never raises, so it is safe to call from an
 * error handler. Decided by the box and its payload on the sandbox's ledger, which a
 * script cannot write, and not by the metatable, which a debugMutate script can remove
 * or replace at any moment.
 */
bool luaext_error_is_ours(lua_State *L, int index);
bool luaext_error_is_fatal(lua_State *L, int index);

/*
 * Release what the error userdata at `index` owns, ahead of its finaliser.
 *
 * For the moment its metatable stops being ours: a userdata is finalised
 * through whatever metatable it wears at COLLECTION time, so a debugMutate
 * script detaching the error metatable would otherwise strand the persistent
 * message and the retained host exception with no finaliser left to hand them
 * back. A no-op unless the value passes luaext_error_is_ours().
 */
void luaext_error_strip(luaext_sandbox *sandbox, lua_State *L, int index);

/*
 * Turn the Lua error value at the top of the stack into a thrown PHP
 * exception, then pop it.
 *
 * `status` is the lua_pcall/lua_resume result, used to classify errors Lua
 * raised itself (LUA_ERRSYNTAX, LUA_ERRMEM, LUA_ERRERR). A retained PHP
 * exception is rethrown as-is with the Lua traceback attached; anything else
 * is mapped to the matching class from the exception hierarchy.
 */
void luaext_error_throw_from_lua(luaext_sandbox *sandbox, lua_State *L, int status);

/*
 * The failure of one of the extension's own protected calls, classed by its status
 * (those calls are made on the host's behalf, mostly to allocate, and the allocator is
 * not the only thing that can refuse them: too little C stack does too). Returns false
 * and throws nothing for LUA_ERRMEM, which the caller words in its own way; anything
 * else is thrown and true is returned: a breach latched on the sandbox keeps its class,
 * and the rest is a catchable RuntimeError that carries Lua's message after `what`
 * ("Cannot preload "x""). The error value on top of the stack is popped when it was
 * handled. Call it inside a luaext_fatal_scope of the failed call: a latch it finds is
 * delivered and cleared, and must be this operation's, not an outer call's.
 */
bool luaext_error_throw_unless_memory(luaext_sandbox *sandbox, lua_State *L, int status,
									  const char *what);

/*
 * The fatal latch: the first fatal breach of a call, recorded when it is raised
 * so that Lua's own unwind replacing or dropping the error value cannot make a
 * breach look like anything else. See luaext_fatal_latch.
 *
 * luaext_fatal_pending() allocates nothing and raises nothing, so it is safe
 * wherever a boundary must decide whether a failure is fatal. It is declared in
 * the vendored hook header, which this file sees through luaext_types.h, because
 * the collector asks it too.
 */

/*
 * Throw the latched breach to the host as its original class (the retained
 * exception object itself, when a callback threw one) and clear the latch.
 * Returns false when nothing is latched. Does not pop the stack: the caller
 * owns whatever value is in flight. `status` classifies only a latched memory
 * breach and is otherwise unused.
 */
bool luaext_fatal_throw_latched(luaext_sandbox *sandbox, lua_State *L, int status);

/*
 * Raise a fatal of the latched kind from a boundary that must not carry on.
 * Precondition: luaext_fatal_pending(L). Does not return.
 *
 * For a Lua call that came back normally while the call it belongs to carries a
 * latched breach, because a <close> handler ended the unwind that was delivering
 * it (by yielding, or by closing the coroutine). The latch is the truth and the
 * first one stays the one the host sees, retained exception included: a fresh
 * fatal raised here finds the latch taken and leaves it alone. Takes and returns
 * no ownership; the caller drops whatever values it was about to hand on first.
 */
ZEND_COLD ZEND_NORETURN void luaext_fatal_reraise(lua_State *L);

/* Release the latch's message and any retained exception, and reset it. */
void luaext_fatal_clear(luaext_sandbox *sandbox);

/*
 * A latch scope: the fatal latch belongs to ONE protected call. A nested entry
 * (in_lua > 0 on the way in) is reached through a host callback while an outer
 * call may already carry a latched breach, for example from a <close> handler
 * that calls the host. The outer breach is not the inner call's: delivering it
 * there would let the host's own catch consume it and the outer script carry
 * on. Enter moves the outer latch aside, leave drops whatever the inner call
 * left and restores it. Both are no-ops for an outermost entry.
 */
typedef struct {
	bool nested;
	luaext_fatal_latch outer;
} luaext_fatal_scope;

void luaext_fatal_scope_enter(luaext_sandbox *sandbox, luaext_fatal_scope *scope);
void luaext_fatal_scope_leave(luaext_sandbox *sandbox, luaext_fatal_scope *scope);

/*
 * lua_pcall for a host-side helper that turns a refusal into a PHP exception of
 * its own, or swallows it, instead of letting the script's unwind carry it. The
 * memory hook latches every refused allocation while a call is running, and a
 * refusal the host recovers from is not the script's breach: this drops a
 * latch the call itself raised, so the surrounding script call is not failed
 * for it. A latch that was already set, or any other kind of failure, stays.
 */
int luaext_pcall_internal(luaext_sandbox *sandbox, lua_State *L, int argument_count,
						  int result_count);

/*
 * lua_pcall for a host-side helper whose Lua half may raise on purpose (a
 * refusal that becomes a PHP exception). A no-raise bracket held by an outer
 * frame (a callback that re-entered the sandbox) is not at risk from a raise
 * that unwinds only as far as this call, so its depth is set aside exactly as
 * luaext_exec_pcall does, and restored.
 */
int luaext_pcall_host(luaext_sandbox *sandbox, lua_State *L, int argument_count, int result_count,
					  int handler_index);

/*
 * Give the exception currently in flight the chunk name and line a compile
 * failure knows but cannot carry: the chunk never ran, so there is no stack to
 * capture and getLuaLine()/getChunkName() would both answer null.
 *
 * Called immediately after luaext_error_throw_from_lua() on the load path,
 * which is the only caller that knows the chunk name. A no-op when nothing is
 * in flight, when the exception is not ours, or when a real traceback is
 * already attached.
 */
void luaext_error_attach_compile_context(const char *chunk_name);

/*
 * Where a thrown exception says the failure was: the display chunk name and the
 * line, taken from its innermost non-C frame. Both are cleared first, so a
 * caller reads NULL / 0 when there is no Lua context to report.
 *
 * `chunk_name` points into the exception's own trace and is valid only while
 * that exception is alive.
 */
void luaext_error_lua_position(zend_object *exception, const char **chunk_name, zend_long *line);

/*
 * The message handler to pass as lua_pcall's `msgh`. Attaches a structured
 * traceback to the error value while the erroring stack still exists.
 *
 * Runs with the memory limit temporarily lifted: reporting that a script ran
 * out of memory must not itself fail for want of memory.
 */
int luaext_error_traceback_handler(lua_State *L);

/*
 * Push the structured traceback captured by the handler as a PHP array
 * matching LuaThrowable::getLuaTrace(), or null when there is none.
 */
void luaext_error_trace_to_zval(lua_State *L, int index, zval *out);

/*
 * Settles a protected call that failed while this frame held a host exception it
 * had set aside (the callback window, luaext_phpcall.c): Lua's error is on top of
 * the stack and this frame owns one reference to `exception`, which is consumed.
 * Never returns. Lua's own error is the one that reaches the script and the host
 * (a breach is latched and delivered as its own class); the host exception is
 * released exactly once, never on top of what is pending, and is not chained
 * beneath the breach. With `fatal` it is latched instead, as for a failed push.
 * The order of the cases is documented where it is defined.
 */
ZEND_NORETURN void luaext_error_raise_after_failed_push(lua_State *L, luaext_sandbox *sandbox,
														zend_object *exception, bool fatal);

/*
 * Whether what is pending ends the call and must not be cleared: the exit sentinel
 * or a fatal exception (anything but a RuntimeError).
 */
bool luaext_error_pending_is_final(void);

/*
 * Clears what is pending and a script may catch, running its destructors as host
 * code and clearing what they leave behind, up to the bound used everywhere an
 * exception is dropped. A final exception (luaext_error_pending_is_final) is never
 * cleared, and is looked for again before every clear, since the destructor of the
 * one just cleared can leave one behind. Returns true when what is pending afterwards
 * is final; false with an exception still pending means the bound was reached.
 */
bool luaext_error_drain_pending(luaext_sandbox *sandbox);

#endif /* LUAEXT_ERROR_H */
