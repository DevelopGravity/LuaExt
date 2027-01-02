/*
 * luaext — the process-wide secret behind where a table puts an object key.
 *
 * Lua places a key that is a table, function, userdata, thread or light C
 * function by its address, and 'next' walks the places in order, so unmixed the
 * order tells a script where the interpreter lives. The patched ltable.c mixes the
 * address with this secret first (third_party/lua-5.5.1/src/luaext_lua_hooks.h
 * declares the variable it reads).
 *
 * The two secrets (one xored in before the mix, one onto its result, so that a public mix cannot be
 * tested offline against the 32 bits a script reads) are the one thing here that must never reach a script, an error
 * message, stats() or any debug output.
 */

#ifndef LUAEXT_SECRET_H
#define LUAEXT_SECRET_H

/*
 * Draws the secrets from the platform CSPRNG, once, from MINIT and before any
 * state exists. It is never written again, so every thread reads it without a
 * lock. It is per process, not per state, because a table's hash function has
 * no state to ask. A CSPRNG that fails is met the way the string-hash seed of a
 * state is: with PHP's fallback seed generator.
 */
void luaext_address_secret_startup(void);

#endif /* LUAEXT_SECRET_H */
