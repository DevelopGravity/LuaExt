--TEST--
A chunk-cache store the memory budget refuses costs a recompile, never the call
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The cache table grows at 1024 entries, so a store near that size needs fresh
// memory. With the budget nearly spent the store is refused: the chunk must
// still run, and the host must see its result or an honest memory refusal,
// never "attempt to call a string value".
$outcomes = [];
$bad = 0;

foreach ([1022, 1023] as $count) {
	for ($room = 2000; $room < 90000; $room += 8000) {
		$sandbox = new Sandbox(new SandboxConfig(
			limits: new Limits(memoryBytes: 1024 * 1024, cpuSeconds: 20.0, maxCachedChunks: 9000),
			cacheCompiledChunks: true,
		));

		for ($i = 0; $i < $count; $i++) {
			(void) $sandbox->eval("return $i");
		}

		(void) $sandbox->eval('collectgarbage()');
		$sandbox->setGlobal('pad', str_repeat('p', max(1, 1024 * 1024 - $sandbox->stats()->memoryBytes - $room)));

		for ($attempt = 0; $attempt < 3; $attempt++) {
			try {
				(void) $sandbox->eval('return 77' . str_repeat(' ', $attempt));
				$label = 'ok';
			} catch (Throwable $thrown) {
				$label = basename(str_replace('\\', '/', $thrown::class));

				if (str_contains($thrown->getMessage(), 'attempt to call')) {
					$bad++;
				}
			}

			$outcomes[$label] = true;
		}

		$sandbox->close();
	}
}

var_dump($bad);
var_dump(isset($outcomes['ok']));

?>
--EXPECT--
int(0)
bool(true)
