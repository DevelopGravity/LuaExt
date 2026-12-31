--TEST--
A message handler that runs at the bottom of a pattern match is held to the bytes that are left, on a main stack of 1 MiB
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// The row needs a process whose main stack is small: PHP keeps 32 KiB below its limit
// there, where a Fiber on macOS keeps 64 KiB and hides a chain that overruns by half of that.
if (PHP_OS_FAMILY === 'Windows') {
	die('skip a main stack of a chosen size needs a POSIX shell and ulimit');
}

if (!function_exists('proc_open') || !is_executable('/bin/sh')) {
	die('skip proc_open or /bin/sh is not available');
}

exec('/bin/sh -c ' . escapeshellarg('ulimit -s 1024') . ' 2>&1', $ignored, $status);

if ($status !== 0) {
	die('skip this shell refuses to lower the stack limit (ulimit -s 1024)');
}

// The row means something only where a sandbox starts on a main stack of 1 MiB: a build
// whose frames are big (a sanitizing one without optimisation) may need more room than
// that just to start.
$probe = tempnam(sys_get_temp_dir(), 'luaext-probe-');
file_put_contents($probe, '<?php (void) (new DevelopGravity\\LuaExt\\Sandbox())->eval("return 1"); echo "started";');
exec('ulimit -s 1024 && exec ' . escapeshellarg(PHP_BINARY) . ' -n -d extension_dir=' . escapeshellarg(ini_get('extension_dir'))
	. ' -d extension=luaext ' . escapeshellarg($probe) . ' 2>&1', $lines, $status);
unlink($probe);

if ($status !== 0 || implode('', $lines) !== 'started') {
	die('skip a sandbox does not start on a main stack of 1 MiB with this build');
}
?>
--INI--
max_execution_time=120
--FILE--
<?php

declare(strict_types=1);

// A message handler runs on top of the frames of the function that raised, which can be a
// pattern match deep in its own recursion; it is held to the bytes that are left, not only
// to a count of calls. The child is a separate process with a main stack of 1 MiB.
$script = tempnam(sys_get_temp_dir(), 'luaext-handler-');
file_put_contents($script, <<<'PHP'
	<?php
	use DevelopGravity\LuaExt\{Limits, Sandbox, SandboxConfig};
	$source = <<<'LUA'
		local subject, pattern = ('a'):rep(400), ('(a-)'):rep(32) .. ('a-'):rep(130)
		local handled = 0
		local function handler(message) handled = handled + 1 string.gsub(subject, pattern, '') return message end
		local function descend(levels)
			if levels > 0 then string.gsub('x', 'x', function() descend(levels - 1) end)
			else string.gsub(subject, pattern, '') end
		end
		for levels = 1, 400 do xpcall(descend, handler, levels) end
		return handled
		LUA;
	(void) (new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 60.0, wallClockSeconds: 60.0))))->eval($source);
	echo "ended\n";
	PHP);

// On an Intel Mac PHP takes the main stack for 8 MiB whatever 'ulimit -s' says
// (zend_call_stack_get_macos), so the host has to name its size there, as
// docs/platform-support.md tells it to.
$stackSize = PHP_OS_FAMILY === 'Darwin' && php_uname('m') === 'x86_64' ? ' -d zend.max_allowed_stack_size=1M' : '';
$command = 'ulimit -s 1024 && exec ' . escapeshellarg(PHP_BINARY) . ' -n -d max_execution_time=120' . $stackSize . ' -d extension_dir='
	. escapeshellarg(ini_get('extension_dir')) . ' -d extension=luaext ' . escapeshellarg($script) . ' 2>&1';
$process = proc_open(['/bin/sh', '-c', $command], [1 => ['pipe', 'w']], $pipes);
$output = stream_get_contents($pipes[1]);
fclose($pipes[1]);
$status = proc_close($process);
unlink($script);

echo $status === 0 && trim($output) === 'ended' ? "the script ended\n" : "status $status, output $output\n";
?>
--EXPECT--
the script ended
