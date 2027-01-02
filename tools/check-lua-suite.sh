#!/usr/bin/env bash
#
# check-lua-suite.sh -- run the official Lua test suite on stock Lua and on the
# patched Lua this repository vendors, and fail when a patch changes behaviour
# the suite pins.
#
# Four standalone interpreters are built, from the committed
# third_party/lua-5.5.1/src plus the front-end files SOURCES leaves out (lua.c,
# linit.c, liolib.c, loslib.c, loadlib.c), which come from the release tarball:
#
#   stock             the release tarball's own source, no patch
#   patched           the committed tree with LUAEXT_LUA_HOOKS=1, as the
#                     extension compiles it
#   stock-asserts     stock with the suite's ltests.h: Lua's internal
#                     assertions, memory accounting and failing allocations
#   patched-asserts   the same for the patched tree
#
# Every test file all.lua runs, except main.lua, runs on its own (not through
# all.lua) in the suite's portable and soft mode, with standard input at end of
# file, a wall-clock limit and a resident-memory limit. A file passes when it
# exits 0. The *.lua files of the tests archive are compared with the names this
# script knows (tests, plus helpers such as all.lua and tracegc.lua, with the
# reason for each), so a file a new release adds or drops stops the check with
# its name. Two files are special:
#   big.lua    returns at once in soft mode, so it runs without it, inside a
#              coroutine as all.lua does;
#   main.lua   tests the stand-alone lua.c, which the extension does not ship,
#              returns at once in portable mode, and cannot pass outside it
#              (the patched build has no default package.path on purpose). It is
#              listed as NOT RUN and is never counted as a pass.
# Every interpreter is also asked what it is: the assertion builds must have the
# test library (T), and are compiled with a check that ltests.h and LUAI_ASSERT
# are really in effect; the plain builds must have no T.
#
# The check FAILS when
#   - a file passes on stock and fails on patched (in either flavour),
#   - stock itself fails a file (the one exception, files.lua at its line 474
#     where /dev/full cannot be opened, is named in exemption_reason below),
#   - a binary or a test file is missing, or fewer files ran than expected.
#
# Two behaviours of the patched build are removed ON PURPOSE and are put back
# by this harness only, so the suite can run: the default package.path (the
# harness sets LUA_PATH), and %p in string.format (the harness gives the
# interpreter a function that reads an address and wraps string.format).
#
# Usage:
#   tools/check-lua-suite.sh [--tarball FILE] [--tests-tarball FILE]
#                            [--jobs N] [--keep] [--help]
#
#   --tarball FILE        Use a local lua-<version>.tar.gz instead of
#                         downloading it (the sha256 is still enforced).
#   --tests-tarball FILE  Likewise for lua-<version>-tests.tar.gz.
#   --jobs N              Compile and run at most N things at once (1 to 4;
#                         default: the number of cores, at most 4).
#   --keep                Leave the scratch directory behind for inspection.
#
# Environment: CC (default cc; a command with arguments is fine);
# LUA_SUITE_FILE_SECONDS (wall-clock limit per test file, default 120);
# LUA_SUITE_MEMORY_MB (resident-memory limit per test file, default 3072).
#
# No interpreter outlives the script: each one runs under a watchdog that also
# ends its whole session when the script is gone, whether it was ended by TERM,
# HUP, INT or KILL.
#
# Both archives are pinned by sha256 in third_party/lua-5.5.1/UPSTREAM_VERSION
# and verified before anything is unpacked. A Lua update pins new values there.
#
# Portable to macOS (bash 3.2, BSD userland) and Linux; needs bash, tar, a C
# compiler, perl, awk, and one of curl/wget plus one of
# shasum/sha256sum/openssl. Nothing is written outside one temporary directory
# (the interpreters' os.tmpname uses a template relative to their working
# directory, which is inside it).

set -euo pipefail

readonly PROGRAM_NAME="${0##*/}"

SCRIPT_DIRECTORY="$(cd -- "$(dirname -- "$0")" && pwd)"
readonly SCRIPT_DIRECTORY
REPOSITORY_ROOT="$(cd -- "${SCRIPT_DIRECTORY}/.." && pwd)"
readonly REPOSITORY_ROOT

# The files all.lua runs, in its order, except main.lua (see above). The check
# fails if any of them is not in the tests archive or did not run, and if
# the archive holds a *.lua file that is neither listed here nor a known helper.
readonly TEST_FILES="gc db calls strings literals tpack attrib gengc locals constructs code big cstack nextvar pm utf8 api memerr events vararg closure coroutine goto errors math sort bitwise verybig files"
readonly EXPECTED_FILE_COUNT=29
readonly NOT_RUN_FILES="main"

# The upstream front-end files SOURCES leaves out of the extension.
readonly FRONT_END_FILES="lua.c linit.c liolib.c loslib.c loadlib.c"

readonly VARIANTS="stock patched stock-asserts patched-asserts"

keep_scratch=0
local_tarball=""
local_tests_tarball=""
job_limit=""
scratch_directory=""

# ---------------------------------------------------------------- output --

fail() {
    printf '%s: error: %s\n' "${PROGRAM_NAME}" "$*" >&2
    exit 1
}

note() {
    printf '%s\n' "$*"
}

