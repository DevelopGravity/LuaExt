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
 * more level of C recursion.
 *
 * Lua asks at each crossing from C back into Lua (a call, a resume, a level of
 * the parser) and the two conversion walks ask at every level; nothing else
 * does. So the margin has to hold the deepest chain that can run below one
 * question without reaching the next, and still leave PHP its own room above the
 * limit. PHP keeps a further zend.reserved_stack_size (32 KiB at least) below its
 * limit for what it calls without asking; none of that is counted here.
 *
 * The chains, measured as the deepest byte written below one question (the stack
 * painted and scanned afterwards; every function instrumented gives the same
 * order), arm64, optimised release build:
 *   - a pattern match 200 levels deep (lstrlib.c's own count, which nothing else
 *     ends): 23 KiB, of which the 200 frames of 'match' are 112 bytes each; a
 *     string.gsub around it, 25 KiB;
 *   - os.getenv, which holds 16 KiB of buffer: 18 KiB;
 *   - an error raised from the bottom of such a chain calls the message handler on
 *     top of it; the handler's own calls ask, and a handler that would start with
 *     less than the reserve left ends in "error in error handling" (lstate.c), so
 *     the handler adds at most one more chain below a question that passed: the
 *     worst built, a handler that matches a pattern of its own inside string.gsub
 *     callbacks, ends 7 KiB above the limit at a margin of 52 and a reserve of 36;
 *   - a host callback that fails: 10 KiB (luaext_error_raise_from_exception holds
 *     8 KiB);
 *   - rendering the path of a refused conversion: a few hundred bytes (it walks the
 *     steps without recursion), then the error raised below it;
 *   - freeing a PHP array 511 levels deep is PHP's own recursion, about 100 bytes
 *     a level (50 KiB), and a script can choose where the host drops such a value
 *     (inside a handler too): it is the one thing the margin does not promise to
 *     hold. PHP's reserve below the limit is what takes it;
 *   - luaL_Buffer users, string.format, os.date: below 3 KiB with the C library
 *     below them;
 *   - the parser, the conversion walks and 'table.sort' ask at every level of
 *     their own recursion, so one level's frames and what that level calls.
 * It is not larger because a Fiber of 128 KiB leaves 64 KiB above PHP's limit on
 * macOS arm64 when the sandbox starts (the limit is 64 KiB above that Fiber's
 * lowest byte there, measured by painting below it; 32 KiB on a Linux thread or
 * main stack), and the margin comes out of that.
 *
 * Frames grow where the compiler does not optimise and under a sanitizer, so the
 * constants below grow with the build rather than assuming the release one. The
 * largest single chain (string.gsub around a pattern that fails, the worst of the
 * list above), measured by painting the stack in a standalone Lua of the vendored
 * sources, Linux arm64, gcc 13 and clang 18:
 *
 *     build                                 chain      factor  reserve (36 KiB x factor)
 *     gcc -O2                                14 KiB      1        36 KiB
 *     clang -O2 (macOS)                      25 KiB      1        36 KiB
 *     gcc -O0                                34 KiB      2        72 KiB
 *     clang -O0 with the debug checks (macOS) 44 KiB     2        72 KiB
 *     gcc -O2, ASan + UBSan                  35 KiB      3       108 KiB
 *     gcc -O0, ASan + UBSan                  39 KiB      3       108 KiB
 *     clang -O2, TSan                        31 KiB      3       108 KiB
 *     clang -O0, TSan                       111 KiB      5       180 KiB
 *
 * (ASan with its use-after-return detection on moves frames to the heap and costs
 * less stack; the figure is for the option off, as the arm64 CI leg runs it.) The
 * factor is picked per sanitizer: TSan without optimisation, which php-src's own
 * TSan configuration gives an extension built from its php-config, is the one case
 * far above the rest. What a build costs is the Fiber size it needs
 * (docs/platform-support.md), never a crash.
 */
#ifndef __has_feature
#define __has_feature(feature) 0 /* GCC */
#endif

#if defined(__SANITIZE_THREAD__) || __has_feature(thread_sanitizer)
#ifdef __OPTIMIZE__
#define LUAEXT_C_STACK_MARGIN_FACTOR 3
#else
#define LUAEXT_C_STACK_MARGIN_FACTOR 5
#endif
#elif defined(__SANITIZE_ADDRESS__) || __has_feature(address_sanitizer) ||                         \
	__has_feature(memory_sanitizer)
