--TEST--
A fatal exception left pending beside the failure of a callback is never dropped: the call ends with it, the script does not go on, and every exception is destructed once
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Close to the memory limit the window of a failed callback collects, and a finaliser of
// the script runs there. A host call it makes can leave an exception pending when it
// returns, because the destructor of one it dropped threw. What a script can catch may be
// dropped, as it always was; a fatal one (anything but a RuntimeError) may not: dropping it
// would let the script catch the failure of the callback and go on, and nobody would
// receive the fatal one.

final class Tally
{
	/** @var array<string, int> */
	public static array $destructed = [];
	/** Destructors throw only while the call runs, not when the host lets go of what it received. */
	public static bool $armed = false;
}

/** Counts its destructions. */
trait Counts
{
	protected function counted(): void
	{
		Tally::$destructed[static::class] = (Tally::$destructed[static::class] ?? 0) + 1;
	}
}

final class Failure extends RuntimeError
{
	use Counts;

	public function __destruct()
	{
		$this->counted();
	}
}

/** A fatal exception whose destructor throws another, a few times. */
final class Chained extends LogicException
{
	use Counts;

	public function __construct(private int $left, string $message)
	{
		parent::__construct($message);
	}

	public function __destruct()
	{
		$this->counted();

		if (Tally::$armed && $this->left > 0) {
			throw new Chained($this->left - 1, 'chained ' . ($this->left - 1));
		}
	}
}

/** A catchable exception whose destructor starts a long chain of fatal ones. */
final class SoftBomb extends RuntimeError
{
	use Counts;

	public function __destruct()
	{
		$this->counted();

		if (Tally::$armed) {
			throw new Chained(25, 'chain');
		}
	}
}

/** A catchable exception whose destructor throws one fatal one. */
final class SoftSingle extends RuntimeError
{
	use Counts;

	public function __destruct()
	{
		$this->counted();

		if (Tally::$armed) {
			throw new LogicException('thrown by a destructor');
		}
	}
}

$build = static function (): Sandbox {
	Tally::$destructed = [];
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: new Limits(memoryBytes: 4 << 20, cpuSeconds: 10.0, wallClockSeconds: 20.0, maxStringLength: 4 << 20),
	));
	$sandbox->registerLibrary('host', [
		'fail' => static function (): never {
			throw new Failure('callback failed');
		},
		'failBomb' => static function (): never {
			throw new SoftBomb('callback failed ' . str_repeat('m', 1000000));
		},
		'failSingle' => static function (): never {
			throw new SoftSingle('callback failed');
		},
		'chain' => static function (): never {
			throw new Chained(2, str_repeat('c', 1000000));
		},
		'mark' => static function (): void {
			$GLOBALS['wentOn'] = true;
		},
	]);
	$sandbox->setGlobal('pad', str_repeat('p', (4 << 20) - $sandbox->stats()->memoryBytes - 400000));

	return $sandbox;
};

$report = static function (string $title, string $script) use ($build): void {
	$GLOBALS['wentOn'] = false;
	$sandbox = $build();
	Tally::$armed = true;

	try {
		(void) $sandbox->eval($script);
		$outcome = 'the call finished';
	} catch (Throwable $thrown) {
		$chain = [];

		for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
			$chain[] = (new ReflectionClass($link))->getShortName();
		}

		$outcome = implode(' <- ', $chain);
		Tally::$armed = false;
		unset($thrown, $link);
	}

	Tally::$armed = false;
	echo "$title: $outcome\n";

	$sandbox->close();
	ksort(Tally::$destructed);
	echo '  the script went on: ', json_encode($GLOBALS['wentOn']), '; destructed ', json_encode(Tally::$destructed), "\n";
};

// 1. A finaliser leaves a fatal exception pending in the window of a callback that failed.
$report('a finaliser leaves a fatal exception pending', <<<'LUA'
	setmetatable({}, {__gc = function() pcall(host.failBomb) end})
	local ok, err = pcall(host.fail)
	host.mark()
	LUA);

// 2. The callback's own exception is catchable and too large to keep, and its destructor
//    starts the chain as it is dropped: the first fatal one ends the call.
$report('a catchable exception whose destructor starts a chain of fatal ones', <<<'LUA'
	local ok, err = pcall(host.failBomb)
	host.mark()
	LUA);

// 2b. The same inside the window: a finaliser leaves a fatal exception pending, and the callback's
//     own exception, which is catchable, is given up to the queue and released when the call ends:
//     its destructor throws a fatal one too. Both are reachable, neither is released twice.
$report('both a finaliser and the callback\'s destructor throw fatal ones', <<<'LUA'
	setmetatable({}, {__gc = function() pcall(host.failBomb) end})
	local ok, err = pcall(host.failSingle)
	host.mark()
	LUA);

// 3. Both fatal: the callback's exception, and the one the finaliser leaves pending.
$report('both fatal', <<<'LUA'
	setmetatable({}, {__gc = function() pcall(host.failBomb) end})
	local ok, err = pcall(host.chain)
	host.mark()
	LUA);
?>
--EXPECT--
a finaliser leaves a fatal exception pending: Chained
  the script went on: false; destructed {"Chained":1,"Failure":1,"SoftBomb":1}
a catchable exception whose destructor starts a chain of fatal ones: Chained
  the script went on: false; destructed {"Chained":1,"SoftBomb":1}
both a finaliser and the callback's destructor throw fatal ones: Chained <- LogicException
  the script went on: false; destructed {"Chained":1,"SoftBomb":1,"SoftSingle":1}
both fatal: Chained
  the script went on: false; destructed {"Chained":1}
