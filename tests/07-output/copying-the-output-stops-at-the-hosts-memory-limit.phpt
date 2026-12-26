--TEST--
getOutput() refuses a copy PHP's memory_limit cannot take, and takeOutput() still hands the bytes over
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

// getOutput() copies a buffer the script sized, while the buffer is still held.
// With the host nearly out of memory the copy has to be refused as an error the
// host can catch, not attempted.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
	memoryBytes: 256 * 1024 * 1024,
	outputBytes: 32 * 1024 * 1024,
	wallClockSeconds: 20.0,
)));

(void) $sandbox->eval('local line = ("x"):rep(1024) for _ = 1, 12 * 1024 do print(line) end');

$length = $sandbox->stats()->outputBytes;
var_dump($length > 12 * 1024 * 1024);

// Leave the host room for half of the copy.
$room = 64 * 1024 * 1024 - memory_get_usage(true);
$filler = str_repeat('h', max(0, $room - intdiv($length, 2)));

try {
	$copy = $sandbox->getOutput();
	echo "COPIED\n";
} catch (MemoryLimitError $error) {
	echo get_class($error), "\n";
}

unset($filler);

// Nothing was lost by the refusal.
$copy = $sandbox->getOutput();
var_dump(strlen($copy) === $length);
unset($copy);

$taken = $sandbox->takeOutput();
var_dump(strlen($taken) === $length);
var_dump($sandbox->eval('return 1 + 1'));

$sandbox->close();

?>
--EXPECT--
bool(true)
DevelopGravity\LuaExt\Exception\MemoryLimitError
bool(true)
bool(true)
array(1) {
  [0]=>
  int(2)
}
