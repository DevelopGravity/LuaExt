--TEST--
Output still owed when an exception destroys the sandbox is delivered, and the exception under way stays what the caller catches
--EXTENSIONS--
luaext
--INI--
max_execution_time=60
--FILE--
<?php

declare(strict_types=1);

use DevelopGravity\LuaExt\Exception\WallClockLimitError;
use DevelopGravity\LuaExt\Limits;
use DevelopGravity\LuaExt\OutputMode;
use DevelopGravity\LuaExt\Sandbox;
use DevelopGravity\LuaExt\SandboxConfig;

// A function that holds a sandbox with an unfinished line and then throws: the sandbox is
// destroyed while the exception is on its way out. The engine refuses to call any host code
// while an exception is pending, so the destruction sets the exception aside, delivers the
// owed bytes, and puts it back (or chains it beneath whatever the callback threw), the way
// zend_objects_destroy_object() does for a destructor.

/** @var list<string> $received */
$received = [];

function describe(Throwable $thrown): string
{
	$chain = [];

	for ($link = $thrown; $link !== null; $link = $link->getPrevious()) {
		$chain[] = $link->getMessage();
	}

	return implode(' <- ', $chain);
}

function owing(callable $callback, int $chunkBytes = 4096, string $script = 'io.write("owed")'): Sandbox
{
	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: $callback,
		outputChunkBytes: $chunkBytes,
	));
	(void) $sandbox->eval($script);

	return $sandbox;
}

function throwsWhileOwing(callable $callback, int $chunkBytes = 4096, string $script = 'io.write("owed")'): never
{
	$sandbox = owing($callback, $chunkBytes, $script);

	throw new LogicException('own');
}

function returnsWhileOwing(callable $callback): int
{
	$sandbox = owing($callback);

	return 1;
}

$recorder = static function (string $chunk, bool $isStandardError) use (&$received): void {
	$received[] = $chunk;
};

// 1. The bytes arrive, and the caller catches the object that was thrown.
$received = [];
$original = new LogicException('own');

try {
	(static function () use ($recorder, $original): void {
		$sandbox = owing($recorder);

		throw $original;
	})();
} catch (Throwable $caught) {
	echo '1. ', $caught === $original ? 'the original object' : 'ANOTHER OBJECT', ', previous: ',
		var_export($caught->getPrevious(), true), ', delivered: ', json_encode($received), "\n";
}

// 1b. A function called by name between a catch and a finally.
$received = [];

try {
	try {
		throwsWhileOwing($recorder);
	} catch (LogicException $caught) {
		echo '1b. caught ', describe($caught), ', delivered: ', json_encode($received), "\n";
	} finally {
		echo "1b. finally ran\n";
	}
} catch (Throwable $caught) {
	echo '1b. REACHED THE OUTER HANDLER: ', describe($caught), "\n";
}

// 2. The callback throws too: its exception is what the caller catches, the one under way is
// its previous.
$received = [];

try {
	try {
		throwsWhileOwing(static function (string $chunk, bool $isStandardError) use (&$received): void {
			$received[] = $chunk;

			throw new DomainException('from the callback');
		});
	} catch (DomainException $caught) {
		echo '2. caught ', describe($caught), ', delivered: ', json_encode($received), "\n";
	} finally {
		echo "2. finally ran\n";
	}
} catch (Throwable $caught) {
	echo '2. REACHED THE OUTER HANDLER: ', describe($caught), "\n";
}

// 3. The exception under way came from the output callback itself. The callback is not called
// again for the bytes it was given.
$calls = 0;

try {
	(static function () use (&$calls): void {
		$sandbox = new Sandbox(new SandboxConfig(
			outputMode: OutputMode::Callback,
			outputCallback: static function (string $chunk, bool $isStandardError) use (&$calls): void {
				$calls++;

				throw new DomainException('from the callback');
			},
		));

		(void) $sandbox->eval('io.write("owed") io.write("\n")');
	})();
} catch (Throwable $caught) {
	echo '3. caught ', get_class($caught), ': ', describe($caught), ', callback calls: ', $calls, "\n";
}