usage() {
    awk '
        NR == 1 { next }
        /^#/ {
            sub(/^#[[:space:]]?/, "")
            if (!started && $0 == "") next
            started = 1
            print
            next
        }
        { exit }
    ' "$0"
}

cleanup() {
    local background_jobs
    background_jobs="$(jobs -p 2>/dev/null || true)"
    if [ -n "${background_jobs}" ]; then
        # shellcheck disable=SC2086 # a list of process ids
        kill ${background_jobs} 2>/dev/null || true
        wait 2>/dev/null || true
    fi
    if [ -z "${scratch_directory}" ]; then
        return
    fi
    if [ "${keep_scratch}" -eq 1 ]; then
        printf 'scratch directory kept at %s\n' "${scratch_directory}"
    else
        rm -rf -- "${scratch_directory}"
    fi
}

# ----------------------------------------------------------- small tools --

sha256_of_file() {
    local file_path="$1"

    if command -v shasum >/dev/null 2>&1; then
        shasum -a 256 -- "${file_path}" | awk '{print $1}'
    elif command -v sha256sum >/dev/null 2>&1; then
        sha256sum -- "${file_path}" | awk '{print $1}'
    elif command -v openssl >/dev/null 2>&1; then
        openssl dgst -sha256 "${file_path}" | awk '{print $NF}'
    else
        fail "no sha256 tool found (need shasum, sha256sum or openssl)"
    fi
}

# Read one 'key=value' setting out of an UPSTREAM_VERSION style file.
setting_from_file() {
    local settings_file="$1" wanted_key="$2"

    sed -e 's/#.*$//' -- "${settings_file}" |
        awk -F= -v key="${wanted_key}" \
            '$1 == key { sub(/^[^=]*=/, ""); print; exit }'
}

# Download with up to three attempts; a half-written file is never left behind.
download_file() {
    local url="$1" destination="$2" attempt

    for attempt in 1 2 3; do
        if command -v curl >/dev/null 2>&1; then
            if curl --fail --silent --show-error --location \
                --connect-timeout 20 --max-time 300 \
                -o "${destination}" -- "${url}"; then
                return 0
            fi
        elif command -v wget >/dev/null 2>&1; then
            if wget --quiet --timeout=60 -O "${destination}" -- "${url}"; then
                return 0
            fi
        else
            fail "no downloader found (need curl or wget); pass --tarball and --tests-tarball"
        fi
        rm -f -- "${destination}"
        if [ "${attempt}" -lt 3 ]; then
            sleep $((attempt * 3))
        fi
    done
    return 1
}

# Get one archive (local file or download), verify its sha256, print its path.
# Everything but the path goes to stderr.
obtain_verified_archive() {
    local description="$1" local_file="$2" url="$3" expected_sha="$4"
    local destination="$5" archive_path actual_sha

    if [ -n "${local_file}" ]; then
        [ -f "${local_file}" ] || fail "no such ${description}: ${local_file}"
        archive_path="${local_file}"
        printf 'using local %s %s\n' "${description}" "${archive_path}" >&2
    else
        archive_path="${destination}"
        printf 'downloading %s\n' "${url}" >&2
        download_file "${url}" "${archive_path}" ||
            fail "download failed: ${url}"
    fi

    actual_sha="$(sha256_of_file "${archive_path}")"
    if [ "${actual_sha}" != "${expected_sha}" ]; then
        printf '%s: error: sha256 mismatch for %s\n  expected %s\n  actual   %s\n' \
            "${PROGRAM_NAME}" "${archive_path}" "${expected_sha}" "${actual_sha}" >&2
        exit 1
    fi
    printf 'sha256 ok: %s  %s\n' "${actual_sha}" "${description}" >&2
    printf '%s' "${archive_path}"
}

# Unpack a verified archive into a directory of its own, after refusing any
# member that is absolute or climbs out of it.
unpack_archive() {
    local archive_path="$1" destination="$2" expected_prefix="$3" member_names

    member_names="$(tar -t -z -f "${archive_path}")" ||
        fail "could not read ${archive_path}"
    if grep -q -E '(^/|(^|/)\.\.(/|$))' <<<"${member_names}"; then
        fail "${archive_path} has a member outside its own directory"
    fi
    mkdir -p -- "${destination}"
    tar -x -z -f "${archive_path}" -C "${destination}" ||
        fail "could not extract ${archive_path}"
    [ -d "${destination}/${expected_prefix}" ] ||
        fail "${archive_path} does not contain ${expected_prefix}/"
}

# Run command lines in the background, at most ${job_limit} at once.
wait_for_free_job_slot() {
    while [ "$(jobs -r -p | wc -l | tr -d '[:space:]')" -ge "${job_limit}" ]; do
        sleep 0.2
    done
}

# ---------------------------------------------------------------- builds --

# The C that is the harness's own: the address function the suite needs in
# place of %p, and the interrupt flag the patched tree reads when the test
# library has taken the state's extra space.
write_harness_source() {
    local destination="$1"

    cat >"${destination}" <<'EOF'
#include <stdio.h>
#include "lauxlib.h"
#include "lua.h"

/* The address of a table, function or thread as text, or nothing. */
int harness_addr(lua_State *L)
{
	const void *address = lua_topointer(L, 1);
	char text[32];

	if (address == NULL) {
		return 0;
	}
	snprintf(text, sizeof text, "%p", address);
	lua_pushstring(L, text);
	return 1;
}

#ifdef HARNESS_EXPECT_ASSERTIONS
/* The assertion builds are only worth their name if the suite's header took
   effect in every file, so say so at compile time; nothing aborts to find out. */
#if !defined(ltests_h) || !defined(LUAI_ASSERT)
#error "this build was meant to carry ltests.h and its internal assertions"
#endif
#endif

#ifdef HARNESS_OWN_INTERRUPT_FLAG
#include "luaext_lua_hooks.h"
luaext_irq luaext_harness_irq;
#endif
EOF
}

