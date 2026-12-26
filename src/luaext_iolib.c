/*
 * luaext — the `io` table.
 *
 * It has two halves that answer to different capabilities, and conflating them
 * is the mistake this file is arranged to avoid.
 *
 *   THE OUTPUT HALF -- io.write, io.stdout, io.stderr -- is always present.
 *   These are the sandbox's stdout and stderr, and they go to the configured
 *   output sink like print() does. They need no filesystem: writing a partial
 *   line is not a storage operation, so requiring the vfs capability for them
 *   would mean a script could not write without also being handed a backend.
 *
 *   THE FILESYSTEM HALF -- io.open, io.lines, io.close -- needs the vfs
 *   capability and a FileSystem behind it. Everything it does goes through
 *   luaext_vfs.c, which validates and charges before the host is called.
 *
 * There is deliberately no io.read and no io.stdin. A sandbox has no console,
 * and inventing one that always returns nil would be a surface that looks like
 * it might one day do something.
 */

#include "luaext_iolib.h"

#include "luaext_alloc.h"
#include "luaext_error.h"
#include "luaext_openlibs.h"
#include "luaext_output.h"
#include "luaext_timers.h"
#include "luaext_vfs.h"
#include "luaext_vfs_path.h"

#include <lauxlib.h>
#include <lua.h>
#include <lualib.h>

#include <limits.h>

/* -------------------------------------------------------------------------
 * Writing to the sink
 * ---------------------------------------------------------------------- */

/*
 * Shared by io.write and the two stream objects' :write.
 *
 * Accepts strings and numbers, the way upstream's does, and refuses everything
 * else by name rather than stringifying it -- io.write(t) silently emitting
 * "table: 0x..." would leak a heap address, which the vendored tostring patch
 * exists to prevent elsewhere.
 */
static int luaext_iolib_write_values(lua_State *L, int first, bool is_stderr)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	int top = lua_gettop(L);
	int index;

	for (index = first; index <= top; index++) {
		const char *text;
		size_t length;

		if (lua_type(L, index) == LUA_TNUMBER) {
			/* Converted in place, which is what upstream does: the number
			 * becomes its string form on the stack and stays anchored. */
			text = lua_tolstring(L, index, &length);
		} else if (lua_type(L, index) == LUA_TSTRING) {
			text = lua_tolstring(L, index, &length);
		} else {
			return luaL_argerror(
				L, index,
				lua_pushfstring(L, "string or number expected, got %s", luaL_typename(L, index)));
		}

		/*
		 * Both refusals are fatal, exactly as print()'s overflow is: a script
		 * that could catch its own limit would write again. Each names the
		 * budget that actually refused, since the host tunes them separately.
		 */
		switch (luaext_output_write_channel(sandbox, text, length, is_stderr)) {
		case LUAEXT_OUTPUT_ACCEPTED:
			break;

		case LUAEXT_OUTPUT_REFUSED_BUDGET:
			luaext_error_raise(L, LUAEXT_ERR_OUTPUT, true,
							   "The sandbox has written all the output it is allowed");
			break;

		case LUAEXT_OUTPUT_REFUSED_MEMORY:
			luaext_error_raise(L, LUAEXT_ERR_MEMORY, true, "The output does not fit in %s",
							   luaext_alloc_refusal_name(sandbox->out.refused_by_host));
			break;
		}

		/*
		 * One argument can be one callback into the host, and a call may carry
		 * thousands of them, so the limits are read between arguments. The frame
		 * owns nothing here: the arguments are on the Lua stack, the bytes
		 * already written are counted by the sink, and a raise only ends the
		 * call early.
		 */
		LUAEXT_CHECK(L);
	}

	return 0;
}

static int luaext_iolib_write(lua_State *L)
{
	luaext_iolib_write_values(L, 1, false);

	/* Upstream returns the file so writes can be chained. io.write has no file
	 * to return here, so it returns the io table itself, which is what a chain
	 * would go on to use. */
	lua_pushvalue(L, lua_upvalueindex(1));

	return 1;
}

/* The stream objects. Upvalue 1 says which channel; argument 1 is self. */
static int luaext_iolib_stream_write(lua_State *L)
{
	bool is_stderr = lua_toboolean(L, lua_upvalueindex(1)) != 0;

	luaext_iolib_write_values(L, 2, is_stderr);

	lua_pushvalue(L, 1);

	return 1;
}

/*
 * A no-op that reports success.
 *
 * stdout and stderr are the sandbox's own sink, not files, and closing them
 * would mean a script could silence its own output and leave the host reading
 * an empty buffer wondering what happened. Upstream refuses to close the
 * standard streams too, so this matches rather than invents.
 */
static int luaext_iolib_stream_close(lua_State *L)
{
	lua_pushnil(L);
	lua_pushliteral(L, "cannot close a standard file");

	return 2;
}

static int luaext_iolib_stream_tostring(lua_State *L)
{
	bool is_stderr = lua_toboolean(L, lua_upvalueindex(1)) != 0;

	lua_pushstring(L, is_stderr ? "file (stderr)" : "file (stdout)");

	return 1;
}

/* Build io.stdout or io.stderr: a table with :write, :close and __tostring. */
static void luaext_iolib_push_stream(lua_State *L, bool is_stderr)
{
	lua_createtable(L, 0, 2);

	lua_pushboolean(L, is_stderr);
	lua_pushcclosure(L, luaext_iolib_stream_write, 1);
	lua_setfield(L, -2, "write");

	lua_pushcfunction(L, luaext_iolib_stream_close);
	lua_setfield(L, -2, "close");

	/* Its own metatable, so __tostring names the stream instead of printing the
	 * table's address -- the same disclosure the vendored tostring patch closes
	 * for every other value. */
	lua_createtable(L, 0, 2);

	lua_pushboolean(L, is_stderr);
	lua_pushcclosure(L, luaext_iolib_stream_tostring, 1);
	lua_setfield(L, -2, "__tostring");

	lua_pushboolean(L, 0);
	lua_setfield(L, -2, "__metatable");

	lua_setmetatable(L, -2);
}

/* -------------------------------------------------------------------------
 * File handles
 *
 * Everything below exists only when the vfs capability is granted. The rules it
 * enforces live in luaext_vfs.c; this half is the Lua surface over them.
 * ---------------------------------------------------------------------- */

