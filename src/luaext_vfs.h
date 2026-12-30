/*
 * luaext — the bridge between a script's file operations and the host's
 * FileSystem.
 *
 * Three responsibilities, and they are separated because they fail differently:
 *
 *   luaext_vfs_path.c  turns a script's string into a canonical name. Pure, so
 *                      it can be fuzzed; see its header.
 *   THIS FILE          decides whether an operation is allowed, charges it, and
 *                      calls the host. Everything a script can influence about
 *                      SIZE and POSITION is validated here.
 *   luaext_iolib.c     is the Lua surface: io.open, handle methods, io.lines.
 *
 * THE ARITHMETIC IS THE SECURITY BOUNDARY. Offsets and lengths arrive as Lua
 * integers, which a script chooses freely, and they are 64-bit signed. Three
 * things follow, none of them optional:
 *
 *   - A negative offset or length is refused. Passed onward it becomes a huge
 *     size_t somewhere below.
 *   - offset + length is checked for overflow BEFORE it is used. Wrapping turns
 *     a colossal range into a small one that passes every later test.
 *   - A range write is judged on the END position, not on how many bytes it
 *     carries. A one-byte write at offset 2^40 asks the backend for a one
 *     terabyte file, and the per-file quota has to see it as one.
 *
 * QUOTAS SPLIT IN TWO as well, along the line of what a refusal costs the host.
 * A RESOURCE bound -- open handles, total buffered bytes, file count, backend
 * operations -- is FATAL, because each caps something already spent or still
 * held, and a script able to catch one would retry until the host paid again.
 * REQUEST VALIDATION -- a range past maxFileBytes, an overlong or too-deep path
 * -- is CATCHABLE, because all of it is refused before the backend is called, so
 * a refusal costs nothing and a script may legitimately adapt. Catching one
 * never lets a script exceed the bound, only learn where it is.
 *
 * ERRORS SPLIT IN TWO, and the split is an allowlist rather than a catch-all.
 * A VfsError from the backend is the script's business: it comes back as
 * `nil, message` the way any io error does. ANY other exception is the host's
 * failure -- a database down, a bug in the backend -- and is fatal, preserved
 * and rethrown to the caller intact. Treating those as script-visible would let
 * a script probe for backend outages and swallow them.
 */

#ifndef LUAEXT_VFS_H
#define LUAEXT_VFS_H

#include "luaext_types.h"

/* What a backend call produced. */
typedef enum {
	LUAEXT_VFS_OK = 0,

	/*
	 * The operation failed in a way a script may see and handle: not found, a
	 * quota, a refusal the backend expressed as VfsError. The caller turns this
	 * into `nil, message, code`.
	 */
	LUAEXT_VFS_REFUSED,

	/*
	 * The host failed, or the script must stop. A PHP exception is pending, or
	 * a Lua error has been raised. The caller must not convert this into a
	 * return value.
	 */
	LUAEXT_VFS_FAILED,
} luaext_vfs_result;

/*
 * Attach the configured backend, if the vfs capability was granted.
 *
 * Takes its own reference to the FileSystem object rather than reaching back
 * through sandbox->config_zv on every call, for the reason the output sink
 * does: a subsystem that owns what it calls does not depend on teardown
 * ordering staying true.
 */
bool luaext_vfs_init(luaext_sandbox *sandbox, zval *filesystem);

/* Convenience wrapper reading SandboxConfig::$filesystem. */
bool luaext_vfs_init_from_config(luaext_sandbox *sandbox, zval *config);

/* Release the backend and close every handle still open. */
void luaext_vfs_shutdown(luaext_sandbox *sandbox);

/* Whether this sandbox has a filesystem at all. */
bool luaext_vfs_available(const luaext_sandbox *sandbox);

/* Whether writes are permitted, i.e. the vfsWrite capability was granted. */
bool luaext_vfs_writable(const luaext_sandbox *sandbox);

/*
 * Reset the per-call operation counter.
 *
 * VfsQuota::$maxOperations bounds calls into the backend PER SANDBOX CALL, not
 * for the sandbox's life: a host that runs many calls should not find the
 * hundredth refused because the first ninety-nine spent the budget.
 */
void luaext_vfs_begin_call(luaext_sandbox *sandbox);

