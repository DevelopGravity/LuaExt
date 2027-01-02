--TEST--
Everything a host call allocates for its arguments is asked of PHP's memory_limit, not just the argument array
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// USE_ZEND_ALLOC=0 turns memory_limit into a dead letter, so nothing here would
// be refused.
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=64M
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;

// The engine copies a call's arguments to a frame as large as the argument array,
// and a variadic callee (or a __call trampoline) collects them in one more,
// rounded up to a power of two. With 100 000 arguments that is about 5 MiB in
// all against 1.6 MiB for the array alone, so the band that used to end the
// process is a host with 3.6 to 5.2 MiB left. Default limits throughout.

final class Dynamic
{
	public function __call(string $method, array $arguments): int
	{
		return count($arguments);
	}
}

final class Gatherer
{
	public int $count = 0;

	#[LuaMethod]
	public function __construct(int ...$values)
	{
		$this->count = count($values);
	}

	#[LuaMethod]
	public function constructed(): int
	{
		return $this->count;
	}

	#[LuaMethod]
	public function gather(int ...$values): int
	{
		return count($values);
	}
}

/** Allocate so that `$left` bytes remain below memory_limit. */
function leave_room(int $left): string
{
	$room = 64 * 1024 * 1024 - memory_get_usage(true);

	return str_repeat('h', max(0, $room - $left));
}

$sandbox = new Sandbox();
$sandbox->registerLibrary('host', [
	'spread' => static fn (int ...$values): int => count($values),
	'virtual' => [new Dynamic(), 'anything'],
	'plain' => static fn (int $first): int => $first,
]);
$sandbox->registerClass(Gatherer::class);

$prelude = 'local values = {} for index = 1, 100000 do values[index] = index end ';

$cases = [
	'variadic' => 'return host.spread(table.unpack(values, 1, 100000))',
	'__call' => 'return host.virtual(table.unpack(values, 1, 100000))',
	'method' => 'return Gatherer.new():gather(table.unpack(values, 1, 100000))',
	'constructor' => 'return Gatherer.new(table.unpack(values, 1, 100000)):constructed()',
];

foreach ($cases as $name => $body) {
	$filler = leave_room((int) (4.5 * 1024 * 1024));

	try {
		(void) $sandbox->eval($prelude . $body, '=case');
		echo "$name: NO REFUSAL\n";
	} catch (MemoryLimitError) {
		echo "$name: MemoryLimitError\n";
	}

	unset($filler);

	// With room again the same call goes through.
	printf("%s: %d\n", $name, $sandbox->eval($prelude . $body, '=case')[0]);
}

// A plain callable with the same pile of arguments is refused by its own arity
// or by memory, but never ends the process, and one with a single argument is
// still served at 4.5 MiB.
$filler = leave_room((int) (4.5 * 1024 * 1024));

try {
	(void) $sandbox->eval($prelude . 'return host.plain(table.unpack(values, 1, 100000))', '=case');
	echo "plain: NO REFUSAL\n";
} catch (\Throwable $error) {
	echo "plain: refused\n";
}

var_dump($sandbox->eval('return host.plain(7)')[0]);

unset($filler);

echo "host survived\n";

$sandbox->close();

?>
--EXPECT--
variadic: MemoryLimitError
variadic: 100000
__call: MemoryLimitError
__call: 100000
method: MemoryLimitError
method: 100000
constructor: MemoryLimitError
constructor: 100000
plain: refused
int(7)
host survived
