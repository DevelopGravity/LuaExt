--TEST--
A finaliser waits while a callback's result is pushed, so it cannot change the array being walked
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/**
 * Hands out an array that holds a PHP reference to one it can still write, so
 * a write made while the result is being walked would reallocate the storage
 * under the walk. A finaliser that ran during the push would corrupt what the
 * script receives; one that waits for the push to finish leaves it whole.
 */
final class Store
{
	/** @var list<string> */
	public array $items = [];

	public function __construct()
	{
		for ($index = 0; $index < 2000; $index++) {
			$this->items[] = "item-$index-" . str_repeat('x', 40);
		}
	}

	/** @return array<string, list<string>> */
	public function snapshot(): array
	{
		return ['items' => &$this->items];
	}

	public function add(string $value): void
	{
		$this->items[] = $value;
	}
}

foreach ([false, true] as $billHostTime) {
	$store = new Store();
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
		cpuSeconds: 10.0,
		wallClockSeconds: 20.0,
		billHostTime: $billHostTime,
	)));
	$sandbox->registerLibrary('store', [
		'snapshot' => $store->snapshot(...),
		'add' => $store->add(...),
	]);

	try {
		$result = $sandbox->eval(<<<'LUA'
local fired = 0
local function arm()
  setmetatable({}, {__gc = function()
    fired = fired + 1
    if fired == 1 then
      for i = 1, 5000 do store.add("grown-" .. i) end
    end
    arm()
  end})
end
arm()
local length = 0
for round = 1, 50 do
  local snap = store.snapshot()
  length = 0
  for _ in pairs(snap.items) do length = length + 1 end
  if fired > 0 then break end
end
-- Give a deferred finaliser its window outside any host frame.
for round = 1, 20 do collectgarbage() end
return length, fired
LUA);
		echo $billHostTime ? 'billed' : 'unbilled', ': length=', $result[0],
			' fired>=1=', var_export($result[1] >= 1, true),
			' grown=', count($store->items) - 2000, "\n";
	} catch (Throwable $error) {
		echo get_class($error), ': ', $error->getMessage(), "\n";
	}
}
?>
--EXPECT--
unbilled: length=2000 fired>=1=true grown=5000
billed: length=2000 fired>=1=true grown=5000
