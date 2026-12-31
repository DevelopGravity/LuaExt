/*
 * luaext — releasing PHP references outside Lua's collector.
 *
 * See luaext_defer.h for why this exists at all. This file is only the
 * bookkeeping.
 */

#include "luaext_defer.h"

#include "luaext_alloc.h"
#include "luaext_error.h"
#include "luaext_phpcall.h"
#include "luaext_proxy.h"
#include "luaext_sandbox.h"
#include "php_luaext.h"
#include "luaext_timers.h"

#include <Zend/zend_API.h>
#include <Zend/zend_exceptions.h>

/* Slots the queue starts with, and the factor it grows by. Small on purpose:
 * the common sandbox defers nothing, and one that does usually defers a handful
 * of closures at teardown rather than a stream. */
#define LUAEXT_DEFER_INITIAL 8

/*
 * What a queued item costs the budget for as long as it waits: its slot in the
 * queue, billed past the limit because a finaliser that queues it cannot be
 * refused, and given back with the item's own charge when the item is released.
 * The queue is persistent memory the script's garbage fills, and so it is on the
 * same ledger as everything else the script causes to be held; a script that
 * makes garbage faster than the queue is drained meets its memory limit instead
 * of growing memory the budget does not see.
 */
#define LUAEXT_DEFER_SLOT_BYTES (sizeof(luaext_defer_item))

static void luaext_defer_reserve(luaext_deferred *queue)
{
	size_t capacity;

	if (queue->count < queue->capacity) {
		return;
	}

	capacity = queue->capacity == 0 ? LUAEXT_DEFER_INITIAL : queue->capacity * 2;

	/* perealloc rather than erealloc: __gc runs from lua_close() during the
	 * request-shutdown sweep, when request memory is already gone. On true
	 * exhaustion it does not return -- zend_out_of_memory() ends the process,
	 * which is the persistent allocator's contract -- so there is no failure
	 * for this function to report. */
	queue->items =
		(luaext_defer_item *)perealloc(queue->items, capacity * sizeof(*queue->items), 1);
	queue->capacity = capacity;
}

void luaext_defer_fcc(luaext_sandbox *sandbox, zend_fcall_info_cache *fcc)
{
	luaext_defer_item *item;

	luaext_defer_reserve(&sandbox->deferred);

	item = &sandbox->deferred.items[sandbox->deferred.count++];
	item->kind = LUAEXT_DEFER_FCC;
	item->charge = LUAEXT_DEFER_SLOT_BYTES;
	item->as.fcc = *fcc;
	luaext_alloc_charge_over(sandbox, LUAEXT_DEFER_SLOT_BYTES);

	/* The caller no longer owns it, and must not release it too. */
	memset(fcc, 0, sizeof(*fcc));
}

void luaext_defer_zval(luaext_sandbox *sandbox, zval *value)
{
	luaext_defer_zval_charged(sandbox, value, 0);
}

void luaext_defer_zval_charged(luaext_sandbox *sandbox, zval *value, size_t charge)
{
	luaext_defer_item *item;

	luaext_defer_reserve(&sandbox->deferred);

	item = &sandbox->deferred.items[sandbox->deferred.count++];
	item->kind = LUAEXT_DEFER_ZVAL;
	item->charge = charge + LUAEXT_DEFER_SLOT_BYTES;
	ZVAL_COPY_VALUE(&item->as.value, value);
	luaext_alloc_charge_over(sandbox, LUAEXT_DEFER_SLOT_BYTES);

	ZVAL_UNDEF(value);
}

/* Whether the engine's exit sentinel (exit() or a graceful exit) is what is pending. */
static bool luaext_defer_exit_pending(void)
{
	return EG(exception) != NULL &&
		   (zend_is_unwind_exit(EG(exception)) || zend_is_graceful_exit(EG(exception)));
}

