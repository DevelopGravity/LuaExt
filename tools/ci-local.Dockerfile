# The image `make ci-local` runs the workflow jobs in: act's runner image plus
# the four things GitHub's own runner image has that act's lacks.
#
# act's image is a stripped-down copy of the runner image, and the workflows
# were written against the real one. Left as it is, jobs fail locally for
# reasons GitHub never sees:
#
#   - Python is "externally managed" (PEP 668), so lint.yml's
#     `pip install clang-format==18.1.8` is refused. GitHub's image lets it
#     through, so PIP_BREAK_SYSTEM_PACKAGES=1 puts act's image in step. It is a
#     throwaway container, so there is no system Python to protect.
#
#   - clang's sanitizer runtime is missing. The sanitize-linux job installs
#     `clang` with --no-install-recommends, and the runtime library
#     (libclang-rt-N-dev) is only recommended, so the TSan leg cannot link
#     -fsanitize=thread. GitHub's image ships it preinstalled. N has to be the
#     version `clang` resolves to on this base, so it is read from apt rather
#     than hardcoded.
#
#   - shellcheck is missing, and lint.yml's shellcheck job calls it from PATH.
#
#   - the GitHub CLI (gh) is missing, and the PIE job calls `gh attestation
#     verify`, which needs a release newer than Ubuntu 24.04 packages, so it
#     comes from GitHub's own apt repository.
#
# Built per architecture by tools/ci-local.sh under its own tags, so the
# catthehacker images a developer already has are never replaced. The base is
# Ubuntu 24.04, not the 26.04 GitHub's `ubuntu-latest` now is: setup-php's PHP
# 8.6 build cannot be unpacked in a 26.04 x64 container under Docker Desktop's
# x86 emulation (tar fails with "Function not implemented"), so the x64 jobs
# could not even install PHP there.

ARG BASE_IMAGE=catthehacker/ubuntu:act-24.04
FROM ${BASE_IMAGE}

ENV PIP_BREAK_SYSTEM_PACKAGES=1

RUN set -eux; \
	apt-get update; \
	clang_major="$(apt-cache depends clang | sed -n 's/^ *Depends: clang-\([0-9][0-9]*\)$/\1/p' | head -n 1)"; \
	test -n "${clang_major}"; \
	apt-get install -y --no-install-recommends "libclang-rt-${clang_major}-dev" shellcheck; \
	mkdir -p -m 755 /etc/apt/keyrings; \
	curl -fsSL https://cli.github.com/packages/githubcli-archive-keyring.gpg -o /etc/apt/keyrings/githubcli-archive-keyring.gpg; \
	chmod go+r /etc/apt/keyrings/githubcli-archive-keyring.gpg; \
	echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/githubcli-archive-keyring.gpg] https://cli.github.com/packages stable main" > /etc/apt/sources.list.d/github-cli.list; \
	apt-get update; \
	apt-get install -y --no-install-recommends gh; \
	rm -rf /var/lib/apt/lists/*
