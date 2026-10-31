--TEST--
A sandbox whose CPU budget is spent refuses a host-side compile and validate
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
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A host compile is timed like every other way into the interpreter, so the
// window arms, finds the lifetime budget gone, and refuses.
$sandbox = new Sandbox(new SandboxConfig(
	limits: (new Limits())->with(cpuSeconds: 0.05),
));

try {
	(void) $sandbox->eval('while true do end');
	echo "eval => RAN\n";
} catch (CpuLimitError) {
	echo "eval => stopped\n";
}

try {
	(void) $sandbox->compile('return 1');
	echo "compile => ACCEPTED\n";
} catch (CpuLimitError) {
	echo "compile => refused\n";
}

try {
	(void) $sandbox->validate('return 1');
	echo "validate => ACCEPTED\n";
} catch (CpuLimitError) {
	echo "validate => refused\n";
}

$sandbox->close();

?>
--EXPECT--
eval => stopped
compile => refused
validate => refused