// 3b. The same with more bytes owed than the callback was given: it threw on the first piece,
// the bytes it was given are not offered again, and the rest (never handed over) is offered once
// when the sandbox is destroyed. It throws again: that exception is on top, the first beneath it.
$pieces = [];

try {
	(static function () use (&$pieces): void {
		$sandbox = new Sandbox(new SandboxConfig(
			outputMode: OutputMode::Callback,
			outputCallback: static function (string $chunk, bool $isStandardError) use (&$pieces): void {
				$pieces[] = $chunk;

				throw new DomainException('from the callback ' . count($pieces));
			},
			outputChunkBytes: 4,
		));

		(void) $sandbox->eval('io.write("0123456789")');
	})();
} catch (Throwable $caught) {
	echo '3b. caught ', describe($caught), ', pieces: ', json_encode($pieces), "\n";
}

// 4. A flush that a limit stopped leaves several pieces owed. The callback throws on the third
// piece while the sandbox is destroyed: the pieces before it were delivered, the rest is
// dropped as a throwing callback always drops what follows its failed piece, and the caller
// catches the callback's exception with the one under way beneath it.
function owingSeveralPieces(array &$pieces, bool &$destroying): Sandbox
{
	$sandbox = new Sandbox(new SandboxConfig(
		outputMode: OutputMode::Callback,
		outputCallback: static function (string $chunk, bool $isStandardError) use (&$pieces, &$destroying): void {
			$pieces[] = strlen($chunk);

			if (!$destroying && count($pieces) === 2) {
				usleep(500000);
			}

			if ($destroying && count($pieces) === 5) {
				throw new DomainException('from the callback');
			}
		},
		outputChunkBytes: 64,
		limits: new Limits(outputBytes: 1048576, cpuSeconds: 10.0, wallClockSeconds: 0.2, billHostTime: true),
	));

	try {
		(void) $sandbox->eval('print(("0123456789"):rep(200))', '=stopped');
		echo "NOT STOPPED\n";
	} catch (WallClockLimitError) {
	}

	return $sandbox;
}

function throwsWhileOwingSeveralPieces(array &$pieces, bool &$destroying): never
{
	$sandbox = owingSeveralPieces($pieces, $destroying);
	$destroying = true;

	throw new LogicException('own');
}

$pieces = [];
$destroying = false;

try {
	throwsWhileOwingSeveralPieces($pieces, $destroying);
} catch (Throwable $caught) {
	echo '4. caught ', describe($caught), ', pieces: ', json_encode($pieces), "\n";
}

// 5. Returning (nothing under way) delivers as before.
$received = [];
returnsWhileOwing($recorder);
echo '5. delivered: ', json_encode($received), "\n";

// 6. The collector frees a sandbox that is part of a cycle, with bytes owed.
$received = [];
(static function () use ($recorder): void {
	$holder = new stdClass();
	$holder->sandbox = owing($recorder);
	$holder->self = $holder;
})();
echo '6. before collection: ', json_encode($received), "\n";
gc_collect_cycles();
echo '6. after collection: ', json_encode($received), "\n";

// 7. The callback runs while the exception is set aside: it may start the collector and use the
// sandbox that is being destroyed (reached through a weak reference), which is closed for it.
$seen = [];
$weak = null;

function throwsWithReentry(array &$seen, ?WeakReference &$weak): never
{
	$sandbox = owing(static function (string $chunk, bool $isStandardError) use (&$seen, &$weak): void {
		$seen[] = $chunk;
		gc_collect_cycles();

		try {
			(void) $weak->get()->eval('return 1');
			$seen[] = 'the sandbox ran';
		} catch (Throwable $reentry) {
			$seen[] = get_class($reentry);
		}
	});
	$weak = WeakReference::create($sandbox);

	throw new LogicException('own');
}

try {
	throwsWithReentry($seen, $weak);
} catch (Throwable $caught) {
	echo '7. caught ', describe($caught), ', seen by the callback: ', json_encode($seen), "\n";
}

// 8. A Fiber that suspends inside the callback, resumed later.
$received = [];
$fiber = new Fiber(static function () use (&$received): void {
	try {
		throwsWhileOwing(static function (string $chunk, bool $isStandardError) use (&$received): void {
			$received[] = $chunk . ' (before suspending)';
			Fiber::suspend('suspended');
			$received[] = 'resumed';
		});
	} catch (Throwable $caught) {
		echo '8. the Fiber caught ', describe($caught), ', delivered: ', json_encode($received), "\n";
	}
});
echo '8. ', var_export($fiber->start(), true), "\n";

