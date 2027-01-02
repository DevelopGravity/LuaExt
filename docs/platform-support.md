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

## C stack

A sandbox runs on the C stack of the thread or Fiber it is called on. **With PHP's defaults there is nothing to
do:** a Fiber has 2 MiB, the main thread of a CLI process has 8 MiB on Linux and macOS, and a script meets Lua's
own limit of 200 nested C calls first. This section matters if you lower `fiber.stack_size` or run PHP on threads
with small stacks (musl's default is 128 KiB).

Before each level of recursion the sandbox asks PHP where the present stack ends. When less than a margin is left,
the script gets the same catchable Lua error as at Lua's own limit, `C stack overflow`, and the sandbox stays usable.

| Near the end of a small stack | What happens |
|---|---|
| A script recurses (library callbacks, metamethods, nested `pcall` or coroutines, deeply nested source) | `C stack overflow`, which `pcall` catches |
| A value crosses to or from a host callback while a script runs | the same `C stack overflow` |
| The host receives a value from `eval()`, `call()` or `getGlobal()` | `ConversionError` that names the stack |
| The host hands a value to `call()` or `setGlobal()` | `RuntimeError`, `C stack overflow` |
| A value is nested deeper than `maxConversionDepth` | `ConversionError`, fatal, unless the stack runs out first |
| `new Sandbox()` on a stack too small to hold one | `ConfigurationError`, before anything is built |
| An error is raised with too little stack left to describe it | `RuntimeError` that says so, instead of the original message |
| A script's own `xpcall` handler needs more stack than is left | `error in error handling` |
| A `__gc` finaliser is due | it stays queued until the stack has unwound |
| A script's `<close>` handler is due | it may be skipped, as in stock Lua at the limit of 200 calls |

How deep recursion goes, measured with an optimised build on macOS arm64:

| Stack | `string.gsub` with a callback that recurses | nested `pcall` |
|---|---|---|
| 128 KiB | 5 levels | 14 levels |
| 256 KiB | 65 levels | 181 levels |
| 512 KiB | 184 levels | 199 levels |
| 1 MiB and more | 198 levels | 199 levels |

A Fiber of 128 KiB is the smallest that starts a sandbox there. On Linux it may be a little less, since PHP keeps
32 KiB of a stack for itself and 64 KiB of a macOS Fiber; Linux and Windows were not measured.

**Where PHP does not know the end of the stack,** only the count of 200 calls holds, and a stack too small for 200
levels ends the process. Give a thread at least 4 MiB in the cases below: the deepest script measured needs between 2
and 3 MiB with an optimised build on macOS, whatever `maxConversionDepth` is, and builds with larger frames need more.
The cases are:

- `zend.max_allowed_stack_size=-1`, which switches PHP's check off (Fibers keep a limit of their own);
- `zend.max_allowed_stack_size` set higher than the stack the thread really has;
- the main thread of a process on an Intel Mac whose stack was made smaller than 8 MiB (`ulimit -s`), because PHP
  takes it for 8 MiB there. Set `zend.max_allowed_stack_size` to the real size and the margin holds;
- a platform where PHP has no such check.

The margin is 52 KiB in an optimised build and about twice the largest chain of calls measured between two
questions. Other builds have larger frames and a larger margin: 104 KiB without optimisation and with MSVC, 156 KiB
with AddressSanitizer or an optimised ThreadSanitizer, 260 KiB with ThreadSanitizer and no optimisation. A build
with a larger margin needs a larger stack to start a sandbox.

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
