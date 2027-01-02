--TEST--
A call that ends in an error still releases the host objects its script dropped, and the host gets the error the call ended with
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// An error a host callback threw and the script kept is charged to the sandbox's
// budget until the exception object is really released. Here the script keeps a few
// hundred, drops them, collects, and then asks for more than the budget: the call
// ends in MemoryLimitError with all of them queued and still charged.
class KeptError extends RuntimeError
{
	public static int $destructed = 0;
	public static string $mode = 'quiet';

	public function __destruct()
	{
		self::$destructed++;

		if (self::$mode === 'throw') {
			throw new LogicException('destructor ' . self::$destructed);
		}
	}
}

final class Hard
{
	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new LogicException('hard');
	}
}

final class Soft
{
	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new RuntimeError('soft');
	}
}

const BUDGET = 8 << 20;

function build(): Sandbox
{
	$sandbox = new Sandbox(new SandboxConfig(
		limits: new Limits(memoryBytes: BUDGET, cpuSeconds: 20.0, wallClockSeconds: 30.0, maxStringLength: 64 << 20),
	));
	$sandbox->registerLibrary('host', [
		'fail' => static function (): never {
			throw new KeptError(str_repeat('m', 6000));
		},
	]);

	return $sandbox;
}

const SCRIPT = <<<'LUA'
	local kept = {}
	for i = 1, 300 do
		local ok, err = pcall(host.fail)
		kept[i] = err
	end
	kept = nil
	collectgarbage("collect")
	local too_much = string.rep("x", 6 * 1024 * 1024) .. string.rep("y", 6 * 1024 * 1024)
	LUA;

echo "-- a quiet destructor\n";
KeptError::$destructed = 0;
KeptError::$mode = 'quiet';
$sandbox = build();

try {
	(void) $sandbox->eval(SCRIPT);
	echo "NOT STOPPED\n";
} catch (Throwable $thrown) {
	echo get_class($thrown), ' previous=', var_export($thrown->getPrevious() !== null, true), "\n";
}

echo 'destructed ', KeptError::$destructed > 0 ? 'some' : 'NONE', ', ledger back under a megabyte: ',
	var_export($sandbox->stats()->memoryBytes < (1 << 20), true), "\n";
echo 'next call can use most of the budget: ',
	strlen($sandbox->eval('return string.rep("z", 3 * 1024 * 1024)')[0]) === 3 * 1024 * 1024 ? 'yes' : 'no', "\n";
$sandbox->close();

echo "-- a destructor that throws\n";
KeptError::$destructed = 0;
KeptError::$mode = 'throw';
$sandbox = build();
$made = 0;

try {
	(void) $sandbox->eval(SCRIPT);
	echo "NOT STOPPED\n";
} catch (Throwable $thrown) {
	$chain = [];

	for ($link = $thrown->getPrevious(); $link !== null; $link = $link->getPrevious()) {
		$chain[get_class($link)] = true;
	}

	echo get_class($thrown), ' with ', implode(',', array_keys($chain)), " beneath\n";
}

KeptError::$mode = 'quiet';
echo 'every item released at once: ', KeptError::$destructed >= 300 ? 'yes' : 'NO (' . KeptError::$destructed . ')', "\n";
echo 'ledger back under a megabyte: ', var_export($sandbox->stats()->memoryBytes < (1 << 20), true), "\n";
$sandbox->close();

echo "-- a call that succeeds, and two destructors that throw at its end\n";

foreach (['hard dropped first' => 'Hard.new() Soft.new()', 'soft dropped first' => 'Soft.new() Hard.new()'] as $order => $make) {
	$sandbox = new Sandbox();
	$sandbox->registerClass(Hard::class);
	$sandbox->registerClass(Soft::class);

	try {
		(void) $sandbox->eval($make . ' collectgarbage("collect") return 1');
		echo "$order: NOT THROWN\n";
	} catch (Throwable $thrown) {
		echo "$order: ", get_class($thrown), ' above ', $thrown->getPrevious() === null ? 'nothing' : get_class($thrown->getPrevious()), "\n";
	}

	$sandbox->close();
}

function run_child(string $script): array
{
	$file = tempnam(sys_get_temp_dir(), 'luaext-failed-') . '.php';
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

echo "-- a destructor that exits\n";
[$output, $status] = run_child(<<<'PHP'
	use DevelopGravity\LuaExt\Exception\RuntimeError;
	use DevelopGravity\LuaExt\Limits;
	use DevelopGravity\LuaExt\Sandbox;
	use DevelopGravity\LuaExt\SandboxConfig;

	final class Quitting extends RuntimeError
	{
		public static bool $shutdown = false;
		public static int $ran = 0;

		public function __destruct()
		{
			if (self::$shutdown) {
				return;
			}

			if (++self::$ran === 1) {
				echo "first destructor: exit(5)\n";
				exit(5);
			}

			echo "LATER DESTRUCTOR RAN\n";
		}
	}

	register_shutdown_function(static function (): void {
		Quitting::$shutdown = true;
		echo "shutdown functions\n";
	});

	$sandbox = new Sandbox(new SandboxConfig(
		limits: new Limits(memoryBytes: 8 << 20, cpuSeconds: 20.0, wallClockSeconds: 30.0, maxStringLength: 64 << 20),
	));
	$sandbox->registerLibrary('host', [
		'fail' => static function (): never { throw new Quitting(str_repeat('m', 6000)); },
	]);

	try {
		(void) $sandbox->eval(<<<'LUA'
			local kept = {}
			for i = 1, 300 do
				local ok, err = pcall(host.fail)
				kept[i] = err
			end
			kept = nil
			collectgarbage("collect")
			local too_much = string.rep("x", 6 * 1024 * 1024) .. string.rep("y", 6 * 1024 * 1024)
			LUA);
	} catch (Throwable $thrown) {
		echo "CODE AFTER eval() RAN: ", get_class($thrown), "\n";
	}
	echo "CODE AFTER eval() RAN\n";
	PHP);
echo $output, ' status=', var_export($status, true), "\n";

?>
--EXPECT--
-- a quiet destructor
DevelopGravity\LuaExt\Exception\MemoryLimitError previous=false
destructed some, ledger back under a megabyte: true
next call can use most of the budget: yes
-- a destructor that throws
DevelopGravity\LuaExt\Exception\MemoryLimitError with LogicException beneath
every item released at once: yes
ledger back under a megabyte: true
-- a call that succeeds, and two destructors that throw at its end
hard dropped first: LogicException above DevelopGravity\LuaExt\Exception\RuntimeError
soft dropped first: LogicException above DevelopGravity\LuaExt\Exception\RuntimeError
-- a destructor that exits
first destructor: exit(5) | shutdown functions status=5
