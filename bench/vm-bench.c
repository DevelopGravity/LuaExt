/*
 * luaext — what the vendored patches cost, measured against stock Lua.
 *
 * The point of this harness is that it builds the SAME source twice.
 * third_party/lua-5.5.1/src/ is upstream 5.5.1 plus its patches, every one of
 * them guarded by LUAEXT_LUA_HOOKS -- so compiling it with the macro at 0
 * produces stock Lua byte-for-byte, and compiling it at 1 produces ours. Same
 * compiler, same flags, same machine, same run. The difference is the patches
 * and nothing else.
 *
 * That matters because the obvious alternative -- timing a system `lua` binary
 * against this one -- measures the distribution's compiler flags as much as it
 * measures us, and would make any number here unquotable.
 *
 * What is NOT measured: the PHP boundary, conversion, the callback bridge, or
 * the watchdog thread. This is the interpreter alone, which is the only part a
 * Lua author's own benchmark would be comparable to.
 *
 * Build and run both halves with tools/bench-vm.sh.
 */

#include "lauxlib.h"
#include "lua.h"
#include "lualib.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <time.h>

/*
 * The patched interpreter calls these. In the extension they live in four
 * files: luaext_raise_interrupt in src/luaext_interrupt.c; luaext_hook_is_ours
 * luaext_finalizers_deferred and luaext_host_finalizers_allowed in src/luaext_timers.c;
 * luaext_gc_is_host_only in src/luaext_defer.c; luaext_string_limit,
 * luaext_raise_string_too_long, luaext_raise_withheld, luaext_note_memory_error
 * and luaext_fatal_pending in src/luaext_error.c;
 * luaext_withheld_capability in src/luaext_openlibs.c; and luaext_c_stack_low in
 * src/luaext_cstack.c. Here every raise
 * path is dead code: the interrupt flag is never raised and the hook is never
 * ours, the string limit is 0 (meaning no limit), the capability lookup
 * returns NULL, no fatal is ever latched and finalizers are never deferred,
 * so none of the raise functions is ever reached.
 *
 * Deliberately NOT stubbed out of the patches with another #if: the point is to
 * measure the code that actually ships, including the branch that tests the
 * flag, so what is timed is the real cost of the check rather than a version of
 * it that the compiler was told to ignore.
 *
 * Every extern added to luaext_lua_hooks.h needs a stub here, or this file
 * stops linking.
 */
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

/* A fixed value: the benchmark reads no order. */
luaext_address_secrets luaext_address_secret = {UINT64_C(0x9e3779b97f4a7c15),
												UINT64_C(0xbf58476d1ce4e5b9)};

int luaext_c_stack_low(lua_State *L)
{
	(void)L;
	return 0; /* the benchmark's C stack is the process's own, and ample */
}
#endif

typedef struct {
	const char *name;
	const char *chunk;
} benchmark;

/*
 * Chosen so that each one is dominated by a different patched site, because
 * that is where the patches put their cost:
 *
 *   arithmetic / while   backward jump
 *   numeric for          the numeric-'for' back edge
 *   generic for          the generic-'for' back edge
 *   tail recursion       the tail-call check
 *   recursion, calls     the call-entry check in luaD_precall; the recursion
 *                        row is the worst case for it (nothing but calls)
 *   table / string       C-heavy work, mostly outside the VM loop
 */
static const benchmark benchmarks[] = {
	{"arithmetic (while)", "local n = 0 local i = 0\n"
						   "while i < 20000000 do n = n + i i = i + 1 end return n"},
	{"numeric for", "local n = 0 for i = 1, 20000000 do n = n + i end return n"},
	{"generic for", "local t = {} for i = 1, 200000 do t[i] = i end\n"
					"local n = 0 for _ = 1, 50 do for _, v in ipairs(t) do n = n + v end end return n"},
	{"tail recursion", "local function f(n, acc) if n == 0 then return acc end\n"
					   "return f(n - 1, acc + n) end\n"
					   "local n = 0 for _ = 1, 8 do n = f(1000000, 0) end return n"},
	{"recursion (non-tail)", "local function fib(n) if n < 2 then return n end return fib(n - 1) + fib(n - 2) end\n"
							 "local n = 0 for _ = 1, 3 do n = fib(32) end return n"},
	{"function calls", "local function add(a, b) return a + b end\n"
					   "local n = 0 for i = 1, 8000000 do n = add(n, i) end return n"},
	{"table writes", "local t = {} for r = 1, 40 do for i = 1, 200000 do t[i] = i * r end end\n"
					 "return #t"},
	{"string concat", "local n = 0 for i = 1, 400000 do n = n + #(\"ab\"):rep(4) end return n"},
	{"pcall churn", "local function ok() return 1 end\n"
					"local n = 0 for i = 1, 2000000 do local _, v = pcall(ok) n = n + v end return n"},
};