/*
 * The path a backend FAILURE takes, as opposed to a refusal.
 *
 * luaext_vfs_call leaves a host exception PENDING rather than converting it, so
 * that the class the backend threw is what reaches the caller. Raising a bare
 * lua_error here instead would push whatever happens to be on the stack -- in
 * practice the half-built handle -- and the boundary would report that as a
 * RuntimeError naming a file, burying the database outage underneath it.
 */
static int luaext_iolib_failed(lua_State *L)
{
	return luaext_vfs_failed(L);
}

/* The refusal an orphaned handle gives for any backend crossing: its file was
 * removed or renamed, so a ranged read or write would address a path that is no
 * longer this handle's. */
static zend_string *luaext_iolib_orphaned_refusal(void)
{
	return zend_string_init(LUAEXT_VFS_ORPHANED_MESSAGE, strlen(LUAEXT_VFS_ORPHANED_MESSAGE), 0);
}

/* `nil, message` -- the conventional Lua shape for a refusal a script may
 * handle. Owns the refusal string: adopted into a collector-owned box BEFORE
 * the push, because lua_pushlstring can raise LUA_ERRMEM and a longjmp runs
 * no cleanup. The message is backend-authored and of no bounded size, so a
 * bare zend_string held in C would leak on exactly the error paths. */
static int luaext_iolib_refused(lua_State *L, zend_string *refusal)
{
	lua_pushnil(L);

	if (refusal != NULL) {
		luaext_vfs_anchor_adopt(L, LUAEXT_SB(L), refusal);
		lua_pushlstring(L, ZSTR_VAL(refusal), ZSTR_LEN(refusal));
		lua_remove(L, -2); /* the box; the bytes are Lua's own copy now */
	} else {
		lua_pushliteral(L, "the filesystem refused the operation");
	}

	return 2;
}

/*
 * luaL_checkudata alone proves only that the value WEARS the file metatable,
 * and under debugMutate a script can stamp that onto any userdata it holds --
 * so the payload is trusted only once luaext_vfs_handle_test() agrees the
 * bytes are a handle. Closed handles pass; callers that cannot use one ask
 * luaext_iolib_check_handle() instead.
 */
static luaext_vfs_handle *luaext_iolib_check_handle_any(lua_State *L, int index)
{
	luaext_vfs_handle *handle =
		(luaext_vfs_handle *)luaL_checkudata(L, index, LUAEXT_IOLIB_FILE_MT);

	if (luaext_vfs_handle_test(L, index) != handle) {
		luaL_typeerror(L, index, LUAEXT_IOLIB_FILE_MT);
	}

	return handle;
}

static luaext_vfs_handle *luaext_iolib_check_handle(lua_State *L, int index)
{
	luaext_vfs_handle *handle = luaext_iolib_check_handle_any(L, index);

	if (handle->closed) {
		luaL_error(L, "attempt to use a closed file");
	}

	return handle;
}

/*
 * Read `length` bytes at the handle's offset, pushing a string.
 *
 * The two backing strategies converge here: a buffered handle slices what it
 * already holds, a ranged one asks the backend. Returns -1 on failure with a
 * Lua error raised or `*refusal` set.
 */
static int luaext_iolib_read_bytes(lua_State *L, luaext_sandbox *sandbox, luaext_vfs_handle *handle,
								   uint64_t length, zend_string **refusal)
{
	*refusal = NULL;

	/* Re-checked here as well as at :read's door and at the top of each format
	 * in luaext_iolib_read_one(): a backend that re-enters the sandbox can close
	 * this very handle between two of its crossings, after which the buffer
	 * slice below, or the path pushed for a ranged call, would dereference the
	 * NULLs release left behind. The lines iterator makes the same per-step
	 * check for the same reason. */
	if (handle->closed) {
		luaL_error(L, "attempt to use a closed file");
		return -1;
	}

	if (!handle->ranged) {
		size_t available = ZSTR_LEN(handle->res->buffer);
		size_t start = handle->offset > available ? available : (size_t)handle->offset;
		size_t take = available - start;

		if ((uint64_t)take > length) {
			take = (size_t)length;
		}

		lua_pushlstring(L, ZSTR_VAL(handle->res->buffer) + start, take);
		handle->offset = start + take;

		return (int)take;
	}

	if (handle->orphaned) {
		*refusal = luaext_iolib_orphaned_refusal();
		return -1;
	}

	{
		zval args[3];
		zval result;
		size_t string_limit = sandbox->policy.limits.max_string_length;
		int produced;

		/*
		 * Defence only: the reply guard below keeps this offset within
		 * ZEND_LONG_MAX, and check_range bounds every offset a script sets, but
		 * the cast must never be the thing that finds out. A position past the
		 * limit would reach the backend as a negative integer.
		 */
		if (handle->offset > (uint64_t)ZEND_LONG_MAX) {
			luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
							   "A file offset past the largest position a backend can be given");
			return -1;
		}

		ZVAL_STR(&args[0], handle->res->path);
		ZVAL_LONG(&args[1], (zend_long)handle->offset);
		/*
		 * Clamped before it narrows. With maxFileBytes unlimited a "read it
		 * all" request arrives as UINT64_MAX, and the plain cast handed the
		 * backend -1 -- a negative length no implementation is prepared for.
		 * ZEND_LONG_MAX simply means "everything you have".
		 */
		ZVAL_LONG(&args[2], length > (uint64_t)ZEND_LONG_MAX ? ZEND_LONG_MAX : (zend_long)length);

		if (luaext_vfs_call(L, sandbox, "readRange", 3, args, &result, refusal) != LUAEXT_VFS_OK) {
			return -1;
		}

		if (Z_TYPE(result) != IS_STRING) {
			luaext_host_zval_release(sandbox, &result);
			luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
							   "RangedFileSystem::readRange() did not return a string");
			return -1;
		}

		/* The reply's length narrows to this function's int return; a backend
		 * answering more than INT_MAX bytes is refused rather than truncated
		 * into a wrong offset. */
		if (Z_STRLEN(result) > (size_t)INT_MAX) {
			luaext_host_zval_release(sandbox, &result);
			luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
							   "RangedFileSystem::readRange() returned more than the extension "
							   "can address in one read");
			return -1;
		}

		/*
		 * Refused BEFORE Lua sees the bytes, releasing the reply first: the
		 * vendored string-length gate makes lua_pushlstring raise past this
		 * limit, and that longjmp would leak the zval still held here. The
		 * same ordering the two guards above use, and a message that names
		 * the backend rather than the interpreter's generic one.
		 */
		if (string_limit != 0 && Z_STRLEN(result) > string_limit) {
			luaext_host_zval_release(sandbox, &result);
			luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
							   "RangedFileSystem::readRange() returned more than "
							   "Limits::$maxStringLength permits");
			return -1;
		}

		/*
		 * An honest reply to a read at the top of the range can still carry the
		 * offset past ZEND_LONG_MAX (readRange(PHP_INT_MAX, 512) answering the
		 * 512 bytes it was asked for). Refused before the offset moves, so no
		 * handle ever holds a position the backend cannot be given.
		 */
		if ((uint64_t)Z_STRLEN(result) > (uint64_t)ZEND_LONG_MAX - handle->offset) {
			luaext_host_zval_release(sandbox, &result);
			luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
							   "A file offset past the largest position a backend can be given");
			return -1;
		}

		/*
		 * Ownership moves out of the zval and into a collector-owned box
		 * BEFORE the push: the length gates above cannot stop lua_pushlstring
		 * raising LUA_ERRMEM at Limits::$memoryBytes, and that longjmp would
		 * leak a reply as large as the script asked to read.
		 */
		{
			zend_string *reply = Z_STR(result);

			ZVAL_UNDEF(&result);
			luaext_vfs_anchor_adopt(L, sandbox, reply);

			produced = (int)ZSTR_LEN(reply);
			luaext_vfs_note_bytes(sandbox, (size_t)produced);
			lua_pushlstring(L, ZSTR_VAL(reply), ZSTR_LEN(reply));
			lua_remove(L, -2); /* the box; the bytes are Lua's own copy now */
			handle->offset += (uint64_t)produced;
		}

		return produced;
	}
}

