--TEST--
A call's result is converted inside its timed window, so the conversion is billed
--EXTENSIONS--
luaext
--INI--
memory_limit=-1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The conversion runs inside the outermost call's timed window, while the
// watchdog is armed and the clocks are running, so the host's time spent
// converting a large result is billed to the call. The strided interrupt check
// in the converter can fire only inside that window, because the flag it polls
// is cleared when the outermost leave_lua disarms.
//
// This is an accounting assertion, not a latency one. The script's own work is
// negligible (it only returns a table it built in an earlier call), so nearly
// all of the host's wall time around call() is the conversion; when the
// conversion is billed the wall-clock the sandbox reports for the call has to
// match the host's own measurement. Wall time is compared with wall time on
// purpose: CPU starvation on a loaded runner inflates the host's wall time but
// not the billed thread-CPU, which would make a CPU-versus-wall ratio flaky. No
// absolute duration is asserted, so a slow or fast machine gives the same
// answer.
//
// Calibration (dev machine, release build): 600k two-slot tables take well over
// 50 ms to convert, while the script's own work is a few microseconds. Without
// the conversion inside the window, the billed time would be only those few
// microseconds.

$sandbox = new Sandbox(new SandboxConfig(
	limits: (new Limits())->with(memoryBytes: 512 * 1024 * 1024, cpuSeconds: 60.0, wallClockSeconds: 120.0),
));

(void) $sandbox->eval('T = {} for i = 1, 600000 do T[i] = {i} end function t() return T end', '=build');

$before = $sandbox->stats()->wallClockSeconds;
$started = hrtime(true);
$result = $sandbox->call('t');
$hostSeconds = (hrtime(true) - $started) / 1e9;
$after = $sandbox->stats()->wallClockSeconds;

var_dump(count($result[0]) === 600000);
var_dump(($after - $before) >= 0.5 * $hostSeconds);
var_dump($after - $before > 0.0);

$sandbox->close();

?>
--EXPECT--
bool(true)
bool(true)
bool(true)
