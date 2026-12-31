/*
 * luaext — the bridge to the host's FileSystem. See luaext_vfs.h for the rules.
 */

#include "luaext_vfs.h"

#include "luaext_alloc.h"
#include "luaext_defer.h"
#include "luaext_error.h"
#include "luaext_timers.h"
#include "luaext_vfs_path.h"

#include <lauxlib.h>
#include <lua.h>

#include <Zend/zend_exceptions.h>
#include <Zend/zend_interfaces.h>
#include <Zend/zend_object_handlers.h>

#include <string.h>

bool luaext_vfs_available(const luaext_sandbox *sandbox)
{
	return sandbox != NULL && Z_TYPE(sandbox->filesystem_zv) == IS_OBJECT;
}

bool luaext_vfs_writable(const luaext_sandbox *sandbox)
{
	return luaext_vfs_available(sandbox) && luaext_has_cap(&sandbox->policy, LUAEXT_CAP_VFS_WRITE);
}

/* Same shape as the output sink's property reader: the config object is a
 * strict-properties final class, so a miss here is a build error rather than a
 * runtime condition. */
static zval *luaext_vfs_property(zval *config, const char *name)
{
	if (config == NULL || Z_TYPE_P(config) != IS_OBJECT) {
		return NULL;
	}

	return zend_read_property(luaext_ce_sandbox_config, Z_OBJ_P(config), name, strlen(name), 1,
							  NULL);
}

bool luaext_vfs_init_from_config(luaext_sandbox *sandbox, zval *config)
{
	return luaext_vfs_init(sandbox, luaext_vfs_property(config, "filesystem"));
}

bool luaext_vfs_init(luaext_sandbox *sandbox, zval *filesystem)
{
	ZVAL_UNDEF(&sandbox->filesystem_zv);
	sandbox->vfs_ranged = false;
	sandbox->vfs_ops_this_call = 0;

	if (filesystem == NULL || Z_TYPE_P(filesystem) != IS_OBJECT) {
		return true;
	}

	if (!luaext_has_cap(&sandbox->policy, LUAEXT_CAP_VFS)) {
		/* Configured but not granted. Not an error -- luaext_config_check()
		 * already refuses the reverse -- and simply nothing is attached. */
		return true;
	}

	ZVAL_COPY(&sandbox->filesystem_zv, filesystem);

	/*
	 * Asked once at construction rather than per call. Whether the backend can
	 * seek decides between streaming and whole-file buffering for the sandbox's
	 * whole life; re-deriving it on every read would let a backend answer
	 * differently over time, which no caller here is prepared for.
	 */
	sandbox->vfs_ranged =
		instanceof_function(Z_OBJCE(sandbox->filesystem_zv), luaext_ce_ranged_file_system) != 0;

	return true;
}

void luaext_vfs_shutdown(luaext_sandbox *sandbox)
{
	if (sandbox == NULL) {
		return;
	}

	/* Queued, not released: it may be the last reference to the backend, and its destructor
	 * runs in the last drain (see luaext_output_shutdown). */
	if (Z_TYPE(sandbox->filesystem_zv) == IS_OBJECT) {
		luaext_defer_zval(sandbox, &sandbox->filesystem_zv);
	}

	ZVAL_UNDEF(&sandbox->filesystem_zv);
	sandbox->vfs_ranged = false;
}

void luaext_vfs_begin_call(luaext_sandbox *sandbox)
{
	if (sandbox != NULL) {
		sandbox->vfs_ops_this_call = 0;
	}
}

bool luaext_vfs_charge_operation(lua_State *L, luaext_sandbox *sandbox)
{
	uint32_t cap = sandbox->policy.vfs_quota.max_operations;

	/* The quota counts the attempt; the published stat does not. The refused
	 * operation never reaches the backend, and vfsOperations is documented as
	 * what crossed into it -- so it is incremented only past this gate. */
	sandbox->vfs_ops_this_call++;

	if (cap != 0 && sandbox->vfs_ops_this_call > cap) {
		/*
		 * Fatal rather than `nil, message`. A script that could catch this
		 * would call again, and the quota exists to bound how much host work one
		 * script call can demand -- a bound a script may decline is not one.
		 */
		luaext_error_raise(L, LUAEXT_ERR_VFS, true,
						   "This call has already made %u filesystem operation(s), which is its "
						   "VfsQuota::$maxOperations",
						   (unsigned int)cap);
		return false;
	}

	sandbox->vfs_operations++;

	return true;
}

/*
 * The body of luaext_vfs_call, with charging made optional.
 *
 * The quota exists to bound what a SCRIPT can demand of the host. The file-count
 * walk is not that: it is this layer's own bookkeeping, run once per sandbox and
 * again whenever the count sits at the cap, to answer a question the script never
 * asked. Charging it per crossing would make creating a file spend a budget the
 * script cannot see, and -- worse -- would put a raising call inside a loop that
 * holds zvals, so exhausting the quota mid-walk would longjmp past every dtor in
 * it. A recount is instead BILLED after the walk (see luaext_vfs_charge_new_file),
 * where nothing is held.
 */
static luaext_vfs_result luaext_vfs_call_maybe_charged(lua_State *L, luaext_sandbox *sandbox,
													   const char *method, uint32_t argc,
													   zval *args, zval *result,
													   zend_string **refusal, bool charge)
{
	zend_function *fn;
	luaext_host_crossing crossing;
	luaext_host_span host_span;
	luaext_watch_reading way_out_storage;
	luaext_watch_reading way_back_storage;
	const luaext_watch_reading *way_out;
	const luaext_watch_reading *way_back;
	uint8_t pause_mask;
	bool billed_wall;

	ZVAL_UNDEF(result);

	if (refusal != NULL) {
		*refusal = NULL;
	}

	if (!luaext_vfs_available(sandbox)) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
						   "This sandbox has no filesystem: SandboxConfig::$filesystem is null");
		return LUAEXT_VFS_FAILED;
	}

	if (charge && !luaext_vfs_charge_operation(L, sandbox)) {
		return LUAEXT_VFS_FAILED;
	}

	/* Still counted for SandboxStats::$vfsOperations either way: the host really
	 * did make the call, whoever asked for it. */
	if (!charge) {
		sandbox->vfs_operations++;
	}

	/*
	 * The wall clock pauses across a backend call unless the host asked for it
	 * to be billed. CPU is billed either way and deliberately: the backend runs
	 * on this thread, so its CPU IS the script's, and billing more rather than
	 * less is the safe direction. See SECURITY.md on what a hanging backend
	 * costs when billWallTime is left off.
	 */
	billed_wall = sandbox->policy.vfs_quota.bill_wall_time;

	/* One reading of the way out serves the wall pause and the start of the span;
	 * the method lookup below is all that runs between them. */
	pause_mask = billed_wall ? (uint8_t)0 : (uint8_t)LUAEXT_TIMER_WALL;
	way_out =
		luaext_timers_way_out(sandbox, &sandbox->vfs_span_depth, pause_mask, &way_out_storage);
	luaext_timers_crossing_begin_at(sandbox, pause_mask, &crossing, way_out);

	/*
	 * Looked up and called directly rather than through zend_call_method(),
	 * which caps at two arguments -- RangedFileSystem::readRange() takes three.
	 * The interface guarantees the method exists, so a miss is a build-time
	 * mistake here rather than a runtime condition, but it is still checked: a
	 * null dereference is a worse way to learn about it.
	 */
	/*
	 * Lowercased, because that is how a class's function_table is keyed. Without
	 * it every single-word method resolves and every camelCase one does not --
	 * exists() and read() would work while readRange() reported a FileSystem
	 * that "does not implement" a method it plainly does.
	 *
	 * _lc() rather than lowering a zend_string ourselves: it hashes the name
	 * case-insensitively straight off the C string, so this allocates nothing at
	 * all. Any code that lowers a zend_string with zend_string_tolower_ex() must
	 * release both strings: that call does not take ownership of its argument,
	 * so releasing only its result frees the copy and leaks the original.
	 */
	fn = zend_hash_str_find_ptr_lc(&Z_OBJCE(sandbox->filesystem_zv)->function_table, method,
								   strlen(method));

	if (fn == NULL) {
		luaext_timers_crossing_end(sandbox, &crossing);

		luaext_error_raise(L, LUAEXT_ERR_VFS, false,
						   "The configured FileSystem does not implement %s()", method);
		return LUAEXT_VFS_FAILED;
	}

	luaext_timers_span_begin(sandbox, &sandbox->vfs_span_depth, &host_span, way_out);

	/* A host frame: finalisers wait until it has returned (luaext_finalizers_deferred). */
	sandbox->in_host_service++;
	zend_call_known_instance_method(fn, Z_OBJ(sandbox->filesystem_zv), result, argc, args);
	sandbox->in_host_service--;

	/* The way back: the end of the span and the reopen share one reading. */
	way_back = luaext_timers_way_back(sandbox, &host_span, &way_back_storage);
	luaext_timers_span_end(sandbox, &sandbox->vfs_span_depth, &host_span, way_back,
						   &sandbox->vfs_time_wall_ns, &sandbox->vfs_time_cpu_ns);

	/* Whatever the method left paused reopens, whether it returned or threw. */
	luaext_timers_crossing_end_at(sandbox, &crossing, way_back);

	if (!EG(exception)) {
		return LUAEXT_VFS_OK;
	}

	/*
	 * An exact allowlist, never a catch-all. A VfsError is the backend saying
	 * something a script is entitled to hear and handle -- not found, refused,
	 * out of space -- and becomes `nil, message`. Everything else is the host
	 * failing: a database down, a bug, an assertion. Converting those into a
	 * script-visible nil would let a script probe for outages and swallow them,
	 * and would hide a real fault from the caller who could act on it.
	 */
	if (instanceof_function(EG(exception)->ce, luaext_ce_vfs_error)) {
		if (refusal != NULL) {
			zval scratch;
			zval *message;

			/*
			 * The RETURN VALUE, not the scratch zval. zend_read_property_ex only
			 * writes through its last argument for properties it has to
			 * materialise; for an ordinary declared property -- which
			 * Exception::$message is -- it hands back a pointer to the property
			 * itself and leaves the scratch untouched. Reading the scratch left
			 * every refusal looking like it carried no message, which sent it
			 * down the host-failure path and turned a `nil, message` a script
			 * should have handled into an uncatchable error.
			 */
			ZVAL_UNDEF(&scratch);
			message = zend_read_property_ex(zend_get_exception_base(EG(exception)), EG(exception),
											ZSTR_KNOWN(ZEND_STR_MESSAGE), 1, &scratch);

			if (message != NULL && Z_TYPE_P(message) == IS_STRING) {
				*refusal = zend_string_copy(Z_STR_P(message));
			}

			zval_ptr_dtor(&scratch);
		}

		(void)luaext_error_drain_pending(sandbox);

		if (Z_TYPE_P(result) != IS_UNDEF) {
			luaext_host_zval_release(sandbox, result);
			ZVAL_UNDEF(result);
			(void)luaext_error_drain_pending(sandbox);
		}

		/*
		 * A destructor that ran here asked for an exit or threw something the
		 * script may not handle: the operation failed, and the script gets no
		 * refusal to go on with.
		 */
		if (EG(exception) != NULL) {
			if (refusal != NULL && *refusal != NULL) {
				zend_string_release(*refusal);
				*refusal = NULL;
			}

			return LUAEXT_VFS_FAILED;
		}

		return LUAEXT_VFS_REFUSED;
	}

	/*
	 * Left pending, not converted. luaext_phpcall.c already owns the rule that a
	 * host exception reaches the caller as the class it threw rather than as a
	 * degraded string, and the same applies here -- the exception travels back
	 * through the boundary intact.
	 */
	if (Z_TYPE_P(result) != IS_UNDEF) {
		luaext_host_zval_release(sandbox, result);
		ZVAL_UNDEF(result);
	}

	return LUAEXT_VFS_FAILED;
}

