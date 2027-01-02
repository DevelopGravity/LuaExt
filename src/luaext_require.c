/*
 * luaext — require(). See luaext_require.h for the six steps and why.
 */

#include "luaext_defer.h"
#include "luaext_require.h"

#include "luaext_error.h"
#include "luaext_seal.h"
#include "luaext_timers.h"
#include "luaext_vfs.h"
#include "luaext_vfs_path.h"

#include <lauxlib.h>
#include <lua.h>

#include <Zend/zend_exceptions.h>
#include <Zend/zend_interfaces.h>
#include <Zend/zend_object_handlers.h>

#include <string.h>

/* -------------------------------------------------------------------------
 * Configuration
 * ---------------------------------------------------------------------- */

static zval *luaext_require_property(zval *config, const char *name)
{
	if (config == NULL || Z_TYPE_P(config) != IS_OBJECT) {
		return NULL;
	}

	return zend_read_property(luaext_ce_sandbox_config, Z_OBJ_P(config), name, strlen(name), 1,
							  NULL);
}

bool luaext_require_init_from_config(luaext_sandbox *sandbox, zval *config)
{
	zval *resolver = luaext_require_property(config, "moduleResolver");
	zval *paths = luaext_require_property(config, "modulePaths");

	ZVAL_UNDEF(&sandbox->module_resolver_zv);
	ZVAL_UNDEF(&sandbox->module_paths_zv);
	sandbox->require_depth = 0;

	if (resolver != NULL && Z_TYPE_P(resolver) == IS_OBJECT) {
		ZVAL_COPY(&sandbox->module_resolver_zv, resolver);
	}

	if (paths != NULL && Z_TYPE_P(paths) == IS_ARRAY) {
		ZVAL_COPY(&sandbox->module_paths_zv, paths);
	}

	return true;
}

void luaext_require_shutdown(luaext_sandbox *sandbox)
{
	if (sandbox == NULL) {
		return;
	}

	/* Queued, not released: the resolver may be the last reference to a host object, and its
	 * destructor runs in the last drain (see luaext_output_shutdown). */
	if (Z_TYPE(sandbox->module_resolver_zv) == IS_OBJECT) {
		luaext_defer_zval(sandbox, &sandbox->module_resolver_zv);
	}

	if (Z_TYPE(sandbox->module_paths_zv) == IS_ARRAY) {
		luaext_defer_zval(sandbox, &sandbox->module_paths_zv);
	}

	ZVAL_UNDEF(&sandbox->module_resolver_zv);
	ZVAL_UNDEF(&sandbox->module_paths_zv);
	sandbox->require_depth = 0;
}

/* -------------------------------------------------------------------------
 * Names
 * ---------------------------------------------------------------------- */

/*
 * Whether `name` is one require() will look for.
 *
 * A module name is substituted into a search pattern and becomes a VFS path, so
 * anything permitted here is something the host's backend can be asked for. The
 * grammar is therefore deliberately narrower than "a Lua string": letters,
 * digits, underscore, dot and hyphen, and no ".." anywhere -- a dot is legal
 * because module names conventionally use them as separators, and it is exactly
 * that convention which makes ".." reachable if it is not refused here.
 */
static bool luaext_require_name_ok(const char *name, size_t len)
{
	size_t index;

	if (len == 0 || len > LUAEXT_REQUIRE_MAX_NAME) {
		return false;
	}

	for (index = 0; index < len; index++) {
		char c = name[index];

		if (!((c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') ||
			  c == '_' || c == '.' || c == '-')) {
			return false;
		}

		/* Refused wherever it appears, not merely as a whole component: the name
		 * is pasted into a pattern, so "a..b" would reach the canonicaliser as a
		 * traversal it then has to argue about. Better it never forms one. */
		if (c == '.' && index + 1 < len && name[index + 1] == '.') {
			return false;
		}
	}

	return true;
}

/* -------------------------------------------------------------------------
 * The registry tables
 * ---------------------------------------------------------------------- */

static void luaext_require_push_table(lua_State *L, const char *key)
{
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, key) == LUA_TTABLE) {
		return;
	}

	lua_pop(L, 1);
	lua_createtable(L, 0, 8);
	lua_pushvalue(L, -1);
	lua_rawsetp(L, LUA_REGISTRYINDEX, key);
}

/* -------------------------------------------------------------------------
 * Loading resolved source
 * ---------------------------------------------------------------------- */

/*
 * Compile `code` and leave the chunk on the stack.
 *
 * Text mode unless the host both granted loadBytecode AND the source says it is
 * bytecode. Lua has no bytecode verifier, so "bt" here is the same boundary
 * compile() guards: a resolver that can hand back a binary chunk can hand back
 * native execution, which is why the capability gates it rather than the source
 * flag alone.
 *
 * The capability is not vouching, though. This is the third door into the
 * unverified binary loader -- compileBinary() and the script's own load() are
 * the other two, and both refuse a blob nothing can vouch for -- so a binary
 * module answers the same one question compileBinary() asks: a sealed blob is
 * verified against the mode THIS SANDBOX is configured for, and an unsealed one
 * loads only where luaext.allow_raw_bytecode accepts raw bytes process-wide.
 */
