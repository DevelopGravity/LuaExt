--TEST--
.new abandoned because the autoloader withdrew the class never runs the unconstructed object's destructor
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;

final class Withdrawn
{
	public static array $log = [];

	// Resolving this default reaches the autoloader on the first
	// instantiation, after the object exists but before .new can bind it.
	public int $stamp = WithdrawMarker::VALUE;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		self::$log[] = 'destruct';
	}
}

$sandbox = new Sandbox();
$sandbox->registerClass(Withdrawn::class, luaName: 'gone');

// eval() defines the class at autoload time; the code is a fixed literal.
spl_autoload_register(static function (string $class) use ($sandbox): void {
	if ($class !== 'WithdrawMarker') {
		return;
	}

	$sandbox->unregister('gone');

	eval('final class WithdrawMarker { public const int VALUE = 7; }');
});

var_dump($sandbox->eval('local ok, err = pcall(function() return gone.new() end) return ok, tostring(err)'));

// The abandoned object was marked as never constructed, so neither a
// collection nor a later boundary drain destructs it.
(void) $sandbox->eval('collectgarbage("collect")');
var_dump(Withdrawn::$log);
(void) $sandbox->eval('return 1');
(void) $sandbox->eval('collectgarbage("collect")');
var_dump(Withdrawn::$log);
var_dump($sandbox->stats()->liveObjectProxies);

$sandbox->close();

?>
--EXPECT--
array(2) {
  [0]=>
  bool(false)
  [1]=>
  string(51) "gone.new cannot run: its registration was withdrawn"
}
array(0) {
}
array(0) {
}
int(0)