luaext_vfs_result luaext_vfs_call(lua_State *L, luaext_sandbox *sandbox, const char *method,
								  uint32_t argc, zval *args, zval *result, zend_string **refusal)
{
	return luaext_vfs_call_maybe_charged(L, sandbox, method, argc, args, result, refusal, true);
}

bool luaext_vfs_range_verdict(const luaext_sandbox *sandbox, lua_Integer offset, lua_Integer length,
							  uint64_t *end_position, char *reason, size_t reason_size)
{
	uint64_t end;
	size_t max_file = sandbox->policy.vfs_quota.max_file_bytes;

	/*
	 * Both signed, both chosen by the script. A negative value passed onward
	 * becomes an enormous size_t at the first cast, so it is refused here rather
	 * than reinterpreted anywhere below.
	 */
	if (offset < 0) {
		snprintf(reason, reason_size, "A file offset cannot be negative (got %lld)",
				 (long long)offset);
		return false;
	}

	if (length < 0) {
		snprintf(reason, reason_size, "A byte count cannot be negative (got %lld)",
				 (long long)length);
		return false;
	}

	/*
	 * Checked BEFORE the addition is used for anything. offset + length wrapping
	 * past UINT64_MAX would produce a small number that satisfies every quota
	 * test below while describing a range that does not fit in the universe.
	 */
	if ((uint64_t)offset > UINT64_MAX - (uint64_t)length) {
		snprintf(reason, reason_size,
				 "A file range starting at %lld for %lld byte(s) does not fit in a "
				 "64-bit position",
				 (long long)offset, (long long)length);
		return false;
	}

	end = (uint64_t)offset + (uint64_t)length;

	/*
	 * Bounds every range a script asks for to ZEND_LONG_MAX: past it the
	 * (zend_long) cast turns a position into a negative integer that would
	 * reach the backend's readRange()/writeRange(). Offsets a handle advances
	 * itself (a read's `offset += produced`) do not pass through here; the ranged
	 * read refuses a reply that would carry the offset over the same bound.
	 * Also right where zend_long is 32 bits wide.
	 */
	if (end > (uint64_t)ZEND_LONG_MAX) {
		snprintf(reason, reason_size,
				 "A file range ending at %llu is past the largest position a backend "
				 "can be given (%lld)",
				 (unsigned long long)end, (long long)ZEND_LONG_MAX);
		return false;
	}

	/*
	 * The END position, not the length. A one-byte write at offset 2^40 asks the
	 * backend to hold a one terabyte file, and judging it by the single byte it
	 * carries is how a sparse write walks straight through a per-file quota.
	 */
	if (max_file != 0 && end > (uint64_t)max_file) {
		snprintf(reason, reason_size,
				 "A file range ending at byte %llu exceeds the %zu byte "
				 "VfsQuota::$maxFileBytes",
				 (unsigned long long)end, max_file);
		return false;
	}

	if (end_position != NULL) {
		*end_position = end;
	}

	return true;
}

bool luaext_vfs_check_range(lua_State *L, const luaext_sandbox *sandbox, lua_Integer offset,
							lua_Integer length, uint64_t *end_position)
{
	char reason[LUAEXT_VFS_RANGE_REASON_SIZE];

	if (!luaext_vfs_range_verdict(sandbox, offset, length, end_position, reason, sizeof(reason))) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s", reason);
		return false;
	}

	return true;
}

/*
 * A zend_string owned by Lua's collector rather than by the C frame that made
 * it.
 *
 * WHY THIS EXISTS. Everything a script does through the VFS ends in a call to
 * the backend, and every one of those calls can raise: a quota refusal, a
 * FileSystem that is gone, a method the interface promises and the class does
 * not have. luaext_error_raise() ends in lua_error(), which longjmps, and a
 * longjmp runs no cleanup whatsoever. A frame holding a string across such a
 * call leaks it, on precisely the paths that only execute when something has
 * already gone wrong.
 *
 * That is not a hazard someone might one day hit: it is easy to reproduce on
 * the refusal paths. For example, a frame that holds the canonical path of
 * io.open() leaks it on every maxOpenHandles, maxFiles and maxOperations
 * refusal, and a frame that holds the COPY of the bytes a ranged file:write()
 * hands writeRange() leaks a copy of script-sized payload on every refusal
 * (a loop writing 1 MB chunks leaks a megabyte per refusal).
 *
 * A release build does not detect this, and neither does macOS `leaks`, which
 * sees the request arena freed wholesale and calls it clean. Only PHP's debug
 * allocator reports the leak, which is why the tests that exercise these
 * refusal paths run on the debug and sanitizer legs rather than in the release
 * build.
 *
 * Handing the string to Lua ends the whole class instead of one instance of it.
 * The box lives in the calling C function's own stack frame, so an unwind of any
 * depth makes it garbage; no exit has to remember to release, and no exit added
 * later can forget to. It also costs the callers nothing to hold onto -- the box
 * is anonymous, and Lua discards the frame's leftovers when the function
 * returns.
 */
#define LUAEXT_VFS_STRING_MAGIC 0x4C585362u /* "LXSb" */

/*
 * What the userdata holds is a luaext_owned_box naming an entry on the
 * sandbox's ledger, whose payload is this struct: a script that strips the
 * metatable's __gc cannot make the held string outlive the sandbox. The box has
 * its own magic below; the payload keeps the one above.
 */
#define LUAEXT_VFS_STRING_BOX_MAGIC 0x4C585363u /* "LXSc" */

typedef struct {
	uint32_t magic;
	zend_string *held;
	/* What this box billed to the sandbox's memory ledger for `held`, so the
	 * finaliser returns exactly that and nothing else. Zero for an adopted
	 * reply (the frame already owns it) and for a box not yet filled. */
	size_t charged;
} luaext_vfs_string_ud;

/*
 * The payload behind the box at `index`, or NULL for anything else. Nothing is
 * read out of the payload until it is provably ours: a __gc runs through
 * whatever metatable the value wears at collection time, and under debugMutate
 * a script can lift this metatable out of the registry and stamp it onto any
 * userdata, so the type, the size, the box magic and the owning sandbox are
 * proved before the entry is followed and the payload's magic before it is read.
 */
static luaext_vfs_string_ud *luaext_vfs_string_at(lua_State *L, int index)
{
	const luaext_owned_box *box;
	luaext_vfs_string_ud *payload;

	if (lua_type(L, index) != LUA_TUSERDATA || lua_rawlen(L, index) != sizeof(luaext_owned_box)) {
		return NULL;
	}

	box = (const luaext_owned_box *)lua_touserdata(L, index);

	if (box == NULL || box->magic != LUAEXT_VFS_STRING_BOX_MAGIC || box->sandbox == NULL ||
		box->sandbox != LUAEXT_SB(L) || box->node == NULL) {
		return NULL;
	}

	payload = (luaext_vfs_string_ud *)box->node->payload;

	return payload != NULL && payload->magic == LUAEXT_VFS_STRING_MAGIC ? payload : NULL;
}

/* The ledger's release: the held string and its charge, then the payload. */
static void luaext_vfs_string_release_entry(luaext_sandbox *sandbox, void *entry,
											bool run_host_code)
{
	luaext_vfs_string_ud *payload = (luaext_vfs_string_ud *)entry;

	(void)run_host_code; /* a zend_string has no destructor */

	if (payload->held != NULL) {
		zend_string_release(payload->held);
	}

	if (payload->charged != 0) {
		luaext_alloc_discharge(sandbox, payload->charged);
	}

	payload->magic = 0;
	pefree(payload, 1);
}

static int luaext_vfs_string_release(lua_State *L)
{
	if (luaext_vfs_string_at(L, 1) != NULL) {
		luaext_owned_box *box = (luaext_owned_box *)lua_touserdata(L, 1);
		luaext_owned *node = box->node;

		box->node = NULL;
		luaext_owned_release(LUAEXT_SB(L), node, true);
	}

	return 0;
}

/*
 * Push the metatable every anchored-string box in this state shares.
 *
 * Its own registry key, not luaext_key_zvalmt: a metatable *is* its __gc, so
 * giving a box the closure storage's finaliser would have that __gc read a
 * zend_fcall_info_cache out of a zend_string. __metatable is false for the same
 * reason it is on the others -- a script that could read this table back could
 * replace __gc, or stamp it onto a value of its own and hand the collector a
 * pointer we never allocated.
 */