static bool luaext_require_load(lua_State *L, luaext_sandbox *sandbox, const char *code,
								size_t code_len, const char *chunk_name, bool is_bytecode)
{
	size_t max_source = sandbox->policy.limits.max_source_bytes;
	bool allow_binary = is_bytecode && luaext_has_cap(&sandbox->policy, LUAEXT_CAP_LOAD_BYTECODE);
	int status;

	if (is_bytecode && !allow_binary) {
		luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "%s",
						   "That module is bytecode, and this sandbox was not granted the "
						   "loadBytecode capability");
		return false;
	}

	if (allow_binary) {
		if (luaext_seal_is_sealed(code, code_len)) {
			/* The payload points into the Lua-owned blob on the stack, so it
			 * outlives everything up to and including the load below. */
			const char *payload = NULL;
			size_t payload_len = 0;

			if (!luaext_seal_open(code, code_len, (luaext_seal_algo)sandbox->policy.seal_mode,
								  sandbox->policy.bytecode_key, sandbox->policy.bytecode_key_len,
								  &payload, &payload_len)) {
				luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "%s",
								   "That module's bytecode does not verify: it was sealed by a "
								   "sandbox configured differently -- another SealMode, or "
								   "another SandboxConfig::$bytecodeKey -- or it has been "
								   "altered since");
				return false;
			}

			code = payload;
			code_len = payload_len;
		} else if (!LUAEXT_G(allow_raw_bytecode)) {
			luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "%s",
							   "That module is unsealed bytecode, which nothing can vouch for. "
							   "Anything dump() produces is sealed and loads without any INI "
							   "change; luaext.allow_raw_bytecode=1 is the only way to accept "
							   "raw blobs");
			return false;
		}
	}

	/*
	 * The same ceiling compile() applies: the lexer observes the interrupt once
	 * per token (patch 0013), and the byte ceiling remains as a memory bound.
	 */
	if (max_source != 0 && code_len > max_source) {
		luaext_error_raise(L, LUAEXT_ERR_MODULE, false,
						   "That module is %zu bytes, which exceeds the %zu byte source limit",
						   code_len, max_source);
		return false;
	}

	status = luaL_loadbufferx(L, code, code_len, chunk_name, allow_binary ? "bt" : "t");

	if (status != LUA_OK) {
		const char *message;

		/*
		 * The parser observes the interrupt, so a failure here is not always a
		 * compile error: it can be the fatal limit userdata. That must propagate
		 * as-is (a CpuLimitError a script cannot catch), never be wrapped into a
		 * catchable module error.
		 */
		if (luaext_error_is_fatal(L, -1) || luaext_fatal_pending(L)) {
			lua_error(L);
		}

		/* The loader's message is on the stack; re-raised as a module error so
		 * the caller learns which module rather than only what the parser said. */
		message = lua_tostring(L, -1);

		luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "%s",
						   message != NULL ? message : "the module did not compile");
		return false;
	}

	return true;
}

/* -------------------------------------------------------------------------
 * Step 5 -- the VFS, along modulePaths
 * ---------------------------------------------------------------------- */

/*
 * Substitute `name` for each '?' in `pattern`.
 *
 * Bounded before it is built rather than after: the pattern is host-supplied and
 * the name is script-supplied, so the product of a long pattern and many '?'
 * marks is the one length here a script has any influence over.
 */
static zend_string *luaext_require_expand(const char *pattern, size_t pattern_len, const char *name,
										  size_t name_len)
{
	smart_str out = {0};
	size_t index;
	size_t marks = 0;

	for (index = 0; index < pattern_len; index++) {
		if (pattern[index] == '?') {
			marks++;
		}
	}

	if (pattern_len + marks * name_len > LUAEXT_VFS_PATH_MAX_INPUT) {
		return NULL;
	}

	for (index = 0; index < pattern_len; index++) {
		if (pattern[index] == '?') {
			smart_str_appendl(&out, name, name_len);
		} else {
			smart_str_appendc(&out, pattern[index]);
		}
	}

	smart_str_0(&out);

	return out.s;
}

/*
 * Try each search pattern in turn, pushing the compiled chunk on the first hit.
 *
 * Returns 1 on a hit, 0 when nothing matched (which is not an error -- the
 * resolver is asked next), and -1 when something failed with a Lua error raised
 * or a PHP exception pending.
 */
