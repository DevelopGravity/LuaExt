--TEST--
A refusal for memory names PHP's memory_limit or the sandbox's budget, whichever said no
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

// Two limits can refuse the same request, and an error that blames the wrong one
// sends the host tuning the wrong knob: "does not fit in the sandbox's memory
// budget" with the budget almost unused.

/** Allocate so that `$left` bytes remain below memory_limit. */
function leave_room(int $left): string
{
	return str_repeat('h', max(0, 64 * 1024 * 1024 - memory_get_usage(true) - $left));
}

function message_of(Sandbox $sandbox, string $script): string
{
	try {
		(void) $sandbox->eval($script, '=refused');
	} catch (MemoryLimitError $error) {
		return $error->getMessage();
	}

	return 'NOT REFUSED';
}

$capabilities = (new Capabilities())->with(vfs: true, vfsWrite: true);

// The sandbox's own budget refuses: nothing is close to PHP's limit.
$tight = new Sandbox(new SandboxConfig(
	capabilities: $capabilities,
	filesystem: new MemoryFileSystem(['/big' => str_repeat('b', 2 * 1024 * 1024)]),
	limits: new Limits(memoryBytes: 700000, outputBytes: 0),
	vfsQuota: new VfsQuota(maxFileBytes: 0),
));

echo "print:   ", message_of($tight, 'local line = ("y"):rep(300000) print(line) print(line) print(line)'), "\n";
echo "io.open: ", message_of($tight, 'io.open("/big", "r")'), "\n";
$tight->close();

// PHP's limit refuses: the budget is generous.
$roomy = new Sandbox(new SandboxConfig(
	capabilities: $capabilities,
	filesystem: new MemoryFileSystem(),
	limits: new Limits(memoryBytes: 256 * 1024 * 1024, outputBytes: 0, wallClockSeconds: 30.0),
	vfsQuota: new VfsQuota(maxFileBytes: 0, maxTotalBytes: 0),
));

echo "print:   ", message_of($roomy, 'local line = ("x"):rep(1000) while true do print(line) end'), "\n";
(void) $roomy->takeOutput();

echo "write:   ", message_of($roomy, <<<'LUA'
	local block = ("x"):rep(1024 * 1024)
	local file = io.open("/grow", "w")
	for _ = 1, 100 do file:write(block) end
LUA), "\n";

$filler = leave_room(1024 * 1024);
echo "io.open: ", message_of($roomy, 'io.open("/small", "w")'), "\n";
unset($filler);

$roomy->close();

?>
--EXPECTF--
print:   The output does not fit in the sandbox's memory budget
io.open: Buffering %d more byte(s) of file data does not fit in the sandbox's memory budget
print:   The output does not fit in PHP's memory_limit
write:   Buffering %d more byte(s) of file data does not fit in PHP's memory_limit
io.open: Holding %d more byte(s) for the filesystem does not fit in PHP's memory_limit
