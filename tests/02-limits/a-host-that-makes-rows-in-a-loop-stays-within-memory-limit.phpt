--TEST--
A loop over host rows stays within memory_limit, and a sandbox refused at memory_limit still answers its next call
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=64M
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A row is a PHP object with 100 KiB of text behind a proxy that weighs a few dozen
// bytes in Lua. Dropping rows in a loop has to free them as the loop goes (the
// host's memory running short makes the window collect), and a script that keeps
// them until PHP refuses has to leave the sandbox usable.

final class Row
{
	public static int $live = 0;

	public string $text;

	#[LuaMethod]
	public function __construct()
	{
		$this->text = str_repeat('r', 100 * 1024);
		self::$live++;
	}

	public function __destruct()
	{
		self::$live--;
	}
}

$peakLive = 0;
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
	cpuSeconds: 60.0,
	wallClockSeconds: 90.0,
	memoryBytes: 32 * 1024 * 1024,
)));
$sandbox->registerClass(Row::class);
$sandbox->registerLibrary('host', [
	'row' => static function () use (&$peakLive): Row {
		$row = new Row();
		$peakLive = max($peakLive, Row::$live);

		return $row;
	},
]);

try {
	(void) $sandbox->eval('for i = 1, 20000 do local row = host.row() end');
	echo "loop: returned\n";
} catch (Throwable $error) {
	echo 'loop: ', (new ReflectionClass($error))->getShortName(), ': ', $error->getMessage(), "\n";
}

echo 'peak live rows under 600: ', $peakLive < 600 ? 'yes' : "no ($peakLive)", "\n";
echo 'peak PHP memory under the limit minus 2 MiB: ', memory_get_peak_usage(true) < 62 * 1024 * 1024 ? 'yes' : 'no', "\n";

try {
	(void) $sandbox->eval('local keep = {} while true do keep[#keep + 1] = host.row() end');
	echo "keeper: NOT REFUSED\n";
} catch (MemoryLimitError $error) {
	echo "keeper: refused\n";
}

echo 'the next call: ', json_encode($sandbox->eval('return 1')), "\n";
echo 'and the one after: ', json_encode($sandbox->eval('return 2')), "\n";
?>
--EXPECT--
loop: returned
peak live rows under 600: yes
peak PHP memory under the limit minus 2 MiB: yes
keeper: refused
the next call: [1]
and the one after: [2]
