--TEST--
A PHP destructor runs when a host callback returns, and what it throws, calls or exits is handled there
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ConfigurationError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// One class per behaviour. Each counts its destructor calls, so "exactly once" is a
// number and not a hope.
abstract class Counted
{
	/** @var array<string, int> */
	public static array $destructed = [];
	public static ?Sandbox $sandbox = null;
	public static string $note = '';

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		self::$destructed[static::class] = (self::$destructed[static::class] ?? 0) + 1;
		$this->behave();
	}

	abstract protected function behave(): void;
}

final class Quiet extends Counted
{
	protected function behave(): void {}
}

final class Soft extends Counted
{
	protected function behave(): void
	{
		throw new RuntimeError('soft');
	}
}

final class Hard extends Counted
{
	protected function behave(): void
	{
		throw new LogicException('hard');
	}
}

final class Nester extends Counted
{
	protected function behave(): void
	{
		self::$note = 'nested eval gave ' . json_encode(self::$sandbox->eval('return 2'));
	}
}

final class Closer extends Counted
{
	protected function behave(): void
	{
		try {
			self::$sandbox->close();
			self::$note = 'close was allowed';
		} catch (ConfigurationError $refused) {
			self::$note = 'close refused: ' . $refused->getMessage();
		}
	}
}

final class Sleeper extends Counted
{
	protected function behave(): void
	{
		usleep(40000);
	}
}

/**
 * A fresh sandbox with every class registered and three host functions: noop (the
 * point a window opens at), mark (records what the script went on to do) and made
 * (a callback that returns nothing).
 *
 * @param list<string> $marks filled by the script's host.mark calls
 */
function build(array &$marks, ?Limits $limits = null): Sandbox
{
	Counted::$destructed = [];
	Counted::$note = '';
	$sandbox = new Sandbox(new SandboxConfig(limits: $limits ?? new Limits(cpuSeconds: 20.0, wallClockSeconds: 30.0)));
	Counted::$sandbox = $sandbox;

	foreach ([Quiet::class, Soft::class, Hard::class, Nester::class, Closer::class, Sleeper::class] as $class) {
		$sandbox->registerClass($class);
	}

	$sandbox->registerLibrary('host', [
		'noop' => static fn (): bool => true,
		'mark' => static function (string $text) use (&$marks): void {
			$marks[] = $text;
		},
	]);

	return $sandbox;
}

// Objects the script drops and the collector finalises sit in the queue; the next
// host callback that returns releases them.
const DROP = 'collectgarbage("collect")';

function counts(): string
{
	ksort(Counted::$destructed);

	return json_encode(Counted::$destructed);
}

echo "-- a destructor's RuntimeError reaches a surrounding pcall\n";
$marks = [];
$sandbox = build($marks);
$result = $sandbox->eval('Soft.new() ' . DROP . ' local ok, err = pcall(host.noop) return {ok, tostring(err)}');
echo json_encode($result[0]), ' ', counts(), "\n";
$sandbox->close();

echo "-- a destructor's LogicException ends the call and eval() throws that object\n";
$marks = [];
$sandbox = build($marks);
try {
	(void) $sandbox->eval('Hard.new() ' . DROP . ' local ok = pcall(host.noop) host.mark("the script went on")');
	echo "NOT THROWN\n";
} catch (LogicException $thrown) {
	echo get_class($thrown), ': ', $thrown->getMessage(), ' marks=', json_encode($marks), ' ', counts(), "\n";
}
$sandbox->close();

echo "-- a destructor can call eval() on the same sandbox\n";
$marks = [];
$sandbox = build($marks);
$result = $sandbox->eval('Nester.new() ' . DROP . ' host.noop() host.mark("in the script") return 1');
echo Counted::$note, ' script returned ', json_encode($result), ' marks=', json_encode($marks), ' ', counts(), "\n";
$sandbox->close();

echo "-- a destructor's close() is refused as from a callback\n";
$marks = [];
$sandbox = build($marks);
$result = $sandbox->eval('Closer.new() ' . DROP . ' host.noop() return 1');
echo Counted::$note, ' script returned ', json_encode($result), ' ', counts(), "\n";
$sandbox->close();

