--TEST--
Bytes a callback wrote back before throwing during a channel-change flush are not relabelled
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// While handling the first stderr chunk the callback re-enters the sandbox,
// leaving stderr bytes pending, and then throws. The write that triggered the
// flush fails, and the pending stderr bytes must still arrive as stderr.

$received = [];
$sandbox = null;
$thrown = false;

$sandbox = new Sandbox(new SandboxConfig(
	outputMode: OutputMode::Callback,
	outputCallback: static function (string $chunk, bool $isStderr) use (&$received, &$sandbox, &$thrown): void {
		$received[] = ($isStderr ? 'E' : 'O') . ':' . $chunk;

		if (!$thrown) {
			$thrown = true;
			(void) $sandbox->eval('io.write("nested") io.stderr:write("ne")');

			throw new RuntimeError('refused');
		}
	},
	outputChunkBytes: 1000,
));

var_dump($sandbox->eval('
	io.stderr:write("e")
	local ok, err = pcall(io.write, "o")
	io.write("|")
	return ok, tostring(err)
'));
// The write whose bytes were dropped is a loss the host must be told about.
var_dump($sandbox->stats()->outputTruncated);
$sandbox->close();

echo implode(',', $received), "\n";

?>
--EXPECT--
array(2) {
  [0]=>
  bool(false)
  [1]=>
  string(7) "refused"
}
bool(true)
E:e,O:nested,E:ne,O:|
