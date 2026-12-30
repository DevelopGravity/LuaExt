/*
 * luaext — shared data structures.
 *
 * This header is the contract between the subsystems (allocator, conversion,
 * errors, watchdog, policy, VFS, modules). It declares types and constants
 * only; no subsystem logic and no platform headers belong here.
 */

#ifndef LUAEXT_TYPES_H
#define LUAEXT_TYPES_H

#include <php.h>
#include <zend_smart_str.h>

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "lua.h"

/*
 * luaext_irq, LUAEXT_IRQ() and LUAEXT_CHECK() come from the vendored Lua tree
 * so the patched interpreter loops can test for an interrupt without ever
 * including a PHP header.
 */
#include "luaext_lua_hooks.h"

#include "php_luaext.h"

/* Opaque to everything but their owning subsystem. */
typedef struct luaext_watch_slot luaext_watch_slot;
typedef struct luaext_vfs luaext_vfs;
typedef struct luaext_modules luaext_modules;
typedef struct luaext_profiler luaext_profiler;
typedef struct luaext_proxy_class luaext_proxy_class;
typedef struct luaext_proxy_ud luaext_proxy_ud;

/* -------------------------------------------------------------------------
 * Registry keys
 *
 * The address of each sentinel is the key (lua_pushlightuserdata). Addresses
 * rather than strings: cheaper to look up, and nothing reachable from Lua can
 * name them even if the registry were ever exposed. Defined in luaext_sandbox.c.
 * ---------------------------------------------------------------------- */

extern const char luaext_key_refs;	   /* int -> Lua value, backing PHP handles */
extern const char luaext_key_errmt;	   /* metatable of the fatal-error userdata */
extern const char luaext_key_filemt;   /* metatable of VFS file handles */
extern const char luaext_key_threads;  /* weak: thread -> tracking sentinel */
extern const char luaext_key_handles;  /* strong: open VFS handle -> sentinel */
extern const char luaext_key_loaded;   /* package.loaded */
extern const char luaext_key_preload;  /* package.preload */
extern const char luaext_key_loading;  /* in-flight requires, for cycle detection */
extern const char luaext_key_zvalmt;   /* metatable of zval-holding userdata */
extern const char luaext_key_chunks;   /* eval() compile cache: key -> main chunk */
extern const char luaext_key_pathmt;   /* metatable of canonical-path userdata */
extern const char luaext_key_proxymts; /* proxy metatable -> its class record */

/* -------------------------------------------------------------------------
 * Interrupt reasons
 *
 * Stored in luaext_irq::reason, which lives in the vendored hook header so the
 * patched interpreter can read it without a PHP include.
 *
 * Ordering contract for whoever sets an interrupt (the watchdog, and
 * Sandbox::interrupt()): store the reason with memory_order_relaxed FIRST,
 * then store the flag with memory_order_release. LUAEXT_CHECK loads the flag
 * relaxed on the hot path and executes an acquire fence before acting, so a
 * reader that observes the flag also observes the matching reason. Storing
 * them in the other order, or with relaxed ordering on the flag, lets a
 * weakly-ordered CPU report the wrong reason.
 * ---------------------------------------------------------------------- */

typedef enum {
	LUAEXT_IRQ_NONE = 0,
	LUAEXT_IRQ_CPU,
	LUAEXT_IRQ_WALL,
	LUAEXT_IRQ_OUTPUT,
	LUAEXT_IRQ_ABORT
} luaext_irq_reason;

/* -------------------------------------------------------------------------
 * Errors
 * ---------------------------------------------------------------------- */

typedef enum {
	LUAEXT_ERR_RUNTIME = 0,
	LUAEXT_ERR_SYNTAX,
	LUAEXT_ERR_MEMORY,
	LUAEXT_ERR_CPU,
	LUAEXT_ERR_WALL,
	LUAEXT_ERR_OUTPUT,
	LUAEXT_ERR_COROUTINE,
	LUAEXT_ERR_ABORT,
	LUAEXT_ERR_HANDLER,
	LUAEXT_ERR_PANIC,
	LUAEXT_ERR_CONVERSION,
	LUAEXT_ERR_VFS,
	LUAEXT_ERR_MODULE,
	LUAEXT_ERR_FEATURE
} luaext_err_kind;

/*
 * The error value Lua sees. A full userdata rather than a table or string:
 * Lua code cannot construct userdata, so a script cannot forge a fatal error
 * and cannot strip the marker to make a limit breach look catchable.
 * The metatable is private and sets __metatable, so getmetatable() cannot
 * reach it. Uservalue 1 holds the structured traceback.
 */
