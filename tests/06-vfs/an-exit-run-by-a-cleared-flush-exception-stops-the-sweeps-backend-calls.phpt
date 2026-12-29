--TEST--
An exit run by a cleared flush exception's destructor stops the sweep's backend calls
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

$script = <<<'PHP'
	use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Sandbox, SandboxConfig};

	final class ExitOnRelease extends \DevelopGravity\LuaExt\Exception\RuntimeError
	{
		public function __destruct() { echo "destructor -> exit(6)\n"; exit(6); }
	}

	final class Backend implements FileSystem
	{
		public int $writes = 0;
		public function exists(string $path): bool { return false; }
		public function stat(string $path): ?FileStat { return null; }
		public function read(string $path): string { return ''; }
		public function write(string $path, string $contents): void
		{
			$this->writes++;
			echo "backend write ", $this->writes, "\n";
			throw new ExitOnRelease('flush failed');
		}
		public function delete(string $path): void {}
		public function rename(string $from, string $to): void {}
		public function list(string $path): array { return []; }
	}

	$backend = new Backend();
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
	));
	(void) $sandbox->eval('local a = io.open("/a", "w") a:write("a") local b = io.open("/b", "w") b:write("b") return 1');
	echo "AFTER EXIT: script continued, writes=", $backend->writes, "\n";
	PHP;

[$output, $status] = run_child($script);
printf("exit from the cleared exception -> output: %s | status: %s\n", $output, $status);
?>
--EXPECT--
exit from the cleared exception -> output: backend write 1 | destructor -> exit(6) | status: 6
