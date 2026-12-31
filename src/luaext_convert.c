/*
 * luaext — moving values between PHP and Lua.
 *
 * The two directions fail differently, and that asymmetry is deliberate rather
 * than accidental:
 *
 *   PHP -> Lua   raises a Lua error, because it runs underneath a protected
 *                call while arguments are being pushed. lua_error() longjmps,
 *                so nothing in this direction may hold an allocation across a
 *                failure. That is why cycle detection here is a chain of
 *                pointers on the C stack rather than a hash table or a flag
 *                set on the caller's arrays: a longjmp past these frames
 *                leaves nothing behind to clean up or to un-mark.
 *
 *   Lua -> PHP   throws a PHP exception and returns false, because its callers
 *                are PHP method bodies. It never raises, so it restores the Lua
 *                stack itself on every failure path. Both entry points are
 *                bracketed with LUAEXT_NO_RAISE_BEGIN/END so a debug build
 *                asserts that, and the one allocation it makes inside the
 *                interpreter -- taking a registry slot -- runs under lua_pcall
 *                so the promise holds even out of memory.
 *
 * The push direction is deliberately NOT bracketed: raising is how it reports
 * failure, and it owns nothing that a longjmp could strand. It reads the
 * caller's zvals without taking a reference and sets no flags on them, which is
 * also what makes an immutable or interned array safe to walk here -- there is
 * no refcount to touch and nothing to un-mark on the way out.
 *
 * Tables are walked raw. Neither direction runs a metamethod — no __index, no
 * __pairs, no __len — so converting the return value of an untrusted script
 * cannot re-enter the interpreter, cannot allocate behind the memory limit's
 * back, and cannot spend unbounded time in code the conversion never chose to
 * call.
 */

#include "luaext_convert.h"

#include "luaext_alloc.h"
#include "luaext_cstack.h"
#include "luaext_error.h"
#include "luaext_proxy.h"
#include "luaext_timers.h"

#include <lauxlib.h>
#include <lua.h>

#include <limits.h>
#include <stdio.h>
#include <string.h>

#include <Zend/zend_alloc_sizes.h>
#include <Zend/zend_exceptions.h>

/*
 * A Lua integer is int64 in every configuration we ship, which is what lets a
 * PHP integer key survive the round trip untouched. A lua_Integer narrower
 * than 64 bits would truncate integer keys, so the assertion below requires
 * 8 bytes and stops such a build from compiling. Integer keys stay lua_Integer
 * throughout, because a double cannot represent every integer above 2^53.
 */
ZEND_STATIC_ASSERT(sizeof(lua_Integer) == 8, "luaext assumes 64-bit Lua integers");

/* -------------------------------------------------------------------------
 * Limits
 * ---------------------------------------------------------------------- */

/* Used when the policy names no depth of its own. */
#define LUAEXT_CONVERT_DEFAULT_DEPTH 64u

/*
 * Both directions recurse on the C stack, so "no limit" is not on offer: a
 * configured depth is clamped to this, and zero means the default rather than
 * unbounded.
 */
#define LUAEXT_CONVERT_DEPTH_CEILING 512u

/* Table, key, value and one slot of headroom per level of nesting. */
#define LUAEXT_CONVERT_SLOTS 4

/* Rendered path (`value[2]["name"]`) and the sentence it is appended to. */
#define LUAEXT_CONVERT_PATH_MAX 320
#define LUAEXT_CONVERT_DETAIL_MAX 320

/* Bytes of a string key shown in a message before it is elided. */
#define LUAEXT_CONVERT_KEY_MAX 32

/*
 * Ceiling on the size hint taken from a Lua table before reading it. The hint
 * comes from lua_rawlen, which a script controls.
 */
/* Elements between interrupt checks in the Lua -> PHP walk. A power of two so
 * the test is a mask; 1024 keeps the check off the per-element cost while still
 * bounding how long a walk can outlive a tripped limit. */
#define LUAEXT_CONVERT_IRQ_STRIDE 1024u

#define LUAEXT_CONVERT_SIZE_HINT_MAX 1024u

/* -------------------------------------------------------------------------
 * Registry ref slots
 * ---------------------------------------------------------------------- */

/* Slot 0 of the refs table is the freelist owner; handles start at 1. */
#define LUAEXT_REF_OWNER 0
#define LUAEXT_REF_FIRST 1

/* Ceiling on simultaneously-free slots; see luaext_convert_freelist_push(). */
#define LUAEXT_REF_FREELIST_MAX (1u << 20)

static uint32_t luaext_convert_depth_limit(const luaext_sandbox *sandbox)
{
	uint32_t configured;

	if (sandbox == NULL) {
		return LUAEXT_CONVERT_DEFAULT_DEPTH;
	}

	configured = sandbox->policy.limits.max_conversion_depth;

	if (configured == 0) {
		configured = LUAEXT_CONVERT_DEFAULT_DEPTH;
	}

	return configured < LUAEXT_CONVERT_DEPTH_CEILING ? configured : LUAEXT_CONVERT_DEPTH_CEILING;
}

/* -------------------------------------------------------------------------
 * Message building
 *
 * Messages are assembled into fixed buffers on the C stack. Nothing here
 * allocates, which is what makes it safe to call immediately before a
 * lua_error() longjmp.
 * ---------------------------------------------------------------------- */

typedef struct {
	char *data;
	size_t size;
	size_t len;
} luaext_convert_sink;

/*
 * One step of the walk: the key that led here, and the container we arrived
 * at. The chain doubles as the cycle detector — an ancestor holding the same
 * container pointer is a cycle — and as the path shown in an error message.
 */
typedef struct luaext_convert_step {
	const struct luaext_convert_step *parent;
	const void *container;

	bool has_key;

	/* How the key is written in its own language, which is what a message
	 * should echo: 3 stays 3, and "3" keeps its quotes. */
	bool key_is_string;

	/*
	 * Whether PHP stores it as an integer key. Not the same question: PHP folds
	 * the string "3" onto the integer key 3, and that fold is exactly where two
	 * distinct Lua keys become one PHP key.
	 */
	bool key_stores_as_index;

	zend_long key_index;
	const char *key_str;
	size_t key_len;
} luaext_convert_step;

/* The step a top-level value starts from: no key, no container above it. */
static void luaext_convert_step_root(luaext_convert_step *step)
{
	step->parent = NULL;
	step->container = NULL;
	step->has_key = false;
	step->key_is_string = false;
	step->key_stores_as_index = false;
	step->key_index = 0;
	step->key_str = NULL;
	step->key_len = 0;
}

static void luaext_convert_sink_init(luaext_convert_sink *sink, char *data, size_t size)
{
	sink->data = data;
	sink->size = size;
	sink->len = 0;

	if (size > 0) {
		data[0] = '\0';
	}
}

static void luaext_convert_sink_bytes(luaext_convert_sink *sink, const char *bytes, size_t count)
{
	size_t room;

	if (sink->size == 0) {
		return;
	}

	room = sink->size - 1 - sink->len;

	if (count > room) {
		count = room;
	}

	memcpy(sink->data + sink->len, bytes, count);
	sink->len += count;
	sink->data[sink->len] = '\0';
}

static void luaext_convert_sink_text(luaext_convert_sink *sink, const char *text)
{
	luaext_convert_sink_bytes(sink, text, strlen(text));
}

static void luaext_convert_sink_long(luaext_convert_sink *sink, zend_long value)
{
	char digits[32];
	int written = snprintf(digits, sizeof(digits), ZEND_LONG_FMT, value);

	if (written > 0) {
		luaext_convert_sink_bytes(sink, digits, (size_t)written);
	}
}

/*
 * Keys are binary, so a key may hold NUL bytes or arbitrary UTF-8 fragments.
 * Non-printable bytes are escaped and long keys are elided: an error message is
 * not a channel for echoing untrusted data back at whoever reads the log.
 */
static void luaext_convert_sink_key_string(luaext_convert_sink *sink, const char *key, size_t len)
{
	size_t shown = len < LUAEXT_CONVERT_KEY_MAX ? len : LUAEXT_CONVERT_KEY_MAX;
	size_t index;

	luaext_convert_sink_text(sink, "\"");

	for (index = 0; index < shown; index++) {
		unsigned char byte = (unsigned char)key[index];

		if (byte >= 0x20 && byte < 0x7f && byte != '"' && byte != '\\') {
			luaext_convert_sink_bytes(sink, (const char *)&byte, 1);
		} else {
			char escape[8];
			int written = snprintf(escape, sizeof(escape), "\\x%02X", (unsigned int)byte);

			if (written > 0) {
				luaext_convert_sink_bytes(sink, escape, (size_t)written);
			}
		}
	}

	if (shown < len) {
		luaext_convert_sink_text(sink, "...");
	}

	luaext_convert_sink_text(sink, "\"");
}