if ($fiber->isSuspended()) {
	$fiber->resume();
}

// 9. The same Fiber, destroyed instead of resumed: it unwinds, and nothing is left behind.
$received = [];
$unwound = false;
$fiber = new Fiber(static function () use (&$received, &$unwound): void {
	try {
		throwsWhileOwing(static function (string $chunk, bool $isStandardError) use (&$received): void {
			$received[] = $chunk;
			Fiber::suspend('suspended');
			$received[] = 'resumed';
		});
	} finally {
		$unwound = true;
	}
});
try {
	$fiber->start();
} catch (Throwable $caught) {
	echo '9. start() threw ', describe($caught), "\n";
}

unset($fiber);
echo '9. unwound: ', var_export($unwound, true), ', delivered: ', json_encode($received), "\n";

// 10. Children, for the exits that end the request.
function child(string $body): string
{
	$script = tempnam(sys_get_temp_dir(), 'luaext-owed-') . '.php';
	file_put_contents($script, '<?php declare(strict_types=1);
use DevelopGravity\LuaExt\{OutputMode, Sandbox, SandboxConfig};
function owing(callable $callback): Sandbox {
	$sandbox = new Sandbox(new SandboxConfig(outputMode: OutputMode::Callback, outputCallback: $callback));
	(void) $sandbox->eval(\'io.write("owed")\');
	return $sandbox;
}
' . $body);

	$process = proc_open(
		[PHP_BINARY, '-n', '-d', 'max_execution_time=30',
		 '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=luaext',
		 '-d', 'display_startup_errors=0', $script],
		[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
		$pipes,
	);
	stream_set_blocking($pipes[1], false);

	$output = '';
	$deadline = microtime(true) + 20;

	while (true) {
		$output .= stream_get_contents($pipes[1]);
		$status = proc_get_status($process);

		if (!$status['running']) {
			$exitCode = $status['exitcode'];
			break;
		}

		if (microtime(true) > $deadline) {
			proc_terminate($process, 9);
			$output .= "HUNG\n";
			$exitCode = -1;
			break;
		}

		usleep(20000);
	}

	$output .= stream_get_contents($pipes[1]);
	proc_close($process);
	unlink($script);

	return trim($output) . ' [status ' . ($exitCode === -1 ? 'killed' : $exitCode) . ']';
}

// exit() unwinding the function: as before, nothing is delivered and the exit is the end.
echo '10a. ', child('
function f(): void { $sandbox = owing(static function (string $chunk, bool $e): void { echo "delivered\n"; }); exit(3); }
try { f(); } catch (Throwable $caught) { echo "CAUGHT\n"; } finally { echo "FINALLY\n"; }
'), "\n";

// The callback calls exit() while the exception under way is set aside: the exit wins.
echo '10b. ', child('
function f(): void { $sandbox = owing(static function (string $chunk, bool $e): void { echo "callback\n"; exit(5); }); throw new LogicException("own"); }
try { f(); } catch (Throwable $caught) { echo "CAUGHT\n"; } finally { echo "FINALLY\n"; }
echo "AFTER\n";
'), "\n";
?>
--EXPECT--
1. the original object, previous: NULL, delivered: ["owed"]
1b. caught own, delivered: ["owed"]
1b. finally ran
2. caught from the callback <- own, delivered: ["owed"]
2. finally ran
3. caught DomainException: from the callback, callback calls: 1
3b. caught from the callback 2 <- from the callback 1, pieces: ["0123","4567"]
4. caught from the callback <- own, pieces: [64,64,64,64,64]
5. delivered: ["owed"]
6. before collection: []
6. after collection: ["owed"]
7. caught own, seen by the callback: ["owed","DevelopGravity\\LuaExt\\Exception\\ClosedSandboxError"]
8. 'suspended'
8. the Fiber caught own, delivered: ["owed (before suspending)","resumed"]
9. unwound: true, delivered: ["owed"]
10a.  [status 3]
10b. callback [status 5]
