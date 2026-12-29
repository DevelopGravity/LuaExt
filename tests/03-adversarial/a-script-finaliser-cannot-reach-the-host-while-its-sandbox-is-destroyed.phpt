--TEST--
A script's __gc function that calls a host function does not reach the host while its sandbox is destroyed, with or without an exception on its way out
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;

// The finalisers of a sandbox run when its interpreter is closed, after the sandbox is marked
// closed; a host call from one is refused before it reaches PHP, so what the host function
// would have thrown cannot take the place of the exception on its way out.

function describe(Throwable $thrown): string
{
	$chain = [];

	for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
		$chain[] = get_class($link) . ':' . $link->getMessage();
	}

	return implode(' <- ', $chain);
}

$notes = [];

function build(string $mode): Sandbox
{
	global $notes;

	$sandbox = new Sandbox();
	$sandbox->registerLibrary('host', [
		'note' => static function (string $message) use (&$notes, $mode): int {
			$notes[] = $message;

			if ($mode === 'throws') {
				throw new LogicException('from the host function');
			}

			return 1;
		},
	]);
	(void) $sandbox->eval('g = setmetatable({}, {__gc = function() host.note("finaliser ran") end})');

	return $sandbox;
}

foreach (['returns', 'throws'] as $mode) {
	foreach (['an exception on its way out', 'nothing on its way out'] as $situation) {
		$notes = [];

		try {
			(static function () use ($mode, $situation): void {
				$sandbox = build($mode);

				if ($situation === 'an exception on its way out') {
					throw new RuntimeException('own');
				}
			})();
			echo "$mode, $situation: returned";
		} catch (Throwable $caught) {
			echo "$mode, $situation: ", describe($caught);
		}

		echo ', host calls: ', json_encode($notes), "\n";
	}
}
?>
--EXPECT--
returns, an exception on its way out: RuntimeException:own, host calls: []
returns, nothing on its way out: returned, host calls: []
throws, an exception on its way out: RuntimeException:own, host calls: []
throws, nothing on its way out: returned, host calls: []
