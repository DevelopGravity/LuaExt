--TEST--
A coroutine may close itself from plain code, inside pcall and in a close handler
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$sandbox = new Sandbox(new SandboxConfig());

$bodies = [
	'plain' => 'coroutine.close()',
	'pcall' => 'pcall(function() coroutine.close() end)',
	'close handler' => 'local guard <close> = setmetatable({}, {__close = function() coroutine.close() end})',
];

foreach ($bodies as $label => $body) {
	$result = $sandbox->eval(<<<LUA
		local body = function() $body end
		local co = coroutine.create(body)
		local resumed = {coroutine.resume(co)}
		local wrapped = {pcall(coroutine.wrap(function() $body end))}
		return #resumed, resumed[1], coroutine.status(co), #wrapped, wrapped[1]
	LUA);
	echo str_pad($label, 14), json_encode($result), "\n";
}

$sandbox->close();

?>
--EXPECT--
plain         [1,true,"dead",1,true]
pcall         [1,true,"dead",1,true]
close handler [1,true,"dead",1,true]
