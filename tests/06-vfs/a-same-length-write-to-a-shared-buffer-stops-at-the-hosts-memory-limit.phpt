--TEST--
A write that changes no length still asks PHP's memory_limit for the copy a shared file buffer needs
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
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// An opened file's buffer is the very string the backend returned, shared with
// it. Overwriting a byte in place makes the engine copy the whole string first,
// whether or not the length changes, and that copy is ZendMM memory sized by the
// file. Default limits except the file ceilings, which an 8 MiB file needs.
$files = ['/f' => str_repeat('a', 8 * 1024 * 1024)];
$backend = new MemoryFileSystem($files);

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
	vfsQuota: new VfsQuota(maxFileBytes: 16 * 1024 * 1024, maxTotalBytes: 16 * 1024 * 1024),
));

$script = <<<'LUA'
	local file = io.open("/f", "r+")
	file:write("Z")
	file:close()
	return 1
LUA;

$room = 64 * 1024 * 1024 - memory_get_usage(true);
$filler = str_repeat('h', max(0, $room - 5 * 1024 * 1024));

try {
	(void) $sandbox->eval($script, '=overwrite');
	echo "NO REFUSAL\n";
} catch (MemoryLimitError) {
	echo "MemoryLimitError\n";
}

echo "host survived\n";

// The refusal changed nothing: the backend still holds the original bytes.
var_dump($backend->files['/f'][0]);

unset($filler);

var_dump($sandbox->eval($script, '=overwrite')[0]);
var_dump($backend->files['/f'][0]);
var_dump(strlen($backend->files['/f']));

$sandbox->close();

?>
--EXPECT--
MemoryLimitError
host survived
string(1) "a"
int(1)
string(1) "Z"
int(8388608)
