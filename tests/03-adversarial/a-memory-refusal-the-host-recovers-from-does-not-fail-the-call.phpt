--TEST--
A refusal inside a host-side helper that the host catches does not fail the script call that is running
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\MemoryLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$sandbox = new Sandbox(new SandboxConfig(
    cacheCompiledChunks: true,
    limits: new Limits(memoryBytes: 1024 * 1024),
));

$log = [];

$sandbox->registerLibrary('host', [
    'callback' => function () use ($sandbox, &$log): string {
        try {
            (void) $sandbox->eval('return 1 -- ' . str_repeat('c', 1040000), '=inner');
            $log[] = 'inner returned';
        } catch (MemoryLimitError $error) {
            $log[] = 'host caught MemoryLimitError';
        }

        return 'ok';
    },
]);

// The cache key for the oversized chunk does not fit; the host recovers.
var_dump($sandbox->eval('local result = host.callback() return "continued " .. result', '=outer'));
echo implode('; ', $log), "\n";

// Nothing stale is left for the next call.
var_dump($sandbox->eval('return 1 + 1', '=next'));
?>
--EXPECT--
array(1) {
  [0]=>
  string(12) "continued ok"
}
host caught MemoryLimitError
array(1) {
  [0]=>
  int(2)
}