#define LUAEXT_C_STACK_MARGIN_FACTOR 3
#elif !defined(__OPTIMIZE__)
#define LUAEXT_C_STACK_MARGIN_FACTOR 2
#else
#define LUAEXT_C_STACK_MARGIN_FACTOR 1
#endif

/*
 * Three distances above PHP's limit, each times the build factor:
 *
 *   MARGIN   the interpreter starts no further level of C recursion with less than
 *            this left (the question every crossing asks).
 *   RESERVE  once an error is being handled (the count is above its maximum), no
 *            further level starts with less than this left, and a handler that
 *            would ends in "error in error handling". It is the largest chain
 *            that can run below one question without reaching the next.
 *   FINALIZER_EXTRA  what a finaliser is asked for beyond the margin, because the
 *            question that lets it be taken off the queue and the one of the call
 *            that runs it are a few frames apart: 0.6 KiB measured on release,
 *            0.9 KiB at -O0, and 4 KiB (times the factor) are asked.
 *
 * The invariant: RESERVE >= the largest measured chain, so that every level that
 * passes a question while an error is being handled stays above the limit; and
 * MARGIN >= RESERVE + the allowance below. A handler runs on top of the frames of
 * the function that raised, which may be a pattern match 200 levels deep and may
 * already have used a chain of up to the allowance (16 KiB) when the question that
 * raised it was passed with MARGIN left; the handler's own first question then
 * sees at least RESERVE left and the handler runs. Where the raise used more, the
 * handler is refused: a script's own xpcall sees "error in error handling", as
 * upstream, and the extension's traceback handler, which the host's calls install,
 * is refused too (luaext_error.c reports that to the host as a catchable
 * RuntimeError that says so, never as ErrorHandlerError). Counting a handler's calls
 * alone does not bound it, because the chain that raised is not subtracted.
 *
 * Measure a chain as the deepest byte written, relative to EG(stack_limit), and
 * never below it. A Fiber on macOS keeps 64 KiB below that limit (a thread or a
 * main stack on Linux keeps 32 KiB), so a chain that overruns by up to 32 KiB
 * goes unseen there; a main stack of 1 MiB with 'ulimit -s' shows it.
 */
#define LUAEXT_C_STACK_MARGIN ((size_t)(52 * 1024 * LUAEXT_C_STACK_MARGIN_FACTOR))
#define LUAEXT_C_STACK_RESERVE ((size_t)(36 * 1024 * LUAEXT_C_STACK_MARGIN_FACTOR))
#define LUAEXT_C_STACK_FINALIZER_EXTRA ((size_t)(4 * 1024 * LUAEXT_C_STACK_MARGIN_FACTOR))

/* Whether less than 'distance' is left above PHP's limit. False where PHP keeps none. */
static bool luaext_c_stack_below(size_t distance)
{
#ifdef ZEND_CHECK_STACK_LIMIT
	/* NULL when PHP keeps no limit; position <= NULL is never true. */
	uintptr_t limit = (uintptr_t)EG(stack_limit);

	if (limit == 0) {
		return false;
	}

	if (UINTPTR_MAX - limit < distance) {
		return true;
	}

	return zend_call_stack_overflowed((void *)(limit + distance));
#else
	(void)distance;

	return false;
#endif
}

bool luaext_c_stack_is_low(void)
{
	return luaext_c_stack_below(LUAEXT_C_STACK_MARGIN);
}

/* What building a state asks for above the margin: the standard libraries are
 * opened through counted calls, and their frames are small (a few KiB). */
#define LUAEXT_C_STACK_START_EXTRA ((size_t)(8 * 1024))

bool luaext_c_stack_has_room_to_start(size_t *available, size_t *needed)
{
#ifdef ZEND_CHECK_STACK_LIMIT
	uintptr_t limit = (uintptr_t)EG(stack_limit);
	uintptr_t position = (uintptr_t)zend_call_stack_position();

	*needed = LUAEXT_C_STACK_MARGIN + LUAEXT_C_STACK_START_EXTRA;
	*available = position > limit ? (size_t)(position - limit) : 0;

	return limit == 0 || *available >= *needed;
#else
	*needed = *available = 0;

	return true;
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

int luaext_c_stack_low_for_finalizer(struct lua_State *L)
{
	(void)L;

	return luaext_c_stack_below(LUAEXT_C_STACK_MARGIN + LUAEXT_C_STACK_FINALIZER_EXTRA) ? 1 : 0;
}

int luaext_c_stack_exhausted(struct lua_State *L)
{
	(void)L;

	return luaext_c_stack_below(LUAEXT_C_STACK_RESERVE) ? 1 : 0;
}