/* Releases one item, then gives back what it was charged. Owns the item's value from here. */
static void luaext_defer_release_item(luaext_sandbox *sandbox, luaext_defer_item *item)
{
	switch (item->kind) {
	case LUAEXT_DEFER_FCC:
		if (ZEND_FCC_INITIALIZED(item->as.fcc)) {
			zend_fcc_dtor(&item->as.fcc);
		}
		break;

	case LUAEXT_DEFER_ZVAL:
		zval_ptr_dtor(&item->as.value);
		break;
	}

	/* Only now is the memory the charge stood for actually free. */
	if (item->charge != 0) {
		luaext_alloc_discharge(sandbox, item->charge);
	}
}

/*
 * Puts `remaining` items back at the FRONT of the queue, ahead of whatever a
 * destructor queued meanwhile: they are older, and the next drain should meet them
 * first. `items` stays the caller's to free; the queue copies them.
 */
static void luaext_defer_requeue_front(luaext_sandbox *sandbox, const luaext_defer_item *items,
									   size_t remaining)
{
	luaext_deferred *queue = &sandbox->deferred;
	size_t total = queue->count + remaining;

	if (remaining == 0) {
		return;
	}

	if (queue->capacity < total) {
		size_t capacity = queue->capacity == 0 ? LUAEXT_DEFER_INITIAL : queue->capacity;

		while (capacity < total) {
			capacity *= 2;
		}

		/* Persistent, for the reason given in luaext_defer_reserve(). */
		queue->items =
			(luaext_defer_item *)perealloc(queue->items, capacity * sizeof(*queue->items), 1);
		queue->capacity = capacity;
	}

	if (queue->count > 0) {
		memmove(&queue->items[remaining], queue->items, queue->count * sizeof(*queue->items));
	}

	memcpy(queue->items, items, remaining * sizeof(*queue->items));
	queue->count = total;
}

/*
 * Whether `exception` ends the call when it surfaces, that is, is not a
 * RuntimeError. Used only to order several destructor exceptions.
 */
static bool luaext_defer_exception_is_fatal(const zend_object *exception)
{
	return !instanceof_function(exception->ce, luaext_ce_runtime_error);
}

zend_object *luaext_exception_hold_aside(luaext_sandbox *sandbox, const zend_op **opline)
{
	zend_object *held = EG(exception);

	*opline = NULL;

	if (held == NULL || sandbox->in_lua <= 0 || zend_is_unwind_exit(held) ||
		zend_is_graceful_exit(held)) {
		return NULL;
	}

	*opline = EG(opline_before_exception);
	EG(exception) = NULL;

	return held;
}

void luaext_exception_put_back(luaext_sandbox *sandbox, zend_object *held, const zend_op *opline,
							   bool held_wins_ties)
{
	zend_object *thrown = EG(exception);
	const zend_op *thrown_opline = EG(opline_before_exception);

	if (held == NULL) {
		return;
	}

	if (thrown == NULL) {
		EG(exception) = held;
		EG(opline_before_exception) = opline;

		return;
	}

	/* Nothing is pending while the two meet: the engine would release one while it is. */
	EG(exception) = NULL;
	luaext_exception_meet(sandbox, &thrown, held,
						  held_wins_ties ? LUAEXT_MEET_FATAL_ABOVE_LATER_TIES
										 : LUAEXT_MEET_FATAL_ABOVE_TOP_TIES);
	EG(exception) = thrown;
	EG(opline_before_exception) = thrown == held ? opline : thrown_opline;
}

/* Longest chain looked at; a longer one counts as sharing a link, which is the safe answer. */
#define LUAEXT_EXCEPTION_CHAIN_LIMIT 65536

typedef enum {
	LUAEXT_CHAINS_APART,
	LUAEXT_CHAINS_LOWER_HOLDS_UPPER,
	LUAEXT_CHAINS_SHARE,
} luaext_exception_relation;