# The suite's string.format("%p") and package.path settings, restored for the
# patched build. Loaded from -e before each test file; a no-op on stock, which
# has no __addr.
write_prelude_source() {
    local destination="$1"

    cat >"${destination}" <<'EOF'
local address, format = __addr, string.format
__addr = nil
if address then
  string.format = function (f, ...)
    if type(f) ~= "string" or not f:find("%%[^%%%a]*p") then return format(f, ...) end
    local arguments, position = table.pack(...), 0
    f = f:gsub("%%([^%%%a]*)([%%%a])", function (modifiers, conversion)
      if conversion == "%" then return nil end
      position = position + 1
      if conversion ~= "p" then return nil end
      if modifiers:find("[^%-%d]") then return nil end
      arguments[position] = address(arguments[position]) or "(null)"
      return "%" .. modifiers .. "s"
    end)
    return format(f, table.unpack(arguments, 1, arguments.n))
  end
end
EOF
}

# Insert one line after the single line of a file that contains a marker.
insert_line_after_marker() {
    local file_path="$1" marker="$2" inserted_line="$3" edited_path

    [ "$(grep -c -F -- "${marker}" "${file_path}")" -eq 1 ] ||
        fail "harness edit: '${marker}' is not exactly once in ${file_path##*/}"
    edited_path="${file_path}.edited"
    awk -v marker="${marker}" -v inserted="${inserted_line}" '
        { print }
        index($0, marker) { print inserted }
    ' "${file_path}" >"${edited_path}"
    mv -- "${edited_path}" "${file_path}"
}

# Give the patched tree's interrupt flag a place of its own (a global the
# harness defines), because the suite's test library occupies the state's extra
# space where the extension keeps a pointer to it. Done in the build copy only.
relocate_interrupt_flag() {
    local header_path="$1" edited_path
    local original_line='#define LUAEXT_IRQ(L) (*(luaext_irq **)lua_getextraspace(L))'

    [ "$(grep -c -x -F -- "${original_line}" "${header_path}")" -eq 1 ] ||
        fail "harness edit: LUAEXT_IRQ is not defined as expected in ${header_path##*/}"
    edited_path="${header_path}.edited"
    awk -v original="${original_line}" '
        $0 == original {
            print "extern luaext_irq luaext_harness_irq;"
            print "#define LUAEXT_IRQ(L) (&luaext_harness_irq)"
            next
        }
        { print }
    ' "${header_path}" >"${edited_path}"
    mv -- "${edited_path}" "${header_path}"
}

# Lay out the sources of one variant under ${variant_directory}/src and print
# nothing; the object list goes to ${variant_directory}/units.
prepare_variant_sources() {
    local variant="$1" variant_directory="$2" release_source="$3"
    local vendored_source="$4" tests_source="$5" harness_source="$6"
    local source_directory="${variant_directory}/src"
    local unit

    mkdir -p -- "${source_directory}"

    case "${variant}" in
        stock | stock-asserts)
            # Upstream's own tree, byte for byte; luac.c has a main of its own.
            cp -R -- "${release_source}/." "${source_directory}/"
            rm -f -- "${source_directory}/luac.c"
            ;;
        patched | patched-asserts)
            cp -R -- "${vendored_source}/." "${source_directory}/"
            for unit in ${FRONT_END_FILES}; do
                [ -f "${release_source}/${unit}" ] ||
                    fail "the release tarball has no src/${unit}"
                cp -- "${release_source}/${unit}" "${source_directory}/${unit}"
            done
            cp -- "${REPOSITORY_ROOT}/bench/hook-stubs.c" "${source_directory}/hook-stubs.c"
            ;;
    esac

    cp -- "${harness_source}" "${source_directory}/harness.c"

    case "${variant}" in
        *-asserts)
            cp -- "${tests_source}/ltests/ltests.c" "${tests_source}/ltests/ltests.h" \
                "${source_directory}/"
            ;;
    esac
    case "${variant}" in
        patched-asserts) relocate_interrupt_flag "${source_directory}/luaext_lua_hooks.h" ;;
    esac

    # The suite reads addresses through this function: stock has %p of its own,
    # the patched build does not, so only it gets one.
    case "${variant}" in
        patched | patched-asserts)
            insert_line_after_marker "${source_directory}/lua.c" 'luai_openlibs(L);' \
                '  { extern int harness_addr(lua_State *); lua_pushcfunction(L, harness_addr); lua_setglobal(L, "__addr"); }'
            ;;
    esac
}

