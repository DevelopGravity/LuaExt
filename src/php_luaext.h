/*
 * luaext — a sandbox for running untrusted Lua 5.5 inside PHP.
 *
 * Module-level declarations: entry point, class entries, per-thread globals.
 * Data structures live in luaext_types.h.
 */

#ifndef PHP_LUAEXT_H
#define PHP_LUAEXT_H

#ifdef HAVE_CONFIG_H
#include "config.h"
#endif

#include <php.h>

/*
 * The floor, enforced where every build path has to pass through it.
 *
 * composer.json says "~8.5.0 || ~8.6.0" and PIE honours it, but nothing stopped
 * a plain `phpize && ./configure && make` against 8.4 -- config.m4 checks pthreads, C11
 * atomics and the vendored Lua manifest and never the engine's own version. That
 * build failed, but somewhere deep in a translation unit, with an error about a
 * macro rather than about the version. config.w32 could not have checked it
 * either: the Windows build does not run config.m4 at all.
 *
 * A header every source file includes is the one place all three paths share.
 */
#if PHP_VERSION_ID < 80500
#error                                                                                             \
	"luaext requires PHP 8.5 or later. Check `php-config --version`, or point --with-php-config at an 8.5+ install."
#endif

#define PHP_LUAEXT_NAME "luaext"

/*
 * Release tags are plain semver with no "v" prefix; the release workflow
 * refuses to publish when this macro and the tag disagree.
 */
#define PHP_LUAEXT_VERSION "0.1.0-rc.3"

extern zend_module_entry luaext_module_entry;
#define phpext_luaext_ptr &luaext_module_entry

#if defined(ZTS) && defined(COMPILE_DL_LUAEXT)
ZEND_TSRMLS_CACHE_EXTERN()
#endif

typedef struct luaext_sandbox luaext_sandbox;

/* Core objects. */
extern zend_class_entry *luaext_ce_sandbox;
extern zend_class_entry *luaext_ce_lua_function;

/* Configuration value objects. */
extern zend_class_entry *luaext_ce_sandbox_config;
extern zend_class_entry *luaext_ce_capabilities;
extern zend_class_entry *luaext_ce_limits;
extern zend_class_entry *luaext_ce_vfs_quota;
extern zend_class_entry *luaext_ce_sandbox_stats;
extern zend_class_entry *luaext_ce_validation_result;

/* Host integration contracts. */
extern zend_class_entry *luaext_ce_file_system;
extern zend_class_entry *luaext_ce_ranged_file_system;
extern zend_class_entry *luaext_ce_file_stat;
extern zend_class_entry *luaext_ce_module_resolver;
extern zend_class_entry *luaext_ce_module_source;
extern zend_class_entry *luaext_ce_lua_method_attribute;
extern zend_class_entry *luaext_ce_lua_operator_attribute;
extern zend_class_entry *luaext_ce_lua_class_attribute;

/* Enums. */
extern zend_class_entry *luaext_ce_output_mode;
extern zend_class_entry *luaext_ce_overflow_behavior;
extern zend_class_entry *luaext_ce_profiler_unit;
extern zend_class_entry *luaext_ce_limit_support;
extern zend_class_entry *luaext_ce_seal_mode;
extern zend_class_entry *luaext_ce_operator;

/*
 * Exceptions. RuntimeError and its subclasses are the only ones a Lua script
 * may catch with pcall; every FatalError subclass is re-raised through the
 * sandbox's pcall replacement so a script cannot swallow its own limits.
 */
extern zend_class_entry *luaext_ce_lua_throwable;
extern zend_class_entry *luaext_ce_lua_exception;
extern zend_class_entry *luaext_ce_lua_logic_exception;
extern zend_class_entry *luaext_ce_runtime_error;
extern zend_class_entry *luaext_ce_vfs_error;
extern zend_class_entry *luaext_ce_module_not_found_error;
extern zend_class_entry *luaext_ce_fatal_error;
extern zend_class_entry *luaext_ce_syntax_error;
extern zend_class_entry *luaext_ce_source_limit_error;
extern zend_class_entry *luaext_ce_bytecode_integrity_error;
extern zend_class_entry *luaext_ce_memory_limit_error;
extern zend_class_entry *luaext_ce_cpu_limit_error;
extern zend_class_entry *luaext_ce_wall_clock_limit_error;
extern zend_class_entry *luaext_ce_output_limit_error;
extern zend_class_entry *luaext_ce_coroutine_limit_error;
extern zend_class_entry *luaext_ce_feature_not_granted_error;
extern zend_class_entry *luaext_ce_host_abort_error;
extern zend_class_entry *luaext_ce_error_handler_error;
extern zend_class_entry *luaext_ce_panic_error;
extern zend_class_entry *luaext_ce_conversion_error;