/*
 * How the chains of `upper` and `lower` (each exception and its previous ones) relate.
 * Chaining is attempted only when they are APART (see luaext_exception_meet). A chain
 * past the bound (one made cyclic through reflection) answers SHARE, the safe answer.
 * Reads no hook: `previous` is a private property of the engine's own base class.
 */
static luaext_exception_relation luaext_exception_chains_relate(zend_object *upper,
																zend_object *lower)
{
	HashTable seen;
	luaext_exception_relation relation = LUAEXT_CHAINS_APART;
	size_t links = 0;

	zend_hash_init(&seen, 8, NULL, NULL, 0);

	for (zend_object *current = upper; current != NULL;) {
		zval holder;
		zval *property;
		zend_object *next = NULL;

		if (++links > LUAEXT_EXCEPTION_CHAIN_LIMIT) {
			relation = LUAEXT_CHAINS_SHARE;
			break;
		}

		zend_hash_index_add_empty_element(&seen, (zend_ulong)(uintptr_t)current);

		ZVAL_UNDEF(&holder);
		property = zend_read_property_ex(zend_get_exception_base(current), current,
										 ZSTR_KNOWN(ZEND_STR_PREVIOUS), true, &holder);

		if (property != NULL && Z_TYPE_P(property) == IS_OBJECT) {
			next = Z_OBJ_P(property);
		}

		/* `next` stays valid: `current` owns the reference. */
		zval_ptr_dtor(&holder);
		current = next;
	}

	links = 0;

	for (zend_object *current = lower; relation != LUAEXT_CHAINS_SHARE && current != NULL;) {
		zval holder;
		zval *property;
		zend_object *next = NULL;

		if (++links > LUAEXT_EXCEPTION_CHAIN_LIMIT) {
			relation = LUAEXT_CHAINS_SHARE;
			break;
		}

		if (current == upper) {
			relation = LUAEXT_CHAINS_LOWER_HOLDS_UPPER;
			break;
		}

		if (zend_hash_index_exists(&seen, (zend_ulong)(uintptr_t)current)) {
			relation = LUAEXT_CHAINS_SHARE;
			break;
		}

		ZVAL_UNDEF(&holder);
		property = zend_read_property_ex(zend_get_exception_base(current), current,
										 ZSTR_KNOWN(ZEND_STR_PREVIOUS), true, &holder);

		if (property != NULL && Z_TYPE_P(property) == IS_OBJECT) {
			next = Z_OBJ_P(property);
		}

		zval_ptr_dtor(&holder);
		current = next;
	}

	zend_hash_destroy(&seen);

	return relation;
}

/*
 * Gives up the caller's one reference to `loser`, which lost a meeting. An exit
 * sentinel has no destructor and is released at once. Anything else is queued and
 * released once at a drain, where its destructor's exception or exit() is seen and
 * ranked.
 */
static void luaext_exception_give_up(luaext_sandbox *sandbox, zend_object *loser)
{
	zval holder;

	if (zend_is_unwind_exit(loser) || zend_is_graceful_exit(loser)) {
		OBJ_RELEASE(loser);

		return;
	}

	/* Every caller has a sandbox: a loser with none to queue it on would be leaked. */
	LUAEXT_ASSERT(sandbox != NULL);

	ZVAL_OBJ(&holder, loser);
	luaext_defer_zval(sandbox, &holder);
}

