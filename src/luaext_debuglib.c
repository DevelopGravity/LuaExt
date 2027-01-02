/*
 * luaext — the debug library a sandbox sees.
 *
 * Built by selecting out of a scratch-opened luaopen_debug, never by publishing
 * upstream's table. With no debug capability at all nothing is published: the
 * global must be nil rather than an empty table, so `if debug then` in a script
 * answers the question it looks like it is asking.
 *
 * Three placements matter more than they look:
 *
 *   debug.getmetatable and debug.setmetatable belong to debugMutate, NOT
 *   debugIntrospect, despite reading like introspection. They bypass
 *   __metatable, which is the entire protection that makes an error value
 *   opaque to a script -- and Capabilities::trusted() grants debugIntrospect,
 *   so misfiling them would quietly void that guarantee for every trusted
 *   sandbox. tests/03-adversarial/error-value-opaque-to-lua.phpt is what would
 *   start failing, and only for a preset nothing in that test constructs.
 *
 *   getupvalue, setupvalue, upvalueid and upvaluejoin must refuse a C function.
 *   The PHP-callback closure carries its zend_fcall_info_cache as upvalue 1
 *   (see luaext_phpcall_build_closure), so an unguarded getupvalue hands a
 *   script the host-callable storage of every registered function, and
 *   setupvalue lets it swap one host function's callable into another's
 *   closure. math.random's RanState upvalue is covered by the same refusal.
 *
 *   getinfo, getlocal and setlocal are blind to a C frame, and are implemented here rather
 *   than delegated (see "Keeping C frames out of the debug library's answers").
 *   The extension runs light-C trampolines under lua_pcall, some of which take
 *   internal pointers as arguments; a function value or a stack slot read off
 *   such a frame is something the script could not otherwise name. So for a
 *   level that is a C function getinfo leaves `func` nil, getlocal answers
 *   nothing and setlocal writes nothing (answering nil, as for a slot that does
 *   not exist), on every thread. This is a rule about every C frame, not a list of
 *   trampolines, so one added later is covered. A C function named by value
 *   (getinfo(print, "f")) is unaffected: the script already holds it. Level 0
 *   is the running getinfo itself, so its `func` is nil as well. The
 *   trampolines additionally refuse any call that did not arm them (see
 *   luaext_internal_arm in luaext_types.h).
 *
 *   debug.debug is withheld at every capability level. It is an interactive
 *   REPL that reads from stdin.
 *
 * On debugMutate generally: granting it means the sandbox stops being a
 * sandbox. debug.getregistry alone hands a script LUA_REGISTRYINDEX, which
 * holds the error metatable, the refs table behind every LuaFunction handle,
 * and _LOADED. From there a script can forge a fatal error or strip the marker
 * off one, and a limit a script can forge or catch is not a limit. The
 * capability exists for host-side debugging tools, not for running code you did
 * not write.
 */

#include "luaext_openlibs.h"

#include "luaext_error.h"
#include "luaext_proxy.h"

#include <lauxlib.h>
#include <limits.h>
#include <lualib.h>
#include <string.h>

/* Any one of these means the table gets published; none means it stays nil. */
#define LUAEXT_DEBUGLIB_CAPS                                                                       \
	(LUAEXT_CAP_DEBUG_TRACEBACK | LUAEXT_CAP_DEBUG_INTROSPECT | LUAEXT_CAP_DEBUG_MUTATE |          \
	 LUAEXT_CAP_DEBUG_HOOKS)

/* -------------------------------------------------------------------------
 * Membership
 * ---------------------------------------------------------------------- */