typedef struct {
	uint32_t magic;
	uint8_t kind; /* luaext_err_kind */
	bool fatal;

	/*
	 * Whether the message was copied from a host exception that is not a
	 * RuntimeError of this extension. Its text belongs to the host and a script
	 * reads a generic one instead; the host reads the message as it was.
	 */
	bool host_text;
	zend_string *message;

	/*
	 * The exception a PHP callback threw, kept alive so it can be rethrown to
	 * the host unchanged rather than degraded to its message text.
	 */
	zval php_exception;

	/*
	 * What the retained exception was charged against the sandbox's memory
	 * limit, discharged exactly once when the payload is released. Zero when
	 * nothing is retained or the retention was uncharged (a fatal exception).
	 */
	size_t retained_bytes;
} luaext_error_ud;

/*
 * Host resources a Lua userdata stands for, owned by the SANDBOX rather than by
 * the userdata. A userdata's __gc is the only thing that releases what it holds,
 * and a script with debugMutate can strip it from the metatable (or call it by
 * hand, or replace the registry entry that names it), after which Lua frees the
 * userdata without a word. So the resource lives in persistent memory on this
 * list, the userdata holds only a box that names the entry, and whatever the
 * finaliser never reached is released by luaext_owned_release_all() when the
 * sandbox closes. `release` frees the payload and everything it owns; with
 * `run_host_code` false (a bailout is unwinding) it must run no PHP code.
 */
typedef void (*luaext_owned_release_fn)(luaext_sandbox *sandbox, void *payload, bool run_host_code);

typedef struct luaext_owned {
	struct luaext_owned *next;
	struct luaext_owned *previous;
	void *payload;
	luaext_owned_release_fn release;

	/* What was billed to the sandbox's memory ledger when the entry was listed
	 * (the entry, the payload and what it owns), given back exactly once when it
	 * is released. */
	size_t charged;
} luaext_owned;

/*
 * What a file handle owns outside the Lua heap: its path, its buffer and what the
 * buffer was charged. A ledger payload (see luaext_owned), so a handle whose
 * metatable lost its __gc still gives these back when the sandbox closes. A
 * handle that was released points at the sandbox's `vfs_dead_resources`, whose
 * fields stay NULL and zero, which is what a released handle always read as.
 */
typedef struct {
	zend_string *path; /* canonical, owned */

	/* Whole-file contents for a buffered handle, NULL for a ranged one. Owned. */
	zend_string *buffer;

	/*
	 * What this handle actually charged against vfs_buffered_bytes and the
	 * memory ledger -- tracked separately from the buffer's length because a
	 * refused charge raises with the buffer already attached, and a release
	 * that refunded the length would hand back bytes never taken.
	 */
	size_t buffer_charged;

	luaext_owned *node;
} luaext_vfs_resources;

/*
 * What such a userdata holds: its own magic, the entry, and the sandbox whose
 * list owns the entry. `node` is NULL once the entry was released. A script can
 * hand any finaliser any userdata, so the type, the size, the magic and the
 * sandbox are proved before `node` is followed.
 */
typedef struct {
	uint32_t magic;
	luaext_owned *node;
	luaext_sandbox *sandbox;
} luaext_owned_box;

_Static_assert(
	offsetof(luaext_owned_box, magic) == 0,
	"the magic is the first field, so the box types that share a size are told apart by it");

#define LUAEXT_ERROR_MAGIC 0x4C584572u /* "LXEr" */

/*
 * The first fatal breach of a call, recorded on the sandbox when it is raised.
 *
 * A fatal's status otherwise travels only as the error VALUE, and Lua's own
 * unwind (a __close handler's error replacing it, a finaliser's error turned
 * into a warning) can replace or drop the value. The latch is the truth the
 * protected boundaries and the host boundary consult instead. It reuses the
 * error struct so classification is unchanged: `message` is a shared reference
 * to the userdata's persistent string and `php_exception` an owned reference to
 * the retained host exception.
 */
typedef struct {
	bool set;
	luaext_error_ud error;
} luaext_fatal_latch;

/* -------------------------------------------------------------------------
 * Capabilities
 *
 * Mirrors DevelopGravity\LuaExt\Capabilities. Resolved once at construction:
 * anything that shapes the lua_State cannot change afterwards.
 * ---------------------------------------------------------------------- */

typedef enum {
	LUAEXT_CAP_LOAD_BYTECODE = 1u << 0,
	LUAEXT_CAP_COMPILE_AT_RUNTIME = 1u << 1, /* Lua-visible load() */
	LUAEXT_CAP_DUMP_BYTECODE = 1u << 2,
	LUAEXT_CAP_REQUIRE = 1u << 3,
	LUAEXT_CAP_VFS = 1u << 4,
	LUAEXT_CAP_VFS_WRITE = 1u << 5,
	LUAEXT_CAP_COROUTINES = 1u << 6,
	LUAEXT_CAP_OS_TIME = 1u << 7,
	LUAEXT_CAP_OS_ENV = 1u << 8,
	LUAEXT_CAP_DEBUG_TRACEBACK = 1u << 9,
	LUAEXT_CAP_DEBUG_INTROSPECT = 1u << 10, /* getinfo/getlocal/getupvalue */
	LUAEXT_CAP_DEBUG_MUTATE = 1u << 11,		/* setlocal/setupvalue/getregistry */
	LUAEXT_CAP_DEBUG_HOOKS = 1u << 12,		/* debug.sethook: defeats the watchdog */
	LUAEXT_CAP_UTF8 = 1u << 13,
	LUAEXT_CAP_GC_CONTROL = 1u << 14,
	LUAEXT_CAP_WARN = 1u << 15
} luaext_cap;

