--TEST--
Nothing enters a sandbox until its constructor has finished, and a constructor that fails closes it with no call open
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\ConfigurationError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The constructor registers SandboxConfig::$classes, which runs the autoloader, which is host
// code that can take the half-built object from a backtrace. Every way in is refused until the
// constructor is done, so a failed construction never has a call open to tear down.

$seen = null;
$probe = null;

spl_autoload_register(static function (string $class) use (&$seen, &$probe): void {
	if ($class !== 'Late' && $class !== 'Missing') {
		return;
	}

	foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT) as $frame) {
		if (($frame['object'] ?? null) instanceof Sandbox) {
			$seen = $frame['object'];
		}
	}

	if ($probe !== null) {
		$probe($seen);
	}

	if ($class === 'Late') {
		eval('final class Late { #[\DevelopGravity\LuaExt\LuaMethod] public function __construct() {} }');
	}
});

$entries = [
	'eval' => static fn(Sandbox $sandbox) => $sandbox->eval('return 1'),
	'call' => static fn(Sandbox $sandbox) => $sandbox->call('print'),
	'compile' => static fn(Sandbox $sandbox) => $sandbox->compile('return 1'),
	'compileBinary' => static fn(Sandbox $sandbox) => $sandbox->compileBinary('x'),
	'wrapCallable' => static fn(Sandbox $sandbox) => $sandbox->wrapCallable(static fn(): int => 1),
	'validate' => static fn(Sandbox $sandbox) => $sandbox->validate('return 1'),
	'getGlobal' => static fn(Sandbox $sandbox) => $sandbox->getGlobal('print'),
	'setGlobal' => static fn(Sandbox $sandbox) => $sandbox->setGlobal('x', 1),
	'registerLibrary' => static fn(Sandbox $sandbox) => $sandbox->registerLibrary('host', ['f' => static fn(): int => 1]),
	'registerObject' => static fn(Sandbox $sandbox) => $sandbox->registerObject('obj', new ArrayObject()),
	'registerClass' => static fn(Sandbox $sandbox) => $sandbox->registerClass(ArrayObject::class),
	'unregister' => static fn(Sandbox $sandbox) => $sandbox->unregister('host'),
	'preloadModule' => static fn(Sandbox $sandbox) => $sandbox->preloadModule('m', static fn(): int => 1),
	'setLimits' => static fn(Sandbox $sandbox) => $sandbox->setLimits(new Limits()),
	'limits' => static fn(Sandbox $sandbox) => $sandbox->limits(),
	'stats' => static fn(Sandbox $sandbox) => $sandbox->stats(),
	'pauseTimers' => static fn(Sandbox $sandbox) => $sandbox->pauseTimers(),
	'resumeTimers' => static fn(Sandbox $sandbox) => $sandbox->resumeTimers(),
	'interrupt' => static fn(Sandbox $sandbox) => $sandbox->interrupt(),
	'getOutput' => static fn(Sandbox $sandbox) => $sandbox->getOutput(),
	'takeOutput' => static fn(Sandbox $sandbox) => $sandbox->takeOutput(),
	'enableProfiler' => static fn(Sandbox $sandbox) => $sandbox->enableProfiler(),
	'disableProfiler' => static fn(Sandbox $sandbox) => $sandbox->disableProfiler(),
	'getProfile' => static fn(Sandbox $sandbox) => $sandbox->getProfile(),
	'close' => static fn(Sandbox $sandbox) => $sandbox->close(),
	'__construct' => static fn(Sandbox $sandbox) => $sandbox->__construct(),
];

echo "-- every method is listed\n";
// By reflection, so that a method added later cannot be forgotten: it fails here until listed.
$methods = [];
foreach ((new ReflectionClass(Sandbox::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
	if (!$method->isStatic() && $method->getName() !== 'isClosed') {
		$methods[] = $method->getName();
	}
}
sort($methods);
$listed = array_keys($entries);
sort($listed);
echo 'not listed: ', json_encode(array_values(array_diff($methods, $listed))), ', listed but absent: ', json_encode(array_values(array_diff($listed, $methods))), "\n";

echo "-- every entry from the autoloader\n";
$refused = [];
$probe = static function (Sandbox $sandbox) use ($entries, &$refused): void {
	$refused['isClosed'] = json_encode($sandbox->isClosed());

	foreach ($entries as $name => $entry) {
		try {
			$entry($sandbox);
			$refused[$name] = 'NOT REFUSED';
		} catch (ConfigurationError $thrown) {
			$refused[$name] = $thrown->getMessage();
		} catch (Throwable $thrown) {
			$refused[$name] = get_class($thrown);
		}
	}
};

$sandbox = new Sandbox(new SandboxConfig(classes: ['Late']));
$probe = null;
echo 'isClosed: ', $refused['isClosed'], "\n";
unset($refused['isClosed']);
foreach (array_count_values($refused) as $message => $count) {
	echo "$count refused: $message\n";
}
echo 'after construction: ', json_encode($sandbox->eval('return 1')[0]), ', closed: ', json_encode($sandbox->isClosed()), "\n";

echo "-- a Fiber started by the autoloader cannot run a call, so none is open when construction fails\n";
$outcome = null;
$probe = static function (Sandbox $sandbox) use (&$outcome): void {
	$fiber = new Fiber(static function () use ($sandbox, &$outcome): void {
		try {
			(void) $sandbox->eval('return 1');
			$outcome = 'ENTERED';
		} catch (ConfigurationError $thrown) {
			$outcome = $thrown->getMessage();
		}
	});
	$fiber->start();
};

try {
	new Sandbox(new SandboxConfig(classes: ['Missing']));
} catch (ConfigurationError $thrown) {
	echo 'construction: ', $thrown->getMessage(), "\n";
}

echo 'the Fiber: ', $outcome, "\n";
$probe = null;
echo 'kept sandbox: closed ', json_encode($seen->isClosed()), "\n";

echo "-- a Fiber that suspends inside the autoloader\n";
foreach (['resumed' => true, 'destroyed' => false] as $title => $resume) {
	$seen = null;
	$result = null;
	$fiber = new Fiber(static function () use (&$result): void {
		try {
			(void) new Sandbox(new SandboxConfig(classes: ['Missing']));
		} catch (Throwable $thrown) {
			$result = get_class($thrown);
		}
	});
	$probe = static function (Sandbox $sandbox): void {
		$probe = null;
		Fiber::suspend('suspended');
	};
	$fiber->start();
	$probe = null;
	echo "$title: the sandbox is ", json_encode($seen?->isClosed()), " while suspended\n";

	if ($resume) {
		$fiber->resume();
	}

	unset($fiber);
	gc_collect_cycles();
	echo "$title: ", $result ?? 'the constructor never returned', ', closed: ', json_encode($seen?->isClosed()), "\n";
}
?>
--EXPECT--
-- every method is listed
not listed: [], listed but absent: []
-- every entry from the autoloader
isClosed: false
26 refused: The sandbox is still being constructed
after construction: 1, closed: false
-- a Fiber started by the autoloader cannot run a call, so none is open when construction fails
construction: Cannot register Missing: the class does not exist
the Fiber: The sandbox is still being constructed
kept sandbox: closed true
-- a Fiber that suspends inside the autoloader
resumed: the sandbox is false while suspended
resumed: DevelopGravity\LuaExt\Exception\ConfigurationError, closed: true
destroyed: the sandbox is false while suspended
destroyed: the constructor never returned, closed: true