void luaext_exception_meet(luaext_sandbox *sandbox, zend_object **top, zend_object *later,
						   luaext_meet_policy policy)
{
	zend_object *current = *top;
	zend_object *upper;
	zend_object *lower;
	bool later_above;

	/* The caller's reference to the top stays, so this one is never the last. */
	if (later == current) {
		GC_DELREF(later);

		return;
	}

	/*
	 * An exit replaces everything: an unwind exit (exit()) before a graceful one (a
	 * destroyed Fiber), a graceful one before anything else, and the first of two of
	 * a kind stays. What loses is given up, not chained: the engine would release it
	 * while the exit is pending, and a destructor run then can replace the exit.
	 */
	if (zend_is_unwind_exit(later) && !zend_is_unwind_exit(current)) {
		*top = later;
		luaext_exception_give_up(sandbox, current);

		return;
	}

	if (zend_is_unwind_exit(current) || zend_is_unwind_exit(later)) {
		luaext_exception_give_up(sandbox, later);

		return;
	}

	if (zend_is_graceful_exit(later) && !zend_is_graceful_exit(current)) {
		*top = later;
		luaext_exception_give_up(sandbox, current);

		return;
	}

	if (zend_is_graceful_exit(current) || zend_is_graceful_exit(later)) {
		luaext_exception_give_up(sandbox, later);

		return;
	}

	/*
	 * The ranking that applies where the two meet decides which is above. While a call into
	 * Lua is open in any sandbox of the thread, whichever policy applies, a fatal exception is
	 * never placed beneath a catchable one: what leaves the callback that is running decides by
	 * its class whether the script's pcall may catch it. The question is asked only when the
	 * two differ that way.
	 */
	switch (policy) {
	case LUAEXT_MEET_FATAL_ABOVE_TOP_TIES:
		later_above =
			luaext_defer_exception_is_fatal(later) && !luaext_defer_exception_is_fatal(current);
		break;
	case LUAEXT_MEET_FATAL_ABOVE_LATER_TIES:
		later_above =
			luaext_defer_exception_is_fatal(later) || !luaext_defer_exception_is_fatal(current);
		break;
	case LUAEXT_MEET_DESTRUCTION_ORDER:
		/* Plain PHP's order, unless the earlier is fatal, the later catchable and a call is open. */
		later_above = luaext_defer_exception_is_fatal(later) ||
					  !luaext_defer_exception_is_fatal(current) ||
					  !luaext_sandbox_any_call_open(sandbox);
		break;
	case LUAEXT_MEET_TOP_STAYS:
	case LUAEXT_MEET_TOP_STAYS_UNLESS_CHAINED:
	default:
		later_above = luaext_defer_exception_is_fatal(later) &&
					  !luaext_defer_exception_is_fatal(current) &&
					  luaext_sandbox_any_call_open(sandbox);
		break;
	}

	upper = later_above ? later : current;
	lower = later_above ? current : later;

	switch (luaext_exception_chains_relate(upper, lower)) {
	case LUAEXT_CHAINS_APART:
		zend_exception_set_previous(upper, lower);
		*top = upper;

		return;

	case LUAEXT_CHAINS_LOWER_HOLDS_UPPER:
		/*
		 * Nothing is lost if `lower` is the top: `upper` is on its chain. Not while a call is
		 * open and `upper` is fatal and `lower` is not: the catchable one must not be on top,
		 * and cannot be chained beneath, so it is given up below.
		 */
		if ((policy == LUAEXT_MEET_TOP_STAYS_UNLESS_CHAINED ||
			 policy == LUAEXT_MEET_DESTRUCTION_ORDER) &&
			!(luaext_defer_exception_is_fatal(upper) && !luaext_defer_exception_is_fatal(lower) &&
			  luaext_sandbox_any_call_open(sandbox))) {
			*top = lower;
			GC_DELREF(upper);

			return;
		}
		break;

	case LUAEXT_CHAINS_SHARE:
		break;
	}

	*top = upper;
	luaext_exception_give_up(sandbox, lower);
}

void luaext_user_frame_begin(luaext_user_frame_guard *guard)
{
	zend_execute_data *frame = EG(current_execute_data);

	guard->frame = NULL;
	guard->opline = NULL;

	if (frame == NULL || frame->func == NULL || !ZEND_USER_CODE(frame->func->common.type)) {
		return;
	}

	guard->opline = frame->opline->opcode == ZEND_HANDLE_EXCEPTION ? EG(opline_before_exception)
																   : frame->opline;

	if (guard->opline == NULL) {
		return;
	}

	guard->frame = frame;
	frame->opline = guard->opline;
}