#define LUAEXT_CAPS_UNTRUSTED                                                                      \
	(LUAEXT_CAP_COROUTINES | LUAEXT_CAP_OS_TIME | LUAEXT_CAP_DEBUG_TRACEBACK | LUAEXT_CAP_UTF8)

/*
 * Bytecode loading, debug mutation and debug hooks stay off even here: each
 * one voids a guarantee the sandbox otherwise makes, so enabling them has to
 * be a deliberate per-flag decision rather than a side effect of "trusted".
 */
#define LUAEXT_CAPS_TRUSTED                                                                        \
	(LUAEXT_CAPS_UNTRUSTED | LUAEXT_CAP_COMPILE_AT_RUNTIME | LUAEXT_CAP_DUMP_BYTECODE |            \
	 LUAEXT_CAP_REQUIRE | LUAEXT_CAP_VFS | LUAEXT_CAP_DEBUG_INTROSPECT | LUAEXT_CAP_GC_CONTROL |   \
	 LUAEXT_CAP_WARN)

/*
 * LUAEXT_CAP_VFS_WRITE is deliberately NOT in the list above.
 *
 * Trusting a script to read the host's store is a different decision from
 * trusting it to modify it, and a preset is the wrong place to make the second
 * one: "trusted" describes how far the code can be relied on, not whether this
 * particular sandbox should be able to overwrite anything the backend exposes.
 * Putting write access into the preset would give every host that reached for
 * trusted() that access without ever typing the word, which is the same shape
 * as the LUAEXT_LIB_* confusions warned about below -- a capability satisfied as
 * a side effect of a coarser one.
 *
 * A host that wants it asks for it: Capabilities::trusted()->with(vfsWrite: true).
 */

/*
 * Which standard libraries to open wholesale; mirrors Lua's own LUA_*LIBK bits.
 *
 * A bit here means "install the upstream library exactly as shipped". That is
 * NOT the same claim as "the matching capability is granted", and conflating
 * the two is a privilege escalation:
 *
 *   LUAEXT_LIB_DEBUG must stay clear even when debugTraceback is granted.
 *   debugTraceback is part of the untrusted baseline, so mapping it to this bit
 *   would hand every untrusted sandbox the whole debug library — including
 *   debug.sethook, which displaces the hook the CPU limit depends on, and
 *   debug.setupvalue, which walks straight out of the sandbox. Only a filtered
 *   table built by the library policy may satisfy that capability.
 *
 *   LUAEXT_LIB_CORO has the same trap. The coroutine library is only ever
 *   installed through our own wrapper, which caps live coroutines and stops
 *   resume from swallowing a fatal error; upstream luaopen_coroutine does
 *   neither.
 *
 * Set a bit only when opening the upstream library unmodified is genuinely
 * safe for the least-privileged sandbox that can reach it.
 */
typedef enum {
	LUAEXT_LIB_BASE = 1u << 0,
	LUAEXT_LIB_CORO = 1u << 1,
	LUAEXT_LIB_TABLE = 1u << 2,
	LUAEXT_LIB_STR = 1u << 3,
	LUAEXT_LIB_MATH = 1u << 4,
	LUAEXT_LIB_UTF8 = 1u << 5,
	LUAEXT_LIB_DEBUG = 1u << 6
} luaext_lib;

/* -------------------------------------------------------------------------
 * Limits and quotas
 * ---------------------------------------------------------------------- */

typedef enum { LUAEXT_OVERFLOW_TRUNCATE = 0, LUAEXT_OVERFLOW_FAIL } luaext_overflow;

typedef enum {
	LUAEXT_OUTPUT_BUFFER = 0,
	LUAEXT_OUTPUT_CALLBACK,
	LUAEXT_OUTPUT_DISCARD
} luaext_output_mode;

/* How well the running platform can enforce a limit; surfaced by features(). */
typedef enum {
	LUAEXT_LIMIT_ENFORCED = 0,
	LUAEXT_LIMIT_DEGRADED, /* coarse accounting, backed by a wall-clock deadline */
	LUAEXT_LIMIT_UNSUPPORTED
} luaext_limit_support;