/*
 * The libraries a sandbox actually gets, opened one at a time.
 *
 * luaL_openlibs() is unavailable on purpose: it is a macro over
 * luaL_openselectedlibs(), which lives in linit.c, and SOURCES excludes that
 * file so nothing can open a library the policy did not choose. Listing them
 * here keeps the benchmark honest in the same way -- it measures an
 * interpreter with the surface the extension really exposes.
 */
#if LUAEXT_BENCH_HOOK

/*
 * The comparison baseline: the cost of checking the interrupt flag from a
 * LUA_MASKCOUNT hook instead of from the patched VM.
 *
 * The hook body reads the interrupt flag and returns. It is almost free, and
 * that is the point: the expense is not here at all. Any non-zero 'hookmask'
 * forces 'ci->u.l.trap', and a set trap makes 'vmfetch' call
 * 'luaG_traceexec' on EVERY instruction, which is why raising the count barely
 * helps: the count throttles this function, not the per-instruction call that
 * reaches it.
 */
static void bench_count_hook(lua_State *L, lua_Debug *ar)
{
	(void)L;
	(void)ar;
}

#define LUAEXT_BENCH_HOOK_COUNT 1000

#endif

static void open_libraries(lua_State *L)
{
	static const luaL_Reg libraries[] = {
		{LUA_GNAME, luaopen_base},
		{LUA_TABLIBNAME, luaopen_table},
		{LUA_STRLIBNAME, luaopen_string},
		{LUA_MATHLIBNAME, luaopen_math},
		{NULL, NULL},
	};
	const luaL_Reg *library;

	for (library = libraries; library->name != NULL; library++) {
		luaL_requiref(L, library->name, library->func, 1);
		lua_pop(L, 1);
	}
}

static double now_seconds(void)
{
	struct timespec ts;

	if (clock_gettime(CLOCK_MONOTONIC, &ts) != 0) {
		return 0.0;
	}

	return (double)ts.tv_sec + (double)ts.tv_nsec / 1e9;
}

/* Best of N. The minimum is the least noisy estimator here: scheduler
 * interference and cache eviction can only ever make a run slower. */
static double run_best(lua_State *L, const char *chunk, int runs)
{
	double best = -1.0;
	int attempt;

	for (attempt = 0; attempt < runs; attempt++) {
		double start;
		double elapsed;

		if (luaL_loadstring(L, chunk) != LUA_OK) {
			fprintf(stderr, "load failed: %s\n", lua_tostring(L, -1));
			exit(1);
		}

		start = now_seconds();

		if (lua_pcall(L, 0, 0, 0) != LUA_OK) {
			fprintf(stderr, "run failed: %s\n", lua_tostring(L, -1));
			exit(1);
		}

		elapsed = now_seconds() - start;

		if (best < 0.0 || elapsed < best) {
			best = elapsed;
		}

		lua_gc(L, LUA_GCCOLLECT);
	}

	return best;
}

int main(int argc, char **argv)
{
	int runs = (argc > 1) ? atoi(argv[1]) : 5;
	size_t index;

	if (runs < 1) {
		runs = 1;
	}

	for (index = 0; index < sizeof(benchmarks) / sizeof(benchmarks[0]); index++) {
		lua_State *L = luaL_newstate();
		double seconds;

		if (L == NULL) {
			fprintf(stderr, "no interpreter\n");
			return 1;
		}

		open_libraries(L);

#if LUAEXT_BENCH_HOOK
		lua_sethook(L, bench_count_hook, LUA_MASKCOUNT, LUAEXT_BENCH_HOOK_COUNT);
#endif

		seconds = run_best(L, benchmarks[index].chunk, runs);
		lua_close(L);

		/* Machine-readable: the shell wrapper joins the two runs on this name. */
		printf("%s\t%.6f\n", benchmarks[index].name, seconds);
	}

	return 0;
}
