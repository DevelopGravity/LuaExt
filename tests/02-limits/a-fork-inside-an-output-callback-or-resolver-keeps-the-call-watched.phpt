--TEST--
A fork inside an output callback or a module resolver with billHostTime on leaves the child's in-flight call watched
--EXTENSIONS--
luaext
pcntl
--SKIPIF--
<?php
use DevelopGravity\LuaExt\LimitSupport;
use DevelopGravity\LuaExt\Sandbox;

if (Sandbox::features()['cpuLimit'] === LimitSupport::Unsupported) {
	echo "skip this build reports LimitSupport::Unsupported for the CPU limit";
}

// Set by CI's valgrind leg only. The forked child must be stopped by its CPU limit
// within a wall-clock bound, and memcheck's slowdown breaks the relation between the
// two clocks, so the limit fires correctly but later than the bound allows.
if (getenv('LUAEXT_SKIP_TIMING_TESTS') === '1') {
	echo "skip LUAEXT_SKIP_TIMING_TESTS=1: this runner cannot measure thread CPU meaningfully";
}
?>
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

/*
 * The output callback and the module resolver are host crossings that
 * billHostTime covers, and neither pauses anything when it is on, so the
 * resume that restarts the watchdog thread in a forked child never ran either.
 */

const BOUND_SECONDS = 3.0;

enum Crossing
{
	case Output;
	case Resolver;
	case Filesystem;
}

function scenario(string $label, Crossing $via): void
{
	[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	$isChild = false;
	$forked = false;
	$limits = new Limits(cpuSeconds: 0.3, wallClockSeconds: 20.0, billHostTime: true);

	$forker = static function () use (&$isChild, &$forked): void {
		if ($forked) {
			return;
		}

		$forked = true;

		if (pcntl_fork() === 0) {
			pcntl_alarm(8); // a regression kills the child instead of orphaning a spinner
			$isChild = true;
		}
	};

	if ($via === Crossing::Output) {
		$sandbox = new Sandbox(new SandboxConfig(
			limits: $limits,
			outputMode: OutputMode::Callback,
			outputCallback: static function (string $chunk, bool $isStderr) use ($forker): void {
				$forker();
			},
			outputChunkBytes: 1,
		));
		$code = 'print(string.rep("x", 100)) local n = 0 while true do n = n + 1 end';
	} elseif ($via === Crossing::Filesystem) {
		$filesystem = new class($forker) implements FileSystem {
			public function __construct(private \Closure $forker) {}

			public function exists(string $path): bool
			{
				($this->forker)();

				return false;
			}

			public function stat(string $path): ?FileStat { return null; }

			public function read(string $path): string { return ''; }

			public function write(string $path, string $contents): void {}

			public function delete(string $path): void {}

			public function rename(string $from, string $to): void {}

			public function list(string $path): array { return []; }
		};
		$sandbox = new Sandbox(new SandboxConfig(
			capabilities: new Capabilities(vfs: true),
			filesystem: $filesystem,
			vfsQuota: new VfsQuota(billWallTime: true),
			limits: $limits,
		));
		$code = 'io.open("/f", "r") local n = 0 while true do n = n + 1 end';
	} elseif ($via === Crossing::Resolver) {
		$sandbox = new Sandbox(new SandboxConfig(
			capabilities: new Capabilities(require: true),
			limits: $limits,
			moduleResolver: new class($forker) implements ModuleResolver {
				public function __construct(private \Closure $forker) {}

				public function resolve(string $module, string $requestedBy): ?ModuleSource
				{
					($this->forker)();

					return new ModuleSource('return 1', '=m');
				}
			},
		));
		$code = 'require("m") local n = 0 while true do n = n + 1 end';
	} else {
		throw new LogicException('unreachable');
	}

	$started = hrtime(true);

	try {
		(void) $sandbox->eval($code);
		$outcome = 'completed';
	} catch (Throwable $error) {
		$outcome = $error::class;
	}

	if ($isChild) {
		fwrite($write, json_encode([$outcome, (hrtime(true) - $started) / 1e9]));
		exit(0);
	}

	fclose($write);
	pcntl_waitpid(-1, $status);
	[$outcome, $seconds] = json_decode((string) stream_get_contents($read), true) ?? ['\\no report', 99.0];

	printf("%s: %s, bounded: %s\n", $label, substr($outcome, (int) strrpos($outcome, '\\') + 1),
		$seconds < BOUND_SECONDS ? 'yes' : "no ($seconds)");
}

scenario('output callback', Crossing::Output);
scenario('module resolver', Crossing::Resolver);
scenario('filesystem call', Crossing::Filesystem);

?>
--EXPECT--
output callback: CpuLimitError, bounded: yes
module resolver: CpuLimitError, bounded: yes
filesystem call: CpuLimitError, bounded: yes
