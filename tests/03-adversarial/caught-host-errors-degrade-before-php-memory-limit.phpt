--TEST--
A loop of caught host exceptions keeps no object once PHP's memory_limit is near, even with a larger sandbox budget
--EXTENSIONS--
luaext
--SKIPIF--
<?php
// run-tests.php -m (the valgrind leg) forces USE_ZEND_ALLOC=0, which turns
// memory_limit into a dead letter, so nothing here would be refused.
if (getenv('USE_ZEND_ALLOC') === '0') {
	echo 'skip ZendMM is disabled (USE_ZEND_ALLOC=0), so memory_limit is not enforced';
}
?>
--INI--
memory_limit=48M
max_execution_time=120
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Each exception a script keeps on its error value is PHP memory the sandbox's
// budget may be too large to bound. Past what PHP can spare, the error must
// carry its message only, so the loop ends instead of reaching the fatal.

foreach ([null, 512 << 20] as $memoryBytes) {
	$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(cpuSeconds: 90.0, wallClockSeconds: 90.0, memoryBytes: $memoryBytes)));
	$sandbox->registerLibrary('host', [
		'fail' => static function (): never {
			throw new RuntimeError(str_repeat('m', 200));
		},
	]);

	$kept = $sandbox->eval('
		local errors = {}
		for i = 1, 60000 do
			local ok, caught = pcall(host.fail)
			errors[#errors + 1] = caught
		end
		return #errors');

	echo ($memoryBytes ?? 'null'), ": {$kept[0]} kept, memory_limit respected\n";
}
?>
--EXPECT--
null: 60000 kept, memory_limit respected
536870912: 60000 kept, memory_limit respected