/* The key alone, as it would be written in source: 3 or "name". */
static void luaext_convert_sink_key(luaext_convert_sink *sink, const luaext_convert_step *step)
{
	if (step->key_is_string) {
		luaext_convert_sink_key_string(sink, step->key_str, step->key_len);
	} else {
		luaext_convert_sink_long(sink, step->key_index);
	}
}

/*
 * The shortest key renders as three bytes ("[0]"), so no more than this many of the
 * outermost levels can show in a buffer of LUAEXT_CONVERT_PATH_MAX bytes.
 */
#define LUAEXT_CONVERT_PATH_LEVELS ((LUAEXT_CONVERT_PATH_MAX + 2) / 3)

/*
 * The subscript chain from the root down to `step`, outermost key first. The chain
 * is only linked towards the root, and a message is built where the stack may be
 * nearly used up, so it is walked once without recursion, keeping in a fixed array
 * the outermost levels that can fit the buffer (a ring: the last ones met on the way
 * up), and written from the outermost down. What does not fit is cut off at the end,
 * as the sink always cut it.
 */
static void luaext_convert_sink_path(luaext_convert_sink *sink, const luaext_convert_step *step)
{
	const luaext_convert_step *outermost[LUAEXT_CONVERT_PATH_LEVELS];
	size_t seen = 0;
	size_t shown;
	size_t index;

	for (; step != NULL; step = step->parent) {
		if (step->has_key) {
			outermost[seen % LUAEXT_CONVERT_PATH_LEVELS] = step;
			seen++;
		}
	}

	shown = seen < LUAEXT_CONVERT_PATH_LEVELS ? seen : LUAEXT_CONVERT_PATH_LEVELS;

	for (index = 0; index < shown; index++) {
		const luaext_convert_step *level =
			outermost[(seen - 1 - index) % LUAEXT_CONVERT_PATH_LEVELS];

		luaext_convert_sink_text(sink, "[");
		luaext_convert_sink_key(sink, level);
		luaext_convert_sink_text(sink, "]");
	}
}

static void luaext_convert_render_path(const char *root, const luaext_convert_step *step,
									   char *buffer, size_t size)
{
	luaext_convert_sink sink;

	luaext_convert_sink_init(&sink, buffer, size);
	luaext_convert_sink_text(&sink, root);
	luaext_convert_sink_path(&sink, step);
}

/*
 * Whether a script is running above a conversion that has nothing else to say so: a
 * host callback is open somewhere on this thread, in this sandbox or another. A
 * conversion refused for want of C stack answers a running script with the catchable
 * "C stack overflow" Lua error, which its pcall can handle, as it handles the same
 * error from a call; a host that called in with nothing running gets the
 * ConversionError the entry points document.
 */
bool luaext_convert_script_open(void)
{
	return LUAEXT_G(host_callbacks_open) > 0;
}

/* -------------------------------------------------------------------------
 * PHP -> Lua
 * ---------------------------------------------------------------------- */

typedef struct {
	luaext_sandbox *sandbox;
	lua_State *L;

	/* Where the stack is rewound to before raising, so a failure leaves it
	 * exactly as the caller handed it over. */
	int base_top;

	uint32_t max_depth;

	/* A script is running above this conversion (see luaext_convert_script_open). */
	bool under_script;
} luaext_convert_push_ctx;

static void luaext_convert_push_value(luaext_convert_push_ctx *ctx, zval *value,
									  luaext_convert_step *step, uint32_t depth);

/*
 * Abandon the conversion.
 *
 * Rewinding first matters: lua_error() unwinds to whichever protected call is
 * above us, and a half-built table left on the stack would be visible to
 * whatever runs next in this state.
 */
ZEND_COLD ZEND_NORETURN static void luaext_convert_push_fail(const luaext_convert_push_ctx *ctx,
															 const luaext_convert_step *step,
															 const char *detail)
{
	char path[LUAEXT_CONVERT_PATH_MAX];

	luaext_convert_render_path("value", step, path, sizeof(path));
	lua_settop(ctx->L, ctx->base_top);

	luaext_error_raise(ctx->L, LUAEXT_ERR_CONVERSION, true, "%s at %s", detail, path);
}

/*
 * Reserve Lua stack slots for one more level of nesting.
 *
 * luaL_checkstack() would raise its own untyped error here; growing by hand and
 * routing the failure through luaext_convert_push_fail() keeps a deep PHP array
 * arriving at the host as a ConversionError like every other refusal, rather
 * than as a bare "stack overflow" string.
 */
static void luaext_convert_push_reserve(const luaext_convert_push_ctx *ctx,
										const luaext_convert_step *step)
{
	if (!lua_checkstack(ctx->L, LUAEXT_CONVERT_SLOTS)) {
		luaext_convert_push_fail(ctx, step,
								 "Cannot convert a PHP array to Lua: the interpreter stack cannot "
								 "grow far enough to hold it");
	}
}

static void luaext_convert_push_array(luaext_convert_push_ctx *ctx, zend_array *array,
									  luaext_convert_step *step, uint32_t depth)
{
	lua_State *L = ctx->L;
	const luaext_convert_step *ancestor;
	uint32_t count;
	zend_ulong numeric_key;
	zend_string *string_key;
	zval *element;

	if (depth >= ctx->max_depth) {
		char detail[LUAEXT_CONVERT_DETAIL_MAX];

		snprintf(detail, sizeof(detail),
				 "Cannot convert a PHP array nested deeper than %u levels to Lua", ctx->max_depth);
		luaext_convert_push_fail(ctx, step, detail);
	}

	/* Each level is a C frame; the depth cap alone does not say how many fit. */
	if (luaext_c_stack_is_low()) {
		if (ctx->under_script || luaext_convert_script_open()) {
			/* The script chose how deep it is: the error is the one a call gets, and
			 * catchable. The stack is rewound as for any refusal. */
			lua_settop(ctx->L, ctx->base_top);
			luaext_error_raise(ctx->L, LUAEXT_ERR_RUNTIME, false, "C stack overflow");
		}

		luaext_convert_push_fail(ctx, step,
								 "Cannot convert a PHP array to Lua: too little C stack is left "
								 "at this depth");
	}

	/*
	 * Cycle detection walks the ancestors rather than every array seen so far:
	 * the same array appearing twice as a sibling is a shared subtree, which
	 * converts perfectly well into two Lua tables. Only an array that contains
	 * itself has no Lua representation.
	 */
	for (ancestor = step->parent; ancestor != NULL; ancestor = ancestor->parent) {
		if (ancestor->container == array) {
			luaext_convert_push_fail(ctx, step,
									 "Cannot convert a circular PHP array to Lua: this element is "
									 "one of its own parents");
		}
	}

	step->container = array;

	luaext_convert_push_reserve(ctx, step);

	count = zend_hash_num_elements(array);

	if (count > (uint32_t)INT_MAX) {
		count = (uint32_t)INT_MAX;
	}

	/*
	 * A list becomes a Lua sequence, so it is worth telling the interpreter to
	 * size the array part rather than the hash part.
	 */
	if (zend_array_is_list(array)) {
		lua_createtable(L, (int)count, 0);
	} else {
		lua_createtable(L, 0, (int)count);
	}

	ZEND_HASH_FOREACH_KEY_VAL(array, numeric_key, string_key, element)
	{
		luaext_convert_step child;

		child.parent = step;
		child.container = NULL;
		child.has_key = true;

		if (string_key != NULL) {
			child.key_is_string = true;
			child.key_stores_as_index = false;
			child.key_index = 0;
			child.key_str = ZSTR_VAL(string_key);
			child.key_len = ZSTR_LEN(string_key);

			lua_pushlstring(L, ZSTR_VAL(string_key), ZSTR_LEN(string_key));
		} else {
			child.key_is_string = false;
			child.key_stores_as_index = true;
			child.key_index = (zend_long)numeric_key;
			child.key_str = NULL;
			child.key_len = 0;

			/*
			 * The full int64 range, pushed as an integer. Integer keys stay
			 * lua_Integer, so values above 2^53 keep their exact value and
			 * PHP_INT_MIN survives as itself.
			 */
			lua_pushinteger(L, (lua_Integer)(zend_long)numeric_key);
		}

		luaext_convert_push_value(ctx, element, &child, depth + 1);

		/* Raw: the table was created here and has no metatable, so a metamethod
		 * could only come from somewhere it has no business coming from. */
		lua_rawset(L, -3);
	}
	ZEND_HASH_FOREACH_END();
}

