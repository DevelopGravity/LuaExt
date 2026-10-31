--TEST--
Script-side load() of a pathological long chain is stopped by the CPU limit, not allowed to finish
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

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * `local a = 1 return a and a and ...` walks a jump list that grows with every
 * term: 900 KB took 16 s of parser time under a 0.1 s CPU limit and returned
 * normally, because the parser had no point at which it looked at the interrupt
 * flag. The source stays under the default 1 MiB maxSourceBytes on purpose: the
 * ceiling alone is not the defence.
 *
 * There is deliberately no elapsed-time assertion (timing belongs in 02-limits
 * and must survive a contended runner). The safety net is the harness timeout:
 * a regression runs ~16 s and is killed.
 */
$source = 'local a = 1 return a' . str_repeat(' and a', 150000);

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(compileAtRuntime: true),
	limits: (new Limits())->with(cpuSeconds: 0.1, wallClockSeconds: 2.0),
));

$sandbox->setGlobal('source', $source);

try {
	(void) $sandbox->eval('local chunk = load(source) return chunk and "parsed" or "refused"', '=script-load');
	echo "load => RAN TO COMPLETION\n";
} catch (CpuLimitError | WallClockLimitError) {
	echo "load => stopped\n";
}

$sandbox->close();

?>
--EXPECT--
load => stopped
