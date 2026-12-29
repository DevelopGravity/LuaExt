--TEST--
Proxies whose finaliser is gone are released one by one when the sandbox ends, under the rule for the order of exceptions, and an exit stays the exit
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
zend.exception_ignore_args=1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A proxy whose metatable lost its __gc (a script with debugMutate) is held by the sandbox's list
// alone and released when the sandbox ends. Each release is queued, so what its destructor throws
// meets the others under the same rule as everything else the teardown throws.

final class Hard
{
	#[LuaMethod]
	public static function make(): Hard { return new Hard(); }

	public function __destruct()
	{
		throw new LogicException('hard');
	}
}

final class Soft
{
	#[LuaMethod]
	public static function make(): Soft { return new Soft(); }

	public function __destruct()
	{
		throw new RuntimeError('soft');
	}
}

function describe(Throwable $thrown): string
{
	$chain = [];

	for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
		$chain[] = $link->getMessage();
	}

	return implode(' <- ', $chain);
}

/** A sandbox holding one proxy of each class that nothing finalises, made in `$order`. */
function build(array $order): Sandbox
{
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(debugMutate: true),
		limits: new Limits(cpuSeconds: 20.0),
	));
	$sandbox->registerClass(Hard::class);
	$sandbox->registerClass(Soft::class);
	$lua = 'kept = {}';

	foreach ($order as $class) {
		$lua .= " do local proxy = $class.make() debug.getmetatable(proxy).__gc = nil kept[#kept + 1] = proxy end";
	}

	(void) $sandbox->eval($lua . ' kept = nil collectgarbage() collectgarbage()');

	return $sandbox;
}

foreach ([['Hard', 'Soft'], ['Soft', 'Hard']] as $order) {
	$name = implode(' then ', $order);

	// Nothing under way, nothing open: newest on top.
	try {
		build($order)->close();
		echo "$name, close(): nothing thrown\n";
	} catch (Throwable $caught) {
		echo "$name, close(): ", describe($caught), "\n";
	}

	// A call open in another sandbox: the fatal one on top, whichever came last.
	$outer = new Sandbox();
	$outer->registerLibrary('host', [
		'run' => static function () use ($order): void {
			build($order)->close();
		},
	]);

	try {
		$result = $outer->eval('local ok, err = pcall(host.run) return "the script went on, pcall caught: " .. tostring(err)');
		echo "$name, a call open: ", $result[0], "\n";
	} catch (Throwable $caught) {
		echo "$name, a call open: the host got ", describe($caught), "\n";
	}
}

// Children: an exit in the first destructor, a throw in the second, with an exception under way.
function child(string $body): string
{
	$script = tempnam(sys_get_temp_dir(), 'luaext-lost-') . '.php';
	file_put_contents($script, '<?php declare(strict_types=1);
use DevelopGravity\LuaExt\{Capabilities, LuaMethod, Sandbox, SandboxConfig};
final class Quits { #[LuaMethod] public static function make(): Quits { return new Quits(); } public function __destruct() { echo "exit\n"; exit(7); } }
final class Throws { #[LuaMethod] public static function make(): Throws { return new Throws(); } public function __destruct() { echo "throw\n"; throw new LogicException("second"); } }
function build(): Sandbox {
	$sandbox = new Sandbox(new SandboxConfig(capabilities: new Capabilities(debugMutate: true)));
	$sandbox->registerClass(Quits::class);
	$sandbox->registerClass(Throws::class);
	(void) $sandbox->eval("kept = {} do local proxy = Throws.make() debug.getmetatable(proxy).__gc = nil kept[1] = proxy end do local proxy = Quits.make() debug.getmetatable(proxy).__gc = nil kept[2] = proxy end kept = nil collectgarbage() collectgarbage()");
	return $sandbox;
}
' . $body);

	$process = proc_open(
		[PHP_BINARY, '-n', '-d', 'max_execution_time=30',
		 '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=luaext',
		 '-d', 'display_startup_errors=0', $script],
		[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
		$pipes,
	);
	stream_set_blocking($pipes[1], false);

	$output = '';
	$deadline = microtime(true) + 20;

	while (true) {
		$output .= stream_get_contents($pipes[1]);
		$status = proc_get_status($process);

		if (!$status['running']) {
			$exitCode = $status['exitcode'];
			break;
		}

		if (microtime(true) > $deadline) {
			proc_terminate($process, 9);
			$output .= "HUNG\n";
			$exitCode = -1;
			break;
		}

		usleep(20000);
	}

	$output .= stream_get_contents($pipes[1]);
	proc_close($process);
	unlink($script);

	return str_replace("\n", ' | ', trim($output)) . ' [status ' . ($exitCode === -1 ? 'killed' : $exitCode) . ']';
}

echo 'an exit and a throw, an exception under way: ', child('
function f(): void { $sandbox = build(); throw new RuntimeException("own"); }
try { f(); } catch (Throwable $caught) { echo "CAUGHT\n"; } finally { echo "FINALLY\n"; }
echo "AFTER\n";
'), "\n";
echo 'an exit and a throw, nothing under way: ', child('
build()->close();
echo "AFTER\n";
'), "\n";
?>
--EXPECT--
Hard then Soft, close(): hard <- soft
Hard then Soft, a call open: the host got hard <- soft
Soft then Hard, close(): soft <- hard
Soft then Hard, a call open: the host got hard <- soft
an exit and a throw, an exception under way: exit | throw [status 7]
an exit and a throw, nothing under way: exit | throw [status 7]
