/*
 * luaext — memory accounting.
 *
 * Every byte a script can cause to be allocated passes through here, whether
 * Lua allocated it or the host did on the script's behalf. That is what makes
 * Limits::$memoryBytes a real ceiling rather than a number in a struct.
 */

#ifndef LUAEXT_ALLOC_H
#define LUAEXT_ALLOC_H

#include "luaext_types.h"

/*
 * The lua_Alloc handed to lua_newstate. `ud` is the owning luaext_sandbox.
 *
 * Refuses any request that would push usage + charged past the limit, which
 * Lua reports to the script as a memory error. Backed by malloc, not the Zend
 * allocator: a sandbox may outlive the request that built it in a worker SAPI.
 *
 * Named for what it is rather than luaext_alloc, which is the accounting
 * struct in luaext_types.h.
 */
void *luaext_lua_alloc(void *ud, void *ptr, size_t osize, size_t nsize);

/*
 * Bill bytes the sandbox holds outside the Lua heap — VFS file buffers, the
 * output buffer — against the same ceiling.
 *
 * These are invisible to lua_Alloc, so without this a script could exhaust
 * host memory through the filesystem or by printing while staying comfortably
 * inside its Lua budget.
 *
 * Returns false when the charge would exceed the limit, in which case nothing
 * is charged and the caller must fail the operation rather than proceed.
 */
bool luaext_alloc_charge(luaext_sandbox *sandbox, size_t bytes);

/* Whether ZendMM can take `demand` more bytes without tripping PHP's own
 * memory_limit. Lets host-side work refuse cleanly instead of dying on the
 * fatal an emalloc past the limit raises. */
bool luaext_alloc_host_headroom(size_t demand);

/* Names the limit that refused an allocation, for the error that says so: PHP's
 * memory_limit when `host_refused`, else the sandbox's own memory budget. One
 * wording for every site, so no refusal blames the wrong limit. The result is a
 * static string. */
const char *luaext_alloc_refusal_name(bool host_refused);

/*
 * Bill bytes that exist already or must exist, whatever the ceiling says: the
 * charge may take the ledger over the limit, and the next ordinary allocation
 * then meets it. For the one case where refusing would hide something, an error
 * on its way to the script or the host. Given back with luaext_alloc_discharge().
 */
void luaext_alloc_charge_over(luaext_sandbox *sandbox, size_t bytes);

/*
 * Whether the ledger is within an eighth of the ceiling and has grown by a sixteenth
 * of it since the last collection pressure asked for. A limit of zero is never
 * under pressure. Asked by the code that makes error values, which are billed
 * past the limit rather than refused: it collects first, so garbage errors
 * waiting on their finalisers give their bill back instead of piling up against
 * the limit.
 */
bool luaext_alloc_under_pressure(luaext_sandbox *sandbox);

/*
 * Whether `bytes` more still leave the ledger at or below the line the pressure
 * test uses (an eighth of the limit is kept free). A limit of zero always does.
 * Asked before a retained host exception is charged, so the objects an error can
 * keep never fill the budget to its last byte and leave nothing for the errors
 * that follow.
 */
bool luaext_alloc_within_reserve(const luaext_sandbox *sandbox, size_t bytes);

/* The two places that ask whether PHP's memory is short; each has its own floor. */
typedef enum {
	LUAEXT_HOST_PRESSURE_WINDOW = 0, /* a host callback's return */
	LUAEXT_HOST_PRESSURE_RETURN = 1, /* the outermost call's return */
} luaext_host_pressure_site;

/*
 * Whether PHP's own memory is short: a limit is set, real usage
 * (zend_memory_usage(true)) is within the larger of 4 MiB and an eighth of it, and
 * used bytes (zend_memory_usage(false)) have grown by a sixteenth of it above a floor.
 * The floor follows used bytes down and is set by luaext_alloc_host_pressure_collected(),
 * after the drain that follows a collection, so the objects the collection released
 * are not counted as growth. Asked once, at the top of the callback window, before
 * the queue that already exists is drained, so the window can make one collection the
 * drain alone would have made unnecessary. Makes no ZendMM collection of its own and changes nothing but the floor.
 */
bool luaext_alloc_host_under_pressure(luaext_sandbox *sandbox, luaext_host_pressure_site site);

/* Set the floor of `site` to PHP's used bytes now. */
void luaext_alloc_host_pressure_collected(luaext_sandbox *sandbox, luaext_host_pressure_site site);

/*
 * The bytes the ceiling is raised by for one run of waiting finalisers, at the start
 * of a call whose sandbox the finalisers' own garbage has filled.
 */
#define LUAEXT_ALLOC_RECOVERY_RESERVE ((size_t)64 * 1024)

/*
 * Whether the ledger stands above the line the pressure test uses (an eighth of the
 * limit is kept free). A plain comparison with no memory of earlier asks, unlike
 * luaext_alloc_under_pressure(); a limit of zero never does.
 */
bool luaext_alloc_above_reserve_line(const luaext_sandbox *sandbox);

/*
 * Raise the ceiling by LUAEXT_ALLOC_RECOVERY_RESERVE until luaext_alloc_recovery_end(),
 * and say whether it was raised. Refused (false, nothing changed) when there is no
 * limit, a raise is already open, or the ledger already stands past the limit by more
 * than the reserve. The ceiling during the run is the limit plus the reserve, an
 * absolute line and not a grant that stacks: whatever a finaliser keeps, the ledger
 * never stands above it, so a script that kept the reserve (data a finaliser made and
 * holds) gains no second one and only refuses its own later allocations, and nothing
 * is ever added to the ceiling that later code sees. The caller calls
 * luaext_alloc_recovery_end() on every path out when this answers true.
 */
bool luaext_alloc_recovery_begin(luaext_sandbox *sandbox);

/* Put the ceiling back. The ledger may stand above it afterwards; allocations then
 * refuse until it falls, as after Sandbox::setLimits() lowers the limit. */
void luaext_alloc_recovery_end(luaext_sandbox *sandbox);

/* Record the ledger's size after a collection that really ran, for the pressure test. */
void luaext_alloc_pressure_collected(luaext_sandbox *sandbox);

/* Release bytes previously charged. Never called with more than is charged. */
void luaext_alloc_discharge(luaext_sandbox *sandbox, size_t bytes);

/* Live bytes: Lua heap plus host-side charges. */
size_t luaext_alloc_usage(const luaext_sandbox *sandbox);

/* Growth requests refused so far; compare before and after a call to learn
 * whether the allocator, rather than some other limit, caused its failure. */
size_t luaext_alloc_refusals(const luaext_sandbox *sandbox);

/* Highest value luaext_alloc_usage() has reached. */
size_t luaext_alloc_peak(const luaext_sandbox *sandbox);

/*
 * Change the ceiling at runtime (Sandbox::setLimits). Zero lifts it.
 *
 * Lowering below current usage is allowed and does not retroactively fail:
 * the next allocation that would grow the heap is refused instead, which is
 * the only point at which refusing is safe.
 */
void luaext_alloc_set_limit(luaext_sandbox *sandbox, size_t limit);

/*
 * Re-tune the collector for how close the sandbox is to its ceiling.
 *
 * Lua 5.5 replaced the old LUA_GCSETPAUSE/LUA_GCSETSTEPMUL calls with
 * LUA_GCPARAM, so this is written against the new API rather than ported.
 * Called from the allocator as usage moves; collecting harder as a script
 * approaches its limit is what stops a recoverable peak from becoming a
 * memory error.
 */
void luaext_alloc_tune_gc(luaext_sandbox *sandbox);

#endif /* LUAEXT_ALLOC_H */