static void luaext_convert_push_object(luaext_convert_push_ctx *ctx, zval *value,
									   const luaext_convert_step *step)
{
	zend_object *object = Z_OBJ_P(value);
	char detail[LUAEXT_CONVERT_DETAIL_MAX];

	if (!instanceof_function(object->ce, luaext_ce_lua_function)) {
		/*
		 * The one other object with a Lua representation is an instance of a
		 * class this sandbox registered with registerClass(), which crosses
		 * as an unforgeable userdata proxy — behaviour without properties,
		 * under the registration's explicit method selection. The LuaFunction
		 * branch is checked FIRST and stays first, so registering a class
		 * that is or extends LuaFunction can never shadow function-handle
		 * semantics. Everything else keeps the refusal: an unregistered
		 * object crossing silently is how a host hands a script its own
		 * internals.
		 */
		luaext_convert_push_reserve(ctx, step);

		if (ctx->sandbox != NULL && luaext_proxy_try_push(ctx->sandbox, ctx->L, object)) {
			return;
		}

		snprintf(detail, sizeof(detail),
				 "Cannot convert an instance of %s to Lua; only LuaFunction values and instances "
				 "of classes registered with registerClass() have a Lua representation",
				 ZSTR_VAL(object->ce->name));
		luaext_convert_push_fail(ctx, step, detail);
	}

	{
		luaext_function_obj *function = luaext_function_from_obj(object);

		/*
		 * A function handle names a slot in one sandbox's registry. Pushing it
		 * into a different interpreter would either read an unrelated slot or
		 * hand one state a value owned by another; both are worse than a
		 * refusal.
		 */
		if (ctx->sandbox == NULL || Z_TYPE(function->sandbox_zv) != IS_OBJECT ||
			Z_OBJ(function->sandbox_zv) != &ctx->sandbox->std) {
			luaext_convert_push_fail(
				ctx, step, "Cannot convert a LuaFunction belonging to a different sandbox to Lua");
		}

		if (function->ref < LUAEXT_REF_FIRST) {
			luaext_convert_push_fail(
				ctx, step, "Cannot convert a LuaFunction that no longer references a Lua function");
		}

		luaext_convert_push_reserve(ctx, step);
		luaext_convert_ref_push(ctx->sandbox, ctx->L, function->ref);

		if (!lua_isfunction(ctx->L, -1)) {
			lua_pop(ctx->L, 1);
			luaext_convert_push_fail(
				ctx, step, "Cannot convert a LuaFunction whose registry slot has been released");
		}
	}
}

static void luaext_convert_push_value(luaext_convert_push_ctx *ctx, zval *value,
									  luaext_convert_step *step, uint32_t depth)
{
	lua_State *L = ctx->L;

	/*
	 * A reference is transparent; what matters is what it points at. That also
	 * covers `$array[] = &$array`, which is the only way a PHP array can be
	 * cyclic — the dereferenced array is the same zend_array an ancestor step
	 * already recorded.
	 */
	ZVAL_DEREF(value);

	switch (Z_TYPE_P(value)) {
	case IS_UNDEF:
	case IS_NULL:
		lua_pushnil(L);
		return;

	case IS_FALSE:
		lua_pushboolean(L, 0);
		return;

	case IS_TRUE:
		lua_pushboolean(L, 1);
		return;

	case IS_LONG:
		lua_pushinteger(L, (lua_Integer)Z_LVAL_P(value));
		return;

	case IS_DOUBLE:
		lua_pushnumber(L, (lua_Number)Z_DVAL_P(value));
		return;

	case IS_STRING: {
		size_t string_limit =
			ctx->sandbox != NULL ? ctx->sandbox->policy.limits.max_string_length : (size_t)0;

		/*
		 * Refused here rather than left to the interpreter's own gate in the
		 * patched lstring.c, because that gate raises without rewinding this
		 * conversion's half-built tables -- and because a host handing over
		 * an oversized value deserves the ConversionError that names WHERE
		 * in its structure the refusal happened.
		 */
		if (string_limit != 0 && Z_STRLEN_P(value) > string_limit) {
			char detail[LUAEXT_CONVERT_DETAIL_MAX];

			snprintf(detail, sizeof(detail),
					 "Cannot convert a PHP string of %zu bytes to Lua: the sandbox's "
					 "Limits::$maxStringLength is %zu",
					 (size_t)Z_STRLEN_P(value), string_limit);
			luaext_convert_push_fail(ctx, step, detail);
		}

		/* Explicit length throughout: PHP strings are binary and a NUL byte in
		 * the middle of one is data, not a terminator. */
		lua_pushlstring(L, Z_STRVAL_P(value), Z_STRLEN_P(value));
		return;
	}

	case IS_ARRAY:
		luaext_convert_push_array(ctx, Z_ARRVAL_P(value), step, depth);
		return;

	case IS_OBJECT:
		luaext_convert_push_object(ctx, value, step);
		return;

	default: {
		char detail[LUAEXT_CONVERT_DETAIL_MAX];

		snprintf(detail, sizeof(detail), "Cannot convert a PHP %s to Lua",
				 zend_zval_type_name(value));
		luaext_convert_push_fail(ctx, step, detail);
	}
	}
}

static void luaext_convert_push_zval_with(luaext_sandbox *sandbox, lua_State *L, zval *value,
										  bool under_script)
{
	luaext_convert_push_ctx ctx;
	luaext_convert_step root;

	ctx.sandbox = sandbox;
	ctx.L = L;
	ctx.base_top = lua_gettop(L);
	ctx.max_depth = luaext_convert_depth_limit(sandbox);
	ctx.under_script = under_script;

	luaext_convert_step_root(&root);

	luaext_convert_push_value(&ctx, value, &root, 0);
}

void luaext_convert_push_zval(luaext_sandbox *sandbox, lua_State *L, zval *value)
{
	luaext_convert_push_zval_with(sandbox, L, value, false);
}

void luaext_convert_push_zval_for_script(luaext_sandbox *sandbox, lua_State *L, zval *value)
{
	luaext_convert_push_zval_with(sandbox, L, value, true);
}

/* -------------------------------------------------------------------------
 * Lua -> PHP
 * ---------------------------------------------------------------------- */

typedef struct {
	luaext_sandbox *sandbox;
	lua_State *L;

	/* What the rendered path starts with: "value", "return value 2", ... */
	const char *root;

	uint32_t max_depth;

	/*
	 * Whether the PHP-side bytes this conversion allocates are charged against
	 * the sandbox's memory limit.
	 *
	 * A Lua string is already billed by lua_Alloc, but the PHP copy made here is
	 * a SECOND allocation the limit never saw: hand a callback a large string and
	 * the process holds both, so a sandbox capped at N bytes transiently holds
	 * appreciably more. Tables are worse than strings, since a PHP array costs
	 * more per element than a Lua table does, and a table that shares a
	 * sub-table is expanded once per reference.
	 *
	 * A charge is only honest if something discharges it, so the caller that
	 * owns the lifetime decides how long it is held. The callback bridge holds
	 * it until the call returns and its params array is freed. The result paths
	 * (eval/call results and a global getter) bill for the walk and discharge
	 * the moment it ends, success or failure: from then on the zval is PHP's and
	 * PHP's own memory_limit governs it, but while it is being built the peak is
	 * bounded by the sandbox's remaining headroom. Holding that charge past the
	 * walk would burn budget nothing ever gives back.
	 *
	 * The converter MEASURES (always, into `produced`) and the boundary that
	 * owns the lifetime DECIDES (by setting `bill`). Callers that bill must
	 * discharge `produced` when they release the values.
	 */
	bool bill;
	size_t produced;

	/* Bytes charged ahead of need and not yet spent; see luaext_convert_account.
	 * Always handed back by luaext_convert_settle before a walk returns. */
	size_t reserve;

	/* Elements walked, for the strided interrupt check. Counts across the whole
	 * conversion rather than per table, so a wide tree of small tables is bounded
	 * the same way one large table is. */
	uint32_t elements;

	/* A script is running above this conversion (see luaext_convert_script_open). */
	bool under_script;
} luaext_convert_to_ctx;

static bool luaext_convert_value(luaext_convert_to_ctx *ctx, int index, luaext_convert_step *step,
								 uint32_t depth, zval *out);

/* Size of one advance charge: 256 hash buckets. */
#define LUAEXT_CONVERT_CHARGE_BLOCK (256 * sizeof(Bucket))

/*
 * Hand back the unspent part of the advance charge. Must run on every exit of
 * a walk, so the ledger holds exactly `produced` afterwards.
 */
static void luaext_convert_settle(luaext_convert_to_ctx *ctx)
{
	if (ctx->bill && ctx->reserve != 0) {
		luaext_alloc_discharge(ctx->sandbox, ctx->reserve);
	}

	ctx->reserve = 0;
}

/*
 * Account for `bytes` of PHP-side allocation, refusing when it does not fit.
 *
 * Charged BEFORE the allocation it describes, so a value too large for the
 * remaining budget is refused instead of being built and then complained about.
 * Always accumulates into `produced` even when not billing, so a caller can see
 * what a conversion cost without having paid for it.
 */
