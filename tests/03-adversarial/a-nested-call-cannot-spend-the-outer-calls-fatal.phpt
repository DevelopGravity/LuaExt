--TEST--
A nested call from a <close> handler neither receives nor consumes the outer call's latched fatal
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;

// The outer script trips a fatal, and its <close> handler calls a host function
// that runs a harmless nested eval() inside try/catch. The latch belongs to the
// call that raised it: the nested call must come back clean, and the outer call
// must still end in the original FeatureNotGrantedError, never in the script's
// "REPLACED" value.

$sandbox = new Sandbox();
$innerReport = 'none';
$sandbox->registerLibrary('host', [
	'nested' => static function () use ($sandbox, &$innerReport): string {
		try {
			$innerReport = 'inner returned ' . json_encode($sandbox->eval('return 1', '=inner'));
		} catch (Throwable $error) {
			$innerReport = 'inner threw ' . (new ReflectionClass($error))->getShortName();
		}

		return 'x';
	},
]);

try {
	$result = $sandbox->eval('local ok, e = pcall(function()
		local g <close> = setmetatable({}, {__close = function() host.nested() error("REPLACED", 0) end})
		string.dump(print)
	end) return "SURVIVED", tostring(ok), tostring(e)', '=outer');
	echo 'outer RETURNED ', json_encode($result), "\n";
} catch (Throwable $error) {
	echo 'outer ', (new ReflectionClass($error))->getShortName(), "\n";
}

echo $innerReport, "\n";
echo 'after ', json_encode($sandbox->eval('return 2', '=after')), "\n";
$sandbox->close();

?>
--EXPECT--
outer FeatureNotGrantedError
inner returned [1]
after [2]
