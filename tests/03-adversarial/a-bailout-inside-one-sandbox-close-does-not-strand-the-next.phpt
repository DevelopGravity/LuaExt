--TEST--
A bailout inside one sandbox's close does not strand the sandboxes behind it, even nested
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
    use DevelopGravity\LuaExt\{Sandbox, SandboxConfig, Limits, OutputMode, LuaMethod};
    use DevelopGravity\LuaExt\Exception\RuntimeError;

    final class ExitingError extends RuntimeError
    {
        public function __destruct() { echo "destructor: calling exit\n"; exit(7); }
    }

    // Sandbox A's proxy holds the only reference to B, so A's drain frees B with
    // no PHP frame on the stack: B's drain bails out, B's close reclaims and
    // re-bails into A's drain, and A's close reclaims in turn.
    final class Grenade
    {
        public ?Sandbox $target = null;

        #[LuaMethod]
        public function ping(): int { return 1; }

    }

    // An unterminated line stays buffered until the sandbox is closed, so the
    // marker proves the close really ran.
    $bystander = new Sandbox(new SandboxConfig(
        outputMode: OutputMode::Callback,
        outputCallback: static function (string $chunk) use ($marker): void {
            file_put_contents($marker, "bystander torn down: " . $chunk . "\n", FILE_APPEND);
        },
    ));
    (void) $bystander->eval('io.write("flushed at close")');

    $inner = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 8 * 1024 * 1024)));
    $inner->registerLibrary('h', ['fail' => static function (): never { throw new ExitingError('small'); }]);
    (void) $inner->eval('local ok, e = pcall(h.fail) keep = e return ok');

    $outer = new Sandbox();
    $outer->registerClass(Grenade::class);
    $grenade = new Grenade();
    $grenade->target = $inner;
    unset($inner);
    $outer->setGlobal('g', $grenade);
    unset($grenade);
    PHP;

[$output, $status] = run_child($script);
printf("output: %s\nstatus: %s\nmarker: %s\n", $output, $status, trim((string) file_get_contents($marker)));
unlink($marker);

--EXPECT--
output: destructor: calling exit
status: 7
marker: bystander torn down: flushed at close
