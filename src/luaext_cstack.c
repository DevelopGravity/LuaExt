/*
 * luaext — how much C stack the thread or Fiber has left.
 *
 * The declaration of the Lua-facing hook is in
 * third_party/lua-5.5.1/src/luaext_lua_hooks.h; this is its only definition.
 */

#include "luaext_cstack.h"

#include "php_luaext.h"

#include <Zend/zend_call_stack.h>

#include <lua.h>

#include <stdint.h>

/*
 * How much stack must be left above PHP's limit for the interpreter to start one
 * more level of C recursion, in bytes.
 *
 * Lua asks at each crossing from C back into Lua (a call, a resume, a level of
 * the parser) and the two conversion walks ask at every level; nothing else
 * does. So the margin has to hold the deepest chain that can run below one
 * question without reaching the next, and still leave PHP its own room above the
 * limit. PHP keeps a further zend.reserved_stack_size (32 KiB at least) below
 * its limit for what it calls without asking; none of that is counted here.
 *
 * The chains, measured as the distance between the frame of one question and the
 * deepest frame before the next (every function of the extension and of the
 * interpreter instrumented, arm64, optimised release build):
 *   - a pattern match 200 levels deep (lstrlib.c's own count, which nothing else
 *     ends): 22.7 KiB, of which the 200 frames of 'match' are 112 bytes each;
 *   - os.getenv, which holds 16 KiB of buffer: 17.6 KiB;
 *   - the message handler of an overflow, which is held to 4 counted calls while
 *     the stack is low (lstate.c), each at most a string.gsub frame (1.7 KiB)
 *     with its callback's: 8 KiB, and a pattern match at the bottom of it,
 *     the worst the scenarios of tests/02-limits could build: 26 KiB;
 *   - a host callback that fails: 10 KiB (luaext_error_raise_from_exception holds
 *     8 KiB);
 *   - luaL_Buffer users, string.format, os.date: below 3 KiB with the C library
 *     below them;
 *   - the parser, the conversion walks and 'table.sort' ask at every level of
 *     their own recursion, so one level's frames and what that level calls.
 * The largest is the 26 KiB; the margin is about twice that. It is not larger
 * because a Fiber of 128 KiB leaves 64 KiB above PHP's limit when the sandbox
 * starts, and the margin comes out of that.
 *
 * Frames grow where the compiler does not optimise (the same chains came to
 * 43 KiB at -O0 with the debug checks) and under a sanitizer (redzones round
 * every local, several times over), so the margin grows with them rather than
 * assuming the release build: what a build costs is the Fiber size it needs
 * (docs/platform-support.md), never a crash.
 */
#ifndef __has_feature
#define __has_feature(feature) 0 /* GCC */
#endif

#if defined(__SANITIZE_ADDRESS__) || defined(__SANITIZE_THREAD__) ||                               \
	__has_feature(address_sanitizer) || __has_feature(thread_sanitizer) ||                         \
	__has_feature(memory_sanitizer)
#define LUAEXT_C_STACK_MARGIN_FACTOR 3
#elif !defined(__OPTIMIZE__)
#define LUAEXT_C_STACK_MARGIN_FACTOR 2
#else
#define LUAEXT_C_STACK_MARGIN_FACTOR 1
#endif

#define LUAEXT_C_STACK_MARGIN ((size_t)(48 * 1024 * LUAEXT_C_STACK_MARGIN_FACTOR))

bool luaext_c_stack_is_low(void)
{
#ifdef ZEND_CHECK_STACK_LIMIT
	/* NULL when PHP keeps no limit; position <= NULL is never true. */
	uintptr_t limit = (uintptr_t)EG(stack_limit);

	if (limit == 0) {
		return false;
	}

	if (UINTPTR_MAX - limit < LUAEXT_C_STACK_MARGIN) {
		return true;
	}

	return zend_call_stack_overflowed((void *)(limit + LUAEXT_C_STACK_MARGIN));
#else
	return false;
#endif
}

/*
 * The hook the interpreter calls (declared in luaext_lua_hooks.h). The state is
 * not needed: the stack belongs to the thread, not to the state.
 */
int luaext_c_stack_low(struct lua_State *L)
{
	(void)L;

	return luaext_c_stack_is_low() ? 1 : 0;
}