static int luaext_require_search_vfs(lua_State *L, luaext_sandbox *sandbox, const char *name,
									 size_t name_len)
{
	zval *entry;

	if (!luaext_vfs_available(sandbox) || Z_TYPE(sandbox->module_paths_zv) != IS_ARRAY) {
		return 0;
	}

	ZEND_HASH_FOREACH_VAL(Z_ARRVAL(sandbox->module_paths_zv), entry)
	{
		zend_string *expanded;
		char *canonical;
		size_t canonical_len = 0;
		luaext_vfs_path_status status;
		zend_string *anchored;
		zval args[1];
		zval result;
		zend_string *refusal = NULL;
		luaext_vfs_result outcome;
		bool exists;

		if (Z_TYPE_P(entry) != IS_STRING) {
			continue;
		}

		/*
		 * The host decides how many patterns there are, and every one that
		 * names an existing path costs up to two crossings. The limits are read
		 * at the top of each pass, where this frame owns nothing: the previous
		 * pass dropped its path box, no scratch string exists yet, the module
		 * name is a borrowed pointer into a Lua string the caller keeps on the
		 * stack, and no no-raise bracket is armed. The pattern array is only
		 * walked, never locked, so a raise leaves it as it was.
		 */
		LUAEXT_CHECK(L);

		/* The box that will hold the path goes up BEFORE any scratch memory
		 * exists: reserving can raise, and so can a refused charge below, and
		 * neither may find a buffer this frame still owns. */
		luaext_vfs_anchor_reserve(L, sandbox);

		/* The collection a refused charge may need runs HERE, before any
		 * scratch exists: it runs script finalisers, and an interrupted one
		 * propagates its error with a longjmp that would skip every efree()
		 * below. The expansion is bounded by the pattern with each `?` replaced
		 * by the name. */
		{
			size_t bound = Z_STRLEN_P(entry) + 1;
			size_t position;

			/* Past the ceiling the expansion is refused outright (NULL below),
			 * so there is nothing to make room for. */
			for (position = 0; position < Z_STRLEN_P(entry) && bound <= LUAEXT_VFS_PATH_MAX_INPUT;
				 position++) {
				if (Z_STRVAL_P(entry)[position] == '?') {
					bound += name_len;
				}
			}

			if (bound <= LUAEXT_VFS_PATH_MAX_INPUT + 1) {
				luaext_vfs_anchor_make_room(L, sandbox, bound);
			}
		}

		expanded = luaext_require_expand(Z_STRVAL_P(entry), Z_STRLEN_P(entry), name, name_len);

		if (expanded == NULL) {
			lua_pop(L, 1);
			continue;
		}

		canonical = emalloc(ZSTR_LEN(expanded) + 2);
		status = luaext_vfs_path_canonical(ZSTR_VAL(expanded), ZSTR_LEN(expanded), canonical,
										   ZSTR_LEN(expanded) + 2, &canonical_len,
										   sandbox->policy.vfs_quota.max_path_length,
										   sandbox->policy.vfs_quota.max_path_depth);
		zend_string_release(expanded);

		if (status != LUAEXT_VFS_PATH_OK) {
			/* A pattern that cannot be canonicalised is skipped rather than
			 * fatal: the host wrote it, the script only supplied a name, and one
			 * unusable entry should not stop the rest of the list being tried. */
			efree(canonical);
			lua_pop(L, 1);
			continue;
		}

		/*
		 * ANCHORED IN LUA, not owned by this frame. Both backend calls below
		 * charge the per-call operation budget, and a spent budget raises -- a
		 * longjmp past every dtor in this loop -- so a zend_string this frame
		 * owned across them was leaked on every quota refusal mid-search. The
		 * box holding the path sits on the stack until this iteration is done
		 * with it; any unwind hands it to the collector instead.
		 */
		if (!luaext_vfs_anchor_fill_held(L, sandbox, canonical, canonical_len, &anchored)) {
			/* Freed before the refusal raises: the longjmp skips this frame. */
			efree(canonical);
			luaext_vfs_anchor_refused(L, canonical_len);
		}

		efree(canonical);

		ZVAL_STR(&args[0], anchored);

		outcome = luaext_vfs_call(L, sandbox, "exists", 1, args, &result, &refusal);

		if (outcome != LUAEXT_VFS_OK) {
			luaext_vfs_anchor_drop(L, sandbox);

			if (refusal != NULL) {
				/* The backend declined to answer for this path. Treated as "not
				 * here" so the search continues, which is what a missing file
				 * means anyway. */
				zend_string_release(refusal);
				continue;
			}

			return -1;
		}

		exists = Z_TYPE(result) == IS_TRUE;
		luaext_host_zval_release(sandbox, &result);

		if (!exists) {
			luaext_vfs_anchor_drop(L, sandbox);
			continue;
		}

		outcome = luaext_vfs_call(L, sandbox, "read", 1, args, &result, &refusal);

		if (outcome != LUAEXT_VFS_OK) {
			luaext_vfs_anchor_drop(L, sandbox);

			if (refusal != NULL) {
				zend_string_release(refusal);
				continue;
			}

			return -1;
		}

		if (Z_TYPE(result) != IS_STRING) {
			luaext_host_zval_release(sandbox, &result);
			luaext_vfs_anchor_drop(L, sandbox);
			luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "%s",
							   "FileSystem::read() did not return a string for a module");
			return -1;
		}

		{
			/*
			 * The reply moves into COLLECTOR-owned memory before anything that
			 * can raise runs.
			 *
			 * Ordering alone is not enough here, which is the trap worth
			 * recording: lua_pushlstring itself raises -- past
			 * Limits::$maxStringLength through the vendored length gate, and
			 * at Limits::$memoryBytes through the allocator -- and a raise is
			 * a longjmp, so a zend_string still held -- even one held only to
			 * feed the very push that raises -- is simply lost. So the length
			 * is refused first, and the reply is adopted by a box on the Lua
			 * stack before the pushes: any unwind makes the box garbage and
			 * the collector releases the reply with it.
			 *
			 * '@' is Lua's convention for "this chunk came from a file", and is
			 * what makes a traceback name the module rather than quote it.
			 */
			size_t source_len;
			size_t string_limit = sandbox->policy.limits.max_string_length;
			zend_string *reply;
			const char *source;
			const char *chunk_name;
			bool loaded;

			if (string_limit != 0 && Z_STRLEN(result) > string_limit) {
				luaext_host_zval_release(sandbox, &result);
				/* The path box goes back before the raise: it is the top slot. */
				luaext_vfs_anchor_release(L, sandbox, -1);
				luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "%s",
								   "That module's source exceeds Limits::$maxStringLength");
				return -1;
			}

			/*
			 * The length gate above is not the only way the pushes can raise:
			 * lua_pushlstring refuses at Limits::$memoryBytes too, with a
			 * longjmp that runs no cleanup. So ownership of the reply moves
			 * into a collector-owned box FIRST, and only then does anything
			 * push -- an unwind of any depth makes the box garbage and the
			 * source goes with it instead of leaking at whatever size the
			 * backend produced.
			 */
			reply = Z_STR(result);
			ZVAL_UNDEF(&result);
			luaext_vfs_anchor_adopt(L, sandbox, reply);

			lua_pushlstring(L, ZSTR_VAL(reply), ZSTR_LEN(reply));
			lua_pushfstring(L, "@%s", Z_STRVAL(args[0]));

			source = lua_tolstring(L, -2, &source_len);
			chunk_name = lua_tostring(L, -1);

			/* Both boxes are done with: the name and the source are Lua strings
			 * now, and the load below can raise on a syntax error. */
			luaext_vfs_anchor_release(L, sandbox, -4);
			luaext_vfs_anchor_release(L, sandbox, -3);

			loaded = luaext_require_load(L, sandbox, source, source_len, chunk_name, false);

			if (!loaded) {
				return -1;
			}

			/* [box, replybox, source, name, chunk] -> [chunk]. Both boxes were
			 * released before the load. */
			lua_remove(L, -5);
			lua_remove(L, -4);
			lua_remove(L, -3);
			lua_remove(L, -2);

			return 1;
		}
	}
	ZEND_HASH_FOREACH_END();

	return 0;
}

