--TEST--
A backend write() that calls exit() during the call-end flush ends the request with that status
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

function run_child(string $script, int $deadlineSeconds = 15, string $prefix = 'luaext-sweep-exit-'): array
{
	$file = tempnam(sys_get_temp_dir(), $prefix) . '.php';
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

	final class Backend implements FileSystem
	{
		public function __construct(private bool $exits, private bool $suspends = false) {}
		public function exists(string $path): bool { return false; }
		public function stat(string $path): ?FileStat { return null; }
		public function read(string $path): string { return ''; }
		public function write(string $path, string $contents): void
		{
			echo "backend write ", $path, "\n";
			if ($this->exits) { exit(5); }
			if ($this->suspends) { Fiber::suspend(); }
		}
		public function delete(string $path): void {}
		public function rename(string $from, string $to): void {}
		public function list(string $path): array { return []; }
	}

	function sandbox(bool $exits, bool $suspends = false): Sandbox
	{
		return new Sandbox(new SandboxConfig(
			capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
			filesystem: new Backend($exits, $suspends),
		));
	}
	PHP;

// The exit in the flush ends the request: nothing after eval() runs.
[$output, $status] = run_child($prelude . <<<'PHP'

	$result = sandbox(true)->eval('local file = io.open("/t", "w") file:write("hello") return "left open"');
	echo "STILL RUNNING after the exit: ", json_encode($result), "\n";
	PHP);
printf("exit in flush -> output: %s | status: %s\n", $output, $status);

// The same, from a function call rather than eval().
[$output, $status] = run_child($prelude . <<<'PHP'

	$sandbox = sandbox(true);
	(void) $sandbox->eval('function leave() local file = io.open("/t", "w") file:write("hello") return 1 end');
	$result = $sandbox->call('leave');
	echo "STILL RUNNING after the exit: ", json_encode($result), "\n";
	PHP);
printf("exit in flush via call -> output: %s | status: %s\n", $output, $status);

// A result that cannot cross the boundary must not turn into an exception
// thrown over the pending exit.
[$output, $status] = run_child($prelude . <<<'PHP'

	$result = sandbox(true)->eval('local file = io.open("/t", "w") file:write("hello") local cycle = {} cycle[1] = cycle return cycle');
	echo "STILL RUNNING after the exit\n";
	PHP);
printf("exit in flush, unconvertible result -> output: %s | status: %s\n", $output, $status);

// The graceful form: the flush's write() suspends its fiber and the fiber is
// destroyed. The unconvertible result must not replace the pending exit, and the
// force-closed fiber must not run anything after eval().
//
// CI's valgrind leg runs this child natively, matching on the file prefix: on x86-64
// valgrind 3.26 itself crashes here, because its unwinder reads past the end of a
// fiber stack that a PHP built without --with-valgrind never registered with it.
[$output, $status] = run_child($prelude . <<<'PHP'

	$fiber = new Fiber(function (): void {
		try {
			(void) sandbox(false, true)->eval('local file = io.open("/t", "w") file:write("hello") local cycle = {} cycle[1] = cycle return cycle');
			echo "eval returned in the destroyed fiber\n";
		} catch (\Throwable $caught) {
			echo "caught in the destroyed fiber: ", get_class($caught), "\n";
		}
		echo "FIBER KEEPS RUNNING after destruction\n";
	});
	$fiber->start();
	unset($fiber);
	echo "main done\n";
	PHP, prefix: 'luaext-no-valgrind-');
printf("fiber destroyed in flush, unconvertible result -> output: %s | status: %s\n", $output, $status);

// Control: a backend that does not exit leaves the request running.
[$output, $status] = run_child($prelude . <<<'PHP'

	$result = sandbox(false)->eval('local file = io.open("/t", "w") file:write("hello") return "left open"');
	echo "no exit: ", json_encode($result), "\n";
	PHP);
printf("no exit -> output: %s | status: %s\n", $output, $status);
?>
--EXPECT--
exit in flush -> output: backend write /t | status: 5
exit in flush via call -> output: backend write /t | status: 5
exit in flush, unconvertible result -> output: backend write /t | status: 5
fiber destroyed in flush, unconvertible result -> output: backend write /t | main done | status: 0
no exit -> output: backend write /t | no exit: ["left open"] | status: 0
