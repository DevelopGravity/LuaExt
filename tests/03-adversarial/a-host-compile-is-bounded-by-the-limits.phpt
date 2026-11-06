--TEST--
A host-side eval, compile and validate of a pathological long chain are stopped by the limits
--EXTENSIONS--
luaext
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

use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The host parses outside any script, so the parse is timed by the limits in
 * its own right. Without that timer, 900 KB of `a and a and ...` took 16 s under
 * a 0.1 s limit and returned. validate() propagates the limit error rather than
 * report the chunk as invalid: its filter only absorbs SyntaxError and
 * SourceLimitError.
 *
 * No elapsed-time assertion; the harness timeout is the safety net.
 */
$source = 'local a = 1 return a' . str_repeat(' and a', 150000);

$attempts = [
	'eval'     => static fn (Sandbox $sandbox) => $sandbox->eval($source),
	'compile'  => static fn (Sandbox $sandbox) => $sandbox->compile($source),
	'validate' => static fn (Sandbox $sandbox) => $sandbox->validate($source),
];

foreach ($attempts as $label => $attempt) {
	$sandbox = new Sandbox(new SandboxConfig(
		limits: (new Limits())->with(cpuSeconds: 0.1, wallClockSeconds: 2.0),
	));

	try {
		(void) $attempt($sandbox);
		printf("%-9s => RAN TO COMPLETION\n", $label);
	} catch (CpuLimitError | WallClockLimitError) {
		printf("%-9s => stopped\n", $label);
	}

	$sandbox->close();
}

?>
--EXPECT--
eval      => stopped
compile   => stopped
validate  => stopped