/*
 * Charge one backend operation. Returns false with a Lua error raised when the
 * per-call budget is spent -- fatal, because a script able to catch it would
 * simply retry.
 */
bool luaext_vfs_charge_operation(lua_State *L, luaext_sandbox *sandbox);

/*
 * Validate a script-supplied offset/length pair against the per-file quota.
 *
 * `length` may be zero for a pure seek. On success `*end_position` holds
 * offset + length, already known not to have overflowed. See the header comment
 * on why the end position rather than the length is what the quota judges.
 */
/*
 * Call one FileSystem method, splitting the two error classes.
 *
 * On LUAEXT_VFS_REFUSED, `*refusal` holds the VfsError's message for the caller
 * to hand back as `nil, message`; the caller owns and must release it. On
 * LUAEXT_VFS_FAILED a PHP exception is pending or a Lua error was raised, and
 * the caller must return that outward rather than convert it.
 */
luaext_vfs_result luaext_vfs_call(lua_State *L, luaext_sandbox *sandbox, const char *method,
								  uint32_t argc, zval *args, zval *result, zend_string **refusal);

/*
 * Refuses a range a backend cannot be given: a negative offset or length, a
 * wrapped sum, a range past VfsQuota::$maxFileBytes, or an end position past
 * ZEND_LONG_MAX (the largest integer PHP can pass to readRange()/writeRange()).
 */
bool luaext_vfs_check_range(lua_State *L, const luaext_sandbox *sandbox, lua_Integer offset,
							lua_Integer length, uint64_t *end_position);

/*
 * The same judgement without the raise: false with the reason written to
 * `reason`, which check_range raises verbatim. For a caller that holds a charged
 * box it must release before the error unwinds.
 */
#define LUAEXT_VFS_RANGE_REASON_SIZE 256

bool luaext_vfs_range_verdict(const luaext_sandbox *sandbox, lua_Integer offset, lua_Integer length,
							  uint64_t *end_position, char *reason, size_t reason_size);

/* -------------------------------------------------------------------------
 * Open files
 *
 * A handle is a Lua userdata carrying this struct, tracked in a STRONG registry
 * table for as long as it is open. Strong is the point: a script that opens a
 * file and drops the reference still has it open, and a weak table would let
 * the collector decide when VfsQuota::$maxOpenHandles is satisfied.
 *
 * Two backing strategies, chosen once at construction from whether the backend
 * implements RangedFileSystem:
 *
 *   RANGED    -- nothing is held here. Reads and writes become readRange and
 *                writeRange at the handle's offset.
 *   BUFFERED  -- the whole file is read once into `buffer` and written back on
 *                flush. The only option when the backend can only move whole
 *                files, and the reason maxTotalBytes exists: those buffers are
 *                the sandbox's memory, and they are billed as such.
 * ---------------------------------------------------------------------- */

#define LUAEXT_VFS_HANDLE_MAGIC 0x4C584668u /* "LXFh" */

typedef struct {
	/*
	 * Checked together with lua_rawlen() before any other field is trusted.
	 * A __gc or method resolves through whatever metatable the value wears at
	 * that moment, and under debugMutate a script can stamp the file metatable
	 * onto a foreign userdata -- so metatable identity proves nothing there.
	 */
	uint32_t magic;

	/* The path and the buffer, with their charge: owned by the sandbox's ledger. */
	luaext_vfs_resources *res;

	uint64_t offset; /* read/write position */

	bool readable;
	bool writable;
	bool append; /* every write goes to the end, whatever the offset */
	bool ranged; /* streams rather than buffers */
	bool dirty;	 /* buffer differs from what the backend holds */
	bool closed;

	/* Bumped whenever the buffer changes or the handle is released, so a flush
	 * that crossed into a re-entrant backend can tell whether the bytes it sent
	 * are still the bytes the handle holds. */
	uint32_t revision;

	/* The file this handle was opened on was removed or renamed. A write-back
	 * would recreate a path the quota has already given back, so it is dropped
	 * and said so: a dirty orphan's flush and close refuse, and a ranged one
	 * refuses its crossings. */
	bool orphaned;

	/* An open of a missing file for writing took a maxFiles slot for a file that
	 * does not exist yet. Cleared by the first write that reaches the backend (a
	 * ranged writeRange, a buffered flush or close); a handle released with it
	 * still set gives the slot back. */
	bool slot_charged;
} luaext_vfs_handle;