# The translation units of a variant, one name per line.
variant_units() {
    local variant="$1" source_directory="$2" manifest="$3" unit

    case "${variant}" in
        stock | stock-asserts)
            for unit in "${source_directory}"/*.c; do
                case "${unit##*/}" in
                    harness.c | ltests.c) ;;
                    *) printf '%s\n' "${unit##*/}" ;;
                esac
            done
            ;;
        patched | patched-asserts)
            grep -v -E '^[[:space:]]*(#|$)' "${manifest}" | sed -e 's/[[:space:]]*$//'
            for unit in ${FRONT_END_FILES} hook-stubs.c; do
                printf '%s\n' "${unit}"
            done
            ;;
    esac
    printf 'harness.c\n'
    case "${variant}" in
        *-asserts) printf 'ltests.c\n' ;;
    esac
}

compile_one_unit() {
    local variant_directory="$1" unit="$2"
    shift 2

    if ! "${CC_WORDS[@]}" "$@" -c "${variant_directory}/src/${unit}" \
        -o "${variant_directory}/obj/${unit%.c}.o" \
        >"${variant_directory}/obj/${unit%.c}.log" 2>&1; then
        printf '%s: compiling %s failed:\n' "${PROGRAM_NAME}" "${unit}" >&2
        sed -e 's/^/    /' "${variant_directory}/obj/${unit%.c}.log" >&2
        : >"${variant_directory}/FAILED"
    fi
}

build_variant() {
    local variant="$1" variant_directory="$2" manifest="$3"
    local flags=() unit objects=()

    mkdir -p -- "${variant_directory}/obj"
    # os.tmpname's template is relative, so it lands in the test's working
    # directory, inside the scratch directory ('/tmp/lua_XXXXXX' otherwise).
    flags=(-O2 -std=gnu11 -w -DLUA_USE_POSIX '-DLUA_TMPNAMTEMPLATE="lua_XXXXXX"'
        -I"${variant_directory}/src")
    case "${variant}" in
        patched | patched-asserts) flags+=(-DLUAEXT_LUA_HOOKS=1) ;;
    esac
    case "${variant}" in
        patched-asserts) flags+=(-DHARNESS_OWN_INTERRUPT_FLAG) ;;
    esac
    case "${variant}" in
        *-asserts) flags+=('-DLUA_USER_H="ltests.h"' -DHARNESS_EXPECT_ASSERTIONS) ;;
    esac

    while IFS= read -r unit; do
        [ -f "${variant_directory}/src/${unit}" ] ||
            fail "${variant}: ${unit} is missing from the build tree"
        wait_for_free_job_slot
        compile_one_unit "${variant_directory}" "${unit}" "${flags[@]}" &
        objects+=("${variant_directory}/obj/${unit%.c}.o")
    done < <(variant_units "${variant}" "${variant_directory}/src" "${manifest}")
    wait

    [ ! -e "${variant_directory}/FAILED" ] || fail "${variant}: the build failed"
    "${CC_WORDS[@]}" "${objects[@]}" -lm -o "${variant_directory}/lua" ||
        fail "${variant}: linking failed"
}

# ------------------------------------------------------------------ runs --

# A watchdog around one test file: it starts the command in a session of its
# own, polls the resident memory of that session, and kills all of it when the
# wall-clock or the memory limit is passed. Exit status: the command's, or 124
# (time) or 125 (memory). Standard input is /dev/null.
write_watchdog_source() {
    local destination="$1"

    cat >"${destination}" <<'EOF'
use strict;
use warnings;
use POSIX qw(WNOHANG setsid);

my ($owner, $seconds, $memory_kilobytes, @command) = @ARGV;
my $child = fork();
die "fork: $!\n" unless defined $child;
if ($child == 0) {
    setsid();
    open(STDIN, '<', '/dev/null') or exit 126;
    exec { $command[0] } @command or exit 127;
}

$SIG{TERM} = sub { kill 'KILL', -$child; exit 143; };
$SIG{INT} = sub { kill 'KILL', -$child; exit 130; };
$SIG{HUP} = sub { kill 'KILL', -$child; exit 129; };

sub group_resident_kilobytes {
    my $total = 0;
    open(my $listing, '-|', 'ps', '-ax', '-o', 'pgid=,rss=') or return undef;
    while (my $line = <$listing>) {
        my ($group, $resident) = $line =~ /^\s*(\d+)\s+(\d+)/ or next;
        $total += $resident if $group == $child;
    }
    close($listing) or return undef;
    return $total;
}

my $started = time;
my $peak = 0;
my $verdict = '';
my $status;
while (1) {
    my $reaped = waitpid($child, WNOHANG);
    if ($reaped == $child) { $status = $?; last; }
    # The script that started this is gone (TERM, HUP, INT left it no chance
    # to wait, KILL none at all): nothing may go on running for it.
    if (!kill(0, $owner) && $! != POSIX::EPERM) { $verdict = 'owner'; last; }
    if (time - $started >= $seconds) { $verdict = 'time'; last; }
    my $resident = group_resident_kilobytes();
    if (!defined $resident) { $verdict = 'blind'; last; }
    $peak = $resident if $resident > $peak;
    if ($resident > $memory_kilobytes) { $verdict = 'memory'; last; }
    select(undef, undef, undef, 0.25);
}
# Whatever the command left running (os.execute children) goes with it.
kill 'KILL', -$child;
waitpid($child, 0) if $verdict ne '';
printf STDERR "watchdog: peak resident %d KB, %d s\n", $peak, time - $started;
if ($verdict eq 'time') { print STDERR "watchdog: killed after $seconds seconds\n"; exit 124; }
if ($verdict eq 'memory') { print STDERR "watchdog: killed above $memory_kilobytes KB resident\n"; exit 125; }
if ($verdict eq 'owner') { print STDERR "watchdog: the check script is gone; killed\n"; exit 143; }
if ($verdict eq 'blind') { print STDERR "watchdog: ps failed, the memory limit cannot be enforced; killed\n"; exit 126; }
exit(($status & 127) ? 128 + ($status & 127) : ($status >> 8));
EOF
}

