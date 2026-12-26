--TEST--
A destructor the cycle collector runs in a Fiber of its own is refused by a busy sandbox, and the call then resumes
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
zend.enable_gc=1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Cyclic
{
	public ?Cyclic $self = null;

	public function __construct(public Sandbox $sandbox)
	{
		$this->self = $this;
	}

	public function __destruct()
	{
		try {
			(void) $this->sandbox->eval('return 1');
			echo "destructor: allowed\n";
		} catch (Throwable $refused) {
			echo 'destructor: ', get_class($refused), ': ', $refused->getMessage(), "\n";
		}
	}
}

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 10.0, wallClockSeconds: 20.0)));
$sandbox->registerLibrary('h', ['work' => static function () use ($sandbox): string {
	new Cyclic($sandbox);
	gc_collect_cycles();
	Fiber::suspend('collected');

	return 'resumed';
}]);

$fiber = new Fiber(static function () use ($sandbox): void {
	echo json_encode($sandbox->eval('return h.work()')), "\n";
});
echo $fiber->start(), "\n";
$fiber->resume();
echo json_encode($sandbox->eval('return 1')), "\n";
?>
--EXPECT--
destructor: DevelopGravity\LuaExt\Exception\ConfigurationError: This sandbox is busy: a call into it is still open in another Fiber
collected
["resumed"]
[1]