/*
 * Read up to and including the next newline.
 *
 * Ranged backends are read in chunks rather than a byte at a time: a line read
 * that cost one backend call per character would spend a script's whole
 * VfsQuota::$maxOperations on a single line.
 */
#define LUAEXT_IOLIB_LINE_CHUNK 512

static int luaext_iolib_read_line(lua_State *L, luaext_sandbox *sandbox, luaext_vfs_handle *handle,
								  bool keep_newline, zend_string **refusal)
{
	luaL_Buffer line;
	bool any = false;

	*refusal = NULL;

	if (!handle->ranged) {
		size_t available = ZSTR_LEN(handle->res->buffer);
		size_t start = handle->offset > available ? available : (size_t)handle->offset;
		const char *base = ZSTR_VAL(handle->res->buffer);
		const char *newline;
		size_t take;

		if (start >= available) {
			return 0;
		}

		newline = memchr(base + start, '\n', available - start);
		take = newline != NULL ? (size_t)(newline - (base + start)) + 1 : available - start;

		handle->offset = start + take;

		if (!keep_newline && newline != NULL) {
			take--;
		}

		lua_pushlstring(L, base + start, take);

		return 1;
	}

	/*
	 * Each chunk arrives as a Lua string on the stack, and once the buffer
	 * outgrows its inline array it keeps a box there too, so the two
	 * interleave. Only luaL_addvalue() pops the chunk correctly: with
	 * luaL_addlstring() the pop would hit the box instead, releasing the
	 * buffer's own storage while B->b still points into it.
	 */
	if (handle->orphaned) {
		*refusal = luaext_iolib_orphaned_refusal();
		return -1;
	}

	luaL_buffinit(L, &line);

	for (;;) {
		const char *chunk;
		size_t chunk_len;
		const char *newline;
		size_t take;
		bool last = false;

		/*
		 * Every pass is a crossing into the host, and a file with no newline
		 * makes as many of them as it has pieces. The limits are read at the top
		 * of the pass, where the frame holds only the line buffer: its box is a
		 * Lua value the error unwinds with the stack, and the handle's offset is
		 * already past the pieces taken, so what was read stays read.
		 */
		LUAEXT_CHECK(L);

		if (luaext_iolib_read_bytes(L, sandbox, handle, LUAEXT_IOLIB_LINE_CHUNK, refusal) < 0) {
			/* Hand the box back before leaving, rather than stranding it on the
			 * stack of a call that is about to report failure. */
			luaL_pushresult(&line);
			lua_pop(L, 1);
			return -1;
		}

		chunk = lua_tolstring(L, -1, &chunk_len);

		if (chunk_len == 0) {
			lua_pop(L, 1);
			break;
		}

		any = true;
		newline = memchr(chunk, '\n', chunk_len);
		take = chunk_len;

		if (newline != NULL) {
			size_t upto = (size_t)(newline - chunk) + 1;

			/* Read past the line; hand the rest back by rewinding, since a
			 * ranged handle has nowhere to keep it. */
			handle->offset -= (uint64_t)(chunk_len - upto);

			take = keep_newline ? upto : upto - 1;
			last = true;
		}

		/* addvalue takes whole values, so a partial take is copied first and
		 * the chunk it came from dropped. */
		if (take != chunk_len) {
			lua_pushlstring(L, chunk, take);
			lua_remove(L, -2);
		}

		luaL_addvalue(&line);

		if (last) {
			break;
		}
	}

	luaL_pushresult(&line);

	if (!any) {
		lua_pop(L, 1);
		return 0;
	}

	return 1;
}

/* One :read format. Pushes exactly one value (possibly nil) and returns 1, or
 * returns -1 when the backend failed. */
