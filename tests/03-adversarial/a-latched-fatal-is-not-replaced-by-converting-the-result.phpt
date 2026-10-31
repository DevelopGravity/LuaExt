--TEST--
A fatal latched by the end-of-call sweep is reported as itself, whatever the script returns
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php
declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The breach happens in a swept coroutine's <close> handler, after the chunk
// has already returned, so lua_pcall reports LUA_OK and only the latch knows.
// The call's results must then never be converted: a result that cannot cross
// the boundary would otherwise throw ConversionError over the latched fatal,
// letting the script pick the class the host sees.
$sweep = 'local co = coroutine.create(function()
	local guard <close> = setmetatable({}, {__close = function() %s end})
	coroutine.yield()
end) coroutine.resume(co) ';

$returns = [
	'thread' => 'return coroutine.create(print)',
	'cycle'  => 'local t = {} t.t = t return t',
	'deep'   => 'local t = {} local c = t for i = 1, 5000 do c.n = {} c = c.n end return t',
	'plain'  => 'return "plain"',
];
$breaches = [
	'host'   => [new SandboxConfig(), 'host.fail()'],
	'memory' => [new SandboxConfig(limits: (new Limits())->with(memoryBytes: 4 * 1024 * 1024)), 'local s = {} for i = 1, 1e7 do s[i] = {} end'],
];

$hostFailure = new LogicException('the host gave up');

foreach ($breaches as $breachLabel => [$config, $breach]) {
	foreach ($returns as $returnLabel => $tail) {
		$sandbox = new Sandbox($config);
		$sandbox->registerLibrary('host', ['fail' => static function () use ($hostFailure): never {
			throw $hostFailure;
		}]);
		try {
			(void)$sandbox->eval(sprintf($sweep, $breach) . $tail, '=attack');
			printf("%-6s %-6s => RETURNED\n", $breachLabel, $returnLabel);
		} catch (Throwable $error) {
			$identity = $error === $hostFailure ? ' (the host\'s own object)' : '';
			$previous = $error->getPrevious() === null ? '' : ' over ' . get_class($error->getPrevious());
			printf("%-6s %-6s => %s%s%s\n", $breachLabel, $returnLabel, get_class($error), $identity, $previous);
		}
		$sandbox->close();
	}
}
?>
--EXPECT--
host   thread => LogicException (the host's own object)
host   cycle  => LogicException (the host's own object)
host   deep   => LogicException (the host's own object)
host   plain  => LogicException (the host's own object)
memory thread => DevelopGravity\LuaExt\Exception\MemoryLimitError
memory cycle  => DevelopGravity\LuaExt\Exception\MemoryLimitError
memory deep   => DevelopGravity\LuaExt\Exception\MemoryLimitError
memory plain  => DevelopGravity\LuaExt\Exception\MemoryLimitError