/* -------------------------------------------------------------------------
 * Step 6 -- the host resolver
 * ---------------------------------------------------------------------- */

static int luaext_require_ask_resolver(lua_State *L, luaext_sandbox *sandbox, const char *name,
									   size_t name_len, const char *requested_by)
{
	zend_function *fn;
	zval args[2];
	zval result;
	zval *code;
	zval *chunk_name;
	zval *is_bytecode;
	bool loaded;

	if (Z_TYPE(sandbox->module_resolver_zv) != IS_OBJECT) {
		return 0;
	}

	/* _lc(), for the reason luaext_vfs.c spells out: a function_table is keyed
	 * lowercase, and this form hashes straight off the literal instead of
	 * building a zend_string to look up with and throw away. */
	fn = zend_hash_str_find_ptr_lc(&Z_OBJCE(sandbox->module_resolver_zv)->function_table, "resolve",
								   strlen("resolve"));

	if (fn == NULL) {
		luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "%s",
						   "The configured ModuleResolver does not implement resolve()");
		return -1;
	}

	/* Holds zvals from here. The END is placed at each exit, and immediately
	 * before luaext_require_load(), which raises by design. */
	LUAEXT_NO_RAISE_BEGIN(L);

	ZVAL_STR(&args[0], zend_string_init(name, name_len, 0));
	ZVAL_STR(&args[1], zend_string_init(requested_by, strlen(requested_by), 0));

	ZVAL_UNDEF(&result);

	/* A resolver is a host crossing like any other, so Limits::$billHostTime
	 * covers it; the VFS pattern, since no callback boundary follows here. */
	{
		luaext_host_crossing crossing;
		luaext_host_span host_span;
		luaext_watch_reading way_out_storage;
		luaext_watch_reading way_back_storage;
		const luaext_watch_reading *way_out;
		const luaext_watch_reading *way_back;
		uint8_t pause_mask;

		/* One reading of the way out serves the pause and the start of the span. */
		pause_mask = sandbox->policy.limits.bill_host_time
						 ? (uint8_t)0
						 : (uint8_t)(LUAEXT_TIMER_CPU | LUAEXT_TIMER_WALL);
		way_out =
			luaext_timers_way_out(sandbox, &sandbox->php_span_depth, pause_mask, &way_out_storage);
		luaext_timers_crossing_begin_at(sandbox, pause_mask, &crossing, way_out);

		/*
		 * Counted with the same breath that times it. The stub documents
		 * phpCallsOut as "calls from Lua back into PHP" and
		 * phpWallClockSeconds as covering the module resolver -- the two
		 * buckets must not disagree about the same crossing.
		 */
		sandbox->php_calls_out++;

		luaext_timers_span_begin(sandbox, &sandbox->php_span_depth, &host_span, way_out);

		/* A host frame: finalisers wait until it has returned (luaext_finalizers_deferred). */
		sandbox->in_host_service++;
		zend_call_known_instance_method(fn, Z_OBJ(sandbox->module_resolver_zv), &result, 2, args);
		sandbox->in_host_service--;

		/* The way back: the end of the span and the reopen share one reading. */
		way_back = luaext_timers_way_back(sandbox, &host_span, &way_back_storage);
		luaext_timers_span_end(sandbox, &sandbox->php_span_depth, &host_span, way_back,
							   &sandbox->php_time_wall_ns, &sandbox->php_time_cpu_ns);

		/* Whatever the resolver left paused reopens, whether it returned or threw. */
		luaext_timers_crossing_end_at(sandbox, &crossing, way_back);
	}

	luaext_host_zval_release(sandbox, &args[0]);
	luaext_host_zval_release(sandbox, &args[1]);

	if (EG(exception)) {
		/*
		 * Left pending, exactly as a FileSystem's non-VfsError is. A resolver
		 * that throws is the host failing, and converting it into "module not
		 * found" would hide a real fault behind a script-visible condition.
		 */
		luaext_host_zval_release(sandbox, &result);
		LUAEXT_NO_RAISE_END(L);
		return -1;
	}

	if (Z_TYPE(result) != IS_OBJECT) {
		/* Null is the documented "I do not provide this one". */
		luaext_host_zval_release(sandbox, &result);
		LUAEXT_NO_RAISE_END(L);
		return 0;
	}

	code =
		zend_read_property(luaext_ce_module_source, Z_OBJ(result), "code", strlen("code"), 1, NULL);
	chunk_name = zend_read_property(luaext_ce_module_source, Z_OBJ(result), "chunkName",
									strlen("chunkName"), 1, NULL);
	is_bytecode = zend_read_property(luaext_ce_module_source, Z_OBJ(result), "isBytecode",
									 strlen("isBytecode"), 1, NULL);

	if (code == NULL || Z_TYPE_P(code) != IS_STRING || chunk_name == NULL ||
		Z_TYPE_P(chunk_name) != IS_STRING) {
		luaext_host_zval_release(sandbox, &result);
		LUAEXT_NO_RAISE_END(L);
		luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "%s",
						   "ModuleResolver::resolve() returned something that is not a "
						   "ModuleSource");
		return -1;
	}

	{
		/*
		 * Same discipline as the VFS step, and for the recorded reason:
		 * luaext_require_load() raises on a source that does not compile, and a
		 * raise is a longjmp -- the ModuleSource zval still held across it
		 * would simply be lost, and the bracket would never close. Both strings
		 * move into Lua-owned memory first, then the PHP side is released.
		 */
		size_t source_len;
		size_t string_limit = sandbox->policy.limits.max_string_length;
		zend_string *source_copy;
		zend_string *name_copy;
		const char *source;
		const char *chunk;
		bool bytecode = is_bytecode != NULL && Z_TYPE_P(is_bytecode) == IS_TRUE;

		/*
		 * Checked BEFORE the pushes: the vendored string-length gate makes
		 * lua_pushlstring itself raise past this limit, and a raise there
		 * would longjmp out of the bracket with the ModuleSource still held.
		 * Both properties go through the same pushes, so both are gated.
		 */
		if (string_limit != 0 &&
			(Z_STRLEN_P(code) > string_limit || Z_STRLEN_P(chunk_name) > string_limit)) {
			luaext_host_zval_release(sandbox, &result);
			LUAEXT_NO_RAISE_END(L);
			luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "%s",
							   "That module's source or chunk name exceeds "
							   "Limits::$maxStringLength");
			return -1;
		}

		/*
		 * The length gate is not the only way a push raises: lua_pushlstring
		 * also refuses at Limits::$memoryBytes, and that longjmp runs no
		 * cleanup -- held across it, the ModuleSource leaked with its whole
		 * source. So the strings leave the PHP side first: refcounted copies
		 * (which cannot fail), the object released, the bracket closed, and
		 * both copies adopted by ONE call -- adopting one at a time would
		 * leave the second owned across the first one's refusal.
		 */
		source_copy = zend_string_copy(Z_STR_P(code));
		name_copy = zend_string_copy(Z_STR_P(chunk_name));

		luaext_host_zval_release(sandbox, &result);
		LUAEXT_NO_RAISE_END(L);

		luaext_vfs_anchor_adopt_pair(L, sandbox, source_copy, name_copy);

		lua_pushlstring(L, ZSTR_VAL(source_copy), ZSTR_LEN(source_copy));
		lua_pushlstring(L, ZSTR_VAL(name_copy), ZSTR_LEN(name_copy));

		source = lua_tolstring(L, -2, &source_len);
		chunk = lua_tostring(L, -1);

		loaded = luaext_require_load(L, sandbox, source, source_len, chunk, bytecode);

		if (!loaded) {
			return -1;
		}

		/* [boxS, boxN, source, name, chunk] -> [chunk] */
		lua_remove(L, -5);
		lua_remove(L, -4);
		lua_remove(L, -3);
		lua_remove(L, -2);
	}

	return 1;
}

