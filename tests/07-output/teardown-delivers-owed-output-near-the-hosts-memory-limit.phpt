--TEST--
Output still owed when the sandbox ends is delivered even when PHP is near its memory_limit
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
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A write whose first piece PHP has no room to copy is refused and leaves every
// byte owed. However the sandbox ends afterwards -- close(), the last reference
// dropped, destruction during an unwinding host exception, request shutdown --
// the owed bytes go to the callback instead of being dropped, and nothing throws:
// the teardown flush hands the whole remainder over without a copy. One piece is
// then larger than outputChunkBytes.

/** Allocate so that `$left` bytes remain below memory_limit. */
function leave_room(int $left): string
{
	return str_repeat('h', max(0, 64 * 1024 * 1024 - memory_get_usage(true) - $left));
}

/**
 * A sandbox with 5001 bytes owed that PHP had no room to copy a piece of.
 *
 * The first print leaves the buffer allocated, so the second needs no growth and
 * the only thing PHP can refuse is the copy for the callback. `$received` is
 * what the callback has been given; the first print's bytes are already in it.
 */
function owing_sandbox(int &$received): Sandbox
{
	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStandardError) use (&$received): void {
			$received += strlen($chunk);
		},
		outputChunkBytes: 1000,
	));

	$sandbox->registerLibrary('host', [
		'squeeze' => static function (): void {
			$GLOBALS['filler'] = leave_room(1024 * 1024);
		},
	]);

	try {
		(void) $sandbox->eval('print(("w"):rep(6000)) host.squeeze() print(("x"):rep(5000))', '=owing');
		echo "NO REFUSAL\n";
	} catch (MemoryLimitError) {
		// The write is refused; the bytes stay owed.
	}

	return $sandbox;
}

$delivered = 6001;

// 1. close(), in a finally after the refusal.
$received = 0;
$sandbox = owing_sandbox($received);

try {
	echo 'before: ', $received - $delivered, "\n";
} finally {
	$sandbox->close();
}

echo 'close: ', $received - $delivered, "\n";
$filler = null;

// 2. The last reference dropped.
$received = 0;
$sandbox = owing_sandbox($received);
$sandbox = null;
echo 'dropped: ', $received - $delivered, "\n";
$filler = null;

// 3. Destroyed while a host exception unwinds: the host's exception is the one
// the caller sees, with no MemoryLimitError in its chain.
$received = 0;
$filler = null;

function unwinding(int &$received): void
{
	$sandbox = owing_sandbox($received);

	throw new RuntimeException('host failure');
}

try {
	unwinding($received);
} catch (Throwable $error) {
	echo get_class($error), ': ', $error->getMessage(), ' previous=', var_export($error->getPrevious(), true),
		' delivered=', $received - $delivered, "\n";
}

$filler = null;

// 4. Request shutdown: the sandbox is still alive when the script ends, and the
// callback reports from inside the teardown.
$survivor = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStandardError): void {
		if ($GLOBALS['filler'] !== null) {
			echo 'shutdown delivered: ', strlen($chunk), "\n";
		}
	},
	outputChunkBytes: 1000,
));
$survivor->registerLibrary('host', [
	'squeeze' => static function (): void {
		$GLOBALS['filler'] = leave_room(1024 * 1024);
	},
]);

try {
	(void) $survivor->eval('print(("w"):rep(6000)) host.squeeze() print(("x"):rep(5000))', '=owing');
} catch (MemoryLimitError) {
}

echo "script ends\n";

?>
--EXPECT--
before: 0
close: 5001
dropped: 5001
RuntimeException: host failure previous=NULL delivered=5001
script ends
shutdown delivered: 5001
