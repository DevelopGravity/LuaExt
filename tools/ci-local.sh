#!/usr/bin/env bash
#
# ci-local.sh -- run the repository's own GitHub Actions workflows on this
# machine through act, so a push is not the first time CI sees a change.
#
# Usage: tools/ci-local.sh [--arch arm64|x64] [--php VERSION] [--job JOB]
#                          [--pie-ref BRANCH] [--allow-skip]
#   JOB is lint, build, pie, sanitizers, valgrind or source-archive. `make ci-local` is the usual
#   way in. CONTRIBUTING.md ("Running CI on this machine") explains what it
#   covers, what it leaves out and what a pass means; the comments here say why
#   the code is shaped as it is.
#
# Exit status: 0 all passed; 1 something failed or could not run; 2 bad usage,
# a missing prerequisite, or another run in progress.

set -euo pipefail

cd "$(dirname "$0")/.."

readonly DOCKERFILE="tools/ci-local.Dockerfile"
readonly BASE_IMAGE="catthehacker/ubuntu:act-24.04"
readonly IMAGE_REPOSITORY="luaext-ci-local"
readonly LABEL_KEY="luaext-ci-local"
readonly DOCKERFILE_LABEL="luaext.ci-local.dockerfile"
readonly LOGS_ROOT=".ci-local"
readonly LOCK_DIRECTORY="${LOGS_ROOT}/lock"
# Run directories kept, this run's included.
readonly KEPT_RUNS=8
# Each job runs `make -j<every core>` in a Docker VM with little memory, so more
# than a couple at once starves the timing tests of CPU for reasons GitHub's
# runners never have.
readonly CONCURRENT_JOBS="${CI_LOCAL_CONCURRENCY:-2}"
# Test workers per job: GitHub's Linux runners have four cores, and run-tests.php
# starts one worker per core. Docker shows every job all of this machine's cores, so
# without a cap each job would start a worker for every one of them.
readonly TEST_WORKERS="${CI_LOCAL_TEST_WORKERS:-4}"
readonly ALL_JOBS=(lint build pie sanitizers valgrind source-archive)
readonly ALL_ARCHES=(arm64 x64)

selected_arch=""
selected_php=""
selected_job=""
pie_reference=""
allow_skip=0
# act falls back to `gh auth token`, the user's own login, whenever no
# GITHUB_TOKEN secret is defined, and also reads GITHUB_TOKEN from its own
# environment for every git clone. So that variable is unset, every act call gets
# an explicit empty `-s GITHUB_TOKEN=`, and only the real run of the PIE job gets
# a token, through a private secret file. It has a variable of its own, so a
# GITHUB_TOKEN exported for something else is never handed over by accident.
pie_token="${CI_LOCAL_PIE_TOKEN:-}"
unset GITHUB_TOKEN CI_LOCAL_PIE_TOKEN

run_identifier="$(date +%Y%m%dT%H%M%S)-$$"
logs_directory="${LOGS_ROOT}/${run_identifier}"
scratch_directory=""
container_names_file=""
preexisting_volumes_file=""
child_process_identifier=""
events_process_identifier=""
child_status=0
lock_held=0
cleanup_started=0
failure_count=0
progress_shown=0
pie_description=""
pie_skip_reason=""
pie_event_file=""
archive_checkout=""

declare -a selected_php_versions=()
declare -a plan_labels=() plan_jobs=() plan_arches=() plan_workflows=() plan_events=()
declare -a plan_act_jobs=() plan_requires_tests=() plan_matrix_filters=() plan_expected=() plan_skip=()
declare -a pie_description_for_item=()
declare -a skipped_notes=() result_lines=() problem_lines=() warning_notes=() failed_log_notes=()

die() {
	echo "ci-local: $*" >&2
	exit 2
}

contains_word() {
	local wanted="$1" candidate
	shift
	for candidate in "$@"; do
		if [ "$candidate" = "$wanted" ]; then
			return 0
		fi
	done
	return 1
}

# Runs a command in the background and waits for it, so a signal reaches the
# trap at once instead of after a long foreground docker or act call.
# run_child STDIN STDOUT STDERR command...  ->  child_status
run_child() {
	local input="$1" output="$2" errors="$3"
	shift 3
	"$@" <"$input" >"$output" 2>"$errors" &
	child_process_identifier=$!
	child_status=0
	wait "$child_process_identifier" || child_status=$?
	child_process_identifier=""
}

# ---------------------------------------------------------------------------
# Arguments and prerequisites
# ---------------------------------------------------------------------------

# The supported PHP versions come from ci.yml's own list, not a copy of it here.
supported_php_versions() {
	local line
	line="$(grep -E "^  LUAEXT_PHP_VERSIONS: " .github/workflows/ci.yml || true)"
	line="${line#*: }"
	line="${line//[\'\" ]/}"
	[ -n "$line" ] || die "cannot read LUAEXT_PHP_VERSIONS from .github/workflows/ci.yml"
	echo "${line//,/ }"
}