# Run every test file on one variant, serially, and record "file status" lines.
run_variant_tests() {
    local variant="$1" variant_directory="$2" tests_source="$3"
    local watchdog_path="$4" file_seconds="$5" memory_kilobytes="$6"
    local run_directory="${variant_directory}/run"
    local results_path="${variant_directory}/results.txt"
    local test_file exit_status status
    local run_arguments=()

    : >"${results_path}"
    mkdir -p -- "${run_directory}" "${variant_directory}/logs" "${variant_directory}/tmp"
    cp -R -- "${tests_source}/." "${run_directory}/"
    cp -- "${variant_directory}/prelude.lua" "${run_directory}/luaext-prelude.lua"

    for test_file in ${TEST_FILES}; do
        # The script that started this is gone: no further file may start.
        kill -0 "$$" 2>/dev/null || exit 143
        if [ ! -x "${variant_directory}/lua" ]; then
            printf '%s MISSING-BINARY\n' "${test_file}" >>"${results_path}"
            continue
        fi
        if [ ! -f "${run_directory}/${test_file}.lua" ]; then
            printf '%s MISSING-TEST\n' "${test_file}" >>"${results_path}"
            continue
        fi
        # big.lua returns at once in soft mode; all.lua runs it outside that
        # mode, inside a coroutine that it yields from, and so does this.
        case "${test_file}" in
            big)
                run_arguments=(-e "_port=true dofile('luaext-prelude.lua') local f = coroutine.wrap(assert(loadfile('big.lua'))) assert(f() == 'b') assert(f() == 'a')")
                ;;
            *)
                run_arguments=(-e "_port=true _soft=true dofile('luaext-prelude.lua')" "${test_file}.lua")
                ;;
        esac
        exit_status=0
        (
            cd -- "${run_directory}"
            ulimit -c 0
            # Where the system enforces an address-space limit (Linux, not
            # macOS) it backs up the watchdog's resident-memory poll for an
            # allocation too quick for the poll to see.
            if [ "$(uname -s)" = Linux ]; then
                ulimit -v "$((memory_kilobytes + memory_kilobytes / 2))" 2>/dev/null || true
            fi
            exec env -u LUA_INIT -u LUA_INIT_5_5 -u LUA_CPATH -u LUA_CPATH_5_5 -u LUA_PATH_5_5 \
                LUA_PATH='?.lua' TMPDIR="${variant_directory}/tmp" \
                perl "${watchdog_path}" "$$" "${file_seconds}" "${memory_kilobytes}" \
                "${variant_directory}/lua" -W "${run_arguments[@]}"
        ) >"${variant_directory}/logs/${test_file}.log" 2>&1 || exit_status=$?
        case "${exit_status}" in
            0) status=PASS ;;
            1) status=FAIL ;;
            124) status=TIMEOUT ;;
            125) status=MEMORY ;;
            *) status=CRASH ;;
        esac
        printf '%s %s\n' "${test_file}" "${status}" >>"${results_path}"
    done
    : >"${variant_directory}/DONE"
}

# Ask a freshly built interpreter whether it carries the suite's test library
# (the global T): the assertion builds must, the plain builds must not. That the
# assertion builds have their assertions is settled when they are compiled
# (harness.c stops the build otherwise); nothing here aborts on purpose, because
# an abort leaves a crash report or a core file outside the scratch directory.
# A probe that cannot run is reported as that, not as a wrong build.
check_variant_flavour() {
    local variant="$1" variant_directory="$2" watchdog_path="$3"
    local output expected

    case "${variant}" in
        *-asserts) expected=table ;;
        *) expected=nil ;;
    esac
    output="$(perl "${watchdog_path}" "$$" 30 1048576 "${variant_directory}/lua" \
        -e 'print(type(T))' 2>&1 </dev/null)" ||
        fail "${variant}: the probe for the test library could not run: ${output}"
    [ "${output%%$'\n'*}" = "${expected}" ] ||
        fail "${variant}: type(T) is '${output}' where '${expected}' was expected ($([ "${expected}" = table ] &&
            echo 'the test library is missing, so there are no internal assertions' ||
            echo 'the test library is in a build that should not have it'))"
}

# Names of *.lua files in the tests archive that are not tests this script runs,
# and why. A file in the archive that is neither listed here nor in TEST_FILES /
# NOT_RUN_FILES, or the reverse, stops the check with its name.
#   all        the driver that runs the others (this script replaces it)
#   bwcoercion library that bitwise.lua requires
#   tracegc    library that all.lua requires to trace collection cycles
#   heavy      a long-running stress test that all.lua does not run
readonly HELPER_FILES="all bwcoercion heavy tracegc"

