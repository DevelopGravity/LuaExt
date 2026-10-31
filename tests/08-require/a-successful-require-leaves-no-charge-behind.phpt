--TEST--
A require() that finds its module leaves no path or source charge behind once the module is loaded
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The path box and the reply box a successful search builds used to be popped
// from the stack with their memoryBytes charge still on them, which only the
// box's __gc ever returned -- and an emergency collection does not run it.
// Clearing package.loaded and requiring again therefore piled charges up.
$name = str_repeat('a', 100);
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(require: true, vfs: true, gcControl: true),
	filesystem: new MemoryFileSystem(["/{$name}.lua" => 'return 1']),
	limits: new Limits(maxModules: 0),
));

// Charges held by boxes are in memoryBytes but not in the Lua heap's own count,
// so the gap between the two is exactly what the boxes still hold. The
// collector is stopped: a collection would run the box finalisers and hide it.
$measure = static function () use ($sandbox): float {
	$count = $sandbox->eval('return collectgarbage("count")');

	return $sandbox->stats()->memoryBytes - $count[0] * 1024;
};

$before = $measure();

(void) $sandbox->eval(
	'collectgarbage("stop") for i = 1, 2000 do package.loaded["' . $name . '"] = nil require("' . $name . '") end return 0',
);

var_dump($measure() - $before < 4096);

$sandbox->close();
?>
--EXPECT--
bool(true)
