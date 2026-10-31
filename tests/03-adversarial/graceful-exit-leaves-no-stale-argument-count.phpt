--TEST--
A callback ended by a graceful exit does not leave its argument count to be billed to a later raise
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class Boom extends RuntimeError
{
}

foreach ([2_600_000, 3_000_000] as $fill) {
	$sandbox = new Sandbox(new SandboxConfig(
		limits: new Limits(memoryBytes: 4 * 1024 * 1024),
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStderr): void {
			if (str_contains($chunk, 'boom')) {
				throw new Boom('sink failed');
			}
		},
	));
	$sandbox->registerLibrary('h', [
		'park' => static function (string $payload): int {
			Fiber::suspend();

			return 1;
		},
	]);

	// Destroying the suspended fiber ends the callback with a graceful exit.
	$fiber = new Fiber(function () use ($sandbox): void {
		(void) $sandbox->eval('return h.park(string.rep("x", 1000000))');
	});
	$fiber->start();
	unset($fiber);
	gc_collect_cycles();

	try {
		(void) $sandbox->eval(
			'local keep = string.rep("y", ' . $fill . ') '
			. 'local ok, e = pcall(function() io.write("boom\n") io.stdout:flush() end) error(e, 0)'
		);
		echo "no throw\n";
	} catch (Throwable $thrown) {
		echo $fill, ': ', get_class($thrown), "\n";
	}
}

?>
--EXPECT--
2600000: Boom
3000000: Boom