check_archive_files_against_list() {
    local tests_directory="$1" file_path name found="" known="" missing="" extra=""

    for file_path in "${tests_directory}"/*.lua; do
        [ -f "${file_path}" ] || continue
        name="${file_path##*/}"
        found="${found}${name%.lua}
"
    done
    found="$(printf '%s' "${found}" | sort -u)"
    known="$(printf '%s\n' "${TEST_FILES} ${NOT_RUN_FILES} ${HELPER_FILES}" | tr ' ' '\n' | sort -u)"
    extra="$(comm -23 <(printf '%s\n' "${found}") <(printf '%s\n' "${known}") | tr '\n' ' ')"
    missing="$(comm -13 <(printf '%s\n' "${found}") <(printf '%s\n' "${known}") | tr '\n' ' ')"
    [ -z "${extra}" ] ||
        fail "the tests archive has files this script does not know: ${extra% }; add each to TEST_FILES or HELPER_FILES"
    [ -z "${missing}" ] ||
        fail "the tests archive lacks files this script lists: ${missing% }"
}

# The status a variant recorded for a file, or ABSENT.
status_of() {
    local variant_directory="$1" test_file="$2" status

    status="$(awk -v wanted="${test_file}" '$1 == wanted { print $2; exit }' \
        "${variant_directory}/results.txt" 2>/dev/null || true)"
    printf '%s' "${status:-ABSENT}"
}

# A failure of stock that this check tolerates, with the reason; empty when the
# failure is not tolerated. files.lua opens /dev/full, which on Linux accepts
# the open and refuses every write; where the system has no such device (macOS)
# the open itself fails and the file stops there, on any Lua. Tolerated only
# when the status is FAIL (exit status 1: an error, not a crash or a kill), the
# device really cannot be opened here, and the log holds that very error from
# that very line.
exemption_reason() {
    local test_file="$1" status="$2" log_path="$3"

    case "${test_file}" in
        files)
            [ "${status}" = FAIL ] || return 0
            if ( : >>/dev/full ) 2>/dev/null; then
                return 0
            fi
            if grep -q -F "files.lua:474: cannot open file '/dev/full'" "${log_path}" 2>/dev/null; then
                printf 'files.lua line 474 needs a /dev/full that accepts opens and refuses writes'
            fi
            ;;
    esac
}

show_log_tail() {
    local log_path="$1"

    if [ -f "${log_path}" ]; then
        tail -n 6 -- "${log_path}" | cut -c1-240 | sed -e 's/^/        | /'
    fi
}

# ------------------------------------------------------------------ main --

parse_arguments() {
    while [ "$#" -gt 0 ]; do
        case "$1" in
            --keep) keep_scratch=1 ;;
            --tarball)
                [ "$#" -ge 2 ] || fail "--tarball needs a file argument"
                local_tarball="$2"
                shift
                ;;
            --tarball=*) local_tarball="${1#--tarball=}" ;;
            --tests-tarball)
                [ "$#" -ge 2 ] || fail "--tests-tarball needs a file argument"
                local_tests_tarball="$2"
                shift
                ;;
            --tests-tarball=*) local_tests_tarball="${1#--tests-tarball=}" ;;
            --jobs)
                [ "$#" -ge 2 ] || fail "--jobs needs a number"
                job_limit="$2"
                shift
                ;;
            --jobs=*) job_limit="${1#--jobs=}" ;;
            -h | --help)
                usage
                exit 0
                ;;
            *) fail "unknown argument '$1' (try --help)" ;;
        esac
        shift
    done
}

choose_job_limit() {
    local cores

    if [ -z "${job_limit}" ]; then
        cores="$(getconf _NPROCESSORS_ONLN 2>/dev/null || sysctl -n hw.ncpu 2>/dev/null || echo 2)"
        job_limit="${cores}"
    fi
    case "${job_limit}" in
        '' | *[!0-9]*) fail "--jobs wants a number from 1 to 4, got '${job_limit}'" ;;
    esac
    [ "${job_limit}" -ge 1 ] || fail "--jobs wants a number from 1 to 4, got '${job_limit}'"
    if [ "${job_limit}" -gt 4 ]; then
        job_limit=4
    fi
}

