--TEST--
A script that rewrites the registry cannot free or swap anything the dispatch closures rely on
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Alpha
{
	#[LuaMethod]
	public function __construct() {}

	#[LuaMethod]
	public static function make(): Alpha { return new Alpha(); }

	#[LuaMethod]
	public function who(): string { return 'alpha'; }
}

final class Beta
{
	#[LuaMethod]
	public static function make(): Beta { return new Beta(); }

	#[LuaMethod]
	public function who(): string { return 'beta'; }
}

function fresh(): Sandbox
{
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true, debugIntrospect: true),
		limits: new Limits(cpuSeconds: 20.0),
	));
	$sandbox->registerClass(Alpha::class);

	return $sandbox;
}

// Every value a script can put in a registry slot, written over every slot of
// the registry that holds a userdata, a light userdata key or a table with a
// class's metatable, and the metatable's own entry deleted: whatever an older
// design kept there to prove a record is alive.
$scramble = <<<'LUA'
	local registry = debug.getregistry()
	for slot, value in next, registry do
		if math.type(slot) == "integer" and slot > 3 and type(value) == "userdata" then registry[slot] = false end
	end
	for key, value in next, registry do
		if type(key) == "userdata" and type(value) == "table" and type(rawget(value, "__index")) == "table" then
			registry[key] = nil
		end
	end
	collectgarbage() collectgarbage()
LUA;

// 1. The class table's closures, with the table gone and the registry
//    rewritten: unregistering must neither touch freed memory nor leave the
//    saved closures answering.
$sandbox = fresh();
(void) $sandbox->eval('make = Alpha.make  new = Alpha.new  Alpha = nil ' . $scramble);
$sandbox->unregister('Alpha');
var_dump($sandbox->eval('local ok, e = pcall(make) local ok2, e2 = pcall(new) return ok, tostring(e), ok2, tostring(e2)'));
$sandbox->registerClass(Alpha::class);
var_dump($sandbox->eval('local ok, e = pcall(make) return ok, tostring(e), Alpha.make():who()'));
$sandbox->close();

// 1b. The same with nothing saved: the closures die with the table, and the
//     record is withdrawn afterwards, which must write nothing a script freed.
$sandbox = fresh();
(void) $sandbox->eval('Alpha = nil ' . $scramble);
$sandbox->unregister('Alpha');
$sandbox->registerClass(Alpha::class);
var_dump($sandbox->eval('return Alpha.make():who()'));
$sandbox->close();

// 2. The instance closures: a saved `obj.who`, every proxy collected, the
//    registry rewritten, the metatable deleted; then the record goes.
$sandbox = fresh();
(void) $sandbox->eval('local p = Alpha.make() saved = p.who  p = nil ' . $scramble);
$sandbox->unregister('Alpha');
var_dump($sandbox->eval('local ok, e = pcall(saved) return ok, tostring(e)'));

// A number is never reused: another class registered in the freed record's
// place does not answer for the saved closure, and one registered under the
// same name again does not either.
$sandbox->registerClass(Beta::class);
$sandbox->unregister('Beta');
$sandbox->registerClass(Alpha::class);
var_dump($sandbox->eval('local ok, e = pcall(saved, Alpha.make()) return ok, tostring(e)'));
$sandbox->close();

// 2b. Nothing saved: every proxy and the metatable's closures collected, then
//     the record is discarded by the host.
$sandbox = fresh();
(void) $sandbox->eval('local p = Alpha.make() p = nil ' . $scramble);
$sandbox->unregister('Alpha');
$sandbox->registerClass(Alpha::class);
var_dump($sandbox->eval('return Alpha.make():who()'));
$sandbox->close();

// 3. A proxy a script holds keeps dispatching after unregister(), through the
//    retired record, until the last one dies.
$sandbox = fresh();
(void) $sandbox->eval('held = Alpha.make() saved = held.who ' . $scramble);
$sandbox->unregister('Alpha');
var_dump($sandbox->eval('return held:who(), saved(held)'));
var_dump($sandbox->eval('held = nil collectgarbage() collectgarbage() local ok, e = pcall(saved) return ok, tostring(e)'));
$sandbox->close();

// 4. The same attempts again and again, caught each time: the constructor
//    keeps answering, and every registration cycle finishes cleanly.
$sandbox = fresh();
$failures = 0;
for ($round = 0; $round < 200; $round++) {
	$result = $sandbox->eval('local seed = Alpha.new() seed = nil ' . $scramble . ' local ok = pcall(Alpha.new) local ok2 = pcall(Alpha.new) return ok and ok2');
	$failures += $result[0] === true ? 0 : 1;
	$sandbox->unregister('Alpha');
	$sandbox->registerClass(Alpha::class);
}
var_dump($failures);
$sandbox->close();

echo "done\n";

?>
--EXPECT--
array(4) {
  [0]=>
  bool(false)
  [1]=>
  string(49) "'make' cannot run: its registration was withdrawn"
  [2]=>
  bool(false)
  [3]=>
  string(52) "Alpha.new cannot run: its registration was withdrawn"
}
array(3) {
  [0]=>
  bool(false)
  [1]=>
  string(49) "'make' cannot run: its registration was withdrawn"
  [2]=>
  string(5) "alpha"
}
array(1) {
  [0]=>
  string(5) "alpha"
}
array(2) {
  [0]=>
  bool(false)
  [1]=>
  string(48) "'who' cannot run: its registration was withdrawn"
}
array(2) {
  [0]=>
  bool(false)
  [1]=>
  string(48) "'who' cannot run: its registration was withdrawn"
}
array(1) {
  [0]=>
  string(5) "alpha"
}
array(2) {
  [0]=>
  string(5) "alpha"
  [1]=>
  string(5) "alpha"
}
array(2) {
  [0]=>
  bool(false)
  [1]=>
  string(48) "'who' cannot run: its registration was withdrawn"
}
int(0)
done