/* -------------------------------------------------------------------------
 * require
 * ---------------------------------------------------------------------- */

/*
 * Steps 4 through 6 -- preload, the VFS, the resolver -- under one protected
 * call. Two of those loaders raise by design (a module that does not compile),
 * and a raise is a longjmp straight past luaext_require_call's frame: the
 * in-progress mark and require_depth it set would survive the failure, so the
 * NEXT require of that name would report "requires itself", and enough such
 * failures would leave require() permanently dead behind an uncatchable depth
 * error. Funneling every raise back through the caller's pcall is what lets it
 * unwind that bookkeeping on both branches.
 *
 * Arguments: 1 = the module name, 2 = who is requiring it.
 * Returns the loader, or nothing when no step provided the module.
 */
static int luaext_require_search(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	size_t name_len;
	const char *name = lua_tolstring(L, 1, &name_len);
	const char *requested_by = lua_tostring(L, 2);
	int found;

	/* 4. package.preload. */
	luaext_require_push_table(L, &luaext_key_preload);
	lua_pushlstring(L, name, name_len);

	if (lua_rawget(L, -2) != LUA_TNIL) {
		lua_remove(L, -2); /* the preload table; the loader stays */
		found = 1;
	} else {
		lua_pop(L, 2);

		/* 5. The VFS. */
		found = luaext_require_search_vfs(L, sandbox, name, name_len);

		/* 6. The resolver. */
		if (found == 0) {
			found = luaext_require_ask_resolver(L, sandbox, name, name_len, requested_by);
		}
	}

	if (found < 0) {
		/* A raised Lua error or a pending PHP exception; propagate it. */
		if (EG(exception) != NULL) {
			luaext_error_raise_from_exception(L);
		}

		return lua_error(L);
	}

	return found == 1 ? 1 : 0;
}

