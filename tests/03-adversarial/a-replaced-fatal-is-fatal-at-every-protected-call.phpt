--TEST--
A fatal that a <close> handler's error replaced is still fatal at pcall, xpcall, resume, wrap and load
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OverflowBehavior;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// swallow() is the whole attack: the fatal is raised inside the protected call,
// the <close> handler's error replaces it during the unwind, and what reaches
// luaext_baselib_finish is an ordinary string with an ordinary status. The
// boundary has to know from the SANDBOX that a breach happened, not from the
// value. The same shape is then pushed through every other boundary.
//
// Reaching the host with the right class is not enough: the end-of-call latch
// delivery already guarantees that. What the boundary must also guarantee is
// that no script code runs after the swallowing call, so every route is followed
// by host.after(), and the count of times it ran is part of each row.

$prelude = 'local function swallow(f) return pcall(function()
	local guard <close> = setmetatable({}, {__close = function() error("REPLACED", 0) end})
	f()
end) end ';

$capabilities = (new Capabilities())->with(compileAtRuntime: true);
$limits = static fn (array $with): Limits => (new Limits())->with(...$with);

$attacks = [
	'feature' => [new SandboxConfig(capabilities: $capabilities), 'string.dump(function() end)'],
	'output' => [new SandboxConfig(capabilities: $capabilities, limits: $limits(['outputBytes' => 16, 'outputOverflow' => OverflowBehavior::Fail])), 'print(string.rep("x", 100))'],
	'coroutine' => [new SandboxConfig(capabilities: $capabilities, limits: $limits(['maxLiveCoroutines' => 1])), 'local a = coroutine.create(print) local b = coroutine.create(print)'],
	'host' => [new SandboxConfig(capabilities: $capabilities), 'host.fail()'],
];

$routes = [
	'pcall' => 'local outcome = swallow(F)',
	'outer pcall' => 'local outcome = pcall(swallow, F)',
	'xpcall' => 'local outcome = xpcall(swallow, function() host.mark() return "handled" end, F)',
	'resume' => 'local outcome = coroutine.resume(coroutine.create(swallow), F)',
	'wrap' => 'local outcome = pcall(coroutine.wrap(swallow), F)',
	'load reader' => 'local outcome = load(function() swallow(F) return nil end)',
];

function attempt(string $attack, string $route, SandboxConfig $config, string $body, string $routeCode, string $prelude): void
{
	$marks = 0;
	$afters = 0;
	$sandbox = new Sandbox($config);
	$sandbox->registerLibrary('host', [
		'fail' => static function (): never { throw new LogicException('the host broke'); },
		'mark' => static function () use (&$marks): void { $marks++; },
		'after' => static function () use (&$afters): void { $afters++; },
	]);

	try {
		$result = $sandbox->eval($prelude . 'local F = function() ' . $body . ' end ' . $routeCode . ' host.after() return outcome', '=attack');
		printf("%-9s %-12s => ESCAPED %s\n", $attack, $route, json_encode($result));
	} catch (Throwable $error) {
		printf("%-9s %-12s => %s, script ran on %d times%s\n", $attack, $route, (new ReflectionClass($error))->getShortName(),
			$afters, $route === 'xpcall' ? ", handler ran $marks times" : '');
	}

	$sandbox->close();
}

foreach ($attacks as $attack => [$config, $body]) {
	attempt($attack, 'pcall', $config, $body, $routes['pcall'], $prelude);
}

foreach ($routes as $route => $routeCode) {
	if ($route !== 'pcall') {
		attempt('feature', $route, $attacks['feature'][0], $attacks['feature'][1], $routeCode, $prelude);
	}
}

?>
--EXPECT--
feature   pcall        => FeatureNotGrantedError, script ran on 0 times
output    pcall        => OutputLimitError, script ran on 0 times
coroutine pcall        => CoroutineLimitError, script ran on 0 times
host      pcall        => LogicException, script ran on 0 times
feature   outer pcall  => FeatureNotGrantedError, script ran on 0 times
feature   xpcall       => FeatureNotGrantedError, script ran on 0 times, handler ran 0 times
feature   resume       => FeatureNotGrantedError, script ran on 0 times
feature   wrap         => FeatureNotGrantedError, script ran on 0 times
feature   load reader  => FeatureNotGrantedError, script ran on 0 times
