--TEST--
What an exit() left queued on a closed sandbox is released while the sandbox object is still alive, so a destructor that fetches the sandbox through a WeakReference or WeakMap and stores it finds a closed, usable one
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

// The same queue as in an-exit-in-the-released-remainder-of-a-closed-sandbox-ends-the-request.phpt:
// destructor 3 calls exit(7) and destructors 4 to 6 stay queued on the closed sandbox. The sandbox
// is a global, destroyed at shutdown. The rest of the queue is released in its destructor phase,
// where the object is alive and a weak reference to it can be fetched and stored; it must not be
// released in the free phase, where the weak references are not yet cleared and the object is
// already being freed.

$script = <<<'PHP'
	use DevelopGravity\LuaExt\Capabilities;
	use DevelopGravity\LuaExt\LuaMethod;
	use DevelopGravity\LuaExt\Sandbox;
	use DevelopGravity\LuaExt\SandboxConfig;

	final class Doorstop
	{
		public static ?WeakReference $weak = null;
		public static ?WeakMap $map = null;
		public static array $stored = [];
		public static int $calls = 0;

		#[LuaMethod]
		public function __construct() {}

		public function __destruct()
		{
			$number = ++self::$calls;
			echo "destructor $number\n";

			if ($number === 1) {
				self::$weak->get()->close();
				Fiber::suspend('suspended');
			}

			if ($number === 3) {
				exit(7);
			}

			if ($number === 4) {
				self::$stored[] = self::$weak->get();
			}

			if ($number === 5) {
				foreach (self::$map as $key => $value) {
					self::$stored[] = $key;
				}
			}

			if ($number === 6) {
				foreach (self::$stored as $kept) {
					echo "stored sandbox, closed: ", var_export($kept?->isClosed(), true), "\n";
				}
			}
		}
	}

	$sandbox = new Sandbox(new SandboxConfig(capabilities: new Capabilities(gcControl: true)));
	Doorstop::$weak = WeakReference::create($sandbox);
	Doorstop::$map = new WeakMap();
	Doorstop::$map[$sandbox] = 'value';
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
destructor 1 | destructor 2 | destructor 3 | destructor 4 | destructor 5 | destructor 6 | stored sandbox, closed: true | stored sandbox, closed: true | status: 7
