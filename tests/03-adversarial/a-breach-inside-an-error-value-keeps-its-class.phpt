--TEST--
A breach inside an error value's __tostring keeps its class
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// The only --SKIPIF-- shape this suite allows, and it earns its place: every
// assertion below runs an unbounded loop to prove the CPU limit stops it. On a
// build where features() says the limit cannot be enforced at all, running an
// infinite loop to demonstrate that it is not enforced is pure waste -- and the
// harness would have to time each one out. The build that reports Unsupported
// is covered by tests/02-limits/hook-count-zero-voids-limits.phpt instead.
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

// luaext_error_traceback_handler stringifies a non-userdata error value with
// luaL_tolstring, which runs the script's own __tostring. A breach inside it was
// "a secondary failure, which is noise", so the call reported the ORIGINAL error:
// a RuntimeError with the message "Lua raised a table error value".

$cases = [
	'cpu loop' => 'error(setmetatable({}, {__tostring = function() while true do end end}))',
	'ordinary' => 'error(setmetatable({}, {__tostring = function() return "custom" end}))',
];

foreach ($cases as $label => $code) {
	$sandbox = new Sandbox(new SandboxConfig(
		limits: (new Limits())->with(cpuSeconds: 0.05, wallClockSeconds: 0.5),
	));

	try {
		(void) $sandbox->eval($code, '=value');
		printf("%-9s => RETURNED\n", $label);
	} catch (Throwable $error) {
		printf("%-9s => %s: %s\n", $label, (new ReflectionClass($error))->getShortName(),
			$label === 'ordinary' ? $error->getMessage() : 'stopped');
	}

	$sandbox->close();
}

?>
--EXPECT--
cpu loop  => CpuLimitError: stopped
ordinary  => RuntimeError: custom