static int luaext_require_call(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	size_t name_len;
	const char *name = luaL_checklstring(L, 1, &name_len);
	uint32_t max_modules = sandbox->policy.limits.max_modules;
	uint32_t max_depth = sandbox->policy.limits.max_require_depth;
	const char *requested_by;
	int status;

	if (!luaext_require_name_ok(name, name_len)) {
		luaext_error_raise(L, LUAEXT_ERR_MODULE, false,
						   "\"%s\" is not a usable module name: letters, digits, '_', '.' and "
						   "'-' only, at most %u bytes, and no \"..\"",
						   name, (unsigned int)LUAEXT_REQUIRE_MAX_NAME);
	}

	/* 1. Already loaded. */
	luaext_require_push_table(L, &luaext_key_loaded);
	lua_pushlstring(L, name, name_len);

	if (lua_rawget(L, -2) != LUA_TNIL) {
		return 1;
	}

	lua_pop(L, 2);

	/*
	 * 2. The circular guard, kept in its own table rather than by writing a
	 * sentinel into package.loaded. Sharing one table is what makes "in progress"
	 * and "loaded" indistinguishable, and it is why upstream leaves a failed
	 * module cached.
	 */
	luaext_require_push_table(L, &luaext_key_loading);
	lua_pushlstring(L, name, name_len);

	if (lua_rawget(L, -2) != LUA_TNIL) {
		luaext_error_raise(L, LUAEXT_ERR_MODULE, false,
						   "Module \"%s\" requires itself, directly or through another module",
						   name);
	}

	lua_pop(L, 1);

	/* 3. The two limits. */
	if (max_depth != 0 && sandbox->require_depth >= max_depth) {
		luaext_error_raise(L, LUAEXT_ERR_MODULE, true,
						   "Loading \"%s\" would nest require() %u deep, which is the sandbox's "
						   "Limits::$maxRequireDepth",
						   name, (unsigned int)max_depth + 1);
	}

	if (max_modules != 0 && sandbox->modules_loaded >= (uint64_t)max_modules) {
		luaext_error_raise(L, LUAEXT_ERR_MODULE, true,
						   "The sandbox has already loaded %u module(s), which is its "
						   "Limits::$maxModules",
						   (unsigned int)max_modules);
	}

	/* Marked in progress before any loader runs, so a module that requires
	 * itself while loading meets the guard above rather than recursing. */
	lua_pushlstring(L, name, name_len);
	lua_pushboolean(L, 1);
	lua_rawset(L, -3);
	lua_pop(L, 1);

	sandbox->require_depth++;

	requested_by = lua_tostring(L, lua_upvalueindex(1));

	if (requested_by == NULL) {
		requested_by = "=main";
	}

	/* Steps 4-6, protected -- see luaext_require_search on why. On success the
	 * loader is the single result, exactly where the call below expects it. */
	lua_pushcfunction(L, luaext_require_search);
	lua_pushlstring(L, name, name_len);
	lua_pushstring(L, requested_by);

	status = lua_pcall(L, 2, 1, 0);

	if (status != LUA_OK || lua_isnil(L, -1)) {
		/*
		 * Unmarked before failing, or a module that merely could not be found
		 * once would be permanently unrequirable -- the guard would report it as
		 * circular on the next attempt. This is also why the search runs
		 * protected: a loader that raises must still pass through here.
		 */
		sandbox->require_depth--;
		luaext_require_push_table(L, &luaext_key_loading);
		lua_pushlstring(L, name, name_len);
		lua_pushnil(L);
		lua_rawset(L, -3);
		lua_pop(L, 1);

		if (status != LUA_OK) {
			/*
			 * Keyed on the status for the reason the loader call below is:
			 * LUA_ERRMEM carries Lua's own string instead of the unforgeable
			 * marker, and re-raising it as-is would hand an enclosing pcall a
			 * catchable memory breach.
			 */
			if (status == LUA_ERRMEM) {
				lua_pop(L, 1);
				luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
								   "The sandbox is out of memory; a script may not catch its own "
								   "memory limit being reached");
			}

			return lua_error(L);
		}

		luaext_error_raise(L, LUAEXT_ERR_MODULE, false, "Module \"%s\" was not found", name);
	}

	/*
	 * Protected, and that is what makes "a failed module is not cached" true.
	 *
	 * An unprotected lua_call propagates straight past this frame, so the
	 * in-progress mark set above would survive the failure -- and the NEXT
	 * require of that name would meet its own leftover mark and be reported as
	 * circular. The retry the docs promise would be impossible, and the
	 * diagnosis would blame the wrong thing entirely.
	 */
	lua_pushlstring(L, name, name_len);
	status = lua_pcall(L, 1, 1, 0);

	sandbox->require_depth--;

	/* Unmarked on BOTH paths, before the error is re-raised. */
	luaext_require_push_table(L, &luaext_key_loading);
	lua_pushlstring(L, name, name_len);
	lua_pushnil(L);
	lua_rawset(L, -3);
	lua_pop(L, 1);

	if (status != LUA_OK) {
		/*
		 * Re-raised rather than reported, and keyed on the STATUS for the reason
		 * coroutine.resume is: LUA_ERRMEM carries Lua's own preallocated string
		 * instead of our unforgeable marker, so re-raising it as-is would leave
		 * an enclosing pcall seeing an ordinary catchable error and a script
		 * could require its way past memoryBytes. Every other status re-raises
		 * the original value, which keeps a fatal fatal and a catchable error
		 * catchable.
		 */
		if (status == LUA_ERRMEM) {
			lua_pop(L, 1);
			luaext_error_raise(L, LUAEXT_ERR_MEMORY, true,
							   "The sandbox is out of memory; a script may not catch its own "
							   "memory limit being reached");
		}

		return lua_error(L);
	}

	/* A loader returning nothing means the module is `true`, as upstream does. */
	if (lua_isnil(L, -1)) {
		lua_pop(L, 1);
		lua_pushboolean(L, 1);
	}

	luaext_require_push_table(L, &luaext_key_loaded);
	lua_pushlstring(L, name, name_len);
	lua_pushvalue(L, -3);
	lua_rawset(L, -3);
	lua_pop(L, 1);

	sandbox->modules_loaded++;

	return 1;
}

