--TEST--
A host that ends the request from inside a callback actually ends it
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Sandbox;

// exit() FROM INSIDE A CALLBACK IS NOT AN EXCEPTION, AND IS NOT A BAILOUT EITHER.
//
// An internal function is on the stack when a Lua-invoked callback runs, so PHP
// cannot longjmp past it. Instead it sets EG(exception) to a sentinel built by
// zend_create_unwind_exit() -- an object that implements nothing, whose only job
// is to unwind the VM.
//
// The sandbox passes a pending unwind or graceful exit through untouched. It is
// not a host exception, so it is never retained on the Lua error value and never
// cleared. Clearing it would cancel the exit, and re-throwing it would fail,
// because the sentinel is not a Throwable: PHP reports "Cannot throw objects that
// do not implement Throwable". A host that calls exit() must exit, and its exit
// status must survive the sandbox.
//
// The status is what this test really pins. A message can be argued about; an
// exit code of 3 either survives the sandbox or it does not.

$script = <<<'PHP'
    use DevelopGravity\LuaExt\Sandbox;

    $sandbox = new Sandbox();
    $sandbox->registerLibrary('host', [
        'stop' => static function (): void {
            exit(3);
        },
    ]);

    echo "before\n";
    (void) $sandbox->eval('host.stop() return "unreachable"', '=exiting');
    echo "AFTER -- the exit was cancelled\n";
    PHP;

$file = tempnam(sys_get_temp_dir(), 'luaext-exit-') . '.php';
file_put_contents($file, "<?php\n" . $script);

// The bare name, not a file: PHP itself applies the platform prefix and
// suffix (luaext.so here, php_luaext.dll on the Windows build CI tests), so
// this command works wherever the parent process does.
$command = sprintf(
    '%s -n -d extension_dir=%s -d extension=luaext %s 2>&1',
    escapeshellarg(PHP_BINARY),
    escapeshellarg(ini_get('extension_dir')),
    escapeshellarg($file),
);

exec($command, $output, $status);
unlink($file);

printf("output: %s\n", implode(' | ', $output));
printf("status: %d\n", $status);

?>
--EXPECT--
output: before
status: 3
