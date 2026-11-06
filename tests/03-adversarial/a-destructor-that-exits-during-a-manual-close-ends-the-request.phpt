--TEST--
A destructor's exit() during a manual close ends the request with its status
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

function run_child(string $script, int $deadlineSeconds = 15): array
{
    $file = tempnam(sys_get_temp_dir(), 'luaext-exit-') . '.php';
    file_put_contents($file, "<?php\n" . $script);

    $process = proc_open(
        [PHP_BINARY, '-n', '-d', 'max_execution_time=30',
         '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=luaext', $file],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
    );
    stream_set_blocking($pipes[1], false);

    $output = '';
    $status = null;
    $deadline = microtime(true) + $deadlineSeconds;

    while (true) {
        $output .= stream_get_contents($pipes[1]);
        $state = proc_get_status($process);

        if (!$state['running']) {
            $status = $state['exitcode']; // only valid on the first poll after exit
            break;
        }

        if (microtime(true) > $deadline) {
            proc_terminate($process, 9);
            $status = 'HUNG';
            break;
        }

        usleep(20000);
    }

    $output .= stream_get_contents($pipes[1]);
    proc_close($process);
    unlink($file);

    return [trim(str_replace("\n", ' | ', trim($output))), $status];
}

// A PHP frame exists here, so exit() arrives as an unwind_exit exception rather than a
// bailout. This case pins that second exit() mechanism; the bailout path is not exercised here.
$script = <<<'PHP'
    use DevelopGravity\LuaExt\{Sandbox, SandboxConfig, Limits};
    use DevelopGravity\LuaExt\Exception\RuntimeError;

    final class ExitingError extends RuntimeError
    {
        public function __destruct() { echo "destructor: calling exit\n"; exit(7); }
    }

    $sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 8 * 1024 * 1024)));
    $sandbox->registerLibrary('h', ['fail' => static function (): never { throw new ExitingError('small'); }]);
    (void) $sandbox->eval('local ok, e = pcall(h.fail) keep = e return ok');
    $sandbox->close();
    echo "AFTER -- the exit was cancelled\n";
    PHP;

[$output, $status] = run_child($script);
printf("output: %s\nstatus: %s\n", $output, $status);

--EXPECT--
output: destructor: calling exit
status: 7