static const luaext_member luaext_debuglib_allow[] = {
	/* Reads only its own stack. Safe for the untrusted baseline. */
	{"traceback", LUAEXT_CAP_DEBUG_TRACEBACK},

	/* Discloses ar.source -- the full text of every chunk in the sandbox,
	 * including ones the host loaded and never meant a script to read. That is
	 * intra-sandbox disclosure only, which is why it is a capability rather
	 * than a refusal. */
	{"getinfo", LUAEXT_CAP_DEBUG_INTROSPECT},

	/* Reads the locals of frames the script does not own. */
	{"getlocal", LUAEXT_CAP_DEBUG_INTROSPECT},
	{"getupvalue", LUAEXT_CAP_DEBUG_INTROSPECT},

	{"setlocal", LUAEXT_CAP_DEBUG_MUTATE},

	/* Rewrites _ENV, among everything else. */
	{"setupvalue", LUAEXT_CAP_DEBUG_MUTATE},

	/*
	 * upvalueid returns a light userdata that IS the raw upvalue address. It is
	 * non-leaky only because two vendored patches hide addresses from Lua:
	 * patches/0006 removes them from tostring() and %s stringification, and
	 * patches/0003 rejects string.format("%p"). If EITHER patch is ever
	 * dropped, these two members go with it -- there would be no way left to
	 * hold an upvalue id without being able to read the address out of it.
	 */
	{"upvalueid", LUAEXT_CAP_DEBUG_MUTATE},
	{"upvaluejoin", LUAEXT_CAP_DEBUG_MUTATE},

	/* Hands over LUA_REGISTRYINDEX. See the file header. */
	{"getregistry", LUAEXT_CAP_DEBUG_MUTATE},

	/* debugMutate, not debugIntrospect: these bypass __metatable. */
	{"getmetatable", LUAEXT_CAP_DEBUG_MUTATE},
	{"setmetatable", LUAEXT_CAP_DEBUG_MUTATE},

	/* setuservalue overwrites the structured traceback on an error userdata. */
	{"getuservalue", LUAEXT_CAP_DEBUG_MUTATE},
	{"setuservalue", LUAEXT_CAP_DEBUG_MUTATE},

	/* sethook displaces the always-armed count hook the CPU limit rides on,
	 * which is why luaext_config_resolve refuses debugHooks together with a CPU
	 * limit rather than letting the limit quietly stop meaning anything. */
	{"sethook", LUAEXT_CAP_DEBUG_HOOKS},
	{"gethook", LUAEXT_CAP_DEBUG_HOOKS},

	{NULL, 0},
};

/* An interactive REPL reading stdin. Never appropriate, at any level. */
static const char *const luaext_debuglib_withheld[] = {
	"debug",
	NULL,
};

/* -------------------------------------------------------------------------
 * Refusing to treat a C function's upvalues as script state
 * ---------------------------------------------------------------------- */

/*
 * The members that reach into a closure's upvalues, and where they take a
 * closure argument. Upstream's own signatures: none of these accepts an
 * optional leading thread, so argument 1 is always a closure, and upvaluejoin
 * takes a second one at argument 3.
 */
typedef struct {
	const char *name;
	int second_closure_arg; /* 0 when the member takes only one closure */
} luaext_debuglib_guarded;

static const luaext_debuglib_guarded luaext_debuglib_guarded_members[] = {
	{"getupvalue", 0},
	{"setupvalue", 0},
	{"upvalueid", 0},
	{"upvaluejoin", 3},
};

/*
 * upvalue 1: the upstream implementation lifted out of scratch
 * upvalue 2: the member name, for the message
 * upvalue 3: the second closure argument's index, or 0
 */
static int luaext_debuglib_refuse_cfunction(lua_State *L)
{
	const char *name = lua_tostring(L, lua_upvalueindex(2));
	int second = (int)lua_tointeger(L, lua_upvalueindex(3));
	int argc = lua_gettop(L);

	if (lua_iscfunction(L, 1)) {
		return luaL_error(L, "debug.%s: a C function's upvalues are host state, not script state",
						  name);
	}

	if (second != 0 && lua_iscfunction(L, second)) {
		return luaL_error(L, "debug.%s: a C function's upvalues are host state, not script state",
						  name);
	}

	/*
	 * Everything else is upstream's, unchanged: this wrapper adds a refusal and
	 * takes nothing away, so a Lua closure behaves exactly as the manual says.
	 */
	luaL_checkstack(L, 1, "luaext: no stack to call the debug library");
	lua_pushvalue(L, lua_upvalueindex(1));
	lua_insert(L, 1);
	lua_call(L, argc, LUA_MULTRET);

	return lua_gettop(L);
}

/*
 * Replace each selected upvalue member with a closure over the original.
 *
 * A member absent from `selected` simply had its capability withheld; there is
 * nothing to guard and nothing to report.
 */
static void luaext_debuglib_guard_upvalue_members(lua_State *L, int selected)
{
	size_t index;

	for (index = 0; index < sizeof(luaext_debuglib_guarded_members) /
								sizeof(luaext_debuglib_guarded_members[0]);
		 index++) {
		const luaext_debuglib_guarded *member = &luaext_debuglib_guarded_members[index];

		lua_pushstring(L, member->name);
		lua_rawget(L, selected);

		if (lua_isnil(L, -1)) {
			lua_pop(L, 1);
			continue;
		}

		lua_pushstring(L, member->name);
		lua_pushinteger(L, (lua_Integer)member->second_closure_arg);
		lua_pushcclosure(L, luaext_debuglib_refuse_cfunction, 3);

		lua_pushstring(L, member->name);
		lua_insert(L, -2);
		lua_rawset(L, selected);
	}
}