static int luaext_iolib_read_one(lua_State *L, luaext_sandbox *sandbox, luaext_vfs_handle *handle,
								 int index, zend_string **refusal)
{
	*refusal = NULL;

	/* Every format starts by judging the handle afresh. Pushing a Lua string
	 * can run a collection, and a script finaliser may close this file during
	 * it; the buffered line and whole-file formats never pass through
	 * read_bytes, so this check is their only guard. */
	if (handle->closed) {
		luaL_error(L, "attempt to use a closed file");
		return -1;
	}

	if (lua_type(L, index) == LUA_TNUMBER) {
		lua_Integer wanted = luaL_checkinteger(L, index);
		uint64_t end;

		if (!luaext_vfs_check_range(L, sandbox, (lua_Integer)handle->offset, wanted, &end)) {
			return -1;
		}

		if (luaext_iolib_read_bytes(L, sandbox, handle, (uint64_t)wanted, refusal) < 0) {
			return -1;
		}

		/* Upstream's rule: a zero-length result at end of file is nil, not "". */
		if (lua_rawlen(L, -1) == 0 && wanted > 0) {
			lua_pop(L, 1);
			lua_pushnil(L);
		}

		return 1;
	}

	{
		const char *format = luaL_checkstring(L, index);

		/* "*l" and "l" both, since 5.3 made the star optional and scripts in the
		 * wild still carry it. */
		if (format[0] == '*') {
			format++;
		}

		switch (format[0]) {
		case 'l':
		case 'L': {
			int got = luaext_iolib_read_line(L, sandbox, handle, format[0] == 'L', refusal);

			if (got < 0) {
				return -1;
			}

			if (got == 0) {
				lua_pushnil(L);
			}

			return 1;
		}

		case 'a': {
			/*
			 * Bounded by the per-file quota rather than by whatever the backend
			 * feels like returning: "read everything" is the one format where a
			 * script names no size, so the size has to come from the quota.
			 */
			size_t cap = sandbox->policy.vfs_quota.max_file_bytes;
			uint64_t wanted = cap != 0 ? (uint64_t)cap : UINT64_MAX;

			if (luaext_iolib_read_bytes(L, sandbox, handle, wanted, refusal) < 0) {
				return -1;
			}

			/* "a" answers with "" at end of file, never nil. */
			return 1;
		}

		case 'n':
			/*
			 * Refused rather than approximated. Reading a number means consuming
			 * exactly the characters that form one and no more, and a wrong
			 * answer here silently corrupts a script's data rather than failing.
			 */
			luaL_argerror(L, index,
						  "the \"n\" format is not supported; read bytes and use tonumber");
			return -1;

		default:
			luaL_argerror(L, index, lua_pushfstring(L, "invalid format \"%s\"", format));
			return -1;
		}
	}
}

static int luaext_iolib_file_read(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_vfs_handle *handle = luaext_iolib_check_handle(L, 1);
	int top = lua_gettop(L);
	int index;
	int produced = 0;
	zend_string *refusal = NULL;

	if (!handle->readable) {
		return luaext_iolib_refused(L, zend_string_init("the file is not open for reading",
														strlen("the file is not open for reading"),
														0));
	}

	if (top == 1) {
		/* No format: one line without its newline, as upstream defaults. */
		int got = luaext_iolib_read_line(L, sandbox, handle, false, &refusal);

		if (got < 0) {
			return refusal != NULL ? luaext_iolib_refused(L, refusal) : luaext_iolib_failed(L);
		}

		if (got == 0) {
			lua_pushnil(L);
		}

		return 1;
	}

	luaL_checkstack(L, top, "luaext: too many read formats");

	for (index = 2; index <= top; index++) {
		/* One format is at least one crossing into the host. Nothing is owned
		 * between formats: the results so far are on the Lua stack and the
		 * handle's offset already covers them. */
		LUAEXT_CHECK(L);

		if (luaext_iolib_read_one(L, sandbox, handle, index, &refusal) < 0) {
			return refusal != NULL ? luaext_iolib_refused(L, refusal) : luaext_iolib_failed(L);
		}

		produced++;

		/* Upstream stops at the first format that yields nil. */
		if (lua_isnil(L, -1)) {
			break;
		}
	}

	return produced;
}