main() {
    local candidate vendor_directory settings_file version url expected_sha tarball_prefix
    local tests_url tests_expected_sha tests_prefix
    local release_archive tests_archive
    local release_source tests_source manifest
    local variant variant_directory test_file unit_count
    local file_seconds memory_megabytes

    # No core file, from this script or anything it starts.
    ulimit -c 0 2>/dev/null || true

    parse_arguments "$@"
    choose_job_limit

    read -r -a CC_WORDS <<<"${CC:-cc}"
    [ "${#CC_WORDS[@]}" -gt 0 ] || CC_WORDS=(cc)
    command -v "${CC_WORDS[0]}" >/dev/null 2>&1 ||
        fail "no C compiler found ('${CC_WORDS[0]}'); install one or set CC"
    ps -ax -o pgid=,rss= >/dev/null 2>&1 ||
        fail "ps cannot list process groups and resident sizes; the memory limit would be blind"
    command -v perl >/dev/null 2>&1 || fail "perl is needed (the run watchdog is a perl script)"

    vendor_directory=""
    for candidate in "${REPOSITORY_ROOT}"/third_party/lua-*/; do
        [ -d "${candidate}" ] || continue
        [ -z "${vendor_directory}" ] || fail "expected exactly one third_party/lua-*/ directory"
        vendor_directory="${candidate%/}"
    done
    [ -n "${vendor_directory}" ] || fail "no third_party/lua-*/ directory"
    settings_file="${vendor_directory}/UPSTREAM_VERSION"
    manifest="${vendor_directory}/SOURCES"
    [ -f "${settings_file}" ] || fail "missing ${settings_file}"
    [ -f "${manifest}" ] || fail "missing ${manifest}"
    [ -d "${vendor_directory}/src" ] || fail "missing ${vendor_directory}/src"
    [ -f "${REPOSITORY_ROOT}/bench/hook-stubs.c" ] || fail "missing bench/hook-stubs.c"

    version="$(setting_from_file "${settings_file}" version)"
    url="$(setting_from_file "${settings_file}" url)"
    expected_sha="$(setting_from_file "${settings_file}" sha256)"
    tarball_prefix="$(setting_from_file "${settings_file}" tarball_prefix)"
    tests_url="$(setting_from_file "${settings_file}" tests_url)"
    tests_expected_sha="$(setting_from_file "${settings_file}" tests_sha256)"
    tests_prefix="$(setting_from_file "${settings_file}" tests_prefix)"
    [ -n "${version}" ] || fail "UPSTREAM_VERSION has no 'version' key"
    [ -n "${url}" ] || fail "UPSTREAM_VERSION has no 'url' key"
    [ -n "${expected_sha}" ] || fail "UPSTREAM_VERSION has no 'sha256' key"
    [ -n "${tests_url}" ] || fail "UPSTREAM_VERSION has no 'tests_url' key"
    [ -n "${tests_expected_sha}" ] || fail "UPSTREAM_VERSION has no 'tests_sha256' key"
    : "${tarball_prefix:=lua-${version}}"
    : "${tests_prefix:=lua-${version}-tests}"

    file_seconds="${LUA_SUITE_FILE_SECONDS:-120}"
    memory_megabytes="${LUA_SUITE_MEMORY_MB:-3072}"
    case "${file_seconds}${memory_megabytes}" in
        *[!0-9]*) fail "LUA_SUITE_FILE_SECONDS and LUA_SUITE_MEMORY_MB must be numbers" ;;
    esac

    scratch_directory="$(mktemp -d "${TMPDIR:-/tmp}/check-lua-suite.XXXXXXXX")"
    trap cleanup EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    trap 'exit 129' HUP

    # Verify before anything is unpacked, then unpack each archive into a new
    # directory of its own.
    release_archive="$(obtain_verified_archive "release tarball" "${local_tarball}" \
        "${url}" "${expected_sha}" "${scratch_directory}/lua-${version}.tar.gz")"
    tests_archive="$(obtain_verified_archive "tests tarball" "${local_tests_tarball}" \
        "${tests_url}" "${tests_expected_sha}" "${scratch_directory}/lua-${version}-tests.tar.gz")"
    unpack_archive "${release_archive}" "${scratch_directory}/release" "${tarball_prefix}"
    unpack_archive "${tests_archive}" "${scratch_directory}/tests" "${tests_prefix}"
    release_source="${scratch_directory}/release/${tarball_prefix}/src"
    tests_source="${scratch_directory}/tests/${tests_prefix}"
    [ -d "${release_source}" ] || fail "the release tarball has no ${tarball_prefix}/src"
    [ -f "${tests_source}/ltests/ltests.c" ] || fail "the tests tarball has no ltests/ltests.c"

    check_archive_files_against_list "${tests_source}"
    unit_count=0
    for test_file in ${NOT_RUN_FILES}; do
        [ -f "${tests_source}/${test_file}.lua" ] ||
            fail "test file missing from the tests tarball: ${test_file}.lua"
    done
    for test_file in ${TEST_FILES}; do
        unit_count=$((unit_count + 1))
        [ -f "${tests_source}/${test_file}.lua" ] ||
            fail "test file missing from the tests tarball: ${test_file}.lua"
    done
    [ "${unit_count}" -eq "${EXPECTED_FILE_COUNT}" ] ||
        fail "this script lists ${unit_count} test files, expected ${EXPECTED_FILE_COUNT}"

    write_harness_source "${scratch_directory}/harness.c"
    write_prelude_source "${scratch_directory}/prelude.lua"
    write_watchdog_source "${scratch_directory}/watchdog.pl"

    note "building four interpreters (${job_limit} jobs) ..."
    for variant in ${VARIANTS}; do
        variant_directory="${scratch_directory}/build/${variant}"
        mkdir -p -- "${variant_directory}"
        prepare_variant_sources "${variant}" "${variant_directory}" "${release_source}" \
            "${vendor_directory}/src" "${tests_source}" "${scratch_directory}/harness.c"
        cp -- "${scratch_directory}/prelude.lua" "${variant_directory}/prelude.lua"
        build_variant "${variant}" "${variant_directory}" "${manifest}"
        check_variant_flavour "${variant}" "${variant_directory}" "${scratch_directory}/watchdog.pl"
        note "  built ${variant}"
    done

    note "running ${EXPECTED_FILE_COUNT} test files on each (${file_seconds} s and ${memory_megabytes} MB per file) ..."
    for variant in ${VARIANTS}; do
        variant_directory="${scratch_directory}/build/${variant}"
        wait_for_free_job_slot
        run_variant_tests "${variant}" "${variant_directory}" "${tests_source}" \
            "${scratch_directory}/watchdog.pl" "${file_seconds}" \
            "$((memory_megabytes * 1024))" &
    done
    wait

    report_verdict "${scratch_directory}/build"
}

