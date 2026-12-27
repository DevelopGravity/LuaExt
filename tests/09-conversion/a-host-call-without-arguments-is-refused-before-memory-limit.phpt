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

// The PHP objects behind finalised proxies are released only when the outermost
// call returns, and the sandbox's own budget does not count them. A loop that makes
// and drops them therefore grows PHP's memory with Lua's staying small, so the
// check against PHP's own headroom is all that stands between the loop and an
// uncatchable "Allowed memory size exhausted". It must hold with and without
// arguments.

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
	'callback, no argument' => 'while true do local o = host.row() end',
	'callback, one argument' => 'local i = 0 while true do i = i + 1 local o = host.rowfor(i) end',
	'static factory' => 'while true do local o = Small.make() end',
	'constructor' => 'while true do local o = Small.new() end',
	'instance method' => 'local o = Small.new() while true do local p = o:next() end',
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
