--TEST--
A finaliser's fatal latches on the outer call even when a callback's or a FileSystem backend's nested eval or compile is caught
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/**
 * A FileSystem backend whose read() re-enters the sandbox with a caught nested eval().
 */
final class ReenteringFileSystem implements FileSystem
{
	public ?Sandbox $sandbox = null;

	/** @var array<string, true> */
	public array $caught = [];

	public function exists(string $path): bool
	{
		return true;
	}

	public function stat(string $path): ?FileStat
	{
		return null;
	}

	public function read(string $path): string
	{
		for ($i = 0; $i < 400; $i++) {
			try {
				(void) $this->sandbox->eval('local t = {} for i = 1, 100 do t[i] = {} end return #t', '=inner');
			} catch (Throwable $error) {
				$this->caught[(new ReflectionClass($error))->getShortName()] = true;
			}
		}

		return "data\n";
	}

	public function write(string $path, string $contents): void
	{
	}

	public function delete(string $path): void
	{
	}

	public function rename(string $from, string $to): void
	{
	}

	public function list(string $path): array
	{
		return [];
	}
}

/*
 * A host callback that runs a nested eval()/compile() in try/catch is an ordinary
 * "render a sub-template" shape. The outer script holds a finaliser that probes a
 * withheld feature. Before the fix the nested entry released the finaliser, its
 * FeatureNotGrantedError latched on the nested call's scope and was delivered to
 * (and swallowed by) the host's catch, so the outer call returned normally having
 * learned the capability is withheld. Finalisers now wait until the callback has
 * returned into the outer window, where the fatal belongs to the outer call.
 */
foreach (['eval', 'compile'] as $entry) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(
		cpuSeconds: 10.0,
		wallClockSeconds: 20.0,
		memoryBytes: 8 * 1024 * 1024,
	)));

	$caughtInsideCallback = [];

	$sandbox->registerLibrary('host', [
		'work' => static function () use ($sandbox, &$caughtInsideCallback, $entry): string {
			for ($i = 0; $i < 400; $i++) {
				try {
					if ($entry === 'eval') {
						(void) $sandbox->eval('local t = {} for i = 1, 100 do t[i] = {} end return #t', '=inner');
					} else {
						(void) $sandbox->compile('local t = {} for i = 1, 100 do t[i] = {} end return #t -- ' . $i, '=inner');
					}
				} catch (Throwable $error) {
					$caughtInsideCallback[(new ReflectionClass($error))->getShortName()] = true;
				}
			}

			return 'host returned normally';
		},
	]);

	try {
		$result = $sandbox->eval(<<<'LUA'
			probe = "finaliser never ran"
			setmetatable({}, {__gc = function()
				probe = "before the probe"
				string.dump(function() end)
				probe = "GRANTED"
			end})
			local note = host.work()
			collectgarbage()
			return "SCRIPT CONTINUED: " .. note .. " probe=" .. probe
		LUA, '=outer');
		printf("%s: outer eval returned %s\n", $entry, $result[0]);
	} catch (Throwable $error) {
		printf("%s: outer eval threw %s\n", $entry, (new ReflectionClass($error))->getShortName());
	}

	printf("%s: nested calls caught: %s\n", $entry, implode(', ', array_keys($caughtInsideCallback)) ?: 'nothing');
	printf("%s: probe advanced to GRANTED: %s\n", $entry, $sandbox->eval('return probe')[0] === 'GRANTED' ? 'yes' : 'no');
	$sandbox->close();
}

/*
 * The same shape through a FileSystem call (a host service frame rather than a
 * callback): the backend's read() catches every nested eval(), and the outer
 * script's finaliser must still end the outer call.
 */
$filesystem = new ReenteringFileSystem();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true),
	filesystem: $filesystem,
	limits: new Limits(cpuSeconds: 10.0, wallClockSeconds: 20.0, memoryBytes: 8 * 1024 * 1024),
));
$filesystem->sandbox = $sandbox;

try {
	$result = $sandbox->eval(<<<'LUA'
		probe = "finaliser never ran"
		setmetatable({}, {__gc = function()
			probe = "before the probe"
			string.dump(function() end)
			probe = "GRANTED"
		end})
		local f = io.open("/x", "r")
		local line = f:read("l")
		f:close()
		collectgarbage()
		return "SCRIPT CONTINUED probe=" .. probe
	LUA, '=outer');
	printf("filesystem: outer eval returned %s\n", $result[0]);
} catch (Throwable $error) {
	printf("filesystem: outer eval threw %s\n", (new ReflectionClass($error))->getShortName());
}

printf("filesystem: backend caught: %s\n", implode(', ', array_keys($filesystem->caught)) ?: 'nothing');
printf("filesystem: probe advanced to GRANTED: %s\n", $sandbox->eval('return probe')[0] === 'GRANTED' ? 'yes' : 'no');
$sandbox->close();
?>
--EXPECT--
eval: outer eval threw FeatureNotGrantedError
eval: nested calls caught: nothing
eval: probe advanced to GRANTED: no
compile: outer eval threw FeatureNotGrantedError
compile: nested calls caught: nothing
compile: probe advanced to GRANTED: no
filesystem: outer eval threw FeatureNotGrantedError
filesystem: backend caught: nothing
filesystem: probe advanced to GRANTED: no