/* -------------------------------------------------------------------------
 * Keeping C frames out of the debug library's answers
 * ---------------------------------------------------------------------- */

/*
 * getinfo and getlocal are written out here rather than delegated to upstream.
 * Delegating puts a frame between the script and upstream, which moves every
 * level it names and reports a failure as a bad argument to '?'; reproducing
 * upstream's own sequence (ldblib.c's db_getinfo and db_getlocal) keeps the
 * levels, the argument numbers and the messages exactly as the manual says,
 * and leaves one place where a C frame is recognised.
 *
 * Level 0 is the running getinfo or getlocal itself, which is a C function, so
 * debug.getinfo(0, "f").func is nil like any other C frame.
 */

/* The optional leading thread, as upstream reads it. */
static lua_State *luaext_debuglib_subject(lua_State *L, int *argument_offset)
{
	if (lua_isthread(L, 1)) {
		*argument_offset = 1;
		return lua_tothread(L, 1);
	}

	*argument_offset = 0;
	return L;
}

static void luaext_debuglib_check_stack(lua_State *L, lua_State *subject, int slots)
{
	if (L != subject && !lua_checkstack(subject, slots)) {
		luaL_error(L, "stack overflow");
	}
}

/*
 * lua_getstack for a script-supplied level. A level outside int range is out of
 * range, never a narrowing cast that wraps onto a real frame.
 */
static bool luaext_debuglib_get_level(lua_State *subject, lua_Integer level, lua_Debug *frame)
{
	if (level < 0 || level > INT_MAX) {
		return false;
	}

	return lua_getstack(subject, (int)level, frame) != 0;
}

/* Whether the frame is a C function's: its function value and slots are not the script's. */
static bool luaext_debuglib_frame_is_c(lua_State *subject, lua_Debug *frame)
{
	return lua_getinfo(subject, "S", frame) != 0 && frame->what[0] == 'C';
}

static void luaext_debuglib_set_string(lua_State *L, const char *key, const char *value)
{
	if (value != NULL) {
		lua_pushstring(L, value);
		lua_setfield(L, -2, key);
	}
}

static void luaext_debuglib_set_integer(lua_State *L, const char *key, lua_Integer value)
{
	lua_pushinteger(L, value);
	lua_setfield(L, -2, key);
}

static void luaext_debuglib_set_boolean(lua_State *L, const char *key, int value)
{
	lua_pushboolean(L, value);
	lua_setfield(L, -2, key);
}

/* Moves a value lua_getinfo left on the subject's stack into the result table. */
static void luaext_debuglib_take_stack_option(lua_State *L, lua_State *subject, const char *key)
{
	if (L == subject) {
		lua_rotate(L, -2, 1); /* exchange object and table */
	} else {
		lua_xmove(subject, L, 1);
	}

	lua_setfield(L, -2, key);
}

static int luaext_debuglib_getinfo(lua_State *L)
{
	lua_Debug frame;
	int arg;
	lua_State *subject = luaext_debuglib_subject(L, &arg);
	const char *options = luaL_optstring(L, arg + 2, "flnSrtu");
	bool c_frame = false;

	luaext_debuglib_check_stack(L, subject, 3);
	luaL_argcheck(L, options[0] != '>', arg + 2, "invalid option '>'");

	if (lua_isfunction(L, arg + 1)) {
		options = lua_pushfstring(L, ">%s", options);
		lua_pushvalue(L, arg + 1);
		lua_xmove(L, subject, 1);
	} else {
		if (!luaext_debuglib_get_level(subject, luaL_checkinteger(L, arg + 1), &frame)) {
			luaL_pushfail(L); /* level out of range */
			return 1;
		}

		c_frame = luaext_debuglib_frame_is_c(subject, &frame);
	}

	if (!lua_getinfo(subject, options, &frame)) {
		return luaL_argerror(L, arg + 2, "invalid option");
	}

	lua_newtable(L);

	if (strchr(options, 'S')) {
		lua_pushlstring(L, frame.source, frame.srclen);
		lua_setfield(L, -2, "source");
		luaext_debuglib_set_string(L, "short_src", frame.short_src);
		luaext_debuglib_set_integer(L, "linedefined", frame.linedefined);
		luaext_debuglib_set_integer(L, "lastlinedefined", frame.lastlinedefined);
		luaext_debuglib_set_string(L, "what", frame.what);
	}

	if (strchr(options, 'l')) {
		luaext_debuglib_set_integer(L, "currentline", frame.currentline);
	}

	if (strchr(options, 'u')) {
		luaext_debuglib_set_integer(L, "nups", frame.nups);
		luaext_debuglib_set_integer(L, "nparams", frame.nparams);
		luaext_debuglib_set_boolean(L, "isvararg", frame.isvararg);
	}

	if (strchr(options, 'n')) {
		luaext_debuglib_set_string(L, "name", frame.name);
		luaext_debuglib_set_string(L, "namewhat", frame.namewhat);
	}

	if (strchr(options, 'r')) {
		luaext_debuglib_set_integer(L, "ftransfer", frame.ftransfer);
		luaext_debuglib_set_integer(L, "ntransfer", frame.ntransfer);
	}

	if (strchr(options, 't')) {
		luaext_debuglib_set_boolean(L, "istailcall", frame.istailcall);
		luaext_debuglib_set_integer(L, "extraargs", frame.extraargs);
	}

	if (strchr(options, 'L')) {
		luaext_debuglib_take_stack_option(L, subject, "activelines");
	}

	if (strchr(options, 'f')) {
		luaext_debuglib_take_stack_option(L, subject, "func");

		/* The one value in the table that could be a function the script cannot name. */
		if (c_frame) {
			lua_pushnil(L);
			lua_setfield(L, -2, "func");
		}
	}

	return 1;
}

