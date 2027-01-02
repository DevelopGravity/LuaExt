--TEST--
Closing a coroutine from a close handler's host callback cannot hide a fatal
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaFunction;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

$bodies = [
	'memory' => 'local t = {} while true do t[#t+1] = string.rep("x", 100000) .. #t end',
	'withheld' => 'return os.getenv("HOME")',
	'host-throws' => 'host.fail()',
];

foreach ($bodies as $label => $body) {
	$log = [];
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 2.0, memoryBytes: 4 * 1024 * 1024)));
	$sandbox->registerLibrary('host', [
		'note' => static function (string $message) use (&$log): void { $log[] = $message; },
		'each' => static function (LuaFunction $function): void { (void) $function->call(); },
		'fail' => static function (): void { throw new LogicException('the host failed; the script must stop'); },
	]);

	try {
		$returned = $sandbox->eval(<<<LUA
			local co = coroutine.create(function()
				pcall(function()
					local guard <close> = setmetatable({}, {__close = function()
						host.each(function() coroutine.close() end)
					end})
					$body
				end)
			end)
			local ok, value = coroutine.resume(co)
			host.note("resume gave " .. tostring(ok) .. " " .. tostring(value))
			return "the script finished normally"
		LUA, '=x');
		echo $label, ' => RETURNED ', json_encode($returned), "\n";
	} catch (Throwable $error) {
		echo $label, ' => ', (new ReflectionClass($error))->getShortName(), "\n";
	}

	echo '   host saw: ', json_encode($log), "\n";
}

?>
--EXPECT--
memory => MemoryLimitError
   host saw: []
withheld => FeatureNotGrantedError
   host saw: []
host-throws => LogicException
   host saw: []
