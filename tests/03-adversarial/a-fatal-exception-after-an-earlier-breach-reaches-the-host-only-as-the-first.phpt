--TEST--
A fatal host exception that arrives after an earlier breach holds the latch is released at once, and the host receives the first breach alone
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/../06-vfs/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Exception\VfsError;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The first fatal exception of a call is the report: the script does not go on and the host
// receives it, the very object it threw. A later fatal one, thrown by a host function or by the
// destructor of a refusal while the script's <close> handler runs during the unwind, cannot be
// the report, and it is released at once rather than chained to the first: the first stays the
// host's own object, which the host may throw again. What a destructor of a dropped exception
// leaves pending is a different case, and does reach the host beneath the first breach.

final class Tally
{
	/** @var list<string> */
	public static array $destructed = [];
}

final class SecondFailure extends LogicException
{
	public function __destruct()
	{
		Tally::$destructed[] = $this->getMessage();
	}
}

final class NoisyRefusal extends VfsError
{
	public function __destruct()
	{
		throw new SecondFailure('thrown by the refusal destructor');
	}
}

final class CatchableWithHardDestructor extends RuntimeError
{
	public function __destruct()
	{
		throw new SecondFailure('thrown by the destructor of the dropped exception');
	}
}

function chain(?Throwable $exception): string
{
	$names = [];

	for (; $exception !== null; $exception = $exception->getPrevious()) {
		$names[] = $exception::class . '(' . $exception->getMessage() . ')';
	}

	return implode(' <- ', $names);
}

$cases = [
	'a refusal whose destructor throws, in the handler' => 'os.remove("/data.txt")',
	'a host function that throws, in the handler' => 'host.second()',
	'a catchable exception too large to keep, whose destructor throws, in the handler' => 'host.large()',
];

foreach ($cases as $name => $inHandler) {
	Tally::$destructed = [];
	$backend = new class (['/data.txt' => 'contents']) implements FileSystem {
		use MemoryFileSystemBody;

		public function delete(string $path): void
		{
			throw new NoisyRefusal('delete refused');
		}
	};
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
		limits: new Limits(memoryBytes: 2 * 1024 * 1024),
	));
	$sandbox->registerLibrary('host', [
		'first' => static function (): void {
			throw new DomainException('the first breach');
		},
		'second' => static function (): void {
			throw new SecondFailure('thrown by a host function');
		},
		'large' => static function (): void {
			throw new CatchableWithHardDestructor(str_repeat('m', 3_000_000));
		},
	]);

	try {
		(void) $sandbox->eval(<<<LUA
			pcall(function()
				local guard <close> = setmetatable({}, {__close = function() $inHandler end})
				host.first()
			end)
			steps = 'the script went on'
			LUA);
		echo "$name: returned\n";
	} catch (Throwable $thrown) {
		echo "$name: ", chain($thrown), "\n";
		echo '  destructed before the host let go: ', json_encode(Tally::$destructed), "\n";
	}

	$thrown = null;
	echo '  destructed after: ', json_encode(Tally::$destructed), "; the script went on: ", json_encode($sandbox->getGlobal('steps')), "\n";
	echo '  next call: ', json_encode($sandbox->eval('return 1')), "\n";
}

// An earlier breach that has no exception object to carry it (a memory refusal) stays the report alone.
Tally::$destructed = [];
$sandbox = new Sandbox(new SandboxConfig(limits: new Limits(memoryBytes: 2 * 1024 * 1024)));
$sandbox->registerLibrary('host', [
	'second' => static function (): void {
		throw new SecondFailure('thrown by a host function');
	},
]);

try {
	(void) $sandbox->eval(<<<'LUA'
		pcall(function()
			local guard <close> = setmetatable({}, {__close = function() host.second() end})
			local big = string.rep('x', 4 * 1024 * 1024)
		end)
		steps = 'the script went on'
		LUA);
	echo "memory breach: returned\n";
} catch (Throwable $thrown) {
	echo 'memory breach: ', $thrown::class, '; the later exception was released unreported: ', json_encode(Tally::$destructed), "\n";
}

$thrown = null;
echo '  next call: ', json_encode($sandbox->eval('return 1')), "\n";
?>
--EXPECT--
a refusal whose destructor throws, in the handler: DomainException(the first breach)
  destructed before the host let go: ["thrown by the refusal destructor"]
  destructed after: ["thrown by the refusal destructor"]; the script went on: null
  next call: [1]
a host function that throws, in the handler: DomainException(the first breach)
  destructed before the host let go: ["thrown by a host function"]
  destructed after: ["thrown by a host function"]; the script went on: null
  next call: [1]
a catchable exception too large to keep, whose destructor throws, in the handler: DomainException(the first breach) <- SecondFailure(thrown by the destructor of the dropped exception)
  destructed before the host let go: []
  destructed after: ["thrown by the destructor of the dropped exception"]; the script went on: null
  next call: [1]
memory breach: DevelopGravity\LuaExt\Exception\MemoryLimitError; the later exception was released unreported: ["thrown by a host function"]
  next call: [1]