/* Throughout: 0 means "no limit". */
/*
 * Largest time limit expressible in nanoseconds, in seconds (~584 years).
 *
 * Every path that turns host-supplied seconds into nanoseconds checks this
 * BEFORE the cast, because converting an out-of-range double to an integer is
 * undefined behaviour and the value it lands on can be zero -- which is how
 * this API spells "no ceiling". A limit becoming its own absence is the exact
 * failure this extension exists to eliminate, so the bound lives here rather
 * than being spelled out again at each site.
 *
 * DERIVED, not written down. This is a property of the type the deadline is
 * stored in and nothing else: it is the same on every platform and every
 * processor, and it follows the field automatically if that type ever changes.
 * What does vary between machines is the clock's RESOLUTION, which is a
 * different quantity entirely and is reported through
 * Sandbox::features()['cpuResolutionSeconds'].
 *
 * Integer division on purpose. (double)UINT64_MAX rounds UP to 2^64, so a
 * bound derived from it would admit a value whose product with 1e9 lands
 * exactly on 2^64 -- back to the undefined conversion this exists to prevent.
 * Truncating first leaves most of a second of headroom, which costs nothing at
 * a ceiling of nearly six centuries.
 */
#define LUAEXT_LIMIT_MAX_SECONDS ((double)(UINT64_MAX / UINT64_C(1000000000)))

typedef struct {
	size_t memory_bytes;
	uint64_t cpu_ns;
	uint64_t wall_ns;

	size_t output_bytes;
	uint8_t output_overflow; /* luaext_overflow */

	uint32_t max_live_coroutines;
	uint32_t max_coroutine_depth;
	uint32_t max_call_depth;

	uint32_t max_modules;
	uint32_t max_require_depth;

	size_t max_string_length;

	/*
	 * The byte ceiling bounds the memory a hostile source can make the parser
	 * build; the CPU and wall-clock limits bound its time, because the parse
	 * runs inside the armed window.
	 */
	size_t max_source_bytes;

	uint32_t max_conversion_depth;

	/*
	 * Entries eval()'s compile cache may hold, when SandboxConfig enables it.
	 * Bounds retention only: past it, chunks compile normally and are simply not
	 * kept, because a full cache must never turn into a failed eval().
	 */
	uint32_t max_cached_chunks;

	/*
	 * Charge time spent in host code -- registered callables, the output
	 * callback, a ModuleResolver -- against the CPU and wall budgets. Off by
	 * default: each crossing pauses both clocks for exactly its own duration,
	 * as pauseTimers() would, with the same nesting rules -- Lua re-entered
	 * from a callback is always billed, and a callback that calls
	 * resumeTimers() opts its own frame back in. The VFS has its own narrower
	 * switch (luaext_vfs_quota.bill_wall_time) and keeps it.
	 */
	bool bill_host_time;
} luaext_limits;

typedef struct {
	uint32_t max_open_handles;
	size_t max_file_bytes;
	size_t max_total_bytes;
	uint32_t max_files;
	uint32_t max_operations;
	uint32_t max_path_length;
	uint32_t max_path_depth;

	/* Charge time spent inside the host backend to the wall-clock deadline. */
	bool bill_wall_time;
} luaext_vfs_quota;

typedef struct {
	uint32_t caps;		/* luaext_cap bitset */
	uint32_t open_libs; /* luaext_lib bitset */
	luaext_limits limits;
	luaext_vfs_quota vfs_quota;

	/*
	 * The seed for everything a script could otherwise use to learn about the
	 * host's address space: the string hash, and the random generator the math
	 * library is opened with.
	 *
	 * `seed_is_fixed` records that the host asked for a specific one. It is not
	 * merely informational -- surrendering hash-flood protection has to be a
	 * deliberate act, so SandboxConfig refuses a fixed seed unless the host also
	 * passes deterministic: true, and this is what carries that decision far
	 * enough to be acted on.
	 */
	uint64_t seed;
	bool seed_is_fixed;

	/*
	 * SandboxConfig::$deterministic: the run should be reproducible. Besides
	 * authorising a fixed seed, this freezes the clock the os library shows a
	 * script -- os.time() and os.date() answer from epoch zero, os.clock()
	 * reports 0.0 -- so two runs of the same chunk produce the same bytes.
	 */
	bool deterministic;

	/*
	 * Whether eval() keeps the chunks it compiles, bounded by
	 * limits.max_cached_chunks.
	 *
	 * Off unless the host asks, because a cached chunk is an ordinary Lua object
	 * charged against memoryBytes: switching it on moves a sandbox closer to its
	 * own ceiling, and doing that to an existing caller silently is a failure the
	 * default must rule out.
	 */
	bool cache_compiled_chunks;

	/*
	 * Key that seals and verifies bytecode, or NULL. Borrowed from the
	 * SandboxConfig object, which the sandbox holds for its lifetime.
	 */
	const char *bytecode_key;
	size_t bytecode_key_len;

	/* luaext_seal_algo. Checksum unless the host asked otherwise. */
	uint8_t seal_mode;
} luaext_policy;

