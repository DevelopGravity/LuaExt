--TEST--
A fatal error in the output callback while an exception is under way leaves the request's shutdown as it is for any fatal error
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

// The exception under way is set aside while the callback runs. A fatal error unwinds the whole
// request: the exception is dropped with it (not released, not given back to the engine), so the
// shutdown functions and the output buffer callbacks run, as they do after any fatal error. With
// a plain object's destructor that raises the same fatal error the outcome is the same.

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

$prelude = 'use DevelopGravity\LuaExt\{OutputMode, Sandbox, SandboxConfig};
register_shutdown_function(static function (): void { echo "shutdown function ran\n"; });
ob_start(static function (string $buffer): string { return $buffer . "buffer callback ran\n"; });
function fatal(): void { trigger_error("fatal", E_USER_ERROR); }';

echo 'output callback: ', child($prelude . '
function f(): void {
	$sandbox = new Sandbox(new SandboxConfig(outputMode: OutputMode::Callback, outputCallback: static function (string $chunk, bool $e): void { fatal(); }));
	(void) $sandbox->eval(\'io.write("owed")\');
	throw new RuntimeException("own");
}
try { f(); } catch (Throwable $caught) { echo "CAUGHT\n"; }
'), "\n";

echo 'plain object: ', child($prelude . '
final class Plain { public function __destruct() { fatal(); } }
function f(): void { $plain = new Plain(); throw new RuntimeException("own"); }
try { f(); } catch (Throwable $caught) { echo "CAUGHT\n"; }
'), "\n";
?>
--EXPECT--
output callback: shutdown function ran | buffer callback ran [status 255]
plain object: shutdown function ran | buffer callback ran [status 255]
