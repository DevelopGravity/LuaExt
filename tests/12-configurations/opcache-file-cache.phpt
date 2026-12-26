--TEST--
Every way into a sandbox method works with opcache's file cache as the only cache
--EXTENSIONS--
luaext
opcache
--INI--
display_startup_errors=0
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

$cacheDirectory = sys_get_temp_dir() . '/luaext-file-cache-' . bin2hex(random_bytes(6));
mkdir($cacheDirectory, 0700);

// The child asserts its own configuration: opcache's file-cache settings are not
// something this process can switch on for itself once it has started.
$scriptBase = tempnam(sys_get_temp_dir(), 'luaext-file-cache-');
$script = $scriptBase . '.php';
file_put_contents($script, '<?php
declare(strict_types=1);
require ' . var_export(__DIR__ . '/every-entry-path.inc', true) . ';
$configuration = opcache_get_configuration()["directives"];
echo $configuration["opcache.file_cache"] === ' . var_export($cacheDirectory, true) . '
	&& $configuration["opcache.file_cache_only"]
	? "configuration active\n" : "configuration NOT active: file cache\n";
run_every_entry_path();
');

$process = proc_open(
	[PHP_BINARY, '-n', '-d', 'max_execution_time=60',
	 '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=luaext',
	 '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1',
	 '-d', 'opcache.file_update_protection=0',
	 '-d', 'opcache.file_cache=' . $cacheDirectory, '-d', 'opcache.file_cache_only=1',
	 '-d', 'display_startup_errors=0', $script],
	[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
	$pipes,
);
stream_set_blocking($pipes[1], false);

$output = '';
$deadline = microtime(true) + 8;

while (true) {
	$output .= stream_get_contents($pipes[1]);

	if (!proc_get_status($process)['running']) {
		break;
	}

	if (microtime(true) > $deadline) {
		proc_terminate($process, 9);
		$output .= "HUNG\n";
		break;
	}

	usleep(20000);
}

$output .= stream_get_contents($pipes[1]);
proc_close($process);

echo $output;

// The child really did write through the file cache.
$written = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
	$cacheDirectory, FilesystemIterator::SKIP_DOTS
), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
	if ($entry->isFile()) {
		$written++;
		unlink($entry->getPathname());
	} else {
		rmdir($entry->getPathname());
	}
}
echo $written > 0 ? "cache written\n" : "cache EMPTY\n";

rmdir($cacheDirectory);
unlink($script);
unlink($scriptBase);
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
cache written
