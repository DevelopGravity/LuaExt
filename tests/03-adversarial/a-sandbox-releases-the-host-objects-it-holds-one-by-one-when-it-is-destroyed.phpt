--TEST--
The host objects a sandbox holds (file system, module resolver, output callback and what it captures) are released one by one under the rule for the order of exceptions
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
use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A SandboxConfig often holds the last reference to the objects the sandbox uses. Their
// destructors run when the sandbox is destroyed, and what they throw is ordered like what any
// other part of the teardown throws: newest on top, and, while a call into Lua is open in any
// sandbox, a fatal exception above a catchable one, so a running script cannot catch it.

/** @var list<string> $destructed */
$destructed = [];

function thrower(string $name, string $class): Throwable
{
	return $class === 'catchable' ? new RuntimeError($name) : new LogicException($name);
}

final class Capture
{
	public function __construct(private readonly string $class) {}

	public function __destruct()
	{
		$GLOBALS['destructed'][] = 'capture';

		throw thrower('capture', $this->class);
	}
}

final class Backend implements FileSystem
{
	public function __construct(private readonly string $class) {}

	public function __destruct()
	{
		$GLOBALS['destructed'][] = 'file system';

		throw thrower('file system', $this->class);
	}

	public function exists(string $path): bool { return false; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
}

final class Resolver implements ModuleResolver
{
	public function __construct(private readonly string $class) {}

	public function __destruct()
	{
		$GLOBALS['destructed'][] = 'resolver';

		throw thrower('resolver', $this->class);
	}

	public function resolve(string $module, string $requestedBy): ?ModuleSource { return null; }
}

function describe(Throwable $thrown): string
{
	$chain = [];

	for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
		$chain[] = $link->getMessage();
	}

	return implode(' <- ', $chain);
}

/**
 * A sandbox whose configuration holds the last reference to the objects named in `$sources`
 * (each with the class of exception its destructor throws), then throws `$own`.
 *
 * @param array<string, string> $sources
 */
function destroyedWith(array $sources, Throwable $own): never
{
	$capture = isset($sources['capture']) ? new Capture($sources['capture']) : null;
	$configuration = new SandboxConfig(
		capabilities: new Capabilities(require: true, vfs: isset($sources['file system'])),
		filesystem: isset($sources['file system']) ? new Backend($sources['file system']) : null,
		moduleResolver: isset($sources['resolver']) ? new Resolver($sources['resolver']) : null,
		outputMode: $capture !== null ? OutputMode::Callback : OutputMode::Discard,
		outputCallback: $capture !== null
			? static function (string $chunk, bool $isStandardError) use ($capture): void {}
			: null,
	);
	unset($capture);

	$sandbox = new Sandbox($configuration);
	unset($configuration);

	throw $own;
}

$cases = [
	'file system only' => ['file system' => 'catchable'],
	'output callback capture only' => ['capture' => 'catchable'],
	'resolver only' => ['resolver' => 'catchable'],
	'three, all catchable' => ['capture' => 'catchable', 'file system' => 'catchable', 'resolver' => 'catchable'],
	'three, the file system fatal' => ['capture' => 'catchable', 'file system' => 'fatal', 'resolver' => 'catchable'],
];

foreach ($cases as $name => $sources) {
	// No call open: newest on top, the exception under way at the bottom.
	$destructed = [];

	try {
		destroyedWith($sources, new DomainException('own'));
	} catch (Throwable $caught) {
		echo "$name, no call open: ", describe($caught), ' (destructed ', implode(', ', $destructed), ")\n";
	}

	unset($caught);

	// A call open in a running sandbox: a fatal exception is never beneath a catchable one.
	$destructed = [];
	$outer = new Sandbox();
	$outer->registerLibrary('host', [
		'run' => static function () use ($sources): void {
			destroyedWith($sources, new DomainException('own'));
		},
	]);

	try {
		$result = $outer->eval('local ok, err = pcall(host.run) return "the script went on, pcall caught: " .. tostring(err)');
		echo "$name, a call open: ", $result[0], ' (destructed ', implode(', ', $destructed), ")\n";
	} catch (Throwable $caught) {
		echo "$name, a call open: the host got ", describe($caught), ' (destructed ', implode(', ', $destructed), ")\n";
	}

	unset($caught, $result, $outer);
}
?>
--EXPECT--
file system only, no call open: file system <- own (destructed file system)
file system only, a call open: the host got own <- file system (destructed file system)
output callback capture only, no call open: capture <- own (destructed capture)
output callback capture only, a call open: the host got own <- capture (destructed capture)
resolver only, no call open: resolver <- own (destructed resolver)
resolver only, a call open: the host got own <- resolver (destructed resolver)
three, all catchable, no call open: resolver <- file system <- capture <- own (destructed capture, file system, resolver)
three, all catchable, a call open: the host got own <- resolver <- file system <- capture (destructed capture, file system, resolver)
three, the file system fatal, no call open: resolver <- file system <- capture <- own (destructed capture, file system, resolver)
three, the file system fatal, a call open: the host got file system <- capture <- resolver <- own (destructed capture, file system, resolver)
