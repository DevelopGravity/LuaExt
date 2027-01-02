--TEST--
The call-end flush keeps its first fatal exception through a backend that re-enters the sandbox, tries to close it, suspends its Fiber, destroys it or exits, and a dropped refusal that exits stops the flush
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Sandbox, SandboxConfig};

function run_child(string $script, int $deadlineSeconds = 15): array
{
	$file = tempnam(sys_get_temp_dir(), 'luaext-kept-flush-') . '.php';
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

final class Kept extends LogicException
{
	public static int $destructed = 0;

	public function __destruct() { self::$destructed++; }
}

final class Backend implements FileSystem
{
	/** @var list<string> */
	public array $written = [];
	/** @var list<string> */
	public array $notes = [];
	/** @var callable(int, Backend): void */
	public $onWrite;

	public function __construct(callable $onWrite)
	{
		$this->onWrite = $onWrite;
	}

	public function exists(string $path): bool { return false; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void
	{
		$this->written[] = $path;
		($this->onWrite)(count($this->written), $this);
	}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
}

const THREE_FILES = 'for _, name in ipairs({"/a", "/b", "/c"}) do local file = io.open(name, "w") file:write("data") end return 1';

function newSandbox(Backend $backend): Sandbox
{
	return new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
	));
}

function chain(?Throwable $exception): string
{
	$names = [];

	for (; $exception !== null; $exception = $exception->getPrevious()) {
		$names[] = $exception->getMessage();
	}

	return implode(' <- ', $names);
}

// A. The backend re-enters the sandbox while the first exception is kept: calls that return and calls that fail.
$sandbox = null;
$backend = new Backend(function (int $count, Backend $self) use (&$sandbox): void {
	if ($count === 1) {
		throw new Kept('first');
	}

	$self->notes[] = 'nested result ' . json_encode($sandbox->eval('return 40 + 2'));

	try {
		(void) $sandbox->eval('error("nested failure")');
	} catch (Throwable $caught) {
		$self->notes[] = 'nested ' . get_class($caught);
	}
});
$sandbox = newSandbox($backend);

try {
	(void) $sandbox->eval(THREE_FILES);
} catch (Throwable $caught) {
	echo 're-enter: ', chain($caught), "\n";
}

echo '  ', implode('; ', array_unique($backend->notes)), '; writes: ', count($backend->written), "\n";
echo '  next call: ', json_encode($sandbox->eval('return 1')), "\n";

// B. The backend tries to close the sandbox: the call is still running, so the close is refused and the kept exception is unaffected.
$sandbox = null;
$backend = new Backend(function (int $count, Backend $self) use (&$sandbox): void {
	if ($count === 1) {
		try {
			$sandbox->close();
		} catch (Throwable $refused) {
			$self->notes[] = 'close refused: ' . get_class($refused);
		}

		throw new Kept('first');
	}
});
$sandbox = newSandbox($backend);

try {
	(void) $sandbox->eval(THREE_FILES);
} catch (Throwable $caught) {
	echo 'close: ', chain($caught), '; closed afterwards: ', var_export($sandbox->isClosed(), true), '; ', implode('; ', $backend->notes), '; writes: ', count($backend->written), "\n";
}

// C. The Fiber is suspended in the second write() while the first exception is kept; other code throws, catches and collects meanwhile.
$backend = new Backend(function (int $count, Backend $self): void {
	if ($count === 1) {
		throw new Kept('first');
	}

	if ($count === 2) {
		Fiber::suspend('suspended in write 2');
		throw new Kept('second');
	}
});
$sandbox = newSandbox($backend);
$fiber = new Fiber(function () use ($sandbox): string {
	try {
		(void) $sandbox->eval(THREE_FILES);
	} catch (Throwable $caught) {
		return chain($caught);
	}

	return 'returned';
});
echo 'fiber: ', $fiber->start(), "\n";

for ($round = 0; $round < 5; $round++) {
	try {
		throw new LogicException('main ' . $round);
	} catch (LogicException) {
	}
}

gc_collect_cycles();
$other = newSandbox(new Backend(function (): void {}));
echo '  another sandbox meanwhile: ', json_encode($other->eval('return "fine"')), "\n";
$fiber->resume();
echo '  the Fiber ended with: ', $fiber->getReturn(), "\n";
echo '  next call: ', json_encode($sandbox->eval('return 3')), "\n";

