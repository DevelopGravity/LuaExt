--TEST--
Every way into a sandbox method works with opcache enabled
--EXTENSIONS--
luaext
opcache
--INI--
display_startup_errors=0
opcache.enable=1
opcache.enable_cli=1
opcache.protect_memory=0
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/every-entry-path.inc';

$status = opcache_get_status(false);
echo is_array($status) && $status["opcache_enabled"] && ini_get("opcache.protect_memory") === "0"
	? "configuration active\n" : "configuration NOT active: opcache is off or protect_memory is on\n";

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
