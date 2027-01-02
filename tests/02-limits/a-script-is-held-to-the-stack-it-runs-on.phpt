--TEST--
A script is held to the C stack of the Fiber it runs on, at every stack size
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (!class_exists(Fiber::class)) {
	die('skip Fibers are not available');
}
?>
--INI--
max_execution_time=120
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Every scenario below recurses until Lua ends it. Each one has to finish in a
// Lua error or a result, and the same sandbox has to answer afterwards.

const NESTED_PARENTHESES = 190;
const NESTED_FUNCTIONS = 190;

$resolver = new class implements ModuleResolver {
	public function resolve(string $module, string $requestedBy): ?ModuleSource
	{
		$next = 'm' . ((int) substr($module, 1) + 1);

		return new ModuleSource('return require("' . $next . '")', '=' . $module);
	}
};

// Runs $action at every level of a recursion through pcall, until Lua ends it.
const DESCEND = <<<'LUA'
	local depth = 0
	local function descend()
		depth = depth + 1
		pcall(action)
		pcall(descend)
	end
	descend()
	return depth
	LUA;

/** @return array<string, string> Lua source for each scenario, by name. */
function scenarios(): array
{
	$parentheses = 'return ' . str_repeat('(', NESTED_PARENTHESES) . '1' . str_repeat(')', NESTED_PARENTHESES);
	$functions = 'return ' . str_repeat('function() return ', NESTED_FUNCTIONS) . '1' . str_repeat(' end', NESTED_FUNCTIONS);
	$pattern = str_repeat('a?', 190);

	$scenarios = [
		'gsub' => 'local d = 0 local function f() d = d + 1 return (string.gsub("x", "x", f)) end pcall(f) return d',
		'pcall' => 'local d = 0 local function f() d = d + 1 pcall(f) end f() return d',
		'__index' => 'local d = 0 local t = setmetatable({}, {__index = function(s, k) d = d + 1 return s[k + 1] end}) pcall(function() return t[1] end) return d',
		'__concat' => 'local d = 0 local t = setmetatable({}, {__concat = function(a, b) d = d + 1 return a .. b end}) pcall(function() return t .. "x" end) return d',
		'__tostring' => 'local d = 0 local t = setmetatable({}, {__tostring = function(s) d = d + 1 return tostring(s) end}) pcall(tostring, t) return d',
		'sort' => 'local d = 0 local function f() d = d + 1 table.sort({3, 2, 1}, function(a, b) f() return a < b end) end pcall(f) return d',
		'wrap' => 'local d = 0 local function f() d = d + 1 return coroutine.wrap(f)() end pcall(f) return d',
		'require' => 'local ok = pcall(require, "m1") return ok',
		'compile parentheses' => $parentheses,
		'compile functions' => $functions,
		'host callback' => 'local d = 0 local function f() d = d + 1 return h.call(f) end pcall(f) return d',
	];

	$actions = [
		'load parentheses' => 'return load(' . var_export($parentheses, true) . ')',
		'load functions' => 'return load(' . var_export($functions, true) . ')',
		'pattern' => 'return string.find(string.rep("a", 400), ' . var_export($pattern, true) . ')',
		'os.date' => 'return os.date("%c") .. os.date("!%A %B %d %Y %H:%M:%S")',
		'string.format' => 'return string.format("%-99s|%99.50f|%q", "x", 1 / 3, "y")',
		'os.getenv' => 'return os.getenv("PATH")',
		'xpcall handler' => 'local function handler(m) return select(2, xpcall(error, handler, m)) end return xpcall(error, handler, "e")',
		'xpcall handler through gsub and a pattern' => 'local function handler(m) string.find(string.rep("a", 400), ' . var_export($pattern, true) . ') return (string.gsub("x", "x", function() return select(2, xpcall(error, handler, m)) end)) end return xpcall(error, handler, "e")',
		'close variable' => 'local x <close> = setmetatable({}, {__close = function() end}) error("e")',
		'finaliser' => 'setmetatable({}, {__gc = function() end}) collectgarbage()',
		'table to host' => 'return h.echo(DEEP)',
	];

	foreach ($actions as $name => $action) {
		$scenarios[$name . ' at depth'] = 'local DEEP = {} local c = DEEP for _ = 1, 510 do c.c = {} c = c.c end '
			. 'local action = function() ' . $action . ' end ' . DESCEND;
	}

	return $scenarios;
}

