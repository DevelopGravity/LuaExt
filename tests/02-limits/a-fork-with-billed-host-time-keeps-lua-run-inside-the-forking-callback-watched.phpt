--TEST--
With billHostTime on, Lua that runs in the child inside the forking callback is watched: a nested eval, call or compiled function, and a looping finaliser is deferred past the callback's return and then stopped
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

// Set by CI's valgrind leg only. The child's Lua must be stopped by a 0.2 s CPU
// limit within BOUND_SECONDS of wall time; under memcheck wall time has no useful
// relationship to the thread CPU clock, so how promptly the limit fires is noise.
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

const BOUND_SECONDS = 3.0;

enum NestedEntry
{
	case Eval;
	case Call;
	case Compiled;
	case Finaliser;
}

/**
 * Host work that allocates enough for the collector to run pending finalisers.
 */
function churn(Sandbox $sandbox): void
{
	for ($i = 0; $i < 3000; $i++) {
		$sandbox->setGlobal('g' . ($i % 5), str_repeat('z', 4096));
	}
}

/**
 * Forks inside a host callback and, in the child, runs the given work inside
 * that same callback; reports how the work ended and how long it took.
 */
function scenario(string $label, NestedEntry $kind): void
{
	[$read, $write] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	$isChild = false;
	$report = null;
	$started = 0;
	$callbackOutcome = 'none';

	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 0.2, wallClockSeconds: 20.0, billHostTime: true)));

	$sandbox->registerLibrary('host', [
		'fork' => static function () use (&$isChild, &$report, &$started, &$callbackOutcome, $sandbox, $kind): int {
			$pid = pcntl_fork();

			if ($pid !== 0) {
				return $pid;
			}

			pcntl_signal(SIGALRM, SIG_DFL);
			pcntl_alarm(8); // a regression kills the child instead of orphaning a spinner
			$isChild = true;
			$started = hrtime(true);

			try {
				(void) match ($kind) {
					NestedEntry::Eval => $sandbox->eval('local n = 0 while true do n = n + 1 end'),
					NestedEntry::Call => $sandbox->call('spin'),
					NestedEntry::Compiled => ($sandbox->compile('local n = 0 while true do n = n + 1 end'))(),
					NestedEntry::Finaliser => churn($sandbox),
				};

				$outcome = 'completed';
			} catch (Throwable $error) {
				$outcome = (new ReflectionClass($error))->getShortName();
			}

			$callbackOutcome = $outcome;
			$report = [$outcome, (hrtime(true) - $started) / 1e9];

			return 0;
		},
	]);

	(void) $sandbox->eval('function spin() local n = 0 while true do n = n + 1 end end');

	try {
		$code = $kind === NestedEntry::Finaliser
			? 'for i = 1, 30 do setmetatable({}, {__gc = function() local n = 0 while true do n = n + 1 end end}) end host.fork() collectgarbage() return 1'
			: 'host.fork() return 1';
		(void) $sandbox->eval($code);
	} catch (Throwable $error) {
		// A finaliser never runs while the callback is open: the callback's host work
		// completes, and the looping finaliser runs once the callback has returned
		// into the outer call, where the child's watchdog stops it.
		if ($isChild && $kind === NestedEntry::Finaliser) {
			$report = [
				$callbackOutcome === 'completed' ? (new ReflectionClass($error))->getShortName() : 'stopped inside the callback',
				(hrtime(true) - $started) / 1e9,
			];
		}
	}

	if ($isChild) {
		fwrite($write, json_encode($report ?? ['no report', 99.0]));
		exit(0);
	}

	fclose($write);
	pcntl_waitpid(-1, $status);
	[$outcome, $seconds] = json_decode((string) stream_get_contents($read), true) ?? ['no report', 99.0];

	printf("%s: %s, bounded: %s\n", $label, $outcome, $seconds < BOUND_SECONDS ? 'yes' : "no ($seconds)");
}

scenario('nested eval', NestedEntry::Eval);
scenario('nested call', NestedEntry::Call);
scenario('nested compiled function', NestedEntry::Compiled);
scenario('finaliser deferred past the callback', NestedEntry::Finaliser);

?>
--EXPECT--
nested eval: CpuLimitError, bounded: yes
nested call: CpuLimitError, bounded: yes
nested compiled function: CpuLimitError, bounded: yes
finaliser deferred past the callback: CpuLimitError, bounded: yes
