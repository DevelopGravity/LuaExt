<?php

declare(strict_types=1);

/**
 * Host-side helpers for the loops-stop-at-the-limit tests.
 *
 * Every host call spends a fixed amount of PROCESS CPU time, measured with
 * getrusage() rather than the wall clock. That makes the number of calls a
 * 0.2 s CPU limit can allow independent of the machine: a fast one cannot do
 * more than limit / cost of them, and a slow or loaded one gets fewer, because
 * the limit fires earlier in terms of calls and never later than the bound the
 * tests assert.
 */

use DevelopGravity\LuaExt\FileSystem;
use DevelopGravity\LuaExt\RangedFileSystem;

require_once __DIR__ . '/../06-vfs/memory-filesystem.inc';

/**
 * Spend at least the given amount of process CPU time.
 */
function burnCpuMicroseconds(int $microseconds): void
{
	$started = getrusage();
	$startedMicroseconds = $started['ru_utime.tv_sec'] * 1000000 + $started['ru_utime.tv_usec']
		+ $started['ru_stime.tv_sec'] * 1000000 + $started['ru_stime.tv_usec'];

	do {
		$now = getrusage();
		$elapsedMicroseconds = $now['ru_utime.tv_sec'] * 1000000 + $now['ru_utime.tv_usec']
			+ $now['ru_stime.tv_sec'] * 1000000 + $now['ru_stime.tv_usec'] - $startedMicroseconds;
	} while ($elapsedMicroseconds < $microseconds);
}

/**
 * A ranged backend whose reads and writes each burn CPU, and which counts them.
 */
final class BurningRangedFileSystem implements RangedFileSystem
{
	use MemoryFileSystemBody;

	public int $rangeCalls = 0;

	public function __construct(array $files = [], private readonly int $burnMicroseconds = 600)
	{
		$this->files = $files;
	}

	public function readRange(string $path, int $offset, int $length): string
	{
		$this->rangeCalls++;
		burnCpuMicroseconds($this->burnMicroseconds);

		return substr($this->files[$path] ?? '', $offset, $length);
	}

	public function writeRange(string $path, int $offset, string $data): void
	{
		$this->rangeCalls++;
		burnCpuMicroseconds($this->burnMicroseconds);
		$this->files[$path] = substr_replace($this->files[$path] ?? '', $data, $offset, strlen($data));
	}

	public function truncate(string $path, int $size): void
	{
		$this->files[$path] = substr($this->files[$path] ?? '', 0, $size);
	}
}

/**
 * A whole-file backend whose existence checks each burn CPU, and which counts them.
 */
final class BurningFileSystem implements FileSystem
{
	use MemoryFileSystemBody {
		exists as private memoryExists;
	}

	public int $existsCalls = 0;

	public function __construct(array $files = [], private readonly int $burnMicroseconds = 600)
	{
		$this->files = $files;
	}

	public function exists(string $path): bool
	{
		$this->existsCalls++;
		burnCpuMicroseconds($this->burnMicroseconds);

		return $this->memoryExists($path);
	}
}