parse_arguments() {
	while [ "$#" -gt 0 ]; do
		case "$1" in
		--arch | --php | --job | --pie-ref)
			if [ "$#" -lt 2 ] || [ -z "$2" ]; then
				die "$1 needs a non-empty value"
			fi
			case "$1" in
			--arch) selected_arch="$2" ;;
			--php) selected_php="$2" ;;
			--job) selected_job="$2" ;;
			--pie-ref) pie_reference="$2" ;;
			esac
			shift 2
			;;
		--allow-skip)
			allow_skip=1
			shift
			;;
		-h | --help)
			sed -n '4,10p' "$0" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		*) die "unknown argument '$1' (try --help)" ;;
		esac
	done

	local supported
	read -r -a supported <<<"$(supported_php_versions)"
	if [ -n "$selected_arch" ] && ! contains_word "$selected_arch" "${ALL_ARCHES[@]}"; then
		die "unknown ARCH '${selected_arch}': use arm64 or x64"
	fi
	if [ -n "$selected_job" ] && ! contains_word "$selected_job" "${ALL_JOBS[@]}"; then
		die "unknown JOB '${selected_job}': use one of ${ALL_JOBS[*]}"
	fi
	if [ -n "$selected_php" ] && ! contains_word "$selected_php" "${supported[@]}"; then
		die "unknown PHP '${selected_php}': this repository supports ${supported[*]}"
	fi
	# A job that exists on one architecture only, asked for on the other, is a
	# mistake to report, not an empty run to call a pass.
	if [ "$selected_arch" = "arm64" ] && { [ "$selected_job" = "lint" ] || [ "$selected_job" = "source-archive" ]; }; then
		die "JOB=${selected_job} runs on x64 only (CI's ubuntu-latest runner); ARCH=arm64 selects nothing"
	fi
	if [ "$selected_arch" = "x64" ] && [ "$selected_job" = "valgrind" ]; then
		die "JOB=valgrind runs on arm64 only (CI's ubuntu-24.04-arm runner); ARCH=x64 selects nothing"
	fi
	if [ -n "$pie_reference" ] && [ -n "$selected_job" ] && [ "$selected_job" != "pie" ]; then
		die "--pie-ref only applies to JOB=pie"
	fi
	selected_php_versions=("${supported[@]}")
	if [ -n "$selected_php" ]; then
		selected_php_versions=("$selected_php")
	fi
}

check_prerequisites() {
	command -v act >/dev/null 2>&1 || die "act is not installed. Install it with: brew install act"
	command -v jq >/dev/null 2>&1 || die "jq is not installed. Install it with: brew install jq"
	command -v docker >/dev/null 2>&1 || die "docker is not installed. Install Docker Desktop: brew install --cask docker"
	if ! docker info >/dev/null 2>&1; then
		echo "ci-local: Docker is not running or not reachable (DOCKER_HOST=${DOCKER_HOST:-unset})." >&2
		echo "ci-local: start it with: open -a Docker   (this script never starts or stops Docker)" >&2
		exit 2
	fi
}

# act names a job's container after the workflow and job alone and removes an
# existing one of that name when it starts, so two runs at once would destroy
# each other. mkdir is the portable atomic lock (macOS has no flock); a lock
# whose process is gone is stale and is replaced.
acquire_lock() {
	local holder attempt=0
	mkdir -p "$LOGS_ROOT"
	while ! mkdir "$LOCK_DIRECTORY" 2>/dev/null; do
		holder="$(cat "${LOCK_DIRECTORY}/pid" 2>/dev/null || true)"
		if [ -z "$holder" ] && [ "$attempt" -eq 0 ]; then
			attempt=1 # the holder may be between mkdir and writing its pid
			sleep 1
			continue
		fi
		if [ -n "$holder" ] && kill -0 "$holder" 2>/dev/null; then
			die "another ci-local run (process ${holder}) is in progress; its job containers would be replaced by this one's"
		fi
		rm -rf "${LOCK_DIRECTORY:?}"
		attempt=0
	done
	echo "$$" >"${LOCK_DIRECTORY}/pid"
	lock_held=1
}

# ---------------------------------------------------------------------------
# Images and workflow copies
# ---------------------------------------------------------------------------

image_for_arch() { echo "${IMAGE_REPOSITORY}:${1}-24.04"; }

platform_for_arch() {
	case "$1" in
	arm64) echo "linux/arm64" ;;
	x64) echo "linux/amd64" ;;
	esac
}

# The runner label each architecture uses in ci.yml.
runner_label_for_arch() {
	case "$1" in
	arm64) echo "ubuntu-24.04-arm" ;;
	x64) echo "ubuntu-latest" ;;
	esac
}