static void luaext_vfs_string_metatable(lua_State *L)
{
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_pathmt) == LUA_TTABLE) {
		return;
	}

	lua_pop(L, 1);
	lua_createtable(L, 0, 2);

	lua_pushcfunction(L, luaext_vfs_string_release);
	lua_setfield(L, -2, "__gc");

	lua_pushboolean(L, 0);
	lua_setfield(L, -2, "__metatable");

	lua_pushvalue(L, -1);
	lua_rawsetp(L, LUA_REGISTRYINDEX, &luaext_key_pathmt);
}

/*
 * Push an empty box and return it, armed and ready to be filled.
 *
 * THE ORDER IS LOAD BEARING. The box goes up empty, with its metatable, BEFORE
 * the string exists: setting a metatable that carries __gc is what marks a
 * userdata for finalisation, so doing it the other way round leaves a window in
 * which the string is owned by nothing -- which is the bug this exists to
 * prevent.
 *
 * Returns NULL, with an error raised, once the state is closing: a box built
 * then would never be collected. lua_close() sets GCSTPCLS for its whole run and
 * luaC_checkfinalizer() returns early while that bit is set, so an object created
 * inside a finaliser is never added to the finobj list and its __gc NEVER RUNS --
 * the same trap the error subsystem documents. Reaching here during close means
 * a script __gc touching the VFS, which is already torn down by then, so the
 * call had no future anyway.
 */
static ZEND_NORETURN void luaext_vfs_raise_charge_refused(lua_State *L, size_t size);

static luaext_vfs_string_ud *luaext_vfs_push_box(lua_State *L, luaext_sandbox *sandbox)
{
	luaext_vfs_string_ud *box;
	luaext_owned_box *outer;
	size_t charged;

	if (sandbox == NULL || sandbox->closed) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
						   "This sandbox is closing: its filesystem is no longer reachable");
		return NULL;
	}

	luaL_checkstack(L, 3, "luaext: no stack to hold a string for the filesystem");

	outer = (luaext_owned_box *)lua_newuserdatauv(L, sizeof(*outer), 0);
	outer->magic = LUAEXT_VFS_STRING_BOX_MAGIC;
	outer->node = NULL;
	outer->sandbox = sandbox;

	/* Metatable before the payload: a raise here leaves a box naming nothing. */
	luaext_vfs_string_metatable(L);
	lua_setmetatable(L, -2);

	/* Billed where a refusal can still raise, before the payload exists. */
	charged = luaext_owned_cost(sizeof(*box));

	if (!luaext_alloc_charge(sandbox, charged)) {
		luaext_vfs_raise_charge_refused(L, charged);
	}

	box = (luaext_vfs_string_ud *)pecalloc(1, sizeof(*box), 1);
	box->magic = LUAEXT_VFS_STRING_MAGIC;
	outer->node = luaext_owned_add(sandbox, box, luaext_vfs_string_release_entry, charged);

	return box;
}

/*
 * Charge `size` bytes for a ZendMM block about to be allocated, after asking
 * whether PHP's memory_limit can take it: an emalloc past that limit ends the
 * process instead of failing. The check comes first so a refusal charges
 * nothing.
 */
static bool luaext_vfs_charge_host_copy(luaext_sandbox *sandbox, size_t size)
{
	return luaext_alloc_host_headroom(size) && luaext_alloc_charge(sandbox, size);
}

/*
 * Try to bill `size` bytes of host memory to the sandbox's ledger for an EMPTY
 * box, recording it on the box; false when it does not fit. Lua's collector
 * sees only the ~40 byte userdata, so without this a script that writes in a
 * loop piles up megabytes of copies the budget never hears about.
 *
 * A refusal first runs one full collection and retries: boxes left by earlier
 * iterations are garbage, not live memory, and luaext_alloc_charge() never
 * collects by itself. lua_gc() answers negative inside a finaliser, where the
 * collector is stopped, and the retry is then skipped.
 *
 * `may_collect` is false for a caller that holds scratch memory: the collection
 * runs script finalisers, an interrupted one propagates its error, and the
 * longjmp would skip the caller's efree(). Such a caller calls
 * luaext_vfs_anchor_make_room() BEFORE the scratch exists instead.
 *
 * The box is still empty when a refusal is raised (held == NULL, charged == 0), so the
 * finaliser has nothing to release and nothing to discharge twice.
 */
static bool luaext_vfs_try_charge_box(lua_State *L, luaext_sandbox *sandbox,
									  luaext_vfs_string_ud *box, size_t size, bool may_collect)
{
	if (luaext_vfs_charge_host_copy(sandbox, size) ||
		(may_collect && lua_gc(L, LUA_GCCOLLECT) >= 0 &&
		 luaext_vfs_charge_host_copy(sandbox, size))) {
		box->charged = size;
		return true;
	}

	return false;
}

static ZEND_NORETURN void luaext_vfs_raise_charge_refused(lua_State *L, size_t size)
{
	luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
					   "Holding %zu more byte(s) for the filesystem does not fit in %s", size,
					   luaext_alloc_refusal_name(!luaext_alloc_host_headroom(size)));
}

zend_string *luaext_vfs_anchor_string(lua_State *L, luaext_sandbox *sandbox, const char *data,
									  size_t length)
{
	zend_string *held;

	luaext_vfs_anchor_reserve(L, sandbox);

	if (!luaext_vfs_anchor_fill(L, sandbox, data, length, &held)) {
		luaext_vfs_anchor_refused(L, length);
	}

	return held;
}

void luaext_vfs_anchor_reserve(lua_State *L, luaext_sandbox *sandbox)
{
	/* NULL only after raising, which does not return. */
	(void)luaext_vfs_push_box(L, sandbox);
}

bool luaext_vfs_anchor_fill(lua_State *L, luaext_sandbox *sandbox, const char *data, size_t length,
							zend_string **held)
{
	luaext_vfs_string_ud *box = luaext_vfs_string_at(L, -1);

	/* Charged before the copy exists; `held` and `charged` are set together
	 * with nothing that can raise between them. */
	if (!luaext_vfs_try_charge_box(L, sandbox, box, _ZSTR_STRUCT_SIZE(length), true)) {
		return false;
	}

	box->held = zend_string_init(data, length, 0);
	*held = box->held;

	return true;
}

void luaext_vfs_anchor_make_room(lua_State *L, luaext_sandbox *sandbox, size_t length)
{
	size_t size = _ZSTR_STRUCT_SIZE(length);

	/* A charge that fits is given straight back: this only asks whether a
	 * collection is needed. Nothing runs host code between here and the fill. */
	if (luaext_vfs_charge_host_copy(sandbox, size)) {
		luaext_alloc_discharge(sandbox, size);
		return;
	}

	(void)lua_gc(L, LUA_GCCOLLECT);
}

bool luaext_vfs_anchor_fill_held(lua_State *L, luaext_sandbox *sandbox, const char *data,
								 size_t length, zend_string **held)
{
	luaext_vfs_string_ud *box = luaext_vfs_string_at(L, -1);

	if (!luaext_vfs_try_charge_box(L, sandbox, box, _ZSTR_STRUCT_SIZE(length), false)) {
		return false;
	}

	box->held = zend_string_init(data, length, 0);
	*held = box->held;

	return true;
}

void luaext_vfs_anchor_refused(lua_State *L, size_t length)
{
	luaext_vfs_raise_charge_refused(L, _ZSTR_STRUCT_SIZE(length));
}

void luaext_vfs_anchor_drop(lua_State *L, luaext_sandbox *sandbox)
{
	luaext_vfs_anchor_release(L, sandbox, -1);
	lua_pop(L, 1);
}

void luaext_vfs_anchor_release(lua_State *L, luaext_sandbox *sandbox, int index)
{
	luaext_vfs_string_ud *box = luaext_vfs_string_at(L, index);

	if (box != NULL) {
		/* The held string, its charge and the entry itself, here and now, as the
		 * finaliser would: the box is dead from this call on, and what it
		 * stood for is not billed until the collector gets round to it. */
		luaext_owned_box *outer = (luaext_owned_box *)lua_touserdata(L, index);
		luaext_owned *node = outer->node;

		outer->node = NULL;
		luaext_owned_release(sandbox, node, true);
	}
}

/* The allocating half of adopt, run under lua_pcall: lua_newuserdatauv
 * refuses at Limits::$memoryBytes with a raise the C API cannot forbid, and
 * adopt's caller still owns the string it is handing over. Argument 1: the
 * sandbox, argument 2: how many boxes to push. */
static int luaext_vfs_adopt_alloc(lua_State *L)
{
	luaext_sandbox *sandbox = (luaext_sandbox *)lua_touserdata(L, 1);
	int count = (int)lua_tointeger(L, 2);
	int index;

	LUAEXT_INTERNAL_ONLY(L, 1);
	lua_settop(L, 0);

	for (index = 0; index < count; index++) {
		(void)luaext_vfs_push_box(L, sandbox);
	}

	return count;
}

/*
 * The shared body of the two adopt entry points. THE CONTRACT IS THAT NOTHING
 * STRANDS: every path that raises releases the caller's string(s) first, which
 * is the whole reason adopting exists. Once ownership has transferred, a
 * push_box that raises would strand the strings in a frame that then unwinds,
 * so every raising path must have released them first. The non-raising checks
 * run bare with a release before each refusal; the userdata allocation, which
 * can only raise, runs under lua_pcall so the refusal comes back as a status
 * instead.
 */