static bool luaext_convert_account(luaext_convert_to_ctx *ctx, size_t bytes, size_t transient,
								   const luaext_convert_step *step)
{
	if (ctx->bill && bytes != 0) {
		bool affordable = true;

		/*
		 * The sandbox's ceiling is not the only one. With no memoryBytes (or one
		 * above PHP's memory_limit) the charge below never refuses, and the walk
		 * would run into the engine's own limit, which is an uncatchable fatal.
		 * Asked first and measured against what ZendMM really holds, so a
		 * refusal here has charged nothing and has nothing to hand back.
		 */
		bool covered = bytes <= ctx->reserve;

		/*
		 * Only a new block charge or a resize (a peak above the charge) can
		 * move ZendMM toward its limit by more than the margin the last check
		 * left; an element the held reserve already covers is skipped, because
		 * the check costs a memory-usage read per element.
		 */
		if ((!covered || transient > bytes) &&
			!luaext_alloc_host_headroom(transient > bytes ? transient : bytes)) {
			affordable = false;
		} else if (covered) {
			/* Already paid for by an earlier block charge. */
			ctx->reserve -= bytes;
		} else {
			/*
			 * Small items are charged in blocks of 256 buckets: the allocator
			 * charge is cheap but not free, and charging per element would pay
			 * it once for every element of a large result. The block is still
			 * taken BEFORE what it covers is
			 * built. If it does not fit, fall back to charging exactly what is
			 * needed, so batching never refuses a conversion that per-item
			 * charging would have allowed.
			 */
			size_t block =
				bytes < LUAEXT_CONVERT_CHARGE_BLOCK ? LUAEXT_CONVERT_CHARGE_BLOCK : bytes;

			if (luaext_alloc_charge(ctx->sandbox, block)) {
				ctx->reserve += block - bytes;
			} else if (luaext_alloc_charge(ctx->sandbox, bytes - ctx->reserve)) {
				/* Only the shortfall was charged: the held reserve is spent. */
				ctx->reserve = 0;
			} else {
				affordable = false;
			}
		}

		if (!affordable) {
			/*
			 * MemoryLimitError, not ConversionError: the value is perfectly
			 * convertible and the sandbox (or the host's memory_limit) simply
			 * cannot afford it. Reporting it as a conversion problem would send
			 * a host looking for a type bug.
			 */
			char path[LUAEXT_CONVERT_PATH_MAX];

			luaext_convert_render_path(ctx->root, step, path, sizeof(path));
			zend_throw_exception_ex(
				luaext_ce_memory_limit_error, 0,
				"Converting %s for the host would need %zu more byte(s) than the "
				"sandbox's memory limit or PHP's memory_limit allows",
				path, bytes);
			return false;
		}
	}

	/*
	 * Accumulated only once the charge is taken (or when nothing is billing):
	 * the caller discharges `produced` when it releases what it built, so a
	 * refused charge counted here would later hand back bytes never taken and
	 * the ledger would stop describing live host memory.
	 */
	ctx->produced += bytes;

	return true;
}

/*
 * Grow the interpreter stack by `needed` slots, telling a budget refusal from a
 * genuine stack-size overflow exactly: growing reallocates the stack through
 * lua_Alloc, so a failure that moved the allocator's refusal count was the
 * budget and one that did not was the interpreter's own ceiling. (The stack
 * height cannot be used for this: lua_gettop is relative to the current frame,
 * while the ceiling applies to the whole stack, deep recursion included.)
 *
 * The advance charge is held against the budget while the walk allocates on
 * the Lua side, so a refusal with a reserve held is settled and retried once:
 * batching must never refuse what per-item charging would have allowed.
 */
typedef enum {
	LUAEXT_CONVERT_STACK_OK,
	LUAEXT_CONVERT_STACK_MEMORY,
	LUAEXT_CONVERT_STACK_OVERFLOW,
} luaext_convert_stack_result;

static luaext_convert_stack_result luaext_convert_grow_stack(luaext_convert_to_ctx *ctx, int needed)
{
	size_t before = luaext_alloc_refusals(ctx->sandbox);

	if (lua_checkstack(ctx->L, needed)) {
		return LUAEXT_CONVERT_STACK_OK;
	}

	if (luaext_alloc_refusals(ctx->sandbox) != before && ctx->bill && ctx->reserve != 0) {
		luaext_convert_settle(ctx);
		before = luaext_alloc_refusals(ctx->sandbox);

		if (lua_checkstack(ctx->L, needed)) {
			return LUAEXT_CONVERT_STACK_OK;
		}
	}

	return luaext_alloc_refusals(ctx->sandbox) != before ? LUAEXT_CONVERT_STACK_MEMORY
														 : LUAEXT_CONVERT_STACK_OVERFLOW;
}

ZEND_COLD static bool luaext_convert_to_fail(const luaext_convert_to_ctx *ctx,
											 const luaext_convert_step *step, const char *detail)
{
	char path[LUAEXT_CONVERT_PATH_MAX];

	luaext_convert_render_path(ctx->root, step, path, sizeof(path));
	zend_throw_exception_ex(luaext_ce_conversion_error, 0, "%s at %s", detail, path);

	return false;
}

static void luaext_convert_number(lua_State *L, int index, zval *out)
{
	/*
	 * lua_isinteger() rather than a floor() test: since Lua gained a real
	 * integer type, 2 and 2.0 are different values, and collapsing them into
	 * one PHP int would lose a distinction the script deliberately made.
	 */
	if (lua_isinteger(L, index)) {
		lua_Integer value = lua_tointeger(L, index);

#if SIZEOF_ZEND_LONG >= 8
		ZVAL_LONG(out, (zend_long)value);
#else
		/* A 32-bit PHP cannot hold every Lua integer; the ones it cannot hold
		 * become floats, which is what PHP itself does with such literals. */
		if (value < (lua_Integer)ZEND_LONG_MIN || value > (lua_Integer)ZEND_LONG_MAX) {
			ZVAL_DOUBLE(out, (double)value);
		} else {
			ZVAL_LONG(out, (zend_long)value);
		}
#endif
		return;
	}

	ZVAL_DOUBLE(out, (double)lua_tonumber(L, index));
}

static size_t luaext_convert_mm_block_size(size_t size);

static bool luaext_convert_function(luaext_convert_to_ctx *ctx, int index,
									const luaext_convert_step *step, zval *out)
{
	luaext_function_obj *function;
	int ref;

	if (ctx->sandbox == NULL) {
		return luaext_convert_to_fail(ctx, step,
									  "Cannot convert a Lua function without an owning sandbox");
	}

	/*
	 * Every visit makes a handle object, however often the same function recurs.
	 * Charged as the block ZendMM really hands zend_object_alloc for it, not the
	 * struct size: the request is the struct less the property slot a class
	 * without properties does not get, and on a debug PHP the allocator adds its
	 * per-block debug record on top -- so the struct size over-charges a release
	 * PHP and under-charges a debug one.
	 */
	if (!luaext_convert_account(
			ctx,
			luaext_convert_mm_block_size(sizeof(luaext_function_obj) +
										 zend_object_properties_size(luaext_ce_lua_function)),
			0, step)) {
		return false;
	}

	/*
	 * The registry slot is taken before the handle exists. Reserving it can
	 * raise a Lua memory error, and doing that while holding a live zval would
	 * longjmp past its release. The store allocates on the Lua side, so the held
	 * advance charge is handed back first and does not count against it.
	 */
	luaext_convert_settle(ctx);
	ref = luaext_convert_ref_create(ctx->sandbox, ctx->L, index);

	if (ref < LUAEXT_REF_FIRST) {
		return false;
	}

	object_init_ex(out, luaext_ce_lua_function);

	function = Z_LUAEXT_FUNCTION_P(out);
	function->ref = ref;
	ZVAL_OBJ_COPY(&function->sandbox_zv, &ctx->sandbox->std);

	return true;
}

/*
 * Work out the PHP key a Lua key becomes, and refuse the ones that have no
 * faithful answer.
 *
 * PHP normalises "1" to the integer key 1, so a Lua table holding both t[1] and
 * t["1"] describes two values PHP can only store as one. Detecting that here,
 * by key rather than after the fact, is what turns silent data loss into a
 * refusal that names the key responsible.
 */