void luaext_user_frame_rearm(const luaext_user_frame_guard *guard)
{
	if (guard != NULL && guard->frame != NULL) {
		guard->frame->opline = guard->opline;
	}
}

void luaext_user_frame_end(const luaext_user_frame_guard *guard)
{
	if (guard->frame == NULL) {
		return;
	}

	if (EG(exception) != NULL) {
		guard->frame->opline = EG(exception_op);
		EG(opline_before_exception) = guard->opline;
	} else {
		guard->frame->opline = guard->opline;
	}
}

/*
 * Takes what a release left pending off the engine and lets it meet `*top` (which
 * may be NULL: it then becomes the top). Nothing is pending afterwards.
 */
static void luaext_defer_take_thrown(luaext_sandbox *sandbox, zend_object *volatile *top,
									 luaext_meet_policy policy)
{
	zend_object *thrown = EG(exception);
	zend_object *above;

	if (thrown == NULL) {
		return;
	}

	EG(exception) = NULL;

	if (*top == NULL) {
		*top = thrown;

		return;
	}

	above = *top;
	luaext_exception_meet(sandbox, &above, thrown, policy);
	*top = above;
}

/*
 * Releases what was queued on entry, one item at a time. The queue is detached
 * first, so a destructor that re-enters finds it empty and cannot release an item
 * twice; what a destructor queues meanwhile waits for the next drain. The detached
 * items belong to this frame, and a Fiber that suspends inside a destructor keeps
 * them (and their charge) until it resumes or is destroyed.
 *
 * STOP_AT_ANY_PENDING (the callback window): the caller has checked that nothing is
 * pending. The pass ends at the first release that leaves anything pending, which
 * stays pending for the caller to raise.
 *
 * STOP_AT_EXIT (the outermost drain): every item is released whatever the
 * destructors throw, unless one asks for an exit, which ends the pass and stays on
 * top. Exceptions meet through luaext_exception_meet(): the call's own exception,
 * set aside here, stays on top while no Lua runs, and a fatal one is above a
 * catchable one while Lua does (the script catches only what is on top).
 *
 * The rest of an unfinished pass goes back to the FRONT of the queue. A bailout
 * inside a destructor frees the detached array and keeps unwinding: no host code
 * runs, and the held exception is dropped, neither released nor given back.
 */
static void luaext_defer_release_queued(luaext_sandbox *sandbox, luaext_defer_stop stop,
										const luaext_user_frame_guard *guard, bool later_above)
{
	luaext_defer_item *volatile pending;
	size_t count;
	volatile size_t index = 0;
	zend_object *volatile top = NULL;
	const zend_op *held_opline = NULL;
	zend_object *call_exception = NULL;

	if (stop == LUAEXT_DEFER_STOP_AT_EXIT && luaext_defer_exit_pending()) {
		return;
	}

	pending = sandbox->deferred.items;
	count = sandbox->deferred.count;

	sandbox->deferred.items = NULL;
	sandbox->deferred.count = 0;
	sandbox->deferred.capacity = 0;

	/* As PHP does for one destructor: it runs with nothing pending. */
	if (stop == LUAEXT_DEFER_STOP_AT_EXIT && EG(exception) != NULL) {
		top = call_exception = EG(exception);
		held_opline = EG(opline_before_exception);
		EG(exception) = NULL;
	}

	zend_try
	{
		luaext_meet_policy policy = LUAEXT_MEET_TOP_STAYS;

		if (later_above) {
			policy = LUAEXT_MEET_DESTRUCTION_ORDER;
		} else if (call_exception == NULL || sandbox->in_lua > 0) {
			policy = LUAEXT_MEET_FATAL_ABOVE_TOP_TIES;
		}

		while (index < count) {
			/* Counted before the release: a release that leaves an exception pending has used its item up. */
			index++;
			luaext_user_frame_rearm(guard);
			luaext_defer_release_item(sandbox, &pending[index - 1]);

			if (stop == LUAEXT_DEFER_STOP_AT_ANY_PENDING) {
				if (EG(exception) != NULL) {
					break;
				}

				continue;
			}

			luaext_defer_take_thrown(sandbox, &top, policy);

			if (top != NULL && (zend_is_unwind_exit(top) || zend_is_graceful_exit(top))) {
				break;
			}
		}
	}
	zend_catch
	{
		pefree(pending, 1);
		/* `top` is dropped, not released and not given back: see luaext_defer.h. */

		zend_bailout();
	}
	zend_end_try();

	luaext_defer_requeue_front(sandbox, &pending[index], count - index);
	pefree(pending, 1);

	if (stop == LUAEXT_DEFER_STOP_AT_EXIT && top != NULL) {
		EG(exception) = top;

		if (top == call_exception) {
			EG(opline_before_exception) = held_opline;
		}
	}
}

