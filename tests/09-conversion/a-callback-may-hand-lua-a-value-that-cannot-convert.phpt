--TEST--
A callback that hands Lua a value that cannot convert gets a ConversionError, and the call goes on
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ConversionError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The conversion raises inside a protected call that starts in the middle of
// the outer call's own bookkeeping. Builds with assertions check that nothing
// in between is skipped, so this has to hold there as well.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 5.0)));

$attempt = static function (string $label, Closure $operation): void {
	try {
		$operation();
		echo "$label: accepted\n";
	} catch (ConversionError $error) {
		echo "$label: ConversionError\n";
	}
};

$sandbox->registerLibrary('host', [
	'try' => static function (LuaFunction $function) use ($sandbox, $attempt): int {
		$attempt('argument', static fn (): array => $function->call(new stdClass()));
		$attempt('nested argument', static fn (): array => $function->call([1, [new stdClass()]]));
		$attempt('global', static fn () => $sandbox->setGlobal('value', new stdClass()));

		return $function->call(20)[0];
	},
]);

var_dump($sandbox->eval('return host.try(function(number) return number + 1 end)'));

?>
--EXPECT--
argument: ConversionError
nested argument: ConversionError
global: ConversionError
array(1) {
  [0]=>
  int(21)
}
