--TEST--
A sandbox destroyed while an exception is under way, or on a function's return, behaves the same under opcache with the function JIT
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
max_execution_time=60
opcache.enable=1
opcache.enable_cli=1
opcache.jit=function
opcache.jit_buffer_size=64M
opcache.jit_hot_func=1
opcache.jit_hot_loop=1
opcache.jit_hot_return=1
opcache.jit_hot_side_exit=1
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/destroyed-sandbox-paths.inc';

$status = opcache_get_status(false);
echo is_array($status) && ($status["jit"]["on"] ?? false) && ini_get("opcache.jit") === "function"
	? "configuration active\n" : "configuration NOT active: jit\n";

run_destroyed_sandbox_paths();
?>
--EXPECT--
configuration active
destroyed_path_throws_one: caught destructor 1 <- own, finally ran, delivered ["owed"]
destroyed_path_throws_two: caught destructor 2 <- destructor 1 <- own, finally ran, delivered ["owed"]
destroyed_path_returns_one: caught destructor 1, finally ran, delivered ["owed"]
destroyed_path_returns_two: caught destructor 2 <- destructor 1, finally ran, delivered ["owed"]
destroyed_path_throws_none: caught own, finally ran, delivered ["owed"]
destroyed_path_throws_callback: caught from the callback <- own, finally ran, delivered ["owed"]
destroyed_path_throws_callback_and_destructor: caught destructor 1 <- from the callback <- own, finally ran, delivered ["owed"]
destroyed_path_returns_callback: caught from the callback, finally ran, delivered ["owed"]
destroyed_path_in_a_generator: caught destructor 2 <- destructor 1, finally ran, delivered ["owed"]
destroyed_path_in_a_fiber: caught destructor 2 <- destructor 1 <- own, finally ran, delivered ["owed"]
destroyed_path_unset_in_a_statement: caught destructor 2 <- destructor 1, finally ran, delivered ["owed"]
destroyed_path_under_its_own_handler: returned 'its own catch got destructor 2 <- destructor 1', finally ran, delivered ["owed"]
