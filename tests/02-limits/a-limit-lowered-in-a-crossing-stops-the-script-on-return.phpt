--TEST--
A limit a host callback lowers below what the script has already spent stops the script as the callback returns, for each kind of crossing
--EXTENSIONS--
luaext
--SKIPIF--
<?php
use DevelopGravity\LuaExt\LimitSupport;
use DevelopGravity\LuaExt\Sandbox;

if (Sandbox::features()['cpuLimit'] === LimitSupport::Unsupported) {
	echo "skip this build reports LimitSupport::Unsupported for the CPU limit";
}
?>
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\CpuLimitError;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/*
 * The script spends 0.08 s of CPU, then crosses into the host, and the host lowers
 * the CPU limit to 0.05 s: below what is spent. The budget is spent the moment it
 * is lowered, and nothing may run past the crossing. What is spent at that point is
 * what the crossing's way out billed, so a way out that billed too little would
 * leave a budget that looks unspent here and a script that runs on.
 *
 * `after()` is a Lua function: the interpreter checks the interrupt on entering one,
 * so it never runs if the limit has stopped the script at the crossing's return.
 */

$lower = static function (Sandbox $sandbox, bool $billHostTime): void {
	$sandbox->setLimits(new Limits(cpuSeconds: 0.05, wallClockSeconds: 50.0, outputBytes: 0, billHostTime: $billHostTime));
};

/** @var Sandbox|null $current */
$current = null;
$billHostTimeNow = false;

final class LoweringFileSystem implements RangedFileSystem
{
	/** @var callable */
	public $onCall;

	public function exists(string $path): bool { ($this->onCall)(); return true; }
	public function stat(string $path): ?FileStat { ($this->onCall)(); return new FileStat(1, 0); }
	public function read(string $path): string { ($this->onCall)(); return 'x'; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
	public function readRange(string $path, int $offset, int $length): string { ($this->onCall)(); return 'x'; }
	public function writeRange(string $path, int $offset, string $data): void {}
	public function truncate(string $path, int $size): void {}
}

final class LoweringResolver implements ModuleResolver
{
	/** @var callable */
	public $onCall;

	public function resolve(string $name, string $requestedBy): ?ModuleSource
	{
		($this->onCall)();

		return new ModuleSource('return 1', '=' . $name);
	}
}

$burn = 'while os.clock() < 0.08 do end';
$after = "local function after() marker = 'after' end";

$scripts = [
	'function callback' => ['host.lower()', false],
	'output callback' => ["print('x')", false],
	'module resolver' => ["require('m')", false],
	'file system' => ["local handle = io.open('/f', 'r') handle:close()", true],
];

foreach ([false, true] as $billHostTime) {
	foreach ($scripts as $label => [$crossing, $needsFileSystem]) {
		$filesystem = new LoweringFileSystem();
		$resolver = new LoweringResolver();
		$onCall = static function () use (&$current, &$billHostTimeNow, $lower): void {
			$lower($current, $billHostTimeNow);
		};
		$filesystem->onCall = $onCall;
		$resolver->onCall = $onCall;
		$billHostTimeNow = $billHostTime;

		$current = new Sandbox(new SandboxConfig(
			capabilities: (new Capabilities())->with(vfs: $needsFileSystem, require: !$needsFileSystem),
			limits: new Limits(cpuSeconds: 5.0, wallClockSeconds: 50.0, outputBytes: 0, billHostTime: $billHostTime),
			filesystem: $filesystem,
			moduleResolver: $resolver,
			outputMode: OutputMode::Callback,
			outputCallback: $onCall,
		));
		$current->registerLibrary('host', ['lower' => static function () use ($onCall): int {
			$onCall();

			return 1;
		}]);

		try {
			(void) $current->eval("marker = 'before' $after $burn $crossing after()", '=lowered');
			$outcome = 'completed';
		} catch (CpuLimitError) {
			$outcome = 'CpuLimitError';
		}

		printf(
			"%-8s %-17s %s, marker %s\n",
			$billHostTime ? 'billed' : 'unbilled',
			$label,
			$outcome,
			$current->getGlobal('marker'),
		);
		$current->close();
	}
}

?>
--EXPECT--
unbilled function callback CpuLimitError, marker before
unbilled output callback   CpuLimitError, marker before
unbilled module resolver   CpuLimitError, marker before
unbilled file system       CpuLimitError, marker before
billed   function callback CpuLimitError, marker before
billed   output callback   CpuLimitError, marker before
billed   module resolver   CpuLimitError, marker before
billed   file system       CpuLimitError, marker before
