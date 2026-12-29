--TEST--
One host callback that calls Lua 100,000 times does not fill the memory limit with clean-up, and what waits is billed
--EXTENSIONS--
luaext
--INI--
max_execution_time=150
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A host function that calls a Lua function in a loop (array_map, a sort with a Lua
// comparator, an event loop) is one callback that stays open for the whole loop. The
// window at a callback's return never comes, so everything the script drops while it
// runs (the errors it caught, the proxies and callables it was handed, the objects
// behind them) used to wait for the end, hold the memory limit, and leave the sandbox
// unusable afterwards. The finalisers of the extension's own that touch no script value
// now run inside the callback, and the objects they release are released when each
// nested call returns to it.

final class Thing
{
	#[LuaMethod]
	public function id(): int
	{
		return 1;
	}
}

$measured = [];

$build = static function (bool $billHostTime) use (&$measured): Sandbox {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(gcControl: true),
		limits: new Limits(
			cpuSeconds: 60.0,
			wallClockSeconds: 90.0,
			memoryBytes: 2 * 1024 * 1024,
			billHostTime: $billHostTime,
		),
	));
	$sandbox->registerClass(Thing::class);
	$sandbox->registerLibrary('host', [
		'times' => static function (int $count, mixed $callback): void {
			for ($round = 0; $round < $count; $round++) {
				(void) $callback();
			}
		},
		'once' => static function (mixed $callback) use ($sandbox, &$measured): void {
			$measured['before the nested call'] = $sandbox->stats()->memoryBytes;
			(void) $callback();
			$measured['after the nested call'] = $sandbox->stats()->memoryBytes;
		},
		'used' => static function () use ($sandbox): int {
			return $sandbox->stats()->memoryBytes;
		},
		'note' => static function (string $name, int $bytes) use (&$measured): void {
			$measured[$name] = $bytes;
		},
		'make' => static fn(): Thing => new Thing(),
		'wrap' => static fn(): mixed => $sandbox->wrapCallable(static fn(): int => 1),
		'fail' => static fn() => throw new RuntimeError('soft'),
	]);
	$sandbox->setGlobal('N', 100000);

	return $sandbox;
};

$scripts = [
	'caught errors' => 'host.times(N, function() pcall(host.fail) end)',
	'proxies' => 'host.times(N, function() local o = host.make() end)',
	'callables made and dropped' => 'host.times(N, function() local c = host.wrap() end)',
	'a method called with a dot' => 'host.times(N, function() local o = host.make() pcall(o.id) end)',
];

foreach ([false, true] as $billHostTime) {
	foreach ($scripts as $name => $script) {
		$sandbox = $build($billHostTime);

		try {
			(void) $sandbox->eval($script);
			$outcome = 'returned';
		} catch (Throwable $error) {
			$outcome = (new ReflectionClass($error))->getShortName();
		}

		$later = $sandbox->eval('return 1');
		echo $billHostTime ? 'billed' : 'unbilled', ' / ', $name, ': ', $outcome, ', a later call gives ', json_encode($later), "\n";
		$sandbox->close();
	}
}

// What waits is billed. Inside the nested call, two thousand proxies the script dropped
// have been finalised and are queued for release; the budget still counts them, because
// the queue is memory the script's garbage made. When the nested call returns they are
// released and the bill is given back.
$sandbox = $build(false);
(void) $sandbox->eval(<<<'LUA'
	host.once(function()
		local before = host.used()
		for i = 1, 2000 do local o = host.make() end
		collectgarbage() collectgarbage()
		host.note('inside the nested call, after the collection', host.used())
		host.note('inside the nested call, before the proxies', before)
	end)
	LUA);
$waiting = $measured['inside the nested call, after the collection'] - $measured['inside the nested call, before the proxies'];
$afterwards = $measured['after the nested call'] - $measured['before the nested call'];
echo 'queued items are billed while they wait: ', $waiting >= 2000 * 32 ? 'yes' : "no ($waiting)", "\n";
echo 'and given back when they are released: ', $afterwards < 2000 * 8 ? 'yes' : "no ($afterwards)", "\n";
$sandbox->close();

// Finalisers of the script itself still wait in a host frame, so a script that makes enough
// of them can reach the limit; the sandbox then works again on the next call.
foreach ([false, true] as $billHostTime) {
	$sandbox = $build($billHostTime);

	try {
		(void) $sandbox->eval('local mt = {__gc = function() end} host.times(N, function() for i = 1, 20 do setmetatable({}, mt) end end)');
		$outcome = 'returned';
	} catch (MemoryLimitError) {
		$outcome = 'MemoryLimitError';
	}

	echo $billHostTime ? 'billed' : 'unbilled', ' / tables with a finaliser: ',
		in_array($outcome, ['returned', 'MemoryLimitError'], true) ? 'ended' : $outcome,
		', a later call gives ', json_encode($sandbox->eval('return 1')), "\n";
	$sandbox->close();
}
?>
--EXPECT--
unbilled / caught errors: returned, a later call gives [1]
unbilled / proxies: returned, a later call gives [1]
unbilled / callables made and dropped: returned, a later call gives [1]
unbilled / a method called with a dot: returned, a later call gives [1]
billed / caught errors: returned, a later call gives [1]
billed / proxies: returned, a later call gives [1]
billed / callables made and dropped: returned, a later call gives [1]
billed / a method called with a dot: returned, a later call gives [1]
queued items are billed while they wait: yes
and given back when they are released: yes
unbilled / tables with a finaliser: ended, a later call gives [1]
billed / tables with a finaliser: ended, a later call gives [1]
