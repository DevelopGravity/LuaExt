--TEST--
Output the script prints stops at PHP's memory_limit instead of ending the process
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// USE_ZEND_ALLOC=0 turns memory_limit into a dead letter, so nothing here would
// be refused.
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=64M
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// memoryBytes and outputBytes both sit above what the host has left, which is a
// legitimate configuration while the Lua heap lives on malloc. The output buffer
// is ZendMM memory, so the host's own limit has to refuse it before the engine
// does -- the engine's answer is a fatal that ends the process. The loop is
// bounded by outputBytes and a wall-clock deadline, so it ends by itself if the
// refusal never comes.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
	memoryBytes: 256 * 1024 * 1024,
	outputBytes: 128 * 1024 * 1024,
	wallClockSeconds: 20.0,
)));

try {
	(void) $sandbox->eval('local line = ("x"):rep(1000) while true do print(line) end');
	echo "NO REFUSAL\n";
} catch (MemoryLimitError $error) {
	echo get_class($error), "\n";
}

echo "host survived\n";

// What was written before the refusal is still readable, and the sandbox works.
$taken = $sandbox->takeOutput();
var_dump(strlen($taken) > 1024 * 1024);
var_dump(strlen($taken) % 1001);
var_dump($sandbox->eval('return 1 + 1'));

$sandbox->close();

?>
--EXPECT--
DevelopGravity\LuaExt\Exception\MemoryLimitError
host survived
bool(true)
int(0)
array(1) {
  [0]=>
  int(2)
}
