--TEST--
A sandbox that a WeakReference or a WeakMap points at is freed, and the reference is cleared once
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A debug PHP asserts if the engine is asked to clear the weak references of one object twice.

$sandbox = new Sandbox(new SandboxConfig());
$reference = WeakReference::create($sandbox);
$map = new WeakMap();
$map[$sandbox] = 'tag';
echo 'alive: ', json_encode($reference->get() === $sandbox), ', map: ', count($map), "\n";

$sandbox = null;
echo 'freed: ', json_encode($reference->get() === null), ', map: ', count($map), "\n";

// The same when the sandbox has been used and closed first.
$sandbox = new Sandbox(new SandboxConfig());
(void) $sandbox->eval('return 1');
$sandbox->close();
$reference = WeakReference::create($sandbox);
$sandbox = null;
echo 'freed after close: ', json_encode($reference->get() === null), "\n";
?>
--EXPECT--
alive: true, map: 1
freed: true, map: 0
freed after close: true
