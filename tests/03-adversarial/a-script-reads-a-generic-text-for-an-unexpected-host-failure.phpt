--TEST--
A script reads a generic text for a host failure that is not a RuntimeError, whichever way it looks, and the host loses nothing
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
use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The text of a host exception that is not a RuntimeError of this extension may hold a
// credential or a path. The script must not be able to read it, however it asks: the
// message, the class name, the file and the previous exceptions are all the host's.
// The host loses nothing: it still gets the original object, and a message it reads
// itself keeps the original text.

final class SecretNamedFailure extends DomainException {}

final class Thrower
{
	public static ?Throwable $failure = null;

	#[LuaMethod]
	public static function make(): self
	{
		return new self();
	}

	#[LuaMethod]
	public function boom(): void
	{
		throw self::$failure;
	}
}

final class ThrowingResolver implements ModuleResolver
{
	public function __construct(private readonly Throwable $failure) {}

	public function resolve(string $module, string $requestedBy): ?ModuleSource
	{
		throw $this->failure;
	}
}

$secret = 'secret-text';
$prelude = <<<'LUA'
	seen = {}
	function forms(e)
		local out = {}
		out[#out + 1] = tostring(e)
		out[#out + 1] = string.format("%s", e)
		out[#out + 1] = "[" .. tostring(e) .. "]"
		local traced = debug.traceback(e)
		out[#out + 1] = type(traced) == "string" and traced or tostring(traced)
		out[#out + 1] = tostring(select(2, pcall(tostring, e)))
		local ok, direct = pcall(function() return debug.getmetatable(e).__tostring(e) end)
		out[#out + 1] = tostring(direct)
		return out
	end
	function closer(tag)
		return setmetatable({}, {__close = function(_, e) seen[tag] = forms(e) end})
	end
LUA;

/** Where the script triggers the failure, each reaching the host through a different door. */
$doors = [
	'callback' => 'host.fail()',
	'require' => 'require("anything")',
	'file' => 'io.open("/data.txt", "r")',
	'proxy' => 'Thrower.make():boom()',
];

/** How the script looks at the error value on its way out. */
$views = [
	'close' => 'local c <close> = closer("close"); DOOR',
	'wrap' => 'local c <close> = closer("outer"); coroutine.wrap(function() local d <close> = closer("close"); DOOR end)()',
	'resume' => 'local c <close> = closer("outer"); local co = coroutine.create(function() local d <close> = closer("close"); DOOR end); coroutine.resume(co)',
	'xpcall' => 'local c <close> = closer("close"); xpcall(function() DOOR end, function(m) seen.handler = forms(m); return m end)',
	'reraise' => 'local c <close> = closer("close"); local b <close> = setmetatable({}, {__close = function(_, e) pcall(error, e) end}); DOOR',
	'no-metatable' => 'local ok, e0 = pcall(host.soft); local mt = debug.getmetatable(e0); local registry = debug.getregistry(); for key, value in next, registry do if value == mt then registry[key] = nil end end; local c <close> = closer("close"); DOOR',
];

function build(string $door, Throwable $failure, string $secret): Sandbox
{
	$backend = new class () implements FileSystem {
		public ?Throwable $failure = null;

		public function exists(string $path): bool { throw $this->failure; }
		public function stat(string $path): ?\DevelopGravity\LuaExt\FileStat { throw $this->failure; }
		public function read(string $path): string { throw $this->failure; }
		public function write(string $path, string $contents): void { throw $this->failure; }
		public function delete(string $path): void { throw $this->failure; }
		public function rename(string $from, string $to): void { throw $this->failure; }
		public function list(string $path): array { throw $this->failure; }
	};
	$backend->failure = $failure;
	Thrower::$failure = $failure;

	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: new Capabilities(
			require: true,
			vfs: true,
			debugTraceback: true,
			debugIntrospect: true,
			debugMutate: true,
		),
		filesystem: $backend,
		moduleResolver: new ThrowingResolver($failure),
		limits: new Limits(cpuSeconds: 20.0, wallClockSeconds: 30.0),
	));
	$sandbox->registerClass(Thrower::class);
	$sandbox->registerLibrary('host', [
		'fail' => static function () use ($failure): never { throw $failure; },
		'soft' => static function (): never { throw new RuntimeError('visible-text'); },
	]);
	(void) $sandbox->eval($GLOBALS['prelude'], '=prelude');

	return $sandbox;
}

$mentions = ['secret-text', 'SecretNamedFailure', basename(__FILE__)];

foreach ($doors as $doorName => $door) {
	foreach ($views as $viewName => $view) {
		$failure = new SecretNamedFailure($secret, 7, new LogicException('previous-secret'));
		$sandbox = build($doorName, $failure, $secret);
		(void) $sandbox->eval('function run() ' . str_replace('DOOR', $door, $view) . ' end', '=setup');

		try {
			(void) $sandbox->call('run');
			$thrown = 'nothing';
			$original = false;
		} catch (Throwable $error) {
			$thrown = $error::class;
			$original = $error === $failure || $error->getPrevious() === $failure;
		}

		$seen = $sandbox->eval('return seen')[0];
		$flat = json_encode($seen, JSON_THROW_ON_ERROR);
		$leaked = array_values(array_filter($mentions, static fn (string $text): bool => str_contains($flat, $text)));
		$text = $seen['close'][1] ?? '(none)';
		printf(
			"%-8s %-12s thrown %s, host got original %s, leaked [%s], text '%s'\n",
			$doorName,
			$viewName,
			$thrown,
			var_export($original, true),
			implode(',', $leaked),
			$text,
		);
		$sandbox->close();
	}
}

// An empty message is still the host's: the generic text, not an empty string.
$failure = new DomainException('');
$sandbox = build('callback', $failure, $secret);
(void) $sandbox->eval('function run() ' . str_replace('DOOR', 'host.fail()', $views['close']) . ' end', '=setup');

try {
	(void) $sandbox->call('run');
} catch (Throwable $error) {
	printf("empty message: original %s, text '%s'\n", var_export($error === $failure, true), $sandbox->eval('return seen.close[1]')[0]);
}

$sandbox->close();

// What the host reads itself keeps the original text: a saved error raised again.
$failure = new SecretNamedFailure($secret);
$sandbox = build('callback', $failure, $secret);
(void) $sandbox->eval(<<<'LUA'
	stash = {}
	function run()
		local keep <close> = setmetatable({}, {__close = function(_, e) stash[1] = e end})
		host.fail()
	end
LUA, '=setup');

try {
	(void) $sandbox->call('run');
} catch (Throwable $error) {
	printf("first: %s, original %s\n", $error::class, var_export($error === $failure, true));
}

try {
	(void) $sandbox->eval('error(stash[1])', '=again');
} catch (Throwable $error) {
	printf("again: %s, original %s, text kept: %s\n", $error::class, var_export($error === $failure, true), var_export(str_contains($error->getMessage(), $secret), true));
}

$sandbox->close();

// A RuntimeError of this extension says what the host meant the script to read. A
// previous exception it carries is still the host's.
$sandbox = new Sandbox(new SandboxConfig(capabilities: new Capabilities(debugTraceback: true)));
$sandbox->registerLibrary('host', [
	'soft' => static function () use ($secret): never { throw new RuntimeError('visible-text', 0, new LogicException($secret)); },
]);
[$visible] = $sandbox->eval('local ok, e = pcall(host.soft); return tostring(e) .. "|" .. tostring(debug.traceback(e)) .. "|" .. string.format("%s", e)');
printf("runtime error: visible %s, previous leaked %s\n", var_export(str_contains($visible, 'visible-text'), true), var_export(str_contains($visible, $secret), true));
$sandbox->close();

// A refusal from a backend is `nil, message`, and stays readable.
$backend = new class () implements FileSystem {
	use MemoryFileSystemBody;
};
$backend->refuseOn = ['exists', 'stat', 'read'];
$sandbox = new Sandbox(new SandboxConfig(capabilities: new Capabilities(vfs: true), filesystem: $backend));
[$result] = $sandbox->eval('local file, message = io.open("/missing.txt", "r"); return tostring(message)');
printf("vfs refusal: %s\n", var_export(str_contains($result, 'refused'), true));
$sandbox->close();

?>
--EXPECT--
callback close        thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
callback wrap         thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
callback resume       thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
callback xpcall       thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
callback reraise      thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
callback no-metatable thrown DevelopGravity\LuaExt\Exception\RuntimeError, host got original true, leaked [], text 'a host callback failed'
require  close        thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
require  wrap         thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
require  resume       thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
require  xpcall       thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
require  reraise      thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
require  no-metatable thrown DevelopGravity\LuaExt\Exception\RuntimeError, host got original true, leaked [], text 'a host callback failed'
file     close        thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
file     wrap         thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
file     resume       thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
file     xpcall       thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
file     reraise      thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
file     no-metatable thrown DevelopGravity\LuaExt\Exception\RuntimeError, host got original true, leaked [], text 'a host callback failed'
proxy    close        thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
proxy    wrap         thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
proxy    resume       thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
proxy    xpcall       thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
proxy    reraise      thrown SecretNamedFailure, host got original true, leaked [], text 'a host callback failed'
proxy    no-metatable thrown DevelopGravity\LuaExt\Exception\RuntimeError, host got original true, leaked [], text 'a host callback failed'
empty message: original true, text 'a host callback failed'
first: SecretNamedFailure, original true
again: DevelopGravity\LuaExt\Exception\HostAbortError, original false, text kept: true
runtime error: visible true, previous leaked false
vfs refusal: true
