--TEST--
An exit in the call-end flush does not flush the other dirty handles but still releases them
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

[$output, $status] = run_child(<<<'PHP'
	use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Sandbox, SandboxConfig, VfsQuota};

	final class Backend implements FileSystem
	{
		private int $writes = 0;
		public function exists(string $path): bool { return false; }
		public function stat(string $path): ?FileStat { return null; }
		public function read(string $path): string { return ''; }
		public function write(string $path, string $contents): void
		{
			echo "backend write\n";
			if (++$this->writes === 1) { exit(5); }
		}
		public function delete(string $path): void {}
		public function rename(string $from, string $to): void {}
		public function list(string $path): array { return []; }
	}

	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: new Backend(),
		vfsQuota: new VfsQuota(maxOpenHandles: 2),
	));

	register_shutdown_function(static function () use ($sandbox): void {
		// Both handles left open by the aborted sweep must be closed: a write through
		// each fails. Looking at the handles directly matters, because the sweep
		// resets the open-handle counter whether or not it released them.
		echo "shutdown: ", json_encode($sandbox->eval(
			'local first, firstMessage = pcall(f1.write, f1, "z") '
			. 'local second, secondMessage = pcall(f2.write, f2, "z") '
			. 'return tostring(first) .. ":" .. tostring(firstMessage) .. "|" .. tostring(second) .. ":" .. tostring(secondMessage)'
		)), "\n";
	});

	// Handles are swept in table order, not creation order: the assertion is on
	// the COUNT of backend writes, not on which path was flushed.
	(void) $sandbox->eval('f1 = io.open("/first", "w") f1:write("x") f2 = io.open("/second", "w") f2:write("y") return 1');
	echo "STILL RUNNING after the exit\n";
	PHP);
printf("output: %s | status: %s\n", $output, $status);
?>
--EXPECT--
output: backend write | shutdown: ["false:attempt to use a closed file|false:attempt to use a closed file"] | status: 5
