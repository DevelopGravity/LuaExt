# Contributing to LuaExt

This extension runs **untrusted code**. That single fact is behind most of the rules
below, and it is why some of them are stricter than they would be elsewhere: a mistake
here is not a wrong answer, it is a script getting something it was not granted.

Everything here is enforced by something. Where it isn't, it says so.

## Building

```bash
make            # phpize && ./configure && make — a release build
make test       # the above, then the .phpt suite (its summary prints the live count)
make test-opcache # the same suite with opcache enabled; fails if opcache did not load
make dev        # build + test + check — run this before you push
```

`make` at the repo root reads **`GNUmakefile`**, which includes `Makefile.dev`. GNU make
prefers `GNUmakefile` over the `Makefile` that `phpize` generates, and that is deliberate —
see [§ `make clean` reaches further than you think](#make-clean-reaches-further-than-you-think).
To reach the generated one directly: `make -f Makefile <target>`.

No system Lua is required, ever. Lua 5.5.1 is vendored under `third_party/` and compiled
in-tree, patched (`tools/vendor-lua.sh --check` verifies the tree still matches the pinned
tarball plus `patches/*.patch`).

### The debug build

```bash
make build-debug    # ./configure --enable-luaext-debug
```

`--enable-luaext-debug` turns on `LUAEXT_ASSERT` and Lua's own API checker. **Use
`LUAEXT_ASSERT`, never `ZEND_ASSERT`**: php-src defines `ZEND_ASSERT` as `ZEND_ASSUME`
whenever `ZEND_DEBUG` is off, which is a promise to the optimiser rather than a check —
so a `ZEND_ASSERT` in a normal build is not verified, and a wrong one is undefined
behaviour instead of a caught bug.

### The debug PHP, and why you need one

**PHP's leak tracker exists only in a PHP built with `--enable-debug`.** A release build
reports nothing, and macOS `leaks` reports nothing either — it sees the request arena
freed wholesale at shutdown and calls it clean. Leaks in this extension are invisible
without the debug build for exactly that reason.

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
make -f Makefile -j8 && NO_INTERACTION=1 make -f Makefile test
```

A leaking test then prints, into its own `.diff`:

```
zend_string.h(167) : Freeing 0x... (32 bytes), script=...
=== Total 3 memory leaks detected ===
```

`--disable-all --enable-cli` is the same recipe `ci.yml`'s sanitizer legs use. On macOS,
`buildconf` needs bison 3.0+; Homebrew's is keg-only, so prepend
`/opt/homebrew/opt/bison/bin` and `/opt/homebrew/opt/re2c/bin` to `PATH`.

**Switch back afterwards.** `phpize`/`configure` write one Makefile for one interpreter,
so a tree left configured against the debug PHP stays that way and every later `make test`
runs the slow build.

If you keep a driver script at `.tools/test-debug-php.sh`, `make leak-check` will use it.

### `make clean` reaches further than you think

The **generated** `Makefile`'s `clean` target is copied verbatim out of php-src's
`Makefile.global` and runs, from the repository root:

```sh
find . -name \*.lo -o -name \*.o -o -name \*.dep | xargs rm -f
find . -name .libs -a -type d | xargs rm -rf
```

`find .` does not read `.gitignore`. It walks into `.tools/`, `.venv/`, a worktree —
anything parked in the tree, including a full php-src build, has its object files removed.

`Makefile.global` belongs to your PHP installation, offers no `clean-local` hook, and any
edit to the generated `Makefile` dies at the next `./configure` — so the fix is the
`GNUmakefile` in a checkout (the source archive leaves it out), which shadows the target with a **scoped** `clean` that prunes
`.git`, `.tools`, `.venv` and `.idea`.

- `make clean` — safe. Cleans this project's build output only. Needs `/bin/bash`: without it `GNUmakefile` forwards `clean` to the generated, unscoped target, and the developer targets (`build`, `check`, `dev` and the rest of `Makefile.dev`) stop with a message.
- `make -f Makefile clean` — the generated target, unscoped. Kept reachable on purpose.

Disk: a checkout plus a release build is ~80 MB. A local debug PHP under `.tools/` adds
roughly 350 MB more.

## Before you push

```bash
make dev
```

`make check` on its own runs every gate CI runs, and nothing else:

| Gate | Catches |
|---|---|
| `clang-format` | formatting drift. **Pinned to 18.1.8** — versions disagree, and a mismatched local binary produces a diff CI rejects. `.venv/bin/clang-format` is picked up automatically. |
| `editorconfig` | charset, line endings, final newline, trailing whitespace. Indentation is deliberately *not* checked — clang-format owns the C sources. |
| `shellcheck` | `tools/*.sh` |
| `actionlint` | workflow syntax |
| `workflow-php-version` | the supported PHP versions drifting between workflows: every matrix and `php-version-list` must be the full `LUAEXT_PHP_VERSIONS` list from `ci.yml`, every single-version pin and sanitizer php-src tag must be on it, and `composer.json`'s `php` constraint must be the one it derives |
| `generated-artifacts` | the vendored Lua tree, `*_arginfo.h`, the build-file source lists, and the stdlib golden files all matching what generates them |
| `docs-api` | documentation naming API that does not exist — including wrong named arguments, which a syntax check cannot see |
| `playground-sync` | a config field or stats field the example playground cannot drive or display |
| `watchdog-purity` | the watchdog reaching anything PHP or Lua owns |
| `banned-idioms` | C that compiles cleanly and fails somewhere expensive |
| `linkage` | the built module's symbol surface |

**A skipped gate is not a passing gate.** Four need a binary that may not be installed;
each reports `SKIPPED` with an install hint and **exits non-zero**. `make check
ALLOW_SKIP=1` downgrades that to a warning — which makes the loose behaviour something you
ask for by name.

**If you add a gate to CI, add it to `Makefile.dev`'s `check` in the same change.** The
list is a local copy of what `lint.yml` and `build-matrix.yml` run, and a `make check`
missing one lies by omission. `tools/check-lua-upstream.sh` is deliberately absent: it is a
scheduled network poll, not a pre-push gate.

## Running CI on this machine

```bash
make ci-local                                   # everything below
make ci-local JOB=build ARCH=arm64 PHP=8.6      # one slice
```

`make ci-local` runs the repository's **real workflow files** (`lint.yml`, `ci.yml`,
`build-matrix.yml`, `pie-install.yml`) through [`act`](https://nektosact.com) in Docker, so
there is no second copy of CI to keep in step. `tools/ci-local.sh` only chooses jobs,
supplies the image and judges the result. Needs `brew install act jq` and a running Docker
Desktop; the script never starts or stops Docker. The first run builds two small images
(see below) and `act` downloads the actions the workflows use.

`ARCH` (`arm64`, `x64`), `PHP` (`8.5`, `8.6`) and `JOB` (`lint`, `build`, `pie`,
`sanitizers`, `valgrind`, `source-archive`) combine, are read from the command line only, and an unknown
value is an error rather than an empty run.

| `JOB` | Runs | Notes |
|---|---|---|
| `lint` | all of `lint.yml` | x64 only (the tools it downloads are x64 binaries) |
| `build` | the Linux `build` legs, release and debug passes | |
| `pie` | `pie-install` on Linux | installs a commit **from GitHub**, see below |
| `sanitizers` | `sanitize-linux`: ASan+UBSan and TSan on arm64; ASan+UBSan and ASan without ZendMM on x64 | the slow one: it builds php-src from source |
| `valgrind` | the `best-effort` valgrind leg | x64 only; best-effort in CI too |
| `source-archive` | the `source-archive` job: builds the `git archive` output in Alpine, without bash | x64 only; it runs no tests (the archive has none), so it passes on the job's result. It builds the archive of the last commit, not of the working tree: it prints the commit and warns about uncommitted changes |

**What is not covered, and every run says so:** macOS, Windows, the x64 TSan leg (it aborts in
`personality(ADDR_NO_RANDOMIZE)` under Docker Desktop's x86 emulation), the `ci-required`
gate job, and the merge-queue and fork-PR conditions. A local pass is not a full CI pass.

**A green run has to mean something.** CI has had jobs that were green while running no
tests, so `ci-local` fails when: act ran no job for a selection, or a job act's dry run
promised never ran; a job that runs the suite did not run its `make test` step; or any
`make test` step reported zero passing tests. For those jobs it prints the pass count per
step (`release 385/388`). Exit status is non-zero on any failure, and each failed job's
full log path is printed. Logs of the last eight runs are kept in `.ci-local/` (gitignored).

How it avoids running more than you asked for: `act -j X` also runs everything X `needs:`,
so `-j sanitize-linux` would build the whole matrix first. The script instead gives act a
temporary copy of `ci.yml` with the job-level `needs:` lines removed, made by a line filter
that fails if any job-level `needs:` is left (a block-list one would be). The only other
change is the `secrets: inherit` described below. The committed workflows are never edited,
and the copy lives outside the repository and is deleted on exit.

**Cleanup.** Every job container carries a label naming the run; on exit, failure, Ctrl-C or
SIGTERM the script removes the containers with that label and the volumes `act` named after
them, then checks they are gone and says so. A second Ctrl-C does not interrupt it. It only
removes containers carrying its own label, and volumes named after them that did not exist
before the run. `act` names a job's container after the workflow and job alone and
replaces an existing one of that name when it starts, so the script takes a lock and
**refuses to start** while another `ci-local` run is in progress or while a container that is
not its own, such as a manual `act` run of one of these jobs, has a name one of the selected
jobs would take. Only if the Docker daemon is itself unreachable can it not clean up. `act` also keeps a cache of action checkouts and of the
sanitized php-src builds under `~/.cache/act` and `~/.cache/actcache`; that is deliberate
(the first sanitizer run is long and later ones are not), delete the directories to start over.

**How the runner differs from GitHub's.** The image is `catthehacker/ubuntu:act-24.04` plus
four things GitHub's image has and act's lacks (`tools/ci-local.Dockerfile`): clang's
sanitizer runtime, `shellcheck`, the GitHub CLI, and `PIP_BREAK_SYSTEM_PACKAGES=1` so the pinned
`clang-format` can be installed. GitHub's `ubuntu-latest` is Ubuntu 26.04 (GCC 15, valgrind
3.26); this is 24.04 (GCC 13, valgrind 3.22), because setup-php's PHP build cannot be
unpacked in a 26.04 x64 container under Docker Desktop's x86 emulation. arm64 jobs run
natively on Apple Silicon; x64 jobs run emulated, so they are slower and a
timing-sensitive test can behave differently. The images stay after a run
(`docker rmi luaext-ci-local:arm64-24.04 luaext-ci-local:x64-24.04` removes them).

**`JOB=pie` tests a commit GitHub has.** PIE installs `dev-<branch>#<commit>` from GitHub,
so it only runs when `HEAD` is on an `origin` branch (as far as your remote-tracking refs
know). Otherwise it is reported as not run, and that fails the run unless `ALLOW_SKIP=1`.
`PIE_REF=<branch>` installs that branch's tip instead, and says so; that checks the job
and PIE, not your change. It also needs a GitHub token in `CI_LOCAL_PIE_TOKEN`, because the
job verifies PIE's attestation with `gh`; without one it is reported as not run. Use a
fine-grained token limited to public repositories, read-only, with no extra permissions:
the job runs the code of the commit it installs with the token in reach, so a login token
from `gh auth token` would give that code everything your account can do.

**Tokens.** `act` quietly falls back to `gh auth token`, your own login, when a job defines
no `GITHUB_TOKEN` secret. So every `act` call here gets an explicitly empty one, and only the
PIE job's run gets a token: the one in `CI_LOCAL_PIE_TOKEN`, through a private file the
script deletes as soon as that job ends. It never reads your `gh` login, and it ignores an
exported `GITHUB_TOKEN`. The PIE job only receives the token because
the filtered copy of `ci.yml` adds `secrets: inherit` where `pie-install.yml` is called (`act`,
unlike GitHub, does not pass it on otherwise). An empty token also means `actions/checkout`
cannot fetch another repository, which is why the sanitizer legs `git clone` php-src
directly: it is public, and needs none. No job gets the Docker socket either, which `act`
would otherwise mount into each one.

**Artifacts.** There is no artifact store locally, so the workflows' `upload-artifact`
steps cannot succeed. When one of them is the only step that failed in a job whose result is
"failure", it is reported as a warning and the job is judged on its other steps. Any other
failed step, or any other job result, still fails the job. The failed tests' `.diff` files
would have been uploaded, so after a failure the script reads them out of the failed job's
container (act leaves it behind) into `.ci-local/<run>/failed-test-diffs-*.txt`. A build job
runs a release pass and then a debug pass that deletes the release pass's files, so only the
debug pass's diffs survive; the release failure is named in the job log but has no diff.

`CI_LOCAL_CONCURRENCY` (default 2) sets how many jobs `act` runs at once. Each runs
`make -j<cores>` in a Docker VM with limited memory, and more at once starves the timing
tests of CPU for reasons GitHub's runners never have. `CI_LOCAL_TEST_WORKERS` (default 4,
the cores of GitHub's Linux runners) sets how many test workers each job starts.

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
| `10-lua` | **Lua language conformance** — that the patched interpreter still computes Lua's answers |
| `11-object-proxies` | PHP objects and classes exposed to Lua |
| `12-configurations` | the same scripts under PHP configurations that change how the extension is called: opcache, its JIT, preload, file cache. Each test names its own `--INI--` and asserts it took effect |

Three rules that are not obvious:

- **`03-adversarial/` is append-only.** Every security finding lands there as a permanent
  test reproducing the attack *before* its fix merges. A fix without one is not finished.
- **`10-lua/` must stay platform-neutral.** Windows runs this directory in CI, so no CPU
  or wall-clock assertions (Windows' thread clock is a ~15.6 ms scheduler tick), no host
  paths, no locale-dependent formatting, and no assumptions about table iteration order —
  hash order is seeded per sandbox from a CSPRNG on purpose.
- **Timing assertions belong in `02-limits/` only**, and they must survive a contended
  shared runner. Assert *that* a budget ran out, never how long it took.

`make test TEST_TIMEOUT=60` raises the per-test timeout for a slow machine or a sanitized
build. The default is 10s because `03-adversarial/` is full of scripts that loop forever
on purpose.

CI runs the whole suite twice on the release build, once plain and once as
`make test-opcache`, which enables opcache for the CLI and sets `LUAEXT_EXPECT_OPCACHE=1` so
`tests/12-configurations/the-suite-knows-whether-opcache-is-on.phpt` fails if opcache did not
actually load. Run it before pushing a change that touches how the extension sees PHP scripts.

### Fuzzing

```bash
make fuzz                    # every fuzz/fuzz_*.c, FUZZ_SECONDS each (default 30)
make fuzz FUZZ_SECONDS=240
```

Only **pure** modules are fuzzable — no `php.h`, no `lua.h`, no request — which today
means the path canonicaliser. Targets are built with `-fsanitize=fuzzer,address,undefined`,
so a miscalculation stops the run instead of returning a wrong answer quietly.

**On macOS this needs Homebrew's LLVM.** Apple's clang answers to `clang` and ships no
libFuzzer runtime, so the build refuses it by name rather than failing at the link:

```bash
brew install llvm
make fuzz CC=/opt/homebrew/opt/llvm/bin/clang
```

Corpora and crashes land under `fuzz/corpus/` and `fuzz/crashes/`, both gitignored.
`fuzz.yml` runs a short pass on any PR touching `src/`, `third_party/` or `fuzz/`, and
uploads whatever crashed as an artifact. A crash goes to `03-adversarial/` as a regression
test before its fix, like any other finding.

## C conventions

### The rule that has cost the most bugs

**`luaext_error_raise()` ends in `lua_error()`, which longjmps. A longjmp runs no C
cleanup at all.** So a frame holding a `zend_string`, an owned `zval`, or an `emalloc`'d
buffer across *anything that can raise* leaks it — on precisely the paths that only
execute when something has already gone wrong.

The shape is easy to write in the VFS, where a canonical path or a ranged payload is held
across backend calls: `io.open`, `os.remove`, `os.rename` and `file:write()` all hold one,
and each uses one of the three ways out below.

Every backend call can raise — a spent quota, a torn-down FileSystem, a method the
interface promises and the class lacks. Three ways out:

1. **`luaext_vfs_anchor_string()`** — hands the string to Lua's collector, which reclaims
   it however the frame leaves. Preferred: it cannot be got wrong later.
2. **Release before the raise**, on every exit. Fragile in a function with many exits.
3. **`LUAEXT_NO_RAISE_BEGIN/END`** — brackets a region that must not raise, and asserts it
   in debug builds.

`tools/check-banned-idioms.sh` refuses the shape that leaks this way: an owned `zval` placed
in a backend argument list.

### Other things worth knowing

- `LUAEXT_ASSERT`, never `ZEND_ASSERT` — see [the debug build](#the-debug-build).
- A function table is keyed **lowercase**. Use `zend_hash_str_find_ptr_lc()`, which also
  avoids building a lowered copy to throw away: an allocated copy that is not freed leaks
  on every VFS call.
- Anything released from a Lua `__gc` should be allocated **persistently**: `__gc` also
  runs from `lua_close()` during request shutdown.
- The watchdog (`luaext_watchdog.c`) may not include `php.h` or `lua.h`. It runs on a
  process-wide thread and must not be able to reach a `zend_object` even by accident.
  `tools/check-watchdog-purity.sh` enforces it structurally.

Formatting is `clang-format`'s job — `make format` before you commit.

## Commits

**Conventional commits, subject line only.** No body, no bullet list, and no module or
file names in the subject.

```
fix: keep a canonical path alive through the error that unwinds past it
test: check what the patched interpreter computes, not just what it exposes
```

The reasoning belongs in a comment next to the code, where it is read at the point of
need, rather than in a message nobody scrolls back to.

## When you find a bug

Three steps, and the third is the one that makes this project what it is:

1. **Fix it.**
2. **Add the test that fails without the fix.** Run it against the unfixed build and
   confirm it fails — a regression test that never failed is a test of nothing.
3. **Make the mistake unwritable.** If the error is mechanically detectable, add a rule to
   `tools/check-banned-idioms.sh` and verify it fires on the reintroduced bug and stays
   quiet otherwise. If it is a *class* of error rather than one instance, that is when a
   new checker in `tools/` earns its place.

The same instinct applies to documentation: `tools/check-docs-api.php` exists because a
doc naming a method the class does not have is a bug with no compiler to catch it.

## Cutting a release

Maintainers only. Pushing the tag is the trigger; there is nothing to click first. This
section is the reasoning; the checkbox walk-through, including the git-flow
release-branch routine, is `RELEASE.md` at the repository root.

1. Bump `PHP_LUAEXT_VERSION` in `src/php_luaext.h`, update `CHANGELOG.md`, regenerate
   the numbers in `docs/performance.md` (`tools/bench-vm.sh` and `tools/bench-matrix.php`
   — neither runs in CI, so a release is when they re-earn their figures), and merge that
   to `main`.
2. Tag the merged commit with the plain-semver version — no `v` prefix — and push it:

   ```
   git tag 1.2.0 && git push origin 1.2.0
   ```

3. `release.yml` does the rest. It rechecks that the tag and the header agree, builds the
   Windows DLLs at the tag, installs from source on Linux and macOS, loads the built DLL
   on Windows, and only then creates a **draft** release carrying those assets. A failed
   build leaves no release behind at all.
4. Review the draft's notes and assets, then publish it by hand. Publishing is what runs
   `post-publish-verify` — the literal `pie install developgravity/lua-ext:<tag>` on all
   three platforms — and it only fires for a human publish, because GitHub raises no
   workflow events for anything `GITHUB_TOKEN` does.
5. Push the IDE stub package. `stubs/` is also the root of
   `developgravity/lua-ext-stubs`, so a subtree split publishes it through the `stubs`
   remote — a fresh clone recreates that with
   `git remote add stubs git@github.com:DevelopGravity/LuaExt-Stubs.git`:

   ```
   git subtree split --prefix=stubs -b stubs-split
   git push stubs stubs-split:main
   git push stubs "$(git rev-parse stubs-split):refs/tags/1.2.0"
   git branch -D stubs-split
   ```

   The tag is pushed by SHA because the name already exists here, on the extension commit.
   Do this after publishing, so the stub package never describes a version that does not
   install.

Step 5 is by hand on purpose. Automating it would mean giving the release workflow write
access to a second repository, and one `git push` a release is a poor trade for that.

The split is deterministic — the same history always yields the same commits — so it
fast-forwards every time and never needs `--force`. That also means the stub repository is
generated: a commit made directly over there breaks the fast-forward permanently. Change
`stubs/` here instead.

Pre-releases follow the same path with an `-alpha.N`, `-beta.N` or `-rc.N` suffix and the
pre-release checkbox. `tools/check-release-tag.sh` decides what is acceptable, and it runs
from a checkout as well as in CI — `tools/check-release-tag.sh 1.3.0` before you tag will
tell you whether that tag would be publishable. It enforces semver 2.0.0 exactly, then
separately refuses the semver that Composer cannot resolve: `1.0.0-final` and `1.0.0-0.3.7`
are valid semver that Packagist ignores outright, build metadata is silently dropped, and
`-p`/`-pl`/`-patch` come out *stable* rather than as a pre-release.

The tag is live from step 2, so Composer can resolve the version for the few minutes
before the assets are attached. Linux and macOS build from source and are unaffected; a
Windows `pie install` inside that window fails and works on retry. If a run dies on an
infrastructure flake, re-dispatch it against the tag itself — `gh workflow run
release.yml --ref 1.2.0` — rather than moving or reusing the tag.
