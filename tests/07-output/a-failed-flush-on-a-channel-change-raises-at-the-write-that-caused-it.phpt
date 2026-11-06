--TEST--
A callback that throws while a channel change flushes raises at the write that changed channel
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Switching from stderr to stdout flushes the pending stderr bytes first. If the
// callback throws during that flush, the print that caused the switch is the
// write that fails.

// 1. A RuntimeError is catchable, and pcall reports it at the print.
$calls = [];
$catchable = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk) use (&$calls): void {
		$calls[] = $chunk;

		if (count($calls) === 1) {
			throw new RuntimeError('the log is full');
		}
	},
	outputChunkBytes: 1000,
));

var_dump($catchable->eval('
	io.stderr:write("e")
	local ok, err = pcall(print, "x")
	local again, second = pcall(print, "y")
	return ok, tostring(err), again, tostring(second)
'));
// No stale exception is left for the host after the script returns.
$catchable->close();
echo "calls=", count($calls), "\n";

// 2. Anything else is fatal: the script stops and the host gets the object. A
// statement that ran afterwards would raise a different error and fail the catch.
$broken = new LogicException('the sink is misconfigured');
$fatal = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk) use ($broken): never {
		throw $broken;
	},
	outputChunkBytes: 1000,
));

try {
	(void) $fatal->eval('io.stderr:write("e") pcall(print, "x") error("statement after the failure ran")');
	echo "HOST FAILURE SWALLOWED\n";
} catch (LogicException $error) {
	printf("fatal same-object=%s\n", var_export($error === $broken, true));
}

// The bytes the failed write left behind are still owed, so teardown offers
// them to the callback again; its failure is the host's to see, not a crash.
try {
	$fatal->close();
} catch (LogicException) {
	echo "close rethrew\n";
}

// A stdout partial line followed by an io.stderr write reports the same way.
$failures = 0;
$writer = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk) use (&$failures): void {
		if ($failures++ === 0) {
			throw new RuntimeError('refused');
		}
	},
	outputChunkBytes: 1000,
));

var_dump($writer->eval('
	io.write("o")
	local ok, err = pcall(function() io.stderr:write("e") end)
	return ok, tostring(err)
'));
$writer->close();

// 4. When the write that changed channel also overruns the memory budget, the
// callback's exception still wins over the budget error.
$memoryFailures = 0;
$tight = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk) use (&$memoryFailures): void {
		if ($memoryFailures++ === 0) {
			throw new RuntimeError('refused before the budget');
		}
	},
	outputChunkBytes: 4000000,
	limits: new Limits(memoryBytes: 3000000, outputBytes: 0),
));

var_dump($tight->eval('
	local big = string.rep("x", 1200000)
	io.stderr:write("e")
	local ok, err = pcall(io.write, big)
	return ok, tostring(err)
'));
$tight->close();

?>
--EXPECT--
array(4) {
  [0]=>
  bool(false)
  [1]=>
  string(15) "the log is full"
  [2]=>
  bool(true)
  [3]=>
  string(3) "nil"
}
calls=2
fatal same-object=true
close rethrew
array(2) {
  [0]=>
  bool(false)
  [1]=>
  string(7) "refused"
}
array(2) {
  [0]=>
  bool(false)
  [1]=>
  string(25) "refused before the budget"
}