# Builds the per-architecture image unless one built from this exact Dockerfile
# exists, keyed on a hash kept as an image label.
ensure_image() {
	local arch="$1" image wanted present
	image="$(image_for_arch "$arch")"
	wanted="$(shasum -a 256 "$DOCKERFILE" | cut -d ' ' -f 1)"
	present="$(docker image inspect --format "{{ index .Config.Labels \"${DOCKERFILE_LABEL}\" }}" "$image" 2>/dev/null || true)"
	if [ "$present" = "$wanted" ]; then
		return 0
	fi
	echo "ci-local: building ${image} ($(platform_for_arch "$arch")) from ${DOCKERFILE}"
	run_child "$DOCKERFILE" "${scratch_directory}/image-${arch}.log" "${scratch_directory}/image-${arch}.err" \
		docker build --platform "$(platform_for_arch "$arch")" --build-arg "BASE_IMAGE=${BASE_IMAGE}" \
		--label "${DOCKERFILE_LABEL}=${wanted}" --tag "$image" -
	if [ "$child_status" -ne 0 ]; then
		cat "${scratch_directory}/image-${arch}.log" "${scratch_directory}/image-${arch}.err" >&2
		echo "ci-local: building ${image} failed (log above)" >&2
		exit 1
	fi
}

# Copies $1 to $2 without job-level `needs:` lines, then insists that none is
# left, which also catches the block-list form this filter cannot remove.
#
# One line is added: `secrets: inherit` after a call of pie-install.yml. act,
# unlike GitHub, does not hand GITHUB_TOKEN to a called workflow otherwise, and
# the PIE job's `secrets.GITHUB_TOKEN` would be empty. Only that job is ever
# given a token (see build_act_arguments).
write_workflow_without_needs() {
	local source_file="$1" target_file="$2"
	local label="${LABEL_KEY}=${run_identifier}"
	# A sanitized php-src build records absolute paths (its Makefile names every
	# source file), so a cache made in another checkout fails here with "No rule
	# to make target". act's cache is shared by every checkout of this machine,
	# so the cache key gets a hash of this checkout's path. GitHub's workspace
	# path never changes, so there the key stays as written.
	local checkout_scope
	checkout_scope="$(printf '%s' "$PWD" | shasum -a 256 | cut -c1-12)"
	grep -v -E '^    needs: ' "$source_file" |
		awk -v label="$label" -v scope="$checkout_scope" '
			/^          key: php-src-/ {
				sub(/key: php-src-/, "key: php-src-checkout" scope "-")
				print
				next
			}
			/^    container: [^{[:space:]]/ {
				image = $0
				sub(/^    container: /, "", image)
				gsub(/\047/, "", image)
				print "    container: { image: \047" image "\047, options: \047--label " label "\047 }"
				next
			}
			{ print }
			/^    uses: \.\/\.github\/workflows\/pie-install\.yml$/ { print "    secrets: inherit" }' >"$target_file" || true
	if grep -q -E '^    needs:' "$target_file"; then
		echo "ci-local: a job-level 'needs:' is left in the copy of ${source_file} (block-list form?):" >&2
		grep -n -E '^    needs:' "$target_file" >&2
		exit 1
	fi
	# The sanitized php-src cache is scoped to this checkout (see above); a key in a
	# form that cannot be rewritten would share one with every other checkout.
	if grep -q -E '^          key: php-src-' "$source_file" && ! grep -q -F "key: php-src-checkout${checkout_scope}-" "$target_file"; then
		echo "ci-local: the php-src cache key in ${source_file} is in a form this script cannot scope to this checkout" >&2
		exit 1
	fi
	# act ignores --container-options for a job that has its own container, so the
	# run's label is put on it here; a form that cannot be rewritten would leave
	# that job's container unlabelled and so unrecorded and never cleaned up.
	local unlabelled
	unlabelled="$(grep -E '^    container:' "$target_file" | grep -v -F -e "options: '--label ${label}'" || true)"
	if [ -n "$unlabelled" ]; then
		echo "ci-local: a job-level 'container:' in ${source_file} is in a form this script cannot label:" >&2
		grep -n -E '^    container:' "$target_file" >&2
		exit 1
	fi
}

# The names of the workflows' artifact upload steps, read from the workflows so
# the list cannot drift from them, as a JSON array.
upload_step_names() {
	awk '/^      - name: / { name = $0; sub(/^      - name: /, "", name); gsub(/^"|"$/, "", name) }
		/uses: actions\/upload-artifact@/ { print name }' .github/workflows/*.yml | sort -u | jq -R . | jq -s .
}

# ---------------------------------------------------------------------------
# The plan
# ---------------------------------------------------------------------------

# add_plan_item LABEL JOB ARCH WORKFLOW EVENT ACT_JOB REQUIRES_TESTS FILTERS
add_plan_item() {
	plan_labels+=("$1")
	plan_jobs+=("$2")
	plan_arches+=("$3")
	plan_workflows+=("$4")
	plan_events+=("$5")
	plan_act_jobs+=("$6")
	plan_requires_tests+=("$7")
	plan_matrix_filters+=("$8")
	plan_expected+=("")
	plan_skip+=("")
}

build_plan() {
	local job arch php_filters="" version sanitizer_filters runner
	for version in "${selected_php_versions[@]}"; do
		php_filters+=" php-version:${version}"
	done

	for job in "${ALL_JOBS[@]}"; do
		if [ -n "$selected_job" ] && [ "$selected_job" != "$job" ]; then
			skipped_notes+=("${job}: not selected (JOB=${selected_job})")
			continue
		fi
		for arch in "${ALL_ARCHES[@]}"; do
			if [ -n "$selected_arch" ] && [ "$selected_arch" != "$arch" ]; then
				skipped_notes+=("${job} on ${arch}: not selected (ARCH=${selected_arch})")
				continue
			fi
			runner="$(runner_label_for_arch "$arch")"
			case "${job}:${arch}" in
			lint:arm64 | source-archive:arm64 | valgrind:x64)
				skipped_notes+=("${job} on ${arch}: CI has no ${arch} ${job} job")
				;;
			lint:x64) add_plan_item lint lint x64 lint.yml push "" no "" ;;
			build:*) add_plan_item "build ${arch}" build "$arch" ci.yml push build yes "os:${runner}${php_filters}" ;;
			pie:*) add_plan_item "pie ${arch}" pie "$arch" ci.yml pull_request pie-install no "os:${runner}${php_filters}" ;;
			sanitizers:*)
				if [ "$arch" = "arm64" ]; then
					sanitizer_filters="sanitizer:asan-ubsan sanitizer:tsan"
				else
					# x64 TSan cannot start under Docker Desktop's x86 emulation:
					# it aborts in personality(ADDR_NO_RANDOMIZE).
					sanitizer_filters="sanitizer:asan-ubsan sanitizer:asan-no-zend-mm"
				fi
				add_plan_item "sanitizers ${arch}" sanitizers "$arch" ci.yml push sanitize-linux yes "arch:${arch} ${sanitizer_filters}${php_filters}"
				;;
			valgrind:arm64) add_plan_item "valgrind arm64" valgrind arm64 ci.yml push best-effort yes "${php_filters# }" ;;
			# Builds the source archive and loads it; the archive has no tests, so
			# the job is judged on its result and not on a test count.
			source-archive:x64) add_plan_item "source-archive x64" source-archive x64 ci.yml push source-archive no "${php_filters# }" ;;
			esac
		done
	done
}

# ---------------------------------------------------------------------------
# Cleanup
# ---------------------------------------------------------------------------

# act removes a finished job's container and volumes itself, after which their
# names are gone, so Docker's event stream writes each container's name down as
# it is created. It cannot miss a short-lived one.
start_container_name_recording() {
	docker events --filter type=container --filter event=create \
		--filter "label=${LABEL_KEY}=${run_identifier}" \
		--format '{{.Actor.Attributes.name}}' >>"$container_names_file" 2>/dev/null &
	events_process_identifier=$!
}

list_labelled_containers() {
	docker ps -a --filter "label=${LABEL_KEY}=${run_identifier}" --format '{{.ID}}' 2>/dev/null || true
}

