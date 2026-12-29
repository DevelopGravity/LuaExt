--TEST--
Inside one long callback the extension finalises only what no waiting finaliser of the script can still reach
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Lua calls finalisers in the reverse order of marking, so an owner that was marked
// after the value it holds (the usual pattern) is called first and finds the value
// alive. The collector may not finalise that value first just because a host callback
// is open: the extension's own finalisers run there only for an object that no waiting
// finaliser of the script can still reach. Whatever a finaliser of the script cannot
// reach is still cleaned up inside the callback.

$events = [];

final class Thing
{
	public function __destruct()
	{
		$GLOBALS['events'][] = 'a Thing is destroyed';
	}

	#[LuaMethod]
	public function id(): int
	{
		return 4;
	}
}

$build = static function (string $mode, bool $billHostTime): Sandbox {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: new Limits(cpuSeconds: 30.0, wallClockSeconds: 60.0, billHostTime: $billHostTime),
	));
	$sandbox->registerClass(Thing::class);
	$sandbox->registerLibrary('host', [
		'times' => static function (int $count, mixed $callback): void {
			for ($round = 0; $round < $count; $round++) {
				(void) $callback();
				$GLOBALS['events'][] = 'the nested call returned';
			}
		},
		'make' => static fn(): Thing => new Thing(),
		'wrap' => static fn(): mixed => $sandbox->wrapCallable(static fn(): int => 1),
		'fail' => static fn() => throw new RuntimeError('soft'),
		'note' => static function (string $text): void {
			$GLOBALS['events'][] = $text;
		},
	]);
	(void) $sandbox->eval($mode === 'generational' ? 'collectgarbage("generational")' : 'collectgarbage("incremental")');

	return $sandbox;
};

foreach (['incremental', 'generational'] as $mode) {
	foreach ([false, true] as $billHostTime) {
		$events = [];
		$sandbox = $build($mode, $billHostTime);

		// The owner pattern, for a proxy, a callable and an error value.
		(void) $sandbox->eval(<<<'LUA'
			host.times(1, function()
				do
					local owner = setmetatable({ held = host.make() }, { __gc = function(self)
						host.note("owner of a proxy uses it: " .. tostring(self.held:id()))
					end })
				end
				do
					local owner = setmetatable({ held = host.wrap() }, { __gc = function(self)
						host.note("owner of a callable uses it: " .. tostring(self.held()))
					end })
				end
				do
					local owner = setmetatable({ held = select(2, pcall(host.fail)) }, { __gc = function(self)
						host.note("owner of an error value reads it: " .. tostring(self.held))
					end })
				end
				collectgarbage() collectgarbage()
				host.note("collected inside the callback")
			end)
			LUA);
		echo $mode, ', ', $billHostTime ? 'billed' : 'unbilled', ":\n  ", implode("\n  ", $events), "\n";
		$events = [];

		// The reverse dependency (the value is marked after its owner) and an unrelated
		// proxy are released inside the callback, before it returns; the owner's finaliser
		// waits and is then refused the value, as it would be if the collector had run it
		// first.
		(void) $sandbox->eval(<<<'LUA'
			host.times(1, function()
				local owner = setmetatable({}, { __gc = function(self)
					host.note("late owner: " .. tostring(select(2, pcall(function() return self.held:id() end))))
				end })
				owner.held = host.make()
				local unrelated = host.make()
				owner, unrelated = nil, nil
				collectgarbage() collectgarbage()
				host.note("collected inside the callback")
			end)
			LUA);
		echo "  reverse dependency and unrelated:\n    ", implode("\n    ", $events), "\n";
		$sandbox->close();
	}
}
?>
--EXPECT--
incremental, unbilled:
  collected inside the callback
  the nested call returned
  owner of an error value reads it: soft
  owner of a callable uses it: 1
  owner of a proxy uses it: 4
  a Thing is destroyed
  reverse dependency and unrelated:
    collected inside the callback
    a Thing is destroyed
    a Thing is destroyed
    the nested call returned
    late owner: method 'id' must be called with a colon (obj:id(...))
incremental, billed:
  collected inside the callback
  the nested call returned
  owner of an error value reads it: soft
  owner of a callable uses it: 1
  owner of a proxy uses it: 4
  a Thing is destroyed
  reverse dependency and unrelated:
    collected inside the callback
    a Thing is destroyed
    a Thing is destroyed
    the nested call returned
    late owner: method 'id' must be called with a colon (obj:id(...))
generational, unbilled:
  collected inside the callback
  the nested call returned
  owner of an error value reads it: soft
  owner of a callable uses it: 1
  owner of a proxy uses it: 4
  a Thing is destroyed
  reverse dependency and unrelated:
    collected inside the callback
    a Thing is destroyed
    a Thing is destroyed
    the nested call returned
    late owner: method 'id' must be called with a colon (obj:id(...))
generational, billed:
  collected inside the callback
  the nested call returned
  owner of an error value reads it: soft
  owner of a callable uses it: 1
  owner of a proxy uses it: 4
  a Thing is destroyed
  reverse dependency and unrelated:
    collected inside the callback
    a Thing is destroyed
    a Thing is destroyed
    the nested call returned
    late owner: method 'id' must be called with a colon (obj:id(...))
