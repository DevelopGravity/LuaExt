--TEST--
A second sandbox is still torn down when the first one's teardown ends in exit()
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

$marker = tempnam(sys_get_temp_dir(), 'luaext-marker-');
$script = '$marker = ' . var_export($marker, true) . ';' . <<<'PHP'
    use DevelopGravity\LuaExt\{Sandbox, SandboxConfig, Limits, OutputMode};
    use DevelopGravity\LuaExt\Exception\RuntimeError;

    final class ExitingError extends RuntimeError
    {
        public function __destruct() { echo "destructor: calling exit\n"; exit(7); }
    }

    // An unterminated line stays buffered until the sandbox is closed (a completed
    // line is handed to the callback straight away), so a marker written from the
    // callback proves the close really ran.
    $survivor = new Sandbox(new SandboxConfig(
        outputMode: OutputMode::Callback,
        outputCallback: static function (string $chunk) use ($marker): void {
            file_put_contents($marker, "survivor torn down: " . $chunk . "\n", FILE_APPEND);
        },
    ));
    (void) $survivor->eval('io.write("flushed at close")');

    $exiter = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 8 * 1024 * 1024)));
    $exiter->registerLibrary('h', ['fail' => static function (): never { throw new ExitingError('small'); }]);
    (void) $exiter->eval('local ok, e = pcall(h.fail) keep = e return ok');
    PHP;

[$output, $status] = run_child($script);
printf("output: %s\nstatus: %s\nmarker: %s\n", $output, $status, trim((string) file_get_contents($marker)));
unlink($marker);

--EXPECT--
output: destructor: calling exit
status: 7
marker: survivor torn down: flushed at close
