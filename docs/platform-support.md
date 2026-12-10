# Platform support

CPU-limit enforcement is portable in the sense that it never silently does nothing — but
its *precision* is platform-dependent, and `Sandbox::features()` reports the honest number
rather than a boolean. This is the direct answer to `luasandbox`'s silent no-op problem. The limit guarantees hold in a `pcntl_fork()` child as well (see Forking below).

**PHP versions.** PHP 8.5 and 8.6, NTS and ZTS, on every platform below. CI builds and tests both on each Linux and macOS leg, builds and tests both Windows DLLs, and runs the sanitizer legs against php-src built from both; `composer.json` allows only those two series.

| Platform | Arch | Install | CPU clock source | Typical resolution | `features()['cpuLimit']` |
|---|---|---|---|---|---|
| Linux | x64, arm64 | build from source | `pthread_getcpuclockid` + `clock_gettime` | ~nanoseconds | `Enforced` |
| macOS | x64, arm64 | build from source | `thread_info(THREAD_BASIC_INFO)` | ~microseconds | `Enforced` |
| Windows | x64 | prebuilt DLL | `GetThreadTimes` | **~15.6 ms** (scheduler tick) | `Degraded` |
| Windows | arm64 (WoA) | x64 DLL under emulation | `GetThreadTimes` | ~15.6 ms | `Degraded` |

The Linux and macOS rows are measured — CI asserts them on every push. **The Windows build compiles and is a required, gating CI check** (`windows-build.yml`, reused by both `ci.yml` and `release.yml`), but it runs only the language-conformance subset (`tests/10-lua/`) so far; the limit-enforcement suites have not executed there, and the ~15.6 ms figure is `GetThreadTimes`' documented granularity rather than a measurement from those tests.

That scheduler-tick resolution means short CPU limits can't be measured precisely on Windows. The rule is platform-neutral: whenever `cpuSeconds` amounts to fewer than 20 ticks of the platform's CPU clock (`cpuSeconds < 20 × cpuResolutionSeconds`), the sandbox arms a companion wall-clock deadline equal to the CPU limit itself and reports `LimitSupport::Degraded` — on Linux and macOS the threshold is microseconds or less, so in practice only Windows trips it. A spinning script always dies on every platform; only timing *precision* degrades. Call `Sandbox::features()` at runtime rather than assuming a platform's behavior — it returns `cpuLimit`, `wallClockLimit`, `cpuResolutionSeconds`, `threadSafe`, `platform`, and `capabilities`.

**Forking.** On Linux and macOS the watchdog is a thread, and `fork()` copies only the calling thread. LuaExt registers `pthread_atfork` handlers so a `pcntl_fork()` child gets its own watchdog (started lazily, on the first limit the child arms), its sandboxes' CPU clocks re-read from the child's thread, and CPU already spent before the fork stays spent. A fork taken inside a running limited call (from a registered host callback, an output callback, a module resolver or a `FileSystem` call) is watched in the child again as soon as the callback returns, whatever `billHostTime` is, and with `billHostTime: true` so is Lua that runs before the return (a nested call on the forking sandbox; a `__gc` finaliser never runs while the callback is open, it waits for the callback to return). If the child cannot start its watchdog thread (the system refuses a thread, or the condition variable cannot be re-initialised), a sandbox built before the fork is not left unwatched: it arms the count hook, as the parent does when its thread fails, or, with `luaext.hook_count=0` so there is no hook to arm, its call is stopped with `HostAbortError` and every later call on it is stopped the same way. This path is untested, because forcing a thread start to fail needs an interposed `pthread_create`. Host PHP outside those four crossings (an autoloader reached from a proxy `.new()`) is not covered; see [SECURITY.md](../SECURITY.md). A process that forks with `fork()` and `exec`s straight away (`proc_open`, `popen`) pays one lock sweep and starts nothing. Windows has no `fork()`; nothing applies there. In a ZTS build, sandboxes owned by *other* PHP threads do not survive a fork into the child; use the child from the forking thread only.

Native Windows arm64 (rather than x64-under-emulation) and further calibration work (e.g. `QueryThreadCycleTime`) are open items, not committed features.