echo "-- two queued objects, a LogicException and a RuntimeError, in both orders\n";

foreach (['Hard then Soft' => ['Hard', 'Soft'], 'Soft then Hard' => ['Soft', 'Hard']] as $order => [$first, $second]) {
	$marks = [];
	$sandbox = build($marks);

	try {
		// The one made last is finalised first, so make them second-first.
		(void) $sandbox->eval("$second.new() $first.new() " . DROP . ' pcall(host.noop) pcall(host.noop) host.mark("the script went on")');
		echo "$order: NOT THROWN\n";
	} catch (Throwable $thrown) {
		echo "$order: ", get_class($thrown), ': ', $thrown->getMessage(), ' marks=', json_encode($marks), ' ', counts(), "\n";
	}

	// What the failed call left queued is released as it returns, once, and the
	// next call has nothing to release.
	try {
		$next = $sandbox->eval('return 1');
		echo '  next call returned ', json_encode($next), ' ', counts(), "\n";
	} catch (Throwable $thrown) {
		echo '  next call threw ', get_class($thrown), ': ', $thrown->getMessage(), ' ', counts(), "\n";
	}

	$sandbox->close();
	echo '  after close ', counts(), "\n";
}

echo "-- a finaliser's host call does not release anything; the host gets the exception\n";
$marks = [];
$sandbox = build($marks);
$sandbox->registerLibrary('probe', [
	'seen' => static function (string $text) use (&$marks): void {
		$marks[] = $text;
	},
]);

try {
	(void) $sandbox->eval(
		'Soft.new() ' .
		'local keeper = setmetatable({}, {__gc = function() local ok, err = pcall(host.noop) probe.seen("finaliser: " .. tostring(ok)) end}) ' .
		'keeper = nil ' . DROP . ' probe.seen("main chunk went on") return 1',
	);
	echo "NOT THROWN\n";
} catch (RuntimeError $thrown) {
	echo get_class($thrown), ': ', $thrown->getMessage(), ' marks=', json_encode($marks), ' ', counts(), "\n";
}
$sandbox->close();

echo "-- thirty destructors of 40 ms under a 0.5 s wall limit\n";

foreach ([false, true] as $billed) {
	$marks = [];
	$sandbox = build($marks, new Limits(cpuSeconds: 20.0, wallClockSeconds: 0.5, billHostTime: $billed));
	$started = microtime(true);

	try {
		$result = $sandbox->eval('for i = 1, 30 do Sleeper.new() end ' . DROP . ' host.noop() return "returned"');
		echo 'billHostTime ', var_export($billed, true), ': ', $result[0], ' ', counts(), "\n";
	} catch (WallClockLimitError) {
		echo 'billHostTime ', var_export($billed, true), ': WallClockLimitError ', counts(), "\n";
	}

	$sandbox->close();
	echo '  took ', microtime(true) - $started > 1.0 ? 'the full 1.2 s of destructors' : 'LESS than the destructors need', "\n";
}