_Static_assert(
	offsetof(luaext_vfs_handle, magic) == 0,
	"the magic is the first field, so the box types that share a size are told apart by it");

/*
 * The identity gates, mirroring luaext_proxy_test(): NULL unless the value at
 * `index` is a userdata of exactly this size carrying the magic word. Every
 * reader of a handle that a script could have swapped -- __gc, the method
 * table, the lines iterator's upvalue, the sweep's walk of the handles table --
 * must come through here before trusting a single field.
 */
luaext_vfs_handle *luaext_vfs_handle_test(lua_State *L, int index);

/*
 * Push a new handle userdata for `path`, already canonicalised.
 *
 * `mode` is Lua's: r, w, a, r+, w+, a+, with an optional b that is accepted and
 * ignored because there is no text/binary distinction to make here. Returns
 * false with `*refusal` set when the backend refused in a way the script may
 * see, and false with a Lua error raised or a PHP exception pending otherwise --
 * the caller must tell those apart by checking `*refusal`.
 */
bool luaext_vfs_open(lua_State *L, luaext_sandbox *sandbox, zend_string *path, const char *mode,
					 zend_string **refusal);

/*
 * Drop the handle at `handle_index` from the strong table of open handles.
 *
 * A closed handle left keyed there can never be collected, and it is Lua heap
 * the script no longer holds. Allocates nothing and cannot raise, so it is safe
 * on every path that has just released a handle.
 */
void luaext_vfs_handle_forget(lua_State *L, int handle_index);

/*
 * Write a dirty buffer back and mark the handle closed, releasing what it owns.
 *
 * Safe to call twice. Returns false when the backend refused, with `*refusal`
 * set, or when it failed -- the same split as luaext_vfs_call().
 */
bool luaext_vfs_handle_close(lua_State *L, luaext_sandbox *sandbox, luaext_vfs_handle *handle,
							 zend_string **refusal);

/*
 * Canonicalise the Lua string at `index` into a path the backend may see.
 *
 * Shared by io and os so there is exactly one place a script's string becomes a
 * name the host is handed. Returns NULL with a Lua error raised.
 *
 * THE RESULT IS BORROWED. It belongs to a userdata this pushes onto the Lua
 * stack, so Lua's collector releases it however the caller leaves -- normally,
 * or through the longjmp any backend call can perform. The caller must not
 * release it, must not keep it past its own return, and must leave that stack
 * slot in place for as long as it uses the string.
 *
 * A caller that owned it would leak it whenever the call it holds the string
 * across raised instead of returning, because the raise skips the caller's
 * cleanup. See luaext_vfs.c.
 */
zend_string *luaext_vfs_path_from_lua(lua_State *L, luaext_sandbox *sandbox, int index);

/*
 * The catchable verdicts of luaext_vfs_path_from_lua() with no box and no charge:
 * raises for a non-string, an over-long or an unusable path, otherwise returns.
 * A caller that holds a charged path box calls this for every LATER argument
 * first, because a raise cannot release a box and an emergency collection never
 * runs a finaliser.
 */
void luaext_vfs_path_check(lua_State *L, luaext_sandbox *sandbox, int index);

/*
 * The catchable refusals of luaext_vfs_open() that depend on nothing but the
 * mode string and the sandbox's state -- an unknown mode, and a sweep in
 * progress -- raised before any path box is charged.
 */
void luaext_vfs_check_open_request(lua_State *L, luaext_sandbox *sandbox, const char *mode);

/*
 * Copy `length` bytes into a zend_string Lua's collector owns, for handing to a
 * backend call as an argument.
 *
 * SAME CONTRACT AS ABOVE, and for the same reason: BORROWED, never released by
 * the caller, and only valid until that caller returns. Every backend call can
 * raise, and a raise longjmps past any dtor the frame was going to run -- so an
 * argument the frame owns is an argument the frame leaks. A ranged file:write()
 * holding its whole payload this way would leak it on every refusal, at
 * whatever size the script chose.
 *
 * The copy is CHARGED to Limits::$memoryBytes (Lua's collector sees only the
 * tiny box, so an uncharged copy is memory the budget never hears about); the
 * box discharges exactly what it charged when it is finalised or dropped. A
 * refusal raises a MemoryLimitError with the box still empty.
 *
 * Returns NULL with an error raised when the sandbox is closing, where a box
 * would never be finalised.
 */
