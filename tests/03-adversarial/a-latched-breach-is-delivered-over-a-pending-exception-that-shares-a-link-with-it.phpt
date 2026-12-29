--TEST--
A latched breach is delivered over a pending exception that shares a previous exception with it, whatever the destructors do
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The first fatal exception of a call is latched and delivered when the call ends. A destructor run
// while the script unwinds can leave another exception pending, built around the same cached
// exception. The engine chains what is pending beneath what is thrown, and releases the pending one
// while it is still pending when the two share that cached exception: a destructor of its class
// then ends the request with "Attempt to destruct pending exception". Here the pending one is
// taken off first and meets the breach afterwards: the breach is thrown, the other is released once.

final class Pending extends LogicException
{
	public static array $log = [];

	public function __destruct()
	{
		self::$log[] = 'destructed ' . $this->getMessage();

		if ($this->getMessage() === 'exits') {
			exit(9);
		}
	}
}

final class TooBigToKeep extends RuntimeError
{
	public static ?Throwable $cached = null;
	public static string $pendingName = 'plain';

	public function __destruct()
	{
		throw new Pending(self::$pendingName, 0, self::$cached);
	}
}

function chain(?Throwable $exception): string
{
	$names = [];

	for (; $exception !== null; $exception = $exception->getPrevious()) {
		$names[] = $exception::class . '(' . $exception->getMessage() . ')';
	}

	return implode(' <- ', $names);
}

foreach (['plain' => false, 'shared' => true] as $title => $shared) {
	Pending::$log = [];
	TooBigToKeep::$cached = $shared ? new Exception('cached') : null;
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 1024 * 1024)));
	$sandbox->registerLibrary('host', [
		'boom' => static function (): never {
			throw new DomainException('boom', 0, TooBigToKeep::$cached);
		},
		'big' => static function (): never {
			throw new TooBigToKeep(str_repeat('m', 3_000_000));
		},
	]);

	try {
		(void) $sandbox->eval(<<<'LUA'
			pcall(function()
				local guard <close> = setmetatable({}, {__close = function() host.big() end})
				host.boom()
			end)
			steps = 'the script went on'
			LUA);
		echo "$title: returned\n";
	} catch (Throwable $thrown) {
		echo "$title: ", chain($thrown), "\n";
	}

	echo '  by the end of the call: ', json_encode(Pending::$log), '; the script went on: ', json_encode($sandbox->getGlobal('steps')), "\n";
	$thrown = null;
	echo '  after the host let go: ', json_encode(Pending::$log), "\n";
	echo '  next call: ', json_encode($sandbox->eval('return 1')), "\n";
}
?>
--EXPECT--
plain: DomainException(boom) <- Pending(plain)
  by the end of the call: []; the script went on: null
  after the host let go: ["destructed plain"]
  next call: [1]
shared: DomainException(boom) <- Exception(cached)
  by the end of the call: ["destructed plain"]; the script went on: null
  after the host let go: ["destructed plain"]
  next call: [1]
