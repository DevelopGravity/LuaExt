--TEST--
A pauseTimers() in an autoloader that then throws, run by .new, does not outlive the crossing
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The first instantiation of Widget resolves its property default, which runs the
// autoloader: host code, inside .new. The autoloader pauses both clocks and then
// throws, so the pause is outstanding when the crossing unwinds. The loop after
// the pcall has to be billed again and end in a CpuLimitError; it is bounded
// (about four seconds at its fastest), so a failure ends by itself with RETURNED.
final class Widget
{
	public int $stamp = LateMarker::VALUE;

	#[LuaMethod]
	public function __construct() {}
}

$holder = new stdClass();
$holder->sandbox = null;

spl_autoload_register(static function (string $class) use ($holder): void {
	if ($class !== 'LateMarker') {
		return;
	}

	$holder->sandbox->pauseTimers();

	throw new RuntimeError('the autoloader refused');
});

$loop = 'local count = 0 while count < 1000000000 do count = count + 1 end return count';

foreach ([false, true] as $billHostTime) {
	$sandbox = new Sandbox(new SandboxConfig(
		limits: new Limits(cpuSeconds: 0.2, wallClockSeconds: 30.0, billHostTime: $billHostTime),
	));
	$sandbox->registerClass(Widget::class, luaName: 'Widget');
	$holder->sandbox = $sandbox;

	try {
		(void) $sandbox->eval('local ok = pcall(Widget.new) ' . $loop, '=probe');
		$outcome = 'RETURNED';
	} catch (CpuLimitError) {
		$outcome = 'CpuLimitError';
	} catch (WallClockLimitError) {
		$outcome = 'WallClockLimitError';
	}

	printf("billHostTime=%-5s %s\n", var_export($billHostTime, true), $outcome);

	$sandbox->close();
}

?>
--EXPECT--
billHostTime=false CpuLimitError
billHostTime=true  CpuLimitError
