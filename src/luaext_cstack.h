/*
 * luaext — how much C stack the thread or Fiber has left.
 *
 * Lua bounds its own C recursion by a count, whatever one level costs, and
 * PHP's guard (zend.max_allowed_stack_size) looks only where a PHP function is
 * called, so recursion that stays inside Lua and this extension is invisible to
 * it. This is the question both ask the engine instead: PHP keeps the end of the
 * stack it is running on in EG(stack_limit), one per Fiber, and the question is
 * whether what is left of it is the margin below or less.
 */

#ifndef LUAEXT_CSTACK_H
#define LUAEXT_CSTACK_H

#include <stdbool.h>

/*
 * Whether the C stack of the thread or Fiber this runs on is nearly used up:
 * what is left above PHP's own limit is less than LUAEXT_C_STACK_MARGIN (see
 * luaext_cstack.c for what that holds). False where PHP keeps no limit
 * (zend.max_allowed_stack_size=-1, or a platform without the check): the counts
 * alone decide there, as they always did. Reads EG(stack_limit) of the running
 * thread, so it is right on whichever Fiber the caller is on; touches no
 * Lua state, allocates nothing and never raises.
 */
bool luaext_c_stack_is_low(void);

#endif /* LUAEXT_CSTACK_H */
