--TEST--
A fork inside a callback with billHostTime on leaves the child's next call watched, on the same sandbox and on a fresh one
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

// Set by CI's valgrind leg only. The child's busy loop must trip a 0.3 s CPU
// limit and finish inside BOUND_SECONDS of wall time; memcheck's slowdown breaks
// the link between wall time and the thread CPU clock that limit runs on.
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
 * A control: the next call's arm() restarts the watchdog thread, so the child
 * stays bounded however the billed callback's return settles the clocks. It
 * pins that the child remains watched after the callback returns.
 */

const BOUND_SECONDS = 3.0;

/**
 * Forks inside a billed callback that ends the eval, then in the child runs a
 * busy loop and reports how it ended.
 */
function scenario(bool $freshSandboxFirst): void
{
	[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	$isChild = false;
	$limits = new Limits(cpuSeconds: 0.3, wallClockSeconds: 20.0, billHostTime: true);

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
	[$outcome, $seconds] = json_decode((string) stream_get_contents($read), true) ?? ['\\no report', 99.0];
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