static void luaext_vfs_anchor_adopt_boxes(lua_State *L, luaext_sandbox *sandbox,
										  zend_string **strings, int count)
{
	int index;
	int status;

	if (sandbox == NULL || sandbox->closed) {
		for (index = 0; index < count; index++) {
			zend_string_release(strings[index]);
		}

		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
						   "This sandbox is closing: its filesystem is no longer reachable");
		return;
	}

	/* Two slots for the pcall's function and arguments, plus one per box the
	 * helper leaves behind. Checked non-raising, released before refusing. */
	if (!lua_checkstack(L, 2 + count)) {
		for (index = 0; index < count; index++) {
			zend_string_release(strings[index]);
		}

		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
						   "luaext: no stack to hold a string for the filesystem");
		return;
	}

	lua_pushcfunction(L, luaext_vfs_adopt_alloc);
	lua_pushlightuserdata(L, sandbox);
	lua_pushinteger(L, count);
	const void *armed = luaext_internal_arm(sandbox, sandbox);
	status = lua_pcall(L, 2, count, 0);
	luaext_internal_disarm(sandbox, armed);

	if (status != LUA_OK) {
		/* The refusal is already on the stack; the strings leave first, and
		 * only then does it continue unwinding. */
		for (index = 0; index < count; index++) {
			zend_string_release(strings[index]);
		}

		lua_error(L);
		return;
	}

	/* Plain assignments from here: ownership moves with nothing left that
	 * can raise between the first transfer and the last. */
	for (index = 0; index < count; index++) {
		luaext_vfs_string_ud *box = luaext_vfs_string_at(L, -count + index);

		box->held = strings[index];
	}
}

void luaext_vfs_anchor_adopt(lua_State *L, luaext_sandbox *sandbox, zend_string *string)
{
	luaext_vfs_anchor_adopt_boxes(L, sandbox, &string, 1);
}

void luaext_vfs_anchor_adopt_pair(lua_State *L, luaext_sandbox *sandbox, zend_string *first,
								  zend_string *second)
{
	zend_string *strings[2];

	strings[0] = first;
	strings[1] = second;
	luaext_vfs_anchor_adopt_boxes(L, sandbox, strings, 2);
}

/*
 * Canonicalise a script-supplied path into a zend_string the backend may see.
 *
 * The result is BORROWED: it belongs to a box on the Lua stack, and the caller
 * must neither release it nor keep it past its own return. See the box above for
 * why ownership sits there.
 *
 * The buffer is the caller's, sized from the input, because the canonical form
 * is never longer than the input plus a leading slash -- canonicalisation only
 * removes components.
 */
zend_string *luaext_vfs_path_from_lua(lua_State *L, luaext_sandbox *sandbox, int index)
{
	const char *raw;
	size_t raw_len;
	char *buffer;
	size_t out_len = 0;
	luaext_vfs_path_status status;
	luaext_vfs_string_ud *box;

	raw = luaL_checklstring(L, index, &raw_len);

	/*
	 * Bounded before allocating. A quota of zero means "no bound from the
	 * quota", so the buffer bound below is what remains, and it is the same
	 * ceiling the path module documents.
	 */
	if (raw_len > LUAEXT_VFS_PATH_MAX_INPUT) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false,
						   "A path of %zu bytes is longer than this sandbox will canonicalise",
						   raw_len);
		return NULL;
	}

	box = luaext_vfs_push_box(L, sandbox);

	if (box == NULL) {
		return NULL;
	}

	/* The collection a refused charge may need runs HERE, before the scratch
	 * exists: it runs script finalisers, and an interrupted one propagates its
	 * error with a longjmp that would skip the efree() below. The canonical form
	 * is never longer than the input. */
	luaext_vfs_anchor_make_room(L, sandbox, raw_len + 1);

	buffer = emalloc(raw_len + 2);

	status = luaext_vfs_path_canonical(raw, raw_len, buffer, raw_len + 2, &out_len,
									   sandbox->policy.vfs_quota.max_path_length,
									   sandbox->policy.vfs_quota.max_path_depth);

	if (status != LUAEXT_VFS_PATH_OK) {
		efree(buffer);

		/*
		 * Fatal rather than `nil, message`, and deliberately so for the escape
		 * case: a script probing for the root's real location learns nothing from
		 * a catchable error it can loop over. The others join it because a
		 * malformed path is a bug in the script, not a condition of the store.
		 */
		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "This path cannot be used: %s",
						   luaext_vfs_path_reason(status));
		return NULL;
	}

	/* Charged after canonicalisation succeeded and before the copy exists, and
	 * without a collection (see above). A refusal raises, which longjmps, so the
	 * scratch buffer goes first. */
	if (!luaext_vfs_try_charge_box(L, sandbox, box, _ZSTR_STRUCT_SIZE(out_len), false)) {
		efree(buffer);
		luaext_vfs_raise_charge_refused(L, _ZSTR_STRUCT_SIZE(out_len));
		return NULL;
	}

	box->held = zend_string_init(buffer, out_len, 0);
	efree(buffer);

	return box->held;
}

void luaext_vfs_path_check(lua_State *L, luaext_sandbox *sandbox, int index)
{
	const char *raw;
	size_t raw_len;
	char *buffer;
	size_t out_len = 0;
	luaext_vfs_path_status status;

	raw = luaL_checklstring(L, index, &raw_len);

	if (raw_len > LUAEXT_VFS_PATH_MAX_INPUT) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false,
						   "A path of %zu bytes is longer than this sandbox will canonicalise",
						   raw_len);
	}

	buffer = emalloc(raw_len + 2);
	status = luaext_vfs_path_canonical(raw, raw_len, buffer, raw_len + 2, &out_len,
									   sandbox->policy.vfs_quota.max_path_length,
									   sandbox->policy.vfs_quota.max_path_depth);
	efree(buffer);

	if (status != LUAEXT_VFS_PATH_OK) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "This path cannot be used: %s",
						   luaext_vfs_path_reason(status));
	}
}

void luaext_vfs_note_bytes(luaext_sandbox *sandbox, size_t bytes)
{
	sandbox->vfs_bytes += (uint64_t)bytes;
}

void luaext_vfs_note_file_removed(luaext_sandbox *sandbox)
{
	/* Only meaningful once something has counted. Before that the first
	 * creation does a full walk and sees the post-delete truth anyway. */
	if (sandbox->vfs_file_count_known && sandbox->vfs_file_count > 0) {
		sandbox->vfs_file_count--;
	}
}

void luaext_vfs_note_ghost_written(luaext_sandbox *sandbox, luaext_vfs_handle *handle,
								   bool was_ghost)
{
	if (!was_ghost) {
		return;
	}

	if (!handle->closed) {
		if (handle->slot_charged) {
			handle->slot_charged = false;

			if (sandbox->vfs_live_ghosts > 0) {
				sandbox->vfs_live_ghosts--;
			}
		}

		return;
	}

	/* The backend closed the handle during the write: release already gave the
	 * slot back, yet the file now exists. Take the slot again (over-counting is
	 * the safe side; the next recount sets it right). */
	if (sandbox->vfs_file_count_known) {
		sandbox->vfs_file_count++;
	}
}

bool luaext_vfs_probe_file(lua_State *L, luaext_sandbox *sandbox, zend_string *path, bool *is_file)
{
	zval args[1];
	zval result;
	zend_string *refusal = NULL;

	*is_file = false;

	ZVAL_STR(&args[0], path);

	/* Uncharged for the reason the file-count walk is: this is the layer's own
	 * bookkeeping, and the one charged delete/rename each call already pays
	 * bounds how often it can run. */
	if (luaext_vfs_call_maybe_charged(L, sandbox, "stat", 1, args, &result, &refusal, false) !=
		LUAEXT_VFS_OK) {
		if (refusal != NULL) {
			zend_string_release(refusal);

			return true;
		}

		return false;
	}

	if (Z_TYPE(result) == IS_OBJECT) {
		/* A directory is not a file the quota counts, so removing one gives
		 * nothing back. */
		zval *flag = zend_read_property(luaext_ce_file_stat, Z_OBJ(result), "isDirectory",
										strlen("isDirectory"), 1, NULL);

		*is_file = !(flag != NULL && Z_TYPE_P(flag) == IS_TRUE);
	}

	luaext_host_zval_release(sandbox, &result);

	return true;
}

/* -------------------------------------------------------------------------
 * Open files
 * ---------------------------------------------------------------------- */

/*
 * The strong table of open handles, keyed by the handle userdata.
 *
 * Deliberately not weak, unlike the coroutine table. A coroutine that becomes
 * garbage is finished and holds nothing the host needs; a dropped file handle
 * may still be carrying unwritten bytes, and letting the collector decide when
 * those reach the backend would make a write's durability depend on GC timing.
 */
static void luaext_vfs_push_handles(lua_State *L)
{
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_handles) == LUA_TTABLE) {
		return;
	}

	lua_pop(L, 1);
	lua_createtable(L, 0, 8);

	lua_pushvalue(L, -1);
	lua_rawsetp(L, LUA_REGISTRYINDEX, &luaext_key_handles);
}

/*
 * The resources of a handle that is about to be written. A released handle
 * points at the sandbox's shared dead record, which must stay zero: it is what a
 * released handle reads as, and nothing refunds or frees what is put in it. Any
 * code that crossed into the backend or the collector since the handle was last
 * checked must look at `closed` before it gets here; a debug build refuses the
 * write that did not.
 */
static luaext_vfs_resources *luaext_vfs_resources_for_write(luaext_sandbox *sandbox,
															luaext_vfs_handle *handle)
{
	LUAEXT_ASSERT(handle->res != &sandbox->vfs_dead_resources &&
				  "luaext: a released file handle is being written");

	return handle->res;
}

/*
 * Charge or refund a handle's buffer against both budgets.
 *
 * A buffer is the sandbox's memory as much as a Lua string is, so it answers to
 * Limits::$memoryBytes as well as to the VFS's own maxTotalBytes. Charging only
 * the VFS quota would let a script hold eight megabytes of file buffers inside a
 * one megabyte sandbox.
 *
 * What was actually taken is recorded on the handle, and the refund reads that
 * record rather than the buffer's length: both raises below longjmp with the
 * buffer already attached, and a release that refunded the length after a
 * refused charge would hand both ledgers bytes never taken.
 */
