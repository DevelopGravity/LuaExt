#ifndef LUAEXT_LUA_HOOKS_H
#define LUAEXT_LUA_HOOKS_H
#include <stdatomic.h>
#include <stdint.h>
/* The extension's sandbox struct begins with this prefix; a pointer to it
   is stored in every lua_State's extra space (set right after lua_newstate,
   inherited by coroutines via lua_newthread). */
typedef struct luaext_irq {
    atomic_uchar interrupted;
    atomic_uchar reason;
} luaext_irq;
struct lua_State;
/* Defined by the extension (src/luaext_interrupt.c). Does not return. */
extern void luaext_raise_interrupt(struct lua_State *L);
/* Non-zero when the state's current debug hook is the extension's own count
   hook. Defined by the extension (src/luaext_timers.c). 'lgc.c' asks before
   deciding whether to leave hooks enabled around a __gc finalizer: upstream
   disables them there because an arbitrary Lua hook function may allocate,
   yield or re-enter the collector, and ours -- a C function that allocates
   nothing and either returns or raises -- does none of those. */
extern int luaext_hook_is_ours(struct lua_State *L);
/* The capability whose absence explains why the named GLOBAL is nil, or NULL
   when the name is not one this sandbox withholds. Defined by the extension
   (src/luaext_openlibs.c). 'ldebug.c' asks while formatting an
   attempt-to-index/call error; NULL keeps upstream's message byte-for-byte. */
extern const char *luaext_withheld_capability(struct lua_State *L, const char *name);
/* Raise the extension's own error for an access luaext_withheld_capability()
   classified. Longjmps exactly where luaG_runerror() would two lines later;
   does not return. Defined by the extension (src/luaext_error.c). */
extern void luaext_raise_withheld(struct lua_State *L, const char *name,
                                  const char *capability);
/* The longest single Lua string this sandbox permits, or 0 for no limit.
   Defined by the extension (src/luaext_error.c). 'lstring.c' asks before
   materialising any long string -- the one choke point every string a script
   can produce passes through. Short strings (at most LUAI_MAXSHORTLEN bytes)
   are interned and never consulted, so the effective floor of the limit is
   that constant. */
extern size_t luaext_string_limit(struct lua_State *L);
/* Raise the refusal for a string of 'len' bytes. Longjmps where the
   allocation would have unwound anyway; does not return. Defined by the
   extension (src/luaext_error.c). Its error value stores the message outside
   the Lua heap and any fallback string it pushes is shorter than
   LUAI_MAXSHORTLEN, so the raise cannot re-enter the gate that called it. */
extern void luaext_raise_string_too_long(struct lua_State *L, size_t len);
/* Latches LUA_ERRMEM on the sandbox as the call's first fatal breach. Defined
   by the extension (src/luaext_error.c). 'ldo.c' calls it from luaD_throw:
   Lua raises a refused allocation itself, so this is the only place it can be
   seen. Allocates nothing, calls no Lua API and never raises. */
extern void luaext_note_memory_error(struct lua_State *L);
/* Non-zero when a fatal breach is latched on the sandbox. Defined by the
   extension (src/luaext_error.c). 'lgc.c' asks in GCTM so that a finalizer's
   error propagates instead of becoming a warning. Allocates nothing and never
   raises. */
extern int luaext_fatal_pending(struct lua_State *L);
/* Non-zero while the host is working outside a timed window, or while any host
   frame (callback, filesystem, resolver) is open. Defined by the extension
   (src/luaext_timers.c). 'lgc.c' asks before calling a __gc finalizer: the
   collector keeps running and reclaiming, but a finalizer is script code and
   must only run where the limits can stop it, in the window of the call that
   owns it. Deferred finalizers stay queued, as in an emergency collection. */
extern int luaext_finalizers_deferred(struct lua_State *L);
/* Runs the finalizers 'luaext_finalizers_deferred' made the collector leave
   queued, now, in the caller's window. Defined by lgc.c. Returns zero only
   when the collector is mid-cycle (mark or sweep) and the caller should try
   again later; non-zero when the queue was run, was empty or must be left. */