static int luaext_iolib_file_write(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_vfs_handle *handle = luaext_iolib_check_handle(L, 1);
	int top = lua_gettop(L);
	int index;

	if (!handle->writable) {
		return luaext_iolib_refused(L, zend_string_init("the file is not open for writing",
														strlen("the file is not open for writing"),
														0));
	}

	for (index = 2; index <= top; index++) {
		const char *data;
		size_t length;
		uint64_t end;
		zend_string *payload = NULL;
		char range_reason[LUAEXT_VFS_RANGE_REASON_SIZE];

		/*
		 * Read before the payload is anchored, so the frame owns nothing: the
		 * earlier arguments are written, counted against the quota and past the
		 * handle's offset, and the raise leaves the file open for a later call
		 * to write to or close.
		 */
		LUAEXT_CHECK(L);

		/* Re-checked each pass: writeRange crosses into the host once per
		 * argument, and a backend that re-enters the sandbox can close this
		 * very handle between two of them — the next pass would then push
		 * the NULL path release left behind. */
		if (handle->closed) {
			return luaL_error(L, "attempt to use a closed file");
		}

		if (lua_type(L, index) != LUA_TNUMBER && lua_type(L, index) != LUA_TSTRING) {
			return luaL_argerror(
				L, index,
				lua_pushfstring(L, "string or number expected, got %s", luaL_typename(L, index)));
		}

		data = lua_tolstring(L, index, &length);

		/* Converting a number builds a Lua string and may run a collection,
		 * whose finalisers can close this file (buffer released, NULL). The
		 * check is repeated here so both branches judge the handle after it. */
		if (handle->closed) {
			return luaL_error(L, "attempt to use a closed file");
		}

		/*
		 * A ranged write anchors its payload FIRST. Anchoring can force a
		 * collection (a refused charge retries after one), and a collection
		 * runs script finalisers: one holding this file can close it (path
		 * released, NULL) or seek it anywhere. So nothing about the handle is
		 * judged until the anchor is in place, and the pass re-checks the
		 * handle after it -- the box is the top slot while the pass runs.
		 */
		if (handle->ranged) {
			/* A write the range check will refuse is refused BEFORE anything is
			 * held: the copy would be useless, and under memory pressure its
			 * charge would turn a catchable VfsError into a fatal limit. The
			 * verdict is repeated below, because a finaliser run by the anchor
			 * can move the offset. */
			if (!luaext_vfs_range_verdict(sandbox, (lua_Integer)handle->offset, (lua_Integer)length,
										  &end, range_reason, sizeof(range_reason))) {
				luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s", range_reason);
			}

			payload = luaext_vfs_anchor_string(L, sandbox, data, length);

			if (payload == NULL) {
				return lua_error(L);
			}

			if (handle->closed) {
				luaext_vfs_anchor_drop(L, sandbox);
				return luaL_error(L, "attempt to use a closed file");
			}
		}

		if (handle->append) {
			handle->offset = handle->ranged ? handle->offset : ZSTR_LEN(handle->res->buffer);
		}

		/*
		 * The quota is judged on where this write ENDS, not on how much it
		 * carries. A one-byte write at a huge offset asks the backend to hold a
		 * file that large, and luaext_vfs_check_range is where that is refused.
		 */
		if (!luaext_vfs_range_verdict(sandbox, (lua_Integer)handle->offset, (lua_Integer)length,
									  &end, range_reason, sizeof(range_reason))) {
			/* The payload box is released BEFORE the error is raised: its charge
			 * is only ever returned by its own finaliser, which an emergency
			 * collection never runs, so a box left to the collector would hold
			 * its bytes against the budget while the script holds nothing. */
			if (handle->ranged) {
				luaext_vfs_anchor_drop(L, sandbox);
			}

			luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s", range_reason);
		}

		if (handle->ranged) {
			zval args[3];
			zval result;
			bool was_ghost;
			zend_string *refusal = NULL;

			if (handle->orphaned) {
				luaext_vfs_anchor_drop(L, sandbox);
				return luaext_iolib_refused(L, luaext_iolib_orphaned_refusal());
			}

			/*
			 * The payload is ANCHORED IN LUA, not owned here, and that is the
			 * whole point. A borrowed ZVAL_STR is not an option -- the bytes are
			 * Lua's and the backend may keep what it is handed -- so a copy has
			 * to exist, and it must be released on every path. luaext_vfs_call()
			 * can raise when the operations quota refuses the write, which skips
			 * any release placed after the call and would leak the whole payload,
			 * at whatever size the script picked.
			 */
			was_ghost = handle->slot_charged;

			ZVAL_STR(&args[0], handle->res->path);
			ZVAL_LONG(&args[1], (zend_long)handle->offset);
			ZVAL_STR(&args[2], payload);

			if (luaext_vfs_call(L, sandbox, "writeRange", 3, args, &result, &refusal) !=
				LUAEXT_VFS_OK) {
				/* The payload box is the top slot on every outcome: free the
				 * copy and its charge now, before a refusal pushes its own box. */
				luaext_vfs_anchor_drop(L, sandbox);
				return refusal != NULL ? luaext_iolib_refused(L, refusal) : luaext_iolib_failed(L);
			}

			/* The callee's own reference keeps whatever the backend kept; ours
			 * goes now, so a loop of large writes never waits on the collector. */
			luaext_vfs_anchor_drop(L, sandbox);

			luaext_vfs_note_bytes(sandbox, length);
			luaext_host_zval_release(sandbox, &result);

			/* The file exists now, so the slot taken for it at open is spent. */
			luaext_vfs_note_ghost_written(sandbox, handle, was_ghost);
		} else {
			/*
			 * Splice into the buffer. The write may land past the current end,
			 * in which case the gap is zero-filled the way a real file's is.
			 */
			size_t old_len = ZSTR_LEN(handle->res->buffer);
			size_t start = (size_t)handle->offset;
			size_t new_len = (size_t)end > old_len ? (size_t)end : old_len;
			zend_string *grown;

			if (new_len > old_len &&
				!luaext_vfs_charge_buffer_public(L, sandbox, handle, new_len - old_len,
												 _ZSTR_STRUCT_SIZE(new_len))) {
				return lua_error(L);
			}

			/*
			 * A buffer the host also holds (shared with the backend that
			 * returned it, or interned) is copied by the realloc whatever the
			 * length does, so a write that changes nothing in size still
			 * allocates a whole new block. The growing case asked above, with
			 * this same block as the demand.
			 */
			if (new_len <= old_len &&
				(ZSTR_IS_INTERNED(handle->res->buffer) || GC_REFCOUNT(handle->res->buffer) > 1) &&
				!luaext_alloc_host_headroom(_ZSTR_STRUCT_SIZE(new_len))) {
				luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
								   "Copying %zu byte(s) of file data does not fit in %s", new_len,
								   luaext_alloc_refusal_name(true));
			}

			grown = zend_string_realloc(handle->res->buffer, new_len, 0);

			if (start > old_len) {
				memset(ZSTR_VAL(grown) + old_len, 0, start - old_len);
			}

			memcpy(ZSTR_VAL(grown) + start, data, length);
			ZSTR_VAL(grown)[new_len] = '\0';

			handle->res->buffer = grown;
			handle->dirty = true;
			handle->revision++;
		}

		handle->offset = end;
	}

	lua_pushvalue(L, 1);

	return 1;
}

static int luaext_iolib_file_seek(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_vfs_handle *handle = luaext_iolib_check_handle(L, 1);
	const char *whence = luaL_optstring(L, 2, "cur");
	lua_Integer offset = luaL_optinteger(L, 3, 0);
	int64_t base;
	int64_t target;

	if (strcmp(whence, "set") == 0) {
		base = 0;
	} else if (strcmp(whence, "cur") == 0) {
		base = (int64_t)handle->offset;
	} else if (strcmp(whence, "end") == 0) {
		if (handle->ranged) {
			zval args[1];
			zval result;
			zend_string *refusal = NULL;

			if (handle->orphaned) {
				return luaext_iolib_refused(L, luaext_iolib_orphaned_refusal());
			}

			ZVAL_STR(&args[0], handle->res->path);

			if (luaext_vfs_call(L, sandbox, "stat", 1, args, &result, &refusal) != LUAEXT_VFS_OK) {
				return refusal != NULL ? luaext_iolib_refused(L, refusal) : luaext_iolib_failed(L);
			}

			base = 0;

			if (Z_TYPE(result) == IS_OBJECT) {
				zval *size = zend_read_property(luaext_ce_file_stat, Z_OBJ(result), "size",
												strlen("size"), 1, NULL);

				if (size != NULL && Z_TYPE_P(size) == IS_LONG) {
					base = (int64_t)Z_LVAL_P(size);
				}
			}

			luaext_host_zval_release(sandbox, &result);
		} else {
			base = (int64_t)ZSTR_LEN(handle->res->buffer);
		}
	} else {
		return luaL_argerror(L, 2, lua_pushfstring(L, "invalid option \"%s\"", whence));
	}

	/*
	 * Checked before the addition is used. A script choosing both the base and
	 * the offset can name a pair that wraps, and a wrapped position would pass
	 * every quota test while describing somewhere else entirely.
	 */
	if ((offset > 0 && base > INT64_MAX - offset) || (offset < 0 && base < INT64_MIN - offset)) {
		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s",
						   "That seek does not fit in a 64-bit file position");
		return lua_error(L);
	}

	target = base + (int64_t)offset;

	if (target < 0) {
		return luaext_iolib_refused(
			L, zend_string_init("cannot seek before the start of the file",
								strlen("cannot seek before the start of the file"), 0));
	}

	if (!luaext_vfs_check_range(L, sandbox, (lua_Integer)target, 0, NULL)) {
		return lua_error(L);
	}

	handle->offset = (uint64_t)target;
	lua_pushinteger(L, (lua_Integer)target);

	return 1;
}

