--TEST--
A fatal error cannot be caught by a script that removed the metatable of the error values, whether the host or the extension raised it
--EXTENSIONS--
luaext
--INI--
max_execution_time=120
zend.exception_ignore_args=1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\OverflowBehavior;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// debugMutate lets a script take the metatable of the error values out of the registry. What
// marks an error as fatal must not depend on it: pcall still may not catch a limit, a refused
// feature, an interrupt, or a host exception that is not a RuntimeError, and the host receives
// the original exception.

$stripped = 'local ok, soft = pcall(host.soft); local metatable = debug.getmetatable(soft);'
	. ' local registry = debug.getregistry(); for key, value in next, registry do'
	. ' if value == metatable then registry[key] = nil end end; ';

/** @var Sandbox $running */
$running = null;
$marked = false;

function run(string $name, string $body, ?Limits $limits = null): void
{
	global $stripped, $running, $marked;

	$marked = false;

	$limits ??= new Limits(cpuSeconds: 60.0, wallClockSeconds: 60.0, memoryBytes: 4 * 1024 * 1024);
	$running = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugTraceback: true, debugIntrospect: true, debugMutate: true),
		limits: $limits,
	));
	$sandbox = $running;
	$sandbox->registerLibrary('host', [
		'soft' => static function (): never { throw new RuntimeError('visible'); },
		'hard' => static function (): never { throw new LogicException('the host failed'); },
		'stop' => static function () use ($sandbox): void { $sandbox->interrupt(); },
		'mark' => static function (): void { $GLOBALS['marked'] = true; },
	]);

	try {
		$result = $sandbox->eval($stripped . $body);
		echo "$name: the script went on: ", json_encode($result), "\n";
	} catch (Throwable $caught) {
		echo "$name: the host got ", get_class($caught), ($caught->getPrevious() !== null ? ' with a previous ' . get_class($caught->getPrevious()) : ''),
			', the script went on: ', var_export($marked, true), "\n";
	}
}

run('host exception', 'local ok = pcall(host.hard) host.mark() return "went on"');
run(
	'cpu limit',
	'local ok = pcall(function() while true do end end) host.mark() return "went on"',
	new Limits(cpuSeconds: 0.3, wallClockSeconds: 60.0, memoryBytes: 4 * 1024 * 1024),
);
run('memory limit', 'local ok = pcall(function() local t = {} while true do t[#t + 1] = ("x"):rep(100000) end end) host.mark() return "went on"');
run('withheld feature', 'local ok = pcall(function() return load("return 1") end) host.mark() return "went on"');
run('interrupt', 'local ok = pcall(function() host.stop() while true do end end) host.mark() return "went on"');
run(
	'output limit',
	'local ok = pcall(function() while true do io.write(("x"):rep(100)) end end) host.mark() return "went on"',
	new Limits(outputBytes: 1000, outputOverflow: OverflowBehavior::Fail, cpuSeconds: 60.0, wallClockSeconds: 60.0),
);
?>
--EXPECT--
host exception: the host got LogicException, the script went on: false
cpu limit: the host got DevelopGravity\LuaExt\Exception\CpuLimitError, the script went on: false
memory limit: the host got DevelopGravity\LuaExt\Exception\MemoryLimitError, the script went on: false
withheld feature: the host got DevelopGravity\LuaExt\Exception\FeatureNotGrantedError, the script went on: false
interrupt: the host got DevelopGravity\LuaExt\Exception\HostAbortError, the script went on: false
output limit: the host got DevelopGravity\LuaExt\Exception\OutputLimitError, the script went on: false