# Never interrupted: a second Ctrl-C must not leave act running, the secret on
# disk or containers behind.
cleanup() {
	trap '' INT TERM HUP
	trap - EXIT
	[ "$cleanup_started" -eq 0 ] || return 0
	cleanup_started=1

	if [ -n "$scratch_directory" ]; then
		rm -f "${scratch_directory:?}/pie-secrets"
	fi
	local waited=0
	if [ -n "$child_process_identifier" ]; then
		kill -TERM "$child_process_identifier" 2>/dev/null || true
		while kill -0 "$child_process_identifier" 2>/dev/null && [ "$waited" -lt 30 ]; do
			sleep 1
			waited=$((waited + 1))
		done
		kill -KILL "$child_process_identifier" 2>/dev/null || true
	fi
	if [ -n "$events_process_identifier" ]; then
		sleep 1 # let the last create event reach the file
		kill "$events_process_identifier" 2>/dev/null || true
	fi

	if [ -n "$container_names_file" ] && docker info >/dev/null 2>&1; then
		local identifiers name volume removed_containers=0 removed_volumes=0 leftover_volumes=""
		identifiers="$(list_labelled_containers)"
		if [ -n "$identifiers" ]; then
			# shellcheck disable=SC2086 # one identifier per line, never any spaces
			docker rm -f -v $identifiers >/dev/null 2>&1 || true
		fi
		while IFS= read -r name; do
			[ -n "$name" ] || continue
			removed_containers=$((removed_containers + 1))
			for volume in "$name" "${name}-env"; do
				# A volume that existed before this run is not ours to remove.
				if grep -qxF "$volume" "$preexisting_volumes_file"; then
					continue
				fi
				docker volume inspect "$volume" >/dev/null 2>&1 || continue
				if docker volume rm "$volume" >/dev/null 2>&1; then
					removed_volumes=$((removed_volumes + 1))
				else
					leftover_volumes+=" ${volume}"
				fi
			done
		done < <(sort -u "$container_names_file")
		identifiers="$(list_labelled_containers)"
		if [ -z "$identifiers" ] && [ -z "$leftover_volumes" ]; then
			echo "ci-local: cleanup: removed ${removed_containers} container(s) and ${removed_volumes} volume(s) this run created; verified none are left."
		else
			echo "ci-local: cleanup INCOMPLETE: containers=[${identifiers//$'\n'/ }] volumes=[${leftover_volumes# }]" >&2
		fi
	fi
	if [ "$lock_held" -eq 1 ]; then
		rm -rf "${LOCK_DIRECTORY:?}"
	fi
	if [ -n "$scratch_directory" ]; then
		rm -rf "${scratch_directory:?}"
	fi
}

on_signal() {
	echo >&2
	echo "ci-local: ${1} received, stopping and cleaning up" >&2
	exit 130
}

# ---------------------------------------------------------------------------
# Preparing and running a plan item
# ---------------------------------------------------------------------------

# Sets pie_event_file and pie_description, or returns 1 with pie_skip_reason.
# PIE installs a commit from GitHub, so it can only test one GitHub has; it
# never quietly tests some other one.
prepare_pie_event() {
	local commit branch repository remote
	if [ -n "$pie_reference" ]; then
		commit="$(git rev-parse --verify --quiet "refs/remotes/origin/${pie_reference}^{commit}" || true)"
		if [ -z "$commit" ] || [ "$pie_reference" = "HEAD" ]; then
			pie_skip_reason="--pie-ref ${pie_reference}: there is no origin/${pie_reference} branch (git fetch origin first)"
			return 1
		fi
		branch="$pie_reference"
		pie_description="origin/${branch} at ${commit:0:10} (chosen with --pie-ref; NOT your HEAD)"
	else
		commit="$(git rev-parse HEAD)"
		# Full ref names, origin's only: the short form prints origin/HEAD as "origin".
		branch="$(git for-each-ref --contains "$commit" --format '%(refname)' refs/remotes/origin/ |
			grep -v '^refs/remotes/origin/HEAD$' | head -n 1 || true)"
		branch="${branch#refs/remotes/origin/}"
		if [ -z "$branch" ]; then
			pie_skip_reason="HEAD ${commit:0:10} is on no origin branch and PIE installs by commit from GitHub. Push it, or use PIE_REF=<branch> to install that branch's tip instead"
			return 1
		fi
		pie_description="HEAD ${commit:0:10} on origin/${branch}"
	fi
	if [ -z "$pie_token" ]; then
		pie_skip_reason="CI_LOCAL_PIE_TOKEN is not set; the job verifies PIE's attestation with gh, which needs a GitHub token (see CONTRIBUTING.md for the kind to use)"
		return 1
	fi
	remote="$(git remote get-url origin)"
	remote="${remote%.git}"
	repository="${remote#*github.com[:/]}"
	pie_event_file="${scratch_directory}/pie-event.json"
	jq -n --arg commit "$commit" --arg branch "$branch" --arg repository "$repository" '{
		pull_request: {
			number: 1,
			head: { sha: $commit, ref: $branch, repo: { full_name: $repository } },
			base: { ref: "develop", repo: { full_name: $repository } }
		},
		repository: { full_name: $repository }
	}' >"$pie_event_file"
}

# Sets archive_checkout to a fresh clone of HEAD. The source-archive job runs
# `git archive HEAD`, and act copies the working directory into the job's
# container as it is: in a linked worktree that is a `.git` file pointing at a
# repository the container does not have. A clone is what a CI checkout is
# anyway: the committed state, nothing from the working tree.
prepare_archive_checkout() {
	[ -z "$archive_checkout" ] || return 0
	archive_checkout="${scratch_directory}/archive-checkout"
	git clone --quiet --no-checkout . "$archive_checkout" >/dev/null 2>&1 || die "cannot clone this repository for the source-archive job"
	git -C "$archive_checkout" checkout --quiet --detach "$(git rev-parse HEAD)" >/dev/null 2>&1 || die "cannot check out HEAD in the clone for the source-archive job"
	echo "ci-local: source-archive builds the archive of commit $(git rev-parse --short=12 HEAD), not of the working tree"
	if [ -n "$(git status --porcelain)" ]; then
		echo "ci-local: WARNING: the working tree has uncommitted changes; source-archive does not see them (commit them to test them)" >&2
	fi
}

