--TEST--
Every entry that loads or calls runs the waiting finalisers and releases what they queued before it reads the interpreter, so a destructor can close the sandbox, throw, re-enter or suspend its fibre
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
use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The state after one long host callback filled the budget (see
// a-recovery-run-releases-what-its-finalisers-queued.phpt): at the next call the waiting
// finalisers run and the objects they queued are released, and a destructor is host code.
// It runs before the entry has pushed anything or read the interpreter, so one that closes
// the sandbox leaves the entry nothing to touch (it ends with the closed-sandbox error), one
// that throws reaches the host as thrown (validate() included), one that enters the sandbox
// makes a whole call of its own, and one that suspends its fibre leaves nothing half done.

const LIMIT = 2 * 1024 * 1024;

final class Doorstop
{
	public static ?Sandbox $sandbox = null;
	public static string $behaviour = 'quiet';
	public static int $destructed = 0;
	/** @var list<string> */
	public static array $notes = [];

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
			case 'enter':
				self::$notes[] = 'the destructor got ' . json_encode(self::$sandbox?->eval('return "inner"'));
				break;
			case 'suspend':
				self::$behaviour = 'quiet';
				self::$notes[] = 'resumed with ' . Fiber::suspend('suspended');
				break;
		}
	}
}

/** @var list<string> $marks */
$marks = [];

$build = static function (string $behaviour, bool $cache = false) use (&$marks): Sandbox {
	Doorstop::$behaviour = 'quiet';
	Doorstop::$destructed = 0;
	Doorstop::$notes = [];
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true, loadBytecode: true, dumpBytecode: true),
		limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 40.0, memoryBytes: LIMIT),
		cacheCompiledChunks: $cache,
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
		'suspend' => static function (): void {
			Fiber::suspend('inside a callback');
		},
	]);
	// What the entries under test use, made before the budget is filled.
	(void) $sandbox->eval('function f() host.mark("f ran") end kept = function() host.mark("kept ran") end');

	return $sandbox;
};

/** Fills the budget the way one long callback does and arms the destructor. */
$fill = static function (Sandbox $sandbox, string $behaviour): void {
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
};

$large = "host.mark('ran') local t = {}\n" . str_repeat("t[#t + 1] = 1\n", 1400);

echo "-- a destructor that closes the sandbox, for each entry\n";
$blob = null;
$entries = [
	'eval, cache on' => [true, static fn(Sandbox $sandbox) => $sandbox->eval($large)],
	'eval' => [false, static fn(Sandbox $sandbox) => $sandbox->eval($large)],
	'call' => [false, static fn(Sandbox $sandbox) => $sandbox->call('f')],
	'compile' => [false, static fn(Sandbox $sandbox) => $sandbox->compile($large)],
	'validate' => [false, static fn(Sandbox $sandbox) => $sandbox->validate($large)],
	'compileBinary' => [false, static function (Sandbox $sandbox) use (&$blob) {
		return $sandbox->compileBinary($blob);
	}],
	'LuaFunction' => [false, static fn(Sandbox $sandbox) => $sandbox->getGlobal('kept')],
];

foreach ($entries as $title => [$cache, $entry]) {
	$sandbox = $build('quiet', $cache);
	$blob = $sandbox->compile('return 1')->dump();
	$function = $sandbox->getGlobal('kept');
	$fill($sandbox, 'close');
	$marks = [];

	try {
		if ($title === 'LuaFunction') {
			(void) $function->call();
		} else {
			$entry($sandbox);
		}

		echo "  $title: the call went on\n";
	} catch (Throwable $thrown) {
		echo "  $title: ", $thrown::class, '; the script ran: ', json_encode($marks), "\n";
	}
}

echo "-- a destructor that throws during validate() is thrown, not reported as an invalid script\n";
$sandbox = $build('quiet');
$fill($sandbox, 'throw');

try {
	(void) $sandbox->validate($large);
	echo "  a result\n";
} catch (Throwable $thrown) {
	echo '  ', $thrown::class, ': ', $thrown->getMessage(), "\n";
}

echo '  validate() afterwards: ', json_encode($sandbox->validate($large)->valid), "\n";
$sandbox->close();

echo "-- a destructor that enters the sandbox on the same fibre\n";
$sandbox = $build('quiet');
$fill($sandbox, 'enter');
$marks = [];
(void) $sandbox->eval($large);
echo '  ', implode('; ', Doorstop::$notes), '; the call ran: ', json_encode($marks), "\n";
$sandbox->close();