bool luaext_vfs_charge_buffer_public(lua_State *L, luaext_sandbox *sandbox,
									 luaext_vfs_handle *handle, size_t bytes, size_t block_bytes)
{
	size_t cap = sandbox->policy.vfs_quota.max_total_bytes;

	if (cap != 0 && bytes > cap - sandbox->vfs_buffered_bytes) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, true,
						   "Buffering %zu more byte(s) would pass the %zu byte "
						   "VfsQuota::$maxTotalBytes",
						   bytes, cap);
		return false;
	}

	/*
	 * `block_bytes` is the ZendMM block the caller allocates next -- the whole
	 * grown buffer, since a resize holds old and new together for a moment --
	 * and zero when the bytes already exist (a read shares the host's string).
	 * Asked before the charge, so a refusal leaves both ledgers and the buffer
	 * untouched.
	 */
	if ((block_bytes != 0 && !luaext_alloc_host_headroom(block_bytes)) ||
		!luaext_alloc_charge(sandbox, bytes)) {
		luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
						   "Buffering %zu more byte(s) of file data does not fit in %s", bytes,
						   luaext_alloc_refusal_name(block_bytes != 0 &&
													 !luaext_alloc_host_headroom(block_bytes)));
		return false;
	}

	sandbox->vfs_buffered_bytes += bytes;
	luaext_vfs_resources_for_write(sandbox, handle)->buffer_charged += bytes;

	return true;
}

static void luaext_vfs_refund_buffer(luaext_sandbox *sandbox, size_t bytes)
{
	/* Clamped rather than trusted. The counter is maintained across paths that
	 * can unwind, and a wrapped size_t here would read as an enormous budget. */
	size_t held = bytes > sandbox->vfs_buffered_bytes ? sandbox->vfs_buffered_bytes : bytes;

	sandbox->vfs_buffered_bytes -= held;
	luaext_alloc_discharge(sandbox, held);
}

luaext_vfs_handle *luaext_vfs_handle_test(lua_State *L, int index)
{
	luaext_vfs_handle *handle;

	if (lua_type(L, index) != LUA_TUSERDATA || lua_rawlen(L, index) != sizeof(luaext_vfs_handle)) {
		return NULL;
	}

	handle = (luaext_vfs_handle *)lua_touserdata(L, index);

	if (handle == NULL || handle->magic != LUAEXT_VFS_HANDLE_MAGIC) {
		return NULL;
	}

	return handle;
}

int luaext_vfs_failed(lua_State *L)
{
	if (EG(exception) != NULL) {
		/* Retains the object, decides catchable from its class, does not return. */
		luaext_error_raise_from_exception(L);
	}

	/* No exception means luaext_error_raise already ran and did not return, so
	 * this is unreachable; it keeps the stack value meaningful if that changes. */
	return lua_error(L);
}

/* Whether `candidate` is `path` itself or lies beneath it as a directory. */
static bool luaext_vfs_path_covers(const zend_string *path, const zend_string *candidate)
{
	size_t length = ZSTR_LEN(path);

	if (zend_string_equals(path, candidate)) {
		return true;
	}

	if (ZSTR_LEN(candidate) <= length || memcmp(ZSTR_VAL(candidate), ZSTR_VAL(path), length) != 0) {
		return false;
	}

	/* "/d" covers "/d/x" but not "/dx"; "/" already ends in the separator. */
	return (length > 0 && ZSTR_VAL(path)[length - 1] == '/') || ZSTR_VAL(candidate)[length] == '/';
}

void luaext_vfs_orphan_handles(lua_State *L, const zend_string *path)
{
	/* Nothing to mark while the sweep runs: it detaches the table first, and a
	 * remove issued from inside the sweep's own flush is out of scope. */
	if (!lua_checkstack(L, 3)) {
		return;
	}

	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_handles) != LUA_TTABLE) {
		lua_pop(L, 1);
		return;
	}

	lua_pushnil(L);

	while (lua_next(L, -2) != 0) {
		/* Identity-gated like the sweep: debugMutate can plant any key here. */
		luaext_vfs_handle *handle = luaext_vfs_handle_test(L, -2);

		lua_pop(L, 1); /* value; the key stays for lua_next */

		if (handle != NULL && !handle->closed && handle->res->path != NULL &&
			luaext_vfs_path_covers(path, handle->res->path)) {
			/* `dirty` stays: flush and close refuse on it, so bytes written before
			 * the remove or rename are reported lost rather than dropped silently. */
			handle->orphaned = true;
			handle->revision++;
		}
	}

	lua_pop(L, 1);
}

/* The ledger's release for a handle's resources: strings, then the refund. */
static void luaext_vfs_resources_release_entry(luaext_sandbox *sandbox, void *payload,
											   bool run_host_code)
{
	luaext_vfs_resources *res = (luaext_vfs_resources *)payload;

	(void)run_host_code; /* a zend_string has no destructor */

	if (res->buffer_charged != 0) {
		luaext_vfs_refund_buffer(sandbox, res->buffer_charged);
	}

	if (res->buffer != NULL) {
		zend_string_release(res->buffer);
	}

	if (res->path != NULL) {
		zend_string_release(res->path);
	}

	pefree(res, 1);
}

/* Release what a handle owns and stop counting it. Never calls the backend. */
static void luaext_vfs_handle_release(luaext_sandbox *sandbox, luaext_vfs_handle *handle)
{
	/* The file this handle took a slot for was never created. */
	if (!handle->closed && handle->slot_charged) {
		handle->slot_charged = false;

		if (sandbox->vfs_live_ghosts > 0) {
			sandbox->vfs_live_ghosts--;
		}

		luaext_vfs_note_file_removed(sandbox);
	}

	/* Hand the resources back and point the handle at the shared dead record:
	 * a released handle reads as it always did, with no path and no buffer. */
	{
		luaext_vfs_resources *res = handle->res;

		if (res != &sandbox->vfs_dead_resources) {
			handle->res = &sandbox->vfs_dead_resources;
			luaext_owned_release(sandbox, res->node, true);
		}
	}

	handle->revision++;

	if (!handle->closed) {
		handle->closed = true;

		if (sandbox->vfs_open_handles > 0) {
			sandbox->vfs_open_handles--;
		}
	}
}

void luaext_vfs_handle_gc(luaext_sandbox *sandbox, luaext_vfs_handle *handle)
{
	luaext_vfs_handle_release(sandbox, handle);
}

/* Parse Lua's mode string. Returns false for anything that is not one of the
 * six upstream accepts, rather than guessing at an intent. */
static bool luaext_vfs_parse_mode(const char *mode, bool *readable, bool *writable, bool *append,
								  bool *truncate)
{
	size_t index = 0;

	if (mode == NULL || mode[0] == '\0') {
		return false;
	}

	*readable = false;
	*writable = false;
	*append = false;
	*truncate = false;

	switch (mode[0]) {
	case 'r':
		*readable = true;
		break;
	case 'w':
		*writable = true;
		*truncate = true;
		break;
	case 'a':
		*writable = true;
		*append = true;
		break;
	default:
		return false;
	}

	for (index = 1; mode[index] != '\0'; index++) {
		if (mode[index] == '+') {
			*readable = true;
			*writable = true;
		} else if (mode[index] != 'b') {
			/* 'b' is accepted and ignored: the VFS moves bytes either way, so
			 * there is no text translation for it to select. */
			return false;
		}
	}

	return true;
}

/* -------------------------------------------------------------------------
 * VfsQuota::$maxFiles
 * ---------------------------------------------------------------------- */

/*
 * What one entry of list() is, relative to the directory that was listed.
 *
 * The interface asks for names, but a backend may answer with paths -- a flat
 * map filtered by prefix lists every file beneath the directory, as full
 * paths -- and a file the count skipped would be a file with no quota.
 *
 *   SKIP       '', '.' and '..': not entries at all.
 *   ELSEWHERE  Counts as one file and is never joined, looked up or walked: an
 *              absolute path that is not below the listed directory, or one
 *              whose part below it is empty or has an empty, '.' or '..'
 *              component. Joining it would reach somewhere else, and an answer
 *              that does so could walk the count in circles.
 *   CHILD      The part below the directory is one plain name: looked up, and
 *              walked when it is a directory.
 *   DESCENDANT The part below has a separator (a deeper entry, as in a
 *              recursive listing): looked up, and counted unless it is a
 *              directory, but never walked, so no answer leads the walk
 *              anywhere but forward.
 *
 * `*below` points into `entry` (borrowed, not NUL terminated) at the part below
 * the directory; it is set for CHILD and DESCENDANT only.
 */
typedef enum {
	LUAEXT_VFS_ENTRY_SKIP,
	LUAEXT_VFS_ENTRY_ELSEWHERE,
	LUAEXT_VFS_ENTRY_CHILD,
	LUAEXT_VFS_ENTRY_DESCENDANT,
} luaext_vfs_entry_kind;

static luaext_vfs_entry_kind luaext_vfs_classify_entry(const char *dir, const char *entry,
													   size_t entry_length, const char **below,
													   size_t *below_length)
{
	const char *part = entry;
	size_t part_length = entry_length;
	size_t component_start = 0;
	bool has_separator = false;
	size_t i;

	if (entry_length == 0 || (entry_length == 1 && entry[0] == '.') ||
		(entry_length == 2 && entry[0] == '.' && entry[1] == '.')) {
		return LUAEXT_VFS_ENTRY_SKIP;
	}

	if (entry[0] == '/') {
		/* The prefix is the directory's path plus '/'; for the root that is "/". */
		size_t prefix_length = strcmp(dir, "/") == 0 ? 1 : strlen(dir) + 1;

		if (entry_length < prefix_length || memcmp(entry, dir, prefix_length - 1) != 0 ||
			entry[prefix_length - 1] != '/') {
			return LUAEXT_VFS_ENTRY_ELSEWHERE;
		}

		part = entry + prefix_length;
		part_length = entry_length - prefix_length;
	}

	/* An object store names a directory with a separator behind it ("sub/"). */
	while (part_length > 0 && part[part_length - 1] == '/') {
		part_length--;
	}

	if (part_length == 0) {
		return LUAEXT_VFS_ENTRY_ELSEWHERE;
	}

	for (i = 0; i <= part_length; i++) {
		if (i == part_length || part[i] == '/') {
			size_t component_length = i - component_start;

			if (component_length == 0 || (component_length == 1 && part[component_start] == '.') ||
				(component_length == 2 && part[component_start] == '.' &&
				 part[component_start + 1] == '.')) {
				return LUAEXT_VFS_ENTRY_ELSEWHERE;
			}

			if (i < part_length) {
				has_separator = true;
			}

			component_start = i + 1;
		}
	}

	*below = part;
	*below_length = part_length;

	return has_separator ? LUAEXT_VFS_ENTRY_DESCENDANT : LUAEXT_VFS_ENTRY_CHILD;
}

