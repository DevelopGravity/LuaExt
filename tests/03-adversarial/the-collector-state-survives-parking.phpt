--TEST--
Parking the collector between host calls does not change what a script sees of it
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * Finalisers are deferred between calls without touching the collector's own
 * state. A script that never touched it must see it running, and a script that
 * stopped it must see it still stopped.
 */
function hostChurn(Sandbox $sandbox): void
{
	for ($i = 0; $i < 50; $i++) {
		$sandbox->setGlobal('slot', str_repeat('x', 128) . $i);
		(void) $sandbox->getGlobal('slot');
		(void) $sandbox->eval('return ' . $i);
	}
}

$default = new Sandbox();
hostChurn($default);
var_dump($default->eval('return collectgarbage("isrunning")')[0]);
var_dump($default->eval('return collectgarbage("count") > 0')[0]);
$default->close();

$stopper = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(gcControl: true),
));
(void) $stopper->eval('collectgarbage("stop")');
hostChurn($stopper);
var_dump($stopper->eval('return collectgarbage("isrunning")')[0]);
(void) $stopper->eval('collectgarbage("restart")');
hostChurn($stopper);
var_dump($stopper->eval('return collectgarbage("isrunning")')[0]);
$stopper->close();

?>
--EXPECT--
bool(true)
bool(true)
bool(false)
bool(true)
