# Platform support

The CPU limit is enforced on every platform with a per-thread CPU clock, but how finely it
is measured depends on the platform. `Sandbox::features()` reports the platform's real
resolution and level instead of a boolean, and a limit the platform cannot honour is
refused with `ConfigurationError` rather than ignored. The limits also hold in a
`pcntl_fork()` child (see [Forking](#forking)).

**PHP versions.** PHP 8.5 and 8.6, NTS and ZTS. `composer.json` allows only those two series.

## What is tested, what only builds

| Platform | Arch | Install | Status |
|---|---|---|---|
| Linux (glibc) | x64, arm64 | build from source | Built and tested in CI, NTS and ZTS, release and debug builds, on 8.5 and 8.6 |
| macOS | x64, arm64 | build from source | Built and tested in CI, NTS and ZTS, release and debug builds, on 8.5 and 8.6. The four combinations are spread over the arm64 and x64 runners, two on each |
| Alpine (musl) | x64 | build from source | Built from the `git archive` output and loaded with opcache on, NTS, on 8.5 and 8.6. The test suite is not run |
| Windows | x64 | prebuilt DLL | Built as NTS and TS DLLs on 8.5 and 8.6, and only `tests/10-lua/` is run on them |
| Windows | arm64 | none | No native build. The x64 DLL under emulation is not tested |
| Other Unix | any | build from source | Not built, not tested |

- **Sanitizers.** The ASan/UBSan, TSan and ASan-without-Zend-MM legs run on Linux x64 and arm64 against NTS
  php-src builds of 8.5 and 8.6. The ZTS and macOS builds run without sanitizers.
- **Windows.** The DLL build is a required, gating CI check (`windows-build.yml`, used by `ci.yml` and
  `release.yml`). The limit-enforcement suites have never run there, so the ~15.6 ms figure below is the
  documented tick of `GetThreadTimes`, not a measurement.
- **musl.** The code builds on Alpine on x64 only. Alpine's default install has no `/bin/bash`, so
  `GNUmakefile` and `Makefile.dev` (developer targets that need bash) are left out of the source archive. In a
  checkout without bash, `GNUmakefile` hands the build, install, test and clean targets to the generated
  `Makefile`. Install `$PHPIZE_DEPS` first (`apk add --no-cache $PHPIZE_DEPS` on the official images).

## Build requirements

- **Linux and macOS:** a C11 compiler with `<stdatomic.h>` and POSIX threads (`pthread.h`, a linkable
  `pthread_create`). `./configure` stops with an error when either is missing.
- **Windows:** MSVC with `/std:c11` and `/experimental:c11atomics`, which `config.w32` sets. The release DLLs
  come from `php/php-windows-builder`; building by hand with the PHP SDK is untested.

## CPU limits per platform

| Platform | Arch | Install | CPU clock source | Typical resolution | `features()['cpuLimit']` |
|---|---|---|---|---|---|
| Linux | x64, arm64 | build from source | `pthread_getcpuclockid` + `clock_gettime` | ~nanoseconds | `Enforced` |
| macOS | x64, arm64 | build from source | `thread_info(THREAD_BASIC_INFO)` | ~microseconds | `Enforced` |
| Windows | x64 | prebuilt DLL | `GetThreadTimes` | **~15.6 ms** (scheduler tick) | `Degraded` |
| Windows | arm64 (WoA) | x64 DLL under emulation, not tested | `GetThreadTimes` | ~15.6 ms | `Degraded` |

`features()` reads the resolution once, at startup: from `clock_getres` on Linux, 1 µs on macOS, and the system
timer interval on Windows. It reports `Enforced` at 1 ms or finer and `Degraded` when coarser. It reports
`Unsupported` when the platform has no readable per-thread CPU clock, or when the watchdog thread cannot start
and [`luaext.hook_count`](configuration.md#ini-settings) is `0`; then `wallClockLimit` is `Unsupported` too. Setting a CPU limit on an `Unsupported` platform throws `ConfigurationError`.

A coarse clock cannot measure a short CPU limit precisely. Whenever `cpuSeconds` is fewer than 20 ticks of the
platform's CPU clock (`cpuSeconds < 20 × cpuResolutionSeconds`), the sandbox arms a companion wall-clock
deadline equal to the CPU limit itself. If that deadline fires first, the script stops with `CpuLimitError`,
because a CPU limit was set. On Linux and macOS the threshold is microseconds or less, so in practice only
Windows trips it, for limits under about 0.31 s. A spinning script stops on every platform; only the precision
degrades.

`Sandbox::features()` returns `cpuLimit`, `wallClockLimit`, `cpuResolutionSeconds`, `threadSafe` (whether the
build is ZTS), `platform` (`PHP_OS_FAMILY`) and `capabilities`. Call it at runtime instead of assuming a
platform's behaviour.

`wallClockLimit` is `Enforced` unless the watchdog thread could not be started. Then the count hook enforces
it, but only once Lua next executes an instruction, so a host callback blocked in a slow backend can run past it.
`features()` reports that as `Degraded`.

## Forking

On Linux and macOS the watchdog is a thread, and `fork()` copies only the calling thread. LuaExt registers
`pthread_atfork` handlers so a `pcntl_fork()` child:

- gets its own watchdog, started on the first limit the child arms;
- has its sandboxes' CPU clocks re-read from the child's thread;
- keeps the CPU time already spent before the fork.

A fork taken inside a running limited call (from a registered host callback, an output callback, a module
resolver or a `FileSystem` call, including one billed by `VfsQuota`'s `billWallTime: true`) is watched in the child again as soon as the callback returns, whatever
`billHostTime` is. With `billHostTime: true`, Lua that runs before the return is watched too: a nested call on
the forking sandbox. A script's `__gc` finaliser never runs while the callback is open; it waits for the callback to
return.

If the child cannot start its watchdog thread (the system refuses a thread, or the condition variable cannot be
re-initialised), a sandbox built before the fork is still watched. It arms the count hook, as the parent does
when its thread fails. With `luaext.hook_count=0` there is no hook to arm, so its call is stopped with
`HostAbortError`, and every later call on it is stopped the same way. This path is untested, because forcing a
thread start to fail needs an interposed `pthread_create`.

Not covered:

- Host PHP outside those four crossings, such as an autoloader reached from a proxy `.new()`. See
  [SECURITY.md](../SECURITY.md).
- A fork that bypasses `pthread_atfork`, such as a raw `clone` or `vfork` syscall.
- In a ZTS build, sandboxes owned by *other* PHP threads do not survive a fork into the child. Use the child
  from the forking thread only.

A process that calls `fork()` and then `exec`s straight away (`proc_open`, `popen`) pays one lock sweep and
starts nothing. Windows has no `fork()`, so none of this applies there.

Native Windows arm64 (rather than x64 under emulation) and further calibration work (for example
`QueryThreadCycleTime`) are open items, not committed features.