echo "-- two fibres, the first suspended inside the drain, the second entering meanwhile\n";
$sandbox = $build('quiet');
$fill($sandbox, 'suspend');
$marks = [];
$first = new Fiber(static fn(): string => 'first: ' . json_encode($sandbox->eval($large . "return 'one'")));
$second = new Fiber(static function () use ($sandbox): string {
	try {
		return 'second: ' . json_encode($sandbox->eval("return 'two'"));
	} catch (MemoryLimitError) {
		return 'second: MemoryLimitError';
	}
});

echo '  ', $first->start(), "\n";
(void) $second->start();
echo '  ', $second->getReturn(), "\n";
(void) $first->resume('go');
echo '  ', $first->getReturn(), '; ', implode('; ', Doorstop::$notes), "\n";
echo '  the script ran: ', json_encode($marks), '; the stack is balanced: ', json_encode($sandbox->eval('return select("#", 1, 2)')), "\n";
$sandbox->close();

echo "-- fibre A suspended inside the drain of its entry, fibre B suspended inside a host callback\n";
foreach (array_keys($entries) as $title) {
	[$cache, $entry] = $entries[$title];

	foreach (['a host callback' => 'local seen = host.suspend() return "B"', 'a coroutine' => 'return coroutine.wrap(function() host.suspend() return "B" end)()'] as $where => $script) {
		$sandbox = $build('quiet', $cache);
		$blob = $sandbox->compile('return 1')->dump();
		$function = $sandbox->getGlobal('kept');
		$fill($sandbox, 'suspend');
		$marks = [];
		$entryA = $title === 'LuaFunction' ? static fn() => $function->call() : static fn() => $entry($sandbox);
		$fiberA = new Fiber(static function () use ($entryA): string {
			(void) $entryA();

			return 'A returned';
		});
		$fiberB = new Fiber(static fn(): string => 'B: ' . json_encode($sandbox->eval($script)));
		$line = "$title, B in $where: " . $fiberA->start();
		$line .= ', ' . $fiberB->start();

		try {
			(void) $fiberA->resume('go');
			$line .= ', A went on (' . $fiberA->getReturn() . ')';
		} catch (Throwable $thrown) {
			$line .= ', A got ' . $thrown::class . ' ' . substr($thrown->getMessage(), 0, 40);
		}

		(void) $fiberB->resume('go');
		$line .= ', ' . $fiberB->getReturn() . ', afterwards ' . json_encode($sandbox->eval('return 1 + 1'));
		echo $line, "\n";
		$sandbox->close();
	}
}
?>
--EXPECT--
-- a destructor that closes the sandbox, for each entry
  eval, cache on: DevelopGravity\LuaExt\Exception\ClosedSandboxError; the script ran: []
  eval: DevelopGravity\LuaExt\Exception\ClosedSandboxError; the script ran: []
  call: DevelopGravity\LuaExt\Exception\ClosedSandboxError; the script ran: []
  compile: DevelopGravity\LuaExt\Exception\ClosedSandboxError; the script ran: []
  validate: DevelopGravity\LuaExt\Exception\ClosedSandboxError; the script ran: []
  compileBinary: DevelopGravity\LuaExt\Exception\ClosedSandboxError; the script ran: []
  LuaFunction: DevelopGravity\LuaExt\Exception\ClosedSandboxError; the script ran: []
-- a destructor that throws during validate() is thrown, not reported as an invalid script
  LogicException: from the destructor
  validate() afterwards: true
-- a destructor that enters the sandbox on the same fibre
  the destructor got ["inner"]; the call ran: ["ran"]
-- two fibres, the first suspended inside the drain, the second entering meanwhile
  suspended
  second: ["two"]
  first: ["one"]; resumed with go
  the script ran: ["ran"]; the stack is balanced: [2]
-- fibre A suspended inside the drain of its entry, fibre B suspended inside a host callback
eval, cache on, B in a host callback: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
eval, cache on, B in a coroutine: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
eval, B in a host callback: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
eval, B in a coroutine: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
call, B in a host callback: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
call, B in a coroutine: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
compile, B in a host callback: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
compile, B in a coroutine: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
validate, B in a host callback: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
validate, B in a coroutine: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
compileBinary, B in a host callback: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
compileBinary, B in a coroutine: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
LuaFunction, B in a host callback: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
LuaFunction, B in a coroutine: suspended, inside a callback, A got DevelopGravity\LuaExt\Exception\ConfigurationError This sandbox is busy: a call into it is , B: ["B"], afterwards [2]
