--TEST--
A sandbox that is destroyed together with its suspended Fiber releases every host object it holds
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
memory_limit=512M
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Destroying a suspended Fiber unwinds it with a graceful exit pending, and a sandbox local to it
// is destroyed meanwhile. Its close must still release every proxied object, or each cancelled
// Fiber of an event loop keeps its megabytes for the life of the process.

final class Heavy
{
	public static int $destructed = 0;
	private string $payload;

	#[LuaMethod]
	public function __construct()
	{
		$this->payload = str_repeat('h', 1024 * 1024);
	}

	public function __destruct()
	{
		self::$destructed++;
	}
}

final class Backend implements FileSystem
{
	public function exists(string $path): bool { return false; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
	public function mkdir(string $path): void {}
}

const FIBERS = 10;
const ROUNDS = 6;

function buildSandbox(string $variant): Sandbox
{
	$owedOutput = $variant === 'output owed';
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: new Backend(),
		outputMode: $owedOutput ? OutputMode::Callback : OutputMode::Buffer,
		outputCallback: $owedOutput ? static function (string $chunk, bool $isStandardError): void {} : null,
		outputChunkBytes: $owedOutput ? 1024 * 1024 : 0,
	));
	$sandbox->registerClass(Heavy::class);
	$sandbox->registerLibrary('host', [
		'pause' => static function (): void {
			Fiber::suspend('paused inside the callback');
		},
	]);

	return $sandbox;
}

/** One round: FIBERS suspended Fibers, each with its own sandbox, destroyed while suspended. */
function runRound(string $variant): int
{
	Heavy::$destructed = 0;
	unset($fiber);
	$fibers = [];

	for ($index = 0; $index < FIBERS; $index++) {
		$fiber = new Fiber(static function () use ($variant): void {
			$sandbox = buildSandbox($variant);
			$keep = 'held = {Heavy.new(), Heavy.new()} ';

			switch ($variant) {
				case 'idle':
					(void) $sandbox->eval($keep . 'return 1');
					Fiber::suspend('idle');
					break;
				case 'in a callback':
					(void) $sandbox->eval($keep . 'host.pause() return 1');
					break;
				case 'file open':
					(void) $sandbox->eval($keep . 'local file = io.open("/f", "w") file:write("x") host.pause() return 1');
					break;
				case 'output owed':
					(void) $sandbox->eval($keep . 'io.write("owed") host.pause() return 1');
					break;
			}
		});
		$fiber->start();
		$fibers[] = $fiber;
	}

	unset($fiber);
	$fibers = [];
	gc_collect_cycles();

	return Heavy::$destructed;
}

foreach (['idle', 'in a callback', 'file open', 'output owed'] as $variant) {
	runRound($variant);
	gc_collect_cycles();
	$baseline = memory_get_usage();
	$destructed = [];

	for ($roundNumber = 0; $roundNumber < ROUNDS; $roundNumber++) {
		$destructed[] = runRound($variant);
	}

	gc_collect_cycles();
	$grown = memory_get_usage() - $baseline;
	printf(
		"%s: destructed %s of %d per round, memory grew %s\n",
		$variant,
		implode(',', array_unique($destructed)),
		FIBERS * 2,
		$grown < 4 * 1024 * 1024 ? 'by less than 4 MiB' : sprintf('by %d MiB', intdiv($grown, 1048576)),
	);
}
?>
--EXPECT--
idle: destructed 20 of 20 per round, memory grew by less than 4 MiB
in a callback: destructed 20 of 20 per round, memory grew by less than 4 MiB
file open: destructed 20 of 20 per round, memory grew by less than 4 MiB
output owed: destructed 20 of 20 per round, memory grew by less than 4 MiB
