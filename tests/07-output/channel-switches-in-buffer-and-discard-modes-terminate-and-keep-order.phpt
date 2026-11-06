--TEST--
Interleaved stdout and stderr writes in Buffer and Discard modes terminate and keep their bytes
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$buffer = new Sandbox(new SandboxConfig());
(void) $buffer->eval('io.write("o") io.stderr:write("e") io.write("p") io.stderr:write("f")');
var_dump($buffer->takeOutput());
$buffer->close();

$discard = new Sandbox(new SandboxConfig(outputMode: OutputMode::Discard));
(void) $discard->eval('io.write("o") io.stderr:write("e") io.write("p")');
var_dump($discard->takeOutput());
$discard->close();

?>
--EXPECT--
string(4) "oepf"
string(0) ""
