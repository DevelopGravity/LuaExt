--TEST--
The run of waiting finalisers at the start of a call releases what they queued before the call goes on, and a destructor there can throw, close the sandbox or exit
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\ClosedSandboxError;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// One long callback leaves the ledger at its limit: a script finaliser waits at the head of
// the queue, a caught host error with a very long message waits behind it (and holds most
// of the budget), and live data fills the rest. At the next call the finalisers run first;
// they hand the error and the objects behind proxies to the host's queue, where they stay
// billed. A call whose parse is refused ends before the drain at its end, so the run
// releases them itself, and what a destructor does there decides what the call does.

const LIMIT = 2 * 1024 * 1024;

final class Doorstop
{
	public static ?Sandbox $sandbox = null;
	public static string $behaviour = 'quiet';
	public static int $destructed = 0;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		self::$destructed++;

		switch (self::$behaviour) {
			case 'throw':
				throw new LogicException('from the destructor');
			case 'close':
				self::$sandbox?->close();
				break;
			case 'exit':
				exit(0);
		}
	}
}

/** @var list<string> $marks */
$marks = [];

$build = static function (string $behaviour, ?string $before = null) use (&$marks): Sandbox {
	Doorstop::$behaviour = 'quiet';
	Doorstop::$destructed = 0;
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 40.0, memoryBytes: LIMIT),
	));
	Doorstop::$sandbox = $sandbox;
	$sandbox->registerClass(Doorstop::class);
	$sandbox->registerLibrary('host', [
		'times' => static function (int $count, mixed $callback): void {
			for ($round = 0; $round < $count; $round++) {
				(void) $callback();
			}
		},
		'failBig' => static fn() => throw new RuntimeError(str_repeat('m', 1_700_000)),
		'mark' => static function (string $text) use (&$marks): void {
			$marks[] = $text;
		},
	]);

	if ($before !== null) {
		// The function is taken now: asking for it later would already run the waiting finalisers.
		$GLOBALS['kept'] = $sandbox->eval($before)[0];
	}

	try {
		(void) $sandbox->eval(<<<'LUA'
			host.times(1, function()
				pcall(host.failBig)
				do local doorstop = Doorstop.new() end
				setmetatable({}, {__gc = function() end})
				collectgarbage()
				LIVE = {}
				for i = 1, 45 do LIVE[i] = string.rep('x', 9000) end
			end)
			LUA);
	} catch (MemoryLimitError) {
	}

	Doorstop::$behaviour = $behaviour;

	return $sandbox;
};

// A script of about sixteen kilobytes: more than the few hundred bytes the ledger has left.
$large = "host.mark('ran') local t = {}\n" . str_repeat("t[#t + 1] = 1\n", 1400);

echo "-- six large calls in a row after the budget was filled\n";
$sandbox = $build('quiet');
$results = [];

for ($call = 0; $call < 6; $call++) {
	try {
		(void) $sandbox->eval($large);
		$results[] = 'ok';
	} catch (MemoryLimitError) {
		$results[] = 'MemoryLimitError';
	}
}

echo '  ', implode(' ', $results), "\n";
echo '  the destructor ran ', Doorstop::$destructed, " time(s)\n";
$sandbox->close();

echo "-- a destructor that throws: the call is not run and the host gets the exception\n";
$sandbox = $build('throw');
$marks = [];

try {
	(void) $sandbox->eval($large);
	echo "  the call ran\n";
} catch (Throwable $thrown) {
	echo '  the host got ', $thrown::class, ': ', $thrown->getMessage(), '; the script ran: ', json_encode($marks), "\n";
}

Doorstop::$behaviour = 'quiet';
$marks = [];
(void) $sandbox->eval($large);
echo '  the next call ran: ', json_encode($marks), "\n";
$sandbox->close();

echo "-- a destructor that closes the sandbox: the call ends with the closed-sandbox error\n";
$sandbox = $build('close');
$marks = [];

try {
	(void) $sandbox->eval($large);
	echo "  the call ran\n";
} catch (ClosedSandboxError $thrown) {
	echo '  ', $thrown::class, '; the script ran: ', json_encode($marks), "\n";
}

echo "-- the same for a call of an existing function\n";
$sandbox = $build('quiet', 'return function() host.mark("function ran") end');
$function = $kept;
$marks = [];
Doorstop::$behaviour = 'close';

try {
	(void) $function->call();
	echo "  the call ran\n";
} catch (ClosedSandboxError $thrown) {
	echo '  ', $thrown::class, '; the script ran: ', json_encode($marks), "\n";
}

echo "-- a destructor that calls exit(): the call is not run\n";
$sandbox = $build('exit');
register_shutdown_function(static function () use (&$marks): void {
	echo '  shutdown: the script ran ', json_encode($marks), "\n";
});
$marks = [];
(void) $sandbox->eval($large);
echo "  not reached\n";
?>
--EXPECT--
-- six large calls in a row after the budget was filled
  ok ok ok ok ok ok
  the destructor ran 1 time(s)
-- a destructor that throws: the call is not run and the host gets the exception
  the host got LogicException: from the destructor; the script ran: []
  the next call ran: ["ran"]
-- a destructor that closes the sandbox: the call ends with the closed-sandbox error
  DevelopGravity\LuaExt\Exception\ClosedSandboxError; the script ran: []
-- the same for a call of an existing function
  DevelopGravity\LuaExt\Exception\ClosedSandboxError; the script ran: []
-- a destructor that calls exit(): the call is not run
  shutdown: the script ran []