static bool luaext_convert_key(luaext_convert_to_ctx *ctx, int key_index,
							   const luaext_convert_step *step, luaext_convert_step *child)
{
	lua_State *L = ctx->L;
	int type = lua_type(L, key_index);

	child->has_key = true;

	if (type == LUA_TNUMBER) {
		lua_Integer value;

		if (!lua_isinteger(L, key_index)) {
			char detail[LUAEXT_CONVERT_DETAIL_MAX];

			/*
			 * Lua itself normalises a float key with an exact integer value to
			 * an integer key, so anything still floating here is genuinely
			 * fractional or out of integer range. PHP would truncate it and
			 * merge it with a neighbour.
			 */
			snprintf(detail, sizeof(detail),
					 "Cannot convert a Lua table to a PHP array: the key %.14g is a float and PHP "
					 "array keys are integers or strings",
					 (double)lua_tonumber(L, key_index));
			return luaext_convert_to_fail(ctx, step, detail);
		}

		value = lua_tointeger(L, key_index);

#if SIZEOF_ZEND_LONG < 8
		if (value < (lua_Integer)ZEND_LONG_MIN || value > (lua_Integer)ZEND_LONG_MAX) {
			return luaext_convert_to_fail(ctx, step,
										  "Cannot convert a Lua table to a PHP array: a key lies "
										  "outside PHP's integer range");
		}
#endif

		child->key_is_string = false;
		child->key_stores_as_index = true;
		child->key_index = (zend_long)value;
		child->key_str = NULL;
		child->key_len = 0;

		return true;
	}

	if (type == LUA_TSTRING) {
		zend_ulong numeric;
		size_t length;

		/* Safe on a value that is already a string: lua_tolstring only rewrites
		 * the stack slot when it has to convert a number. */
		child->key_str = lua_tolstring(L, key_index, &length);
		child->key_len = length;
		child->key_is_string = true;
		child->key_index = 0;

		/* Exactly PHP's own rule, applied to the raw bytes so an embedded NUL
		 * cannot make a key look numeric when PHP would not agree. */
		child->key_stores_as_index =
			ZEND_HANDLE_NUMERIC_STR(child->key_str, child->key_len, numeric) != 0;

		if (child->key_stores_as_index) {
			child->key_index = (zend_long)numeric;
		}

		return true;
	}

	{
		char detail[LUAEXT_CONVERT_DETAIL_MAX];

		snprintf(detail, sizeof(detail),
				 "Cannot convert a Lua table to a PHP array: a %s cannot be a PHP array key",
				 lua_typename(L, type));
		return luaext_convert_to_fail(ctx, step, detail);
	}
}

static bool luaext_convert_key_collides(const luaext_convert_step *child, const HashTable *target)
{
	if (child->key_stores_as_index) {
		return zend_hash_index_exists(target, (zend_ulong)child->key_index);
	}

	return zend_hash_str_exists(target, child->key_str, child->key_len);
}

/* How PHP would write the key, which is the half of the collision the caller
 * cannot see from the Lua side. */
static void luaext_convert_sink_php_key(luaext_convert_sink *sink, const luaext_convert_step *child)
{
	if (child->key_stores_as_index) {
		luaext_convert_sink_long(sink, child->key_index);
	} else {
		luaext_convert_sink_key_string(sink, child->key_str, child->key_len);
	}
}

/*
 * What ZendMM really takes for a request of `size` bytes: the next bin up for a
 * small block, whole pages above ZEND_MM_MAX_SMALL_SIZE. Larger than a chunk is
 * left at page granularity, which is the floor of what it takes.
 *
 * ZendMM's small bins are 8-byte steps up to 64 and then four bins per doubling
 * (16-byte steps to 128, 32 to 256, and so on up to 512-byte steps to 3072), so
 * the bin is a round-up to the step of the range `size` falls in. This runs for
 * every element of a result, which is why it is not a scan of the bin table.
 *
 * ZEND_MM_OVERHEAD is added first, as ZendMM adds it: 0 on a release PHP, and
 * on a debug PHP the per-block debug record, which moves every request up the
 * bins. Without it a debug host's real usage outruns the charge.
 */
static size_t luaext_convert_mm_block_size(size_t size)
{
	size_t step;

	size += ZEND_MM_OVERHEAD;

	if (size > ZEND_MM_MAX_SMALL_SIZE) {
		return ZEND_MM_ALIGNED_SIZE_EX(size, ZEND_MM_PAGE_SIZE);
	}

	if (size <= 64) {
		step = 8;
	} else if (size <= 128) {
		step = 16;
	} else if (size <= 256) {
		step = 32;
	} else if (size <= 512) {
		step = 64;
	} else if (size <= 1024) {
		step = 128;
	} else if (size <= 2048) {
		step = 256;
	} else {
		step = 512;
	}

	return size == 0 ? step : ((size + step - 1) / step) * step;
}

/*
 * Bytes of PHP memory inserting the entry described by `child` into `target`
 * will newly allocate, worked out BEFORE the insert from the table's own state
 * by following zend_hash's rules: the first insert allocates the data block at
 * the rounded-up table size (packed for a small integer key, otherwise hashed
 * with its 2*size index), a full table doubles, and a packed table that takes a
 * string or distant integer key converts to a hash. A string key is a separate
 * non-interned zend_string on top. Every block is rounded to the size ZendMM
 * really takes (bin or whole pages) before the difference is taken. `transient`
 * receives the peak ZendMM demand of the insert, which a resize makes larger
 * than the charge. Where the exact path is unclear the larger outcome is assumed.
 */
static size_t luaext_convert_insert_cost(const HashTable *target, const luaext_convert_step *child,
										 size_t *transient)
{
	size_t cost =
		child->key_stores_as_index
			? 0
			: luaext_convert_mm_block_size(ZEND_MM_ALIGNED_SIZE(_ZSTR_STRUCT_SIZE(child->key_len)));
	uint32_t table_size = target->nTableSize;
	size_t before;
	size_t after;
	bool index_key = child->key_stores_as_index;
	zend_ulong index = index_key ? (zend_ulong)child->key_index : 0;

	/*
	 * The common element: the table already has room, so nothing but the key
	 * is allocated. Settled without working out block sizes that cancel out.
	 */
	if (!(HT_FLAGS(target) & HASH_FLAG_UNINITIALIZED)) {
		if (HT_IS_PACKED(target) ? (index_key && index < table_size && index >= target->nNumUsed)
								 : target->nNumUsed < table_size) {
			*transient = cost;

			return cost;
		}
	}

	if (HT_FLAGS(target) & HASH_FLAG_UNINITIALIZED) {
		before = 0;
		after = (index_key && index < table_size)
					? HT_PACKED_SIZE_EX(table_size, HT_MIN_MASK)
					: HT_SIZE_EX(table_size, HT_SIZE_TO_MASK(table_size));
	} else if (HT_IS_PACKED(target)) {
		before = HT_PACKED_SIZE(target);

		if (index_key && index < target->nNumUsed) {
			/*
			 * A key below the fill is necessarily an undefined hole (collisions
			 * are refused before the insert): zend_hash converts the table to a
			 * hash at its current size, and the rehash compacts the hole away, so
			 * no doubling follows.
			 */
			after = HT_SIZE_EX(table_size, HT_SIZE_TO_MASK(table_size));
		} else if (index_key && index < table_size) {
			after = before;
		} else if (index_key && (index >> 1) < table_size &&
				   (table_size >> 1) < target->nNumOfElements) {
			/* Packed growth: the table doubles and stays packed. */
			after = HT_PACKED_SIZE_EX(table_size * 2, HT_MIN_MASK);
		} else {
			/* Converts to a hash, doubling first when it is already full. */
			uint32_t hashed_size = target->nNumUsed >= table_size ? table_size * 2 : table_size;

			after = HT_SIZE_EX(hashed_size, HT_SIZE_TO_MASK(hashed_size));
		}
	} else {
		before = HT_SIZE(target);
		after = target->nNumUsed >= table_size
					? HT_SIZE_EX(table_size * 2, HT_SIZE_TO_MASK(table_size * 2))
					: before;
	}

	before = before ? luaext_convert_mm_block_size(before) : 0;
	after = luaext_convert_mm_block_size(after);

	/*
	 * A resize does not grow in place: zend_hash allocates the whole new block
	 * while the old one is still live, so the demand on ZendMM at that moment is
	 * the new block in full plus the key, not the growth that gets charged.
	 */
	*transient = after > before ? cost + after : cost;

	return cost + (after > before ? after - before : 0);
}

/*
 * True when inserting the integer-keyed entry `child` allocates nothing: the
 * table is initialised and has a free slot (a packed table also needs the key
 * inside its current size and at or past its fill, since a key below the fill is
 * a hole that converts the table to a hash). Mirrors the early return of luaext_convert_insert_cost.
 */
static inline bool luaext_convert_index_insert_is_free(const HashTable *target,
													   const luaext_convert_step *child)
{
	if (HT_FLAGS(target) & HASH_FLAG_UNINITIALIZED) {
		return false;
	}

	return HT_IS_PACKED(target) ? ((zend_ulong)child->key_index < target->nTableSize &&
								   (zend_ulong)child->key_index >= target->nNumUsed)
								: target->nNumUsed < target->nTableSize;
}

