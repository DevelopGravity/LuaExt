--TEST--
A flush forced by a channel change stops at a pending limit, keeps the rest owed under its own channel and loses nothing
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

// A flush the host asks for (getOutput(), takeOutput(), close()) runs to the end.
// A flush the SCRIPT causes stops at a limit instead, between pieces: the
// threshold flush after a write, and the flush a change of channel forces. The
// second callback call outlasts the wall-clock limit, so by the time the script
// writes to stderr the limit is pending. Counted in callback calls, not seconds:
// a flush that ignored the limit would make about 300 of them.
$calls = [];
$closing = false;

$sandbox = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStandardError) use (&$calls, &$closing): void {
		$calls[] = [$chunk, $isStandardError];

		if (count($calls) === 2 && !$closing) {
			usleep(500000);
		}
	},
	outputChunkBytes: 64,
	limits: new Limits(outputBytes: 1048576, cpuSeconds: 10.0, wallClockSeconds: 0.2, billHostTime: true),
));

try {
	(void) $sandbox->eval('print(("0123456789"):rep(2000)) io.stderr:write("E")', '=channels');
	echo "NOT STOPPED\n";
} catch (WallClockLimitError) {
	echo "stopped by the wall clock\n";
}

var_dump(count($calls));

// The rest is still owed under its own channel, in order, and the stderr byte
// was never written: the script did not get past the write that the limit stopped.
$closing = true;
$sandbox->close();

var_dump(in_array(true, array_column($calls, 1), true));
var_dump(max(array_map('strlen', array_column($calls, 0))));
var_dump(implode('', array_column($calls, 0)) === str_repeat('0123456789', 2000) . "\n");

?>
--EXPECT--
stopped by the wall clock
int(2)
bool(false)
int(64)
bool(true)
