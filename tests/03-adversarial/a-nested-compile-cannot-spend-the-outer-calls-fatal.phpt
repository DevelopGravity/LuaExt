--TEST--
A host compile, validate or compileBinary of bad code, run from a <close> handler during a fatal unwind, neither receives nor consumes the outer call's latched fatal
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
luaext.allow_raw_bytecode=1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OverflowBehavior;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The outer script trips a fatal. Its <close> handler calls a host function that
// compiles, validates or compiles-binary a chunk that does not parse, inside
// try/catch, and then replaces the error in flight. The latch belongs to the call
// that raised it. The nested parse must report its own SyntaxError (or
// valid=false), the outer call must still end in its original class, and the
// script must never reach the line after its pcall. The good-code rows pin that
// a nested parse which succeeds leaves the latch alone as well, and the "none"
// rows pin that a nested parse in a call that did NOT breach changes nothing.

$capabilities = (new Capabilities())->with(loadBytecode: true);
$limits = static fn (array $with): Limits => (new Limits())->with(...$with);
$shortName = static fn (object $value): string => (new ReflectionClass($value))->getShortName();

$attacks = [
	'feature' => [new SandboxConfig(capabilities: $capabilities), 'string.dump(function() end)'],
	'memory' => [new SandboxConfig(capabilities: $capabilities, limits: $limits(['memoryBytes' => 4 * 1024 * 1024])), '_G.big = {} for i = 1, 1e9 do _G.big[i] = string.rep("x", 1000) end'],
	'output' => [new SandboxConfig(capabilities: $capabilities, limits: $limits(['outputBytes' => 16, 'outputOverflow' => OverflowBehavior::Fail])), 'print(string.rep("x", 100))'],
	'coroutine' => [new SandboxConfig(capabilities: $capabilities, limits: $limits(['maxLiveCoroutines' => 1])), 'local a = coroutine.create(print) local b = coroutine.create(print)'],
	'host' => [new SandboxConfig(capabilities: $capabilities), 'host.fail()'],
	'none' => [new SandboxConfig(capabilities: $capabilities), 'local unused = 1'],
];

function attempt(string $attack, string $operation, SandboxConfig $config, string $body, Closure $shortName): void
{
	$afters = 0;
	$nested = 'never ran';
	$sandbox = new Sandbox($config);
	$sandbox->registerLibrary('host', [
		'fail' => static function (): never { throw new LogicException('the host broke'); },
		'after' => static function () use (&$afters): void { $afters++; },
		'nested' => static function () use ($sandbox, $operation, &$nested, $shortName): string {
			try {
				$nested = match ($operation) {
					'compile' => 'compiled ' . $shortName($sandbox->compile('this is not lua', '=bad')),
					'compile good' => 'compiled ' . $shortName($sandbox->compile('return 1', '=good')),
					'validate' => 'validate ' . json_encode($sandbox->validate('this is not lua', '=bad')->valid),
					'validate good' => 'validate ' . json_encode($sandbox->validate('return 1', '=good')->valid),
					'compileBinary' => 'compiled ' . $shortName($sandbox->compileBinary("\x1bLua\x55 garbage", '=bad')),
				};
			} catch (Throwable $error) {
				$nested = $shortName($error);
			}

			return 'x';
		},
	]);

	$lua = 'local ok, e = pcall(function()
		local g <close> = setmetatable({}, {__close = function()
			_G.big = nil collectgarbage("collect")
			host.nested()
			error("REPLACED", 0)
		end})
		' . $body . '
	end) host.after() return "SURVIVED", tostring(ok), tostring(e)';

	try {
		$result = $sandbox->eval($lua, '=outer');
		printf("%-9s %-14s => RETURNED %s, nested %s, script ran on %d times\n", $attack, $operation, json_encode($result), $nested, $afters);
	} catch (Throwable $error) {
		printf("%-9s %-14s => %s, nested %s, script ran on %d times\n", $attack, $operation, $shortName($error), $nested, $afters);
	}

	$sandbox->close();
}

foreach ($attacks as $attack => [$config, $body]) {
	foreach (['compile', 'validate', 'compileBinary', 'compile good', 'validate good'] as $operation) {
		attempt($attack, $operation, $config, $body, $shortName);
	}
}

?>
--EXPECT--
feature   compile        => FeatureNotGrantedError, nested SyntaxError, script ran on 0 times
feature   validate       => FeatureNotGrantedError, nested validate false, script ran on 0 times
feature   compileBinary  => FeatureNotGrantedError, nested SyntaxError, script ran on 0 times
feature   compile good   => FeatureNotGrantedError, nested compiled LuaFunction, script ran on 0 times
feature   validate good  => FeatureNotGrantedError, nested validate true, script ran on 0 times
memory    compile        => MemoryLimitError, nested SyntaxError, script ran on 0 times
memory    validate       => MemoryLimitError, nested validate false, script ran on 0 times
memory    compileBinary  => MemoryLimitError, nested SyntaxError, script ran on 0 times
memory    compile good   => MemoryLimitError, nested compiled LuaFunction, script ran on 0 times
memory    validate good  => MemoryLimitError, nested validate true, script ran on 0 times
output    compile        => OutputLimitError, nested SyntaxError, script ran on 0 times
output    validate       => OutputLimitError, nested validate false, script ran on 0 times
output    compileBinary  => OutputLimitError, nested SyntaxError, script ran on 0 times
output    compile good   => OutputLimitError, nested compiled LuaFunction, script ran on 0 times
output    validate good  => OutputLimitError, nested validate true, script ran on 0 times
coroutine compile        => CoroutineLimitError, nested SyntaxError, script ran on 0 times
coroutine validate       => CoroutineLimitError, nested validate false, script ran on 0 times
coroutine compileBinary  => CoroutineLimitError, nested SyntaxError, script ran on 0 times
coroutine compile good   => CoroutineLimitError, nested compiled LuaFunction, script ran on 0 times
coroutine validate good  => CoroutineLimitError, nested validate true, script ran on 0 times
host      compile        => LogicException, nested SyntaxError, script ran on 0 times
host      validate       => LogicException, nested validate false, script ran on 0 times
host      compileBinary  => LogicException, nested SyntaxError, script ran on 0 times
host      compile good   => LogicException, nested compiled LuaFunction, script ran on 0 times
host      validate good  => LogicException, nested validate true, script ran on 0 times
none      compile        => RETURNED ["SURVIVED","false","REPLACED"], nested SyntaxError, script ran on 1 times
none      validate       => RETURNED ["SURVIVED","false","REPLACED"], nested validate false, script ran on 1 times
none      compileBinary  => RETURNED ["SURVIVED","false","REPLACED"], nested SyntaxError, script ran on 1 times
none      compile good   => RETURNED ["SURVIVED","false","REPLACED"], nested compiled LuaFunction, script ran on 1 times
none      validate good  => RETURNED ["SURVIVED","false","REPLACED"], nested validate true, script ran on 1 times
