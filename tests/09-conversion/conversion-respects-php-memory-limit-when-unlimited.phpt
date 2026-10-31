--TEST--
With no sandbox ceiling, a result that would breach memory_limit is refused, not fatal
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// run-tests.php -m (the valgrind leg) forces USE_ZEND_ALLOC=0, which turns
// memory_limit into a dead letter, so nothing here would be refused.
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=64M
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// One 1 MiB string in the Lua heap, referenced 200 times: 200 MiB of PHP copies
// against a 64 MiB memory_limit. With no sandbox ceiling the charge itself never
// refuses, so only the check against PHP's own headroom stands between the walk
// and an uncatchable "Allowed memory size exhausted" fatal.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 0)));

try {
	$result = $sandbox->eval('local s = string.rep("x", 1024 * 1024) local t = {} for i = 1, 200 do t[i] = s end return t', '=unlimited');
	echo "NOT REFUSED\n";
} catch (MemoryLimitError) {
	echo "refused before memory_limit\n";
}

// The refusal leaves the sandbox usable.
var_dump($sandbox->eval('return 5')[0]);

?>
--EXPECT--
refused before memory_limit
int(5)
