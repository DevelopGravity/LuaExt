--TEST--
Errors a script keeps, with long messages, are billed for the messages they carry and end at the memory limit
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A refused io.open mode raises an error whose message repeats the mode (up to
// the 512 bytes the extension formats), and the message is held in persistent
// memory outside the Lua heap. A script that keeps the errors must pay for what
// they carry: without the bill each costs the budget about a hundred bytes of
// heap and the host five hundred it never hears of, so a 4 MiB sandbox would
// pin tens of megabytes.
//
// The size of the process is measured on purpose, next to what the sandbox bills:
// this is the test that notices memory per error that is never billed at all.
function residentKiB(): int
{
	return (int) trim((string) shell_exec('ps -o rss= -p ' . getmypid()));
}

$memoryBytes = 4 * 1024 * 1024;
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(vfs: true),
	limits: new Limits(memoryBytes: $memoryBytes, cpuSeconds: 30.0),
	filesystem: new MemoryFileSystem(),
));

$before = residentKiB();

try {
	(void) $sandbox->eval(
		'kept = {} n = 0 local mode = string.rep("m", 600) '
		. 'for i = 1, 1000000 do local ok, err = pcall(io.open, "/f", mode) kept[i] = err n = i end',
	);
	$outcome = 'finished';
} catch (MemoryLimitError) {
	$outcome = 'MemoryLimitError';
}

$kept = $sandbox->eval('return n')[0];
$growthKiB = residentKiB() - $before;

printf("outcome: %s\n", $outcome);
printf("kept under 8000 errors: %s\n", var_export($kept < 8000, true));
printf("process growth under 4 times memoryBytes: %s\n", var_export($growthKiB * 1024 < 4 * $memoryBytes, true));

$sandbox->close();

?>
--EXPECT--
outcome: MemoryLimitError
kept under 8000 errors: true
process growth under 4 times memoryBytes: true