/*
 * Count the files under `dir`, recursively, stopping once `ceiling` is passed.
 *
 * FileSystem::list() reports direct children only, and nothing in the interface
 * says which of them are directories, so each entry costs a stat(). That is why
 * the walk stops early: the caller only ever needs to know whether the count has
 * reached the quota, never what it is exactly, and a namespace far larger than
 * the quota must not cost proportionally more to refuse.
 *
 * Depth is bounded by VfsQuota::$maxPathDepth when one is configured, and by a
 * fixed ceiling always: zero means "no bound from the quota" everywhere else in
 * this extension, and this walk recurses on the C stack, so a quota that
 * declined to bound it must not leave a cyclic backend namespace free to
 * overflow it.
 */
#define LUAEXT_VFS_COUNT_MAX_DEPTH 128u

static bool luaext_vfs_count_files(lua_State *L, luaext_sandbox *sandbox, const char *dir,
								   uint32_t ceiling, uint32_t depth, uint32_t *count)
{
	zval args[1];
	zval result;
	zend_string *refusal = NULL;
	zval *entry;
	uint32_t max_depth = sandbox->policy.vfs_quota.max_path_depth;

	if (depth > LUAEXT_VFS_COUNT_MAX_DEPTH || (max_depth != 0 && depth > max_depth)) {
		return true;
	}

	/*
	 * Everything from here to the matching END holds zvals. A raise inside it is
	 * a longjmp past every dtor below, so the assertion says out loud what the
	 * uncharged call above quietly guarantees.
	 */
	LUAEXT_NO_RAISE_BEGIN(L);

	ZVAL_STR(&args[0], zend_string_init(dir, strlen(dir), 0));

	if (luaext_vfs_call_maybe_charged(L, sandbox, "list", 1, args, &result, &refusal, false) !=
		LUAEXT_VFS_OK) {
		zval_ptr_dtor(&args[0]);

		if (refusal != NULL) {
			/* A directory the backend will not list contributes nothing rather
			 * than aborting the count -- the same "treat it as absent" rule the
			 * module search uses. */
			zend_string_release(refusal);
			LUAEXT_NO_RAISE_END(L);
			return true;
		}

		LUAEXT_NO_RAISE_END(L);
		return false;
	}

	zval_ptr_dtor(&args[0]);

	if (Z_TYPE(result) != IS_ARRAY) {
		luaext_host_zval_release(sandbox, &result);
		LUAEXT_NO_RAISE_END(L);
		return true;
	}

	ZEND_HASH_FOREACH_VAL(Z_ARRVAL(result), entry)
	{
		smart_str child = {0};
		zval stat_args[1];
		zval stat_result;
		bool is_dir = false;
		const char *child_name;
		size_t child_name_length;
		luaext_vfs_entry_kind kind;

		if (*count > ceiling) {
			break;
		}

		/*
		 * Every entry costs a crossing into the host (and a directory costs a
		 * walk), and a script can build the tree being walked, so the limits
		 * are asked about on every pass. Asked, not raised: this frame holds
		 * `result`. Stopping answers false, which the caller turns into the
		 * raise of the interrupt it finds pending.
		 */
		if (luaext_interrupt_pending(L)) {
			luaext_host_zval_release(sandbox, &result);
			LUAEXT_NO_RAISE_END(L);
			return false;
		}

		if (Z_TYPE_P(entry) != IS_STRING) {
			continue;
		}

		kind = luaext_vfs_classify_entry(dir, Z_STRVAL_P(entry), Z_STRLEN_P(entry), &child_name,
										 &child_name_length);

		if (kind == LUAEXT_VFS_ENTRY_SKIP) {
			continue;
		}

		if (kind == LUAEXT_VFS_ENTRY_ELSEWHERE) {
			(*count)++;
			continue;
		}

		smart_str_appends(&child, dir);

		if (strcmp(dir, "/") != 0) {
			smart_str_appendc(&child, '/');
		}

		smart_str_appendl(&child, child_name, child_name_length);
		smart_str_0(&child);

		ZVAL_STR(&stat_args[0], zend_string_copy(child.s));

		if (luaext_vfs_call_maybe_charged(L, sandbox, "stat", 1, stat_args, &stat_result, &refusal,
										  false) == LUAEXT_VFS_OK) {
			if (Z_TYPE(stat_result) == IS_OBJECT) {
				zval *flag = zend_read_property(luaext_ce_file_stat, Z_OBJ(stat_result),
												"isDirectory", strlen("isDirectory"), 1, NULL);

				is_dir = flag != NULL && Z_TYPE_P(flag) == IS_TRUE;
			}

			luaext_host_zval_release(sandbox, &stat_result);
		} else if (refusal != NULL) {
			zend_string_release(refusal);
		} else {
			zval_ptr_dtor(&stat_args[0]);
			smart_str_free(&child);
			luaext_host_zval_release(sandbox, &result);
			LUAEXT_NO_RAISE_END(L);
			return false;
		}

		zval_ptr_dtor(&stat_args[0]);

		if (is_dir && kind == LUAEXT_VFS_ENTRY_CHILD) {
			if (!luaext_vfs_count_files(L, sandbox, ZSTR_VAL(child.s), ceiling, depth + 1, count)) {
				smart_str_free(&child);
				luaext_host_zval_release(sandbox, &result);
				LUAEXT_NO_RAISE_END(L);
				return false;
			}
		} else if (!is_dir) {
			(*count)++;
		}

		smart_str_free(&child);
	}
	ZEND_HASH_FOREACH_END();

	luaext_host_zval_release(sandbox, &result);

	LUAEXT_NO_RAISE_END(L);

	return true;
}

/*
 * Refuse a new file when the namespace is already at VfsQuota::$maxFiles.
 *
 * Fatal rather than a refusal a script may handle, like the other quotas: a
 * script that could catch this would create in a loop, and the bound exists to
 * cap what the host's store has to hold.
 */
static bool luaext_vfs_charge_new_file(lua_State *L, luaext_sandbox *sandbox)
{
	uint32_t cap = sandbox->policy.vfs_quota.max_files;
	bool counted_now = false;

	if (cap == 0) {
		return true;
	}

	if (!sandbox->vfs_file_count_known) {
		uint32_t count = 0;

		if (!luaext_vfs_count_files(L, sandbox, "/", cap, 0, &count)) {
			/* A walk stopped by a limit raises it here, where nothing is owned. */
			LUAEXT_CHECK(L);

			return false;
		}

		sandbox->vfs_file_count = count;
		sandbox->vfs_file_count_known = true;
		counted_now = true;
	}

	/*
	 * A counter at the cap is recounted once before it refuses. The count is
	 * exact on the way down (removals are proven) but can only over-count on the
	 * way up -- a ranged "w" open of a missing file that never writes, or two
	 * handles opened on one missing path, charge a slot for a file that does not
	 * exist -- and fixing that exactly would cost a crossing on every open. A
	 * count taken in this very call is not taken again.
	 */
	if (sandbox->vfs_file_count >= cap && !counted_now) {
		uint32_t count = 0;
		uint64_t crossings_before = sandbox->vfs_operations;

		if (!luaext_vfs_count_files(L, sandbox, "/", cap, 0, &count)) {
			/* A walk stopped by a limit raises it here, where nothing is owned. */
			LUAEXT_CHECK(L);

			return false;
		}

		/*
		 * Billed, not charged: the walk's crossings are added to this call's
		 * operation count after the fact, with no raise. The next operation the
		 * script attempts then meets the quota like any other, so a script that
		 * keeps pushing the count back to the cap cannot make the host walk the
		 * namespace for free -- it spends maxOperations on the walks it causes.
		 */
		sandbox->vfs_ops_this_call += (uint32_t)(sandbox->vfs_operations - crossings_before);

		/* Live ghosts are slots the walk cannot see yet, and they stay counted. */
		sandbox->vfs_file_count = count + sandbox->vfs_live_ghosts;
	}

	if (sandbox->vfs_file_count >= cap) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, true,
						   "The filesystem already holds %u file(s), which is its "
						   "VfsQuota::$maxFiles",
						   (unsigned int)cap);
		return false;
	}

	sandbox->vfs_file_count++;

	return true;
}

void luaext_vfs_check_open_request(lua_State *L, luaext_sandbox *sandbox, const char *mode)
{
	bool readable;
	bool writable;
	bool append;
	bool truncate;

	if (!luaext_vfs_parse_mode(mode, &readable, &writable, &append, &truncate)) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false,
						   "\"%s\" is not a file mode; use r, w, a, r+, w+ or a+", mode);
	}

	/* A write the sandbox may not make is a refusal, not this raise. */
	if (sandbox->vfs_sweeping && !(writable && !luaext_vfs_writable(sandbox))) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
						   "files cannot be opened while the call that owns them is closing");
	}
}

void luaext_vfs_handle_forget(lua_State *L, int handle_index)
{
	handle_index = lua_absindex(L, handle_index);

	/* Nothing here allocates: the table exists already or there is nothing to
	 * forget, and assigning nil to an existing key never grows it. */
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_handles) == LUA_TTABLE) {
		lua_pushvalue(L, handle_index);
		lua_pushnil(L);
		lua_rawset(L, -3);
	}

	lua_pop(L, 1);
}

/*
 * After a crossing into the backend, whose code can run Lua: when the handle
 * under construction was finalised meanwhile (it is already released), give the
 * crossing's result back, drop the handle from the table and refuse the open.
 * `result` may be NULL. Returns true when it refused.
 */
static bool luaext_vfs_open_refuse_if_closed(lua_State *L, luaext_sandbox *sandbox,
											 luaext_vfs_handle *handle, zval *result,
											 zend_string **refusal)
{
	if (!handle->closed) {
		return false;
	}

	if (result != NULL) {
		luaext_host_zval_release(sandbox, result);
	}

	luaext_vfs_handle_release(sandbox, handle);
	luaext_vfs_handle_forget(L, -1);
	*refusal = zend_string_init(ZEND_STRL("the file was closed while it was being opened"), 0);

	return true;
}

