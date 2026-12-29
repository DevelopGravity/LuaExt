--TEST--
A refusal whose destructor throws: a fatal exception ends the call, a catchable one leaves the refusal as it is
--EXTENSIONS--
luaext
--INI--
max_execution_time=30
--FILE--
<?php

declare(strict_types=1);

require __DIR__ . '/memory-filesystem.inc';

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\Exception\RuntimeError;
use DevelopGravity\LuaExt\Exception\VfsError;
use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A VfsError becomes `nil, message` for the script, and the object is released on
// the way. Its destructor is host code: what it throws obeys the same rule as any
// other host failure, so the script must not run on past a fatal exception.

final class NoisyRefusal extends VfsError
{
	public ?Throwable $thrownOnRelease = null;

	public function __destruct()
	{
		echo "  destructor\n";

		if ($this->thrownOnRelease !== null) {
			throw $this->thrownOnRelease;
		}
	}
}

$cases = [
	'fatal' => new LogicException('from the destructor'),
	'catchable' => new RuntimeError('from the destructor'),
	'nothing' => null,
];

foreach ($cases as $name => $thrownOnRelease) {
	echo "$name\n";
	$backend = new class (['/data.txt' => 'contents']) implements FileSystem {
		use MemoryFileSystemBody;

		public ?Throwable $thrownOnRelease = null;

		public function delete(string $path): void
		{
			$refusal = new NoisyRefusal('delete refused');
			$refusal->thrownOnRelease = $this->thrownOnRelease;

			throw $refusal;
		}
	};
	$backend->thrownOnRelease = $thrownOnRelease;
	$sandbox = new Sandbox(new SandboxConfig(
		capabilities: (new Capabilities())->with(vfs: true, vfsWrite: true),
		filesystem: $backend,
	));
	$sandbox->registerLibrary('host', [
		'mark' => static function (): void {
			echo "  the script went on\n";
		},
	]);

	try {
		$returned = $sandbox->eval(<<<'LUA'
			local called, removed, message = pcall(os.remove, "/data.txt")
			steps = "after the refusal"
			host.mark()
			return tostring(called), tostring(removed), message
			LUA, '=vfs');
		echo '  returned ', implode(', ', $returned), "\n";
	} catch (Throwable $thrown) {
		echo '  ', $thrown::class, ': ', $thrown->getMessage(), "\n";
	}

	echo '  steps: ', var_export($sandbox->getGlobal('steps'), true), "\n";
	echo '  next call: ', $sandbox->eval('return 1')[0], "\n";
	$sandbox->close();
}

?>
--EXPECT--
fatal
  destructor
  LogicException: from the destructor
  steps: NULL
  next call: 1
catchable
  destructor
  the script went on
  returned true, nil, delete refused
  steps: 'after the refusal'
  next call: 1
nothing
  destructor
  the script went on
  returned true, nil, delete refused
  steps: 'after the refusal'
  next call: 1
