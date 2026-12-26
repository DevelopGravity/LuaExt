--TEST--
Output still owed after a flush a limit stopped is delivered later in pieces of at most outputChunkBytes, in order
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A flush inside a script stops when a limit is pending, leaving what it did not
// send owed and in order. The flush the host asks for (close(), getOutput()) used
// to send everything left as ONE chunk, however much that was; it now cuts the
// rest into pieces of at most outputChunkBytes, as the streaming flush does.
// The callback's second chunk outlasts the wall-clock limit, which is what stops
// the flush; billHostTime is on so the time spent in the callback counts.

$expected = str_repeat('0123456789', 2000) . "\n";

// 1. The owed rest arrives at close() in pieces no larger than the chunk size.
$closing = false;
$chunks = [];

$sandbox = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStandardError) use (&$chunks, &$closing): void {
		$chunks[] = $chunk;

		if (count($chunks) === 2 && !$closing) {
			usleep(500000);
		}
	},
	outputChunkBytes: 64,
	limits: new Limits(outputBytes: 1048576, cpuSeconds: 10.0, wallClockSeconds: 0.2, billHostTime: true),
));

try {
	(void) $sandbox->eval('print(("0123456789"):rep(2000))', '=stopped');
	echo "NOT STOPPED\n";
} catch (WallClockLimitError) {
	echo "stopped by the wall clock\n";
}

var_dump(count($chunks));

$closing = true;
$sandbox->close();

var_dump(max(array_map('strlen', $chunks)));
var_dump(implode('', $chunks) === $expected);

// 2. A callback that throws part-way through that delivery ends it there: the
// exception reaches the host from close(), the pieces before it were delivered
// in order, and the rest is dropped with the sandbox, as a throwing callback
// always drops what follows its failed chunk.
$closing = false;
$chunks = [];

$sandbox = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStandardError) use (&$chunks, &$closing): void {
		$chunks[] = $chunk;

		if (count($chunks) === 2 && !$closing) {
			usleep(500000);
		}

		if ($closing && count($chunks) === 5) {
			throw new RuntimeException('callback refused the fifth chunk');
		}
	},
	outputChunkBytes: 64,
	limits: new Limits(outputBytes: 1048576, cpuSeconds: 10.0, wallClockSeconds: 0.2, billHostTime: true),
));

try {
	(void) $sandbox->eval('print(("0123456789"):rep(2000))', '=stopped');
} catch (WallClockLimitError) {
	echo "stopped by the wall clock\n";
}

$closing = true;

try {
	$sandbox->close();
	echo "NO EXCEPTION\n";
} catch (RuntimeException $error) {
	echo $error->getMessage(), "\n";
}

var_dump(count($chunks));
var_dump(max(array_map('strlen', $chunks)));
var_dump(implode('', $chunks) === substr($expected, 0, 5 * 64));

?>
--EXPECT--
stopped by the wall clock
int(2)
int(64)
bool(true)
stopped by the wall clock
callback refused the fifth chunk
int(5)
int(64)
bool(true)