/* -------------------------------------------------------------------------
 * preloadModule
 * ---------------------------------------------------------------------- */

/* Arguments: the loader, the module name and its length as light userdata (the name
 * is pushed here, not by the caller: a string push allocates), then the arming token.
 * Runs under the protected call below, so a memory error building the table or the name
 * unwinds there. */
static int luaext_require_preload_store(lua_State *L)
{
	const char *name = (const char *)lua_touserdata(L, 2);
	size_t name_len = (size_t)lua_touserdata(L, 3);

	LUAEXT_INTERNAL_ONLY(L, 4);

	luaext_require_push_table(L, &luaext_key_preload);
	lua_pushlstring(L, name, name_len);
	lua_pushvalue(L, 1); /* loader */
	lua_rawset(L, -3);

	return 0;
}

bool luaext_require_preload(lua_State *L, luaext_sandbox *sandbox, const char *name,
							size_t name_len)
{
	if (!luaext_require_name_ok(name, name_len)) {
		lua_pop(L, 1);
		zend_throw_exception_ex(luaext_ce_configuration_error, 0,
								"\"%s\" is not a usable module name: letters, digits, '_', '.' "
								"and '-' only, at most %u bytes, and no \"..\"",
								name, (unsigned int)LUAEXT_REQUIRE_MAX_NAME);
		return false;
	}

	if (!lua_checkstack(L, 4)) {
		lua_pop(L, 1);
		zend_throw_exception(luaext_ce_memory_limit_error,
							 "Cannot preload a module: the interpreter stack cannot grow", 0);
		return false;
	}

	/*
	 * PROTECTED, and that is the point rather than ceremony.
	 *
	 * This runs from a PHP method, so there is no enclosing lua_pcall to catch
	 * anything it raises -- and building the preload table allocates, which means
	 * a memory error here would reach the panic function. A panic cannot return
	 * (Lua calls abort() if it does), so the handler has to end the request, and
	 * it does so by longjmping straight past lua_close: the whole Lua heap, which
	 * lives outside PHP's allocator, is leaked.
	 *
	 * luaext_phpcall_push() protects its own pushes for exactly this reason. This
	 * is the same shape.
	 */
	lua_pushcfunction(L, luaext_require_preload_store);
	lua_insert(L, -2); /* [store, loader] */
	lua_pushlightuserdata(L, (void *)name);
	lua_pushlightuserdata(L, (void *)name_len);
	lua_pushlightuserdata(L, sandbox);

	luaext_fatal_scope store_scope;

	luaext_fatal_scope_enter(sandbox, &store_scope);
	const void *armed = luaext_internal_arm(sandbox, sandbox);
	int store_status = luaext_pcall_internal(sandbox, L, 4, 0);
	luaext_internal_disarm(sandbox, armed);

	if (store_status != LUA_OK) {
		const char *message;
		char described[256];

		snprintf(described, sizeof(described), "Cannot preload \"%s\"", name);

		if (luaext_error_throw_unless_memory(sandbox, L, store_status, described)) {
			luaext_fatal_scope_leave(sandbox, &store_scope);
			return false;
		}

		message = lua_tostring(L, -1);
		zend_throw_exception_ex(luaext_ce_memory_limit_error, 0, "Cannot preload \"%s\": %s", name,
								message != NULL ? message : "the interpreter ran out of memory");
		lua_pop(L, 1);
		luaext_fatal_scope_leave(sandbox, &store_scope);

		return false;
	}

	luaext_fatal_scope_leave(sandbox, &store_scope);

	return true;
}

