--TEST--
A callback that forks leaves the child billing from the child's own CPU clock when the crossing returns, whichever crossing it is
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
?>
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The way back from a crossing reopens the script's segments at a clock reading,
 * and in a forked child the slot's clock names the child's thread, whose CPU time
 * starts again from nothing. A reading taken before the fork belongs to the
 * parent's clock: used as the child's base it would sit far above anything the
 * child's clock shows, and the child would run unbilled until its clock caught up.
 *
 * Two probes, for a function callback, an output callback and a file system call,
 * with host time unbilled (the crossing pauses and reopens) and billed (it only
 * notices the fork):
 *
 *   spent    The parent spends 0.6 s of a 0.75 s budget, then the crossing forks.
 *            The child keeps the 0.6 s spent and must be stopped after about 0.15 s
 *            more of ITS OWN CPU. A base taken from the parent's clock would let it
 *            run 0.6 s further first. The bound sits half way between the two: on a
 *            busy machine the watchdog has been seen 0.15 s late.
 *   lowered  The child lowers its limit below the 0.6 s spent. It must stop as the
 *            crossing returns, before the next Lua function runs.
 */

const SPENT_SECONDS = 0.6;
const BUDGET_SECONDS = 0.75;

function processCpuSeconds(): float
{
	$usage = getrusage();

	return $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6
		+ $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6;
}

final class ForkingFileSystem implements RangedFileSystem
{
	public \Closure $onCall;

	public function exists(string $path): bool { ($this->onCall)(); return true; }
	public function stat(string $path): ?FileStat { ($this->onCall)(); return new FileStat(1, 0); }
	public function read(string $path): string { ($this->onCall)(); return 'x'; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
	public function readRange(string $path, int $offset, int $length): string { ($this->onCall)(); return 'x'; }
	public function writeRange(string $path, int $offset, string $data): void {}
	public function truncate(string $path, int $size): void {}
}

function scenario(string $label, string $crossing, bool $billHostTime, bool $lower): void
{
	[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	$isChild = false;
	$forked = false;
	$cpuAtFork = 0.0;
	$sandbox = null;
	$limits = new Limits(cpuSeconds: BUDGET_SECONDS, wallClockSeconds: 30.0, outputBytes: 0, billHostTime: $billHostTime);

	$onCall = static function () use (&$isChild, &$forked, &$cpuAtFork, &$sandbox, $lower): void {
		if ($forked) {
			return;
		}

		$forked = true;

		if (pcntl_fork() === 0) {
			pcntl_alarm(8); // a regression kills the child instead of orphaning a spinner
			$isChild = true;
			$cpuAtFork = processCpuSeconds();

			if ($lower) {
				$sandbox->setLimits(new Limits(cpuSeconds: 0.05, wallClockSeconds: 30.0, outputBytes: 0));
			}
		}
	};

	$filesystem = new ForkingFileSystem();
	$filesystem->onCall = $onCall;

	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: $crossing === 'file system'),
		limits: $limits,
		filesystem: $filesystem,
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStderr) use ($onCall): void {
			$onCall();
		},
	));
	$sandbox->registerLibrary('host', ['cross' => static function () use ($onCall): int {
		$onCall();

		return 1;
	}]);

	$cross = match ($crossing) {
		'function callback' => 'host.cross()',
		'output callback' => "print('x')",
		'file system' => "local handle = io.open('/f', 'r') handle:close()",
	};

	$script = "marker = 'before' local function after() marker = 'after' end "
		. 'while os.clock() < ' . SPENT_SECONDS . " do end $cross after() while true do end";

	try {
		(void) $sandbox->eval($script, '=forked');
		$outcome = 'completed';
	} catch (Throwable $error) {
		$outcome = substr($error::class, (int) strrpos($error::class, '\\') + 1);
	}

	if ($isChild) {
		fwrite($write, json_encode([$outcome, processCpuSeconds() - $cpuAtFork, $sandbox->getGlobal('marker')]));
		// ASan's leak checker warns in a forked child about the parent's watchdog thread.
		// A real finding still shows, as a nonzero exit status.
		fclose(STDERR);
		exit(0);
	}

	fclose($write);
	pcntl_waitpid(-1, $status);
	[$outcome, $childCpu, $marker] = json_decode((string) stream_get_contents($read), true) ?? ['no report', 99.0, ''];

	if ($lower) {
		printf("%-17s %-8s lowered: exit %d, %s, marker %s\n", $label, $billHostTime ? 'billed' : 'unbilled',
			pcntl_wexitstatus($status), $outcome, $marker);

		return;
	}

	printf(
		"%-17s %-8s spent: exit %d, %s, child CPU after the fork %s\n",
		$label,
		$billHostTime ? 'billed' : 'unbilled',
		pcntl_wexitstatus($status),
		$outcome,
		// The stale-base failure runs SPENT_SECONDS past the budget left.
		$childCpu < BUDGET_SECONDS - SPENT_SECONDS / 2 ? 'about the budget left' : sprintf('too long (%.3f)', $childCpu),
	);
}

foreach (['function callback', 'output callback', 'file system'] as $crossing) {
	foreach ([false, true] as $billHostTime) {
		scenario($crossing, $crossing, $billHostTime, false);
		scenario($crossing, $crossing, $billHostTime, true);
	}
}

?>
--EXPECT--
function callback unbilled spent: exit 0, CpuLimitError, child CPU after the fork about the budget left
function callback unbilled lowered: exit 0, CpuLimitError, marker before
function callback billed   spent: exit 0, CpuLimitError, child CPU after the fork about the budget left
function callback billed   lowered: exit 0, CpuLimitError, marker before
output callback   unbilled spent: exit 0, CpuLimitError, child CPU after the fork about the budget left
output callback   unbilled lowered: exit 0, CpuLimitError, marker before
output callback   billed   spent: exit 0, CpuLimitError, child CPU after the fork about the budget left
output callback   billed   lowered: exit 0, CpuLimitError, marker before
file system       unbilled spent: exit 0, CpuLimitError, child CPU after the fork about the budget left
file system       unbilled lowered: exit 0, CpuLimitError, marker before
file system       billed   spent: exit 0, CpuLimitError, child CPU after the fork about the budget left
file system       billed   lowered: exit 0, CpuLimitError, marker before
