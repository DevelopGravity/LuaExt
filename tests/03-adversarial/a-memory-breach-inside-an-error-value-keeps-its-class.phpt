--TEST--
A memory breach inside an error value's __tostring keeps its class
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The traceback handler stringifies a non-userdata error value with the script's
// own __tostring. A refused allocation inside it is the breach the call reports,
// so the host receives a MemoryLimitError, not a RuntimeError for the original
// error.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 1024 * 1024)));

try {
	(void) $sandbox->eval('error(setmetatable({}, {__tostring = function() local t = {} for i = 1, 1e7 do t[i] = i end return "x" end}))', '=attack');
	echo "memory in __tostring => ESCAPED\n";
} catch (Throwable $error) {
	printf("memory in __tostring => %s\n", (new ReflectionClass($error))->getShortName());
}

$sandbox->close();

?>
--EXPECT--
memory in __tostring => MemoryLimitError
