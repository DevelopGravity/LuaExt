--TEST--
The copy handed to an output callback is checked against memory_limit where it is made, and a refusal leaves the bytes owed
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
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A flush copies what it hands the callback, and that copy is ZendMM memory the
// script sized. It is asked of memory_limit at the copy, before anything is
// consumed; the flush cannot raise into Lua itself, so a refusal comes back the
// way a throwing callback does and every pending byte stays owed.

/** Allocate so that `$left` bytes remain below memory_limit. */
function leave_room(int $left): string
{
	return str_repeat('h', max(0, 64 * 1024 * 1024 - memory_get_usage(true) - $left));
}

$limits = new Limits(
	memoryBytes: 256 * 1024 * 1024,
	outputBytes: 256 * 1024 * 1024,
	cpuSeconds: 60.0,
	wallClockSeconds: 60.0,
);

// 1. A write into capacity an earlier write left, with the host short of room:
// the buffer does not grow and everything pending goes to the callback, which
// needs no copy because the buffer itself is handed over. Delivered in full.
$received = 0;
$sandbox = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStderr) use (&$received): void {
		$received += strlen($chunk);
	},
	outputChunkBytes: 0,
	limits: $limits,
));

$filler = null;
$sandbox->registerLibrary('host', [
	'squeeze' => static function () use (&$filler): void {
		$filler = leave_room(8 * 1024 * 1024);
	},
]);

(void) $sandbox->eval('local big = ("x"):rep(12 * 1024 * 1024) print(big) host.squeeze() print(big)', '=second');
$filler = null;
var_dump($received === 2 * (12 * 1024 * 1024 + 1));

// A 30 MiB write needs a 32 MiB buffer and no copy of it.
$received = 0;
(void) $sandbox->eval('print(("x"):rep(30 * 1024 * 1024))', '=large');
var_dump($received);

$sandbox->close();

// 2. A callback that keeps what it is given, with the default chunk size: the
// copies pile up in host memory until one cannot be made. The refusal comes back
// as the error a throwing callback would, getOutput() refuses the same way while
// the host is still short of room, and no byte is lost: once the kept chunks are
// gone the rest is delivered.
$kept = [];
$total = 0;
$keeper = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStderr) use (&$kept, &$total): void {
		$kept[] = $chunk;
		$total += strlen($chunk);
	},
	limits: $limits,
));

try {
	(void) $keeper->eval('local big = ("y"):rep(6 * 1024 * 1024) for _ = 1, 40 do print(big) end', '=keeper');
	echo "2: NO REFUSAL\n";
} catch (MemoryLimitError) {
	echo "2: MemoryLimitError\n";
}

try {
	$keeper->getOutput();
	echo "2: getOutput NO REFUSAL\n";
} catch (MemoryLimitError) {
	echo "2: getOutput MemoryLimitError\n";
}

$kept = [];
var_dump($keeper->getOutput());
var_dump($total === $keeper->stats()->outputBytes);
$keeper->close();

// 3. A large write handed over in small chunks needs only a chunk at a time, so
// it is delivered in full.
$delivered = 0;
$streamed = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStderr) use (&$delivered): void {
		$delivered += strlen($chunk);
	},
	outputChunkBytes: 8192,
	limits: $limits,
));

(void) $streamed->eval('print(("z"):rep(30 * 1024 * 1024))', '=streamed');
$streamed->close();
var_dump($delivered);

?>
--EXPECT--
bool(true)
int(31457281)
2: MemoryLimitError
2: getOutput MemoryLimitError
string(0) ""
bool(true)
int(31457281)
