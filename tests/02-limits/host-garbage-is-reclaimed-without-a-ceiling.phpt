--TEST--
Garbage left by host work stays bounded when no memory ceiling exists
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * With memoryBytes: null nothing ever fails an allocation, so there is no
 * emergency collection to rescue a host loop. The collector itself has to keep
 * running between calls (only finalisers are deferred), or 400 replaced 1 MiB
 * strings sit in the heap at once.
 */
$sandbox = new Sandbox(new SandboxConfig(
	limits: (new Limits())->with(memoryBytes: null),
));

for ($i = 0; $i < 400; $i++) {
	$sandbox->setGlobal('big', str_repeat('x', 1 << 20));
}

$peakMebibytes = $sandbox->stats()->peakMemoryBytes / (1 << 20);
echo $peakMebibytes < 100 ? "bounded\n" : "unbounded: {$peakMebibytes} MiB\n";
$sandbox->close();

?>
--EXPECT--
bounded
