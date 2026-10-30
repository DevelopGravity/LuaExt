--TEST--
A <close> handler that errors cannot replace a fatal in flight, and a fatal swallowed on the way out is still reported
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\FeatureNotGrantedError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OverflowBehavior;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Lua's own unwind replaces an error in flight with the one a __close handler
// raises, and the fatal marker travelled only as the error VALUE. At top level
// there is no pcall to be fooled: the call simply came back as an ordinary
// RuntimeError -- or, for a fatal the unwind dropped entirely, as a success.
// Each case below is the whole attack in one line of Lua.

$replace = 'local guard <close> = setmetatable({}, {__close = function() error("REPLACED", 0) end}) ';
$original = new LogicException('the host broke');

$cases = [
	'feature' => [new SandboxConfig(), $replace . 'string.dump(function() end) return "swallowed"'],
	'output' => [
		new SandboxConfig(limits: (new Limits())->with(outputBytes: 16, outputOverflow: OverflowBehavior::Fail)),
		$replace . 'print(string.rep("x", 100)) return "swallowed"',
	],
	'coroutine' => [
		new SandboxConfig(limits: (new Limits())->with(maxLiveCoroutines: 1)),
		$replace . 'local a = coroutine.create(print) local b = coroutine.create(print) return "swallowed"',
	],
	'host' => [new SandboxConfig(), $replace . 'host.fail() return "swallowed"'],

	// The fatal is raised inside a coroutine's <close> handler, which only the
	// call-end sweep runs -- and the sweep ignores the status lua_closethread
	// reports. The call returns LUA_OK.
	'sweep' => [new SandboxConfig(), 'local co = coroutine.create(function()
		local guard <close> = setmetatable({}, {__close = function() host.fail() end})
		coroutine.yield()
	end) coroutine.resume(co) return "swallowed"'],

	// Upstream behaviour for a NON-fatal is preserved: the handler's error wins.
	'ordinary' => [new SandboxConfig(), $replace . 'error("original")'],
];

foreach ($cases as $label => [$config, $code]) {
	$sandbox = new Sandbox($config);
	$sandbox->registerLibrary('host', [
		'fail' => static function () use ($original): never { throw $original; },
	]);

	try {
		printf("%-10s => RETURNED %s\n", $label, var_export($sandbox->eval($code, '=attack'), true));
	} catch (Throwable $error) {
		printf(
			"%-10s => %s%s%s\n",
			$label,
			(new ReflectionClass($error))->getShortName(),
			$error === $original ? " (the host's own object)" : '',
			$label === 'ordinary' ? ': ' . $error->getMessage() : '',
		);
	}

	$sandbox->close();
}

// Guard, not a regression: a host callback that catches a nested call's fatal
// owns it, so the outer script carries on clean and the latch did not leak.
$sandbox = new Sandbox();
$sandbox->registerLibrary('host', [
	'retry' => static function () use ($sandbox): string {
		try {
			(void) $sandbox->eval('string.dump(function() end)', '=inner');
		} catch (FeatureNotGrantedError) {
			return 'inner stopped';
		}

		return 'inner escaped';
	},
]);
echo $sandbox->eval('local note = host.retry() return note', '=outer')[0], "\n";
$sandbox->close();

?>
--EXPECT--
feature    => FeatureNotGrantedError
output     => OutputLimitError
coroutine  => CoroutineLimitError
host       => LogicException (the host's own object)
sweep      => LogicException (the host's own object)
ordinary   => RuntimeError: REPLACED
inner stopped