static bool luaext_convert_table(luaext_convert_to_ctx *ctx, int index, luaext_convert_step *step,
								 uint32_t depth, zval *out)
{
	lua_State *L = ctx->L;
	const luaext_convert_step *ancestor;
	const void *identity = lua_topointer(L, index);
	HashTable *target;
	size_t hint = 0;
	int top = lua_gettop(L);

	if (depth >= ctx->max_depth) {
		char detail[LUAEXT_CONVERT_DETAIL_MAX];

		snprintf(detail, sizeof(detail),
				 "Cannot convert a Lua table nested deeper than %u levels to PHP", ctx->max_depth);
		return luaext_convert_to_fail(ctx, step, detail);
	}

	/* Each level is a C frame; the depth cap alone does not say how many fit. */
	if (luaext_c_stack_is_low()) {
		if (ctx->under_script || luaext_convert_script_open()) {
			/* The script chose how deep it is: a catchable RuntimeError, which the
			 * trampoline raises into it as the error a call gets. Nothing is latched. */
			zend_throw_exception(luaext_ce_runtime_error, "C stack overflow", 0);

			return false;
		}

		return luaext_convert_to_fail(
			ctx, step,
			"Cannot convert a Lua table to PHP: too little C stack is left at this depth");
	}

	/* Ancestors only, for the same reason as the other direction: a table
	 * reachable twice is a shared subtree, not a cycle. */
	for (ancestor = step->parent; ancestor != NULL; ancestor = ancestor->parent) {
		if (ancestor->container == identity) {
			return luaext_convert_to_fail(
				ctx, step,
				"Cannot convert a circular Lua table to PHP: this table is one of its own parents");
		}
	}

	step->container = identity;

	luaext_convert_stack_result grown = luaext_convert_grow_stack(ctx, LUAEXT_CONVERT_SLOTS + 1);

	if (grown != LUAEXT_CONVERT_STACK_OK) {
		if (grown == LUAEXT_CONVERT_STACK_MEMORY) {
			char path[LUAEXT_CONVERT_PATH_MAX];

			luaext_convert_render_path(ctx->root, step, path, sizeof(path));
			zend_throw_exception_ex(luaext_ce_memory_limit_error, 0,
									"Converting %s for the host would need more memory than the "
									"sandbox's memory limit allows",
									path);

			return false;
		}

		return luaext_convert_to_fail(
			ctx, step,
			"Cannot convert a Lua table to PHP: the interpreter stack cannot grow far enough");
	}

	/*
	 * Only a hint, and a clamped one. lua_rawlen returns a border, which a
	 * script can push arbitrarily high with a single sparse assignment; sizing
	 * a PHP array to an attacker-chosen number before a single element has been
	 * read would be a one-line memory exhaustion.
	 */
	{
		lua_Unsigned sequence = lua_rawlen(L, index);

		hint = sequence < LUAEXT_CONVERT_SIZE_HINT_MAX ? (size_t)sequence
													   : LUAEXT_CONVERT_SIZE_HINT_MAX;

		/*
		 * The array header is real PHP memory the moment array_init_size
		 * returns: an empty table shared 100k times is 100k headers. The slots
		 * the hint reserves are allocated by the first insert, so they are
		 * charged there, at the size zend_hash really picks (see
		 * luaext_convert_insert_cost). Charged now, before anything is built,
		 * so nothing is released on refusal.
		 */
		if (!luaext_convert_account(ctx, sizeof(zend_array), 0, step)) {
			return false;
		}

		array_init_size(out, (uint32_t)hint);
	}

	target = Z_ARRVAL_P(out);

	lua_pushnil(L);

	while (lua_next(L, index) != 0) {
		luaext_convert_step child;
		zval element;
		int value_index = lua_gettop(L);

		/*
		 * Asked, not raised. LUAEXT_CHECK would longjmp, and this loop holds a
		 * half-built PHP array plus two Lua stack slots -- so it unwinds through
		 * the ordinary failure path instead, which releases both.
		 *
		 * Strided, like the interrupt checks patched into the vendored string and
		 * utf8 loops, because this one is per ELEMENT rather than per allocation:
		 * a relaxed load is cheap but a million of them is not free, and the
		 * quantity being bounded is time, which a stride still bounds.
		 *
		 * WHAT THIS CATCHES, precisely. The callback bridge already tests the flag
		 * before entering PHP, so a conversion that starts after a breach never
		 * begins. This is the other half: a conversion ALREADY UNDERWAY when the
		 * watchdog raises the flag mid-walk. Without it, that walk would run to
		 * completion however long it took -- bounded by memoryBytes, since the
		 * table has to be built inside the sandbox, but not by the CPU or
		 * wall-clock limit the host actually set.
		 *
		 * That window is a race with a background thread and has no deterministic
		 * test; it is guarded by reasoning rather than by a .phpt, which is worth
		 * stating plainly rather than implying coverage that does not exist.
		 */
		if ((++ctx->elements & (LUAEXT_CONVERT_IRQ_STRIDE - 1u)) == 0u &&
			luaext_interrupt_pending(L)) {
			(void)luaext_convert_to_fail(
				ctx, step, "Converting a Lua table to PHP was interrupted by a limit");
			goto failed;
		}

		child.parent = step;
		child.container = NULL;

		/* Key first, and refused before any work is done on the value it
		 * carries: a collision is a property of the key alone. */
		if (!luaext_convert_key(ctx, value_index - 1, step, &child)) {
			goto failed;
		}

		if (luaext_convert_key_collides(&child, target)) {
			char detail[LUAEXT_CONVERT_DETAIL_MAX];
			luaext_convert_sink sink;

			luaext_convert_sink_init(&sink, detail, sizeof(detail));
			luaext_convert_sink_text(&sink, "Cannot convert a Lua table to a PHP array: the key ");
			luaext_convert_sink_key(&sink, &child);
			luaext_convert_sink_text(&sink, " collides with a key the table already carries, "
											"because PHP stores both of them as ");
			luaext_convert_sink_php_key(&sink, &child);

			(void)luaext_convert_to_fail(ctx, step, detail);
			goto failed;
		}

		ZVAL_UNDEF(&element);

		if (!luaext_convert_value(ctx, value_index, &child, depth + 1, &element)) {
			goto failed;
		}

		/* Drop the value; lua_next needs the key left where it is. child.key_str
		 * still points into that key, which keeps it anchored against the GC. */
		lua_pop(L, 1);

		/*
		 * What this insert makes zend_hash allocate: the data block when the
		 * insert initialises, grows or converts the table, and a separate
		 * zend_string for a string key. Charged before the insert, from the
		 * table's own state, so the charge tracks the real allocation however
		 * the script shaped the table.
		 */
		/*
		 * An integer key into a table that already has room allocates nothing
		 * (insert_cost would be 0 and account would add 0), so the packed and
		 * list-like result, the commonest large one, skips both calls. A key
		 * below a packed table's fill is not that: it is a hole that converts
		 * the table to a hash, so it takes the full cost model.
		 */
		if (!(child.key_stores_as_index && luaext_convert_index_insert_is_free(target, &child))) {
			size_t transient = 0;
			size_t insert_cost = luaext_convert_insert_cost(target, &child, &transient);

			if (!luaext_convert_account(ctx, insert_cost, transient, step)) {
				luaext_host_zval_release(ctx->sandbox, &element);
				goto failed;
			}
		}

		if (child.key_stores_as_index) {
			zend_hash_index_update(target, (zend_ulong)child.key_index, &element);
		} else {
			zend_hash_str_update(target, child.key_str, child.key_len, &element);
		}
	}

	return true;

failed:
	lua_settop(L, top);
	luaext_host_zval_release(ctx->sandbox, out);
	ZVAL_NULL(out);

	return false;
}

