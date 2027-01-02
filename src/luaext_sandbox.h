/*
 * luaext — the Sandbox object.
 *
 * Only the handful of entry points the module needs; everything else about a
 * sandbox is private to luaext_sandbox.c. The data layout itself lives in
 * luaext_types.h.
 */

#ifndef LUAEXT_SANDBOX_H
#define LUAEXT_SANDBOX_H

#include "luaext_types.h"

/*
 * Install the Sandbox object handlers. Called from MINIT once
 * luaext_ce_sandbox exists.
 */
void luaext_sandbox_startup(void);

/*
 * Wraps every method of Sandbox and LuaFunction so that one entered while a call
 * into Lua is running is counted for its whole duration (host_entry_depth).
 * Structural on purpose: the engine runs destructors of its own accord wherever a
 * refcount drops, so host code can re-enter at places no bracket names, and a
 * finaliser of the outer script that ran in such an entry would latch its fatal
 * where the host can catch it. Call after both classes are registered. Returns
 * FAILURE if a method's handler could not be recorded, which fails startup.
 */
zend_result luaext_entry_gate_install(void);
void luaext_entry_gate_shutdown(void);

#ifdef LUAEXT_DEBUG
extern const zend_function_entry luaext_debug_functions[];
#endif

/*
 * Release the interpreter and drop the sandbox from the per-thread live list.
 * Idempotent, and safe on a sandbox whose construction failed part way.
 * Called by close(), by the object destructor and by the RSHUTDOWN sweep.
 */
void luaext_sandbox_close(luaext_sandbox *sandbox);

/*
 * The close of a sandbox whose constructor failed: the exception the constructor threw is
 * pending and stays what the host receives, so what the close throws is chained beneath it
 * by the plain rules of the last drain, not above it.
 */
void luaext_sandbox_close_keeping_pending(luaext_sandbox *sandbox);

/*
 * Whether a call into Lua is open in any sandbox of this thread: `sandbox` (which may
 * already have left the live list because it is being closed) or any on the list. A call
 * suspended in a Fiber counts, as it stays open. Where an exception goes while one is
 * open is decided by what a script's pcall may catch, not by plain PHP's order.
 */
bool luaext_sandbox_any_call_open(const luaext_sandbox *sandbox);

/*
 * The guard every method that touches the interpreter starts with: refuse a
 * closed sandbox, and refuse one belonging to another thread.
 *
 * Thread first, deliberately. A foreign thread must not be told anything about
 * a state it may not read, not even whether it is still open, and `closed` is
 * written without synchronisation by the owning thread.
 *
 * Returns false with the matching exception thrown. Shared with the LuaFunction
 * handle, which reaches the same interpreter through the sandbox it references
 * and so needs exactly the same two answers.
 *
 * It also refuses, with a ConfigurationError, an entry from a Fiber other than
 * the one that made the innermost open call (see luaext_sandbox.lua_fiber).
 * Use luaext_sandbox_check_reachable() for a method that reads only host-side
 * fields and so may run from any Fiber.
 */
bool luaext_sandbox_check_usable(const luaext_sandbox *sandbox);

/* The thread and open guards of luaext_sandbox_check_usable(), without the
 * Fiber rule. For methods that read host-side fields, or only a balanced,
 * non-allocating, PHP-free view of the state (stats()). */
bool luaext_sandbox_check_reachable(const luaext_sandbox *sandbox);

/* The guards of luaext_sandbox_check_usable() for the constructor's own registration
 * code, which runs while the sandbox is still being constructed: the same checks, but a
 * sandbox in the middle of its construction passes. Nothing from outside can reach such
 * code, because every public entry refuses until construction is complete. */
bool luaext_sandbox_check_building(const luaext_sandbox *sandbox);

/*
 * The registration namespace. Every register* call — registerLibrary(),
 * registerObject(), registerClass() — claims its global name for the
 * sandbox's lifetime, and a later registration wanting a claimed name is
 * refused with a ConfigurationError rather than silently overwriting it.
 * setGlobal() is the deliberate free-form write and never consults this.
 *
 * Two halves so a claim lands only on SUCCESS: check availability early
 * (throws and returns false on conflict), claim once the registration has
 * actually taken effect — a refused registration must burn nothing.
 */
bool luaext_sandbox_global_available(luaext_sandbox *sandbox, const char *name, size_t name_len);
void luaext_sandbox_global_claim(luaext_sandbox *sandbox, const char *name, size_t name_len);

/* Release a claim, or throw ("nothing is registered") and return false. */
bool luaext_sandbox_global_release(luaext_sandbox *sandbox, const char *name, size_t name_len);

#endif /* LUAEXT_SANDBOX_H */
