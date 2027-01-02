--TEST--
A sandbox destroyed while a call is open in another one keeps a fatal exception above a catchable one, so the open script cannot catch it
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A host callback of a running sandbox makes a second sandbox, throws a LogicException (which no
// script may catch) and the second sandbox is destroyed on the way out; what its teardown throws
// is a RuntimeError of the extension (which a script may catch). Plain PHP would put the later
// one on top, and the outer script's pcall would catch it and go on. While a call into Lua is
// open on the thread, a fatal exception is above a catchable one whichever came first.

final class Boom
{
	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new RuntimeError('from a destructor');
	}
}

function describe(Throwable $thrown): string
{
	$chain = [];

	for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
		$chain[] = get_class($link) . ':' . $link->getMessage();
	}

	return implode(' <- ', $chain);
}

/** An inner sandbox whose teardown throws a RuntimeError, by way of `$source`. */
function inner(string $source, Throwable $own): never
{
	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStandardError) use ($source): void {
			if ($source === 'output callback') {
				throw new RuntimeError('from the output callback');
			}
		},
	));
	$sandbox->registerClass(Boom::class);
	(void) $sandbox->eval(
		($source === 'destructor' ? 'held = Boom.new() ' : '') . 'io.write("owed")',
	);

	throw $own;
}

foreach (['destructor', 'output callback'] as $source) {
	foreach (['fatal' => new LogicException('own'), 'catchable' => new RuntimeError('own')] as $kind => $own) {
		$outer = new Sandbox();
		$outer->registerLibrary('host', [
			'fail' => static function () use ($source, $own): never {
				inner($source, $own);
			},
		]);

		try {
			$returned = $outer->eval('local ok, err = pcall(host.fail) return "the script went on, pcall caught: " .. tostring(err)');
			echo "$source, $kind: ", $returned[0], "\n";
		} catch (Throwable $caught) {
			echo "$source, $kind: the host got ", describe($caught), "\n";
		}
	}
}

// No sandbox is running: plain PHP's order, the newest on top.
foreach (['destructor', 'output callback'] as $source) {
	try {
		inner($source, new LogicException('own'));
	} catch (Throwable $caught) {
		echo "$source, no call open: ", describe($caught), "\n";
	}
}

// A call open in another Fiber counts: it stays open while the Fiber is suspended, and the
// script there could be resumed to catch what the teardown throws.
$outer = new Sandbox();
$outer->registerLibrary('host', [
	'wait' => static function (): void {
		Fiber::suspend('suspended');
	},
]);
$fiber = new Fiber(static function () use ($outer): void {
	(void) $outer->eval('host.wait()');
});
$fiber->start();

try {
	inner('destructor', new LogicException('own'));
} catch (Throwable $caught) {
	echo 'a call suspended in a Fiber: ', describe($caught), "\n";
}

$fiber->resume();

try {
	inner('destructor', new LogicException('own'));
} catch (Throwable $caught) {
	echo 'after the Fiber finished: ', describe($caught), "\n";
}
?>
--EXPECT--
destructor, fatal: the host got LogicException:own <- DevelopGravity\LuaExt\Exception\RuntimeError:from a destructor
destructor, catchable: the script went on, pcall caught: from a destructor
output callback, fatal: the host got LogicException:own <- DevelopGravity\LuaExt\Exception\RuntimeError:from the output callback
output callback, catchable: the script went on, pcall caught: from the output callback
destructor, no call open: DevelopGravity\LuaExt\Exception\RuntimeError:from a destructor <- LogicException:own
output callback, no call open: DevelopGravity\LuaExt\Exception\RuntimeError:from the output callback <- LogicException:own
a call suspended in a Fiber: LogicException:own <- DevelopGravity\LuaExt\Exception\RuntimeError:from a destructor
after the Fiber finished: DevelopGravity\LuaExt\Exception\RuntimeError:from a destructor <- LogicException:own
