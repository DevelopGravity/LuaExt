--TEST--
A destructor the cycle collector runs inside the host's own work cannot catch a finaliser's fatal in a nested entry
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
zend.enable_gc=1
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\FileStat;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\RangedFileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/** A registered host class: constructing one from Lua is one place the engine drops a reference. */
final class Widget
{
	#[LuaMethod]
	public function __construct()
	{
	}
}

/** Hands back a stat result it also keeps, so releasing the copy is a decrement, not a free (a collector root). */
final class Backend implements RangedFileSystem
{
	/** @var list<FileStat> */
	public array $kept = [];

	public function exists(string $path): bool { return true; }
	public function stat(string $path): ?FileStat
	{
		$stat = new FileStat(10, 0);
		$this->kept[] = $stat;

		return $stat;
	}

	public function read(string $path): string { return 'xxxxxxxxxx'; }
	public function write(string $path, string $contents): void {}
	public function delete(string $path): void {}
	public function rename(string $from, string $to): void {}
	public function list(string $path): array { return []; }
	public function readRange(string $path, int $offset, int $length): string { return 'x'; }
	public function writeRange(string $path, int $offset, string $data): void {}
	public function truncate(string $path, int $size): void {}
}

/**
 * A garbage cycle. When the collector frees it, the destructor is host PHP that runs
 * with no callback frame open, and re-enters the sandbox through the entry under test.
 */
final class Cycle
{
	public static ?Closure $reenter = null;

	/** What the script last announced, so the test can tell where the destructor ran. */
	public static string $where = 'nowhere';

	public static string $ranWhere = '';

	/** @var array<string, true> */
	public static array $caught = [];

	public ?Cycle $self = null;

	public function __construct(public readonly bool $reenters)
	{
		$this->self = $this;
	}

	public function __destruct()
	{
		if (!$this->reenters) {
			return;
		}

		self::$ranWhere = self::$where;

		for ($index = 0; $index < 3000; $index++) {
			try {
				(self::$reenter)($index);
			} catch (Throwable $error) {
				self::$caught[(new ReflectionClass($error))->getShortName()] = true;
			}
		}
	}
}

/* Where the engine drops a reference, as Lua sees it. */
$triggers = [
	'new' => 'host.mark("new") for i = 1, 1500 do Widget.new() end host.mark("after")',
	'seek' => 'local f = assert(io.open("/x", "r")) host.mark("seek") for i = 1, 1500 do f:seek("end") end host.mark("after")',
];

/* How the destructor re-enters, and what the outer finaliser does to be fatal. */
$cases = [
	['new', 'getGlobal', fn (Sandbox $s, int $i) => $s->getGlobal('missing' . $i), 'string.dump(function() end)'],
	['new', 'eval', fn (Sandbox $s, int $i) => $s->eval('collectgarbage() return 1', '=inner'), 'string.dump(function() end)'],
	['seek', 'registerLibrary', fn (Sandbox $s, int $i) => $s->registerLibrary('lib' . $i, ['f' => static fn () => 1]), 'string.dump(function() end)'],
	['seek', 'wrapCallable', fn (Sandbox $s, int $i) => $s->wrapCallable(static fn () => 1), 'string.dump(function() end)'],
	['seek', 'registerLibrary', fn (Sandbox $s, int $i) => $s->registerLibrary('lib' . $i, ['f' => static fn () => 1]), 'local t = {} for i = 1, 1e9 do t[i] = {i} end'],
];

foreach ($cases as [$trigger, $entry, $reenter, $finaliser]) {
	$backend = new Backend();
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, gcControl: true),
		filesystem: $backend,
		limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 25.0, memoryBytes: 32 * 1024 * 1024),
	));
	$sandbox->registerClass(Widget::class);
	$sandbox->registerLibrary('host', [
		'mark' => static function (string $where): void { Cycle::$where = $where; },
		/*
		 * A full collection inside the callback queues the finaliser without running it
		 * (finalisers wait while a host frame is open). The root buffer is then filled to
		 * within a hundred roots of the collector's threshold, one cycle re-entering:
		 * the references the script's loop makes the engine drop push it over, and the
		 * destructor runs mid-loop, never at the callback's own return.
		 */
		'queue' => static function () use (&$sandbox): void {
			(void) $sandbox->eval('collectgarbage() collectgarbage("stop")', '=queue');

			gc_collect_cycles();
			new Cycle(true);

			for ($index = gc_status()['threshold'] - gc_status()['roots'] - 100; $index > 0; $index--) {
				new Cycle(false);
			}
		},
	]);

	/* Whatever the previous round left in the root buffer must not run against this one. */
	Cycle::$reenter = static fn (int $index): null => null;
	gc_collect_cycles();
	Cycle::$reenter = static fn (int $index) => $reenter($sandbox, $index);
	Cycle::$where = 'nowhere';
	Cycle::$ranWhere = '';
	Cycle::$caught = [];

	try {
		(void) $sandbox->eval("probe = 'never ran'\nsetmetatable({}, {__gc = function() probe = 'started' $finaliser probe = 'finished' end})\nhost.queue()\ncollectgarbage('restart')\n" . $triggers[$trigger] . "\nlocal garbage for i = 1, 400000 do garbage = {i} end", '=outer');
		$outcome = 'returned';
	} catch (Throwable $error) {
		$outcome = (new ReflectionClass($error))->getShortName();
	}

	printf("%s/%s/%s: destructor ran in '%s', outer eval %s, nested call caught: %s\n",
		$trigger, $entry, str_contains($finaliser, 'dump') ? 'refusal' : 'memory',
		Cycle::$ranWhere, $outcome, implode(', ', array_keys(Cycle::$caught)) ?: 'nothing');
}
?>
--EXPECT--
new/getGlobal/refusal: destructor ran in 'new', outer eval FeatureNotGrantedError, nested call caught: nothing
new/eval/refusal: destructor ran in 'new', outer eval FeatureNotGrantedError, nested call caught: nothing
seek/registerLibrary/refusal: destructor ran in 'seek', outer eval FeatureNotGrantedError, nested call caught: nothing
seek/wrapCallable/refusal: destructor ran in 'seek', outer eval FeatureNotGrantedError, nested call caught: nothing
seek/registerLibrary/memory: destructor ran in 'seek', outer eval MemoryLimitError, nested call caught: nothing
