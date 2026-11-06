--TEST--
A host error that cannot keep its exception still charges the persistent message it keeps
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Each kept error holds a persistent copy of its message: malloc memory that
// memory_get_peak_usage() and memory_limit never see. A degraded error (the
// budget refused its exception) keeps only a short prefix of the message, and
// the persistent copy is billed to memoryBytes, so stats() sees about the cost
// of the bytes the error holds. Were up to 8 KiB of message kept uncharged
// behind a ~120 byte userdata, a 4 MiB sandbox could pin hundreds of MB.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
$sandbox->registerLibrary('host', [
	'fail' => static function (): never {
		throw new RuntimeError(str_repeat('x', 1024 * 1024));
	},
]);

// Fill the budget so every later error is degraded.
(void) $sandbox->eval('kept = {} for i = 1, 10 do local ok, err = pcall(host.fail) kept[i] = err end');
$before = $sandbox->stats()->memoryBytes;

$result = $sandbox->eval(
	'for i = 11, 1010 do local ok, err = pcall(host.fail) kept[i] = err end '
	. 'return #tostring(kept[1]), #tostring(kept[1010])',
	'=degraded'
);

$perError = ($sandbox->stats()->memoryBytes - $before) / 1000;

printf("early message capped: %s\n", var_export($result[0] <= 8192 + 64, true));
printf("degraded message is short: %s\n", var_export($result[1] <= 128 + 64, true));
// The Lua heap alone is about 120 bytes per kept error; the billed persistent
// message adds at least its header and prefix on top.
printf("persistent copy billed: %s\n", var_export($perError >= 200, true));

?>
--EXPECT--
early message capped: true
degraded message is short: true
persistent copy billed: true
