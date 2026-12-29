--TEST--
A sandbox closed while an exit is pending, or whose destructor exits, still releases every object it holds, once
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

function run_child(string $script, int $deadlineSeconds = 20): array
{
	$file = tempnam(sys_get_temp_dir(), 'luaext-pending-exit-') . '.php';
	file_put_contents($file, "<?php\ndeclare(strict_types=1);\n" . $script);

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

// Plain PHP runs the remaining destructors at once after a destructor calls exit(), both while
// a function's locals are unwound and while a destroyed Fiber is: the same is expected here.
$prelude = <<<'PHP'
	use DevelopGravity\LuaExt\{LuaMethod, Sandbox, SandboxConfig};

	final class Held
	{
		public static int $destructed = 0;
		public static ?int $exitAt = null;

		#[LuaMethod]
		public function __construct() {}

		public function __destruct()
		{
			self::$destructed++;
			echo 'destructed ', self::$destructed, "\n";

			if (self::$destructed === self::$exitAt) {
				exit(4);
			}
		}
	}

	function build(): Sandbox
	{
		$sandbox = new Sandbox(new SandboxConfig());
		$sandbox->registerClass(Held::class);
		(void) $sandbox->eval('held = {Held.new(), Held.new(), Held.new()}');

		return $sandbox;
	}
	PHP;

$rows = [
	'a sandbox destroyed by the unwinding of exit()' => 'function work(): void { $sandbox = build(); exit(9); } work();',
	'a destructor that exits while the sandbox is destroyed' => 'Held::$exitAt = 1; function work(): void { $sandbox = build(); } work(); echo "after\n";',
	'a destructor that exits while a destroyed Fiber unwinds' => 'Held::$exitAt = 1; $fiber = new Fiber(static function (): void { $sandbox = build(); Fiber::suspend(); }); $fiber->start(); $fiber = null; echo "after\n";',
	'a destructor that exits during a manual close' => 'Held::$exitAt = 2; $sandbox = build(); $sandbox->close(); echo "after\n";',
];

foreach ($rows as $title => $script) {
	[$output, $status] = run_child($prelude . "\n" . $script);

	// Before 8.5.13, PHP goes on after a destroyed Fiber whose destructor called exit(),
	// with or without a sandbox.
	if (PHP_VERSION_ID < 80513 && str_contains($script, 'new Fiber')) {
		$output = str_replace(' | after', '', $output);
	}

	printf("%s: %s | status: %s\n", $title, $output, $status);
}
?>
--EXPECT--
a sandbox destroyed by the unwinding of exit(): destructed 1 | destructed 2 | destructed 3 | status: 9
a destructor that exits while the sandbox is destroyed: destructed 1 | destructed 2 | destructed 3 | status: 4
a destructor that exits while a destroyed Fiber unwinds: destructed 1 | destructed 2 | destructed 3 | status: 4
a destructor that exits during a manual close: destructed 1 | destructed 2 | destructed 3 | status: 4
