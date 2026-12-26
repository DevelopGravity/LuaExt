--TEST--
A file buffer stops at PHP's memory_limit instead of ending the process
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

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// A buffered handle holds the whole file as one ZendMM string. With the memory
// budget and the quota's byte limits lifted past what the host has left, only
// the host's own memory_limit stands in the way, and it has to refuse the
// buffer before the engine's fatal does. Bounded by the file count of blocks
// and a wall-clock deadline, so it ends by itself if the refusal never comes.
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: new MemoryFileSystem(),
	limits: new Limits(memoryBytes: 256 * 1024 * 1024, wallClockSeconds: 20.0),
	vfsQuota: new VfsQuota(maxFileBytes: 0, maxTotalBytes: 0),
));

try {
	(void) $sandbox->eval(<<<'LUA'
		local block = ("x"):rep(1024 * 1024)
		local file = io.open("/big.bin", "w")

		for _ = 1, 200 do
			file:write(block)
		end

		file:close()
	LUA, '=grow');
	echo "NO REFUSAL\n";
} catch (MemoryLimitError $error) {
	echo get_class($error), "\n";
}

echo "host survived\n";

var_dump($sandbox->eval('return 1 + 1'));

$sandbox->close();

// A read of a file the host already holds is not a new allocation: the buffer
// shares the host's string, so it opens even with the host close to its limit.
$small = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true),
	filesystem: new MemoryFileSystem(['/held.bin' => str_repeat('h', 1024 * 1024)]),
	limits: new Limits(memoryBytes: 256 * 1024 * 1024),
	vfsQuota: new VfsQuota(maxFileBytes: 0, maxTotalBytes: 0),
));

var_dump($small->eval('local f = io.open("/held.bin", "r") local n = #f:read("a") f:close() return n'));

$small->close();

?>
--EXPECT--
DevelopGravity\LuaExt\Exception\MemoryLimitError
host survived
array(1) {
  [0]=>
  int(2)
}
array(1) {
  [0]=>
  int(1048576)
}