/* Passes the last drain makes: a destructor that queues on every pass cannot hold it. */
#define LUAEXT_DEFER_FINAL_PASSES 8

static void luaext_defer_final_drain_ordered(luaext_sandbox *sandbox, bool later_above)
{
	zend_object *volatile top = NULL;
	const zend_op *volatile top_opline = NULL;
	const zend_object *held = NULL;
	luaext_user_frame_guard guard;
	int pass;

	if (sandbox == NULL) {
		return;
	}

	/* Before the pending exception is taken off: it knows where the frame was. */
	luaext_user_frame_begin(&guard);

	/* Whatever is pending, an exit included, is set aside so the destructors run with nothing pending. */
	if (EG(exception) != NULL) {
		top = EG(exception);
		top_opline = EG(opline_before_exception);
		EG(exception) = NULL;
	}

	held = top;

	zend_try
	{
		luaext_meet_policy policy = LUAEXT_MEET_TOP_STAYS;

		if (later_above) {
			policy = LUAEXT_MEET_DESTRUCTION_ORDER;
		} else if (held == NULL) {
			policy = LUAEXT_MEET_FATAL_ABOVE_TOP_TIES;
		}

		for (pass = 0; pass < LUAEXT_DEFER_FINAL_PASSES && sandbox->deferred.count > 0; pass++) {
			luaext_defer_release_queued(sandbox, LUAEXT_DEFER_STOP_AT_EXIT, &guard, later_above);
			luaext_defer_take_thrown(sandbox, &top, policy);
		}
	}
	zend_catch
	{
		luaext_defer_discard(sandbox);
		/* `top` is dropped, not released and not given back: see luaext_defer.h. */

		zend_bailout();
	}
	zend_end_try();

	/* What the passes did not reach is given up: bounded, and better than a hang. */
	luaext_defer_discard(sandbox);

	if (top != NULL) {
		EG(exception) = top;

		if (top == held) {
			EG(opline_before_exception) = top_opline;
		}
	}

	luaext_user_frame_end(&guard);
}

void luaext_defer_final_drain(luaext_sandbox *sandbox)
{
	luaext_defer_final_drain_ordered(sandbox, false);
}

void luaext_defer_final_drain_later_above(luaext_sandbox *sandbox)
{
	luaext_defer_final_drain_ordered(sandbox, true);
}

void luaext_defer_drain(luaext_sandbox *sandbox)
{
	if (sandbox == NULL || sandbox->deferred.count == 0) {
		return;
	}

	luaext_defer_release_queued(sandbox, LUAEXT_DEFER_STOP_AT_EXIT, NULL, false);

	/* A destructor closed the sandbox, and an exit or a destroyed Fiber cut this pass short. */
	if (sandbox->closed) {
		luaext_defer_final_drain(sandbox);
	}
}