// D. The Fiber is destroyed in the second write() while the first exception is kept: an exit that wins, and nothing leaks.
Kept::$destructed = 0;
$backend = new Backend(function (int $count, Backend $self): void {
	if ($count === 1) {
		throw new Kept('first');
	}

	if ($count === 2) {
		Fiber::suspend('suspended in write 2');
	}
});
$sandbox = newSandbox($backend);
$fiber = new Fiber(function () use ($sandbox): void {
	(void) $sandbox->eval(THREE_FILES);
	echo "NOT REACHED: the destroyed Fiber went on\n";
});
$fiber->start();
unset($fiber);
gc_collect_cycles();
echo 'destroyed: writes ', count($backend->written), "\n";
echo '  next call: ', json_encode($sandbox->eval('return 4')), '; kept exception destructed ', Kept::$destructed, " time(s)\n";

// E. exit() in the second write() while the first exception is kept: the exit wins and no write() follows it.
$script = <<<'PHP'
	use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Sandbox, SandboxConfig};

	final class Kept extends LogicException
	{
		public function __destruct() { echo "kept exception destructed\n"; }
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

			if ($this->writes === 1) {
				throw new Kept('first');
			}

			exit(5);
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

	try {
		(void) $sandbox->eval('for _, name in ipairs({"/a", "/b", "/c"}) do local file = io.open(name, "w") file:write("data") end return 1');
		echo "AFTER EXIT: eval returned\n";
	} catch (Throwable $caught) {
		echo "AFTER EXIT: caught ", get_class($caught), "\n";
	}

	echo "AFTER EXIT: script continued, writes=", $backend->writes, "\n";
	PHP;

[$output, $status] = run_child($script);
printf("exit: %s | status: %s\n", $output, $status);

// F. A refusal the flush drops (a VfsError) whose destructor calls exit(): no write() follows it.
$script = <<<'PHP'
	use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Sandbox, SandboxConfig};
	use DevelopGravity\LuaExt\Exception\VfsError;

	final class ExitOnRelease extends VfsError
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
			throw new ExitOnRelease('flush refused');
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
	(void) $sandbox->eval('for _, name in ipairs({"/a", "/b", "/c"}) do local file = io.open(name, "w") file:write("data") end return 1');
	echo "AFTER EXIT: script continued, writes=", $backend->writes, "\n";
	PHP;

[$output, $status] = run_child($script);
printf("exit from a dropped refusal: %s | status: %s\n", $output, $status);

// G. Each write() wraps one shared earlier exception; the destructor of the second calls exit(): the engine would
// have released it between two writes, now it is released after the walk, every file was written and the exit ends the request.
$script = <<<'PHP'
	use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Sandbox, SandboxConfig};

	final class Wrapper extends LogicException
	{
		public function __construct(string $message, Throwable $previous, private readonly bool $exits)
		{
			parent::__construct($message, 0, $previous);
		}

		public function __destruct()
		{
			echo "destructor of ", $this->getMessage(), "\n";

			if ($this->exits) {
				exit(7);
			}
		}
	}

	final class Backend implements FileSystem
	{
		public int $writes = 0;
		public function __construct(private readonly Throwable $root) {}
		public function exists(string $path): bool { return false; }
		public function stat(string $path): ?FileStat { return null; }
		public function read(string $path): string { return ''; }
		public function write(string $path, string $contents): void
		{
			$this->writes++;
			echo "backend write ", $this->writes, "\n";

			throw new Wrapper('wrapper ' . $this->writes, $this->root, $this->writes === 2);
		}
		public function delete(string $path): void {}
		public function rename(string $from, string $to): void {}
		public function list(string $path): array { return []; }
	}

	$backend = new Backend(new LogicException('root'));
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
	));

	try {
		(void) $sandbox->eval('for _, name in ipairs({"/a", "/b", "/c"}) do local file = io.open(name, "w") file:write("data") end return 1');
		echo "AFTER EXIT: eval returned\n";
	} catch (Throwable $caught) {
		echo "AFTER EXIT: caught ", $caught->getMessage(), "\n";
	}

	echo "AFTER EXIT: script continued, writes=", $backend->writes, "\n";
	PHP;

[$output, $status] = run_child($script);
printf("exit from the destructor of a wrapper: %s | status: %s\n", $output, $status);

?>
--EXPECT--
re-enter: first
  nested result [42]; nested DevelopGravity\LuaExt\Exception\RuntimeError; writes: 3
  next call: [1]
close: first; closed afterwards: false; close refused: DevelopGravity\LuaExt\Exception\ConfigurationError; writes: 3
fiber: suspended in write 2
  another sandbox meanwhile: ["fine"]
  the Fiber ended with: first <- second
  next call: [3]
destroyed: writes 2
  next call: [4]; kept exception destructed 1 time(s)
exit: backend write 1 | backend write 2 | kept exception destructed | status: 5
exit from a dropped refusal: backend write 1 | destructor -> exit(6) | status: 6
exit from the destructor of a wrapper: backend write 1 | backend write 2 | backend write 3 | destructor of wrapper 2 | destructor of wrapper 3 | destructor of wrapper 1 | status: 7