static int luaext_iolib_file_close(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_vfs_handle *handle = luaext_iolib_check_handle_any(L, 1);
	zend_string *refusal = NULL;

	if (handle->closed) {
		lua_pushboolean(L, 1);
		return 1;
	}

	/* Out of the open table whatever the outcome: the handle is released even
	 * when the backend refuses the final write, and a closed handle left keyed
	 * there is Lua heap nothing can ever collect. */
	if (!luaext_vfs_handle_close(L, sandbox, handle, &refusal)) {
		luaext_vfs_handle_forget(L, 1);

		return refusal != NULL ? luaext_iolib_refused(L, refusal) : luaext_iolib_failed(L);
	}

	luaext_vfs_handle_forget(L, 1);

	lua_pushboolean(L, 1);

	return 1;
}

static int luaext_iolib_file_flush(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	luaext_vfs_handle *handle = luaext_iolib_check_handle(L, 1);

	/* Nowhere for the bytes to go: the file was removed or renamed under this
	 * handle. The handle stays open and dirty, so close() says the same. */
	if (handle->orphaned && handle->dirty) {
		return luaext_iolib_refused(L, luaext_iolib_orphaned_refusal());
	}

	if (handle->dirty && handle->res->buffer != NULL) {
		zval args[2];
		zval result;
		zend_string *refusal = NULL;

		/* The backend may re-enter and close or rewrite this handle, so what was
		 * sent is remembered here and the handle is re-checked afterwards. The
		 * call frame holds its own references to the path and buffer, which keeps
		 * the borrowed strings valid while the handle is released underneath. */
		size_t sent = ZSTR_LEN(handle->res->buffer);
		uint32_t revision = handle->revision;
		bool was_ghost = handle->slot_charged;

		ZVAL_STR(&args[0], handle->res->path);
		ZVAL_STR(&args[1], handle->res->buffer);

		if (luaext_vfs_call(L, sandbox, "write", 2, args, &result, &refusal) != LUAEXT_VFS_OK) {
			return refusal != NULL ? luaext_iolib_refused(L, refusal) : luaext_iolib_failed(L);
		}

		/*
		 * These bytes reached the backend HERE, so they are counted here --
		 * exactly as the close path counts its own flush. Clearing `dirty`
		 * below means close() will not write (or count) them again, so
		 * skipping this line left every flushed byte out of
		 * stats()->vfsBytes.
		 */
		luaext_vfs_note_bytes(sandbox, sent);

		luaext_host_zval_release(sandbox, &result);

		/* The file exists now, so a slot taken for it at open is spent. */
		luaext_vfs_note_ghost_written(sandbox, handle, was_ghost);

		if (handle->closed) {
			return luaL_error(L, "attempt to use a closed file");
		}

		/* Bytes written during the crossing were never sent: stay dirty. */
		if (handle->revision == revision) {
			handle->dirty = false;
		}
	}

	lua_pushvalue(L, 1);

	return 1;
}

/*
 * Releases memory only -- never the backend.
 *
 * A flush here would call PHP from inside Lua's collector, which is the hazard
 * luaext_defer.c exists for. It cannot be needed either: the call-scoped sweep
 * has already closed every handle by the time any of them can become garbage,
 * so a dirty buffer reaching this point would mean the sweep was skipped.
 */
static int luaext_iolib_file_gc(lua_State *L)
{
	/* Identity-gated: __gc fires through whatever metatable the value wears at
	 * collection time, so what arrives here need not be a handle at all. */
	luaext_vfs_handle *handle = luaext_vfs_handle_test(L, 1);
	luaext_sandbox *sandbox = LUAEXT_SB(L);

	if (handle != NULL && sandbox != NULL) {
		luaext_vfs_handle_gc(sandbox, handle);
	}

	return 0;
}

/*
 * __close, so `local f <close> = io.open(...)` works the way stock Lua 5.5
 * promises. Upstream reuses f_gc for both slots; here the two differ, because
 * only one of them may talk to the host: a <close> slot runs in the
 * interpreter at scope exit, where a flush is exactly what :close() would do
 * -- EXCEPT when the scope is ending because a host exception is already in
 * flight, where the engine refuses backend calls and this takes the sweep's
 * forfeit instead: release the memory, skip the flush.
 */
static int luaext_iolib_file_closevar(lua_State *L)
{
	if (EG(exception) != NULL) {
		return luaext_iolib_file_gc(L);
	}

	return luaext_iolib_file_close(L);
}

static int luaext_iolib_file_tostring(lua_State *L)
{
	luaext_vfs_handle *handle = luaext_iolib_check_handle_any(L, 1);

	/* The virtual path, never a host path and never an address. */
	if (handle->closed) {
		lua_pushliteral(L, "file (closed)");
	} else {
		lua_pushfstring(L, "file (%s)", ZSTR_VAL(handle->res->path));
	}

	return 1;
}

/* -------------------------------------------------------------------------
 * io.open, io.lines, io.close
 * ---------------------------------------------------------------------- */

