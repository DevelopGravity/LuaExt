--TEST--
A fatal exception from the call-end flush is thrown by the call once every open file was tried
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\{Capabilities, FileStat, FileSystem, Limits, Sandbox, SandboxConfig};
use DevelopGravity\LuaExt\Exception\{RuntimeError, VfsError};

/** Destruction count per exception class label, to show each object is released once. */
final class Tally
{
	/** @var array<string, int> */
	public static array $destructed = [];
}

class FlushFailure extends LogicException
{
	public function __construct(string $message, private readonly ?Throwable $fromDestructor = null, ?Throwable $previous = null)
	{
		parent::__construct($message, 0, $previous);
	}

	public function __destruct()
	{
		Tally::$destructed[$this->getMessage()] = (Tally::$destructed[$this->getMessage()] ?? 0) + 1;

		if ($this->fromDestructor !== null) {
			throw $this->fromDestructor;
		}
	}
}

final class RefusalWithDestructor extends VfsError
{
	public function __destruct()
	{
		throw new LogicException('from the refusal destructor');
	}
}

final class Backend implements FileSystem
{
	/** @var list<string> */
	public array $written = [];
	/** @var array<string, string> */
	public array $contents = [];
	/** @var callable(string, int): void */
	public $onWrite;

	public function __construct(callable $onWrite)
	{
		$this->onWrite = $onWrite;
	}

	public function exists(string $path): bool { return false; }
	public function stat(string $path): ?FileStat { return null; }
	public function read(string $path): string { return ''; }
	public function write(string $path, string $contents): void
	{
		$this->written[] = $path;
		$this->contents[$path] = $contents;
		($this->onWrite)($path, count($this->written));
	}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
}

const THREE_FILES = <<<'LUA'
	for _, name in ipairs({"/a", "/b", "/c"}) do
		local file = io.open(name, "w")
		file:write("data " .. name)
	end
	return 1
	LUA;

function newSandbox(Backend $backend): Sandbox
{
	return new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
	));
}

/** @return array{string, Throwable|null} */
function run(string $label, callable $onWrite, string $script = THREE_FILES, ?Sandbox &$sandboxOut = null, ?Backend &$backendOut = null): array
{
	$backend = new Backend($onWrite);
	$sandbox = newSandbox($backend);
	$sandboxOut = $sandbox;
	$backendOut = $backend;

	try {
		$result = $sandbox->eval($script);
		$caught = null;
		$outcome = 'returned ' . json_encode($result);
	} catch (Throwable $caught) {
		$outcome = get_class($caught) . ': ' . preg_replace('/^\(eval\):\d+: /', '', $caught->getMessage());
	}

	sort($backend->written);
	echo $label, ': ', $outcome, '; write() calls: ', count($backend->written), ' (', implode(',', $backend->written), ")\n";

	return [$outcome, $caught];
}

function chain(?Throwable $exception, bool $messages = true): string
{
	$names = [];

	for (; $exception !== null; $exception = $exception->getPrevious()) {
		$names[] = $messages ? get_class($exception) . '(' . $exception->getMessage() . ')' : get_class($exception);
	}

	return implode(' <- ', $names);
}

// 1. The first write() throws; the others are still written, and the call ends with that exception.
[, $caught] = run('first throws', function (string $path, int $count): void {
	if ($count === 1) {
		throw new FlushFailure('first');
	}
});
echo '  chain: ', chain($caught), "\n";

// 2. Its destructor throws another: nothing runs between the writes, so no file is skipped.
$caught = null;
Tally::$destructed = [];
[, $caught] = run('destructor throws', function (string $path, int $count): void {
	if ($count === 1) {
		throw new FlushFailure('first, destructor throws', new LogicException('from its destructor'));
	}
});
echo '  destructed before the host let go: ', json_encode(Tally::$destructed), "\n";

try {
	$caught = null;
} catch (LogicException $fromDestructor) {
	echo '  the host let go and got: ', $fromDestructor->getMessage(), "\n";
}

echo '  destructed after: ', json_encode(Tally::$destructed), "\n";

// 3. A VfsError is not reported, but a fatal exception its destructor throws is.
[, $caught] = run('vfs error whose destructor throws', function (string $path, int $count): void {
	if ($count === 1) {
		throw new RefusalWithDestructor('refused');
	}
});
echo '  chain: ', chain($caught), "\n";

// 4. Every write throws: the first stays on top, the others are chained beneath it in order.
Tally::$destructed = [];
[, $caught] = run('all throw', function (string $path, int $count): void {
	throw new FlushFailure('write ' . $count);
});
echo '  chain: ', chain($caught), "\n";
$caught = null;
echo '  destructed once each: ', json_encode(Tally::$destructed), "\n";