/*
 * One pass over the queue as a host crossing, like a callback: with billHostTime
 * off the clocks are paused for the destructors' time, and whatever one of them
 * pauses or leaves paused reopens. in_host_service makes anything a destructor
 * does to the sandbox a nested entry, so no finaliser of the script runs inside it
 * and none of its entries drains again.
 */
static void luaext_defer_release_as_crossing(luaext_sandbox *sandbox, luaext_defer_stop stop)
{
	luaext_host_crossing crossing;
	luaext_host_span host_span;
	luaext_watch_reading way_out_storage;
	luaext_watch_reading way_back_storage;
	const luaext_watch_reading *way_out;
	const luaext_watch_reading *way_back;
	uint8_t pause_mask;

	/* One reading of the way out serves the pause and the start of the span; one
	 * of the way back serves the end of the span and the reopen. */
	pause_mask = sandbox->policy.limits.bill_host_time
					 ? (uint8_t)0
					 : (uint8_t)(LUAEXT_TIMER_CPU | LUAEXT_TIMER_WALL);
	way_out =
		luaext_timers_way_out(sandbox, &sandbox->php_span_depth, pause_mask, &way_out_storage);
	luaext_timers_crossing_begin_at(sandbox, pause_mask, &crossing, way_out);
	sandbox->in_host_service++;
	luaext_timers_span_begin(sandbox, &sandbox->php_span_depth, &host_span, way_out);

	luaext_defer_release_queued(sandbox, stop, NULL, false);

	sandbox->in_host_service--;
	way_back = luaext_timers_way_back(sandbox, &host_span, &way_back_storage);
	luaext_timers_span_end(sandbox, &sandbox->php_span_depth, &host_span, way_back,
						   &sandbox->php_time_wall_ns, &sandbox->php_time_cpu_ns);
	luaext_timers_crossing_end_at(sandbox, &crossing, way_back);
}

void luaext_defer_drain_in_call(luaext_sandbox *sandbox)
{
	if (sandbox == NULL || sandbox->deferred.count == 0 || EG(exception) != NULL) {
		return;
	}

	luaext_defer_release_as_crossing(sandbox, LUAEXT_DEFER_STOP_AT_ANY_PENDING);
}

void luaext_defer_drain_nested(luaext_sandbox *sandbox)
{
	if (sandbox == NULL || sandbox->deferred.count == 0 || luaext_defer_exit_pending()) {
		return;
	}

	/*
	 * A nested call that failed has its exception pending, and the callback it
	 * returned to usually catches it. Its objects are released all the same: a
	 * callback whose nested calls always fail would otherwise never release one.
	 * The exception stays on top, as it does at the outermost return, unless a
	 * destructor's is fatal and it is not: Lua still runs, so the class on top is
	 * what decides whether pcall may catch it.
	 */
	luaext_defer_release_as_crossing(sandbox, EG(exception) != NULL
												  ? LUAEXT_DEFER_STOP_AT_EXIT
												  : LUAEXT_DEFER_STOP_AT_ANY_PENDING);
}

void luaext_finalizers_run_host_only(lua_State *L, luaext_sandbox *sandbox)
{
	bool ledger_short = luaext_alloc_under_pressure(sandbox);

	if (!ledger_short && !sandbox->host_finalizers_awaiting) {
		return;
	}

	/* A flagged interrupt, a collection that must not start (a finaliser of the
	 * script is running, which lua_gc answers with -1) and a collector the script
	 * stopped are left alone, as anywhere else. A park still open keeps the note. */
	if (sandbox->co_sweeping || luaext_timers_interrupt_flagged(sandbox) ||
		!luaext_host_finalizers_allowed(L) || lua_gc(L, LUA_GCCOUNT) == -1) {
		return;
	}

	if (ledger_short && lua_gc(L, LUA_GCISRUNNING) == 1) {
		/* The note is taken first: a refusal during the collection makes it again. */
		sandbox->host_finalizers_awaiting = false;
		luaext_alloc_pressure_collected(sandbox);
		(void)lua_gc(L, LUA_GCCOLLECT);
	} else if (sandbox->host_finalizers_awaiting) {
		/* Zero when the collector is mid-cycle or too little stack is left: the note stays for the next return. */
		sandbox->host_finalizers_awaiting = luaext_gc_call_pending_host_finalizers(L) == 0;
	}
}

