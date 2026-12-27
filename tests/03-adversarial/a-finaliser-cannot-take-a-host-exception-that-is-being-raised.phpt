--TEST--
A finaliser run while a host exception is turned into an error cannot take it, free it or hide the fatal that follows
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A host function throws and its exception is turned into a Lua error. Close to
// the memory limit that allocation first collects, and the finalisers of the
// garbage a script left behind run in the middle of it. They call the same
// failing host function, which takes the pending exception into error values of
// its own. The exception being raised must not be left dangling, and the
// script's later fatal must still end the call: nothing after it may run.
//
// What makes the finalisers reach the exception: gcControl, a 4 MiB limit filled
// by one host-set string to a little under 400,000 bytes below it, three fresh
// finalisable objects before each failure, and a 1 MB message so the
// finaliser's own error cannot be kept as an object.
final class BigFailure extends RuntimeError
{
	public static int $made = 0;
	public static int $destroyed = 0;

	public function __construct(string $message)
	{
		parent::__construct($message);
		self::$made++;
	}

	public function __destruct()
	{
		self::$destroyed++;
	}
}

function scenario(string $finaliser): string
{
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: new Limits(memoryBytes: 4 << 20, cpuSeconds: 10.0, maxStringLength: 4 << 20),
	));
	$log = [];
	$sandbox->registerLibrary('host', [
		'fail' => static function (): never { throw new BigFailure('original ' . str_repeat('m', 1000000)); },
		'fatal' => static function (): never { throw new LogicException('fatal ' . str_repeat('m', 1000000)); },
		'note' => static function (string $message) use (&$log): void { $log[] = $message; },
	]);
	$sandbox->setGlobal('pad', str_repeat('p', (4 << 20) - $sandbox->stats()->memoryBytes - 400000));

	try {
		(void) $sandbox->eval(<<<LUA
			local pcall, host, keep = pcall, host, {}
			local function make() return setmetatable({}, {__gc = function() $finaliser end}) end
			for i = 1, 5 do
				for j = 1, 3 do make() end
				local ok, err = pcall(host.fail)
				keep[i] = err
			end
			make()
			local ok, err = pcall(host.fatal)
			host.note("AFTER FATAL")
			LUA);
		$outcome = 'the script went on';
	} catch (Throwable $thrown) {
		$outcome = $thrown::class . ' ' . substr($thrown->getMessage(), 0, 5);
	}

	$sandbox->close();

	return $outcome . ', ran after the fatal: ' . (in_array('AFTER FATAL', $log, true) ? 'yes' : 'no');
}

foreach (['nothing' => '', 'one failing call' => 'pcall(host.fail)', 'two, then a note' => 'pcall(host.fail) pcall(host.fail) pcall(host.note, "gc")', 'one, then an error' => 'pcall(host.fail) error("gc")'] as $name => $finaliser) {
	printf("%s: %s\n", $name, scenario($finaliser));
}

gc_collect_cycles();
printf("every exception made was destroyed: %s\n", var_export(BigFailure::$made === BigFailure::$destroyed, true));

?>
--EXPECT--
nothing: LogicException fatal, ran after the fatal: no
one failing call: LogicException fatal, ran after the fatal: no
two, then a note: LogicException fatal, ran after the fatal: no
one, then an error: LogicException fatal, ran after the fatal: no
every exception made was destroyed: true
