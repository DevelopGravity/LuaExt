--TEST--
A close handler unwinding a fatal cannot end the resume cleanly by closing or yielding
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$bodies = [
	'memory' => 'local t = {} while true do t[#t+1] = string.rep("x", 100000) .. #t end',
	'withheld' => 'return require("x")',
];
$handlers = ['coroutine.close()', 'coroutine.yield("parked mid-unwind")'];

foreach (['resume', 'wrap'] as $style) {
	$driver = $style === 'resume'
		? 'local ok, value = coroutine.resume(co)'
		: 'local ok, value = pcall(coroutine.wrap(co_body))';

	foreach ($handlers as $handler) {
		foreach ($bodies as $label => $body) {
			$log = [];
			$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 2.0, memoryBytes: 4 * 1024 * 1024)));
			$sandbox->registerLibrary('host', [
				'note' => static function (string $message) use (&$log): void { $log[] = $message; },
			]);

			try {
				(void) $sandbox->eval(<<<LUA
					local co_body = function()
						pcall(function()
							local guard <close> = setmetatable({}, {__close = function() $handler end})
							$body
						end)
					end
					local co = coroutine.create(co_body)
					$driver
					host.note("ran after the fatal: " .. tostring(ok) .. " " .. tostring(value))
					for i = 1, 3 do host.note("still running " .. i) end
				LUA);
				echo "$style $handler $label => RETURNED\n";
			} catch (Throwable $error) {
				echo "$style $handler $label => ", (new ReflectionClass($error))->getShortName(), "\n";
			}

			echo '   host saw: ', json_encode($log), "\n";
		}
	}
}

?>
--EXPECT--
resume coroutine.close() memory => MemoryLimitError
   host saw: []
resume coroutine.close() withheld => FeatureNotGrantedError
   host saw: []
resume coroutine.yield("parked mid-unwind") memory => MemoryLimitError
   host saw: []
resume coroutine.yield("parked mid-unwind") withheld => FeatureNotGrantedError
   host saw: []
wrap coroutine.close() memory => MemoryLimitError
   host saw: []
wrap coroutine.close() withheld => FeatureNotGrantedError
   host saw: []
wrap coroutine.yield("parked mid-unwind") memory => MemoryLimitError
   host saw: []
wrap coroutine.yield("parked mid-unwind") withheld => FeatureNotGrantedError
   host saw: []
