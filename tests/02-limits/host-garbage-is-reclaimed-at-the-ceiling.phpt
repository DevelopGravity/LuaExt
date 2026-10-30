--TEST--
Garbage left by host work is reclaimed at the memory ceiling instead of tripping it
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The 1 MiB strings a loop of setGlobal() replaces are garbage the collector
 * must keep reclaiming between host calls: 300 MiB of pushes through an 8 MiB
 * limit must not raise MemoryLimitError.
 */
$sandbox = new Sandbox(new SandboxConfig(
	limits: (new Limits())->with(memoryBytes: 8 * 1024 * 1024),
));

for ($i = 0; $i < 300; $i++) {
	$sandbox->setGlobal('big', str_repeat('x', 1 << 20));
}

echo strlen($sandbox->getGlobal('big')) === (1 << 20) ? "ok\n" : "wrong length\n";
$sandbox->close();

?>
--EXPECT--
ok
