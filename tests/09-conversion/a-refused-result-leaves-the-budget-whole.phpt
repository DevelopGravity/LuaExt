--TEST--
A refused result conversion leaves the memory budget whole
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A refused walk has charged for what it built before the refusal. If that is
// not given back, every refusal shrinks the effective limit for good.

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));

for ($attempt = 0; $attempt < 5; $attempt++) {
	try {
		(void) $sandbox->eval('local t = {} for i = 1, 20 do t = {t, t} end return t', '=dag');
		echo "NOT REFUSED\n";
	} catch (MemoryLimitError) {
	}
}

printf("usage back to baseline: %s\n", var_export($sandbox->stats()->memoryBytes < 1024 * 1024, true));
var_dump($sandbox->eval('return 7')[0]);

?>
--EXPECT--
usage back to baseline: true
int(7)
