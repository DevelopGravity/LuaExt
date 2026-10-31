--TEST--
A refused allocation is still a MemoryLimitError at every protected call, and leaves nothing stale behind
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Lua raises LUA_ERRMEM itself, carrying its own preallocated string, so the
// extension never produces the error value and cannot mark it. When a <close>
// handler's error replaces it during the unwind, what reaches a protected call
// is an ordinary string with an ordinary status. The breach has to be known from
// the sandbox, not from the value.

$hog = 'local t = {} for i = 1, 1e7 do t[i] = i end';

$prelude = 'local function swallow(f) return pcall(function()
	local guard <close> = setmetatable({}, {__close = function() error("REPLACED", 0) end})
	f()
end) end ';

$routes = [
	'top-level close' => 'local guard <close> = setmetatable({}, {__close = function() error("REPLACED", 0) end}) HOG',
	'pcall' => 'local outcome = swallow(function() HOG end)',
	'outer pcall' => 'local outcome = pcall(swallow, function() HOG end)',
	'resume' => 'local outcome = coroutine.resume(coroutine.create(swallow), function() HOG end)',
	'wrap' => 'local outcome = pcall(coroutine.wrap(swallow), function() HOG end)',
];

function constrained(): Sandbox
{
	return new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 1024 * 1024)));
}

function attempt(Sandbox $sandbox, string $label, string $code): void
{
	try {
		(void) $sandbox->eval($code, '=attack');
		printf("%-15s => ESCAPED\n", $label);
	} catch (Throwable $error) {
		printf("%-15s => %s\n", $label, (new ReflectionClass($error))->getShortName());
	}
}

foreach ($routes as $label => $route) {
	$sandbox = constrained();
	attempt($sandbox, $label, $prelude . str_replace('HOG', $hog, $route));
	$sandbox->close();
}

// The same sandbox must be usable after a delivered memory fatal: nothing stale.
$reused = constrained();
attempt($reused, 'pcall', $prelude . str_replace('HOG', $hog, $routes['pcall']));
echo $reused->eval('return 1 + 1', '=after')[0], "\n";
$reused->close();

// A finaliser still pending when the sandbox is closed right after the fatal
// must take the warning path at teardown, not throw out of lua_close.
$pending = constrained();
attempt($pending, 'pending', 'setmetatable({}, {__gc = function() end}) ' . $prelude . str_replace('HOG', $hog, $routes['pcall']));
$pending->close();
echo "closed\n";

?>
--EXPECT--
top-level close => MemoryLimitError
pcall           => MemoryLimitError
outer pcall     => MemoryLimitError
resume          => MemoryLimitError
wrap            => MemoryLimitError
pcall           => MemoryLimitError
2
pending         => MemoryLimitError
closed
