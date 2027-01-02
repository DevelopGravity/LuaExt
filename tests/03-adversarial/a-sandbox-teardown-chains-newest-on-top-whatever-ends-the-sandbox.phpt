--TEST--
What a sandbox's teardown throws is chained newest on top whether it ends by close(), by its last reference, in a finally or in a generator, with or without an exception under way
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
zend.exception_ignore_args=1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Plain PHP runs the destructors of objects released together one after the other, and what each
// throws goes above what the earlier ones threw. A sandbox's teardown follows it: the output
// callback first, then the objects the script held in the order the sandbox releases them, the
// last thrown on top. While a call into Lua is open in any sandbox, a fatal exception is never
// beneath a catchable one, close() included.

final class Boom
{
	public static int $thrown = 0;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new LogicException('destructor ' . ++self::$thrown);
	}
}

final class SoftBoom
{
	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new RuntimeError('soft destructor');
	}
}

function describe(Throwable $thrown): string
{
	$chain = [];

	for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
		$chain[] = $link->getMessage();
	}

	return implode(' <- ', $chain);
}

function build(int $held, bool $callbackThrows = true, string $class = 'Boom'): Sandbox
{
	Boom::$thrown = 0;

	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStandardError) use ($callbackThrows): void {
			if ($callbackThrows) {
				throw new DomainException('output callback');
			}
		},
	));
	$sandbox->registerClass(Boom::class);
	$sandbox->registerClass(SoftBoom::class);
	(void) $sandbox->eval('held = {}' . str_repeat(" held[#held + 1] = $class.new()", $held) . ' io.write("owed")');

	return $sandbox;
}

function report(string $label, callable $case): void
{
	try {
		$case();
		echo "$label: nothing thrown\n";
	} catch (Throwable $caught) {
		echo "$label: ", describe($caught), "\n";
	}
}

report('close()', static function (): void {
	build(2)->close();
});

report('the last reference dropped', static function (): void {
	$sandbox = build(2);
	$sandbox = null;
});

report('a function returning', static function (): void {
	(static function (): int {
		$sandbox = build(2);

		return 1;
	})();
});

report('a generator', static function (): void {
	$generator = (static function (): Generator {
		$sandbox = build(2);
		yield 1;
	})();

	foreach ($generator as $ignored) {
	}

	unset($generator);
});

// In a finally block PHP has put the exception under way away: nothing is pending.
report('a finally block', static function (): void {
	try {
		throw new RuntimeException('own');
	} finally {
		$sandbox = build(2);
		$sandbox = null;
	}
});

report('an exception under way', static function (): void {
	$sandbox = build(2);

	throw new RuntimeException('own');
});

// While a call is open: a fatal exception is never beneath a catchable one, close() too.
foreach (['close()' => true, 'the last reference' => false] as $label => $explicit) {
	$outer = new Sandbox();
	$outer->registerLibrary('host', [
		'run' => static function () use ($explicit): void {
			$sandbox = build(1, false, 'SoftBoom');
			(void) $sandbox->eval('held[#held + 1] = Boom.new()');

			if ($explicit) {
				$sandbox->close();
			}
		},
	]);

	try {
		$result = $outer->eval('local ok, err = pcall(host.run) return "the script went on, pcall caught: " .. tostring(err)');
		echo "a call open, $label: ", $result[0], "\n";
	} catch (Throwable $caught) {
		echo "a call open, $label: the host got ", describe($caught), "\n";
	}
}
?>
--EXPECT--
close(): destructor 2 <- destructor 1 <- output callback
the last reference dropped: destructor 2 <- destructor 1 <- output callback
a function returning: destructor 2 <- destructor 1 <- output callback
a generator: destructor 2 <- destructor 1 <- output callback
a finally block: destructor 2 <- destructor 1 <- output callback <- own
an exception under way: destructor 2 <- destructor 1 <- output callback <- own
a call open, close(): the host got destructor 1 <- soft destructor
a call open, the last reference: the host got destructor 1 <- soft destructor
