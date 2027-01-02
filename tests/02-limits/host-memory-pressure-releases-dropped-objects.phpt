--TEST--
Without a sandbox budget, a loop of tiny proxies onto large PHP objects stays within memory_limit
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

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Every proxy weighs a few dozen bytes in Lua, so Lua's own collector never
// feels any pressure, while the PHP object behind it weighs 1 MiB: 2000 of them
// are 2 GiB against a 64 MiB memory_limit. PHP's memory running short has to make
// the callback window collect, and free what that released, as the loop goes.

final class Heavy
{
	public static int $live = 0;

	public static int $peakLive = 0;

	public string $payload;

	#[LuaMethod]
	public function __construct()
	{
		$this->payload = str_repeat('x', 1024 * 1024);
		self::$live++;
		self::$peakLive = max(self::$peakLive, self::$live);
	}

	public function __destruct()
	{
		self::$live--;
	}
}

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
	cpuSeconds: 60.0,
	wallClockSeconds: 90.0,
	memoryBytes: null,
)));
$sandbox->registerClass(Heavy::class);
$sandbox->registerLibrary('host', ['heavy' => static fn(): Heavy => new Heavy()]);

try {
	(void) $sandbox->eval('for i = 1, 2000 do local o = host.heavy() end');
	echo "returned\n";
} catch (Throwable $error) {
	echo (new ReflectionClass($error))->getShortName(), ': ', $error->getMessage(), "\n";
}

echo 'peak live objects under 40: ', Heavy::$peakLive < 40 ? 'yes' : 'no (' . Heavy::$peakLive . ')', "\n";
echo 'peak PHP memory under the limit minus 2 MiB: ', memory_get_peak_usage(true) < 62 * 1024 * 1024 ? 'yes' : 'no', "\n";
echo 'a later call works: ', json_encode($sandbox->eval('return 1')), "\n";
?>
--EXPECT--
returned
peak live objects under 40: yes
peak PHP memory under the limit minus 2 MiB: yes
a later call works: [1]
