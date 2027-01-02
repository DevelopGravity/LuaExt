/*
 * luaext — the process-wide secret behind where a table puts an object key.
 *
 * See luaext_secret.h.
 */

#include "luaext_secret.h"

#include "php_luaext.h"

#include <ext/random/php_random.h>
#include <ext/random/php_random_csprng.h>

#include <stdint.h>

#include "luaext_lua_hooks.h"

/*
 * Read by the interpreter's ltable.c on every lookup of an object key (declared
 * in luaext_lua_hooks.h). Written by luaext_address_secret_startup() alone. One
 * cache line holds both halves, so a lookup loads them together.
 */
_Alignas(64) luaext_address_secrets luaext_address_secret = {0, 0};

void luaext_address_secret_startup(void)
{
	luaext_address_secrets secrets = {0, 0};

	if (php_random_bytes_silent(&secrets, sizeof(secrets)) == FAILURE) {
		secrets.before = ((uint64_t)php_random_generate_fallback_seed() << 32) ^
						 (uint64_t)php_random_generate_fallback_seed();
		secrets.after = ((uint64_t)php_random_generate_fallback_seed() << 32) ^
						(uint64_t)php_random_generate_fallback_seed();
	}

	luaext_address_secret = secrets;
}
