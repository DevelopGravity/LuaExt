--TEST--
An exit() and an exception thrown by two queued destructors meet in either order: the exit ends the request, and the exception is released once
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

// Two queued destructors at the outermost drain: one throws an exception built around a cached
// exception that the call's own exception also holds (so the two cannot be chained), the other
// calls exit(5). Whichever comes first, the request ends with status 5 and the exception that
// could not be chained is destructed once, never in the middle of the pass.

foreach (['throw then exit' => ['throw', 'exit'], 'exit then throw' => ['exit', 'throw']] as $title => $plan) {
	$script = <<<'PHP'
		use DevelopGravity\LuaExt\Capabilities;
		use DevelopGravity\LuaExt\LuaMethod;
		use DevelopGravity\LuaExt\Sandbox;
		use DevelopGravity\LuaExt\SandboxConfig;

		final class Wrapper extends LogicException
		{
			public function __destruct() { echo "wrapper destructed\n"; }
		}

		final class Doorstop
		{
			public static array $plan = [];
			public static ?Throwable $cached = null;
			public static int $calls = 0;
			public static bool $exited = false;

			#[LuaMethod]
			public function __construct() {}

			public function __destruct()
			{
				$action = self::$plan[self::$calls++];
				echo "destructor $action\n";

				if ($action === 'exit') {
					self::$exited = true;
					exit(5);
				}

				// What the engine's shutdown still releases after the exit must not throw into the exit.
				if (self::$exited) {
					return;
				}

				throw new Wrapper('wrapper', 0, self::$cached);
			}
		}

		Doorstop::$plan = PLAN;
		Doorstop::$cached = new Exception('cached');
		$sandbox = new Sandbox(new SandboxConfig(capabilities: new Capabilities(gcControl: true)));
		$sandbox->registerClass(Doorstop::class);
		$sandbox->registerLibrary('host', ['fail' => static function (): never {
			throw new DomainException('own', 0, Doorstop::$cached);
		}]);

		try {
			(void) $sandbox->eval('do local first = Doorstop.new() local second = Doorstop.new() end collectgarbage() host.fail()');
		} catch (Throwable $thrown) {
			echo "caught ", $thrown::class, "\n";
		}

		echo "AFTER EXIT: the script went on\n";
		PHP;

	[$output, $status] = run_child(str_replace('PLAN', var_export($plan, true), $script));
	printf("%s: %s | status: %s\n", $title, $output, $status);
}
?>
--EXPECT--
throw then exit: destructor throw | destructor exit | wrapper destructed | status: 5
exit then throw: destructor exit | destructor throw | status: 5
