--TEST--
A memory limit too small to build the interpreter fails construction with MemoryLimitError, never a crash
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--ENV--
MallocScribble=1
MallocPreScribble=1
MALLOC_PERTURB_=165
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A refused allocation raises Lua's out-of-memory error, and the extension
// latches it on the sandbox the state belongs to. While lua_newstate is still
// building the interpreter the state has no sandbox attached yet, so that
// latch must find an empty slot and stand down. The slot is allocator memory,
// not zeroed by Lua, so the allocator is told to fill fresh blocks with a
// pattern (MallocScribble and MALLOC_PERTURB_): a slot that was read before
// being initialised then holds a wild pointer instead of luck-of-the-heap zero.
//
// A build without the zeroed slot is only caught where the platform allocator
// honours those variables (macOS and glibc do; Windows and musl do not).
//
// The limit is walked up from 1 byte, one byte at a time, until the first
// construction succeeds. 0 is unlimited, so it is never part of the sweep.
// Each step moves the refusal to the next allocation the state makes while it
// is built, so every point at which building can be refused is visited.

const CEILING = 1 << 20;

$refused = 0;
$firstBuilt = null;
$unexpected = [];

for ($memoryBytes = 1; $memoryBytes <= CEILING; $memoryBytes++) {
	try {
		$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: $memoryBytes)));
		$sandbox->close();
		$firstBuilt = $memoryBytes;

		break;
	} catch (MemoryLimitError) {
		$refused++;
	} catch (Throwable $thrown) {
		$unexpected[$thrown::class] = ($unexpected[$thrown::class] ?? 0) + 1;
	}
}

printf("some limit was refused: %s\n", $refused > 0 ? 'yes' : 'no');
printf("a large enough limit was found: %s\n", $firstBuilt !== null ? 'yes' : 'no');
printf("every refusal was a MemoryLimitError: %s\n", $unexpected === [] ? 'yes' : 'no');

?>
--EXPECT--
some limit was refused: yes
a large enough limit was found: yes
every refusal was a MemoryLimitError: yes
