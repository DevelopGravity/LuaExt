--TEST--
A ModuleResolver that re-enters compile() under an interrupt gets HostAbortError, not an assertion abort
--EXTENSIONS--
luaext
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Capabilities;
use DevelopGravity\LuaExt\ModuleResolver;
use DevelopGravity\LuaExt\ModuleSource;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// The resolver runs while the outer require frame holds a no-raise bracket. The
// nested compile() is its own entry into the interpreter, and a raise inside
// the parser unwinds only as far as the parser, so the debug build's assertion
// must not see the outer bracket.
final class InterruptingResolver implements ModuleResolver
{
	public ?Sandbox $sandbox = null;

	public function resolve(string $module, string $requestedBy): ?ModuleSource
	{
		$this->sandbox->interrupt();

		try {
			(void) $this->sandbox->compile('return 1');
			echo "nested compile returned\n";
		} catch (Throwable $exception) {
			echo 'nested: ', $exception::class, "\n";
		}

		return null;
	}
}

$resolver = new InterruptingResolver();
$sandbox = new Sandbox(new SandboxConfig(
	capabilities: (new Capabilities())->with(require: true),
	moduleResolver: $resolver,
));
$resolver->sandbox = $sandbox;

try {
	(void) $sandbox->eval('return pcall(require, "x")');
	echo "outer returned\n";
} catch (Throwable $exception) {
	echo 'outer: ', $exception::class, "\n";
}
?>
--EXPECT--
nested: DevelopGravity\LuaExt\Exception\HostAbortError
outer: DevelopGravity\LuaExt\Exception\HostAbortError
