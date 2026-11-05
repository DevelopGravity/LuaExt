--TEST--
An integer key below a packed result's fill converts it to a hash, and that conversion is billed and bounded
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// run-tests.php -m (the valgrind leg) forces USE_ZEND_ALLOC=0, which turns
// memory_limit into a dead letter, so neither the peak nor the refusal is observable.
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=48M
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// lua_next yields the array part first (a packed PHP array), then key 0 from the
// hash part, which lands below the packed fill: zend_hash converts the whole
// table to a hash, allocating a block of 40 bytes a slot while the 16-byte-a-slot
// packed block is still live. That conversion has to be billed and bounded.

// 1. A sub-table with such a hole, visited many times under a budget: the PHP
// peak growth stays within the budget rather than running at about 2.2x.
$budget = 8 * 1024 * 1024;
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: $budget, cpuSeconds: 30.0, wallClockSeconds: 60.0)));

memory_reset_peak_usage();
$before = memory_get_peak_usage();

try {
	(void) $sandbox->eval('local s = {[0] = 0} for i = 1, 1024 do s[i] = i end local t = {} for i = 1, 4000 do t[i] = s end return t', '=hole');
	echo "converted\n";
} catch (MemoryLimitError) {
	echo "refused\n";
}

$growth = memory_get_peak_usage() - $before;
echo $growth <= $budget * 1.25 ? "peak within budget\n" : "peak over budget: {$growth} against {$budget}\n";

// 2. Unlimited sandbox: the conversion is refused instead of a fatal.
unset($sandbox);
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 0, cpuSeconds: 30.0, wallClockSeconds: 60.0)));

try {
	(void) $sandbox->eval('local s = {[0] = 0} for i = 1, 1000000 do s[i] = i end return s', '=big');
	echo "converted\n";
} catch (MemoryLimitError) {
	echo "refused\n";
}

var_dump($sandbox->eval('return 5')[0]);

?>
--EXPECT--
refused
peak within budget
refused
int(5)