// 5. The same object thrown every time is on the chain once.
Tally::$destructed = [];
$sameObject = new FlushFailure('same');
[, $caught] = run('same object', function (string $path, int $count) use ($sameObject): void {
	throw $sameObject;
});
echo '  chain: ', chain($caught), '; the same object: ', var_export($caught === $sameObject, true), "\n";
unset($sameObject, $caught);
echo '  destructed: ', json_encode(Tally::$destructed), "\n";

// 6. What a script could catch stays unreported: a VfsError and the extension's RuntimeError.
run('vfs error', function (string $path, int $count): void {
	throw new VfsError('refused ' . $count);
});
run('extension runtime error', function (string $path, int $count): void {
	throw new RuntimeError('refused ' . $count);
});

// 7. A catchable one first, a fatal one later: the fatal one is reported.
[, $caught] = run('catchable then fatal', function (string $path, int $count): void {
	throw $count === 1 ? new VfsError('refused') : new FlushFailure('write ' . $count);
});
echo '  chain: ', chain($caught), "\n";

// 8. The call's own failure stays on top; the flush's exception is beneath it.
[, $caught] = run('script error', function (string $path, int $count): void {
	throw new FlushFailure('write ' . $count);
}, <<<'LUA'
	local file = io.open("/a", "w")
	file:write("x")
	local other = io.open("/b", "w")
	other:write("y")
	error("script failed")
	LUA);
echo '  chain: ', chain($caught, false), "\n";

// 9. The same for a breach of a limit.
$backend = new Backend(function (string $path, int $count): void {
	throw new FlushFailure('write ' . $count);
});
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
	filesystem: $backend,
	limits: new Limits(cpuSeconds: 0.2, wallClockSeconds: 5.0),
));
try {
	(void) $sandbox->eval('local f = io.open("/a", "w") f:write("x") while true do end');
} catch (Throwable $caught) {
	echo 'limit: ', chain($caught, false), '; write() calls: ', count($backend->written), "\n";
}

// 10. A later exception built with the first as its previous cannot be chained beneath it (a cycle),
// and its destructor must not run between two writes: it becomes the one the call ends with.
$first = null;
$caught = null;
Tally::$destructed = [];
[, $caught] = run('built on the first', function (string $path, int $count) use (&$first): void {
	if ($count === 1) {
		throw $first = new FlushFailure('first');
	}

	if ($count === 2) {
		throw new FlushFailure('second, previous is the first', new LogicException('from its destructor'), $first);
	}
});
echo '  chain: ', chain($caught), "\n";
echo '  destructed before the host let go: ', json_encode(Tally::$destructed), "\n";
$first = null;
try {
	$caught = null;
} catch (LogicException $fromDestructor) {
	echo '  the host let go and got: ', $fromDestructor->getMessage(), "\n";
}

// 11. The same against the exception the call itself ended with.
$own = new DomainException('the call\'s own');
$backend = new Backend(function (string $path, int $count) use ($own): void {
	throw new FlushFailure('wrapper of the call\'s own', null, $own);
});
$sandbox = newSandbox($backend);
$sandbox->registerLibrary('host', ['fail' => static function () use ($own): never { throw $own; }]);
Tally::$destructed = [];

try {
	(void) $sandbox->eval('local f = io.open("/a", "w") f:write("x") host.fail()');
} catch (Throwable $caught) {
	echo 'call error: ', chain($caught), '; the same object: ', var_export($caught === $own, true), "\n";
	echo '  destructed before the host let go: ', json_encode(Tally::$destructed), "\n";
}

unset($caught, $own);

// 12. Each failure wraps the same earlier exception, as a backend does with a cached connection error:
// the engine would release every one after the first while chaining it. Each is destructed once, after
// the call and not between two writes, and a third file is still written.
foreach (['counts' => null, 'throws' => new LogicException('from a destructor')] as $title => $fromDestructor) {
	$root = new LogicException('the shared root');
	$caught = null;
	Tally::$destructed = [];
	[, $caught] = run("shared previous, destructor $title", function (string $path, int $count) use ($root, $fromDestructor): void {
		throw new FlushFailure('write ' . $count, $count === 2 ? $fromDestructor : null, $root);
	});
	echo '  chain: ', chain($caught), "\n";
	echo '  destructed by the end of the call: ', json_encode(Tally::$destructed), "\n";
	$caught = null;
	echo '  destructed once the host let go: ', json_encode(Tally::$destructed), "\n";
}