zend_string *luaext_vfs_anchor_string(lua_State *L, luaext_sandbox *sandbox, const char *data,
									  size_t length);

/*
 * The three steps of luaext_vfs_anchor_string(), for a caller that owns scratch
 * memory it must free BEFORE anything can raise. anchor_string() raises on a
 * refused charge, which longjmps past a caller's efree(); this split lets the
 * caller free first.
 *
 *  1. reserve: push an empty box. Raises (a closing sandbox, no stack, no room
 *     for the box); call it BEFORE allocating any scratch.
 *  2. fill: copy `data` into the box on top of the stack, charging the budget.
 *     Returns false on a refusal with the box still empty and nothing raised.
 *  3. refused: raise the memory refusal, once the caller has freed its scratch.
 *
 * A caller that decides not to fill pops the empty box with lua_pop().
 */
void luaext_vfs_anchor_reserve(lua_State *L, luaext_sandbox *sandbox);
bool luaext_vfs_anchor_fill(lua_State *L, luaext_sandbox *sandbox, const char *data, size_t length,
							zend_string **held);

/*
 * For a caller that holds scratch memory across the fill. fill() may run a
 * collection, and a collection runs script finalisers whose error is a longjmp
 * past the caller's efree(). So: make_room BEFORE the scratch is allocated (it
 * collects if `length` bytes would not fit), then fill_held, which never
 * collects and so cannot raise.
 */
void luaext_vfs_anchor_make_room(lua_State *L, luaext_sandbox *sandbox, size_t length);
bool luaext_vfs_anchor_fill_held(lua_State *L, luaext_sandbox *sandbox, const char *data,
								 size_t length, zend_string **held);
ZEND_NORETURN void luaext_vfs_anchor_refused(lua_State *L, size_t length);

/*
 * Release the anchor box on top of the stack and pop it: the string is freed and
 * its memory charge returned now rather than at the next collection. The box
 * must be the top slot. Only for a payload the callee has finished with; the
 * callee's own reference keeps whatever a backend chose to keep.
 */
void luaext_vfs_anchor_drop(lua_State *L, luaext_sandbox *sandbox);

/* The same release for the box at `index`, left in place (empty, so its
 * finaliser has nothing to do). For a function that returns with the box below
 * its results. A slot that is not a box is ignored. */
void luaext_vfs_anchor_release(lua_State *L, luaext_sandbox *sandbox, int index);

/*
 * Anchor `string` ITSELF: the box takes the caller's reference, no bytes are
 * copied. For a PHP reply the frame already owns and is about to push into
 * Lua -- adopted first, the reply survives the push raising (the collector
 * takes the box) instead of leaking at whatever size the script chose. The
 * exposure left is the box's own ~40-byte allocation, which Lua bills; the
 * adopted payload itself is NOT charged to memoryBytes (host-produced, already
 * owned by the frame).
 *
 * The box stays on the stack like anchor_string's; a caller whose stack shape
 * matters removes it once the value it guards is safely in Lua's hands.
 *
 * ADOPT CANNOT STRAND. Every refusal inside — a closing sandbox, a stack that
 * will not grow, the box allocation refused at Limits::$memoryBytes — releases
 * the caller's reference before raising, so handing a string over is safe even
 * though adopting can fail. A frame that owns TWO strings must hand both to
 * one adopt_pair call: adopting them one at a time leaves the second owned
 * across the first one's raise, which is the very leak this API closes.
 */
void luaext_vfs_anchor_adopt(lua_State *L, luaext_sandbox *sandbox, zend_string *string);
void luaext_vfs_anchor_adopt_pair(lua_State *L, luaext_sandbox *sandbox, zend_string *first,
								  zend_string *second);

/*
 * Charge `bytes` of new buffering against VfsQuota::$maxTotalBytes.
 *
 * Called by the write path when a buffered handle grows. Raises a fatal Lua
 * error and returns false when the budget is spent -- fatal because a script
 * able to catch it would keep writing.
 *
 * `block_bytes` is the size of the ZendMM block the caller is about to
 * allocate for the grown buffer, or zero when the bytes already exist. It is
 * checked against PHP's memory_limit before anything is charged.
 */