/* -------------------------------------------------------------------------
 * Install
 * ---------------------------------------------------------------------- */

/*
 * __newindex of the package proxy: every write to a field of `package`
 * itself is refused. Catchable on purpose -- refusing the write IS the
 * protection, and a script that pcalls it holds nothing.
 */
static int luaext_require_package_newindex(lua_State *L)
{
	return luaL_error(L, "the package table is read-only in this sandbox");
}

bool luaext_require_install(lua_State *L, luaext_sandbox *sandbox)
{
	if (!luaext_has_cap(&sandbox->policy, LUAEXT_CAP_REQUIRE)) {
		return true;
	}

	luaL_checkstack(L, 8, "luaext: no stack to build the package library");

	/*
	 * require carries the requiring chunk's name as an upvalue so a resolver can
	 * be told who asked. The main chunk has no module name, so it is the
	 * default, and each module's own require sees its own name -- which is what
	 * makes relative resolution possible for a host that wants it.
	 */
	lua_pushliteral(L, "=main");
	lua_pushcclosure(L, luaext_require_call, 1);
	lua_setglobal(L, "require");

	lua_createtable(L, 0, 3);

	luaext_require_push_table(L, &luaext_key_loaded);
	lua_setfield(L, -2, "loaded");

	luaext_require_push_table(L, &luaext_key_preload);
	lua_setfield(L, -2, "preload");

	/*
	 * A joined, read-only rendering of modulePaths. Informational: nothing reads
	 * it back, and assigning to it changes no search. Upstream's package.path IS
	 * the search list, and making ours writable would let a script point the
	 * search wherever it liked -- so it reports rather than configures.
	 */
	{
		smart_str joined = {0};
		zval *entry;
		bool first = true;

		if (Z_TYPE(sandbox->module_paths_zv) == IS_ARRAY) {
			ZEND_HASH_FOREACH_VAL(Z_ARRVAL(sandbox->module_paths_zv), entry)
			{
				if (Z_TYPE_P(entry) != IS_STRING) {
					continue;
				}

				if (!first) {
					smart_str_appendc(&joined, ';');
				}

				smart_str_appendl(&joined, Z_STRVAL_P(entry), Z_STRLEN_P(entry));
				first = false;
			}
			ZEND_HASH_FOREACH_END();
		}

		smart_str_0(&joined);

		if (joined.s != NULL) {
			lua_pushlstring(L, ZSTR_VAL(joined.s), ZSTR_LEN(joined.s));
		} else {
			lua_pushliteral(L, "");
		}

		smart_str_free(&joined);
	}

	lua_setfield(L, -2, "path");

	/*
	 * No cpath, no searchers, no loadlib. Every one of those exists to reach a
	 * shared object; see the header. The table is frozen so a script cannot add
	 * one back and cannot replace loaded/preload wholesale -- and the freeze is
	 * real, not a comment: the `package` a script sees is an EMPTY proxy whose
	 * __index reads the table built above and whose __newindex refuses every
	 * write. A __newindex on the table itself would not have done it, because
	 * that metamethod only fires for absent keys and path/loaded/preload
	 * exist. (rawset can still plant a shadowing key on the proxy, but the
	 * search never reads the script's view, so a script doing that only lies
	 * to itself.) Writing INTO package.loaded[name] still works; only the
	 * fields of package itself are pinned. __metatable = false keeps both
	 * halves unreachable: getmetatable() answers false and setmetatable()
	 * raises, so the proxy cannot be re-pointed.
	 */
	lua_createtable(L, 0, 0); /* [real, proxy] */
	lua_createtable(L, 0, 3); /* [real, proxy, mt] */
	lua_rotate(L, -3, -1);	  /* [proxy, mt, real] */
	lua_setfield(L, -2, "__index");
	lua_pushcfunction(L, luaext_require_package_newindex);
	lua_setfield(L, -2, "__newindex");
	lua_pushboolean(L, 0);
	lua_setfield(L, -2, "__metatable");
	lua_setmetatable(L, -2);

	lua_setglobal(L, "package");

	return true;
}