bool luaext_vfs_open(lua_State *L, luaext_sandbox *sandbox, zend_string *path, const char *mode,
					 zend_string **refusal)
{
	luaext_vfs_handle *handle;
	size_t resources_charge;
	uint32_t cap = sandbox->policy.vfs_quota.max_open_handles;
	bool readable;
	bool writable;
	bool append;
	bool truncate;
	bool exists = false;

	*refusal = NULL;

	if (!luaext_vfs_parse_mode(mode, &readable, &writable, &append, &truncate)) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false,
						   "\"%s\" is not a file mode; use r, w, a, r+, w+ or a+", mode);
		return false;
	}

	if (writable && !luaext_vfs_writable(sandbox)) {
		/*
		 * Catchable, unlike a quota. A script asking to write without the
		 * capability is asking for something the host chose not to grant, which
		 * is exactly the kind of refusal a script is meant to handle -- and
		 * unlike a quota, retrying cannot cost the host anything.
		 */
		*refusal = zend_string_init("the sandbox may not write files",
									strlen("the sandbox may not write files"), 0);
		return false;
	}

	/* Same refusal the coroutine layer makes while ITS sweep runs: a flush can
	 * re-enter the sandbox through the backend, and a handle opened mid-sweep
	 * would join a table the sweep has already detached and will never walk. */
	if (sandbox->vfs_sweeping) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
						   "files cannot be opened while the call that owns them is closing");
		return false;
	}

	if (cap != 0 && sandbox->vfs_open_handles >= cap) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, true,
						   "The sandbox already has %u file(s) open, which is its "
						   "VfsQuota::$maxOpenHandles",
						   (unsigned int)cap);
		return false;
	}

	/*
	 * Existence decides two different things -- whether "r" fails and whether a
	 * buffered open has anything to load -- so it is asked once here rather than
	 * inferred from a later read's refusal.
	 */
	{
		zval args[1];
		zval result;

		ZVAL_STR(&args[0], path);

		if (luaext_vfs_call(L, sandbox, "exists", 1, args, &result, refusal) != LUAEXT_VFS_OK) {
			return false;
		}

		exists = Z_TYPE(result) == IS_TRUE;
		luaext_host_zval_release(sandbox, &result);
	}

	if (!exists && !writable) {
		*refusal = zend_string_init("no such file", strlen("no such file"), 0);
		return false;
	}

	/* The one place a file comes into existence. Charged before the handle is
	 * built, so a refusal costs nothing to unwind. */
	if (!exists && !luaext_vfs_charge_new_file(L, sandbox)) {
		return false;
	}

	handle = (luaext_vfs_handle *)lua_newuserdatauv(L, sizeof(*handle), 0);
	memset(handle, 0, sizeof(*handle));

	/*
	 * The metatable is read now, with the handle still unbuilt, and the slot
	 * is only trusted as a table: a script with debugMutate can put anything
	 * in it, and lua_setmetatable() casts what it is given. Refusing here, the
	 * handle has no metatable, hence no finaliser, and owns nothing yet; only
	 * the file slot charged above is handed back.
	 */
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_filemt) != LUA_TTABLE) {
		lua_pop(L, 2);

		if (!exists) {
			luaext_vfs_note_file_removed(sandbox);
		}

		*refusal = zend_string_init(ZEND_STRL("the file metatable was replaced"), 0);
		return false;
	}

	/* Billed before the resources exist, where a refusal can still be undone:
	 * the file slot charged above goes back, the unbuilt handle is garbage. */
	resources_charge = luaext_owned_cost(sizeof(*handle->res));

	if (!luaext_alloc_charge(sandbox, resources_charge)) {
		lua_pop(L, 2);

		if (!exists) {
			luaext_vfs_note_file_removed(sandbox);
		}

		luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
						   "A file handle does not fit in the sandbox's memory budget");
	}

	handle->res = (luaext_vfs_resources *)pecalloc(1, sizeof(*handle->res), 1);
	handle->res->node = luaext_owned_add(sandbox, handle->res, luaext_vfs_resources_release_entry,
										 resources_charge);
	handle->magic = LUAEXT_VFS_HANDLE_MAGIC;
	handle->readable = readable;
	handle->writable = writable;
	handle->append = append;
	handle->ranged = sandbox->vfs_ranged;
	handle->res->path = zend_string_copy(path);
	/* A ghost until the file reaches the backend: a ranged handle on its first
	 * writeRange, a buffered one on its first successful flush or close. Either
	 * way a recount cannot see the file yet, so the slot stays counted. */
	handle->slot_charged = !exists && sandbox->policy.vfs_quota.max_files != 0;

	if (handle->slot_charged) {
		sandbox->vfs_live_ghosts++;
	}

	lua_setmetatable(L, -2);

	/*
	 * Counted BEFORE anything else can fail, and the registry entry goes in with
	 * it. Between those two steps a raised error would leave a handle that is
	 * counted but unreachable -- so nothing that can raise belongs in the middle.
	 */
	sandbox->vfs_open_handles++;

	luaext_vfs_push_handles(L);
	lua_pushvalue(L, -2);
	lua_pushboolean(L, 1);
	lua_rawset(L, -3);
	lua_pop(L, 1);

	if (handle->ranged) {
		/*
		 * Nothing to load. A ranged truncate is the backend's job and is issued
		 * here so "w" means the same thing to both kinds of backend.
		 */
		if (truncate && exists) {
			zval args[2];
			zval result;

			ZVAL_STR(&args[0], path);
			ZVAL_LONG(&args[1], 0);

			if (luaext_vfs_call(L, sandbox, "truncate", 2, args, &result, refusal) !=
				LUAEXT_VFS_OK) {
				luaext_vfs_handle_release(sandbox, handle);
				luaext_vfs_handle_forget(L, -1);
				return false;
			}

			luaext_host_zval_release(sandbox, &result);

			if (luaext_vfs_open_refuse_if_closed(L, sandbox, handle, NULL, refusal)) {
				return false;
			}
		}

		if (append && exists) {
			zval args[1];
			zval result;

			ZVAL_STR(&args[0], path);

			if (luaext_vfs_call(L, sandbox, "stat", 1, args, &result, refusal) != LUAEXT_VFS_OK) {
				luaext_vfs_handle_release(sandbox, handle);
				luaext_vfs_handle_forget(L, -1);
				return false;
			}

			if (luaext_vfs_open_refuse_if_closed(L, sandbox, handle, &result, refusal)) {
				return false;
			}

			if (Z_TYPE(result) == IS_OBJECT) {
				zval *size = zend_read_property(luaext_ce_file_stat, Z_OBJ(result), "size",
												strlen("size"), 1, NULL);

				if (size != NULL && Z_TYPE_P(size) == IS_LONG && Z_LVAL_P(size) > 0) {
					handle->offset = (uint64_t)Z_LVAL_P(size);
				}
			}

			luaext_host_zval_release(sandbox, &result);
		}

		return true;
	}

	/* Buffered: load the whole file unless the mode says its old contents are
	 * about to be thrown away. */
	if (exists && !truncate) {
		zval args[1];
		zval result;

		ZVAL_STR(&args[0], path);

		if (luaext_vfs_call(L, sandbox, "read", 1, args, &result, refusal) != LUAEXT_VFS_OK) {
			luaext_vfs_handle_release(sandbox, handle);
			luaext_vfs_handle_forget(L, -1);
			return false;
		}

		/* The backend may have re-entered Lua, and a script with debugMutate can
		 * finalise the handle from there: it is then released and points at the
		 * dead record, which takes nothing. */
		if (luaext_vfs_open_refuse_if_closed(L, sandbox, handle, &result, refusal)) {
			return false;
		}

		if (Z_TYPE(result) != IS_STRING) {
			luaext_host_zval_release(sandbox, &result);
			luaext_vfs_handle_release(sandbox, handle);
			luaext_vfs_handle_forget(L, -1);
			luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
							   "FileSystem::read() did not return a string");
			return false;
		}

		/*
		 * Ownership first, then the zval goes, then the charge -- which raises.
		 * `result` must not be held across the charge: the raise longjmps past
		 * the dtor, so a zval still held at that point leaks on every refusal.
		 */
		luaext_vfs_note_bytes(sandbox, Z_STRLEN(result));
		luaext_vfs_resources_for_write(sandbox, handle)->buffer = zend_string_copy(Z_STR(result));
		luaext_host_zval_release(sandbox, &result);

		if (!luaext_vfs_charge_buffer_public(L, sandbox, handle, ZSTR_LEN(handle->res->buffer),
											 0)) {
			luaext_vfs_handle_release(sandbox, handle);
			luaext_vfs_handle_forget(L, -1);
			return false;
		}
	} else {
		luaext_vfs_resources_for_write(sandbox, handle)->buffer = zend_string_alloc(0, 0);
		ZSTR_LEN(handle->res->buffer) = 0;
		ZSTR_VAL(handle->res->buffer)[0] = '\0';

		/* A truncating open of an existing file is itself a change, or closing
		 * without writing would leave the old contents behind. So is opening a
		 * missing file for writing: the count was charged for it above, and the
		 * file has to exist at close to be what the count says. (A ranged handle
		 * still creates on its first writeRange.) */
		handle->dirty = truncate || !exists;
	}

	if (append) {
		handle->offset = ZSTR_LEN(handle->res->buffer);
	}

	return true;
}

/*
 * The body of luaext_vfs_handle_close, with charging optional for the reason
 * luaext_vfs_call_maybe_charged makes it optional: the sweep runs after
 * lua_pcall returned, where a raise has no handler and lands on lua_atpanic.
 * The quota check is the one raise a script can arrange there -- spend
 * maxOperations - 1 and leave a dirty handle behind.
 */