static int luaext_iolib_open_with_path(lua_State *L, luaext_sandbox *sandbox, int box_index)
{
	const char *mode = luaL_optstring(L, 2, "r");
	zend_string *path;
	zend_string *refusal = NULL;

	/* Raised before the path box is charged: a raise cannot release it. */
	luaext_vfs_check_open_request(L, sandbox, mode);

	path = luaext_vfs_path_from_lua(L, sandbox, 1);

	if (path == NULL) {
		return lua_error(L);
	}

	/*
	 * `path` is borrowed from a box on the stack, so this frame owns nothing
	 * across the open. It has to be that way: luaext_vfs_open() raises rather
	 * than returns for every quota it enforces, and a raise longjmps past
	 * whatever this frame is holding.
	 */
	if (!luaext_vfs_open(L, sandbox, path, mode, &refusal)) {
		if (refusal != NULL) {
			return luaext_iolib_refused(L, refusal);
		}

		/* A backend exception is raised, and RuntimeError is catchable: the box
		 * goes back first, since the wrapper's release is past the longjmp. */
		luaext_vfs_anchor_release(L, sandbox, box_index);

		return luaext_iolib_failed(L);
	}

	return 1;
}

static int luaext_iolib_open(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	/* The path box lands directly above the caller's arguments. */
	int box_index = lua_gettop(L) + 1;
	int produced = luaext_iolib_open_with_path(L, sandbox, box_index);

	/* Returned with the box below the results: its charge goes back now, not at
	 * the next full collection, which an emergency one never is. The handle took
	 * its own reference to the path. */
	luaext_vfs_anchor_release(L, sandbox, box_index);

	return produced;
}

/*
 * Formats a single lines() iterator may carry.
 *
 * Each one becomes an upvalue and Lua caps a closure at 255 of those, so this
 * has to be below that with room for the three the iterator uses itself. It is
 * far past any real use: upstream's own examples pass one.
 */
#define LUAEXT_IOLIB_MAX_LINE_FORMATS 200

/*
 * The iterator io.lines and file:lines hand back.
 *
 * Upvalue 1 is the handle, 2 whether reaching the end should close it, 3 how
 * many formats follow, and 4.. the formats themselves.
 *
 * Both lines() functions accept formats -- Lua's signature is
 * `io.lines(filename, ...)` -- and the iterator reads each one through
 * luaext_iolib_read_one(), the same function :read() uses, so the two cannot
 * answer differently. Ignoring the formats would silently return the wrong
 * bytes: `f:lines("L")` would drop the newline it was asked to keep, with no
 * error.
 */
static int luaext_iolib_lines_iter(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	/* Identity-gated: debug.setupvalue can swap a C closure's upvalue, so the
	 * slot may hold any value a debugMutate script chose, not our handle. */
	luaext_vfs_handle *handle = luaext_vfs_handle_test(L, lua_upvalueindex(1));
	bool close_at_end = lua_toboolean(L, lua_upvalueindex(2)) != 0;
	int formats = (int)lua_tointeger(L, lua_upvalueindex(3));
	zend_string *refusal = NULL;
	int produced = 0;
	int index;

	if (handle == NULL || handle->closed) {
		return 0;
	}

	/*
	 * The formats go back onto a cleared stack at 1..formats, so read_one()
	 * finds them where it expects an argument, and its results land above.
	 *
	 * Room for both, therefore: the peak is the formats plus one result each,
	 * not the formats alone. Without the results counted, read_one() would
	 * push past the allocation once more than two formats were given, and
	 * nothing objects in a release build -- api_check needs LUA_USE_APICHECK,
	 * which only the debug configuration defines. LUAEXT_IOLIB_MAX_LINE_FORMATS
	 * bounds it.
	 */
	lua_settop(L, 0);
	luaL_checkstack(L, 2 * formats + 2, "too many formats for one lines() iterator");

	for (index = 0; index < formats; index++) {
		lua_pushvalue(L, lua_upvalueindex(4 + index));
	}

	for (index = 1; index <= formats; index++) {
		int got;

		/* Each format is a crossing, and one step may carry up to the format
		 * maximum. The handle is only borrowed from the closure and is not
		 * touched again after a raise; the file stays open, owned by the
		 * handle table, for a later call to read or close. */
		LUAEXT_CHECK(L);

		got = luaext_iolib_read_one(L, sandbox, handle, index, &refusal);

		if (got < 0) {
			return refusal != NULL ? luaext_iolib_refused(L, refusal) : luaext_iolib_failed(L);
		}

		produced++;

		/* Stop at the first format that read nothing: the ones after it would
		 * be reading past the end of the file. */
		if (lua_isnil(L, -1)) {
			break;
		}
	}

	/* The FIRST result decides whether the loop goes round again, which is what
	 * makes `for line in f:lines("l", "l")` end on the pair that runs out. */
	if (!lua_isnil(L, formats + 1)) {
		return produced;
	}

	if (close_at_end) {
		(void)luaext_vfs_handle_close(L, sandbox, handle, &refusal);

		if (refusal != NULL) {
			zend_string_release(refusal);
		}

		/* The loop's own handle: nobody else will ever close it, so nothing else
		 * would take it out of the table either. */
		lua_pushvalue(L, lua_upvalueindex(1));
		luaext_vfs_handle_forget(L, -1);
		lua_pop(L, 1);
	}

	return 0;
}

/*
 * Build the iterator closure over a handle already on the stack top, taking the
 * formats from `first`..`last` of the caller's arguments.
 *
 * Shared so io.lines and file:lines cannot drift apart, which is how the format
 * argument came to be honoured by neither.
 */
static void luaext_iolib_push_lines_iter(lua_State *L, int handle_index, bool close_at_end,
										 int first, int last)
{
	int formats = last >= first ? last - first + 1 : 0;
	int index;

	luaL_argcheck(L, formats <= LUAEXT_IOLIB_MAX_LINE_FORMATS, first, "too many formats");
	luaL_checkstack(L, formats + 4, "too many formats for one lines() iterator");

	lua_pushvalue(L, handle_index);
	lua_pushboolean(L, close_at_end ? 1 : 0);

	/* No format means a line, the same default :read() applies. Materialised
	 * here rather than special-cased in the iterator, so the iterator has one
	 * shape for every call. */
	if (formats == 0) {
		lua_pushinteger(L, 1);
		lua_pushliteral(L, "l");
		lua_pushcclosure(L, luaext_iolib_lines_iter, 4);

		return;
	}

	lua_pushinteger(L, formats);

	for (index = first; index <= last; index++) {
		lua_pushvalue(L, index);
	}

	lua_pushcclosure(L, luaext_iolib_lines_iter, 3 + formats);
}

static int luaext_iolib_file_lines(lua_State *L)
{
	(void)luaext_iolib_check_handle(L, 1);

	/* the script opened it; the script closes it */
	luaext_iolib_push_lines_iter(L, 1, false, 2, lua_gettop(L));

	return 1;
}