# Fills act_arguments for plan item $1; $2 is "dry" or "run".
build_act_arguments() {
	local index="$1" mode="$2" filter
	act_arguments=(
		"${plan_events[$index]}"
		-W "${scratch_directory}/${plan_workflows[$index]}"
		--json --pull=false
		--concurrent-jobs "$CONCURRENT_JOBS"
		--container-architecture "$(platform_for_arch "${plan_arches[$index]}")"
		-P "ubuntu-latest=$(image_for_arch x64)"
		-P "ubuntu-24.04-arm=$(image_for_arch arm64)"
		# run-tests.php asks nproc for its worker count, and nproc honours
		# OMP_NUM_THREADS. A CPU set would pin both concurrent jobs to the same cores.
		--container-options "--label ${LABEL_KEY}=${run_identifier} --env OMP_NUM_THREADS=${TEST_WORKERS}"
		# act otherwise mounts the Docker socket into every job, which hands code
		# in it control of this machine's Docker. No job here needs it.
		--container-daemon-socket -
	)
	if [ -n "${plan_act_jobs[$index]}" ]; then
		act_arguments+=(-j "${plan_act_jobs[$index]}")
	fi
	for filter in ${plan_matrix_filters[$index]}; do
		act_arguments+=(--matrix "$filter")
	done
	if [ "${plan_jobs[$index]}" = "pie" ]; then
		act_arguments+=(-e "$pie_event_file")
	fi
	if [ "${plan_jobs[$index]}" = "source-archive" ]; then
		act_arguments+=(--directory "$archive_checkout")
	fi
	if [ "$mode" = "run" ] && [ "${plan_jobs[$index]}" = "pie" ]; then
		# A secret file in the private scratch directory: the token is on no
		# command line and in no other job's environment.
		(umask 077 && printf 'GITHUB_TOKEN=%s\n' "$pie_token" >"${scratch_directory}/pie-secrets")
		act_arguments+=(--secret-file "${scratch_directory}/pie-secrets")
	else
		# Defined but empty, so act never falls back to `gh auth token`.
		act_arguments+=(-s GITHUB_TOKEN=)
	fi
	if [ "$mode" = "dry" ]; then
		act_arguments+=(--dryrun)
	fi
	# No --rm: act then leaves a FAILED job's container for
	# collect_failed_test_output to read; cleanup removes it.
}

