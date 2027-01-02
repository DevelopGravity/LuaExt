--TEST--
Closing a sandbox whose queued destructors throw exceptions around one shared exception releases all of them, and a worker that does it many times returns to its baseline memory
--EXTENSIONS--
luaext
--INI--
max_execution_time=100
memory_limit=256M
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Two proxies are dropped, then the sandbox is closed with their destructors still queued. Each
// destructor throws a new exception around one cached exception, so the second cannot be chained to
// the first and is queued for release. A close finishes its own passes first: the exception must be
// released by it, not kept until the request ends, which in a long-running worker is the life of
// the process.

final class Heavy extends LogicException
{
	public static int $destructed = 0;
	public string $payload = '';

	public function __destruct()
	{
		self::$destructed++;
	}
}

final class Doorstop
{
	public static ?Throwable $cached = null;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		$heavy = new Heavy('wrapper', 0, self::$cached);
		$heavy->payload = str_repeat('p', 256 * 1024);

		throw $heavy;
	}
}

function oneRound(): void
{
	Doorstop::$cached = new Exception('cached');
	$sandbox = new Sandbox(new SandboxConfig(capabilities: new Capabilities(gcControl: true)));
	$sandbox->registerClass(Doorstop::class);
	(void) $sandbox->eval('do local first = Doorstop.new() local second = Doorstop.new() end return 1');

	try {
		$sandbox->close();
	} catch (Throwable $thrown) {
		$thrown = null;
	}

	Doorstop::$cached = null;
}

for ($warmup = 0; $warmup < 5; $warmup++) {
	oneRound();
}

gc_collect_cycles();
Heavy::$destructed = 0;
$baseline = memory_get_usage();

$rounds = 60;

for ($round = 0; $round < $rounds; $round++) {
	oneRound();
}

gc_collect_cycles();
$growth = memory_get_usage() - $baseline;

echo 'wrappers destructed: ', Heavy::$destructed, ' of ', 2 * $rounds, "\n";
echo 'memory kept after ', $rounds, ' closed sandboxes: ', $growth < 1024 * 1024 ? 'none' : $growth . ' bytes', "\n";
?>
--EXPECT--
wrappers destructed: 120 of 120
memory kept after 60 closed sandboxes: none