bool luaext_vfs_charge_buffer_public(lua_State *L, luaext_sandbox *sandbox,
									 luaext_vfs_handle *handle, size_t bytes, size_t block_bytes);

/*
 * Release what a handle owns, WITHOUT calling the backend.
 *
 * This is what a handle's __gc may do and all it may do: reaching the host from
 * inside Lua's collector is the hazard luaext_defer.h describes. Anything that
 * needs the backend has to have happened at the sweep already.
 */
void luaext_vfs_handle_gc(luaext_sandbox *sandbox, luaext_vfs_handle *handle);

/*
 * Count bytes that actually crossed the backend boundary, for
 * SandboxStats::$vfsBytes.
 *
 * Counted where they cross rather than where a script asked for them: a read
 * that returns short, or a write the backend refuses, moved fewer bytes than the
 * call named, and a host reading this figure wants what the store actually saw.
 */
void luaext_vfs_note_bytes(luaext_sandbox *sandbox, size_t bytes);

/*
 * Tell the quota a file is gone, so a script that deletes can create again.
 *
 * Called only after a removal has been PROVEN (luaext_vfs_probe_file saw a
 * file before the delete): a backend whose delete() of a missing path returns
 * quietly must not hand slots back for files that never existed.
 */
void luaext_vfs_note_file_removed(luaext_sandbox *sandbox);

/*
 * A ghost handle (slot_charged at open) reached the backend with a write, so the
 * file exists and its slot is spent. `was_ghost` is the flag as it stood BEFORE
 * the crossing; the backend may have closed the handle during it.
 */
void luaext_vfs_note_ghost_written(luaext_sandbox *sandbox, luaext_vfs_handle *handle,
								   bool was_ghost);

/*
 * Uncharged stat. `*is_file` is true only for an existing non-directory; a
 * VfsError refusal reads as "not a file". A false return means a Lua error was
 * raised or a PHP exception is pending, exactly as for luaext_vfs_call().
 */
bool luaext_vfs_probe_file(lua_State *L, luaext_sandbox *sandbox, zend_string *path, bool *is_file);

/*
 * Marks every live handle whose path equals `path`, or lies beneath it as a
 * directory, orphaned. `dirty` is left set, so a later flush or close can report
 * the bytes it will never write. No backend call, no allocation, no raise.
 */
void luaext_vfs_orphan_handles(lua_State *L, const zend_string *path);

/*
 * What a failed backend crossing leaves behind: raises the host's pending
 * exception as itself if there is one, else re-raises the Lua error on the
 * stack. Does not return. Used wherever luaext_vfs_call reports failure with no
 * refusal, so a host exception is never flattened into whatever is on the stack.
 */
int luaext_vfs_failed(lua_State *L);

/* What a script is told when it uses an orphaned handle. */
#define LUAEXT_VFS_ORPHANED_MESSAGE "the file was removed or renamed while it was open"

/*
 * Close every handle still open, at the end of the outermost call.
 *
 * Runs at the same point as the coroutine sweep and for the same reason: a file
 * left open is state that must not outlive the call that made it. Every handle is
 * tried, each with nothing pending, so one failure never skips the next file's
 * write.
 *
 * What a failed flush costs the call:
 *   - a VfsError or another RuntimeError of this extension (what a script could
 *     catch, whoever threw it) is dropped: no script is left to hear it;
 *   - an exit (exit(), or a destroyed Fiber) stays pending and wins; the handles
 *     not yet flushed are released without a backend call, and anything the sweep
 *     had kept is queued and released once at a later drain (luaext_exception_meet);
 *   - any other exception, a LogicException from a backend that lost its database,
 *     a fatal one a destructor threw, is the flush failing in a way the host must
 *     hear. The FIRST one is returned: the caller owns that reference and decides
 *     what the call ends with. A later one is chained to the end of its chain, and
 *     no destructor runs between two backend calls.
 *
 * `*held_opline` receives what luaext_exception_put_back() needs with the
 * returned exception (NULL when none is returned). With an exit pending nothing is
 * returned. Never throws by itself: the engine's pending exception is what the
 * caller found, or an exit.
 *
 * Ownership: the returned exception (NULL for none) is the caller's one reference.
 */
zend_object *luaext_vfs_sweep(luaext_sandbox *sandbox, const zend_op **held_opline);

#endif /* LUAEXT_VFS_H */