#define luaext_has_cap(policy, cap) (((policy)->caps & (uint32_t)(cap)) != 0)

/* -------------------------------------------------------------------------
 * Memory accounting
 *
 * Every Lua allocation passes through luaext_alloc. `charged` covers bytes the
 * sandbox holds outside the Lua heap (VFS buffers, the output buffer): they are
 * invisible to lua_Alloc but are still the script's doing, so they count against
 * the same budget. usage + charged is what the limit applies to.
 * ---------------------------------------------------------------------- */

typedef struct {
	size_t limit;
	size_t usage;
	size_t charged;
	size_t peak;
	size_t gc_last_tune;

	/* The ledger's size right after the last collection an error value forced
	 * (luaext_alloc_under_pressure), so live data that stays above the pressure
	 * line is not collected again for every error. */
	size_t pressure_floor;

	/* PHP's used bytes at the last collection host memory pressure asked for
	 * (luaext_alloc_host_under_pressure), one floor for the callback window and one
	 * for the outermost return, since what a call has dropped by its end was not
	 * growth the window could see. Each follows used bytes down, so a host near its
	 * limit is not made to collect again until it has grown by a step. */
	size_t host_pressure_floor[2];

	/* Bytes the ceiling is raised by while waiting finalisers run at the start of
	 * a call (luaext_alloc_recovery_begin), and zero at every other time. */
	size_t recovery_reserve;

	/* Growth requests the allocator has refused, ever. Lets a caller tell a
	 * budget refusal from a failure that never reached the allocator by
	 * comparing the count around the call. */
	size_t refusals;

	/*
	 * luaext.use_zend_mm, captured at construction so one state allocates and
	 * frees through a single allocator for its whole life whatever the INI
	 * does later. Routing through ZendMM makes the Lua heap visible to
	 * memory_get_usage() and PHP's own memory_limit; the RSHUTDOWN sweep
	 * closes every live sandbox before the request arena resets, which is
	 * what makes request-lifetime memory sound here.
	 */
	bool use_zend_mm;
} luaext_alloc;

/* -------------------------------------------------------------------------
 * Output sink
 * ---------------------------------------------------------------------- */

typedef struct {
	uint8_t mode; /* luaext_output_mode */
	smart_str buf;
	zval callback;

	/*
	 * The callback resolved once, at construction. Dispatching through the
	 * cached entry skips re-resolving the callable on every chunk -- the same
	 * treatment luaext_phpcall gives every registered callable. The zval above
	 * stays: it is the "does a callback exist" test and the GC's view, and both
	 * it and this cache are handed to the cycle collector.
	 */
	zend_fcall_info_cache fcc;

	/*
	 * Two counters because they answer two different questions. `written` is
	 * the refillable budget Limits::$outputBytes judges -- takeOutput()
	 * resets it, handing the bytes' budget back with the bytes. `emitted` is
	 * the lifetime total stats()->outputBytes reports, and nothing resets
	 * it: a stat a drain could zero would erase the script's history from
	 * the very snapshot a host bills from.
	 */
	size_t written;
	size_t emitted;

	size_t limit;
	size_t chunk;
	bool truncated;

	/* Whether the last refused buffer growth was PHP's memory_limit (true) or
	 * the sandbox's own budget, so the error names the limit that said no. */
	bool refused_by_host;

	/*
	 * Which stream the bytes currently buffered came from. A write on the other
	 * channel flushes first, so one chunk handed to the host never mixes the
	 * two -- $isStderr describes the whole chunk or it describes nothing.
	 */
	bool buffered_is_stderr;
} luaext_output;

/* -------------------------------------------------------------------------
 * Deferred releases
 *
 * PHP references a Lua finaliser must not drop where it stands, because doing
 * so can run a __destruct that re-enters the collecting state. See
 * luaext_defer.h.
 * ---------------------------------------------------------------------- */

typedef enum {
	LUAEXT_DEFER_ZVAL,
	LUAEXT_DEFER_FCC,
} luaext_defer_kind;

typedef struct {
	luaext_defer_kind kind;

	union {
		zval value;
		zend_fcall_info_cache fcc;
	} as;

	/* Bytes charged against the sandbox budget for keeping this item alive.
	 * Discharged by the drain (a callback window's or the outermost one), once the
	 * object is really released. */
	size_t charge;
} luaext_defer_item;

typedef struct {
	luaext_defer_item *items; /* pemalloc'd; __gc outlives the request allocator */
	size_t count;
	size_t capacity;
} luaext_deferred;

/* -------------------------------------------------------------------------
 * Sandbox
 * ---------------------------------------------------------------------- */

/*
 * Where a sandbox is in its construction. Nothing from outside enters before it is
 * complete (every public method and every handle goes through the guards in
 * luaext_sandbox.h), so a constructor that fails has no call open to tear down.
 */
