--TEST--
a pathological module reaching the parser through require() raises the limit error, uncaught and under pcall
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$resolver = new class implements ModuleResolver {
	public function resolve(string $name, string $requestedBy): ?ModuleSource
	{
		return new ModuleSource('local a = 1 return a' . str_repeat(' and a', 150000), '=' . $name);
	}
};

$scripts = [
	'uncaught' => 'return require("evil")',
	'pcall' => 'local ok, err = pcall(require, "evil") HOLD = "survived" return 1',
];

foreach ($scripts as $label => $code) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(require: true),
		limits: new Limits(cpuSeconds: 0.1, wallClockSeconds: 2.0),
		moduleResolver: $resolver,
	));

	try {
		(void) $sandbox->eval($code, '=probe');
		echo $label, ": NOT STOPPED\n";
	} catch (CpuLimitError | WallClockLimitError $error) {
		echo $label, ": limit error\n";
	} catch (Throwable $error) {
		echo $label, ": WRONG ", get_class($error), ": ", $error->getMessage(), "\n";
	}

	$sandbox->close();
}
?>
--EXPECT--
uncaught: limit error
pcall: limit error
