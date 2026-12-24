#!/usr/bin/env bash
#
# check-valgrind-results.sh -- decide whether a `run-tests.php -m` run is clean.
#
# Usage: tools/check-valgrind-results.sh <results-file>
#   <results-file> is what `run-tests.php -W` wrote: one "RESULT<TAB>test" per line.
#
# The valgrind leg exists to find memory errors. memcheck also slows every test
# 20-50x, so a different handful of tests trips a CPU or wall-clock limit on each
# run and prints something other than its expected output. That says nothing about
# memory, and the build matrix and sanitizer legs already hold every test to its
# output at normal speed. So this fails on:
#
#   - LEAKED: memcheck reported something (run-tests uses the one word for every
#     memcheck finding, and prefers it over FAILED when a test has both)
#   - BORKED: the test never ran properly
#   - a test process killed by a crash signal
#   - a run that is incomplete, or in which nothing passed
#
# and lists output mismatches (FAILED) as warnings without failing.

set -euo pipefail

readonly RESULTS_FILE="${1:?usage: check-valgrind-results.sh <results-file>}"

fail() {
	echo "::error::check-valgrind-results: $*" >&2
	status=1
}

status=0

if [ ! -s "$RESULTS_FILE" ]; then
	fail "no results in ${RESULTS_FILE}: run-tests.php did not finish"
	exit 1
fi

count() {
	awk -F'\t' -v wanted="$1" '$1 == wanted { total++ } END { print total + 0 }' "$RESULTS_FILE"
}

list() {
	awk -F'\t' -v wanted="$1" '$1 == wanted { print "  " $2 }' "$RESULTS_FILE"
}

expected="$(find tests -type f -name '*.phpt' | wc -l | tr -d ' ')"
recorded="$(cut -f 2 "$RESULTS_FILE" | sort -u | wc -l | tr -d ' ')"

if [ "$recorded" -lt "$expected" ]; then
	fail "only ${recorded} of ${expected} tests have a result: the run is incomplete"
fi

if [ "$(count PASSED)" -eq 0 ]; then
	fail "no test passed, so this run proves nothing"
fi

for result in LEAKED BORKED; do
	if [ "$(count "$result")" -gt 0 ]; then
		fail "$(count "$result") test(s) ${result}:"
		list "$result" >&2
	fi
done

# run-tests.php appends "Termsig=N" to the output of a test whose process died on
# a signal: SIGILL, SIGTRAP, SIGABRT, SIGBUS, SIGFPE or SIGSEGV here. A timeout
# kill is not a crash.
crashed="$(find tests -type f -name '*.out' -exec grep -lE '^Termsig=(4|5|6|7|8|11)$' {} + || true)"
if [ -n "$crashed" ]; then
	fail "test process(es) crashed:"
	echo "$crashed" >&2
fi

if [ "$(count FAILED)" -gt 0 ]; then
	echo "::warning::$(count FAILED) test(s) printed unexpected output under memcheck, with no memory error reported. Not a failure of this leg; see tools/check-valgrind-results.sh."
	list FAILED
fi

if [ "$status" -eq 0 ]; then
	echo "check-valgrind-results: ok -- ${recorded} results, $(count PASSED) passed, no memory errors or crashes"
fi

exit "$status"
