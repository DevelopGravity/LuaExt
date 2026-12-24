--TEST--
A sandbox built before a fork keeps working, and keeps its CPU limit, in the child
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
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * A sandbox's slot captures the CPU clock of the thread that built it. In a
 * pcntl_fork child that clock names a thread that no longer exists, so every
 * CPU-limited call on a sandbox built before the fork failed closed at once
 * (CpuLimitError after 0.000s). The fork handlers recapture the clock of every
 * slot the forking thread owns.
 */

const BOUND_SECONDS = 3.0;

/** Runs $body in a forked child and returns [exit status, class thrown, seconds]. */
function inChild(callable $body): array
{
	[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

	$pid = pcntl_fork();

	if ($pid === 0) {
		pcntl_alarm(8); // a regression kills the child instead of orphaning a spinner
		fclose($read);
		$started = hrtime(true);

		try {
			$body();
			$outcome = 'completed';
		} catch (Throwable $error) {
			$outcome = $error::class;
		}

		fwrite($write, json_encode([$outcome, (hrtime(true) - $started) / 1e9]));
		fclose($write);
		// ASan's leak checker warns in a forked child about the parent's watchdog thread.
		// A real finding still shows, as a nonzero exit status.
		fclose(STDERR);
		exit(0);
	}

	fclose($write);
	pcntl_waitpid($pid, $status);
	$report = json_decode((string) stream_get_contents($read), true) ?? ['no report', 0.0];

	return [pcntl_wexitstatus($status), $report[0], $report[1]];
}

// Built, and used once, BEFORE the fork: its slot's CPU clock names the parent's thread.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 0.2, wallClockSeconds: 5.0)));
(void) $sandbox->eval('return 1');

// 1. A cheap script in the child finishes.
[$status, $class] = inChild(static function () use ($sandbox): void {
	if ($sandbox->eval('return 40 + 2') !== [42]) {
		throw new LogicException('wrong answer');
	}
});
printf("cheap: exit %d, %s\n", $status, $class);

// 2. A spinning script in the child is stopped by its CPU limit, on time.
[$status, $class, $seconds] = inChild(static function () use ($sandbox): void {
	(void) $sandbox->eval('local n = 0 while true do n = n + 1 end');
});
$short = substr($class, (int) strrpos($class, '\\') + 1);
printf("spin: exit %d, %s, bounded %s\n", $status, $short, $seconds < BOUND_SECONDS ? 'yes' : "no ($seconds)");

// 3. Teardown in the child releases locks prepare took, and a fresh sandbox
//    still gets a slot.
[$status, $class] = inChild(static function () use ($sandbox): void {
	$sandbox->close();
	$fresh = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 0.2, wallClockSeconds: 5.0)));
	(void) $fresh->eval('return 1');
});
printf("teardown: exit %d, %s\n", $status, $class);

// The parent's own sandbox is untouched by all of it.
printf("parent: %d\n", $sandbox->eval('return 7')[0]);

?>
--EXPECT--
cheap: exit 0, completed
spin: exit 0, CpuLimitError, bounded yes
teardown: exit 0, completed
parent: 7