# From a dry run, as JSON: the jobs the selection produces, and for each the
# `make test` steps that will run.
expected_from_dry_run() {
	jq -nR '[inputs | fromjson? | select(type == "object")] as $lines
		| ([$lines[] | select((.msg // "") | test("Run Set up job")) | .job | sub("\\s+$"; "")] | unique) as $numbered_names
		| ($numbered_names | map(sub("-[0-9]+$"; "")) | unique) as $names
		| {
			jobs: $names,
			# Dropping the number must not make two planned jobs one: their results
			# would be counted once, and one of them could be missing unnoticed.
			merged_jobs: (($numbered_names | length) - ($names | length)),
			tests: ([$lines[] | select((.msg // "") | test("^⭐ Run Main .*make test")) | {job: (.job | sub("\\s+$"; "") | sub("-[0-9]+$"; "")), step: .step}]
				| group_by(.job) | map({key: .[0].job, value: (map(.step) | unique)}) | from_entries)
		}' <"$1"
}

# Prints the names of containers that are not this run's and that the selected
# jobs would take. Container names are act-<workflow>-<job>-<64 hex digits>,
# cut short when long, with every other character replaced by a dash; so both
# sides are reduced to their letters and digits and compared as prefixes.
find_conflicting_containers() {
	local expected="$1" name stem job variant
	while IFS= read -r name; do
		[ -n "$name" ] || continue
		stem="$(printf '%s' "${name#act-}" | sed -E 's/-[0-9a-f]{64}$//' | tr -cd 'A-Za-z0-9')"
		while IFS= read -r job; do
			for variant in "$job" "$(printf '%s' "$job" | sed -E 's/-[0-9]+$//')"; do
				variant="$(printf '%s' "$variant" | tr -cd 'A-Za-z0-9')"
				if [ "${#stem}" -ge 8 ] && [ "${#variant}" -ge 8 ] && { [[ "$variant" == "$stem"* ]] || [[ "$stem" == "$variant"* ]]; }; then
					echo "$name"
					continue 3
				fi
			done
		done < <(jq -r '.jobs[]' <<<"$expected")
	done < <(docker ps -a --filter "name=^act-" --format '{{.Names}}' 2>/dev/null || true)
}

# Prints progress for the complete lines of the raw log not shown yet.
show_progress() {
	local raw_file="$1" total
	total="$(wc -l <"$raw_file" | tr -d ' ')"
	if [ "$total" -gt "$progress_shown" ]; then
		tail -n "+$((progress_shown + 1))" "$raw_file" | head -n "$((total - progress_shown))" |
			jq -rR 'fromjson? | select(type == "object") | select((.msg // "") | test("^(⭐ Run |🏁)"))
				| select(.msg | test("Run (Set up|Complete) job") | not)
				| "    [" + ((.job // "") | sub("\\s+$"; "")) + "] " + (.msg | gsub("\u001b\\[[0-9;]*[A-Za-z]"; ""))' || true
		progress_shown="$total"
	fi
}

# One verdict per job in a raw log, as a JSON array. $requires_tests,
# $expected_tests (job -> the make test steps its dry run showed) and
# $upload_steps (the workflows' artifact upload step names) come from outside.
# shellcheck disable=SC2016 # a jq program: its $variables are jq's, not the shell's
JOB_VERDICT_FILTER='
# act numbers a matrix job by its position in a map it iterates in a random
# order, so the same leg is "...-1" in the dry run and "...-3" in the real run.
# The rest of the name names the leg, so the number is dropped.
def trimmed: sub("\\s+$"; "") | sub("-[0-9]+$"; "");
def plain: gsub("\u001b\\[[0-9;]*[A-Za-z]"; "");
[inputs | fromjson? | select(type == "object" and (.job // "") != "")]
| group_by(.job | trimmed)
| . as $groups
| ([$groups[] | select(any(.[]; .stepResult == "failure")) | .[0].jobID] | unique) as $job_ids_with_failed_steps
| $groups
| map(
	. as $lines
	| def count_after($step; $label): ([$lines[]
		| select(.step == $step and ((.msg // "") | plain | test($label + "\\s*:\\s*[0-9]+")))
		| (.msg | plain | capture($label + "\\s*:\\s*(?<count>[0-9]+)").count | tonumber)] | max // 0);
	($lines[0].job | trimmed) as $job
	| ([$lines[] | select(.jobResult != null) | .jobResult] | last) as $reported_result
	| ([$lines[] | select(.stepResult == "failure") | .step] | unique) as $failed_steps
	# act keeps an error record per job, but a matrix job that finishes after a
	# sibling of the same matrix failed inherits the failure as its RESULT, so it
	# is reported "failure" although none of its steps failed. That counts as
	# passed only if the job is a matrix job, a sibling with the same job id really
	# had a failed step, and act removed the container of this job: act does that only
	# for a job with no error of its own (ci-local never passes --rm), so a job
	# whose own error was never logged as a failed step is still a failure.
	| (($failed_steps | length) == 0 and $reported_result == "failure"
		and (($lines[0].matrix // {}) | length) > 0
		and (($lines[0].jobID // "") as $job_id | $job_ids_with_failed_steps | index($job_id) != null)
		and any($lines[]; (.msg // "") | startswith("Cleaning up container for job"))) as $inherited_failure
	| (if $inherited_failure then "success" else $reported_result end) as $job_result
	| ($failed_steps | map(select(. as $step | $upload_steps | index($step) | not))) as $fatal_steps
	| (($failed_steps | length) > 0 and ($fatal_steps | length) == 0 and $job_result == "failure") as $upload_failure_only
	| ([$lines[] | select((.stepResult == "success" or .stepResult == "failure") and ((.step // "") | test("make test"))) | .step] | unique) as $ran_steps
	| ($expected_tests[$job] // []) as $expected_steps
	| ($ran_steps | map(. as $step | {
		raw: $step,
		step: ($step | sub(": make test.*$"; "") | sub("^make test.*$"; "tests")),
		passed: count_after($step; "Tests passed"),
		failed: count_after($step; "Tests failed"),
		skipped: count_after($step; "Tests skipped"),
		problems: ([$lines[] | select(.step == $step) | (.msg // "") | plain
			| scan("(?:^|[\\r\\n ])(FAIL|LEAK|BORK|WARN|SKIP) ([^\\r\\n]*\\.phpt\\][^\\r\\n]*)") | "\(.[0]) \(.[1])"] | unique)
	})) as $tests
	| ($expected_steps - $ran_steps) as $missing_steps
	| (if $job_result == null then "act never reported a result for this job"
		elif ($fatal_steps | length) > 0 then "failed step: " + ($fatal_steps | join(", "))
		elif $job_result != "success" and ($upload_failure_only | not) then "job result: " + $job_result
		elif $requires_tests and ($expected_steps | length) == 0 then "the dry run showed no make test step, so nothing would be tested"
		elif $requires_tests and ($missing_steps | length) > 0 then "test step(s) that should have run did not: " + ($missing_steps | join(", "))
		elif $requires_tests and any($tests[]; .passed == 0) then "a test step ran and reported no passing tests: " + ([$tests[] | select(.passed == 0) | .step] | join(", "))
		else "" end) as $reason
	| {
		job: $job,
		tests: $tests,
		verdict: (if $reason == "" then "pass" else "fail" end),
		reason: $reason,
		explains_failure: (($failed_steps | length) > 0 or $reported_result == "failure"),
		warnings: ([(if $inherited_failure then "act reported the job failed although every step succeeded: it finished after another job of its matrix had failed, and a later matrix job inherits that result from act" else empty end),
			(if $upload_failure_only then "artifact upload failed (no artifact store locally): " + ($failed_steps | join(", ")) else empty end),
			(if $reason == "" then ($tests[] | select(.failed > 0) | "\(.step): \(.failed) test(s) FAILED, but the job passes: valgrind output mismatches are warnings, as on GitHub") else empty end)])
	}
)'

# Writes a plain-text log of one job beside the raw log and notes where it is.
write_job_log() {
	local raw_file="$1" job_name="$2" slug log_file
	slug="$(printf '%s' "$job_name" | tr -c 'A-Za-z0-9' '-' | sed 's/--*/-/g')"
	log_file="${logs_directory}/${slug}.log"
	jq -rR --arg job "$job_name" 'fromjson? | select(type == "object" and ((.job // "") | sub("\\s+$"; "") | sub("-[0-9]+$"; "")) == $job)
		| (.msg // "") | gsub("\u001b\\[[0-9;]*[A-Za-z]"; "")' <"$raw_file" >"$log_file"
	failed_log_notes+=("${job_name}: ${log_file}")
}

# The workflows upload failed tests' diffs as artifacts, which cannot work here.
# act leaves a failed job's container behind, still holding the workspace, so the
# diffs are read out of it before cleanup removes it. Only the last pass of a
# build job survives: its debug pass deletes the release pass's files first.
collect_failed_test_output() {
	local identifier name output_file
	while read -r identifier name; do
		[ -n "$identifier" ] || continue
		output_file="${logs_directory}/failed-test-diffs-${name}.txt"
		# The sanitizer jobs check this repository out into luaext/, beside php-src.
		docker exec "$identifier" sh -c 'cd "$1" 2>/dev/null && find tests luaext/tests \( -name "*.diff" -o -name "*.mem" \) -type f | while read -r file; do echo "=== $file"; head -c 20000 "$file"; done' sh "$PWD" >"$output_file" 2>/dev/null || true
		if [ -s "$output_file" ]; then
			failed_log_notes+=("diffs of the tests that failed in container ${name}: ${output_file}")
		else
			rm -f "$output_file"
		fi
	done < <(docker ps -a --filter "label=${LABEL_KEY}=${run_identifier}" --format '{{.ID}} {{.Names}}' 2>/dev/null || true)
}

# Dry run for plan item $1: records the expected jobs and test steps, or the
# reason the item cannot run. Also decides the PIE plan.
prepare_plan_item() {
	local index="$1" label dry_output dry_errors
	label="${plan_labels[$index]}"
	dry_output="${scratch_directory}/dry-${index}.out"
	dry_errors="${scratch_directory}/dry-${index}.err"

	if [ "${plan_jobs[$index]}" = "pie" ]; then
		pie_skip_reason=""
		prepare_pie_event || true
		if [ -n "$pie_skip_reason" ]; then
			plan_skip[index]="$pie_skip_reason"
			return 0
		fi
		pie_description_for_item[index]="$pie_description"
	fi

	if [ "${plan_jobs[$index]}" = "source-archive" ]; then
		prepare_archive_checkout
	fi
	build_act_arguments "$index" dry
	run_child /dev/null "$dry_output" "$dry_errors" act "${act_arguments[@]}"
	if [ "$child_status" -ne 0 ]; then
		echo "ci-local: act's dry run for '${label}' failed (exit ${child_status}):" >&2
		head -n 20 "$dry_errors" >&2
		result_lines+=("FAIL  ${label}: act's dry run failed (exit ${child_status}): $(head -n 1 "$dry_errors")")
		failure_count=$((failure_count + 1))
		plan_skip[index]="dry run failed"
		return 0
	fi
	plan_expected[index]="$(expected_from_dry_run "$dry_output")"
	if [ "$(jq '.merged_jobs' <<<"${plan_expected[$index]}")" -ne 0 ]; then
		result_lines+=("FAIL  ${label}: two planned jobs have the same name once act's job number is dropped, so their results cannot be told apart")
		failure_count=$((failure_count + 1))
		plan_skip[index]="no jobs"
	elif [ "$(jq '.jobs | length' <<<"${plan_expected[$index]}")" -eq 0 ]; then
		result_lines+=("FAIL  ${label}: act selected no jobs, so nothing would have run")
		failure_count=$((failure_count + 1))
		plan_skip[index]="no jobs"
	fi
}

run_plan_item() {
	local index="$1" label raw_file error_file started verdicts upload_steps expected_tests
	label="${plan_labels[$index]}"
	raw_file="${logs_directory}/${label// /-}.jsonl"
	error_file="${logs_directory}/${label// /-}.stderr"
	echo
	echo "== ${label} =="

	case "${plan_skip[$index]}" in
	"") ;;
	"dry run failed" | "no jobs")
		echo "   FAIL: ${plan_skip[$index]}"
		return 0
		;;
	*)
		echo "   NOT RUN: ${plan_skip[$index]}"
		result_lines+=("SKIP  ${label}: not run: ${plan_skip[$index]}")
		[ "$allow_skip" -eq 1 ] || failure_count=$((failure_count + 1))
		return 0
		;;
	esac
	if [ "${plan_jobs[$index]}" = "pie" ]; then
		echo "   installing ${pie_description_for_item[$index]}"
	fi
	echo "   $(jq '.jobs | length' <<<"${plan_expected[$index]}") job(s) expected"

	build_act_arguments "$index" run
	started="$(date +%s)"
	progress_shown=0
	# Created here: the background shell opens it later, and show_progress reads it at once.
	: >"$raw_file"
	act "${act_arguments[@]}" >"$raw_file" 2>"$error_file" &
	child_process_identifier=$!
	while kill -0 "$child_process_identifier" 2>/dev/null; do
		show_progress "$raw_file"
		sleep 3 &
		wait $! || true
	done
	child_status=0
	wait "$child_process_identifier" || child_status=$?
	child_process_identifier=""
	rm -f "${scratch_directory:?}/pie-secrets"
	show_progress "$raw_file"

	upload_steps="$(upload_step_names)"
	expected_tests="$(jq -c '.tests' <<<"${plan_expected[$index]}")"
	verdicts="$(jq -nR --argjson requires_tests "$([ "${plan_requires_tests[$index]}" = "yes" ] && echo true || echo false)" \
		--argjson expected_tests "$expected_tests" --argjson upload_steps "$upload_steps" \
		"$JOB_VERDICT_FILTER" <"$raw_file")"

	judge_verdicts "$index" "$verdicts" "$raw_file" "$error_file"
	echo "   finished in $(($(date +%s) - started))s; raw log ${raw_file}"
}

# Turns the verdicts of one run into result lines and failures.
judge_verdicts() {
	local index="$1" verdicts="$2" raw_file="$3" error_file="$4" label line job_name tests_text note failed_any=0
	label="${plan_labels[$index]}"

	# Every job the dry run promised must have reported.
	while IFS= read -r line; do
		[ -n "$line" ] || continue
		if ! jq -e --arg job "$line" 'any(.[]; .job == $job)' <<<"$verdicts" >/dev/null; then
			result_lines+=("FAIL  ${label}: ${line} -- expected but never ran")
			failure_count=$((failure_count + 1))
			failed_any=1
		fi
	done < <(jq -r '.jobs[]' <<<"${plan_expected[$index]}")

	while IFS= read -r line; do
		[ -n "$line" ] || continue
		job_name="$(jq -r '.job' <<<"$line")"
		tests_text="$(jq -r '[.tests[] | "\(.step) \(.passed) passed, \(.failed) failed, \(.skipped) skipped"] | join("; ")' <<<"$line")"
		if [ "$(jq -r '.verdict' <<<"$line")" = "pass" ]; then
			result_lines+=("PASS  ${job_name}${tests_text:+  [${tests_text}]}")
		else
			result_lines+=("FAIL  ${job_name}  ($(jq -r '.reason' <<<"$line"))${tests_text:+  [${tests_text}]}")
			failure_count=$((failure_count + 1))
			failed_any=1
			write_job_log "$raw_file" "$job_name"
		fi
		while IFS= read -r note; do
			[ -z "$note" ] || warning_notes+=("${job_name}: ${note}")
		done < <(jq -r '.warnings[]' <<<"$line")
		while IFS= read -r note; do
			[ -z "$note" ] || problem_lines+=("${job_name} [${note}")
		done < <(jq -r '.tests[] | .step as $step | .problems[] | "\($step)] \(.)"' <<<"$line")
	done < <(jq -c '.[]' <<<"$verdicts")

	# act failing with no job to blame is a failure of its own.
	if [ "$child_status" -ne 0 ] && ! jq -e 'any(.[]; .explains_failure)' <<<"$verdicts" >/dev/null; then
		result_lines+=("FAIL  ${label}: act exited with status ${child_status} and no job reported a failure: $(head -n 1 "$error_file")")
		failure_count=$((failure_count + 1))
		failed_any=1
		head -n 20 "$error_file" | sed 's/^/     act said: /'
	fi
	if [ "$failed_any" -eq 1 ]; then
		collect_failed_test_output
	fi
}

# ---------------------------------------------------------------------------
# Report
# ---------------------------------------------------------------------------

print_list() {
	local heading="$1" line
	shift
	[ "$#" -gt 0 ] || return 0
	echo
	echo "   ${heading}"
	for line in "$@"; do
		echo "     - ${line}"
	done
}

print_summary() {
	local line
	echo
	echo "== results =="
	for line in ${result_lines[@]+"${result_lines[@]}"}; do
		echo "   ${line}"
	done
	print_list "tests that did not pass (job [step] kind test [file] reason):" ${problem_lines[@]+"${problem_lines[@]}"}
	print_list "warnings:" ${warning_notes[@]+"${warning_notes[@]}"}
	print_list "full logs of failed jobs:" ${failed_log_notes[@]+"${failed_log_notes[@]}"}
	echo
	echo "== NOT covered by this run =="
	echo "   Never covered (a local pass is not a full CI pass):"
	echo "     - macOS: build-macos, pie-install-macos and every macOS leg"
	echo "     - Windows"
	echo "     - the x64 TSan sanitizer leg (it cannot start under Docker Desktop's x86 emulation)"
	echo "     - the ci-required gate, merge-queue and fork-PR conditions"
	echo "     - GitHub's own runner: this is act's Ubuntu 24.04 image (GitHub's ubuntu-latest is 26.04 with"
	echo "       GCC 15; here GCC 13); x64 jobs run emulated, arm64 natively"
	print_list "Left out by your selection:" ${skipped_notes[@]+"${skipped_notes[@]}"}
	echo
	if [ "$failure_count" -eq 0 ]; then
		echo "ci-local: PASSED (everything it ran; see above for what it did not)"
	else
		echo "ci-local: FAILED (${failure_count} problem(s))"
	fi
}

# Keeps the newest run directories (names start with a timestamp), leaving room
# for the one this run is about to create.
prune_old_logs() {
	local old_run
	while IFS= read -r old_run; do
		[ -n "$old_run" ] || continue
		rm -rf "${old_run:?}"
	done < <(find "$LOGS_ROOT" -mindepth 1 -maxdepth 1 -type d ! -name lock 2>/dev/null | sort -r | tail -n "+${KEPT_RUNS}")
}

main() {
	parse_arguments "$@"
	check_prerequisites

	scratch_directory="$(mktemp -d)"
	container_names_file="${scratch_directory}/container-names"
	preexisting_volumes_file="${scratch_directory}/preexisting-volumes"
	: >"$container_names_file"
	trap cleanup EXIT
	trap 'on_signal INT' INT
	trap 'on_signal TERM' TERM
	trap 'on_signal HUP' HUP
	acquire_lock
	docker volume ls -q --filter name=act- >"$preexisting_volumes_file"

	build_plan
	if [ "${#plan_labels[@]}" -eq 0 ]; then
		echo "ci-local: this selection matches no job; nothing to run" >&2
		exit 1
	fi

	local index arch workflow conflicts line
	for index in "${!plan_labels[@]}"; do
		workflow="${plan_workflows[$index]}"
		[ ! -f "${scratch_directory}/${workflow}" ] || continue
		if [ -n "${plan_act_jobs[$index]}" ]; then
			write_workflow_without_needs ".github/workflows/${workflow}" "${scratch_directory}/${workflow}"
		else
			cp ".github/workflows/${workflow}" "${scratch_directory}/${workflow}"
		fi
	done
	# Both images are named on every act command line (-P), so both must exist.
	for arch in "${ALL_ARCHES[@]}"; do
		ensure_image "$arch"
	done

	# Dry-run everything first, so a clash is found before any job has started.
	for index in "${!plan_labels[@]}"; do
		prepare_plan_item "$index"
		if [ -n "${plan_expected[$index]}" ]; then
			conflicts="$(find_conflicting_containers "${plan_expected[$index]}")"
			if [ -n "$conflicts" ]; then
				echo "ci-local: refusing to start: act would replace these existing containers, which are not this run's:" >&2
				while IFS= read -r line; do echo "  ${line}" >&2; done <<<"$conflicts"
				echo "ci-local: let that run finish, or remove them yourself if they are leftovers." >&2
				exit 2
			fi
		fi
	done

	prune_old_logs
	mkdir -p "$logs_directory"
	docker volume ls -q --filter name=act- >"$preexisting_volumes_file"
	start_container_name_recording
	echo "ci-local: run ${run_identifier}; logs in ${logs_directory}; act runs at most ${CONCURRENT_JOBS} job(s) at once"

	for index in "${!plan_labels[@]}"; do
		run_plan_item "$index"
	done

	print_summary
	if [ "$failure_count" -ne 0 ]; then
		exit 1
	fi
}

main "$@"
