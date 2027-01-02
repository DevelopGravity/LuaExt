# Release checklist

The steps a maintainer walks through to cut a release. The reasons behind them — why the
tag is the trigger, why the GitHub release starts as a draft, why the stub package goes
last — are in `CONTRIBUTING.md` under *Cutting a release*.

Versions are plain semver with no `v` prefix: `1.2.0`, or `1.2.0-rc.4` for a pre-release.
Only `-alpha`, `-beta` and `-rc` suffixes pass `tools/check-release-tag.sh`. Below,
`<version>` is the new version and `<previous>` is the latest tag (`git tag` lists them).

The tag, `PHP_LUAEXT_VERSION` and what Packagist publishes must be the same string.
`release.yml` refuses a tag that disagrees with the header.

**A pushed tag is final.** Never move, delete or reuse one: Packagist and PIE have seen
it, and a second tag that Composer reads as the same version makes both unusable. A
release that fails after the tag is pushed is fixed by the next version.

Run every command in the main checkout, not in a linked worktree. Git does not let two
worktrees hold the same branch, and the steps check out `develop` and `main`.

## Where the version appears

All of these change in step 3. The `git grep` in that step finds them, including any that
this table does not list yet.

| Place | What to change |
|---|---|
| `src/php_luaext.h` | `#define PHP_LUAEXT_VERSION "<previous>"` becomes `"<version>"`. |
| `README.md`, *Install* | `pie install developgravity/lua-ext:<previous>` becomes `:<version>`. |
| `README.md`, the stub package line | `composer require --dev developgravity/lua-ext-stubs:<previous>` becomes `:<version>`. |
| `stubs/README.md` | The pre-release given as an example (`for example` …) becomes `<version>`. |
| `CHANGELOG.md` | The entries under `## [Unreleased]` move under a new heading `## [<version>] - <YYYY-MM-DD>`, and `## [Unreleased]` stays above it, empty. |
| `docs/performance.md` | The "measured …" lines of both benchmark tables (step 3). |

A release candidate gets its own changelog section like any other version. The release
notes of the draft are written on GitHub.

`composer.json` and `stubs/composer.json` carry no version key. The tag is the version
there, and `tools/check-stub-package.php` fails if a `version` key appears.

## 1. Before branching

On `develop`, with a clean working tree:

- [ ] Every `feature/` and `bugfix/` branch meant for this release is finished into
  `develop` (`git flow bugfix finish <name>`).
- [ ] `git fetch origin --tags`, then `git status` shows no uncommitted change and
  `git log origin/develop..develop` lists nothing you did not mean to publish.
- [ ] `develop` is pushed, and `ci.yml` is green on its tip.
- [ ] `make dev` passes locally. It is the pre-push command: it builds, runs the test
  suite and runs every gate CI runs. A gate that cannot run on this machine fails the
  command unless you pass `ALLOW_SKIP=1`; install the tool instead if you can.
- [ ] The version is decided, and `tools/check-release-tag.sh <version>` reports only the
  header mismatch (`PHP_LUAEXT_VERSION (<previous>) does not match …`). Any other
  complaint means the version is not publishable: it has a `v` prefix, is not
  `-alpha`/`-beta`/`-rc`, or collides with an existing tag.

## 2. Cut the release branch

```bash
git flow release start <version>
```

- [ ] `git branch --show-current` prints `release/<version>`.

## 3. Fix things up on the branch

Release-only polish lands here: the version bump, the changelog line, the benchmark
figures, last small fixes. Anything bigger belongs on `develop` first, so it ships having
lived on the integration branch. If a check below shows a bigger problem, stop: delete
the branch (`git checkout develop && git branch -D release/<version>`), fix it on
`develop` and start again from step 1.

- [ ] Change every place in the table above, except the benchmark lines.
- [ ] This prints nothing:

  ```bash
  git grep -nIF '<previous>' -- ':!CHANGELOG.md' ':!RELEASE.md' ':!third_party'
  ```

  Every line it prints is a place you missed, or a mention that is there on purpose.
  Check `CHANGELOG.md` by hand: its history names older versions on purpose.
- [ ] The performance numbers describe this tree, not an ancestor. Neither benchmark runs
  in CI, because a shared runner measures its neighbours, so a release is when they
  re-earn their figures. On a quiet machine, regenerate both tables in
  `docs/performance.md` together with their "measured …" lines (machine, compiler, date,
  and the short SHA measured against, from `git rev-parse --short HEAD`):

  ```bash
  tools/bench-vm.sh 7        # twice, as independent runs; average the values
  make build && php -d extension=modules/luaext.so tools/bench-matrix.php 7
  ```

  The memory-across-sandboxes section stays as it is unless allocator or lifecycle code
  changed. Its claim is "leaks nothing", not a speed that drifts.
- [ ] Commit the changes on the branch.
- [ ] `make dev` passes on the branch. It runs `tools/check-docs-api.php` over the
  documents and `tools/check-stub-package.php` over `stubs/`; the second one is what
  keeps the stub package publishable.

If `make dev` fails: a mistake in this step's edits is fixed with another commit here. A
failure that is not about this step's edits is a defect, and a defect is fixed on
`develop` (see the start of this step).

## 4. Finish

```bash
git flow release finish -m "<version>" <version>
```