function run_child(string $script): array
{
	$file = tempnam(sys_get_temp_dir(), 'luaext-window-') . '.php';
	file_put_contents($file, "<?php\n" . $script);

	$process = proc_open(
		[PHP_BINARY, '-n', '-d', 'max_execution_time=30',
		 '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=luaext', $file],
		[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
		$pipes,
	);
	stream_set_blocking($pipes[1], false);

	$output = '';
	$status = null;
	$deadline = microtime(true) + 20;

	while (true) {
		$output .= stream_get_contents($pipes[1]);
		$state = proc_get_status($process);

		if (!$state['running']) {
			$status = $state['exitcode'];
			break;
		}

		if (microtime(true) > $deadline) {
			proc_terminate($process, 9);
			$status = 'HUNG';
			break;
		}

		usleep(20000);
	}

	$output .= stream_get_contents($pipes[1]);
	proc_close($process);
	unlink($file);

	return [trim(str_replace("\n", ' | ', trim($output))), $status];
}

// Three objects. The first destructor to run calls exit(3); a later one, if it ever
// runs before shutdown begins, throws, which would cancel the exit. Shutdown
// functions run before the engine's last destructor pass, so a destructor that
// finds the flag set is the ordinary end-of-request pass and stays quiet.
$exitPrelude = <<<'PHP'
	use DevelopGravity\LuaExt\LuaMethod;
	use DevelopGravity\LuaExt\Sandbox;

	final class Quits
	{
		public static int $ran = 0;
		public static bool $shutdown = false;

		#[LuaMethod]
		public function __construct() {}

		public function __destruct()
		{
			if (self::$shutdown) {
				return;
			}

			if (++self::$ran === 1) {
				echo "first destructor: exit(3)\n";
				exit(3);
			}

			echo "LATER DESTRUCTOR RAN BEFORE THE EXIT FINISHED\n";
			throw new LogicException('cancels the exit');
		}
	}

	register_shutdown_function(static function (): void {
		Quits::$shutdown = true;
		echo "shutdown functions\n";
	});

	$sandbox = new Sandbox();
	$sandbox->registerClass(Quits::class);
	$sandbox->registerLibrary('host', [
		'noop' => static fn (): bool => true,
		'mark' => static function (string $text): void { echo "mark: $text\n"; },
	]);
	PHP;

echo "-- exit() in a destructor, in the window\n";
[$output, $status] = run_child($exitPrelude . <<<'PHP'

	try {
		(void) $sandbox->eval('Quits.new() Quits.new() Quits.new() collectgarbage("collect") pcall(host.noop) host.mark("the script went on")');
	} catch (Throwable $thrown) {
		echo "code after eval() ran: ", get_class($thrown), "\n";
	}
	echo "code after eval() ran\n";
	PHP);
echo $output, ' status=', var_export($status, true), "\n";

echo "-- exit() in a destructor, at the outermost drain\n";
[$output, $status] = run_child($exitPrelude . <<<'PHP'

	try {
		(void) $sandbox->eval('Quits.new() Quits.new() Quits.new() collectgarbage("collect")');
	} catch (Throwable $thrown) {
		echo "code after eval() ran: ", get_class($thrown), "\n";
	}
	echo "code after eval() ran\n";
	PHP);
echo $output, ' status=', var_export($status, true), "\n";

echo "-- one destructor that exits, nothing after it runs\n";
[$output, $status] = run_child($exitPrelude . <<<'PHP'

	(void) $sandbox->eval('Quits.new() collectgarbage("collect") pcall(host.noop) host.mark("the script went on")');
	echo "code after eval() ran\n";
	PHP);
echo $output, ' status=', var_export($status, true), "\n";

?>
--EXPECT--
-- a destructor's RuntimeError reaches a surrounding pcall
{"1":false,"2":"soft"} {"Soft":1}
-- a destructor's LogicException ends the call and eval() throws that object
LogicException: hard marks=[] {"Hard":1}
-- a destructor can call eval() on the same sandbox
nested eval gave [2] script returned [1] marks=["in the script"] {"Nester":1}
-- a destructor's close() is refused as from a callback
close refused: Cannot close a sandbox while it is running: close() was called from inside a call into Lua, whose state is still executing script returned [1] {"Closer":1}
-- two queued objects, a LogicException and a RuntimeError, in both orders
Hard then Soft: LogicException: hard marks=[] {"Hard":1,"Soft":1}
  next call returned [1] {"Hard":1,"Soft":1}
  after close {"Hard":1,"Soft":1}
Soft then Hard: LogicException: hard marks=[] {"Hard":1,"Soft":1}
  next call returned [1] {"Hard":1,"Soft":1}
  after close {"Hard":1,"Soft":1}
-- a finaliser's host call does not release anything; the host gets the exception
DevelopGravity\LuaExt\Exception\RuntimeError: soft marks=["finaliser: true","main chunk went on"] {"Soft":1}
-- thirty destructors of 40 ms under a 0.5 s wall limit
billHostTime false: returned {"Sleeper":30}
  took the full 1.2 s of destructors
billHostTime true: WallClockLimitError {"Sleeper":30}
  took the full 1.2 s of destructors
-- exit() in a destructor, in the window
first destructor: exit(3) | shutdown functions status=3
-- exit() in a destructor, at the outermost drain
first destructor: exit(3) | shutdown functions status=3
-- one destructor that exits, nothing after it runs
first destructor: exit(3) | shutdown functions status=3
