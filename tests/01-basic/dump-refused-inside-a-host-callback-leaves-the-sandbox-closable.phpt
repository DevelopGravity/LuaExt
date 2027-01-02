--TEST--
dump() refused by the memory budget inside a host callback propagates and leaves close() working
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// From inside a callback the script's own protected call is the nearest handler.
// An unprotected raise from dump() would longjmp over the callback's PHP frames
// and leave the sandbox counted as still inside PHP, so close() would be refused
// for good.
$source = 'local constants = {}' . "\n";

for ($index = 0; $index < 5000; $index++) {
	$source .= "constants[$index] = 'distinct_constant_string_$index'\n";
}

$source .= 'return constants';

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(dumpBytecode: true),
	limits: new Limits(memoryBytes: 4194304, cpuSeconds: 30.0, wallClockSeconds: 30.0),
));

$function = $sandbox->compile($source, '@many-constants.lua');

$sandbox->registerLibrary('host', [
	'target' => fn(): LuaFunction => $function,
	'dump' => function (LuaFunction $target): int {
		try {
			return strlen($target->dump());
		} catch (MemoryLimitError $error) {
			echo "callback caught: ", get_class($error), "\n";

			throw $error;
		}
	},
]);

try {
	(void) $sandbox->eval(<<<'LUA'
		local target = host.target()
		local ballast = {}
		local filled = 0
		while collectgarbage("count") < 3900 do
			filled = filled + 1
			ballast[filled] = string.rep("x", 100)
		end
		collectgarbage()
		host.dump(target)
	LUA);
	echo "NOT REFUSED\n";
} catch (MemoryLimitError $error) {
	echo "eval refused: ", get_class($error), "\n";
}

// Nothing is left counted as running PHP: the sandbox answers and closes.
var_dump($sandbox->eval('return 6 * 7')[0]);
$sandbox->close();
var_dump($sandbox->isClosed());

?>
--EXPECT--
callback caught: DevelopGravity\LuaExt\Exception\MemoryLimitError
eval refused: DevelopGravity\LuaExt\Exception\MemoryLimitError
int(42)
bool(true)
