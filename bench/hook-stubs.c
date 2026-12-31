/*
 * luaext -- the host functions the patched interpreter calls, for programs that
 * link the vendored Lua without the extension: the interpreter benchmark
 * (tools/bench-vm.sh, bench/vm-bench.c) and the official Lua test suite
 * (tools/check-lua-suite.sh).
 *
 * In the extension they live in src/luaext_interrupt.c (luaext_raise_interrupt),
 * src/luaext_timers.c (luaext_hook_is_ours, luaext_finalizers_deferred,
 * luaext_host_finalizers_allowed), src/luaext_defer.c (luaext_gc_is_host_only),
 * src/luaext_error.c (luaext_string_limit, luaext_raise_string_too_long,
 * luaext_raise_withheld, luaext_note_memory_error, luaext_fatal_pending),
 * src/luaext_openlibs.c (luaext_withheld_capability), src/luaext_secret.c
 * (luaext_address_secret) and src/luaext_cstack.c (the three c_stack
 * functions). Here every raise path is dead code: the interrupt flag is never
 * raised and the hook is never ours, the string limit is 0 (no limit), the
 * capability lookup returns NULL, no fatal is ever latched, finalizers are never
 * deferred and the C stack is the process's own, so none of the raise functions
 * is ever reached.
 *
 * Deliberately NOT stubbed out of the patches with another #if: what is timed or
 * tested is the code that actually ships, including the branch that tests each
 * of these, rather than a version the compiler was told to ignore.
 *
 * The header is included so that a stub whose signature drifts from its
 * declaration stops compiling. Every extern added to luaext_lua_hooks.h needs a
 * stub here, or the programs above stop linking.
 */
#include "lauxlib.h"
#include "lua.h"

#include <stdint.h>

#include "luaext_lua_hooks.h"

#if LUAEXT_LUA_HOOKS
void luaext_raise_interrupt(lua_State *L)
{
	(void)luaL_error(L, "luaext: execution interrupted");
}

int luaext_hook_is_ours(lua_State *L)
{
	(void)L;
	return 0;
}

size_t luaext_string_limit(lua_State *L)
{
	(void)L;
	return 0; /* no limit */
}

void luaext_raise_string_too_long(lua_State *L, size_t len)
{
	(void)len;
	(void)luaL_error(L, "luaext: string too long");
}

const char *luaext_withheld_capability(lua_State *L, const char *name)
{
	(void)L;
	(void)name;
	return NULL;
}

void luaext_raise_withheld(lua_State *L, const char *name, const char *capability)
{
	(void)name;
	(void)capability;
	(void)luaL_error(L, "luaext: capability withheld");
}

void luaext_note_memory_error(lua_State *L)
{
	(void)L;
}

int luaext_fatal_pending(lua_State *L)
{
	(void)L;
	return 0;
}

int luaext_finalizers_deferred(lua_State *L)
{
	(void)L;
	return 0;
}

int luaext_gc_is_host_only(int (*finalizer)(lua_State *L))
{
	(void)finalizer;
	return 0;
}

int luaext_host_finalizers_allowed(lua_State *L)
{
	(void)L;
	return 0;
}

/* A fixed value: nothing here reads a key order that has to be hidden. */
luaext_address_secrets luaext_address_secret = {UINT64_C(0x9e3779b97f4a7c15),
												UINT64_C(0xbf58476d1ce4e5b9)};

/* The C stack is the process's own, and ample: only the count of nested C calls decides. */
int luaext_c_stack_low(lua_State *L)
{
	(void)L;
	return 0;
}

int luaext_c_stack_low_for_finalizer(lua_State *L)
{
	(void)L;
	return 0;
}

int luaext_c_stack_exhausted(lua_State *L)
{
	(void)L;
	return 0;
}
#endif
