--TEST--
A fork inside a callback with billHostTime off leaves the child's sandbox watched, with or without a fresh sandbox built first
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

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * With the default billHostTime: false, the callback boundary pauses the clocks
 * and the return resumes them. In a forked child, the resume must not stamp a
 * queued deadline the (absent) watchdog thread never receives: every later arm
 * would see that stale entry as covering the slot, so nothing would ever be
 * queued and the child's loops would run until an outside alarm killed them.
 */

const BOUND_SECONDS = 3.0;

/**
 * Forks inside a host callback, then in the child runs a busy loop and reports
 * how it ended.
 */
function scenario(bool $freshSandboxFirst): void
{
	[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	$isChild = false;
	$limits = new Limits(cpuSeconds: 0.3, wallClockSeconds: 20.0);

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

	[$pid] = $sandbox->eval('return host.fork()');

	if ($isChild) {
		// Building a fresh sandbox first must not help the forking one.
		if ($freshSandboxFirst) {
			$fresh = new Sandbox(new SandboxConfig(limits: $limits));
			(void) $fresh->eval('return 1');
		}

		$started = hrtime(true);

		try {
			(void) $sandbox->eval('local n = 0 while true do n = n + 1 end');
			$outcome = 'completed';
		} catch (Throwable $error) {
			$outcome = $error::class;
		}

		fwrite($write, json_encode([$outcome, (hrtime(true) - $started) / 1e9]));
		exit(0);
	}

	fclose($write);
	pcntl_waitpid($pid, $status);
	[$outcome, $seconds] = json_decode((string) stream_get_contents($read), true) ?? ['no report', 0.0];
	$short = substr($outcome, (int) strrpos($outcome, '\\') + 1);

	printf(
		"%s: exit %d, %s, bounded: %s\n",
		$freshSandboxFirst ? 'fresh built first' : 'same sandbox',
		pcntl_wexitstatus($status),
		$short,
		$seconds < BOUND_SECONDS ? 'yes' : "no ($seconds)",
	);
}

scenario(false);
scenario(true);

?>
--EXPECT--
same sandbox: exit 0, CpuLimitError, bounded: yes
fresh built first: exit 0, CpuLimitError, bounded: yes
