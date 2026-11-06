--TEST--
Catchable host exceptions kept in error values are capped and charged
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

// A callback that throws a 256 KiB message, caught by pcall and kept by the
// script. A kept error pins its message persistently (outside memory_limit) and
// the PHP exception, so without the charge, 300 retained errors reach 100 MB of
// PHP peak under a 4 MB sandbox. Retaining is charged against memoryBytes, so
// once the budget is full the error degrades to its capped message with no
// object.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
$sandbox->registerLibrary('host', [
	'fail' => static function (): never {
		throw new RuntimeError('rejected: ' . str_repeat('x', 256 * 1024));
	},
]);

memory_reset_peak_usage();
$before = memory_get_usage();

$result = $sandbox->eval(
	'local kept = {} '
	. 'for i = 1, 300 do local ok, err = pcall(host.fail) kept[i] = err end '
	. 'return #kept, #tostring(kept[1]), #tostring(kept[300])',
	'=retain'
);

printf("kept: %d\n", $result[0]);
printf("first message capped: %s\n", var_export($result[1] <= 8192 + 64, true));
printf("last message capped: %s\n", var_export($result[2] <= 8192 + 64, true));
printf("peak growth under 32 MiB: %s\n", var_export(memory_get_peak_usage() - $before < 32 * 1024 * 1024, true));

// The first errors fit the budget and keep their object; once they are
// collected the budget comes back.
var_dump($sandbox->eval('collectgarbage() return 1')[0]);
printf("budget returned: %s\n", var_export($sandbox->stats()->memoryBytes < 1024 * 1024, true));

?>
--EXPECT--
kept: 300
first message capped: true
last message capped: true
peak growth under 32 MiB: true
int(1)
budget returned: true
