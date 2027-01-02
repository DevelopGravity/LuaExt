--TEST--
The argument array of a host callback stops at PHP's memory_limit instead of ending the process
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// USE_ZEND_ALLOC=0 turns memory_limit into a dead letter, so nothing here would
// be refused.
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=64M
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A script chooses how many arguments it passes, and the array of zvals the
// call builds is ZendMM memory that memoryBytes may be too generous to refuse.
// With the host nearly out of memory the array has to be refused as an error
// the host can catch, not allocated.
$received = 0;

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
	memoryBytes: 256 * 1024 * 1024,
	// Far above what the script needs, so a slow build is stopped by memory only.
	cpuSeconds: 50.0,
	wallClockSeconds: 50.0,
)));

$sandbox->registerLibrary('host', [
	'count' => static function (mixed ...$arguments) use (&$received): int {
		$received = count($arguments);

		return $received;
	},
]);

$script = <<<'LUA'
	local values = {}

	for index = 1, 900000 do
		values[index] = index
	end

	return host.count(table.unpack(values, 1, 900000))
LUA;

// Leave the host about half of the 14 MiB argument array.
$room = 64 * 1024 * 1024 - memory_get_usage(true);
$filler = str_repeat('h', max(0, $room - 7 * 1024 * 1024));

try {
	(void) $sandbox->eval($script, '=many-arguments');
	echo "NO REFUSAL\n";
} catch (MemoryLimitError $error) {
	echo get_class($error), "\n";
}

echo "host survived\n";

unset($filler);

var_dump($sandbox->eval($script, '=many-arguments'));
var_dump($received);

$sandbox->close();

?>
--EXPECT--
DevelopGravity\LuaExt\Exception\MemoryLimitError
host survived
array(1) {
  [0]=>
  int(900000)
}
int(900000)
