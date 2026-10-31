--TEST--
A refused error's destructor that calls exit() ends the request instead of being drained
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

// A catchable host exception the memory budget cannot afford to retain is
// dropped at the raise, and its destructor runs there. The drain that follows
// used to clear whatever the release left pending -- including exit()'s unwind
// sentinel -- so the request carried on. The exit must stand, and nothing after
// the call may run.

$script = <<<'PHP'
	use DevelopGravity\LuaExt\Exception\RuntimeError;
	use DevelopGravity\LuaExt\Limits;
	use DevelopGravity\LuaExt\Sandbox;
	use DevelopGravity\LuaExt\SandboxConfig;

	final class ExitingError extends RuntimeError
	{
		public function __destruct()
		{
			echo "destructor\n";
			exit(7);
		}
	}

	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 1024 * 1024)));
	$message = str_repeat('m', 2 * 1024 * 1024);
	$sandbox->registerLibrary('h', [
		'fail' => static function () use ($message): never {
			throw new ExitingError($message);
		},
	]);

	echo "before\n";
	(void) $sandbox->eval('local ok = pcall(h.fail) return ok');
	echo "AFTER -- the exit was cancelled\n";
	PHP;

$file = tempnam(sys_get_temp_dir(), 'luaext-degrade-exit-') . '.php';
file_put_contents($file, "<?php\ndeclare(strict_types=1);\n" . $script);

$command = sprintf(
	'%s -n -d max_execution_time=30 -d extension_dir=%s -d extension=luaext %s 2>&1',
	escapeshellarg(PHP_BINARY),
	escapeshellarg(ini_get('extension_dir')),
	escapeshellarg($file),
);

exec($command, $output, $status);
unlink($file);

printf("output: %s\n", implode(' | ', $output));
printf("status: %d\n", $status);

?>
--EXPECT--
output: before | destructor
status: 7
