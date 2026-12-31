# Contributing to LuaExt

This extension runs **untrusted code**. A mistake here is not a wrong answer: it is a
script getting something it was not granted. That is why some of the rules below are
stricter than they would be elsewhere.

Most rules are enforced by a gate (see [What `make check` runs](#what-make-check-runs)).
Where one is a convention only, the text says so.

## Building

You need PHP 8.5 or 8.6 with `phpize`, a C11 compiler with `<stdatomic.h>`, and POSIX
threads. Lua 5.5.1 is vendored under `third_party/` and compiled in-tree, so no system Lua
is needed. It is patched: `tools/vendor-lua.sh --check` verifies that the tree still matches
the pinned tarball plus `third_party/lua-5.5.1/patches/*.patch`.

`tools/check-lua-suite.sh` checks that the patches leave Lua's own behaviour alone. It
downloads the release tarball and the official test suite (`lua-5.5.1-tests.tar.gz` from
lua.org), verifies both against the sha256 values pinned in
`third_party/lua-5.5.1/UPSTREAM_VERSION`, builds four standalone interpreters (`stock` from the
release tarball's own source; `patched` from the committed tree; and both again with Lua's
internal assertions; the assertion builds fail to compile unless `ltests.h` took effect,
and every build is checked for the test library `T`), and runs 29 of the 30 files that
`all.lua` runs, each on its own, on all four. The `*.lua` files of the archive are compared
with the names the script knows (the tests, and helpers such as `all.lua` and `tracegc.lua`
with the reason for each), so a file a new release adds or drops stops the check with its
name. `main.lua` is reported as not run: it tests the
stand-alone `lua.c`, which the extension does not ship, and returns at once in portable
mode. The patched interpreters have every host hook dormant (the stubs in
`bench/hook-stubs.c`), so the suite checks what the patches do to the language, not what the
host does with them. It fails when a file passes on stock and fails on patched, when stock
itself fails (the only tolerated case is `files.lua` at line 474 on a system where
`/dev/full` cannot be opened, such as macOS), or when a binary or a test file is missing or
did not run. No interpreter outlives the script, however it ends. Run it
with `make lua-suite` (`--tarball` and `--tests-tarball` take local copies, `--keep` leaves
the scratch directory); it needs a C compiler, perl and about twenty seconds, and CI runs it
in `lint.yml`. A Lua update pins the new release's `sha256` **and** the new suite's
`tests_sha256` in `UPSTREAM_VERSION`, the latter from the checksum lua.org publishes on
https://www.lua.org/tests/. The check puts `%p` and the default `package.path` back for the
run only, because the patched build removes both on purpose.

```bash
make             # phpize && ./configure, then build (a release build)
make test        # build, then run the .phpt suite
make dev         # build + test + check: run this before you push
```

The targets you will use:

| Target | Does |
|---|---|
| `make` / `make build` | Configures only when no `Makefile` exists, then builds. An already configured tree is built as it is, so a stale `Makefile` is reused. |
| `make reconfigure` | `phpize`, `./configure` and a release build. |
| `make build-debug` | The same with `--enable-luaext-debug`; see [The debug build](#the-debug-build). |
| `make test` | Build, then run the suite. `TEST_TIMEOUT=<seconds>` per test (default 10), `TESTS=<path>` to run less, `PHP_EXECUTABLE=<path>` to name the PHP binary. |
| `make test-opcache` | The suite with opcache on for the CLI. It fails if opcache did not load. |
| `make check` | Every gate CI runs; see below. `make dev` is `make test` then `make check`. |
| `make format` | `clang-format` over `src/` and `fuzz/`. |
| `make gen-stubs` | Regenerate the `*_arginfo.h` files from `stubs/*.stub.php`. `make gen-stubs-check` only checks. |
| `make docs-check` | Check that the documentation's PHP samples use API that exists. |
| `make vendor-verify` | `tools/vendor-lua.sh --check`. |
| `make lua-suite` | `tools/check-lua-suite.sh`: the official Lua test suite on stock and patched Lua. Needs the network; see above. |
| `make fuzz`, `make ci-local`, `make leak-check` | See [Fuzzing](#fuzzing), [Running CI on this machine](#running-ci-on-this-machine) and [The debug PHP](#the-debug-php-and-why-you-need-one). |
| `make clean` | Removes this project's build output; see [`make clean`](#make-clean-reaches-further-than-you-think). |

A new `.c` file goes into `config.m4` and `config.w32`, and then needs
`phpize && ./configure` again: `make` reuses the existing `Makefile`, which does not list it.
The `generated-artifacts` and `linkage` gates catch the omission.

`make` at the repository root reads **`GNUmakefile`**, which includes `Makefile.dev`. GNU
make prefers `GNUmakefile` over the `Makefile` that `phpize` generates, and that is
deliberate; see [`make clean`](#make-clean-reaches-further-than-you-think). To reach the
generated one directly: `make -f Makefile <target>`. Everything `Makefile.dev` does not name
is forwarded to it.

## Before you push

```bash
make dev
```

`make check` on its own runs every gate CI runs, and nothing else.

### What `make check` runs

| Gate | Catches |
|---|---|
| `clang-format` | Formatting drift. **Pinned to 18.1.8**: versions disagree, and a mismatched local binary produces a diff CI rejects. `.venv/bin/clang-format` is picked up automatically; get it with `python3 -m venv .venv && .venv/bin/pip install clang-format==18.1.8`. |
| `editorconfig` | Charset, line endings, final newline, trailing whitespace. Indentation is deliberately *not* checked: clang-format owns the C sources. |
| `shellcheck` | `tools/*.sh`. |
| `actionlint` | Workflow syntax. |
| `workflow-php-version` | The supported PHP versions drifting between workflows. Every matrix and `php-version-list` must be the full `LUAEXT_PHP_VERSIONS` list from `ci.yml`, every single-version pin and sanitizer php-src tag must be on it, and `composer.json`'s `php` constraint must be the one it derives. |
| `generated-artifacts` | The vendored Lua tree, the `*_arginfo.h` files, the build-file source lists (`config.m4` against `config.w32` against `src/`), the stdlib golden files and the stub package all matching what generates or defines them. |
| `stub-package` | `stubs/` not fit to publish as the stub package: for example an `autoload` key, a `version` key, or a `php` constraint that differs from the extension's. |
| `docs-api` | Documentation naming API that does not exist, including wrong named arguments, which a syntax check cannot see. |
| `playground-sync` | A config field or stats field the example playground cannot drive or display. |
| `watchdog-purity` | The watchdog reaching anything PHP or Lua owns. |
| `banned-idioms` | C that compiles cleanly and fails somewhere expensive, also in the vendored Lua where only MSVC refuses it. |
| `linkage` | An undefined `luaext_*` symbol in the built module. It reads `modules/`, so it fails until the extension is built. |
| `interpreter-benchmark` | `tools/bench-vm.sh --build-only`: the benchmark no longer links against the patched interpreter. Needs a C compiler; offline, a few seconds. |

**A skipped gate is not a passing gate.** Five gates (`clang-format`, `editorconfig`,
`shellcheck`, `actionlint`, `interpreter-benchmark`) need a binary that may not be installed. Each reports `SKIPPED`
with an install hint and **exits non-zero**. `make check ALLOW_SKIP=1` downgrades that to a
warning, so the loose behaviour is something you ask for by name.

**If you add a gate to CI, add it to `Makefile.dev`'s `check` in the same change.** The list
is a local copy of what `lint.yml` and `build-matrix.yml` run, and a `make check` missing
one lies by omission. `tools/check-lua-upstream.sh` is deliberately absent: it is a
scheduled network poll, not a pre-push gate. So is `tools/check-lua-suite.sh`, which
downloads its archives; `make lua-suite` runs it, and CI runs it in `lint.yml`.

## Pull requests

- Branch from `develop` as `feature/<name>` or `bugfix/<name>` (Git Flow), and name the
  branch after the work.
- A bug fix comes with its test; see [When you find a bug](#when-you-find-a-bug).
- A change a user can see gets an entry under `[Unreleased]` in `CHANGELOG.md`.
- Documentation that names API is checked by `make docs-check`. A new document goes into
  `DEFAULT_DOCS` in `tools/check-docs-api.php`; a file missing from that list is not
  checked, and nothing goes red to say so.
- CI runs on every pull request. `CI required checks` (in `ci.yml`) and
  `Lint required checks` (in `lint.yml`) are the single statuses that summarise it.
  `fuzz.yml` also runs on a pull request that touches `src/`, `third_party/` or `fuzz/`.

### Commits

**Conventional commits, subject line only.** No body, no bullet list, and no module or file
names in the subject.

```
fix: keep a canonical path alive through the error that unwinds past it
test: check what the patched interpreter computes, not just what it exposes
```

The reasoning belongs in a comment next to the code, where it is read at the point of need.
Formatting is `clang-format`'s job: `make format` before you commit.

## Tests

`.phpt`, run by `run-tests.php`. Where a new one goes:

| Directory | For |
|---|---|
| `00-build` | the extension loading, class registration, `features()` |
| `01-basic` | the ordinary API surface |
| `02-limits` | CPU, wall-clock, memory, output budgets — **the timing-sensitive ones** |
| `03-adversarial` | a script trying to escape something. **Append-only** |
| `04-profiler` | sampling |
| `05-coroutines` | coroutine lifecycle and scoping |
| `06-vfs` | the virtual filesystem and `FileSystem` backends |
| `07-output` | the output sink and its modes |
| `08-require` | module resolution |
| `09-conversion` | the PHP↔Lua value boundary |
| `10-lua` | **Lua language conformance**: that the patched interpreter still computes Lua's answers |
| `11-object-proxies` | PHP objects and classes exposed to Lua |
| `12-configurations` | the same scripts under PHP configurations that change how the extension is called: opcache, its JIT, preload, file cache. Each test names its own `--INI--` and asserts it took effect |

Three rules, kept by convention:

- **`03-adversarial/` is append-only.** Every security finding lands there as a permanent
  test reproducing the attack *before* its fix merges. A fix without one is not finished.
- **`10-lua/` must stay platform-neutral.** Windows runs this directory in CI, and only
  this directory. So no CPU or wall-clock assertions (Windows' thread clock is a ~15.6 ms
  scheduler tick), no host paths, no locale-dependent formatting, and no assumptions about
  table iteration order: hash order is seeded on purpose, per sandbox for strings and per process for
  tables, functions and other objects used as keys.
- **Timing assertions belong in `02-limits/` only**, and they must survive a contended
  shared runner. Assert *that* a budget ran out, never how long it took.

`make test TEST_TIMEOUT=60` raises the per-test timeout for a slow machine or a sanitized
build. The default is 10 s because `03-adversarial/` is full of scripts that loop forever on
purpose. Each test's PHP also gets a CPU ceiling of three times that
(`max_execution_time`), because `run-tests.php` kills only the shell that started a
timed-out test, not the PHP it started.

CI runs the whole suite twice on the release build, once plain and once as
`make test-opcache`, which sets `LUAEXT_EXPECT_OPCACHE=1` so
`tests/12-configurations/the-suite-knows-whether-opcache-is-on.phpt` fails if opcache did
not actually load. Run it before pushing a change that touches how the extension sees PHP
scripts.

## When you find a bug

Three steps, and the third is the one that makes this project what it is:

1. **Fix it.**
2. **Add the test that fails without the fix.** Run it against the unfixed build and
   confirm it fails: a regression test that never failed is a test of nothing.
3. **Make the mistake unwritable.** If the error is mechanically detectable, add a rule to
   `tools/check-banned-idioms.sh` and verify it fires on the reintroduced bug and stays
   quiet otherwise. If it is a *class* of error rather than one instance, that is when a
   new checker in `tools/` earns its place.

The same instinct applies to documentation: `tools/check-docs-api.php` exists because a doc
naming a method the class does not have is a bug with no compiler to catch it.

## C conventions

### The rule that has cost the most bugs

**`luaext_error_raise()` ends in `lua_error()`, which longjmps. A longjmp runs no C cleanup
at all.** So a frame holding a `zend_string`, an owned `zval`, or an `emalloc`'d buffer
across *anything that can raise* leaks it, on precisely the paths that only execute when
something has already gone wrong.

The shape is easy to write in the VFS, where a canonical path or a ranged payload is held
across backend calls. Every backend call can raise: a spent quota, a torn-down FileSystem,
a method the interface promises and the class lacks. Three ways out:

1. **`luaext_vfs_anchor_string()`** hands the string to Lua's collector, which reclaims it
   however the frame leaves. Preferred: it cannot be got wrong later.
2. **Release before the raise**, on every exit. Fragile in a function with many exits.
3. **`LUAEXT_NO_RAISE_BEGIN/END`** brackets a region that must not raise, and asserts it in
   debug builds.

`tools/check-banned-idioms.sh` refuses the shape that leaks this way: an owned `zval` placed
in a backend argument list. It also refuses `ZVAL_ARR` on a possibly shared immutable array,
`XtOffsetOf` (removed in PHP 8.6; use `offsetof`), a case-sensitive lookup in a
`function_table`, and a declared method whose body is "not implemented yet". A line may opt
out with a trailing `/* luaext-allow: <reason> */`.

### Other things worth knowing

- Use `LUAEXT_ASSERT`, never `ZEND_ASSERT`; see [the debug build](#the-debug-build).
- A function table is keyed **lowercase**. Use `zend_hash_str_find_ptr_lc()`, which also
  avoids building a lowered copy to throw away: an allocated copy that is not freed leaks on
  every VFS call.
- Anything released from a Lua `__gc` should be allocated **persistently**: `__gc` also runs
  from `lua_close()` during request shutdown.
- The watchdog (`luaext_watchdog.*`, `luaext_clock.*` and `luaext_thread.*`) may not include
  `php.h` or `lua.h`. It runs on a process-wide thread and must not be able to reach a
  `zend_object` even by accident. `tools/check-watchdog-purity.sh` enforces it
  structurally.
- C is formatted by `clang-format` (`make format`) and indented with tabs.

## Debug builds and leak checking

### The debug build

```bash
make build-debug    # ./configure --enable-luaext-debug
```

`--enable-luaext-debug` turns on `LUAEXT_ASSERT` and Lua's own API checker
(`LUA_USE_APICHECK`). **Use `LUAEXT_ASSERT`, never `ZEND_ASSERT`**: php-src defines
`ZEND_ASSERT` as `ZEND_ASSUME` whenever `ZEND_DEBUG` is off, which is a promise to the
optimiser rather than a check. A `ZEND_ASSERT` in a normal build is not verified, and a
wrong one is undefined behaviour instead of a caught bug. `LUAEXT_ASSERT` is a no-op in a
release build, not an assumption.

`--enable-luaext-sanitize[=LIST]` builds the extension with `-fsanitize=LIST` (default
`address,undefined`). It needs a PHP built with the same sanitizers; CI's `sanitize-linux`
job builds one.

### The debug PHP, and why you need one

**PHP's leak tracker exists only in a PHP built with `--enable-debug`.** A release build
reports nothing, and macOS `leaks` reports nothing either: it sees the request arena freed
wholesale at shutdown and calls it clean. Leaks in this extension are invisible without the
debug build for exactly that reason.

There is no committed script for this (the local driver is gitignored), so here is the
recipe:

```bash
# Anywhere outside the checkout is fine; .tools/ is gitignored and convenient.
DEBUG_PREFIX="$PWD/.tools/php-debug"

# 1. A minimal debug PHP, matched to the version you normally build against.
#    Either supported version works: php-8.5.13 or php-8.6.0.
git clone --depth 1 --branch php-8.6.0 https://github.com/php/php-src .tools/php-src
( cd .tools/php-src \
  && ./buildconf --force \
  && ./configure --prefix="$DEBUG_PREFIX" --disable-all --enable-cli --enable-debug --without-pear \
  && make -j8 && make install )

# 2. Point the extension at it instead of your usual PHP. Note phpize comes from
#    the debug prefix too -- the build must be configured by the same PHP that
#    will load the result.
phpize --clean
"$DEBUG_PREFIX/bin/phpize"
./configure --with-php-config="$DEBUG_PREFIX/bin/php-config" --enable-luaext --enable-luaext-debug
make -f Makefile -j8 && NO_INTERACTION=1 make -f Makefile.dev test PHP_EXECUTABLE="$DEBUG_PREFIX/bin/php"
```

A leaking test then prints, into its own `.diff`:

```
zend_string.h(167) : Freeing 0x... (32 bytes), script=...
=== Total 3 memory leaks detected ===
```

`make -f Makefile.dev test` keeps the per-test timeout and the CPU ceiling that `make test` sets;
`PHP_EXECUTABLE=` points it at the debug PHP, and it builds nothing new because the tree is
already configured. `--disable-all --enable-cli` is the same recipe `ci.yml`'s sanitizer legs use. On macOS,
`buildconf` needs bison 3.0+; Homebrew's is keg-only, so prepend
`/opt/homebrew/opt/bison/bin` and `/opt/homebrew/opt/re2c/bin` to `PATH`.

**Switch back afterwards.** `phpize`/`configure` write one Makefile for one interpreter, so a
tree left configured against the debug PHP stays that way and every later `make test` runs
the slow build.

If you keep a driver script at `.tools/test-debug-php.sh`, `make leak-check` runs it.

Disk: a checkout plus a release build is ~80 MB. A local debug PHP under `.tools/` adds
roughly 350 MB more.

### Fuzzing

```bash
make fuzz                    # every fuzz/fuzz_*.c, FUZZ_SECONDS each (default 30)
make fuzz FUZZ_SECONDS=240
```

Only **pure** modules are fuzzable (no `php.h`, no `lua.h`, no request), which today means
the path canonicaliser. Targets are built with `-fsanitize=fuzzer,address,undefined`, so a
miscalculation stops the run instead of returning a wrong answer quietly.

**On macOS this needs Homebrew's LLVM.** Apple's clang ships no libFuzzer runtime, and
`fuzz/Makefile` stops with a message about it instead of failing at the link:

```bash
brew install llvm
make fuzz CC=/opt/homebrew/opt/llvm/bin/clang
```

Corpora land under `fuzz/corpus/` and crashing inputs under `fuzz/crashes/`, both gitignored.
`make fuzz` and `fuzz.yml` pass `-artifact_prefix=fuzz/crashes/`, so libFuzzer writes a
crashing input as `crash-<hash>` (and `leak-*`, `timeout-*`, `oom-*`) there, whatever the
directory it ran from. `fuzz.yml` runs each target for 300 seconds on a pull request that
touches `src/`, `third_party/` or `fuzz/`, and uploads `fuzz/crashes/` as an artifact when
it fails. A crash goes to `03-adversarial/` as a
regression test before its fix, like any other finding.

### `make clean` reaches further than you think

The **generated** `Makefile`'s `clean` target is copied verbatim out of php-src's
`Makefile.global` and runs, from the repository root:

```sh
find . -name \*.lo -o -name \*.o -o -name \*.dep | xargs rm -f
find . -name .libs -a -type d | xargs rm -rf
```

`find .` does not read `.gitignore`. It walks into `.tools/`, `.venv/`, a worktree: anything
parked in the tree, including a full php-src build, has its object files removed.

`Makefile.global` belongs to your PHP installation, offers no `clean-local` hook, and any
edit to the generated `Makefile` dies at the next `./configure`. So the fix is the
`GNUmakefile` in a checkout (the source archive leaves it out), which shadows the target
with a **scoped** `clean` that prunes `.git`, `.tools`, `.venv` and `.idea`.

- `make clean` is safe. It cleans this project's build output (objects, libraries,
  `modules/`, the leftovers `run-tests.php` writes beside tests that did not pass) and
  nothing else. It needs `/bin/bash`: without it `GNUmakefile` forwards `clean` to the
  generated, unscoped target, and the developer targets (`build`, `check`, `dev` and the rest
  of `Makefile.dev`) stop with a message.
- `make -f Makefile clean` is the generated target, unscoped. It is kept reachable on
  purpose.

## Running CI on this machine

```bash
make ci-local                                   # everything below
make ci-local JOB=build ARCH=arm64 PHP=8.6      # one slice
```

`make ci-local` runs the repository's **real workflow files** (`lint.yml`, `ci.yml`,
`build-matrix.yml`, `pie-install.yml`) through [`act`](https://nektosact.com) in Docker, so
there is no second copy of CI to keep in step. `tools/ci-local.sh` only chooses jobs,
supplies the image and judges the result. It needs `brew install act jq` and a running
Docker Desktop; the script never starts or stops Docker. The first run builds two small
images (one per architecture) and `act` downloads the actions the workflows use.

`ARCH` (`arm64`, `x64`), `PHP` (`8.5`, `8.6`) and `JOB` (`lint`, `build`, `pie`,
`sanitizers`, `valgrind`, `source-archive`) combine and are read from the command line only.
An unknown value is an error rather than an empty run, and so is a job asked for on an
architecture it does not run on.

| `JOB` | Runs | Notes |
|---|---|---|
| `lint` | all of `lint.yml` | x64 only |
| `build` | the Linux `build` legs, release and debug passes | |
| `pie` | `pie-install` on Linux | installs a commit **from GitHub**, see below |
| `sanitizers` | `sanitize-linux`: ASan+UBSan and TSan on arm64; ASan+UBSan and ASan without ZendMM on x64 | the slow one: it builds php-src from source |
| `valgrind` | the `best-effort` valgrind leg | arm64 only, because valgrind itself crashes on Fiber stacks on x86-64; best-effort in CI too |
| `source-archive` | the `source-archive` job: builds the `git archive` output in Alpine, without bash | x64 only. It runs no tests (the archive has none), so it passes on the job's result. It builds the archive of the last commit, not of the working tree: it prints the commit and warns about uncommitted changes |

**What is not covered, and every run says so:** macOS, Windows, the x64 TSan leg (it aborts
in `personality(ADDR_NO_RANDOMIZE)` under Docker Desktop's x86 emulation), the
`ci-required` gate job, and the merge-queue and fork-PR conditions. A local pass is not a
full CI pass.

**A green run has to mean something.** CI has had jobs that were green while running no
tests, so `ci-local` fails when:

- `act` ran no job for a selection, or a job its dry run promised never ran;
- a job that runs the suite did not run its `make test` step;
- any `make test` step reported zero passing tests;
- a step or a job failed for any other reason.

For the jobs that run the suite it prints the counts per step (`release 385 passed, 3 failed,
2 skipped`). The exit status is non-zero on any failure, and each failed job's full log path
is printed. Logs of the last eight runs are kept in `.ci-local/` (gitignored).

**What it changes.** `act -j X` also runs everything X `needs:`, so `-j sanitize-linux`
would build the whole matrix first. The script gives `act` a temporary copy of `ci.yml`
with the job-level `needs:` lines removed (it fails if one is left). Three more edits go in
the copy: a label on each job container, a cache key for the sanitized php-src build that is
scoped to this checkout's path, and `secrets: inherit` where `pie-install.yml` is called
(`act`, unlike GitHub, does not pass secrets on otherwise). The committed workflows are never
edited, and the copy lives outside the repository and is deleted on exit.

**Cleanup.** Every job container carries a label naming the run. On exit, failure, Ctrl-C or
SIGTERM the script removes the containers with that label and the volumes `act` named after
them, checks they are gone and says so. A second Ctrl-C does not interrupt it. It removes
only containers carrying its own label, and volumes named after them that did not exist
before the run. `act` names a job's container after the workflow and job alone and replaces
an existing one of that name when it starts, so the script takes a lock and **refuses to
start** while another `ci-local` run is in progress, or while a container that is not its
own (a manual `act` run of one of these jobs, say) has a name one of the selected jobs would
take. Only if the Docker daemon is unreachable can it not clean up. `act` also keeps a cache
of action checkouts and of the sanitized php-src builds under `~/.cache/act` and
`~/.cache/actcache`; that is deliberate (the first sanitizer run is long and later ones are
not). Delete the directories to start over.

**How the runner differs from GitHub's.** The image is `catthehacker/ubuntu:act-24.04` plus
four things GitHub's image has and act's lacks (`tools/ci-local.Dockerfile`): clang's
sanitizer runtime, `shellcheck`, the GitHub CLI, and `PIP_BREAK_SYSTEM_PACKAGES=1` so the
pinned `clang-format` can be installed. GitHub's `ubuntu-latest` is Ubuntu 26.04
(GCC 15); this is 24.04 (GCC 13), because setup-php's PHP build cannot
be unpacked in a 26.04 x64 container under Docker Desktop's x86 emulation. arm64 jobs run
natively on Apple Silicon; x64 jobs run emulated, so they are slower and a timing-sensitive
test can behave differently. The images stay after a run
(`docker rmi luaext-ci-local:arm64-24.04 luaext-ci-local:x64-24.04` removes them).

**`JOB=pie` tests a commit GitHub has.** PIE installs `dev-<branch>#<commit>` from GitHub,
so it only runs when `HEAD` is on an `origin` branch (as far as your remote-tracking refs
know). Otherwise it is reported as not run, and that fails the run unless `ALLOW_SKIP=1`.
`PIE_REF=<branch>` installs that branch's tip instead, and says so; that checks the job and
PIE, not your change. It also needs a GitHub token in `CI_LOCAL_PIE_TOKEN`, because the job
verifies PIE's attestation with `gh`; without one it is reported as not run. Use a
fine-grained token limited to public repositories, read-only, with no extra permissions: the
job runs the code of the commit it installs with the token in reach, so a login token from
`gh auth token` would give that code everything your account can do.

**Tokens.** `act` quietly falls back to `gh auth token`, your own login, when a job defines
no `GITHUB_TOKEN` secret. So every `act` call here gets an explicitly empty one, and only the
PIE job's run gets a token: the one in `CI_LOCAL_PIE_TOKEN`, through a private file the
script deletes as soon as that job ends. The script never reads your `gh` login, and it
ignores an exported `GITHUB_TOKEN`. An empty token also means `actions/checkout` cannot
fetch another repository, which is why the sanitizer legs `git clone` php-src directly: it
is public and needs none. No job gets the Docker socket either, which `act` would otherwise
mount into each one.

**Artifacts.** There is no artifact store locally, so the workflows' `upload-artifact` steps
cannot succeed. When one of them is the only step that failed in a job whose result is
"failure", it is reported as a warning and the job is judged on its other steps. Any other
failed step, or any other job result, still fails the job. The failed tests' `.diff` files
would have been uploaded, so after a failure the script reads them out of the failed job's
container (`act` leaves it behind) into `.ci-local/<run>/failed-test-diffs-*.txt`. A build
job runs a release pass and then a debug pass that deletes the release pass's files, so only
the debug pass's diffs survive; the release failure is named in the job log but has no diff.

`CI_LOCAL_CONCURRENCY` (default 2) sets how many jobs `act` runs at once. Each runs
`make -j<cores>` in a Docker VM with limited memory, and more at once starves the timing
tests of CPU for reasons GitHub's runners never have. `CI_LOCAL_TEST_WORKERS` (default 4,
the cores of GitHub's Linux runners) sets how many test workers each job starts.

## Cutting a release

Maintainers only. The checkbox walk-through, including the Git Flow release-branch routine
and the commands, is [`RELEASE.md`](RELEASE.md); this section is the reasoning.

- **Pushing the tag is the trigger**; there is nothing to click first. Tags are plain
  semver with no `v` prefix, and the tag, `PHP_LUAEXT_VERSION` in `src/php_luaext.h` and
  what Packagist publishes must be the same string. `CHANGELOG.md` and the numbers in
  `docs/performance.md` are updated first. Neither benchmark (`tools/bench-vm.sh`,
  `tools/bench-matrix.php`) is timed in CI (the first is only built there), so a release is when they re-earn their figures.
- `release.yml` rechecks that the tag and the header agree, builds the Windows DLLs at the
  tag, installs from source on Linux and macOS, loads the built DLL on Windows, and only
  then creates a **draft** release carrying those assets. A failed build leaves no release
  behind at all.
- **Publishing the draft is by hand.** Publishing is what runs `post-publish-verify`, the
  literal `pie install developgravity/lua-ext:<tag>` on all three platforms, and it only
  fires for a human publish, because GitHub raises no workflow events for anything
  `GITHUB_TOKEN` does.
- **The IDE stub package goes last, by hand.** `stubs/` is also the root of
  `developgravity/lua-ext-stubs`, published by a `git subtree split` pushed through the
  `stubs` remote. Doing it after publishing means the stub package never describes a
  version that does not install. It is not automated because that would mean giving the
  release workflow write access to a second repository, and one `git push` a release is a
  poor trade for that. The split is deterministic (the same history always yields the same
  commits), so it fast-forwards every time and never needs `--force`. The stub repository is
  therefore generated: a commit made directly over there breaks the fast-forward
  permanently. Change `stubs/` here instead.

Pre-releases follow the same path with an `-alpha`, `-beta` or `-rc` suffix (numbered, as in
`-rc.4`) and the pre-release checkbox. `tools/check-release-tag.sh` decides what is
acceptable, and it runs from a checkout as well as in CI: once the header carries the
version, `tools/check-release-tag.sh 1.3.0` tells you whether that tag would be publishable.
It enforces semver 2.0.0 exactly, then separately refuses the semver that Composer cannot
resolve: `1.0.0-final` and `1.0.0-0.3.7` are valid semver that Packagist ignores outright,
build metadata is silently dropped, and `-p`/`-pl`/`-patch` come out *stable* rather than as
a pre-release. It also refuses `-dev`, and a tag that Composer would read as the same
version as an existing one (`1.0.0-rc.1` and `1.0.0-rc1`).

The tag is live as soon as it is pushed, so Composer can resolve the version for the few
minutes before the assets are attached. Linux and macOS build from source and are
unaffected; a Windows `pie install` inside that window fails and works on retry. If a run
dies on an infrastructure flake, re-dispatch it against the tag itself
(`gh workflow run release.yml --ref <tag>`) rather than moving or reusing the tag.
