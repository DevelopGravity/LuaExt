--TEST--
Host resources a userdata stood for are released at close even when a script removed every finaliser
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

// Error values keep a host exception, closures keep a callable and files keep a
// path and a buffer: each is released by the finaliser of the userdata that stands for
// it. A script with debugMutate can take every __gc out of the registry, after
// which Lua frees the userdata without a word. The sandbox owns what they hold,
// so close() gives it all back: after many rounds the request's memory has not
// grown by anything like what the retained objects weigh.
//
// Each has to be defeated separately. The end-of-call sweep would release the
// open files, so the script swaps the registry's table of handles for an empty
// one. (The path box has its own test: it is emptied by hand on every ordinary
// exit, and only a raise the code did not plan for leaves one behind.)
function runRound(): void
{
	$filesystem = new MemoryFileSystem();
	$filesystem->files['/f.txt'] = str_repeat('f', 4096);
	$padding = str_repeat('p', 4096);
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true, vfs: true),
		limits: new Limits(cpuSeconds: 20.0),
		filesystem: $filesystem,
			));
	$sandbox->registerLibrary('host', [
		'fail' => static function () use ($padding): never {
			throw new RuntimeError('failed ' . strlen($padding));
		},
		'pad' => static fn (): int => strlen($padding),
	]);

	(void) $sandbox->eval(<<<'LUA'
		local registry = debug.getregistry()
		for _, metatable in next, registry do
			if type(metatable) == "table" and rawget(metatable, "__gc") ~= nil then
				metatable.__gc = nil
			end
		end
		local kept = {}
		for i = 1, 5 do
			local ok, err = pcall(host.fail)
			kept[#kept + 1] = err
			local file = io.open("/f.txt", "r")
			kept[#kept + 1] = file
			local contents = file:read("a")
		end

		-- The registry's table of handles: its keys are the files just opened.
		for key, value in next, registry do
			if type(key) == "userdata" and type(value) == "table" then
				for handle in next, value do
					if rawequal(handle, kept[2]) then
						registry[key] = {}
						break
					end
				end
			end
		end

		kept = nil
		collectgarbage() collectgarbage()
		return host.pad()
		LUA);

	$sandbox->close();
}

for ($warmup = 0; $warmup < 20; $warmup++) {
	runRound();
}

gc_collect_cycles();
$before = memory_get_usage();

for ($round = 0; $round < 200; $round++) {
	runRound();
}

gc_collect_cycles();
$growth = memory_get_usage() - $before;

// A leaked round weighs at least the two padding strings it captured and the
// buffers it read, well over 8 KiB; 200 rounds would add more than a megabyte.
printf("growth under 128 KiB: %s\n", var_export($growth < 128 * 1024, true));

?>
--EXPECT--
growth under 128 KiB: true
