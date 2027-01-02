--TEST--
A pauseTimers() inside a file system, resolver or output callback does not outlive the crossing
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\VfsError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// Each host service pauses both clocks from inside the crossing and never
// resumes them. When the crossing returns the script is Lua again and must be
// billed: the loop after it has to end in a CpuLimitError. The CPU limit is
// 0.2 s and the wall limit 30 s, far enough apart that no machine speed swaps
// them, and the loop is bounded (about four seconds at its fastest) so a
// failure ends by itself with RETURNED instead of hanging.

/** Hands the sandbox to host code built before it exists. */
final class SandboxHolder
{
	public ?Sandbox $sandbox = null;

	public function pause(): void
	{
		$this->sandbox?->pauseTimers();
	}
}

/** An object whose destructor pauses, the way a host value released after a crossing can. */
final class PausingOnRelease
{
	public function __construct(private readonly SandboxHolder $holder)
	{
	}

	public function __destruct()
	{
		$this->holder->pause();
	}
}

/** A refusal that pauses when it is released, after the crossing that threw it. */
final class PausingRefusal extends VfsError
{
	public static ?SandboxHolder $holder = null;

	public function __destruct()
	{
		self::$holder?->pause();
	}
}

final class RefusingFileSystem implements FileSystem
{
	public function exists(string $path): bool
	{
		throw new PausingRefusal('refused');
	}

	public function stat(string $path): ?FileStat
	{
		throw new PausingRefusal('refused');
	}

	public function read(string $path): string
	{
		throw new PausingRefusal('refused');
	}

	public function write(string $path, string $contents): void
	{
		throw new PausingRefusal('refused');
	}

	public function delete(string $path): void
	{
		throw new PausingRefusal('refused');
	}

	public function rename(string $from, string $to): void
	{
		throw new PausingRefusal('refused');
	}

	public function list(string $path): array
	{
		throw new PausingRefusal('refused');
	}
}

final class PausingFileSystem implements FileSystem
{
	public function __construct(private readonly SandboxHolder $holder)
	{
	}

	public function exists(string $path): bool
	{
		$this->holder->pause();

		return true;
	}

	public function stat(string $path): ?FileStat
	{
		$this->holder->pause();

		return null;
	}

	public function read(string $path): string
	{
		$this->holder->pause();

		return 'contents';
	}

	public function write(string $path, string $contents): void
	{
		$this->holder->pause();
	}

	public function delete(string $path): void
	{
		$this->holder->pause();
	}

	public function rename(string $from, string $to): void
	{
		$this->holder->pause();
	}

	public function list(string $path): array
	{
		$this->holder->pause();

		return [];
	}
}

$loop = 'local count = 0 while count < 1000000000 do count = count + 1 end return count';

$build = static function (string $row, bool $billHostTime, bool $billWallTime, SandboxHolder $holder): Sandbox {
	$limits = new Limits(cpuSeconds: 0.2, wallClockSeconds: 30.0, billHostTime: $billHostTime);

	return match ($row) {
		'filesystem' => new Sandbox(new SandboxConfig(
			capabilities: (new Capabilities())->with(vfs: true),
			filesystem: new PausingFileSystem($holder),
			vfsQuota: new VfsQuota(billWallTime: $billWallTime),
			limits: $limits,
		)),
		'resolver' => new Sandbox(new SandboxConfig(
			capabilities: (new Capabilities())->with(require: true),
			moduleResolver: new class($holder) implements ModuleResolver {
				public function __construct(private readonly SandboxHolder $holder)
				{
				}

				public function resolve(string $name, string $requestedBy): ?ModuleSource
				{
					$this->holder->pause();

					return new ModuleSource('return 1', '=module');
				}
			},
			limits: $limits,
		)),
		'refusal' => new Sandbox(new SandboxConfig(
			capabilities: (new Capabilities())->with(vfs: true),
			filesystem: new RefusingFileSystem(),
			limits: $limits,
		)),
		'release' => new Sandbox(new SandboxConfig(
			outputMode: OutputMode::Callback,
			outputCallback: static function (string $chunk, bool $isStderr) use ($holder): object {
				return new PausingOnRelease($holder);
			},
			limits: $limits,
		)),
		'output' => new Sandbox(new SandboxConfig(
			outputMode: OutputMode::Callback,
			outputCallback: static function (string $chunk, bool $isStderr) use ($holder): void {
				$holder->pause();
			},
			limits: $limits,
		)),
	};
};

$scripts = [
	'filesystem' => 'local file = io.open("/a") if file then file:close() end ' . $loop,
	'resolver' => 'require("module") ' . $loop,
	'output' => 'print("through the callback") ' . $loop,
	'refusal' => 'local file = io.open("/a") ' . $loop,
	'release' => 'print("through the callback") ' . $loop,
];

$rows = [
	['filesystem', false, false],
	['filesystem', true, false],
	['filesystem', false, true],
	['filesystem', true, true],
	['resolver', false, false],
	['resolver', true, false],
	['output', false, false],
	['output', true, false],
	['refusal', false, false],
	['refusal', true, false],
	['release', false, false],
	['release', true, false],
];

foreach ($rows as [$row, $billHostTime, $billWallTime]) {
	$holder = new SandboxHolder();
	$holder->sandbox = $build($row, $billHostTime, $billWallTime, $holder);
	PausingRefusal::$holder = $holder;

	try {
		(void) $holder->sandbox->eval($scripts[$row], '=probe');
		$outcome = 'RETURNED';
	} catch (CpuLimitError) {
		$outcome = 'CpuLimitError';
	} catch (WallClockLimitError) {
		$outcome = 'WallClockLimitError';
	}

	printf("%-10s billHostTime=%-5s billWallTime=%-5s %s\n", $row, var_export($billHostTime, true),
		var_export($billWallTime, true), $outcome);

	$holder->sandbox->close();
}

?>
--EXPECT--
filesystem billHostTime=false billWallTime=false CpuLimitError
filesystem billHostTime=true  billWallTime=false CpuLimitError
filesystem billHostTime=false billWallTime=true  CpuLimitError
filesystem billHostTime=true  billWallTime=true  CpuLimitError
resolver   billHostTime=false billWallTime=false CpuLimitError
resolver   billHostTime=true  billWallTime=false CpuLimitError
output     billHostTime=false billWallTime=false CpuLimitError
output     billHostTime=true  billWallTime=false CpuLimitError
refusal    billHostTime=false billWallTime=false CpuLimitError
refusal    billHostTime=true  billWallTime=false CpuLimitError
release    billHostTime=false billWallTime=false CpuLimitError
release    billHostTime=true  billWallTime=false CpuLimitError
