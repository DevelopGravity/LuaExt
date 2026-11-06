--TEST--
A finaliser's fatal raised while compile() or validate() parses carries no frame naming the unrun chunk
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\FeatureNotGrantedError;
use DevelopGravity\LuaExt\Exception\SyntaxError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The parse runs in a timed window, so a collection during it can run a finaliser
 * a previous call left queued. When that finaliser raises a fatal, the compile
 * fails with it. The chunk never ran, so the trace of that fatal names no chunk:
 * a frame such as "(load): in main chunk" would be fabricated. Only a SyntaxError
 * carries compile context.
 */
$trap = <<<'LUA'
	armed = false
	for i = 1, 20000 do
		setmetatable({}, {__gc = function() if armed then os.getenv("HOME") end end})
	end
	armed = true
LUA;

$parts = [];
for ($i = 0; $i < 30000; $i++) {
	$parts[] = 'k' . $i . ' = "v' . $i . '"';
}
$source = 'local t = {' . implode(', ', $parts) . '} return #t';

foreach (['compile', 'validate'] as $method) {
	$sandbox = new Sandbox(new SandboxConfig(
		limits: (new Limits())->with(cpuSeconds: 5.0, wallClockSeconds: 10.0, memoryBytes: 64 * 1024 * 1024),
	));
	(void) $sandbox->eval($trap, '=trap');

	try {
		(void) $sandbox->$method($source, '=compiled');
		echo "$method: returned\n";
	} catch (FeatureNotGrantedError $error) {
		$trace = $error->getLuaTraceAsString();
		printf("%s: FeatureNotGrantedError, trace names compiled chunk: %s\n", $method,
			str_contains($trace, 'compiled') || str_contains($trace, '(load)') ? 'yes' : 'no');
	}

	$sandbox->close();
}

// A genuine syntax error still carries its compile context.
$sandbox = new Sandbox(new SandboxConfig());

try {
	(void) $sandbox->compile('return +', '=broken');
} catch (SyntaxError $error) {
	printf("syntax error trace names chunk: %s\n", str_contains($error->getLuaTraceAsString(), 'broken') ? 'yes' : 'no');
}
?>
--EXPECT--
compile: FeatureNotGrantedError, trace names compiled chunk: no
validate: FeatureNotGrantedError, trace names compiled chunk: no
syntax error trace names chunk: yes