# Compare the runs and print the verdict; the exit status is the check's.
report_verdict() {
    local build_directory="$1"
    local problems=0 ran=0 passed_stock=0 passed_patched=0
    local test_file stock patched stock_asserts patched_asserts
    local status pair base_variant patched_variant base_status patched_status reason

    printf '\n%-12s %-8s %-8s %-15s %-15s\n' file stock patched stock-asserts patched-asserts
    printf '%-12s %-8s %-8s %-15s %-15s\n' ------------ -------- -------- --------------- ---------------

    for test_file in ${TEST_FILES}; do
        stock="$(status_of "${build_directory}/stock" "${test_file}")"
        patched="$(status_of "${build_directory}/patched" "${test_file}")"
        stock_asserts="$(status_of "${build_directory}/stock-asserts" "${test_file}")"
        patched_asserts="$(status_of "${build_directory}/patched-asserts" "${test_file}")"
        printf '%-12s %-8s %-8s %-15s %-15s\n' "${test_file}" "${stock}" "${patched}" \
            "${stock_asserts}" "${patched_asserts}"

        for status in ${stock} ${patched} ${stock_asserts} ${patched_asserts}; do
            [ "${status}" = ABSENT ] || ran=$((ran + 1))
        done
        [ "${stock}" != PASS ] || passed_stock=$((passed_stock + 1))
        [ "${patched}" != PASS ] || passed_patched=$((passed_patched + 1))

        for pair in "stock patched" "stock-asserts patched-asserts"; do
            base_variant="${pair% *}"
            patched_variant="${pair#* }"
            base_status="$(status_of "${build_directory}/${base_variant}" "${test_file}")"
            patched_status="$(status_of "${build_directory}/${patched_variant}" "${test_file}")"

            case "${base_status}${patched_status}" in
                *ABSENT* | *MISSING-*)
                    printf '  PROBLEM %s: did not run (%s: %s, %s: %s)\n' "${test_file}" \
                        "${base_variant}" "${base_status}" "${patched_variant}" "${patched_status}"
                    problems=$((problems + 1))
                    continue
                    ;;
            esac

            if [ "${base_status}" != PASS ]; then
                reason="$(exemption_reason "${test_file}" "${base_status}" \
                    "${build_directory}/${base_variant}/logs/${test_file}.log")"
                if [ -n "${reason}" ]; then
                    if [ "${patched_status}" = PASS ] ||
                        { [ "${patched_status}" = FAIL ] &&
                            grep -q -F "files.lua:474: cannot open file '/dev/full'" \
                                "${build_directory}/${patched_variant}/logs/${test_file}.log"; }; then
                        printf '  note    %s on %s: %s (tolerated: %s)\n' "${test_file}" \
                            "${base_variant}" "${base_status}" "${reason}"
                        continue
                    fi
                    printf '  PROBLEM %s: stock fails for a tolerated reason on %s, but %s fails differently (%s)\n' \
                        "${test_file}" "${base_variant}" "${patched_variant}" "${patched_status}"
                    show_log_tail "${build_directory}/${patched_variant}/logs/${test_file}.log"
                    problems=$((problems + 1))
                    continue
                fi
                printf '  PROBLEM %s: stock fails on %s (%s)\n' "${test_file}" \
                    "${base_variant}" "${base_status}"
                show_log_tail "${build_directory}/${base_variant}/logs/${test_file}.log"
                problems=$((problems + 1))
            elif [ "${patched_status}" != PASS ]; then
                printf '  PROBLEM %s: passes on %s, %s on %s\n' "${test_file}" \
                    "${base_variant}" "${patched_status}" "${patched_variant}"
                show_log_tail "${build_directory}/${patched_variant}/logs/${test_file}.log"
                problems=$((problems + 1))
            fi
        done
    done

    echo
    if [ "${ran}" -ne $((EXPECTED_FILE_COUNT * 4)) ]; then
        printf '  PROBLEM only %d of %d runs happened\n' "${ran}" $((EXPECTED_FILE_COUNT * 4))
        problems=$((problems + 1))
    fi
    printf '  not run: %s (returns at once in portable mode; it tests the stand-alone lua.c, which the extension does not ship)\n' \
        "${NOT_RUN_FILES}"

    if [ "${problems}" -ne 0 ]; then
        printf '%s: FAILED -- %d problem(s); stock passes %d of %d files, patched %d of %d\n' \
            "${PROGRAM_NAME}" "${problems}" "${passed_stock}" "${EXPECTED_FILE_COUNT}" \
            "${passed_patched}" "${EXPECTED_FILE_COUNT}"
        exit 1
    fi
    printf '%s: ok -- %d runs; stock passes %d of %d files that run, patched %d of %d, the same on both with internal assertions (main.lua not run)\n' \
        "${PROGRAM_NAME}" "${ran}" "${passed_stock}" "${EXPECTED_FILE_COUNT}" \
        "${passed_patched}" "${EXPECTED_FILE_COUNT}"
}

main "$@"
