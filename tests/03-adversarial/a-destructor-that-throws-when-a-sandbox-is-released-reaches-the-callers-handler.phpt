--TEST--
An exception a destructor throws while a sandbox is released by its last reference reaches the nearest catch and finally of the caller
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A sandbox local to a function is released by the engine in the function's own frame, and its
// close runs the destructors of the objects it held there. What they throw must be looked for a
// handler where the release happened, like any exception a destructor throws, whatever else the
// frame was throwing.

final class Boom
{
	/** Counts the destructors that ran, so the messages say in which order they threw. */
	public static int $thrown = 0;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new LogicException('destructor ' . ++self::$thrown);
	}
}

function build(int $count): Sandbox
{
	Boom::$thrown = 0;

	$sandbox = new Sandbox(new SandboxConfig());
	$sandbox->registerClass(Boom::class);
	(void) $sandbox->eval('held = {}' . str_repeat(' held[#held + 1] = Boom.new()', $count));

	return $sandbox;
}

function describe(Throwable $thrown): string
{
	$chain = [];

	for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
		$chain[] = $link->getMessage();
	}

	return implode(' <- ', $chain);
}

function throwsOneDestructor(): void
{
	$sandbox = build(1);

	throw new RuntimeException('own');
}

function throwsTwoDestructors(): void
{
	$sandbox = build(2);

	throw new RuntimeException('own');
}

function returnsOneDestructor(): int
{
	$sandbox = build(1);

	return 1;
}

function returnsTwoDestructors(): int
{
	$sandbox = build(2);

	return 1;
}

function insideAGenerator(): void
{
	$generator = (static function (): Generator {
		$sandbox = build(2);
		yield 1;
	})();

	foreach ($generator as $ignored) {
	}

	unset($generator);
}

function insideAFiber(): void
{
	$fiber = new Fiber(static function (): void {
		try {
			returnsTwoDestructors();
		} catch (Throwable $thrown) {
			echo 'the Fiber caught ', describe($thrown), "\n";
			throw $thrown;
		}
	});
	$fiber->start();
}

function unsetInTheMiddleOfAStatement(): void
{
	$sandbox = build(2);
	$values = [1, $sandbox = null, 3];
}

/** The release happens in the very frame that has the try. */
function releaseUnderItsOwnHandler(): void
{
	$sandbox = build(2);

	try {
		$sandbox = null;
	} catch (Throwable $thrown) {
		echo 'its own catch got ', describe($thrown), "\n";
	} finally {
		echo "its own finally ran\n";
	}
}

/** Called directly between a catch and a finally, inside an outer handler that must not see it. */
foreach ([
	'throwsOneDestructor', 'throwsTwoDestructors', 'returnsOneDestructor', 'returnsTwoDestructors',
	'insideAGenerator', 'insideAFiber', 'unsetInTheMiddleOfAStatement', 'releaseUnderItsOwnHandler',
] as $name) {
	try {
		try {
			$name();
			echo "$name: nothing thrown\n";
		} catch (Throwable $thrown) {
			echo "$name: caught ", describe($thrown), "\n";
		} finally {
			echo "$name: finally ran\n";
		}
	} catch (Throwable $thrown) {
		echo "$name: reached the OUTER handler: ", describe($thrown), "\n";
	}
}

/** With only a finally: it runs first, then the outer handler gets the exception. */
foreach (['throwsTwoDestructors', 'returnsTwoDestructors'] as $name) {
	try {
		try {
			$name();
		} finally {
			echo "$name: finally ran\n";
		}
	} catch (Throwable $thrown) {
		echo "$name: then the outer handler got ", describe($thrown), "\n";
	}
}
?>
--EXPECT--
throwsOneDestructor: caught destructor 1 <- own
throwsOneDestructor: finally ran
throwsTwoDestructors: caught destructor 2 <- destructor 1 <- own
throwsTwoDestructors: finally ran
returnsOneDestructor: caught destructor 1
returnsOneDestructor: finally ran
returnsTwoDestructors: caught destructor 2 <- destructor 1
returnsTwoDestructors: finally ran
insideAGenerator: caught destructor 2 <- destructor 1
insideAGenerator: finally ran
the Fiber caught destructor 2 <- destructor 1
insideAFiber: caught destructor 2 <- destructor 1
insideAFiber: finally ran
unsetInTheMiddleOfAStatement: caught destructor 2 <- destructor 1
unsetInTheMiddleOfAStatement: finally ran
its own catch got destructor 2 <- destructor 1
its own finally ran
releaseUnderItsOwnHandler: nothing thrown
releaseUnderItsOwnHandler: finally ran
throwsTwoDestructors: finally ran
throwsTwoDestructors: then the outer handler got destructor 2 <- destructor 1 <- own
returnsTwoDestructors: finally ran
returnsTwoDestructors: then the outer handler got destructor 2 <- destructor 1
