--TEST--
A deferred destructor that throws cannot replace a pending exit at the outermost return
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

function run_child(string $script, int $deadlineSeconds = 15): array
{
	$file = tempnam(sys_get_temp_dir(), 'luaext-sweep-exit-') . '.php';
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

$prelude = <<<'PHP'
	use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Sandbox, SandboxConfig};
	use DevelopGravity\LuaExt\Exception\RuntimeError;

	final class Backend implements FileSystem
	{
		public function __construct(private string $mode) {}
		public function exists(string $path): bool { return false; }
		public function stat(string $path): ?FileStat { return null; }
		public function read(string $path): string { return ''; }
		public function write(string $path, string $contents): void
		{
			echo "backend write ", $path, "\n";
			if ($this->mode === 'exit') { exit(5); }
			if ($this->mode === 'suspend') { Fiber::suspend(); }
		}
		public function delete(string $path): void {}
		public function rename(string $from, string $to): void {}
		public function list(string $path): array { return []; }
	}

	final class Noisy extends RuntimeError
	{
		public static int $destructed = 0;
		public static bool $throws = true;
		public function __destruct()
		{
			self::$destructed++;
			echo "destructor ", self::$destructed, "\n";
			if (self::$throws) {
				throw new LogicException('thrown from the deferred destructor');
			}
		}
	}

	register_shutdown_function(static function (): void {
		// Shutdown functions run before the at-exit destructors, which then run
		// under PHP's normal rules: a throw there would be a fatal error of its own.
		Noisy::$throws = false;
		echo "shutdown: destructed=", Noisy::$destructed, "\n";
	});

	function sandbox(string $mode): Sandbox
	{
		$sandbox = new Sandbox(new SandboxConfig(
			capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
			filesystem: new Backend($mode),
		));
		$sandbox->registerLibrary('h', [
			'fail' => static function (): never { throw new Noisy('retained'); },
			'bye' => static function (): never { exit(5); },
		]);
		return $sandbox;
	}

	$retain = 'for i = 1, 3 do pcall(h.fail) end collectgarbage() collectgarbage() ';
	PHP;

// A pending exit is not replaced by a throwing deferred destructor drained at the return.
[$output, $status] = run_child($prelude . <<<'PHP'

	$GLOBALS['keep'] = $sandbox = sandbox('exit');
	try {
		(void) $sandbox->eval($retain . 'local f = io.open("/t", "w") f:write("x") return "r"');
		echo "AFTER EXIT: eval returned\n";
	} catch (Throwable $caught) {
		echo "AFTER EXIT: caught ", $caught::class, "\n";
	}
	echo "AFTER EXIT: script continued\n";
	PHP);
printf("unwind exit -> output: %s | status: %s\n", $output, $status);

// The same for an exit from a host callback in the body (it predates the flush).
[$output, $status] = run_child($prelude . <<<'PHP'

	$GLOBALS['keep'] = $sandbox = sandbox('none');
	try {
		(void) $sandbox->eval($retain . 'h.bye() return "r"');
		echo "AFTER EXIT: eval returned\n";
	} catch (Throwable $caught) {
		echo "AFTER EXIT: caught ", $caught::class, "\n";
	}
	echo "AFTER EXIT: script continued\n";
	PHP);
printf("callback exit -> output: %s | status: %s\n", $output, $status);

// The graceful form: the flush suspends and the fiber is destroyed.
[$output, $status] = run_child($prelude . <<<'PHP'

	$GLOBALS['keep'] = $sandbox = sandbox('suspend');
	$fiber = new Fiber(static function () use ($sandbox, $retain): void {
		try {
			(void) $sandbox->eval($retain . 'local f = io.open("/t", "w") f:write("x") return "r"');
			echo "FIBER KEEPS RUNNING: eval returned\n";
		} catch (Throwable $caught) {
			echo "FIBER KEEPS RUNNING: caught ", $caught::class, "\n";
		}
		echo "FIBER KEEPS RUNNING after\n";
	});
	$fiber->start();
	unset($fiber);
	echo "main done\n";
	PHP);
printf("graceful exit -> output: %s | status: %s\n", $output, $status);
?>
--EXPECT--
unwind exit -> output: backend write /t | shutdown: destructed=0 | destructor 1 | destructor 2 | destructor 3 | status: 5
callback exit -> output: shutdown: destructed=0 | destructor 1 | destructor 2 | destructor 3 | status: 5
graceful exit -> output: backend write /t | main done | shutdown: destructed=0 | destructor 1 | destructor 2 | destructor 3 | status: 0
