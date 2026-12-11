--TEST--
A fork inside a callback with billHostTime on leaves the child's in-flight call watched, with a cpu limit, a wall-clock limit, and a fresh sandbox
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

// Set by CI's valgrind leg only. The child's in-flight loop must be stopped by a
// CPU or wall-clock limit within BOUND_SECONDS; under memcheck that wall time
// no longer tracks the thread CPU clock, so how promptly the limit fires is noise.
if (getenv('LUAEXT_SKIP_TIMING_TESTS') === '1') {
	echo "skip LUAEXT_SKIP_TIMING_TESTS=1: this runner cannot measure thread CPU meaningfully";
}
?>
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * With billHostTime: true nothing is paused across a callback, so the resume
 * that restarts the watchdog thread in a forked child never ran. The loop here
 * is in the SAME call as the fork, so it ran until an outside alarm killed it.
 */

const BOUND_SECONDS = 3.0;

/**
 * Forks inside a host callback within one eval that goes on to loop in the
 * child, then reports how the child's eval ended.
 */
function scenario(string $label, Limits $limits, bool $freshSandboxAfter): void
{
	[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	$isChild = false;

	$sandbox = new Sandbox(new SandboxConfig(limits: $limits));

	$sandbox->registerLibrary('host', [
		'fork' => static function () use (&$isChild): int {
			$pid = pcntl_fork();

			if ($pid === 0) {
				pcntl_alarm(8); // a regression kills the child instead of orphaning a spinner
				$isChild = true;
			}

			return $pid;
		},
	]);

	$started = hrtime(true);

	try {
		(void) $sandbox->eval('local pid = host.fork() if pid == 0 then local n = 0 while true do n = n + 1 end end return pid');
		$outcome = 'completed';
	} catch (Throwable $error) {
		$outcome = $error::class;
	}

	if ($isChild) {
		$report = [[$outcome, (hrtime(true) - $started) / 1e9]];

		if ($freshSandboxAfter) {
			$fresh = new Sandbox(new SandboxConfig(limits: $limits));
			$freshStarted = hrtime(true);

			try {
				(void) $fresh->eval('local n = 0 while true do n = n + 1 end');
				$freshOutcome = 'completed';
			} catch (Throwable $error) {
				$freshOutcome = $error::class;
			}

			$report[] = [$freshOutcome, (hrtime(true) - $freshStarted) / 1e9];
		}

		fwrite($write, json_encode($report));
		exit(0);
	}

	fclose($write);
	pcntl_waitpid(-1, $status);
	$reports = json_decode((string) stream_get_contents($read), true) ?? [['\\no report', 99.0]];

	foreach ($reports as $index => [$outcome, $seconds]) {
		$short = substr($outcome, (int) strrpos($outcome, '\\') + 1);

		printf(
			"%s: exit %d, %s, bounded: %s\n",
			$index === 0 ? $label : 'fresh sandbox in child',
			pcntl_wexitstatus($status),
			$short,
			$seconds < BOUND_SECONDS ? 'yes' : "no ($seconds)",
		);
	}
}

scenario('cpu 0.3s', new Limits(cpuSeconds: 0.3, wallClockSeconds: 20.0, billHostTime: true), false);
scenario('wall 0.3s', new Limits(wallClockSeconds: 0.3, billHostTime: true), false);
scenario('cpu 0.3s with fresh', new Limits(cpuSeconds: 0.3, wallClockSeconds: 20.0, billHostTime: true), true);

?>
--EXPECT--
cpu 0.3s: exit 0, CpuLimitError, bounded: yes
wall 0.3s: exit 0, WallClockLimitError, bounded: yes
cpu 0.3s with fresh: exit 0, CpuLimitError, bounded: yes
fresh sandbox in child: exit 0, CpuLimitError, bounded: yes
