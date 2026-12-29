--TEST--
A sandbox destroyed while an exception is under way chains what its teardown throws as PHP chains destructors: the newest on top, the exception under way at the bottom
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The teardown of a sandbox has three steps that run host code: the output callback gets what is
// owed, the host objects the script still held are released, and what finalisers left queued
// is released last. Plain PHP runs one destructor after another with the exception under way set
// aside, and each exception a destructor throws goes above the earlier ones. The same holds here:
// the exception under way is at the bottom of the chain and whatever the teardown threw last is
// what the caller catches.

/** An exception that counts how often it is released, by message. */
final class Counted extends LogicException
{
	/** @var array<string, int> */
	public static array $released = [];

	public function __destruct()
	{
		self::$released[$this->getMessage()] = (self::$released[$this->getMessage()] ?? 0) + 1;
	}
}

final class Boom
{
	public static int $thrown = 0;

	public static ?Throwable $previous = null;

	/** Whether every destructor gets `$previous`, not only the first. */
	public static bool $everyTime = false;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		$previous = self::$previous;

		if (!self::$everyTime) {
			self::$previous = null;
		}

		throw new Counted('destructor ' . ++self::$thrown, 0, $previous);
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

function build(int $held, ?callable $callback): Sandbox
{
	Boom::$thrown = 0;

	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: $callback === null ? OutputMode::Discard : OutputMode::Callback,
		outputCallback: $callback,
	));
	$sandbox->registerClass(Boom::class);
	(void) $sandbox->eval('held = {}' . str_repeat(' held[#held + 1] = Boom.new()', $held) . ' io.write("owed")');

	return $sandbox;
}

/** Throws `$own` with a sandbox that owes output and holds `$held` objects whose destructors throw. */
function unwinding(Throwable $own, int $held, ?callable $callback): never
{
	$sandbox = build($held, $callback);

	throw $own;
}

$throwing = static function (string $chunk, bool $isStandardError): void {
	throw new DomainException('output callback');
};

$cases = [
	'callback only' => [0, $throwing],
	'callback, one destructor' => [1, $throwing],
	'callback, two destructors' => [2, $throwing],
	'two destructors' => [2, static function (string $chunk, bool $isStandardError): void {}],
];

foreach ($cases as $name => [$held, $callback]) {
	Boom::$previous = null;

	try {
		try {
			unwinding(new RuntimeException('own'), $held, $callback);
		} catch (LogicException | DomainException $caught) {
			echo "$name: caught ", describe($caught), "\n";
		} finally {
			echo "$name: finally ran\n";
		}
	} catch (Throwable $caught) {
		echo "$name: REACHED THE OUTER HANDLER ", describe($caught), "\n";
	}
}

// What the teardown throws can hold the exception under way on its own chain (the first
// destructor does here): it is one chain, the exception under way is not chained twice, and
// nothing is released twice.
$own = new RuntimeException('own');
Boom::$previous = $own;

try {
	unwinding($own, 2, null);
} catch (Throwable $caught) {
	echo 'shared with the first destructor: ', describe($caught), "\n";
}

// Exceptions that share a previous exception cannot be chained. The one thrown last is kept with
// the shared chain, the earlier one is released once and not reported; every object is released
// exactly once, the exception under way included.
function sharing(string $label, bool $everyTime, bool $deep): void
{
	Counted::$released = [];
	Boom::$everyTime = $everyTime;

	$link = new Counted('shared link');
	$own = new Counted('own', 0, $deep ? $link : null);
	Boom::$previous = $deep ? $link : $own;

	try {
		unwinding($own, 2, null);
	} catch (Throwable $caught) {
		echo $label, ': caught ', describe($caught), "\n";
	}

	unset($caught, $own, $link);
	Boom::$previous = null;
	Boom::$everyTime = false;
	ksort(Counted::$released);
	echo $label, ': released ', json_encode(Counted::$released), "\n";
}

sharing('both destructors carry the exception under way', true, false);
sharing('both destructors share a deeper link with it', true, true);
sharing('only the first shares a deeper link with it', false, true);

// A callback exception that holds the one under way, a destructor above it.
$own = new RuntimeException('own');
Boom::$previous = null;

