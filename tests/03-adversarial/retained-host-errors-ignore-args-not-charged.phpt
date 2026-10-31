--TEST--
Under zend.exception_ignore_args=1 a kept error is not charged for arguments its trace does not pin
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
zend.exception_ignore_args=1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 4 * 1024 * 1024)));
$sandbox->registerLibrary('host', [
	'failconst' => static function (string $payload): never {
		throw new RuntimeError('rejected');
	},
]);

$result = $sandbox->eval(
	'local s = string.rep("x", 1024 * 1024) local kept = {} '
	. 'for i = 1, 300 do local ok, err = pcall(host.failconst, s) kept[i] = err end '
	. 'return #kept',
	'=ignore'
);

printf("kept: %d\n", $result[0]);

?>
--EXPECT--
kept: 300
