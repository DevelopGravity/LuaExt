--TEST--
After a memory refusal in a loop of callbacks that queued finalisers, dropping the data and collecting makes the sandbox usable
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The script keeps tables that have finalisers, from inside many short callbacks,
// until the 2 MiB budget refuses. What it keeps is its own: a call that is told
// to drop it and collect gets the room back, and the sandbox goes on.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
	cpuSeconds: 60.0,
	wallClockSeconds: 90.0,
	memoryBytes: 2 * 1024 * 1024,
)));
$sandbox->registerLibrary('host', [
	'calls' => static function (mixed $callback): void {
		(void) $callback();
	},
]);

try {
	(void) $sandbox->eval('data = {} local mt = {__gc = function() end}
		local f = function() for i = 1, 20 do data[#data + 1] = setmetatable({i}, mt) end end
		for i = 1, 100000 do host.calls(f) end');
	echo "loop: NOT REFUSED\n";
} catch (MemoryLimitError $error) {
	echo "loop: refused\n";
}

// The ledger still stands at the limit when this call starts, so it may be refused
// itself after it has dropped the data; the call after it must work.
try {
	(void) $sandbox->eval('data = nil collectgarbage() return 1');
} catch (MemoryLimitError $error) {
}

echo 'a later call: ', json_encode($sandbox->eval('collectgarbage() return 2')), "\n";
echo 'and another: ', json_encode($sandbox->eval('return 3')), "\n";
?>
--EXPECT--
loop: refused
a later call: [2]
and another: [3]