/**
 * The smallest Fiber stack, in KiB, on which PHP runs and a sandbox starts and answers.
 *
 * How much that is differs from build to build (an unoptimised or a sanitizing build has
 * bigger frames, and the margin the sandbox keeps grows with them), so the sizes of this
 * test are taken from it, not written down.
 */
function smallest_working_stack(): int
{
	for ($kibibytes = 64; $kibibytes <= 4096; $kibibytes += 16) {
		ini_set('fiber.stack_size', $kibibytes . 'k');
		$probe = new Fiber(static fn(): array => (new Sandbox())->eval('return 1'));

		try {
			$probe->start();

			if ($probe->getReturn() === [1]) {
				return $kibibytes;
			}
		} catch (Throwable) {
			continue; // PHP itself does not run here, or the sandbox is refused
		}
	}

	throw new LogicException('no Fiber stack up to 4 MiB runs a sandbox');
}

/**
 * Runs every scenario on a Fiber with the given stack size, and says what became of them.
 *
 */
function run_on_stack(string $stackSize, ModuleResolver $resolver): string
{
	ini_set('fiber.stack_size', $stackSize);

	$fiber = new Fiber(static function () use ($resolver): string {
		$sandbox = new Sandbox(new SandboxConfig(
			capabilities: (new Capabilities())->with(compileAtRuntime: true, require: true, osEnv: true, osEnvAllowList: ['PATH'], gcControl: true),
			limits: new Limits(
				memoryBytes: null,
				cpuSeconds: 30.0,
				wallClockSeconds: 60.0,
				maxLiveCoroutines: 1000,
				maxCoroutineDepth: 1000,
				maxCallDepth: 1000,
				maxModules: 1000,
				maxRequireDepth: 1000,
				maxConversionDepth: 512,
			),
			moduleResolver: $resolver,
		));

		$sandbox->registerLibrary('h', [
			'echo' => static fn(mixed $value): mixed => $value,
			'call' => static fn(mixed $function): mixed => $function(),
		]);

		$ended = 0;
		$unusable = [];

		foreach (scenarios() as $name => $code) {
			try {
				if (str_starts_with($name, 'compile ')) {
					(void) $sandbox->compile($code);
				} else {
					(void) $sandbox->eval($code);
				}
			} catch (Throwable) {
				// A refusal is an answer; what matters is that there is one.
			}

			$ended++;

			try {
				if ($sandbox->eval('return 1') !== [1]) {
					$unusable[] = $name;
				}
			} catch (Throwable) {
				$unusable[] = $name;
			}
		}

		return $ended . ' scenarios ended, unusable after: ' . json_encode($unusable);
	});

	$fiber->start();

	return $fiber->getReturn();
}

// The smallest stack on which a sandbox starts, and multiples of it up to the default.
$floor = smallest_working_stack();
$finished = count(scenarios()) . ' scenarios ended, unusable after: []';

foreach ([
	'the smallest working stack' => $floor,
	'half as much again' => $floor * 3 / 2,
	'twice as much' => $floor * 2,
	'four times as much' => $floor * 4,
	'eight times as much' => $floor * 8,
	'the default stack' => 2048,
] as $label => $kibibytes) {
	echo $label, ': ', run_on_stack((int) (ceil($kibibytes / 16) * 16) . 'k', $resolver), "\n";
}

// On the default stack the counts are as they were: Lua's own limit ends the
// recursion first, with its own message.
ini_set('fiber.stack_size', '2M');
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: null)));
foreach ([
	'local d = 0 local function f() d = d + 1 return (string.gsub("x", "x", f)) end local ok, e = pcall(f) return d, tostring(e)',
	'local d, m = 0 local function f() d = d + 1 local ok, e = pcall(f) if not ok then m = tostring(e) end end f() return d, m',
] as $code) {
	[$depth, $message] = $sandbox->eval($code);
	echo $depth, ' ', $message, "\n";
}
?>
--EXPECT--
the smallest working stack: 22 scenarios ended, unusable after: []
half as much again: 22 scenarios ended, unusable after: []
twice as much: 22 scenarios ended, unusable after: []
four times as much: 22 scenarios ended, unusable after: []
eight times as much: 22 scenarios ended, unusable after: []
the default stack: 22 scenarios ended, unusable after: []
198 C stack overflow
199 C stack overflow
