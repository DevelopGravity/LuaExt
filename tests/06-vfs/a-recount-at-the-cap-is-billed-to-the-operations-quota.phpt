--TEST--
At the file cap, repeated opens of new paths spend the operations quota on their recount walks
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\HostAbortError;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;
use DevelopGravity\LuaExt\VfsQuota;

// 8 host files and a cap of 10. Each iteration over-counts by one (two ranged
// handles both write /p), removes it, and so leaves the counter at the cap: the
// next open recounts. The walks must be paid for out of maxOperations.
$files = [];
for ($i = 0; $i < 8; $i++) {
	$files['/h' . $i] = 'x';
}

$backend = new RangedMemoryFileSystem($files);
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
	vfsQuota: new VfsQuota(maxFiles: 10, maxOperations: 125),
));

try {
	$completed = $sandbox->eval(<<<'LUA'
		local completed = 0
		for i = 1, 10 do
			local first = io.open("/p", "w")
			local second = io.open("/p", "w")
			first:write("x")
			second:write("x")
			first:close()
			second:close()
			os.remove("/p")
			completed = i
		end
		return completed
		LUA);
	echo "the walks were free: " . json_encode($completed) . " iterations\n";
} catch (HostAbortError $exception) {
	echo str_contains($exception->getMessage(), 'maxOperations') ? "refused by maxOperations\n" : $exception->getMessage() . "\n";
}
?>
--EXPECT--
refused by maxOperations
