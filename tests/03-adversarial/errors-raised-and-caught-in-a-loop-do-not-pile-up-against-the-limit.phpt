--TEST--
A loop that raises and catches many errors in one call does not run into the memory limit
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Every error value is billed to the sandbox's memory ledger when it is made and
// gives the bill back when its finaliser runs, and an error is billed past the
// limit rather than refused. The collector frees the finished errors in its own
// time; with the ledger near the limit the extension collects first, so a script
// that catches errors in a loop never meets the limit with garbage.
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(vfs: true),
	limits: new Limits(memoryBytes: 8 * 1024 * 1024, cpuSeconds: 600.0, wallClockSeconds: 600.0),
	filesystem: new MemoryFileSystem(),
));

try {
	$result = $sandbox->eval('local n = 0 for i = 1, 150000 do pcall(io.open, "/f", "zz") n = i end return n');
	var_dump($result[0]);
} catch (Throwable $thrown) {
	echo get_class($thrown), "\n";
}

$sandbox->close();

// The same with errors the host raises: each failed callback's exception is kept
// on its error value, which is billed to the sandbox, and a script that catches
// them in a loop and keeps nothing must run on until its own limit instead of
// meeting the memory limit. This row guards the part of the budget that kept
// exceptions must leave free, and its count is enough to meet the limit without it.
// The time limits are far above what the loops need: a slow or sanitized build must
// not end a loop that the memory limit is the subject of.
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 8 * 1024 * 1024, cpuSeconds: 600.0, wallClockSeconds: 600.0)));
$sandbox->registerLibrary('host', [
	'fail' => static function (string $message): never {
		throw new RuntimeError($message);
	},
]);

try {
	$result = $sandbox->eval('local n = 0 for i = 1, 8000 do pcall(host.fail, "k") n = i end return n');
	var_dump($result[0]);
} catch (Throwable $thrown) {
	echo get_class($thrown), "\n";
}

$sandbox->close();

// And with live data at 93%, 95% and 97% of the limit: the collection the extension
// forces near the limit must still be asked for when only a sliver of the budget is
// left, or the errors that are only waiting to be collected fill it.
foreach ([93, 95, 97] as $percent) {
	$limit = 8 * 1024 * 1024;
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: $limit, cpuSeconds: 600.0, wallClockSeconds: 600.0)));
	$sandbox->registerLibrary('host', [
		'fail' => static function (string $message): never {
			throw new RuntimeError($message);
		},
	]);
	$sandbox->setGlobal('pad', str_repeat('p', intdiv($limit * $percent, 100) - $sandbox->stats()->memoryBytes));

	try {
		$result = $sandbox->eval('local n = 0 for i = 1, 15000 do pcall(host.fail, "k") n = i end return n');
		echo $percent, "%: ", $result[0], "\n";
	} catch (Throwable $thrown) {
		echo $percent, "%: ", get_class($thrown), "\n";
	}

	$sandbox->close();
}

?>
--EXPECT--
int(150000)
int(8000)
93%: 15000
95%: 15000
97%: 15000