typedef enum {
	/* Not constructed (zero-initialised): also what a constructor that failed before the
	 * interpreter existed goes back to, so the object can be constructed again. */
	LUAEXT_CONSTRUCTION_NEW = 0,
	/* The constructor is running; host code it runs (an autoloader) is refused entry. */
	LUAEXT_CONSTRUCTION_RUNNING,
	LUAEXT_CONSTRUCTION_DONE,
} luaext_construction_state;

struct luaext_sandbox {
	/*
	 * Must stay first: every lua_State's extra space holds a luaext_sandbox *,
	 * and the patched interpreter reads it as a luaext_irq * (see
	 * luaext_lua_hooks.h) without knowing this struct's layout.
	 */
	luaext_irq irq;

	lua_State *L;
	uint64_t seed;
	luaext_alloc alloc;
	luaext_policy policy;

	/* Non-NULL only while a limit is armed. Shared with the watchdog thread. */
	luaext_watch_slot *slot;

	/* The state currently executing, tracked so a resume interrupts the
	 * innermost coroutine rather than the main thread. */
	lua_State *running_L;

	int in_lua; /* nesting depth of calls into Lua */

	/*
	 * The Fiber (EG(active_fiber); NULL is the main program) that made the
	 * innermost open entry into Lua, meaningful only while in_lua > 0. Only
	 * that Fiber may enter again, because a callback that suspends leaves its
	 * Lua and C frames open on its own stack, and a second Fiber working the
	 * same lua_State on top of them would be unwound into out of order.
	 *
	 * An address that is compared and never dereferenced. An abandoned entry
	 * (a bailout skips luaext_timers_leave_lua; exit() unwinds and does not) leaves it, with
	 * in_lua, standing, and the Fiber it names may be freed by then; the stale
	 * value can only match a new Fiber allocated at the same address, and
	 * in_lua above zero already marks that state as abandoned.
	 */
	const void *lua_fiber;

	/*
	 * Finalisers are deferred (the collector itself keeps running, vendored
	 * patch 0015) whenever in_lua is zero, whenever a host callback has paused
	 * the clocks, and whenever any host frame is open (in_php or in_host_service
	 * above zero, billHostTime or not), so a script finaliser can only run where
	 * the limits can stop it and in the outermost window, whose latch it sets.
	 */
	bool gc_parked;
	/* Set when luaext_finalizers_deferred refuses a queued finaliser because
	 * gc_parked. A callback's result push clears it just before its protected
	 * call, reads it just after (nothing that runs script code lies between,
	 * so no other frame can touch it) and clears it again. */
	bool finalizers_refused;
	/* The collector was refused a queued finaliser (luaext_finalizers_deferred
	 * answered yes) or was mid-cycle when the window came, so the next callback
	 * return that is allowed to run them tries again. Set by every refusal,
	 * cleared when the queue has been run (or left on purpose). */
	bool finalizers_awaiting_window;
	/* The same refusal, noted for the finalisers of the extension's own that may run
	 * inside a host frame (luaext_finalizers_run_host_only): set with the flag above,
	 * cleared when they have been run, so the question is asked once per refusal and
	 * not at every callback return. */
	bool host_finalizers_awaiting;
	int in_php; /* nesting depth of callbacks out to PHP */

	/* Depth of FileSystem and module-resolver calls: host frames that are not
	 * callbacks (they do not count against the callback depth limit) but can
	 * re-enter the sandbox just the same. */
	int in_host_service;

	/*
	 * Depth of open nested luaext_fatal_scope frames: entries into Lua made while
	 * another call was already running. Each swaps the fatal latch, so a finaliser
	 * of the outer script that ran inside one would latch its fatal on that nested
	 * call, where the host can catch it. Counted here because a nested entry made
	 * from host code that is not a callback frame (a destructor the engine runs
	 * mid-construction) raises neither in_php nor in_host_service.
	 */
	int nested_scope_depth;

	/*
	 * Depth of public methods entered while a call into Lua was already running
	 * (luaext_entry_gate_install): every way host PHP re-enters the sandbox, whether
	 * or not the method opens a fatal scope or counts as a host frame. Finalisers wait
	 * while it is above zero.
	 */
	int host_entry_depth;

	/* Finalisers the collector has been allowed to start, for the one caller that must
	 * know whether any ran inside a protected call (luaext_pcall_internal). */
	uint64_t finalizer_starts;

	/*
	 * Raising a Lua error longjmps past C cleanup, so it is only safe where no
	 * frame holds an unreleased zval. Debug builds assert this is zero before
	 * raising.
	 */
	int no_raise_depth;

	/* The first fatal breach of the current call; see luaext_fatal_latch. */
	luaext_fatal_latch fatal;

	uint32_t co_live;
	uint32_t co_depth;
	uint32_t co_peak_depth;

	/* The call-scope sweep is closing this call's coroutines; creating new ones
	 * is refused for the duration. See luaext_corolib_sweep(). */
	bool co_sweeping;