extern int luaext_gc_call_pending_finalizers(struct lua_State *L);
/* Non-zero when 'finalizer', the C function a light C value gives as '__gc', is
   one of the extension's own that runs neither script code nor host PHP: it
   hands what it holds to the host's own queue and nothing more. Defined by the
   extension (src/luaext_defer.c). Decided by the function's address alone. */
extern int luaext_gc_is_host_only(int (*finalizer)(struct lua_State *L));
/* Non-zero when finalizers of that kind may run now although
   'luaext_finalizers_deferred' made the collector leave the queue alone: the
   host is not parking the collector (an argument or result walk, or no call at
   all). Defined by the extension (src/luaext_timers.c). Counts nothing and has
   no effect of its own. */
extern int luaext_host_finalizers_allowed(struct lua_State *L);
/* Non-zero when finalizers wait in the queue of objects to be finalized.
   Defined by lgc.c. */
extern int luaext_gc_finalizers_pending(struct lua_State *L);
/* Runs, now, only the finalizers luaext_gc_is_host_only() names, from the queue
   the collector left. Defined by lgc.c. Returns zero only when the collector is
   mid-cycle or the stack is too low, and the caller should try again later. */
extern int luaext_gc_call_pending_host_finalizers(struct lua_State *L);
/* Non-zero when the C stack of the thread or Fiber the caller runs on is nearly
   used up: what is left above PHP's own limit (EG(stack_limit), kept per Fiber)
   is less than the extension's margin. Zero where PHP keeps no limit, so the
   count of nested C calls alone decides there. Defined by the extension
   (src/luaext_cstack.c). 'lstate.c' and 'ldo.c' ask wherever they compare that
   count with LUAI_MAXCCALLS. Reads the limit of the running thread, touches
   nothing of the state, allocates nothing and never raises. */
extern int luaext_c_stack_low(struct lua_State *L);
/* As above for a finaliser about to be called: a little more must be left, because
   'luaD_checkminstack' asks before the finalizer is taken off the queue and the
   'ccall' that runs it asks again a few frames further down, and the second must
   not refuse what the first allowed. Defined by the extension (src/luaext_cstack.c). */
extern int luaext_c_stack_low_for_finalizer(struct lua_State *L);
/* Non-zero when less than the extension's reserve is left: one full chain of C frames
   between two questions. 'luaE_checkcstack' asks while an overflow is being handled
   (the count is above its maximum) and ends in "error in error handling" when it is
   non-zero, because a handler runs on top of the frames of the function that raised,
   which may already have used up a chain. Defined by the extension. */
extern int luaext_c_stack_exhausted(struct lua_State *L);
/* Two independent 64-bit secrets, drawn from the platform's CSPRNG once, in the
   extension's MINIT and before any state exists, and never written again, so any
   thread reads them without a lock. 'ltable.c' xors 'before' into the address of
   a key that is an object (table, function, userdata, thread, light C function),
   mixes it, and xors 'after' onto the result before it picks the key's place in a
   table, so the order of 'next' does not follow the address. The mix is a public
   permutation: with 'before' alone, the 32 bits a script reads for a key would
   let it test guesses of the address offline; 'after' hides the permutation's
   output, so a single value says nothing and the guess has to cover both. They
   share one cache line. They are process-wide because 'mainposition' has no
   state to ask. Defined by the extension (src/luaext_secret.c). They must never
   be shown: not to a script, not in an error, not in a statistic or debug
   output. */
typedef struct luaext_address_secrets {
  uint64_t before;
  uint64_t after;
} luaext_address_secrets;
extern luaext_address_secrets luaext_address_secret;
#define LUAEXT_IRQ(L) (*(luaext_irq **)lua_getextraspace(L))
/* The hot-path load is relaxed: it only answers "is anything pending?", and
   costs nothing when nothing is. Ordering is established on the slow path
   instead -- the acquire fence below pairs with the writer's release store,
   so a reader that observes the flag also observes the reason written before
   it. Writers MUST store reason first (relaxed), then the flag with
   memory_order_release. */
#define LUAEXT_CHECK(L) \
  do { luaext_irq *luaext_q_ = LUAEXT_IRQ(L); \
       if (luaext_q_ != NULL && \
           atomic_load_explicit(&luaext_q_->interrupted, memory_order_relaxed)) { \
         atomic_thread_fence(memory_order_acquire); \
         luaext_raise_interrupt(L); } } while (0)
#endif
