/*
 * luaext — releasing PHP references outside Lua's collector.
 *
 * See luaext_defer.h for why this exists at all. This file is only the
 * bookkeeping.
 */

#include "luaext_defer.h"

#include "luaext_alloc.h"

#include <Zend/zend_API.h>

/* Slots the queue starts with, and the factor it grows by. Small on purpose:
 * the common sandbox defers nothing, and one that does usually defers a handful
 * of closures at teardown rather than a stream. */
#define LUAEXT_DEFER_INITIAL 8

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
	item->charge = 0;
	item->as.fcc = *fcc;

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
	item->charge = charge;
	ZVAL_COPY_VALUE(&item->as.value, value);

	ZVAL_UNDEF(value);
}

void luaext_defer_drain(luaext_sandbox *sandbox)
{
	luaext_defer_item *volatile pending;
	size_t count;
	size_t index;

	if (sandbox == NULL || sandbox->deferred.count == 0) {
		return;
	}

	/*
	 * Detach before releasing anything.
	 *
	 * A destructor released below may call back into this sandbox, and a
	 * re-entrant path can reach this function again. Handing it an already-empty
	 * queue is what stops it from releasing the same items a second time -- the
	 * array is still ours, but nothing in it is reachable from the sandbox any
	 * more. New items pushed by that destructor land in a fresh allocation and
	 * are drained by whichever call is still unwinding.
	 */
	pending = sandbox->deferred.items;
	count = sandbox->deferred.count;

	sandbox->deferred.items = NULL;
	sandbox->deferred.count = 0;
	sandbox->deferred.capacity = 0;

	/*
	 * A bailout inside a released destructor longjmps over this frame, which is
	 * the only owner of the detached array; free it and keep unwinding. The
	 * values not yet released are request memory, reclaimed by the engine.
	 */
	zend_try
	{
		for (index = 0; index < count; index++) {
			luaext_defer_item *item = &pending[index];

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
	}
	zend_catch
	{
		pefree(pending, 1);
		zend_bailout();
	}
	zend_end_try();

	pefree(pending, 1);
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

void luaext_defer_shutdown(luaext_sandbox *sandbox)
{
	if (sandbox == NULL) {
		return;
	}

	/*
	 * Bounded rather than while(count): a destructor released here can push more
	 * work, and one that does so unconditionally would spin forever. Anything
	 * still queued after the last pass is leaked deliberately -- at shutdown a
	 * bounded leak is preferable to a hang, and a destructor that defers on eight
	 * consecutive passes is misbehaving in a way this layer cannot fix.
	 */
	{
		int pass;

		for (pass = 0; pass < 8 && sandbox->deferred.count > 0; pass++) {
			luaext_defer_drain(sandbox);
		}
	}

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