	/* The call-scope sweep is closing this call's file handles; opening new
	 * ones is refused for the duration. See luaext_vfs_sweep(). */
	bool vfs_sweeping;

	/* PHP references waiting to be released somewhere the collector is not
	 * running. See luaext_defer.h. */
	luaext_deferred deferred;

	/*
	 * The host's FileSystem, owned rather than borrowed from config_zv, and
	 * whether it can seek. See luaext_vfs.h.
	 */
	zval filesystem_zv;
	bool vfs_ranged;

	/* Backend calls made by the CALL in progress. VfsQuota::$maxOperations
	 * bounds one call's demand on the host, not the sandbox's lifetime, so this
	 * resets at every outermost entry. */
	uint32_t vfs_ops_this_call;

	/*
	 * Handles the script currently holds open, and the bytes they are buffering
	 * between them.
	 *
	 * A handle counts as open until it is closed or the call ends, NOT until the
	 * collector gets to it: an unclosed file is an open file, and letting a
	 * dropped handle stop counting would make VfsQuota::$maxOpenHandles describe
	 * how promptly Lua collects rather than how many files a script may hold.
	 */
	uint32_t vfs_open_handles;
	size_t vfs_buffered_bytes;

	/*
	 * Files the backend holds, for VfsQuota::$maxFiles.
	 *
	 * Counted once on the first creation and maintained from there, rather than
	 * recounted per create: counting means walking the namespace through the
	 * backend, and paying for that on every new file would make the quota cost
	 * more than the operation it bounds.
	 */
	uint32_t vfs_file_count;
	bool vfs_file_count_known;

	/* Ranged handles that hold a slot for a file not yet created. A recount
	 * cannot see them, so it adds them back. */
	uint32_t vfs_live_ghosts;

	/*
	 * The host's ModuleResolver and the search patterns require() walks, owned
	 * rather than borrowed from config_zv -- same rule as filesystem_zv.
	 */
	zval module_resolver_zv;
	zval module_paths_zv;

	/* Nesting depth of require() calls in flight, for maxRequireDepth. */
	uint32_t require_depth;

	luaext_construction_state construction;
	bool allow_pause;
	bool closed;
	bool panicked;

	/* Captured at construction; other threads may only call interrupt(). */
	uintptr_t owner_thread;

	luaext_output out;
	luaext_vfs *vfs;
	luaext_modules *modules;
	luaext_profiler *profiler;

	/* Classes registered with registerClass(); see luaext_proxy.h. */
	luaext_proxy_class *proxy_classes;

	/*
	 * Registrations unregister() retired while proxies still dispatch through
	 * them: their metatables' closures reference the records through a
	 * registration number, so a record lives until its last proxy dies. The
	 * class table's own closures hold a number that stopped resolving at
	 * retirement and refuse by themselves. Only luaext_proxy_find() forgets a
	 * retired class.
	 */
	luaext_proxy_class *proxy_retired;

	/*
	 * Registration number -> record, for the numbers dispatch closures
	 * capture (see luaext_proxy.h). Persistent, created on the first number
	 * and destroyed with the records, after the Lua state is closed and
	 * nothing can call in. `proxy_next_number` only rises and is never reset,
	 * so a number is never reused.
	 */
	HashTable *proxy_registrations;
	uint64_t proxy_next_number;

	/*
	 * Every live proxy's payload, so get_gc can show the collector the PHP
	 * objects the interpreter holds and stats() can report the count. The
	 * list OWNS each payload (pemalloc'd, outside the Lua heap): an entry is
	 * removed and freed by __gc or a strip, and what neither reached is freed
	 * at close, so no entry can outlive its memory.
	 */
	luaext_proxy_ud **proxy_gc_items;
	size_t proxy_gc_count;
	size_t proxy_gc_cap;

	/* Entries of the ledger above; every one is released at close. */
	luaext_owned *owned_head;

	/* What every released file handle points at; never written. */
	luaext_vfs_resources vfs_dead_resources;

	/*
	 * Global names claimed by register* calls, so no registration can ever
	 * silently overwrite another. Lazily created; pemalloc'd like the proxy
	 * registry since it is freed on the close path.
	 */
	HashTable *claimed_globals;

	/* Keeps the FileSystem, ModuleResolver and output callback alive. */
	zval config_zv;

	/*
	 * Slots in the registry refs table. Released slots are reused: a
	 * long-lived worker sandbox would otherwise walk next_ref to INT_MAX.
	 */
	int next_ref;
	int *ref_freelist;
	uint32_t ref_freelist_len;
	uint32_t ref_freelist_cap;

	/*
	 * The one argument pointer the interpreter-side trampoline currently being
	 * called under a host lua_pcall will accept. See luaext_internal_arm().
	 */
	const void *internal_call_token;

