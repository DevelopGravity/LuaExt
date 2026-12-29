--TEST--
A fatal error in a destructor that the sandbox runs while an exception is held aside drops the exception with the request, at a call's outermost return and while the sandbox is destroyed
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

// The sandbox runs host destructors one by one, with the exception that is under way set aside.
// A fatal error unwinds the whole request: the exception is dropped with it (not released, not
// given back to the engine, which would make PHP refuse the calls of the shutdown), so the
// shutdown functions and the output buffer callbacks run, as after any fatal error.

function child(string $code): string
{
	$process = proc_open(
		[PHP_BINARY, '-n', '-d', 'max_execution_time=30', '-d', 'display_errors=0',
		 '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=luaext',
		 // The Lua heap in request memory: a fatal error in the middle of a close abandons it, and PHP frees it.
		 '-d', 'luaext.use_zend_mm=1', '-r', $code],
		[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
		$pipes,
	);
	stream_set_blocking($pipes[1], false);

	$output = '';
	$deadline = microtime(true) + 20;

	while (true) {
		$output .= stream_get_contents($pipes[1]);
		$status = proc_get_status($process);

		if (!$status['running']) {
			$exitCode = $status['exitcode'];
			break;
		}

		if (microtime(true) > $deadline) {
			proc_terminate($process, 9);
			$output .= "HUNG\n";
			$exitCode = -1;
			break;
		}

		usleep(20000);
	}

	$output .= stream_get_contents($pipes[1]);
	proc_close($process);

	return str_replace("\n", ' | ', trim($output)) . ' [status ' . $exitCode . ']';
}

$prelude = 'use DevelopGravity\LuaExt\{Capabilities, OutputMode, Sandbox, SandboxConfig};
use DevelopGravity\LuaExt\Exception\RuntimeError;
register_shutdown_function(static function (): void { echo "shutdown function ran\n"; });
ob_start(static function (string $buffer): string { return $buffer . "buffer callback ran\n"; });
final class FatalCapture { public function __destruct() { trigger_error("fatal", E_USER_ERROR); } }
final class FatalFailure extends RuntimeError { public function __destruct() { trigger_error("fatal", E_USER_ERROR); } }';

// The error value of a caught host failure holds the exception; the script drops it and the
// collector queues it, and the call's own error is then pending when the call returns.
echo 'outermost return: ', child($prelude . '
$sandbox = new Sandbox(new SandboxConfig(capabilities: new Capabilities(gcControl: true)));
$sandbox->registerLibrary("host", ["soft" => static function (): never { throw new FatalFailure("soft"); }]);
try {
	(void) $sandbox->eval(\'local ok, failure = pcall(host.soft) failure = nil collectgarbage() collectgarbage() error("own")\');
} catch (Throwable $caught) {
	echo "CAUGHT\n";
}
echo "after\n";
'), "\n";

// The output callback captures an object whose destructor raises the fatal error; the sandbox
// is destroyed while an exception of the caller's own is on its way up.
echo 'sandbox destroyed: ', child($prelude . '
function f(): void {
	$capture = new FatalCapture();
	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $end) use ($capture): void {},
	));
	unset($capture);
	throw new RuntimeException("own");
}
try {
	f();
} catch (Throwable $caught) {
	echo "CAUGHT\n";
}
echo "after\n";
'), "\n";
?>
--EXPECT--
outermost return: shutdown function ran | buffer callback ran [status 255]
sandbox destroyed: shutdown function ran | buffer callback ran [status 255]
