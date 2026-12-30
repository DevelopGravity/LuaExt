--TEST--
A chain of thousands of host objects, each destructor making the sandbox drop the next, is released from the callback windows under memory pressure once each, with no nesting
--EXTENSIONS--
luaext
--SKIPIF--
<?php
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=8M
max_execution_time=100
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The sandbox holds three thousand proxies. The script drops the first; its destructor calls
// the sandbox to drop the second, and so on. The objects reach the queue as the collector
// finalises their proxies, and each callback window under PHP's memory pressure releases
// what is queued, so the chain is walked by the windows and not by one destructor calling
// the next: the deepest destructor sits one level down, whatever the length of the chain.

const CHAIN = 3000;

final class Link
{
	public static ?Sandbox $sandbox = null;
	public static int $destructed = 0;
	public static int $depth = 0;
	public static int $deepest = 0;

	/** @var array<int, int> */
	public static array $times = [];

	public string $payload;

	#[LuaMethod]
	public function __construct(public int $index = 0)
	{
		$this->payload = str_repeat('x', 256);
	}

	public function __destruct()
	{
		self::$destructed++;
		self::$times[$this->index] = (self::$times[$this->index] ?? 0) + 1;
		self::$depth++;
		self::$deepest = max(self::$deepest, self::$depth);

		if (!self::$sandbox->isClosed()) {
			(void) self::$sandbox->eval('links[' . ($this->index + 1) . '] = nil');
		}

		self::$depth--;
	}
}

$sandbox = new Sandbox(new SandboxConfig(
	capabilities: new Capabilities(gcControl: true),
	limits: new Limits(cpuSeconds: 60.0, wallClockSeconds: 90.0, memoryBytes: null),
));
Link::$sandbox = $sandbox;
$sandbox->registerClass(Link::class);
$sandbox->registerLibrary('host', ['noop' => static fn() => null]);

(void) $sandbox->eval('links = {} for i = 1, ' . CHAIN . ' do links[i] = Link.new(i) end');
(void) $sandbox->eval('links[1] = nil collectgarbage() for round = 1, ' . (CHAIN + 50) . ' do host.noop() collectgarbage() end');
$sandbox->close();

$once = count(array_filter(Link::$times, static fn(int $times): bool => $times === 1));

echo 'destructed: ', Link::$destructed, ' of ', CHAIN, "\n";
echo 'each exactly once: ', $once === CHAIN ? 'yes' : "no ($once)", "\n";
echo 'deepest destructor nesting at most 2: ', Link::$deepest <= 2 ? 'yes' : 'no (' . Link::$deepest . ')', "\n";
?>
--EXPECT--
destructed: 3000 of 3000
each exactly once: yes
deepest destructor nesting at most 2: yes