/* Host misuse: never crosses into Lua. */
extern zend_class_entry *luaext_ce_configuration_error;
extern zend_class_entry *luaext_ce_capability_error;
extern zend_class_entry *luaext_ce_closed_sandbox_error;
extern zend_class_entry *luaext_ce_thread_affinity_error;

ZEND_BEGIN_MODULE_GLOBALS(luaext)
/*
	 * Sandboxes constructed on this thread, newest first, linked through
	 * luaext_sandbox::live_next/live_prev. RSHUTDOWN walks the list and closes
	 * whatever the host left open, so a request cannot leak a Lua heap.
	 */
luaext_sandbox *live_sandboxes;
zend_long live_count;

/* Host callbacks open on this thread, over every sandbox: how many scripts have a
 * call out to PHP in progress. A conversion refused for want of C stack asks it: with
 * one open, a script is running somewhere above and the refusal is its catchable Lua
 * error; with none, the host called in and ConversionError is the answer. */
zend_long host_callbacks_open;

/* Instruction interval for the fallback count hook, armed only when the
 * watchdog thread could not be started; 0 disables it. */
zend_long hook_count;

/* Floor on watchdog wake-ups, bounding worst-case limit overshoot. */
zend_long watchdog_resolution_us;

/*
 * Whether UNSEALED binary chunks may be loaded at all -- by compileBinary(),
 * by a script's own load(..., "b"), or as a module a ModuleResolver returns.
 *
 * Off by default. Lua's loader does not validate the instruction stream, so a
 * blob nothing can vouch for is a crash or worse; sealed blobs carry a seal
 * (an unkeyed checksum by default, an HMAC under SealMode::Authenticated) and
 * are always allowed when it verifies. PHP_INI_SYSTEM because a gate
 * ini_set() could open from userland would not be a gate.
 */
bool allow_raw_bytecode;

/*
	 * Route Lua allocations through the Zend allocator instead of malloc.
	 *
	 * On, the Lua heap shows up in memory_get_usage() and answers to PHP's
	 * memory_limit (the allocator refuses growth short of it rather than
	 * letting emalloc bail out through the interpreter's frames). Off -- the
	 * default -- the heap is invisible to PHP's accounting and bounded only
	 * by Limits::$memoryBytes, which keeps a sandbox's spike from failing
	 * unrelated PHP code sharing the request. Captured per sandbox at
	 * construction; the RSHUTDOWN sweep closes every live sandbox before the
	 * request arena resets, which is what makes the ZendMM route sound.
	 */
bool use_zend_mm;
ZEND_END_MODULE_GLOBALS(luaext)

ZEND_EXTERN_MODULE_GLOBALS(luaext)

#define LUAEXT_G(v) ZEND_MODULE_GLOBALS_ACCESSOR(luaext, v)

/* -------------------------------------------------------------------------
 * Invariants
 * ---------------------------------------------------------------------- */

/*
 * An invariant that is actually checked.
 *
 * Use this rather than ZEND_ASSERT. In a normal build ZEND_ASSERT is NOT a
 * check: php-src defines it as ZEND_ASSUME whenever ZEND_DEBUG is off, and that
 * is a promise to the OPTIMIZER that the condition holds. Almost every PHP in
 * the wild is built that way -- including the one this extension is developed
 * against -- so a ZEND_ASSERT here is unverified in practice, and a wrong one
 * is undefined behaviour rather than a caught bug. That is the opposite of what
 * an assertion is for.
 *
 * LUAEXT_DEBUG comes from --enable-luaext-debug and is ours, so these run
 * wherever we ask for them regardless of how php-src itself was configured.
 *
 * The release branch is a plain no-op, deliberately NOT ZEND_ASSUME: an
 * invariant we got wrong should cost a wrong answer, never undefined
 * behaviour. An assertion is a statement about what we believe, and the
 * compiler should not be entitled to act on a belief we cannot prove.
 */
#if defined(LUAEXT_DEBUG) && LUAEXT_DEBUG
#include <assert.h>
#define LUAEXT_ASSERT(condition) assert(condition)
#else
#define LUAEXT_ASSERT(condition) ((void)0)
#endif

#endif /* PHP_LUAEXT_H */