// 13. The exception the call already ends with and the flush's share a previous one.
$root = new LogicException('the shared root');
$own = new DomainException('the call\'s own', 0, $root);
$backend = new Backend(function (string $path, int $count) use ($root): void {
	throw new FlushFailure('write ' . $count, null, $root);
});
$sandbox = newSandbox($backend);
$sandbox->registerLibrary('host', ['fail' => static function () use ($own): never { throw $own; }]);
Tally::$destructed = [];

try {
	(void) $sandbox->eval('for _, name in ipairs({"/a", "/b"}) do local f = io.open(name, "w") f:write("x") end host.fail()');
} catch (Throwable $caught) {
	echo 'call error, shared previous: ', chain($caught), '; the same object: ', var_export($caught === $own, true), '; write() calls: ', count($backend->written), "\n";
	echo '  destructed by the end of the call: ', json_encode(Tally::$destructed), "\n";
}

unset($caught, $own, $root);

// 14. A later call on the same sandbox works and flushes again.
$failures = 1;
$backend = new Backend(function (string $path, int $count) use (&$failures): void {
	if ($failures-- > 0) {
		throw new FlushFailure('only once');
	}
});
$sandbox = newSandbox($backend);
try {
	(void) $sandbox->eval('local f = io.open("/a", "w") f:write("x") return 1');
} catch (Throwable $caught) {
	echo 'first call: ', chain($caught), "\n";
}
echo 'next call: ', json_encode($sandbox->eval('local f = io.open("/z", "w") f:write("z") return 7')), '; written: ', implode(',', $backend->written), "\n";
?>
--EXPECT--
first throws: FlushFailure: first; write() calls: 3 (/a,/b,/c)
  chain: FlushFailure(first)
destructor throws: FlushFailure: first, destructor throws; write() calls: 3 (/a,/b,/c)
  destructed before the host let go: []
  the host let go and got: from its destructor
  destructed after: {"first, destructor throws":1}
vfs error whose destructor throws: LogicException: from the refusal destructor; write() calls: 3 (/a,/b,/c)
  chain: LogicException(from the refusal destructor)
all throw: FlushFailure: write 1; write() calls: 3 (/a,/b,/c)
  chain: FlushFailure(write 1) <- FlushFailure(write 2) <- FlushFailure(write 3)
  destructed once each: {"write 1":1,"write 2":1,"write 3":1}
same object: FlushFailure: same; write() calls: 3 (/a,/b,/c)
  chain: FlushFailure(same); the same object: true
  destructed: {"same":1}
vfs error: returned [1]; write() calls: 3 (/a,/b,/c)
extension runtime error: returned [1]; write() calls: 3 (/a,/b,/c)
catchable then fatal: FlushFailure: write 2; write() calls: 3 (/a,/b,/c)
  chain: FlushFailure(write 2) <- FlushFailure(write 3)
script error: DevelopGravity\LuaExt\Exception\RuntimeError: script failed; write() calls: 2 (/a,/b)
  chain: DevelopGravity\LuaExt\Exception\RuntimeError <- FlushFailure <- FlushFailure
limit: DevelopGravity\LuaExt\Exception\CpuLimitError <- FlushFailure; write() calls: 1
built on the first: FlushFailure: second, previous is the first; write() calls: 3 (/a,/b,/c)
  chain: FlushFailure(second, previous is the first) <- FlushFailure(first)
  destructed before the host let go: []
  the host let go and got: from its destructor
call error: FlushFailure(wrapper of the call's own) <- DomainException(the call's own); the same object: false
  destructed before the host let go: []
shared previous, destructor counts: FlushFailure: write 1; write() calls: 3 (/a,/b,/c)
  chain: FlushFailure(write 1) <- LogicException(the shared root)
  destructed by the end of the call: {"write 2":1,"write 3":1}
  destructed once the host let go: {"write 2":1,"write 3":1,"write 1":1}
shared previous, destructor throws: FlushFailure: write 1; write() calls: 3 (/a,/b,/c)
  chain: FlushFailure(write 1) <- LogicException(the shared root) <- LogicException(from a destructor)
  destructed by the end of the call: {"write 2":1,"write 3":1}
  destructed once the host let go: {"write 2":1,"write 3":1,"write 1":1}
call error, shared previous: DomainException(the call's own) <- LogicException(the shared root); the same object: true; write() calls: 2
  destructed by the end of the call: {"write 2":1,"write 1":1}
first call: FlushFailure(only once)
next call: [7]; written: /a,/z
