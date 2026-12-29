--TEST--
A closure made from a __call method asks PHP's memory_limit for every argument it forwards, as the trampoline itself does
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
use DevelopGravity\LuaExt\Sandbox;

// Closure::fromCallable() leaves a __call method an internal function with no
// argument information, neither variadic nor typed. Its handler still collects every
// argument into one array, so the headroom check has to count those slots as it does
// for the trampoline itself. With 100 000 arguments the band that used to end the
// process is a few hundred KiB wide, and where it lies depends on what the host holds,
// so the call is made with 6 MiB of room first and then with every amount from 3 to 8 MiB in steps of 128 KiB: each one either goes
// through or is refused, and none ends the process.

final class Dynamic
{
	public function __call(string $method, array $arguments): int
	{
		return count($arguments);
	}
}

/** Allocate so that `$left` bytes remain below memory_limit. */
function leave_room(int $left): string
{
	$room = 64 * 1024 * 1024 - memory_get_usage(true);

	return str_repeat('h', max(0, $room - $left));
}

$object = new Dynamic();
$prelude = 'local values = {} for index = 1, 100000 do values[index] = index end ';
$body = 'return host.closure(table.unpack(values, 1, 100000))';
$refused = 0;
$served = 0;

// The first call is made with the amount that is in the band on a fresh heap; what the
// later ones leave behind moves it.
foreach (array_merge([48], range(24, 64)) as $steps) {
	$sandbox = new Sandbox();
	$sandbox->registerLibrary('host', [
		'closure' => Closure::fromCallable([$object, 'anything']),
	]);
	$filler = leave_room((int) ($steps * 128 * 1024));

	try {
		$count = $sandbox->eval($prelude . $body, '=case')[0];
		$count === 100000 ? $served++ : print("wrong count $count\n");
	} catch (MemoryLimitError) {
		$refused++;
	}

	unset($filler);

	// With room again the same call goes through.
	printf("%s", $sandbox->eval($prelude . $body, '=case')[0] === 100000 ? '' : "not served\n");
	$sandbox->close();
}

echo "host survived; some calls served: ", var_export($served > 0, true), ", some refused: ", var_export($refused > 0, true), "\n";

?>
--EXPECT--
host survived; some calls served: true, some refused: true