try {
	unwinding($own, 1, static function (string $chunk, bool $isStandardError) use ($own): void {
		throw new DomainException('output callback', 0, $own);
	});
} catch (Throwable $caught) {
	echo 'the callback chained the exception under way: ', describe($caught), "\n";
}

// Children, for the exits that end the request.
function child(string $body): string
{
	$script = tempnam(sys_get_temp_dir(), 'luaext-chain-') . '.php';
	file_put_contents($script, '<?php declare(strict_types=1);
use DevelopGravity\LuaExt\{LuaMethod, OutputMode, Sandbox, SandboxConfig};
final class Quits {
	#[LuaMethod] public function __construct() {}
	public function __destruct() { echo "destructor\n"; exit(7); }
}
function build(callable $callback): Sandbox {
	$sandbox = new Sandbox(new SandboxConfig(outputMode: OutputMode::Callback, outputCallback: $callback));
	$sandbox->registerClass(Quits::class);
	(void) $sandbox->eval(\'held = Quits.new() io.write("owed")\');
	return $sandbox;
}
' . $body);

	$process = proc_open(
		[PHP_BINARY, '-n', '-d', 'max_execution_time=30',
		 '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=luaext',
		 '-d', 'display_startup_errors=0', $script],
		[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
		$pipes,
	);
	stream_set_blocking($pipes[1], false);

	$output = '';
	$deadline = microtime(true) + 20;

	while (true) {
		$output .= stream_get_contents($pipes[1]);
		$status = proc_get_status($process);

		if (!$status['running']) {
			$exitCode = $status['exitcode'];
			break;
		}

		if (microtime(true) > $deadline) {
			proc_terminate($process, 9);
			$output .= "HUNG\n";
			$exitCode = -1;
			break;
		}

		usleep(20000);
	}

	$output .= stream_get_contents($pipes[1]);
	proc_close($process);
	unlink($script);

	return str_replace("\n", ' | ', trim($output)) . ' [status ' . ($exitCode === -1 ? 'killed' : $exitCode) . ']';
}

// A destructor that exits ends the request with its status, whatever was under way; the
// exception under way is not caught.
echo 'a destructor exits: ', child('
function f(): void { $sandbox = build(static function (string $chunk, bool $e): void { echo "callback\n"; }); throw new LogicException("own"); }
try { f(); } catch (Throwable $caught) { echo "CAUGHT\n"; } finally { echo "FINALLY\n"; }
echo "AFTER\n";
'), "\n";

// The output callback throws, then a destructor exits: the exit wins over both.
echo 'the callback throws, a destructor exits: ', child('
function f(): void {
	$sandbox = build(static function (string $chunk, bool $e): void { echo "callback\n"; throw new DomainException("callback"); });
	throw new LogicException("own");
}
try { f(); } catch (Throwable $caught) { echo "CAUGHT\n"; } finally { echo "FINALLY\n"; }
echo "AFTER\n";
'), "\n";
?>
--EXPECT--
callback only: caught output callback <- own
callback only: finally ran
callback, one destructor: caught destructor 1 <- output callback <- own
callback, one destructor: finally ran
callback, two destructors: caught destructor 2 <- destructor 1 <- output callback <- own
callback, two destructors: finally ran
two destructors: caught destructor 2 <- destructor 1 <- own
two destructors: finally ran
shared with the first destructor: destructor 2 <- destructor 1 <- own
both destructors carry the exception under way: caught destructor 2 <- own
both destructors carry the exception under way: released {"destructor 1":1,"destructor 2":1,"own":1,"shared link":1}
both destructors share a deeper link with it: caught destructor 2 <- shared link
both destructors share a deeper link with it: released {"destructor 1":1,"destructor 2":1,"own":1,"shared link":1}
only the first shares a deeper link with it: caught destructor 2 <- destructor 1 <- shared link
only the first shares a deeper link with it: released {"destructor 1":1,"destructor 2":1,"own":1,"shared link":1}
the callback chained the exception under way: destructor 1 <- output callback <- own
a destructor exits: callback | destructor [status 7]
the callback throws, a destructor exits: callback | destructor [status 7]
