--TEST--
A sandbox whose constructor fails after the interpreter exists is closed there, and the constructor's exception is the one thrown
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// An autoloader that runs inside the constructor can take the half-built object from a
// backtrace. Nobody may be able to use it: it is closed before the constructor returns.

$kept = null;
$weak = null;
$map = new WeakMap();

spl_autoload_register(static function (string $class) use (&$kept, &$weak, $map): void {
	if ($class !== 'Missing') {
		return;
	}

	foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT) as $frame) {
		if (($frame['object'] ?? null) instanceof Sandbox) {
			$kept = $frame['object'];
			$weak = WeakReference::create($kept);
			$map[$kept] = 'tag';
		}
	}
});

try {
	new Sandbox(new SandboxConfig(classes: ['Missing']));
} catch (Throwable $thrown) {
	echo get_class($thrown), ': ', $thrown->getMessage(), "\n";
}

echo 'kept: ', json_encode($kept instanceof Sandbox), ', closed: ', json_encode($kept?->isClosed()), "\n";

$calls = [
	'eval' => static fn() => $kept->eval('return 1'),
	'registerLibrary' => static fn() => $kept->registerLibrary('host', ['f' => static fn(): int => 1]),
	'stats' => static fn() => $kept->stats(),
	'__construct' => static fn() => $kept->__construct(),
];

foreach ($calls as $name => $call) {
	try {
		$call();
		echo "$name: no error\n";
	} catch (Throwable $thrown) {
		echo "$name: ", get_class($thrown), "\n";
	}
}

unset($calls, $call, $thrown);
$kept = null;
echo 'freed: ', json_encode($weak->get() === null), ', map: ', count($map), "\n";

// A limit too small for the interpreter's own error machinery fails the same way, with its own exception.
try {
	new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 2000)));
} catch (Throwable $thrown) {
	echo get_class($thrown), "\n";
}
?>
--EXPECT--
DevelopGravity\LuaExt\Exception\ConfigurationError: Cannot register Missing: the class does not exist
kept: true, closed: true
eval: DevelopGravity\LuaExt\Exception\ClosedSandboxError
registerLibrary: DevelopGravity\LuaExt\Exception\ClosedSandboxError
stats: DevelopGravity\LuaExt\Exception\ClosedSandboxError
__construct: DevelopGravity\LuaExt\Exception\ConfigurationError
freed: true, map: 0
DevelopGravity\LuaExt\Exception\MemoryLimitError
