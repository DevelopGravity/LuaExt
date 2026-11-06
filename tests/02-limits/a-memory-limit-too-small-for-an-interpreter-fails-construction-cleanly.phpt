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
// Sweeping the limit walks the refusal through every allocation the state
// makes while it is built.

$built = 0;
$refused = 0;
$unexpected = [];

$limits = array_merge(range(0, 400, 1), range(400, 65536, 61));

foreach ($limits as $memoryBytes) {
	try {
		$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: $memoryBytes)));
		$built++;
		$sandbox->close();
	} catch (MemoryLimitError) {
		$refused++;
	} catch (Throwable $thrown) {
		$unexpected[$thrown::class] = ($unexpected[$thrown::class] ?? 0) + 1;
	}
}

printf("some limit was refused: %s\n", $refused > 0 ? 'yes' : 'no');
printf("some limit was large enough: %s\n", $built > 0 ? 'yes' : 'no');
printf("every limit was built or refused: %s\n", $built + $refused === count($limits) ? 'yes' : 'no');
printf("unexpected: %s\n", json_encode($unexpected));

?>
--EXPECT--
some limit was refused: yes
some limit was large enough: yes
every limit was built or refused: yes
unexpected: []
