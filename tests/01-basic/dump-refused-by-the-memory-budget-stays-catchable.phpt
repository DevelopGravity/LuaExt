--TEST--
dump() refused by the memory budget throws MemoryLimitError instead of ending the request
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
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Lua 5.5's dumper allocates while it writes: a table of the string constants it
// has already emitted grows once per distinct constant. A function with many of
// them, dumped with the arena nearly full, makes the budget refuse an allocation
// inside lua_dump itself. With nothing protecting that call the raise reached
// the panic function and ended the request.
$source = 'local constants = {}' . "\n";

for ($index = 0; $index < 5000; $index++) {
	$source .= "constants[$index] = 'distinct_constant_string_$index'\n";
}

$source .= 'return constants';

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(dumpBytecode: true),
	limits: new Limits(memoryBytes: 4194304),
));

$function = $sandbox->compile($source, '@many-constants.lua');

// Compiled and dumpable while the arena has room.
var_dump(strlen($function->dump()) > 100000);

// Fill the arena to within ~190 KiB of the ceiling with long strings, which
// are not interned and leave no garbage behind, then collect so the free space
// is exactly what is left.
(void) $sandbox->eval(<<<'LUA'
	BALLAST = {}
	local filled = 0
	while collectgarbage("count") < 3900 do
		filled = filled + 1
		BALLAST[filled] = string.rep("x", 100)
	end
	collectgarbage()
LUA);

try {
	$function->dump();
	echo "NOT REFUSED\n";
} catch (MemoryLimitError $error) {
	echo "refused: ", str_starts_with($error->getMessage(), 'Cannot dump a LuaFunction: '), "\n";
}

// The sandbox is still usable once the ballast is released.
var_dump($sandbox->eval('BALLAST = nil collectgarbage() return 6 * 7')[0]);
var_dump(strlen($function->dump()) > 100000);

$sandbox->close();
var_dump($sandbox->isClosed());

?>
--EXPECT--
bool(true)
refused: 1
int(42)
bool(true)
bool(true)
