--TEST--
A VfsError destroyed after the FileSystem call returned cannot catch a finaliser's fatal in its destructor's nested eval()
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\VfsError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

final class ReenteringVfsError extends VfsError
{
	public static ?Sandbox $sandbox = null;

	/** @var array<string, true> */
	public static array $caught = [];

	public function __destruct()
	{
		try {
			(void) self::$sandbox->eval('collectgarbage() collectgarbage() return 1', '=inner');
		} catch (Throwable $error) {
			self::$caught[(new ReflectionClass($error))->getShortName()] = true;
		}
	}
}

final class RefusingFileSystem implements FileSystem
{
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
		throw new ReenteringVfsError('refused by the backend');
	}

	public function write(string $path, string $contents): void {}

	public function delete(string $path): void {}

	public function rename(string $from, string $to): void {}

	public function list(string $path): array
	{
		return [];
	}
}

foreach ([false, true] as $billHostTime) {
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true),
		filesystem: new RefusingFileSystem(),
		limits: new Limits(
			cpuSeconds: 10.0,
			wallClockSeconds: 20.0,
			memoryBytes: 8 * 1024 * 1024,
			billHostTime: $billHostTime,
		),
	));

	ReenteringVfsError::$sandbox = $sandbox;
	ReenteringVfsError::$caught = [];

	try {
		$result = $sandbox->eval(<<<'LUA'
			probe = "finaliser never ran"
			setmetatable({}, {__gc = function()
				probe = "before the probe"
				string.dump(function() end)
				probe = "GRANTED"
			end})
			local handle, message = io.open("/x", "r")
			collectgarbage()
			return "SCRIPT CONTINUED probe=" .. probe .. " open=" .. tostring(handle) .. " msg=" .. tostring(message)
		LUA, '=outer');
		printf("billHostTime=%s: outer eval returned %s\n", var_export($billHostTime, true), $result[0]);
	} catch (Throwable $error) {
		printf("billHostTime=%s: outer eval threw %s\n", var_export($billHostTime, true), (new ReflectionClass($error))->getShortName());
	}

	printf("destructor's nested eval caught: %s\n", implode(', ', array_keys(ReenteringVfsError::$caught)) ?: 'nothing');
	printf("probe advanced to GRANTED: %s\n", $sandbox->getGlobal('probe') === 'GRANTED' ? 'yes' : 'no');
	$sandbox->close();
}
?>
--EXPECT--
billHostTime=false: outer eval threw FeatureNotGrantedError
destructor's nested eval caught: nothing
probe advanced to GRANTED: no
billHostTime=true: outer eval threw FeatureNotGrantedError
destructor's nested eval caught: nothing
probe advanced to GRANTED: no