static bool luaext_convert_value(luaext_convert_to_ctx *ctx, int index, luaext_convert_step *step,
								 uint32_t depth, zval *out)
{
	lua_State *L = ctx->L;

	/* Something valid before anything can fail: callers hand over an
	 * uninitialised zval and must be able to release it either way. */
	ZVAL_NULL(out);

	switch (lua_type(L, index)) {
	case LUA_TNIL:
		return true;

	case LUA_TBOOLEAN:
		ZVAL_BOOL(out, lua_toboolean(L, index));
		return true;

	case LUA_TNUMBER:
		luaext_convert_number(L, index, out);
		return true;

	case LUA_TSTRING: {
		size_t length;
		const char *bytes = lua_tolstring(L, index, &length);

		/* Lengths 0 and 1 are interned and cost nothing more; anything longer is
		 * a zend_string block that ZendMM rounds to a bin or whole pages. */
		size_t string_cost = length + sizeof(zend_string);

		if (length > 1) {
			string_cost =
				luaext_convert_mm_block_size(ZEND_MM_ALIGNED_SIZE(_ZSTR_STRUCT_SIZE(length)));
		}

		if (!luaext_convert_account(ctx, string_cost, 0, step)) {
			return false;
		}

		/* Length-carrying copy: a Lua string is a byte string and its NUL
		 * bytes are content. */
		ZVAL_STRINGL_FAST(out, bytes, length);
		return true;
	}

	case LUA_TTABLE:
		return luaext_convert_table(ctx, index, step, depth, out);

	case LUA_TFUNCTION:
		return luaext_convert_function(ctx, index, step, out);

	case LUA_TTHREAD:
		return luaext_convert_to_fail(ctx, step,
									  "Cannot convert a Lua coroutine to PHP: coroutines are an "
									  "in-script tool and have no PHP-side handle");

	case LUA_TUSERDATA: {
		/*
		 * A proxy unwraps to the original PHP instance — host-side identity
		 * (===) holds. Cross-sandbox proxies cannot occur here: a Lua value
		 * never leaves its lua_State, so any proxy this state holds was
		 * pushed by this sandbox. Everything else keeps the refusal.
		 */
		const luaext_proxy_ud *proxy = luaext_proxy_test(ctx->sandbox, ctx->L, index);

		if (proxy != NULL) {
			ZVAL_OBJ_COPY(out, proxy->object);
			return true;
		}

		return luaext_convert_to_fail(
			ctx, step, "Cannot convert Lua userdata to PHP: it would hand out a raw pointer");
	}

	case LUA_TLIGHTUSERDATA:
		return luaext_convert_to_fail(
			ctx, step, "Cannot convert Lua userdata to PHP: it would hand out a raw pointer");

	case LUA_TNONE:
		return luaext_convert_to_fail(ctx, step, "There is no Lua value at that stack position");

	default:
		return luaext_convert_to_fail(ctx, step, "Cannot convert this Lua value to PHP");
	}
}

static bool luaext_convert_to_zval_inner(luaext_sandbox *sandbox, lua_State *L, int index,
										 zval *out, bool bill, size_t *billed, bool under_script)
{
	/* Zeroed rather than assigned field by field: `bill` and `produced` decide
	 * whether the memory limit is charged, so a field left out is not a missing
	 * value but a wrong one. */
	luaext_convert_to_ctx ctx = {0};
	luaext_convert_step root;
	bool converted;

	ctx.sandbox = sandbox;
	ctx.L = L;
	ctx.root = "value";
	ctx.max_depth = luaext_convert_depth_limit(sandbox);
	ctx.bill = bill;
	ctx.produced = 0;
	ctx.elements = 0;
	ctx.under_script = under_script;

	luaext_convert_step_root(&root);

	/*
	 * A zval is owned from here down -- `out`, and the part-built arrays inside
	 * it -- so raising would abandon it. Everything below throws and returns
	 * instead; this arms the debug assertion that says so.
	 */
	LUAEXT_NO_RAISE_BEGIN(L);
	converted = luaext_convert_value(&ctx, lua_absindex(L, index), &root, 0, out);
	LUAEXT_NO_RAISE_END(L);
	luaext_convert_settle(&ctx);

	/* Reported even on failure: a partial conversion has already charged for
	 * what it managed to build, and the caller has to give that back. */
	if (billed != NULL) {
		*billed = ctx.produced;
	}

	return converted;
}

bool luaext_convert_to_zval(luaext_sandbox *sandbox, lua_State *L, int index, zval *out)
{
	size_t produced = 0;
	bool converted;

	/* Billed for the walk only; see luaext_convert_to_ctx::bill. A NULL sandbox
	 * has nothing to charge. */
	converted =
		luaext_convert_to_zval_inner(sandbox, L, index, out, sandbox != NULL, &produced, false);

	if (sandbox != NULL) {
		luaext_alloc_discharge(sandbox, produced);
	}

	return converted;
}

bool luaext_convert_to_zval_billed(luaext_sandbox *sandbox, lua_State *L, int index, zval *out,
								   size_t *billed)
{
	return luaext_convert_to_zval_inner(sandbox, L, index, out, true, billed, true);
}

bool luaext_convert_stack_to_array(luaext_sandbox *sandbox, lua_State *L, int first, int count,
								   zval *out)
{
	int top = lua_gettop(L);
	int base;
	int offset;
	bool converted = true;
	luaext_convert_to_ctx ctx = {0};
	luaext_convert_step root;
	char label[48];

	if (count <= 0) {
		array_init(out);
		return true;
	}

	base = lua_absindex(L, first);

	/* Checked before the array exists, so this path owns nothing to unwind. */
	if (base < 1 || base > top || base > top - count + 1) {
		array_init(out);
		zend_throw_exception_ex(luaext_ce_conversion_error, 0,
								"Cannot read %d value(s) from the Lua stack: only %d are present",
								count, top - base + 1 > 0 ? top - base + 1 : 0);

		return false;
	}

	/*
	 * One context for every returned value: the walk is billed as a whole, so a
	 * string returned four times is four copies against one budget rather than
	 * four separate budgets. Zeroed, because `bill` and `produced` decide
	 * whether the memory limit is charged. Billed for the walk only and
	 * discharged below on every path, since the zvals are PHP's afterwards.
	 */
	ctx.sandbox = sandbox;
	ctx.L = L;
	ctx.root = label;
	ctx.max_depth = luaext_convert_depth_limit(sandbox);
	ctx.bill = sandbox != NULL;

	LUAEXT_NO_RAISE_BEGIN(L);

	/* The outer array is PHP memory too, and is paid for before it exists. */
	luaext_convert_step_root(&root);
	snprintf(label, sizeof(label), "return values");

	if (!luaext_convert_account(&ctx, (size_t)count * sizeof(Bucket), 0, &root)) {
		array_init(out);
		LUAEXT_NO_RAISE_END(L);
		luaext_convert_settle(&ctx);

		if (sandbox != NULL) {
			luaext_alloc_discharge(sandbox, ctx.produced);
		}

		return false;
	}

	array_init_size(out, (uint32_t)count);

	for (offset = 0; offset < count && converted; offset++) {
		luaext_convert_step element_root;
		zval element;

		snprintf(label, sizeof(label), "return value %d", offset + 1);
		luaext_convert_step_root(&element_root);

		ZVAL_UNDEF(&element);

		converted = luaext_convert_value(&ctx, base + offset, &element_root, 0, &element);

		if (converted) {
			/* Zero-indexed and in stack order, which is the shape every
			 * multi-return arrives in on the PHP side. */
			add_next_index_zval(out, &element);
		}
	}

	LUAEXT_NO_RAISE_END(L);
	luaext_convert_settle(&ctx);

	if (!converted) {
		luaext_host_crossing crossing;

		luaext_host_frame_enter(sandbox, &crossing);
		zval_ptr_dtor(out);
		luaext_host_frame_leave(sandbox, &crossing);
		array_init(out);
	}

	if (sandbox != NULL) {
		luaext_alloc_discharge(sandbox, ctx.produced);
	}

	return converted;
}

/* -------------------------------------------------------------------------
 * Registry ref slots
 *
 * One table in the registry, keyed by the address of luaext_key_refs, mapping
 * small integers to Lua values so a PHP handle can name one.
 *
 * Released slots go on a freelist and are handed out again. The extension this
 * replaces only ever incremented its counter, so a worker sandbox that compiled
 * and dropped functions for long enough walked it toward INT_MAX and grew a
 * registry table full of holes on the way. Reuse bounds both by the number of
 * handles alive at once instead of the number ever created.
 * ---------------------------------------------------------------------- */

/*
 * Owns the freelist array on Lua's behalf.
 *
 * The array is plain process memory rather than request memory, matching the
 * Lua heap: a sandbox may outlive the request that built it in a worker SAPI.
 * That leaves the question of who frees it, and the answer is lua_close(),
 * which runs this finaliser — so the freelist cannot outlive the state it
 * describes and needs no cooperation from the sandbox lifecycle.
 */
#define LUAEXT_REF_OWNER_MAGIC 0x4C58526Fu /* "LXRo" */

typedef struct {
	uint32_t magic; /* LUAEXT_REF_OWNER_MAGIC, no script can write it */
	luaext_sandbox *sandbox;
	uintptr_t sandbox_inverse; /* ~sandbox: a second word that must agree with the first */
} luaext_ref_owner;

_Static_assert(
	offsetof(luaext_ref_owner, magic) == 0,
	"the magic is the first field, so the box types that share a size are told apart by it");

