--TEST--
A sandbox built before pcntl_fork() stops a looping finaliser at its CPU limit in the child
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
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * A fork taken outside any call, with finalisable garbage already in the
 * sandbox: the child continues with the parent's collector state, and a looping
 * finaliser released by the child's next call must be stopped by the CPU limit
 * rather than spin. Host work in the child before the call must not disturb it.
 */

const BOUND_SECONDS = 3.0;

$sandbox = new Sandbox(new SandboxConfig(limits: (new Limits())->with(cpuSeconds: 0.2, wallClockSeconds: 5.0)));
(void) $sandbox->eval('for i = 1, 50 do setmetatable({}, {__gc = function() while true do end end}) end');

[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$pid = pcntl_fork();

if ($pid === 0) {
	pcntl_alarm(8); // a regression kills the child instead of orphaning a spinner
	fclose($read);

	// Host work that allocates before the call enters.
	for ($i = 0; $i < 500; $i++) {
		$sandbox->setGlobal('slot' . ($i % 7), str_repeat('q', 1024));
	}

	$started = hrtime(true);

	try {
		(void) $sandbox->eval('collectgarbage("collect") return 1');
		$outcome = 'completed';
	} catch (Throwable $error) {
		$outcome = $error::class;
	}

	fwrite($write, json_encode([$outcome, (hrtime(true) - $started) / 1e9]));
	// ASan's leak checker warns in a forked child about the parent's watchdog thread.
	// A real finding still shows, as a nonzero exit status.
	fclose(STDERR);
	exit(0);
}

fclose($write);
pcntl_waitpid($pid, $status);
[$outcome, $seconds] = json_decode((string) stream_get_contents($read), true) ?? ['no report', 0.0];

printf("child: exit %d, %s\n", pcntl_wexitstatus($status), substr($outcome, (int) strrpos($outcome, '\\') + 1));
printf("bounded: %s\n", $seconds < BOUND_SECONDS ? 'yes' : "no ($seconds)");

?>
--EXPECT--
child: exit 0, CpuLimitError
bounded: yes
