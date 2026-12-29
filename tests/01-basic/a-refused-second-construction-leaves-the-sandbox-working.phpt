--TEST--
Calling __construct() again on a sandbox that works is refused and leaves it working
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ConfigurationError;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$sandbox = new Sandbox(new SandboxConfig());
(void) $sandbox->eval('kept = 41');

try {
	$sandbox->__construct(new SandboxConfig());
} catch (ConfigurationError $thrown) {
	echo get_class($thrown), ': ', $thrown->getMessage(), "\n";
}

echo 'closed: ', json_encode($sandbox->isClosed()), "\n";
echo 'still works: ', json_encode($sandbox->eval('kept = kept + 1 return kept')[0]), "\n";
?>
--EXPECT--
DevelopGravity\LuaExt\Exception\ConfigurationError: The sandbox has already been constructed
closed: false
still works: 42