`-m` sets the tag message, so no editor opens. This merges the branch into `main`, tags
the `main` commit (the empty `versiontag` prefix keeps the tag plain), merges `main` back
into `develop`, and deletes the release branch. It pushes nothing.

At the first release cut this way, `main` moves a long way. It has stayed at the commit
before `0.1.0-rc.2`, because `0.1.0-rc.1` to `0.1.0-rc.3` were tagged on `develop`.

Trust it, then verify it:

- [ ] `git log --oneline --decorate -1 main` shows the commit carrying tag `<version>`.
- [ ] `git branch --list 'release/*'` prints nothing.
- [ ] `git show main:src/php_luaext.h | grep PHP_LUAEXT_VERSION` prints `<version>`.
- [ ] `tools/check-release-tag.sh <version>` prints `Release tag OK: <version>`. It is
  the check `release.yml` runs first, so a failure here would fail there.

If the merge stops on a conflict, resolve it and run
`git flow release finish --continue`, or give up with `git flow release finish --abort`.

Nothing is public until step 5. If a check above fails, stop. The tag exists only here
(`git tag -d <version>` removes it), but undoing the merges is a decision, not a step:
read `git reflog` and decide before you reset anything, because local `develop` may hold
commits that `origin` does not have.

## 5. Push — the tag is the trigger

```bash
git push origin main develop
```

- [ ] `ci.yml` is green on `main`. The release workflow does not wait for it, and it is
  the only run that executes the full test suite on Linux and macOS at this commit.

Then, and only then:

```bash
git push origin <version>
```

- [ ] `release.yml` starts against the tag. There is nothing to click first.

If `ci.yml` is red on `main`, do not push the tag. Fix it on `develop`, and cut the
release again as a new version: the local tag `<version>` is then stale, so remove it
with `git tag -d <version>`.

## 6. Watch the build

`release.yml` rechecks that the tag and the header agree, builds the Windows DLLs at the
tag, installs from source on Linux and macOS, loads the built DLL on Windows, and only
then creates a **draft** release carrying those assets.

- [ ] The run is green and a draft release exists, with the Windows assets attached.

A failed build leaves no release behind. What to do depends on the failure:

- **Infrastructure flake** (a runner or download failed, nothing in the logs points at the
  code): rerun against the tag itself with `gh workflow run release.yml --ref <version>`.
  Dispatching against a branch fails the version gate.
- **Version gate fails** (tag and header disagree, or the tag is refused): nothing was
  built. Do not move the tag. Cut the next version.
- **Build or smoke test fails for a real reason**: fix it on `develop` and cut the next
  version through a fresh release.

A Windows `pie install` during the few minutes before the assets are attached fails and
works on retry; that window is expected.

## 7. Publish by hand

- [ ] The draft's notes and assets look right.
- [ ] For a pre-release, "Set as a pre-release" is ticked.
- [ ] Published. Publishing fires `post-publish-verify`, which runs the literal
  `pie install developgravity/lua-ext:<version>` on all three platforms. It fires only
  for a human publish, because GitHub raises no workflow events for anything
  `GITHUB_TOKEN` does.
- [ ] `post-publish-verify` is green.

If one leg of `post-publish-verify` is red, read its log. A flake (a download, rate
limit or runner failure) is rerun with "Re-run failed jobs" on that run. Do not dispatch
`release.yml` again; the draft step would try to release a published tag. A leg that
fails for a real reason means the published release does not install: do not move the
tag, do not do step 8, and cut the next version.

## 8. Publish the stub package

Last, so the stub package never describes a version that does not install:

```bash
git subtree split --prefix=stubs -b stubs-split "<version>^{commit}"
git fetch stubs main
git merge-base --is-ancestor stubs/main stubs-split && echo fast-forward
git push stubs stubs-split:main
git push stubs "$(git rev-parse stubs-split):refs/tags/<version>"
git branch -D stubs-split
```

The tag is pushed by SHA because the name already exists here, on the extension commit.
The split is deterministic, so both pushes fast-forward, and the third command prints
`fast-forward` before you push anything. **If it does not, or a push is rejected, do not
force it.** Someone committed directly to the stub repository. Move their change into
`stubs/` here, and reset the far side deliberately.

- [ ] Both pushes fast-forwarded; `stubs-split` is deleted.
- [ ] Packagist picked both tags up through its webhook. Each command prints the version,
  not nothing:

  ```bash
  curl -s https://repo.packagist.org/p2/developgravity/lua-ext.json \
    | grep -o '"version":"<version>"'
  curl -s https://repo.packagist.org/p2/developgravity/lua-ext-stubs.json \
    | grep -o '"version":"<version>"'
  ```

  If one stays empty after several minutes, update that package from its page on
  Packagist.

## Notes

- The `stubs` remote is `git@github.com:DevelopGravity/LuaExt-Stubs.git`. A fresh clone
  recreates it with two guards. `skipDefaultUpdate` keeps `git fetch --all` and IDE
  background fetches from dragging the split's branches into this repository. `--no-tags`
  matters more than it looks, because the stub repository reuses this repository's tag
  names on different commits:

  ```bash
  git remote add stubs git@github.com:DevelopGravity/LuaExt-Stubs.git
  git config remote.stubs.skipDefaultUpdate true
  git config remote.stubs.tagOpt --no-tags
  ```

- The stub repository is generated. Never edit it directly; change `stubs/` here and let
  the next release republish it.
