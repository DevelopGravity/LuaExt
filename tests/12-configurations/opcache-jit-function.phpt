--TEST--
Every way into a sandbox method works under opcache with the function JIT
--EXTENSIONS--
luaext
opcache
--SKIPIF--
<?php
// run-tests.php does not apply a test's --INI-- to its --SKIPIF--, so ask a child
// that has the JIT configured the way the test will.
$command = escapeshellarg(PHP_BINARY) . ' -n -d display_startup_errors=0'
	. ' -d opcache.enable=1 -d opcache.enable_cli=1'
	. ' -d opcache.jit=function -d opcache.jit_buffer_size=64M'
	. ' -r ' . escapeshellarg('echo opcache_get_status(false)["jit"]["on"] ?? false ? "yes" : "no";')
	. ' 2>&1';

if (trim((string) shell_exec($command)) !== 'yes') {
	echo "skip this PHP has no JIT";
}
?>
--INI--
display_startup_errors=0
opcache.enable=1
opcache.enable_cli=1
opcache.jit=function
opcache.jit_buffer_size=64M
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/every-entry-path.inc';

$status = opcache_get_status(false);
echo is_array($status) && ($status["jit"]["on"] ?? false) && ini_get("opcache.jit") === "function"
	? "configuration active\n" : "configuration NOT active: jit\n";

run_every_entry_path();
?>
--EXPECT--
configuration active
static: yes
eval: [42]
compiled function: [1000]
callback into Lua: [4]
first-class callable: [7]
reflection: [8]
repeated calls: 6000
closed sandbox: ClosedSandboxError
limit: CpuLimitError
