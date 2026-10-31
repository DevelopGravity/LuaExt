--TEST--
After a refused DAG result at a tight memory_limit, later conversions still work
--EXTENSIONS--
luaext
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

// 2^25 visits of small tables: the walk is refused, but the freed bins and pages
// stay cached in ZendMM and pin real usage near memory_limit. The headroom check
// must collect those caches before it refuses anything else.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 0)));

try {
	$result = $sandbox->eval('local t = {} for i = 1, 25 do t = {t, t} end return t', '=dag');
	echo "NOT REFUSED\n";
} catch (MemoryLimitError) {
	echo "dag refused\n";
}

var_dump($sandbox->eval('return 5')[0]);

$fresh = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 0)));
var_dump($fresh->eval('return 5')[0]);

?>
--EXPECT--
dag refused
int(5)
int(5)
