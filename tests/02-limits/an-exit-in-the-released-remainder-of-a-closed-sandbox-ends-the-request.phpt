--TEST--
An exit() in a destructor of the queue a destroyed Fiber left on a closed sandbox ends the request, and the rest of the queue is not started after it
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

function run_child(string $script, int $deadlineSeconds = 30): array
{
	$file = tempnam(sys_get_temp_dir(), 'luaext-remainder-exit-') . '.php';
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
	$deadline = microtime(true) + $deadlineSeconds;

	while (true) {
		$output .= stream_get_contents($pipes[1]);
		$state = proc_get_status($process);

		if (!$state['running']) {
			$status = $state['exitcode']; // only valid on the first poll after exit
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

// Destructor 1 closes the sandbox and suspends its Fiber, which is then destroyed: the Fiber's
// frame releases the rest of the queue. Destructor 3 calls exit(7). The exit replaces the graceful
// exit of the destroyed Fiber and ends the request; what is still queued is not started after it
// (the engine destructs it once, at shutdown), and the script after the destroy does not run.

$script = <<<'PHP'
	use DevelopGravity\LuaExt\Capabilities;
	use DevelopGravity\LuaExt\LuaMethod;
	use DevelopGravity\LuaExt\Sandbox;
	use DevelopGravity\LuaExt\SandboxConfig;

	final class Doorstop
	{
		public static ?Sandbox $sandbox = null;
		public static int $calls = 0;

		#[LuaMethod]
		public function __construct() {}

		public function __destruct()
		{
			$number = ++self::$calls;
			echo "destructor $number\n";

			if ($number === 1) {
				self::$sandbox?->close();
				Fiber::suspend('suspended');
			}

			if ($number === 3) {
				exit(7);
			}
		}
	}

	$sandbox = new Sandbox(new SandboxConfig(capabilities: new Capabilities(gcControl: true)));
	Doorstop::$sandbox = $sandbox;
	$sandbox->registerClass(Doorstop::class);
	$fiber = new Fiber(static fn() => $sandbox->eval(
		'for i = 1, 6 do local doorstop = Doorstop.new() end collectgarbage()'
	));
	$fiber->start();
	unset($fiber);
	gc_collect_cycles();
	echo "AFTER EXIT: the script went on\n";
	PHP;

[$output, $status] = run_child($script);

// Before 8.5.13, PHP goes on after a destroyed Fiber whose destructor called exit(),
// with or without a sandbox.
if (PHP_VERSION_ID < 80513) {
	$output = str_replace(' | AFTER EXIT: the script went on', '', $output);
}

printf("%s | status: %s\n", $output, $status);
?>
--EXPECT--
destructor 1 | destructor 2 | destructor 3 | destructor 4 | destructor 5 | destructor 6 | status: 7
