--TEST--
A forked child's limits are enforced: the watchdog is running again before any limit arms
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

// Set by CI's valgrind leg only. The forked child must hit a 0.05-0.2 s CPU limit
// and report back inside BOUND_SECONDS of wall time; memcheck's slowdown decouples
// that wall time from the thread CPU clock, so the limit fires late or not in time.
if (getenv('LUAEXT_SKIP_TIMING_TESTS') === '1') {
	echo "skip LUAEXT_SKIP_TIMING_TESTS=1: this runner cannot measure thread CPU meaningfully";
}
?>
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The watchdog is a thread, and fork() copies only the calling one. The child
 * inherited "the thread is running" and the pthread_once flag that says it
 * never needs starting, so no limit it armed ever fired: a 0.1s CPU limit ran
 * 7.27s in a pcntl_fork child. Every child here spins forever; the only way the
 * report below says anything but "completed" is the limit stopping it.
 *
 * The parent runs a limited script first on purpose. That is what makes the
 * thread exist, and therefore what makes the child inherit a stale "running".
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
		exit(0);
	}

	fclose($write);
	pcntl_waitpid($pid, $status);
	$report = json_decode((string) stream_get_contents($read), true) ?? ['no report', 0.0];

	return [pcntl_wexitstatus($status), $report[0], $report[1]];
}

function spin(Limits $limits): void
{
	$sandbox = new Sandbox(new SandboxConfig(limits: $limits));
	(void) $sandbox->eval('local n = 0 while true do n = n + 1 end');
}

// Starts the watchdog thread in the parent.
$warmup = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 1.0, wallClockSeconds: 5.0)));
(void) $warmup->eval('return 1');

foreach ([
	'cpu' => new Limits(cpuSeconds: 0.2, wallClockSeconds: 5.0),
	'wall' => new Limits(cpuSeconds: null, wallClockSeconds: 0.3),
] as $label => $limits) {
	[$status, $class, $seconds] = inChild(static fn () => spin($limits));
	$short = substr($class, (int) strrpos($class, '\\') + 1);

	printf("%s: exit %d, %s, bounded %s\n", $label, $status, $short, $seconds < BOUND_SECONDS ? 'yes' : "no ($seconds)");
}

// A fork while the watchdog is busy: every iteration builds a fresh limited
// sandbox, whose first arm publishes a deadline and signals the thread (a
// deadline an earlier arm already covers is not published, so reusing one
// sandbox would leave the thread parked). The fork follows immediately, so the
// thread is waking and taking its lock as prepare runs. Every child must come
// back with its own error and exit cleanly, which a lock the dead thread held,
// or one prepare failed to release, would not.
$clean = 0;

for ($i = 0; $i < 30; $i++) {
	$busy = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: null, wallClockSeconds: 4.0)));
	(void) $busy->eval('return 1');
	[$status, $class] = inChild(static fn () => spin(new Limits(cpuSeconds: 0.05, wallClockSeconds: 2.0)));
	// Under host load the wall limit can fire before the CPU one; both are a
	// working watchdog. A deadlock shows as exit 142 or no report.
	$clean += ($status === 0 && (str_ends_with($class, 'CpuLimitError') || str_ends_with($class, 'WallClockLimitError'))) ? 1 : 0;
}

printf("clean children: %d/30\n", $clean);

?>
--EXPECT--
cpu: exit 0, CpuLimitError, bounded yes
wall: exit 0, WallClockLimitError, bounded yes
clean children: 30/30
