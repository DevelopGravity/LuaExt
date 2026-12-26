--TEST--
A coroutine cannot close itself across a host frame: the close fails, the host's finally runs and the sandbox closes
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// lua_closethread(co, co) unwinds to the resume that started the coroutine and
// skips every protected call between: a host callback that called back into Lua
// is a live PHP frame plus a pcall, and the jump went straight past both.

$sandbox = new Sandbox(new SandboxConfig());
$sandbox->registerLibrary('host', [
	'callBack' => static function (LuaFunction $target): int {
		echo "host: before call\n";

		try {
			(void) $target->call();
		} catch (Throwable $error) {
			echo 'host: call failed: ', $error->getMessage(), "\n";
		} finally {
			echo "host: finally ran\n";
		}

		echo "host: after call\n";

		return 1;
	},
]);

var_dump($sandbox->eval(<<<'LUA'
	local co = coroutine.create(function()
		host.callBack(function() coroutine.close() end)
	end)
	local ok = coroutine.resume(co)
	return "resume returned " .. tostring(ok)
LUA));

try {
	$sandbox->close();
	echo "closed\n";
} catch (Throwable $error) {
	echo get_class($error), ': ', $error->getMessage(), "\n";
}

?>
--EXPECTF--
host: before call
host: call failed: %scannot close self when non-yieldable
host: finally ran
host: after call
array(1) {
  [0]=>
  string(20) "resume returned true"
}
closed
