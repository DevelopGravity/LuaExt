--TEST--
Handing the output buffer to the callback when a copy does not fit allocates nothing, so it cannot end the process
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

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A buffer that grew to 4 MiB for a 3 MiB write keeps that capacity. A later
// 1 900 000 byte write fits in it, and the copy for the callback does not fit
// in the 1 MiB PHP has left, so the buffer itself is handed over. Trimming it
// first would reallocate a huge block down to a size class below 2 MiB: an
// allocation and a copy at exactly the moment memory is gone, which PHP answers
// by ending the process. Handed over untrimmed, every byte arrives.
$received = 0;
$filler = null;

$sandbox = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStandardError) use (&$received): void {
		$received += strlen($chunk);
	},
	outputChunkBytes: 0,
	limits: new Limits(memoryBytes: 256 * 1024 * 1024, outputBytes: 64 * 1024 * 1024, wallClockSeconds: 30.0),
));

$sandbox->registerLibrary('host', [
	'squeeze' => static function () use (&$filler): void {
		$filler = str_repeat('h', max(0, 64 * 1024 * 1024 - memory_get_usage(true) - 1024 * 1024));
	},
]);

(void) $sandbox->eval(
	'io.write(("a"):rep(3 * 1024 * 1024)) local block = ("b"):rep(1900000) host.squeeze() io.write(block)',
	'=handover',
);

var_dump($received === 3 * 1024 * 1024 + 1900000);

$filler = null;
$sandbox->close();

?>
--EXPECT--
bool(true)
