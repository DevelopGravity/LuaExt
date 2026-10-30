--TEST--
A fatal raised by a swept coroutine's <close> handler is delivered when the host has no exception pending
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\OutputLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OverflowBehavior;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The default output sink throws no host exception, so the only record of the
// breach the sweep provoked is the latch. With nothing pending, the latch must
// still be delivered rather than the call returning as a success.

$sandbox = new Sandbox(new SandboxConfig(
	limits: (new Limits())->with(outputBytes: 16, outputOverflow: OverflowBehavior::Fail),
));

try {
	var_dump($sandbox->eval(<<<'LUA'
		local co = coroutine.create(function()
			local guard <close> = setmetatable({}, {
				__close = function() print(string.rep("x", 100)) end,
			})
			coroutine.yield()
		end)
		coroutine.resume(co)
		return "swallowed"
	LUA, '=sweep'));
} catch (OutputLimitError $error) {
	echo "delivered ", $error::class === OutputLimitError::class ? 'OutputLimitError' : $error::class, "\n";
}

printf("live %d\n", $sandbox->stats()->liveCoroutines);
$sandbox->close();

?>
--EXPECT--
delivered OutputLimitError
live 0