static int luaext_convert_refs_release_owner(lua_State *L)
{
	luaext_ref_owner *owner = (luaext_ref_owner *)lua_touserdata(L, 1);

	/* Under debugMutate a script can hand this finaliser any userdata: size,
	 * then the struct's own magic, then the sandbox it names must be this
	 * state's, before a pointer is followed. */
	if (owner == NULL || lua_type(L, 1) != LUA_TUSERDATA ||
		lua_rawlen(L, 1) != sizeof(luaext_ref_owner) || owner->magic != LUAEXT_REF_OWNER_MAGIC ||
		owner->sandbox == NULL || owner->sandbox != LUAEXT_SB(L) ||
		owner->sandbox_inverse != ~(uintptr_t)owner->sandbox) {
		return 0;
	}

	if (owner->sandbox->ref_freelist != NULL) {
		pefree(owner->sandbox->ref_freelist, 1);
		owner->sandbox->ref_freelist = NULL;
	}

	owner->sandbox->ref_freelist_len = 0;
	owner->sandbox->ref_freelist_cap = 0;
	owner->sandbox = NULL;

	return 0;
}

/* Pushes the refs table. Returns false, having pushed nothing, when there is
 * none and `create` is false. */
static bool luaext_convert_refs_table(luaext_sandbox *sandbox, lua_State *L, bool create)
{
	if (lua_rawgetp(L, LUA_REGISTRYINDEX, &luaext_key_refs) == LUA_TTABLE) {
		return true;
	}

	lua_pop(L, 1);

	if (!create) {
		return false;
	}

	lua_createtable(L, 8, 1);

	/*
	 * Slot 0 is the finaliser that owns the freelist. Setting a metatable that
	 * already carries __gc is what marks the userdata for finalisation, so the
	 * order here is load bearing.
	 */
	{
		luaext_ref_owner *owner = (luaext_ref_owner *)lua_newuserdatauv(L, sizeof(*owner), 0);

		owner->magic = LUAEXT_REF_OWNER_MAGIC;
		owner->sandbox = sandbox;
		owner->sandbox_inverse = ~(uintptr_t)sandbox;

		lua_createtable(L, 0, 2);
		lua_pushcfunction(L, luaext_convert_refs_release_owner);
		lua_setfield(L, -2, "__gc");
		lua_pushboolean(L, 0);
		lua_setfield(L, -2, "__metatable");
		lua_setmetatable(L, -2);

		lua_rawseti(L, -2, LUAEXT_REF_OWNER);
	}

	lua_pushvalue(L, -1);
	lua_rawsetp(L, LUA_REGISTRYINDEX, &luaext_key_refs);

	return true;
}

static bool luaext_convert_freelist_push(luaext_sandbox *sandbox, int ref)
{
	if (sandbox->ref_freelist_len == sandbox->ref_freelist_cap) {
		uint32_t grown = sandbox->ref_freelist_cap != 0 ? sandbox->ref_freelist_cap * 2 : 8;

		/*
		 * The freelist can only be as long as the number of slots alive at
		 * once, so this ceiling is unreachable short of a million simultaneous
		 * handles. Past it a released slot is simply not recycled, which costs
		 * an index rather than correctness.
		 */
		if (grown > LUAEXT_REF_FREELIST_MAX) {
			return false;
		}

		sandbox->ref_freelist =
			(int *)safe_perealloc(sandbox->ref_freelist, grown, sizeof(int), 0, 1);
		sandbox->ref_freelist_cap = grown;
	}

	sandbox->ref_freelist[sandbox->ref_freelist_len++] = ref;

	return true;
}

/*
 * The allocating half of taking a slot, run under lua_pcall.
 *
 * Creating the refs table and storing into it are the only allocations the
 * Lua->PHP direction makes inside the interpreter, and an allocation failure in
 * Lua is a longjmp. Every caller here is a PHP method body part-way through
 * building a zval, so a longjmp would abandon it. Protecting these two calls is
 * what makes "throws a PHP exception and returns" true rather than
 * true-unless-out-of-memory.
 *
 * Arguments: 1 = the value to reference, 2 = the slot to store it in.
 */
static int luaext_convert_ref_store(lua_State *L)
{
	LUAEXT_INTERNAL_ONLY(L, 3);

	(void)luaext_convert_refs_table(LUAEXT_SB(L), L, true);

	lua_pushvalue(L, 1);
	lua_rawseti(L, -2, lua_tointeger(L, 2));

	return 0;
}

int luaext_convert_ref_create(luaext_sandbox *sandbox, lua_State *L, int index)
{
	int ref;

	if (sandbox == NULL || L == NULL) {
		zend_throw_exception(luaext_ce_conversion_error,
							 "Cannot reference a Lua value without an open sandbox", 0);
		return -1;
	}

	index = lua_absindex(L, index);

	size_t refusals_before = luaext_alloc_refusals(sandbox);

	if (!lua_checkstack(L, 5)) {
		if (luaext_alloc_refusals(sandbox) != refusals_before) {
			zend_throw_exception(luaext_ce_memory_limit_error,
								 "Cannot reference a Lua value: not enough memory", 0);
			return -1;
		}

		zend_throw_exception(luaext_ce_conversion_error,
							 "Cannot reference a Lua value: the interpreter stack cannot grow", 0);
		return -1;
	}

	if (sandbox->ref_freelist_len > 0) {
		ref = sandbox->ref_freelist[--sandbox->ref_freelist_len];
	} else {
		if (sandbox->next_ref < LUAEXT_REF_FIRST) {
			sandbox->next_ref = LUAEXT_REF_FIRST;
		}

		if (sandbox->next_ref == INT_MAX) {
			zend_throw_exception(luaext_ce_conversion_error,
								 "Cannot reference a Lua value: the sandbox has no free registry "
								 "slots left",
								 0);
			return -1;
		}

		ref = sandbox->next_ref++;
	}

	lua_pushcfunction(L, luaext_convert_ref_store);
	lua_pushvalue(L, index);
	lua_pushinteger(L, (lua_Integer)ref);
	lua_pushlightuserdata(L, &ref);

	luaext_fatal_scope ref_scope;

	luaext_fatal_scope_enter(sandbox, &ref_scope);
	const void *armed = luaext_internal_arm(sandbox, &ref);
	int status = luaext_pcall_internal(sandbox, L, 3, 0);
	luaext_internal_disarm(sandbox, armed);

	if (status != LUA_OK) {
		/* Nothing was written, so the slot goes straight back rather than being
		 * stranded between the counter and the freelist. */
		(void)luaext_convert_freelist_push(sandbox, ref);

		if (status == LUA_ERRMEM) {
			/* The registry could not grow: a budget refusal, not a type bug. */
			zend_throw_exception(luaext_ce_memory_limit_error,
								 "Cannot reference a Lua value: not enough memory", 0);
			lua_pop(L, 1);
			luaext_fatal_scope_leave(sandbox, &ref_scope);

			return -1;
		}

		/* Not a refused allocation: too little C stack, or a latched breach, and each keeps its
		 * own class. */
		(void)luaext_error_throw_unless_memory(sandbox, L, status, "Cannot reference a Lua value");
		luaext_fatal_scope_leave(sandbox, &ref_scope);

		return -1;
	}

	luaext_fatal_scope_leave(sandbox, &ref_scope);

	return ref;
}

void luaext_convert_refs_shutdown(luaext_sandbox *sandbox)
{
	/* The freelist belongs to the sandbox. The refs table's owner userdata frees
	 * it too, when its finaliser runs, but a release that arrives after that (or
	 * after a script ran the finaliser by hand) grows it again, and a stripped
	 * finaliser never frees it: close is the one place that always does. */
	if (sandbox->ref_freelist != NULL) {
		pefree(sandbox->ref_freelist, 1);
		sandbox->ref_freelist = NULL;
	}

	sandbox->ref_freelist_len = 0;
	sandbox->ref_freelist_cap = 0;
}

void luaext_convert_ref_push(luaext_sandbox *sandbox, lua_State *L, int ref)
{
	if (L == NULL) {
		return;
	}

	if (sandbox == NULL || ref < LUAEXT_REF_FIRST ||
		!luaext_convert_refs_table(sandbox, L, false)) {
		lua_pushnil(L);
		return;
	}

	lua_rawgeti(L, -1, (lua_Integer)ref);
	lua_remove(L, -2);
}

void luaext_convert_ref_release(luaext_sandbox *sandbox, lua_State *L, int ref)
{
	if (sandbox == NULL || L == NULL || ref < LUAEXT_REF_FIRST) {
		return;
	}

	/*
	 * Clearing the slot before recycling it matters: the value it held must
	 * be collectable as soon as the index is returned to the free list.
	 */
	if (lua_checkstack(L, 2) && luaext_convert_refs_table(sandbox, L, false)) {
		lua_pushnil(L);
		lua_rawseti(L, -2, (lua_Integer)ref);
		lua_pop(L, 1);
	}

	(void)luaext_convert_freelist_push(sandbox, ref);
}
