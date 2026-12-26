--TEST--
The suite knows whether opcache is on, so a run meant to cover it cannot silently skip it
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

// CI sets LUAEXT_EXPECT_OPCACHE=1 on the legs that run the whole suite under
// opcache. If opcache then failed to load, every test would still pass and the leg
// would cover nothing.
$expected = getenv('LUAEXT_EXPECT_OPCACHE');
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
$active = is_array($status) && $status['opcache_enabled'];

echo $expected !== '1' || $active ? "as expected\n" : "opcache is off\n";
?>
--EXPECT--
as expected
