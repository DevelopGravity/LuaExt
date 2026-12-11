--TEST--
An exit() raised while the request-shutdown sweep closes a sandbox still closes every sandbox behind it
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

function run_child(string $script, int $deadlineSeconds = 15): array
{
    $file = tempnam(sys_get_temp_dir(), 'luaext-sweep-') . '.php';
    file_put_contents($file, "<?php\n" . $script);

    // The sandboxes whose close the exit() cuts short are abandoned, not closed:
    // after a bailout, luaext_sandbox_close deliberately leaks a Lua heap rather
    // than run its finalisers (see the comment there). An ASan build's
    // LeakSanitizer reports that heap when the child exits, and the report would
    // land in the output compared below, so the child runs with leak detection
    // off. Memory errors are still reported.
    $environment = getenv();
    $environment['ASAN_OPTIONS'] = ltrim(($environment['ASAN_OPTIONS'] ?? '') . ':detect_leaks=0', ':');

    $process = proc_open(
        [PHP_BINARY, '-n', '-d', 'max_execution_time=30',
         '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=luaext', $file],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        null,
        $environment,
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
    use DevelopGravity\LuaExt\{Sandbox, SandboxConfig, OutputMode};

    // The unterminated io.write stays buffered until close, so each marker line
    // proves that sandbox's close really ran. a and c exit() from the flush.
    $make = static function (string $name, bool $exits) use ($marker): Sandbox {
        $sandbox = new Sandbox(new SandboxConfig(
            outputMode: OutputMode::Callback,
            outputCallback: static function (string $chunk) use ($marker, $name, $exits): void {
                file_put_contents($marker, "$name torn down\n", FILE_APPEND);
                if ($exits) { exit(9); }
            },
        ));
        (void) $sandbox->eval('io.write("x")');
        return $sandbox;
    };

    $a = $make('a', true);
    $b = $make('b', false);
    $c = $make('c', true);
    $d = $make('d', false);

    // Its exit() bails out of shutdown_destructors, which marks every object
    // destructed, so the RSHUTDOWN sweep (not a destructor) closes all four.
    final class Trigger { public function __destruct() { exit(3); } }
    $trigger = new Trigger();
    PHP;

[$output, $status] = run_child($script);
$lines = explode("\n", trim((string) file_get_contents($marker)));
sort($lines);
printf("%s\nstatus: %s\nmarker: %s\n", rtrim("output: " . $output), $status, implode(', ', $lines));
unlink($marker);

--EXPECT--
output:
status: 9
marker: a torn down, b torn down, c torn down, d torn down
