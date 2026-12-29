<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\LuaMethod;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

/**
 * A destructor of the host objects a script holds: it throws, in the order of the
 * destructors that ran.
 */
final class DestroyedPathBoom
{
	public static int $thrown = 0;

	#[LuaMethod]
	public function __construct() {}

	public function __destruct()
	{
		throw new LogicException('destructor ' . ++self::$thrown);
	}
}

/** @var list<string> $destroyedPathDelivered what the output callback was given */
$destroyedPathDelivered = [];

function destroyed_path_describe(Throwable $thrown): string
{
	$chain = [];

	for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
		$chain[] = $link->getMessage();
	}

	return implode(' <- ', $chain);
}

function destroyed_path_build(int $held, bool $callbackThrows = false): Sandbox
{
	global $destroyedPathDelivered;

	DestroyedPathBoom::$thrown = 0;

	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStandardError) use (&$destroyedPathDelivered, $callbackThrows): void {
			$destroyedPathDelivered[] = $chunk;

			if ($callbackThrows) {
				throw new DomainException('from the callback');
			}
		},
	));
	$sandbox->registerClass(DestroyedPathBoom::class);
	(void) $sandbox->eval('held = {}' . str_repeat(' held[#held + 1] = DestroyedPathBoom.new()', $held) . ' io.write("owed")');

	return $sandbox;
}

function destroyed_path_throws(int $held, bool $callbackThrows = false): void
{
	$sandbox = destroyed_path_build($held, $callbackThrows);

	throw new RuntimeException('own');
}

function destroyed_path_returns(int $held, bool $callbackThrows = false): int
{
	$sandbox = destroyed_path_build($held, $callbackThrows);

	return 1;
}

function destroyed_path_in_a_generator(): void
{
	$generator = (static function (): Generator {
		$sandbox = destroyed_path_build(2);
		yield 1;
	})();

	foreach ($generator as $ignored) {
	}

	unset($generator);
}

function destroyed_path_in_a_fiber(): void
{
	$fiber = new Fiber(static function (): void {
		destroyed_path_throws(2);
	});
	$fiber->start();
}

function destroyed_path_unset_in_a_statement(): void
{
	$sandbox = destroyed_path_build(2);
	$values = [1, $sandbox = null, 3];
}

function destroyed_path_under_its_own_handler(): string
{
	$sandbox = destroyed_path_build(2);

	try {
		$sandbox = null;
	} catch (Throwable $thrown) {
		return 'its own catch got ' . destroyed_path_describe($thrown);
	} finally {
		echo '';
	}

	return 'nothing thrown';
}

function destroyed_path_throws_one(): void { destroyed_path_throws(1); }
function destroyed_path_throws_two(): void { destroyed_path_throws(2); }
function destroyed_path_returns_one(): int { return destroyed_path_returns(1); }
function destroyed_path_returns_two(): int { return destroyed_path_returns(2); }
function destroyed_path_throws_none(): void { destroyed_path_throws(0); }
function destroyed_path_throws_callback(): void { destroyed_path_throws(0, true); }
function destroyed_path_throws_callback_and_destructor(): void { destroyed_path_throws(1, true); }
function destroyed_path_returns_callback(): int { return destroyed_path_returns(0, true); }

function run_destroyed_sandbox_paths(): void
{
	global $destroyedPathDelivered;

	// The functions are called by name between a catch and a finally, inside an outer handler
	// that must not see the exception: a call wrapped in a closure would hide the frame's own
	// handler lookup, which is what these cases are about.
	$names = [
		'destroyed_path_throws_one', 'destroyed_path_throws_two', 'destroyed_path_returns_one',
		'destroyed_path_returns_two', 'destroyed_path_throws_none', 'destroyed_path_throws_callback',
		'destroyed_path_throws_callback_and_destructor', 'destroyed_path_returns_callback',
		'destroyed_path_in_a_generator', 'destroyed_path_in_a_fiber',
		'destroyed_path_unset_in_a_statement', 'destroyed_path_under_its_own_handler',
	];

	foreach ($names as $name) {
		// Run often enough for the JIT to compile the functions involved; every run must agree.
		$outcomes = [];

		for ($run = 0; $run < 8; $run++) {
			$destroyedPathDelivered = [];
			$finally = 'no finally';

			try {
				try {
					$result = $name();
					$outcome = 'returned ' . var_export($result, true);
				} catch (Throwable $thrown) {
					$outcome = 'caught ' . destroyed_path_describe($thrown);
				} finally {
					$finally = 'finally ran';
				}
			} catch (Throwable $thrown) {
				$outcome = 'REACHED THE OUTER HANDLER ' . destroyed_path_describe($thrown);
			}

			$outcomes["$outcome, $finally, delivered " . json_encode($destroyedPathDelivered)] = true;
		}

		echo $name, ': ', count($outcomes) === 1 ? array_key_first($outcomes) : 'UNSTABLE ' . json_encode(array_keys($outcomes)), "\n";
	}
}