static int luaext_debuglib_getlocal(lua_State *L)
{
	int arg;
	lua_State *subject = luaext_debuglib_subject(L, &arg);
	int local_index = (int)luaL_checkinteger(L, arg + 2);

	if (lua_isfunction(L, arg + 1)) {
		/* The names of a function's parameters; there is no value. */
		lua_pushvalue(L, arg + 1);
		lua_pushstring(L, lua_getlocal(L, NULL, local_index));
		return 1;
	} else {
		lua_Debug frame;
		const char *name;

		if (!luaext_debuglib_get_level(subject, luaL_checkinteger(L, arg + 1), &frame)) {
			return luaL_argerror(L, arg + 1, "level out of range");
		}

		luaext_debuglib_check_stack(L, subject, 1);

		/* A C frame's slots are the function's own arguments and temporaries. */
		if (luaext_debuglib_frame_is_c(subject, &frame)) {
			luaL_pushfail(L);
			return 1;
		}

		name = lua_getlocal(subject, &frame, local_index);

		if (name != NULL) {
			lua_xmove(subject, L, 1);
			lua_pushstring(L, name);
			lua_rotate(L, -2, 1);
			return 2;
		}

		luaL_pushfail(L);
		return 1;
	}
}

/*
 * debug.setlocal, as upstream's db_setlocal, except that a C frame has no
 * locals a script may write: its slots are the function's own arguments and
 * temporaries (a proxy shell the constructor is still building, a string box
 * the VFS is filling), and clearing one would free memory the C function is
 * about to use. It answers as upstream does for a slot that does not exist,
 * nil, and leaves the value alone. Works on another thread's stack and on
 * every level, since the frame is judged, not the level number.
 */
static int luaext_debuglib_setlocal(lua_State *L)
{
	int arg;
	lua_State *subject = luaext_debuglib_subject(L, &arg);
	lua_Debug frame;
	const char *name;
	lua_Integer level = luaL_checkinteger(L, arg + 1);
	int local_index = (int)luaL_checkinteger(L, arg + 2);

	if (!luaext_debuglib_get_level(subject, level, &frame)) {
		return luaL_argerror(L, arg + 1, "level out of range");
	}

	luaL_checkany(L, arg + 3);
	lua_settop(L, arg + 3);
	luaext_debuglib_check_stack(L, subject, 1);

	if (luaext_debuglib_frame_is_c(subject, &frame)) {
		lua_pushnil(L);
		return 1;
	}

	lua_xmove(L, subject, 1);
	name = lua_setlocal(subject, &frame, local_index);

	if (name == NULL) {
		lua_pop(subject, 1); /* the value, when lua_setlocal did not take it */
	}

	lua_pushstring(L, name);

	return 1;
}

/*
 * Replace the member with `replacement`. Only for a member whose capability was
 * granted: a withheld member is a gate stub in the table already, and must stay
 * one.
 */
static void luaext_debuglib_replace_member(lua_State *L, int selected, const char *name,
										   lua_CFunction replacement)
{
	lua_pushstring(L, name);
	lua_pushcfunction(L, replacement);
	lua_rawset(L, selected);
}

/* -------------------------------------------------------------------------
 * Settling a proxy whose metatable is being detached
 * ---------------------------------------------------------------------- */

