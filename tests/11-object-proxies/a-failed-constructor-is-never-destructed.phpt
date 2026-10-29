--TEST--
.new whose constructor throws never runs the half-built object's destructor, as in plain PHP
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;

final class Half
{
	public static array $log = [];

	#[LuaMethod]
	public function __construct(public readonly int $value, bool $fail = false)
	{
		if ($fail) {
			throw new RuntimeException('constructor refused');
		}
	}

	#[LuaMethod]
	public function value(): int { return $this->value; }

	public function __destruct()
	{
		self::$log[] = 'destruct';
	}
}

$sandbox = new Sandbox();
$sandbox->registerClass(Half::class);

// Plain PHP reference point.
try {
	new Half(1, true);
} catch (RuntimeException) {
}
var_dump(Half::$log);

// Throwing constructor from Lua: a host exception reaches the caller, and no destructor runs.
try {
	(void) $sandbox->eval('Half.new(1, true)');
} catch (RuntimeException $exception) {
	var_dump($exception->getMessage());
}
(void) $sandbox->eval('collectgarbage("collect")');
var_dump(Half::$log);
var_dump($sandbox->stats()->liveObjectProxies);

// Gate refusal (wrong argument type) is a failed constructor too.
(void) $sandbox->eval('pcall(Half.new, "not an int") collectgarbage("collect")');
var_dump(Half::$log);
var_dump($sandbox->stats()->liveObjectProxies);

// A constructor that succeeds still destructs normally: the flag is not left set.
(void) $sandbox->eval('local h = Half.new(2) h = nil collectgarbage("collect")');
var_dump(Half::$log);
var_dump($sandbox->stats()->liveObjectProxies);

$sandbox->close();

?>
--EXPECT--
array(0) {
}
string(19) "constructor refused"
array(0) {
}
int(0)
array(0) {
}
int(0)
array(1) {
  [0]=>
  string(8) "destruct"
}
int(0)
