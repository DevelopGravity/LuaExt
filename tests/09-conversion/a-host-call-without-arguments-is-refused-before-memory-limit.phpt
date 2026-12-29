--TEST--
A host call with no arguments is refused, catchably, when PHP has no memory left for it
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// run-tests.php -m (the valgrind leg) forces USE_ZEND_ALLOC=0, which turns
// memory_limit into a dead letter, so nothing here would be refused.
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=48M
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The sandbox's own budget does not count the PHP objects behind the proxies a
// script keeps. A loop that makes and keeps them therefore grows PHP's memory much
// faster than Lua's, so the check against PHP's own headroom is all that stands
// between the loop and an uncatchable "Allowed memory size exhausted". It must hold
// with and without arguments, and the sandbox must work again once the refused
// script has let go of them.

final class Small
{
	/** @var array<string, mixed> */
	public array $row;

	#[LuaMethod]
	public function __construct()
	{
		$this->row = ['id' => mt_rand(), 'name' => 'row ' . mt_rand(), 'tags' => [1, 2, 3]];
	}

	#[LuaMethod]
	public static function make(): Small
	{
		return new Small();
	}

	#[LuaMethod]
	public function next(): Small
	{
		return new Small();
	}
}

$cases = [
	'callback, no argument' => 'local kept = {} while true do kept[#kept + 1] = host.row() end',
	'callback, one argument' => 'local kept = {} while true do kept[#kept + 1] = host.rowfor(#kept) end',
	'static factory' => 'local kept = {} while true do kept[#kept + 1] = Small.make() end',
	'constructor' => 'local kept = {} while true do kept[#kept + 1] = Small.new() end',
	'instance method' => 'local o, kept = Small.new(), {} while true do kept[#kept + 1] = o:next() end',
];

foreach ($cases as $name => $script) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 30.0, wallClockSeconds: 30.0)));
	$sandbox->registerClass(Small::class);
	$sandbox->registerLibrary('host', [
		'row' => static fn(): Small => new Small(),
		'rowfor' => static fn(int $index): Small => new Small(),
	]);

	try {
		(void) $sandbox->eval($script);
		echo "$name: NOT REFUSED\n";
	} catch (MemoryLimitError $error) {
		$wording = str_contains($error->getMessage(), "PHP's memory_limit") ? 'names memory_limit' : 'WRONG: ' . $error->getMessage();
		$arguments = str_contains($error->getMessage(), 'argument(s)') ? 'counts arguments' : 'no argument count';
		echo "$name: refused, $wording, $arguments\n";
	}

	echo $sandbox->eval('return "works"')[0], "\n";
}
?>
--EXPECT--
callback, no argument: refused, names memory_limit, no argument count
works
callback, one argument: refused, names memory_limit, counts arguments
works
static factory: refused, names memory_limit, no argument count
works
constructor: refused, names memory_limit, no argument count
works
instance method: refused, names memory_limit, no argument count
works
