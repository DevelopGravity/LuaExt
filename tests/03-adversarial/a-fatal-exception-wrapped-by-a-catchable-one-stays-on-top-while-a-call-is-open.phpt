--TEST--
A catchable exception built around the fatal one under way is not put above it while a call is open in any sandbox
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
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// Inside a host callback of a running sandbox, a second sandbox ends in a fatal exception (a
// LogicException, which no script may catch) and its teardown, or its call-end flush, throws a
// catchable exception built around it. The catchable one must not be what leaves the callback:
// the outer script's pcall would catch it and go on past the fatal one. With no call open the
// exception built around the other is on top, as plain PHP chains them.

/** @var array<string, int> $released how often each exception was released, by message */
$released = [];

final class Fatal extends LogicException
{
	public function __destruct()
	{
		$GLOBALS['released'][$this->getMessage()] = ($GLOBALS['released'][$this->getMessage()] ?? 0) + 1;
	}
}

final class Wrapper extends RuntimeError
{
	public function __destruct()
	{
		$GLOBALS['released'][$this->getMessage()] = ($GLOBALS['released'][$this->getMessage()] ?? 0) + 1;
	}
}

final class Boom
{
	public static ?Throwable $under = null;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new Wrapper('wrapper', 0, self::$under);
	}
}

final class FailingBackend implements FileSystem
{
	public function exists(string $path): bool { return false; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void
	{
		throw new Fatal('flush');
	}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
}

function describe(Throwable $thrown): string
{
	$chain = [];

	for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
		$chain[] = $link->getMessage();
	}

	return implode(' <- ', $chain);
}

/** The scenario: an inner sandbox whose teardown or flush throws a catchable exception around `$under`. */
function scenario(string $source): never
{
	$under = new Fatal('own');
	Boom::$under = $under;

	if ($source === 'flush') {
		$inner = new Sandbox(new SandboxConfig(
			capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
			filesystem: new FailingBackend(),
		));
		(void) $inner->eval('local file = io.open("/a", "w") file:write("one") error("script failed")');
	}

	$inner = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStandardError) use ($source, $under): void {
			if ($source === 'output callback') {
				throw new Wrapper('wrapper', 0, $under);
			}
		},
	));
	$inner->registerClass(Boom::class);
	(void) $inner->eval(($source === 'destructor' ? 'held = Boom.new() ' : '') . 'io.write("owed")');

	throw $under;
}

foreach (['destructor', 'output callback', 'flush'] as $source) {
	$released = [];
	$outer = new Sandbox();
	$outer->registerLibrary('host', [
		'run' => static function () use ($source): void {
			scenario($source);
		},
	]);

	try {
		$result = $outer->eval('local ok, err = pcall(host.run) return "the script went on, pcall caught: " .. tostring(err)');
		echo "$source, a call open: ", $result[0], "\n";
	} catch (Throwable $caught) {
		echo "$source, a call open: the host got ", describe($caught), "\n";
	}

	unset($caught, $result);
	Boom::$under = null;
	ksort($released);
	echo "$source, a call open: released ", json_encode($released), "\n";

	// The control: nothing is running.
	$released = [];

	try {
		scenario($source);
	} catch (Throwable $caught) {
		echo "$source, no call open: ", describe($caught), "\n";
	}

	unset($caught);
	Boom::$under = null;
}
?>
--EXPECT--
destructor, a call open: the host got own
destructor, a call open: released {"own":1,"wrapper":1}
destructor, no call open: wrapper <- own
output callback, a call open: the host got own
output callback, a call open: released {"own":1,"wrapper":1}
output callback, no call open: wrapper <- own
flush, a call open: the host got flush <- (eval):1: script failed
flush, a call open: released {"flush":1,"own":1}
flush, no call open: (eval):1: script failed <- flush