	/* Reported by stats(). */
	uint64_t lua_calls_in;
	uint64_t php_calls_out;

	/*
	 * Bytes the last failed host callback's converted arguments were billed,
	 * recorded just before they are discharged so luaext_error_raise_from_exception()
	 * can charge them again to the exception whose trace now pins them. Read and
	 * cleared by that raise; zero everywhere else.
	 */
	size_t failed_call_argument_bytes;
	uint64_t gc_collections;
	uint64_t modules_loaded;
	uint64_t cached_chunks;
	uint64_t vfs_operations;
	uint64_t vfs_bytes;

	/*
	 * Time inside host crossings, split the way the counters above split them:
	 * php_* covers calls out to PHP (registered callables, the output callback,
	 * the module resolver), vfs_* covers FileSystem backend calls. Outermost
	 * spans only, which is what the depths guard: a crossing that re-enters Lua
	 * and crosses again is already inside the first span's measurement.
	 */
	uint64_t php_time_wall_ns;
	uint64_t php_time_cpu_ns;
	uint64_t vfs_time_wall_ns;
	uint64_t vfs_time_cpu_ns;
	uint32_t php_span_depth;
	uint32_t vfs_span_depth;

	/* Per-thread live list in module globals, swept at RSHUTDOWN. */
	luaext_sandbox *live_next;
	luaext_sandbox *live_prev;

	zend_object std; /* must stay last */
};

_Static_assert(offsetof(struct luaext_sandbox, irq) == 0,
			   "luaext_irq must be the first member: the vendored Lua hooks cast the "
			   "extra-space pointer straight to luaext_irq *");

static zend_always_inline luaext_sandbox *luaext_sandbox_from_obj(zend_object *obj)
{
	return (luaext_sandbox *)((char *)obj - offsetof(struct luaext_sandbox, std));
}

#define Z_LUAEXT_SANDBOX_P(zv) luaext_sandbox_from_obj(Z_OBJ_P(zv))

/* Reads the owning sandbox out of any state's extra space, main or coroutine. */
#define LUAEXT_SB(L) (*(luaext_sandbox **)lua_getextraspace(L))

/*
 * Authorising the calls a host helper makes to its own trampolines.
 *
 * Some host helpers run their allocating half as a light C function under
 * lua_pcall and hand it a pointer to their own context. That function is a
 * value in the interpreter like any other, and its argument is trusted, so it
 * must run only when the helper that pushed it is the one calling it. The
 * helper records the context pointer it is about to pass in the sandbox
 * (luaext_internal_arm), the trampoline refuses unless its argument is exactly
 * that pointer (LUAEXT_INTERNAL_ONLY), and the helper puts the previous record
 * back afterwards (luaext_internal_disarm). The previous record is restored
 * rather than cleared because the trampoline's own work can run a nested
 * helper. The check is made on entry, so a nested record never affects it.
 *
 * What this relies on: the token is a pointer no script can obtain as a light
 * userdata, and it is armed only for the duration of the helper's own
 * lua_pcall. Getting the function (getinfo and getlocal are blind to C frames)
 * is not enough to call it, and a light userdata the script does hold
 * (debug.upvalueid) is some other address.
 */
static zend_always_inline const void *luaext_internal_arm(luaext_sandbox *sandbox,
														  const void *token)
{
	const void *previous = sandbox->internal_call_token;

	sandbox->internal_call_token = token;

	return previous;
}

static zend_always_inline void luaext_internal_disarm(luaext_sandbox *sandbox, const void *previous)
{
	sandbox->internal_call_token = previous;
}

static zend_always_inline bool luaext_internal_authorised(lua_State *L, int index)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);

	return sandbox != NULL && sandbox->internal_call_token != NULL &&
		   lua_islightuserdata(L, index) &&
		   lua_touserdata(L, index) == sandbox->internal_call_token;
}

/* First statement of a trampoline: refuse unless `index` carries the armed token. */
#define LUAEXT_INTERNAL_ONLY(L, index)                                                             \
	do {                                                                                           \
		if (!luaext_internal_authorised((L), (index))) {                                           \
			lua_pushliteral((L), "luaext: an internal function, not callable from a script");      \
			return lua_error(L);                                                                   \
		}                                                                                          \
	} while (0)

/* -------------------------------------------------------------------------
 * LuaFunction handle
 * ---------------------------------------------------------------------- */

typedef struct {
	zval sandbox_zv;
	int ref; /* slot in the registry refs table, or -1 once invalidated */
	zend_object std;
} luaext_function_obj;

static zend_always_inline luaext_function_obj *luaext_function_from_obj(zend_object *obj)
{
	return (luaext_function_obj *)((char *)obj - offsetof(luaext_function_obj, std));
}

#define Z_LUAEXT_FUNCTION_P(zv) luaext_function_from_obj(Z_OBJ_P(zv))

#endif /* LUAEXT_TYPES_H */
