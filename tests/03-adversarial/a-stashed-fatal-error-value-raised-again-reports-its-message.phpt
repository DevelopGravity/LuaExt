--TEST--
A stashed fatal error value raised again in a later call reports its message, not the exception object already thrown once
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;

// The first call hands the host its own object. The value a script stashed is
// not that object's carrier any more: raised again, it is the capped message.
$original = new InvalidArgumentException('boom');
$sandbox = new Sandbox();
$sandbox->registerLibrary('host', [
	'fail' => static function () use ($original): never { throw $original; },
]);
(void) $sandbox->eval(<<<'LUA'
	stash = {}
	function run()
		local keep <close> = setmetatable({}, {__close = function(_, e) stash[1] = e end})
		host.fail()
	end
LUA, '=setup');

try {
	(void) $sandbox->call('run');
} catch (Throwable $error) {
	printf("first: %s, the host's own object: %s\n", $error::class, var_export($error === $original, true));
}

try {
	(void) $sandbox->eval('error(stash[1])', '=again');
} catch (Throwable $error) {
	printf(
		"again: %s, the host's object: %s, message kept: %s\n",
		$error::class,
		var_export($error === $original, true),
		var_export(str_contains($error->getMessage(), 'boom'), true),
	);
}

$sandbox->close();

?>
--EXPECT--
first: InvalidArgumentException, the host's own object: true
again: DevelopGravity\LuaExt\Exception\HostAbortError, the host's object: false, message kept: true