static int luaext_iolib_lines(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	zend_string *path;
	zend_string *refusal = NULL;

	/* Counted BEFORE anything else pushes: canonicalising leaves its path box on
	 * the stack and opening leaves the handle, so the caller's own arguments are
	 * only identifiable from here. */
	int last_format = lua_gettop(L);

	/* Every catchable raise happens before the path box exists, the format count
	 * included: push_lines_iter's own check would run after the box is charged. */
	luaL_argcheck(L, last_format - 1 <= LUAEXT_IOLIB_MAX_LINE_FORMATS, 2, "too many formats");
	luaext_vfs_check_open_request(L, sandbox, "r");

	path = luaext_vfs_path_from_lua(L, sandbox, 1);

	if (path == NULL) {
		return lua_error(L);
	}

	if (!luaext_vfs_open(L, sandbox, path, "r", &refusal)) {
		/*
		 * Fatal, unlike io.open's nil. io.lines is used directly in a for
		 * clause, where a nil is not a value the loop can act on -- upstream
		 * raises here for the same reason.
		 *
		 * The message is built into a Lua string BEFORE the anchor release below
		 * frees the box that holds `path`, and the raise reads that Lua string.
		 * `path` must not be read after luaext_vfs_anchor_release(): passing
		 * ZSTR_VAL(path) to the raise would be a use-after-free.
		 */
		if (refusal == NULL) {
			/* A host failure with its exception pending: it goes outward as it
			 * is, the way io.open returns it, rather than being converted into
			 * an error of this function's own that would shadow it. The box
			 * goes back first, since the wrapper's release is past the
			 * longjmp. */
			luaext_vfs_anchor_release(L, sandbox, last_format + 1);

			return luaext_iolib_failed(L);
		}

		zend_string_release(refusal);

		lua_pushfstring(L, "Cannot open '%s' for reading", ZSTR_VAL(path));
		luaext_vfs_anchor_release(L, sandbox, last_format + 1);
		luaext_error_raise(L, LUAEXT_ERR_VFS, false, "%s", lua_tostring(L, -1));
		return lua_error(L);
	}

	/* io.lines owns the handle, so the end of the file closes it. */
	luaext_iolib_push_lines_iter(L, lua_gettop(L), true, 2, last_format);

	/* The path box is below the iterator on return: its charge goes back now. */
	luaext_vfs_anchor_release(L, sandbox, last_format + 1);

	return 1;
}

static int luaext_iolib_close(lua_State *L)
{
	if (lua_gettop(L) == 0) {
		/* No default output file to close: io.write goes to the sandbox's sink,
		 * which the host owns. */
		lua_pushboolean(L, 1);
		return 1;
	}

	return luaext_iolib_file_close(L);
}

/* Build the shared handle metatable once, into the registry. */
static void luaext_iolib_install_file_mt(lua_State *L)
{
	static const luaL_Reg methods[] = {
		{"read", luaext_iolib_file_read},
		{"write", luaext_iolib_file_write},
		{"seek", luaext_iolib_file_seek},
		{"close", luaext_iolib_file_close},
		{"flush", luaext_iolib_file_flush},
		{"lines", luaext_iolib_file_lines},
		{NULL, NULL},
	};

	luaL_newmetatable(L, LUAEXT_IOLIB_FILE_MT);

	lua_createtable(L, 0, 6);
	luaL_setfuncs(L, methods, 0);
	lua_setfield(L, -2, "__index");

	lua_pushcfunction(L, luaext_iolib_file_gc);
	lua_setfield(L, -2, "__gc");

	lua_pushcfunction(L, luaext_iolib_file_closevar);
	lua_setfield(L, -2, "__close");

	lua_pushcfunction(L, luaext_iolib_file_tostring);
	lua_setfield(L, -2, "__tostring");

	/* Unreachable from Lua, so a script cannot reach __gc or __index and cannot
	 * attach the metatable to a table of its own making. */
	lua_pushboolean(L, 0);
	lua_setfield(L, -2, "__metatable");

	/* Also keyed by address, which is how luaext_vfs_open finds it without
	 * paying for a string lookup on every open. */
	lua_pushvalue(L, -1);
	lua_rawsetp(L, LUA_REGISTRYINDEX, &luaext_key_filemt);

	lua_pop(L, 1);
}

/* -------------------------------------------------------------------------
 * Install
 * ---------------------------------------------------------------------- */

bool luaext_iolib_install(lua_State *L, luaext_sandbox *sandbox)
{
	luaL_checkstack(L, 8, "luaext: no stack to build the io library");

	lua_createtable(L, 0, 4);

	/*
	 * io.write needs the table itself as an upvalue so it can return it for
	 * chaining, which means the closure is built after the table exists and
	 * before the table is named.
	 */
	lua_pushvalue(L, -1);
	lua_pushcclosure(L, luaext_iolib_write, 1);
	lua_setfield(L, -2, "write");

	luaext_iolib_push_stream(L, false);
	lua_setfield(L, -2, "stdout");

	luaext_iolib_push_stream(L, true);
	lua_setfield(L, -2, "stderr");

	/*
	 * The filesystem half, only when there is a filesystem behind it.
	 *
	 * Gate stubs rather than gaps. The stub is truthy but raises
	 * FeatureNotGrantedError naming the capability, which cannot be confused
	 * with a backend that is merely down (that is a catchable `nil, message`
	 * from a real io.open).
	 */
	if (luaext_vfs_available(sandbox)) {
		luaext_iolib_install_file_mt(L);

		lua_pushcfunction(L, luaext_iolib_open);
		lua_setfield(L, -2, "open");

		lua_pushcfunction(L, luaext_iolib_lines);
		lua_setfield(L, -2, "lines");

		lua_pushcfunction(L, luaext_iolib_close);
		lua_setfield(L, -2, "close");
	} else {
		luaext_openlibs_push_gate_stub(L, "io.open", "vfs");
		lua_setfield(L, -2, "open");

		luaext_openlibs_push_gate_stub(L, "io.lines", "vfs");
		lua_setfield(L, -2, "lines");

		luaext_openlibs_push_gate_stub(L, "io.close", "vfs");
		lua_setfield(L, -2, "close");
	}

	lua_setglobal(L, LUA_IOLIBNAME);

	return true;
}
