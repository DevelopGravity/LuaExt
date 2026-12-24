--TEST--
A fork inside a running call carries the CPU already spent, and the child's next call is watched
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
 * A host callback that forks and returns into Lua in the child leaves a limited
 * call in flight on a thread that has no watchdog. That call is documented as
 * running unwatched until it returns (the watchdog thread is only restarted by
 * the next limit that arms), so this test does not spin inside it. It asserts
 * the two things that do hold:
 *
 *  - the CPU the call spent before the fork is still spent in the child (the
 *    fork must not refund it), and
 *  - the child's next call on the same sandbox arms a limit, which brings the
 *    watchdog back, so that call is stopped on time.
 */

const BOUND_SECONDS = 3.0;

[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$isChild = false;
$carried = 0.0;

$sandbox = new Sandbox(new SandboxConfig(
	limits: new Limits(cpuSeconds: 0.4, wallClockSeconds: 5.0, billHostTime: true),
));

$sandbox->registerLibrary('host', [
	// Spends 0.25s of the 0.4s budget before the fork. billHostTime is on, so
	// nothing pauses the clocks and nothing re-enters the watchdog on return.
	'burn' => static function () use ($sandbox): int {
		while ($sandbox->stats()->cpuSeconds < 0.25) {
			for ($spin = 0; $spin < 500; $spin++) {
			}
		}

		return 1;
	},
	// Forks mid-call; the child returns into the same Lua call.
	'fork' => static function () use ($sandbox, &$isChild, &$carried): int {
		$pid = pcntl_fork();

		if ($pid === 0) {
			pcntl_alarm(8); // a regression kills the child instead of orphaning a spinner
			$isChild = true;
			$carried = $sandbox->stats()->cpuSeconds;
		}

		return $pid;
	},
]);

[$pid] = $sandbox->eval('host.burn() return host.fork()');

if ($isChild) {
	// The in-flight call has returned. The next call arms a limit again.
	$started = hrtime(true);

	try {
		(void) $sandbox->eval('local n = 0 while true do n = n + 1 end');
		$outcome = 'completed';
	} catch (Throwable $error) {
		$outcome = $error::class;
	}

	fwrite($write, json_encode([$outcome, (hrtime(true) - $started) / 1e9, $carried]));
	// ASan's leak checker warns in a forked child about the parent's watchdog thread.
	// A real finding still shows, as a nonzero exit status.
	fclose(STDERR);
	exit(0);
}

fclose($write); // so a child killed before it reports ends the read instead of hanging it
pcntl_waitpid($pid, $status);
[$outcome, $seconds, $carriedByChild] = json_decode((string) stream_get_contents($read), true) ?? ['no report', 0.0, 0.0];
$short = substr($outcome, (int) strrpos($outcome, '\\') + 1);

printf("child: exit %d, %s\n", pcntl_wexitstatus($status), $short);
printf("bounded: %s\n", $seconds < BOUND_SECONDS ? 'yes' : "no ($seconds)");
printf("pre-fork spend carried: %s\n", $carriedByChild >= 0.25 ? 'yes' : "no ($carriedByChild)");

?>
--EXPECT--
child: exit 0, CpuLimitError
bounded: yes
pre-fork spend carried: yes
