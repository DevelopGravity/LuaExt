--TEST--
A fatal error inside a destructor run at close frees the remaining payloads without destructing them
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// memory_limit does nothing when ZendMM is disabled (USE_ZEND_ALLOC=0, which
// run-tests.php -m sets), so the allocation below would not be a fatal. With
// USE_TRACKED_ALLOC=1, which run-tests.php --asan adds, PHP still counts.
if (getenv('USE_ZEND_ALLOC') === '0' && getenv('USE_TRACKED_ALLOC') !== '1') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit does not apply';
}
?>
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Doomed
{
	public static int $destructed = 0;

	#[LuaMethod]
	public static function make(): Doomed { return new Doomed(); }

	public function __destruct()
	{
		self::$destructed++;
		echo "destructor ", self::$destructed, "\n";
		// A real PHP fatal: the allocation passes memory_limit.
		ini_set('memory_limit', '64M');
		$exhaust = str_repeat('x', 256 * 1024 * 1024);
	}
}

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(debugMutate: true),
	limits: new Limits(cpuSeconds: 20.0),
));
$sandbox->registerClass(Doomed::class);

// Four proxies nothing will finalise, so close() releases them from the
// sandbox's list: the first destructor ends the request with a fatal, a real
// bailout through the close path, which must free the rest without running
// their destructors (host code after a bailout) and without releasing any twice.
(void) $sandbox->eval(<<<'LUA'
	debug.getmetatable(Doomed.make()).__gc = nil
	keep = { Doomed.make(), Doomed.make(), Doomed.make() }
	keep = nil
	collectgarbage() collectgarbage()
LUA);

register_shutdown_function(static function (): void {
	echo "shutdown: destructed=", Doomed::$destructed, "\n";
});

$sandbox->close();
echo "not reached\n";

?>
--EXPECTF--
destructor 1

Fatal error: Allowed memory size of %d bytes exhausted%s
shutdown: destructed=1
