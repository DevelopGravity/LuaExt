#!/usr/bin/env bash
#
# check-banned-idioms.sh -- refuse C idioms that are correct-looking and wrong.
#
# The same job as check-watchdog-purity.sh and check-linkage.sh: make a mistake
# unwritable rather than trusting everyone to remember it. Each entry below is a
# pattern that compiles cleanly, passes review, and fails somewhere expensive.
#
# ZVAL_ARR followed by an addref
# ------------------------------
# ZVAL_ARR(&z, ht) stamps the "refcounted" type flag onto a raw HashTable*
# UNCONDITIONALLY. If ht is one of PHP's shared immutable arrays -- most often
# zend_empty_array, which an empty Z_PARAM_ARRAY_HT hands you -- its refcount
# lives in read-only memory, so the next Z_ADDREF/Z_TRY_ADDREF SIGBUSes. The
# TRY_ prefix does not save you: the flag ZVAL_ARR just set is exactly what
# Z_REFCOUNTED_P tests.
#
# Use Z_PARAM_ARRAY_HT to receive and ZVAL_COPY to keep, which is what every
# call site in src/ already does. ZVAL_EMPTY_ARRAY exists for the empty case.
#
# XtOffsetOf
# ----------
# PHP 8.6 removed XtOffsetOf, so a source file using it compiles on 8.5 and
# stops compiling on 8.6. The standard offsetof (from <stddef.h>) does the same
# job on every supported PHP. Rules scan src/ and fuzz/.
#
# A line may opt out with a trailing
#     /* luaext-allow: <reason> */
# which is deliberately noisy: it survives review and shows up in a grep.

set -euo pipefail

cd "$(dirname "$0")/.."

readonly PROGRAM_NAME="${0##*/}"

status=0
header_printed=0

# Each rule is three fields separated by '~' (not '|', which appears inside the
# patterns themselves): extended-regex ~ short name ~ why it is banned.
readonly RULES=(
	'ZVAL_ARR[[:space:]]*[(]~ZVAL_ARR~stamps refcounted onto a possibly-immutable HashTable; receive with Z_PARAM_ARRAY_HT and keep with ZVAL_COPY'
	'XtOffsetOf~XtOffsetOf~PHP 8.6 removed XtOffsetOf, so this stops compiling there; use offsetof from <stddef.h>'
	'not implemented yet~unimplemented method~a declared method that throws is invisible to every documentation check, because the name resolves; either implement it or remove it from the stubs'
	'zend_hash_find_ptr[[:space:]]*[(][^)]*function_table~case-sensitive method lookup~a function_table is keyed LOWERCASE, so this resolves every single-word method and silently misses every camelCase one; use zend_hash_str_find_ptr_lc, which also hashes off the bytes instead of building a lowered copy to throw away'
	'ZVAL_STRINGL?[[:space:]]*[(][[:space:]]*&args\[~owned zval in a backend argument list~ZVAL_STRING(L) into an args[] array makes a copy THIS FRAME owns, and every backend call can raise; the raise longjmps past the dtor on the next line. A ranged file:write() leaked its whole payload that way, once per refused write, at whatever size the script chose. Use luaext_vfs_anchor_string() so Lua'"'"'s collector owns it, or ZVAL_STR to borrow one that already outlives the call'
)

for rule in "${RULES[@]}"; do
	pattern="${rule%%~*}"
	remainder="${rule#*~}"
	name="${remainder%%~*}"
	reason="${remainder#*~}"

	# Deliberately NOT 2>/dev/null. A malformed pattern must fail loudly: the
	# first draft of this script hid an unmatched '(' behind a discarded stderr
	# and cheerfully reported every file clean, which is precisely the class of
	# silent-pass bug the whole tools/check-*.sh family exists to prevent.
	set +e
	matches=$(grep -rnE --include='*.c' --include='*.h' -e "$pattern" src/ fuzz/)
	grep_status=$?
	set -e

	if [ "$grep_status" -gt 1 ]; then
		printf '%s: grep failed (status %d) for pattern: %s\n' \
			"${PROGRAM_NAME}" "$grep_status" "$pattern" >&2
		exit 2
	fi

	[ -n "$matches" ] || continue

	while IFS= read -r hit; do
		[ -n "$hit" ] || continue

		case "$hit" in
		*'luaext-allow:'*) continue ;;
		esac

		if [ "$header_printed" -eq 0 ]; then
			printf '%s: banned idiom(s) found.\n\n' "${PROGRAM_NAME}" >&2
			header_printed=1
		fi

		status=1
		printf '  %s\n      %s: %s\n' "$hit" "$name" "$reason" >&2
	done <<-EOF
		$matches
	EOF
done

# Two adoptions in one frame. luaext_vfs_anchor_adopt() releases the string it
# was HANDED on every refusal, but a frame owning TWO strings that adopts them
# one call at a time still owns the second while the first can raise -- the
# pair leak luaext_vfs_anchor_adopt_pair() exists to close. Two adoption calls
# within a few lines of each other are that mistake's shape. The implementing
# file is exempt: it defines the entry points side by side.
adopt_scan_files=()
for source_file in src/*.c; do
	[ "$source_file" = "src/luaext_vfs.c" ] && continue
	adopt_scan_files+=("$source_file")
done

adjacent_adopts=$(awk '
	/luaext_vfs_anchor_adopt(_pair)?[[:space:]]*\(/ {
		if (FILENAME == previous_file && FNR - previous_line <= 6) {
			printf "  %s:%d: a second adoption %d line(s) after the one at line %d\n", \
				FILENAME, FNR, FNR - previous_line, previous_line
		}
		previous_file = FILENAME
		previous_line = FNR
	}
' "${adopt_scan_files[@]}")

if [ -n "$adjacent_adopts" ]; then
	printf '%s: adjacent adoptions found.\n\n%s\n' "${PROGRAM_NAME}" "$adjacent_adopts" >&2
	printf '      adjacent adoptions: a frame that owns two strings hands BOTH to one\n' >&2
	printf '      luaext_vfs_anchor_adopt_pair() call; adopting one at a time leaves the\n' >&2
	printf '      second owned across the first one'"'"'s raise.\n' >&2
	status=1
fi

# One rule outside src/: the default `build` target in Makefile.dev must not
# reconfigure a tree that is already configured. Bare `make` reaches it through
# GNUmakefile from every context, including CI jobs that just configured with
# flags -- an unguarded ./configure there silently threw that configuration
# away (sanitizer legs built against the wrong PHP; debug legs built release).
# Named targets like reconfigure and build-debug exist to reconfigure and are
# exempt; only the default path is checked.
if grep -qv 'test -f Makefile' < <(awk '/^build:/{f=1;next} f&&/^[^\t]/{f=0} f' Makefile.dev |
	grep -E '\./configure'); then
	printf '%s: Makefile.dev'"'"'s build target runs ./configure without the\n' \
		"${PROGRAM_NAME}" >&2
	printf 'test -f Makefile guard, so a bare make discards existing configuration.\n' >&2
	status=1
fi

if [ "$status" -ne 0 ]; then
	printf '\nIf one is genuinely correct, mark that line:\n    /* luaext-allow: <reason> */\n' >&2
	exit 1
fi

echo "check-banned-idioms: ok -- no banned idioms in src/ or fuzz/"
