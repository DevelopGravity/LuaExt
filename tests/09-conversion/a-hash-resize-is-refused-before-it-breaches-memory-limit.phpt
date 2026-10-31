--TEST--
A string-keyed result whose hash resize would breach memory_limit is refused, not fatal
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

// A zend_hash resize allocates the whole new block while the old one is still
// live, so the demand on ZendMM is the new block in full, not the growth. 600000
// string keys make the final resize ask for tens of MiB at once.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 0, cpuSeconds: 30.0, wallClockSeconds: 60.0)));

try {
	$built = $sandbox->eval('t = {} for i = 1, 600000 do t["k" .. i] = i end', '=build');
} catch (MemoryLimitError) {
	echo "build refused by the sandbox\n";
}

try {
	$value = $sandbox->getGlobal('t');
	echo "global read\n";
} catch (MemoryLimitError) {
	echo "global refused\n";
}

try {
	$value = $sandbox->eval('return t', '=result');
	echo "result read\n";
} catch (MemoryLimitError) {
	echo "result refused\n";
}

var_dump($sandbox->eval('return 5')[0]);

?>
--EXPECT--
global refused
result refused
int(5)