/*
 * upvalue 1: the upstream debug.setmetatable.
 *
 * A live proxy's wrapped PHP reference rides on its metatable's __gc — and a
 * userdata is finalised through whatever metatable it wears at COLLECTION
 * time, so swapping the real one away means no finaliser ever hands the
 * reference back: lua_close() cannot see it and the object leaks for the
 * request. The error userdata has the same shape of payload — a persistent
 * message string and a retained host exception that only its finaliser
 * releases — so it is settled here too. Stripping is allowed — debugMutate is
 * documented as escaping most guarantees — but the payload is settled HERE,
 * at the moment the value stops being one of ours. Re-stamping the same
 * metatable changes nothing and settles nothing.
 */
static int luaext_debuglib_setmetatable(lua_State *L)
{
	luaext_sandbox *sandbox = LUAEXT_SB(L);
	int argc = lua_gettop(L);

	/*
	 * Settle only what the delegated call will really detach. Upstream refuses
	 * any replacement that is not nil-or-table BEFORE it changes anything, so
	 * a call that is about to raise must find the payload exactly as it was —
	 * settling first would strip a value on a call that then changed nothing.
	 */
	int replacement = lua_type(L, 2);

	if (sandbox != NULL && (replacement == LUA_TNIL || replacement == LUA_TTABLE)) {
		bool unchanged = false;

		if (lua_getmetatable(L, 1)) {
			unchanged = lua_rawequal(L, -1, 2) != 0;
			lua_pop(L, 1);
		}

		if (!unchanged) {
			if (luaext_proxy_test(sandbox, L, 1) != NULL) {
				luaext_proxy_strip(sandbox, L, 1);
			} else {
				luaext_error_strip(sandbox, L, 1);
			}
		}
	}

	luaL_checkstack(L, 1, "luaext: no stack to call the debug library");
	lua_pushvalue(L, lua_upvalueindex(1));
	lua_insert(L, 1);
	lua_call(L, argc, LUA_MULTRET);

	return lua_gettop(L);
}

/* Wrap the selected setmetatable, when debugMutate selected it at all. */
static void luaext_debuglib_guard_setmetatable(lua_State *L, int selected)
{
	lua_pushstring(L, "setmetatable");
	lua_rawget(L, selected);

	if (lua_isnil(L, -1)) {
		lua_pop(L, 1);
		return;
	}

	lua_pushcclosure(L, luaext_debuglib_setmetatable, 1);
	lua_pushstring(L, "setmetatable");
	lua_insert(L, -2);
	lua_rawset(L, selected);
}

/* -------------------------------------------------------------------------
 * Installation
 * ---------------------------------------------------------------------- */

bool luaext_debuglib_install(lua_State *L, luaext_sandbox *sandbox)
{
	int scratch;
	int selected;

	/*
	 * No debug capability at all: publish nothing, and do not even open the
	 * upstream library to drift-check it. The drift check still runs for every
	 * sandbox that has any debug capability -- which includes the untrusted
	 * baseline, since debugTraceback is part of it -- so an upstream member
	 * added by a point release cannot reach a real sandbox unclassified.
	 */
	if ((sandbox->policy.caps & LUAEXT_DEBUGLIB_CAPS) == 0) {
		return true;
	}

	luaL_checkstack(L, 8, "luaext: no stack to build the debug library");

	luaext_openlibs_scratch(L, luaopen_debug, LUA_DBLIBNAME);
	scratch = lua_gettop(L);

	luaext_openlibs_check_drift(L, scratch, luaext_debuglib_allow, luaext_debuglib_withheld,
								LUA_DBLIBNAME);

	if (luaext_openlibs_select(L, sandbox, scratch, luaext_debuglib_allow, "debug") == 0) {
		/* Every granted capability selected nothing, which can only mean the
		 * allow list and the capability set have drifted apart. Publishing {}
		 * would be worse than publishing nothing. */
		lua_pop(L, 2);
		return true;
	}

	selected = lua_gettop(L);
	luaext_debuglib_guard_upvalue_members(L, selected);
	luaext_debuglib_guard_setmetatable(L, selected);

	if ((sandbox->policy.caps & LUAEXT_CAP_DEBUG_INTROSPECT) != 0) {
		luaext_debuglib_replace_member(L, selected, "getinfo", luaext_debuglib_getinfo);
		luaext_debuglib_replace_member(L, selected, "getlocal", luaext_debuglib_getlocal);
	}

	if ((sandbox->policy.caps & LUAEXT_CAP_DEBUG_MUTATE) != 0) {
		luaext_debuglib_replace_member(L, selected, "setlocal", luaext_debuglib_setlocal);
	}

	lua_setglobal(L, LUA_DBLIBNAME); /* pops the selected table */
	lua_pop(L, 1);					 /* pops scratch */

	return true;
}