bool luaext_nested_drain_allowed(luaext_sandbox *sandbox, lua_State *L)
{
	/* The window's own conditions, plus in_php (a callback is the frame the call returned to)
	 * and in_host_service zero (no frame below holds paths, handles or classes that are not
	 * audited against a release here). */
	return sandbox->in_php > 0 && sandbox->in_host_service == 0 && !sandbox->fatal.set &&
		   !sandbox->co_sweeping && !luaext_timers_interrupt_flagged(sandbox) &&
		   lua_gc(L, LUA_GCCOUNT) != -1;
}

bool luaext_finalizer_is_host_only(lua_CFunction finalizer)
{
	/*
	 * By address, never by name or by metatable: under debugMutate a script can
	 * give any of these to a table of its own, or call one by hand, and each of
	 * them proves a value is its own (type, size, magic, owning sandbox, a live
	 * payload) before it follows anything in it, and settles each payload once.
	 */
	return finalizer == luaext_error_gc || finalizer == luaext_phpcall_release ||
		   finalizer == luaext_proxy_release;
}

int luaext_gc_is_host_only(lua_CFunction finalizer)
{
	return luaext_finalizer_is_host_only(finalizer) ? 1 : 0;
}

void luaext_defer_discard(luaext_sandbox *sandbox)
{
	if (sandbox == NULL) {
		return;
	}

	/* Frees the queue's storage only: the values in it are never released, since
	 * releasing one can run host code. */
	if (sandbox->deferred.items != NULL) {
		pefree(sandbox->deferred.items, 1);
		sandbox->deferred.items = NULL;
	}

	sandbox->deferred.count = 0;
	sandbox->deferred.capacity = 0;
}

/* -------------------------------------------------------------------------
 * The ledger of owned host resources
 * ---------------------------------------------------------------------- */

size_t luaext_owned_cost(size_t payload_bytes)
{
	return sizeof(luaext_owned) + payload_bytes;
}

luaext_owned *luaext_owned_add(luaext_sandbox *sandbox, void *payload,
							   luaext_owned_release_fn release, size_t charged)
{
	luaext_owned *node = (luaext_owned *)pemalloc(sizeof(*node), 1);

	node->payload = payload;
	node->release = release;
	node->charged = charged;
	node->previous = NULL;
	node->next = sandbox->owned_head;

	if (sandbox->owned_head != NULL) {
		sandbox->owned_head->previous = node;
	}

	sandbox->owned_head = node;

	return node;
}

void luaext_owned_release(luaext_sandbox *sandbox, luaext_owned *node, bool run_host_code)
{
	void *payload = node->payload;
	luaext_owned_release_fn release = node->release;
	size_t charged = node->charged;

	/* Unlinked and freed before the release runs: a destructor it triggers can
	 * close the sandbox or re-enter, and must not meet the entry again. */
	if (node->previous != NULL) {
		node->previous->next = node->next;
	} else {
		sandbox->owned_head = node->next;
	}

	if (node->next != NULL) {
		node->next->previous = node->previous;
	}

	pefree(node, 1);
	luaext_alloc_discharge(sandbox, charged);
	release(sandbox, payload, run_host_code);
}

void luaext_owned_release_all(luaext_sandbox *sandbox, bool run_host_code)
{
	while (sandbox->owned_head != NULL) {
		luaext_owned_release(sandbox, sandbox->owned_head, run_host_code);
	}
}