static bool luaext_vfs_handle_close_maybe_charged(lua_State *L, luaext_sandbox *sandbox,
												  luaext_vfs_handle *handle, zend_string **refusal,
												  bool charge)
{
	*refusal = NULL;

	if (handle->closed) {
		return true;
	}

	/* The file is gone from under this handle: the bytes have nowhere to go, and
	 * the script is told rather than left believing they were stored. */
	if (handle->orphaned && handle->dirty) {
		luaext_vfs_handle_release(sandbox, handle);
		*refusal =
			zend_string_init(LUAEXT_VFS_ORPHANED_MESSAGE, strlen(LUAEXT_VFS_ORPHANED_MESSAGE), 0);

		return false;
	}

	if (handle->dirty && handle->res->buffer != NULL) {
		zval args[2];
		zval result;

		/* The backend may re-enter and close this very handle; remember what was
		 * sent and never read the buffer again. The call frame holds its own
		 * references to the path and buffer, so the borrowed strings stay valid
		 * while the handle is released underneath. A re-entrant close inside this
		 * one flushes once more itself because `dirty` is still set: the
		 * duplicate write of identical bytes is accepted rather than a guard
		 * flag a raise could leave stuck. */
		size_t sent = ZSTR_LEN(handle->res->buffer);
		uint32_t revision = handle->revision;
		bool was_ghost = handle->slot_charged;
		bool changed_during_crossing;

		ZVAL_STR(&args[0], handle->res->path);
		ZVAL_STR(&args[1], handle->res->buffer);

		if (luaext_vfs_call_maybe_charged(L, sandbox, "write", 2, args, &result, refusal, charge) !=
			LUAEXT_VFS_OK) {
			/*
			 * Released even so. The bytes are gone either way -- there is nowhere
			 * else to put them -- and keeping the handle open would leak the
			 * buffer and the quota slot on every failed close.
			 */
			luaext_vfs_handle_release(sandbox, handle);
			return false;
		}

		luaext_vfs_note_bytes(sandbox, sent);
		luaext_host_zval_release(sandbox, &result);

		/* The file exists now, so a slot taken for it at open is spent. */
		luaext_vfs_note_ghost_written(sandbox, handle, was_ghost);

		/*
		 * Bytes a re-entrant backend wrote into this handle during the crossing
		 * were never sent. Re-flushing could chase a backend that writes every
		 * time (a hang the host cannot interrupt), so the close is refused
		 * instead: the handle is released either way and the script is told.
		 */
		changed_during_crossing = !handle->closed && handle->revision != revision;
		handle->dirty = false;

		if (changed_during_crossing && handle->orphaned) {
			/* The bytes were sent; the file was then removed or renamed. */
			luaext_vfs_handle_release(sandbox, handle);
			*refusal = zend_string_init(LUAEXT_VFS_ORPHANED_MESSAGE,
										strlen(LUAEXT_VFS_ORPHANED_MESSAGE), 0);

			return false;
		}

		if (changed_during_crossing) {
			static const char message[] =
				"bytes written to the file while it was closing were not stored";

			luaext_vfs_handle_release(sandbox, handle);
			*refusal = zend_string_init(message, sizeof(message) - 1, 0);

			return false;
		}
	}

	luaext_vfs_handle_release(sandbox, handle);

	return true;
}

bool luaext_vfs_handle_close(lua_State *L, luaext_sandbox *sandbox, luaext_vfs_handle *handle,
							 zend_string **refusal)
{
	return luaext_vfs_handle_close_maybe_charged(L, sandbox, handle, refusal, true);
}

/*
 * What the sweep does with the exception a handle's flush left pending. `held` is the
 * flush's own first fatal exception, set aside so the next handle's flush runs with
 * nothing pending; `*held` is a reference this frame owns until the sweep returns it.
 *
 *   - What a script could catch (a VfsError or another RuntimeError of this extension)
 *     is dropped with its destructors: no script is left to hear it. A fatal exception
 *     or an exit a destructor leaves behind is looked for after each clear and kept.
 *   - An exit stays pending, and the rest of the walk is release-only.
 *   - Any other exception is a flush failing in a way the host must hear: the first is
 *     kept, a later one meets it (luaext_exception_meet, which runs no destructor:
 *     nothing is released between two backend calls).
 */
static void luaext_vfs_sweep_settle(luaext_sandbox *sandbox, zend_object **held,
									const zend_op **held_opline, bool *release_only)
{
	zend_object *thrown;

	(void)luaext_error_drain_pending(sandbox);

	thrown = EG(exception);

	if (thrown == NULL) {
		return;
	}

	if (zend_is_unwind_exit(thrown) || zend_is_graceful_exit(thrown)) {
		*release_only = true;
		return;
	}

	if (*held == NULL) {
		*held = luaext_exception_hold_aside(sandbox, held_opline);

		if (*held == NULL) {
			/* Not set aside (no call is open): left pending, and no backend runs after it. */
			*release_only = true;
		}

		return;
	}

	{
		zend_object *first = *held;
		const zend_op *thrown_opline = EG(opline_before_exception);

		EG(exception) = NULL;
		luaext_exception_meet(sandbox, held, thrown, LUAEXT_MEET_TOP_STAYS_UNLESS_CHAINED);

		/* A later exception that holds the first on its own chain becomes the top. */
		if (*held != first) {
			*held_opline = thrown_opline;
		}
	}
}

zend_object *luaext_vfs_sweep(luaext_sandbox *sandbox, const zend_op **held_opline)
{
	lua_State *L = sandbox->L;
	zend_object *held = NULL;

	*held_opline = NULL;

	/*
	 * An exception already in flight when the sweep starts belongs to the
	 * CALLER -- most critically exit()'s unwind sentinel, which reaches here
	 * pending because an internal frame kept PHP from unwinding past us. Both
	 * halves of the normal sweep are wrong for it: the engine refuses backend
	 * calls while one is pending, and the clear below would cancel the exit
	 * itself. So the flush is forfeited -- best-effort already tolerates that
	 * -- and every handle is only released, leaving the exception exactly as
	 * it arrived. The flag is also raised mid-walk when the flush itself
	 * calls exit().
	 */
	bool pending_on_entry = EG(exception) != NULL;

	if (L == NULL) {
		return NULL;
	}

	/*
	 * The sweep runs right after a LUA_MULTRET pcall, which is precisely when
	 * Lua guarantees no free slots at all. Same guard, same reasoning, same
	 * give-up as luaext_corolib_sweep(): a stack that cannot grow forfeits
	 * the flush rather than pushing into memory it has not got.
	 */
	if (!lua_checkstack(L, 4)) {
		return NULL;
	}

	if (sandbox->vfs_open_handles == 0) {
		/* Nothing is open, but closed handles may still be keyed in the strong
		 * table (a <close> handle closed under a pending PHP exception, say),
		 * and they can only be freed
		 * once it is detached. Allocates nothing, so it cannot raise here
		 * where nothing would catch it. */
		lua_pushnil(L);
		lua_rawsetp(L, LUA_REGISTRYINDEX, &luaext_key_handles);
		return NULL;
	}

	/* Read raw, never lazily created: this frame runs after lua_pcall
	 * returned, where a raise has no handler, so it may not allocate — and
	 * with handles counted open the table exists unless teardown already
	 * took it. */
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_handles) != LUA_TTABLE) {
		lua_pop(L, 1);
		sandbox->vfs_open_handles = 0;
		return NULL;
	}

	/*
	 * Detached before the walk, like the coroutine sweep and for both of its
	 * reasons: a flush below can re-enter the sandbox through its backend,
	 * and a handle opened mid-sweep (refused anyway, see the open path) must
	 * not insert into the table lua_next is walking. Clearing the registry
	 * slot is a write. The registry table is not rebuilt here: rebuilding it
	 * allocates, and an allocation in this frame is a raising call that is not
	 * protected, so a full ledger would turn it into a panic that kills the whole
	 * request. The next open rebuilds the slot lazily, from protected context.
	 */
	sandbox->vfs_sweeping = true;

	lua_pushnil(L);
	lua_rawsetp(L, LUA_REGISTRYINDEX, &luaext_key_handles);

	lua_pushnil(L);

	while (lua_next(L, -2) != 0) {
		/*
		 * Identity-gated, not just cast: debug.getregistry() hands a
		 * debugMutate script this very table, so a key here can be any value
		 * the script chose to plant, not only what luaext_vfs_open() stored.
		 */
		luaext_vfs_handle *handle = luaext_vfs_handle_test(L, -2);

		lua_pop(L, 1); /* value; the key stays for lua_next */

		if (handle != NULL && !handle->closed) {
			if (pending_on_entry) {
				luaext_vfs_handle_release(sandbox, handle);
				continue;
			}

			{
				zend_string *refusal = NULL;

				/*
				 * Every handle is tried, each with nothing pending: one handle's
				 * failure must never cost the next one its write. Nothing was
				 * pending on entry (that took the release-only path above), so
				 * whatever is pending after the close is this flush's own.
				 *
				 * Uncharged, because this frame runs after lua_pcall returned
				 * and a raise here has no handler: charging the flush would
				 * let a script spend maxOperations - 1 and leave a dirty
				 * handle, making the sweep's own close the breaching
				 * operation. See the close helper.
				 */
				(void)luaext_vfs_handle_close_maybe_charged(L, sandbox, handle, &refusal, false);

				if (refusal != NULL) {
					zend_string_release(refusal);
				}

				if (EG(exception) != NULL) {
					/*
					 * What a script could catch is dropped, an exit stays pending
					 * (its write() called exit(), or its fiber was destroyed:
					 * clearing it would cancel the exit, and no backend call
					 * runs after it, though every remaining handle still gives
					 * back its buffer and its slot), and the first fatal exception
					 * is kept for the call to end with. See the helper.
					 */
					luaext_vfs_sweep_settle(sandbox, &held, held_opline, &pending_on_entry);
				}
			}
		}
	}

	lua_pop(L, 1); /* the detached table; it dies with every handle in it */

	sandbox->vfs_sweeping = false;
	sandbox->vfs_open_handles = 0;

	/*
	 * An exit that ended the walk wins over what was kept: the engine drops what an
	 * exit is chained to, and the caller finds the exit pending. Otherwise the
	 * caller owns the first fatal exception and ends the call with it.
	 */
	if (held != NULL && EG(exception) != NULL) {
		luaext_exception_put_back(sandbox, held, *held_opline, false);
		*held_opline = NULL;

		return NULL;
	}

	return held;
}
