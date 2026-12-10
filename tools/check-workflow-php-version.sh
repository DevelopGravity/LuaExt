#!/usr/bin/env bash
#
# check-workflow-php-version.sh -- one list of PHP versions across every workflow.
#
# The extension supports a LIST of PHP versions, and every workflow that builds,
# installs or packages it has to cover all of them. ci.yml declares the list as
# LUAEXT_PHP_VERSIONS; that is the canonical declaration, and composer.json's
# "php" constraint is derived from it (each version as ~X.Y.0, joined by " || ").
#
# The list cannot be single-sourced for real. A workflow-level `env` is not
# visible across files, nor in `strategy.matrix` or in the `with:` of a
# reusable-workflow call, and `workflow_call` inputs need literals. So the
# versions are spelled out wherever a matrix needs them, and nothing would
# notice a bump that missed one -- which shows up as a release built against a
# PHP the CI legs never tested, or a PHP that quietly lost its CI coverage, on
# the one workflow that only runs when it is too late to find out. This asserts
# agreement instead, so the drift the duplication invites is caught at lint
# time. Strictly:
#
#   single pin    `php-version: '8.6'` must be a MEMBER of the list, and is
#                 allowed in exactly two places (the allow-list):
#                   - the tooling jobs of lint.yml, which pin the newest
#                     version because they only check files;
#                   - an include: entry under a matrix that also has the full
#                     php-version axis (below).
#                 Anywhere else -- a setup-php step, an input default, a matrix
#                 replaced by one pin -- it fails: that is a leg that stopped
#                 covering the list.
#   coverage      a matrix (`php-version: ['8.5', '8.6']`, flow or block form)
#                 or a `php-version-list: '8.5, 8.6'` must be the COMPLETE list:
#                 no version missing, none extra.
#   axis          a matrix whose include: entries carry php-version must also
#                 have the php-version axis. Without it, include semantics
#                 collapse the matrix to one job per entry.
#   exclude       no php-version may appear under an exclude: block.
#   php-src refs  every `php_src_ref: 'php-X.Y.Z'` (the sanitizer legs' pinned
#                 php-src tags) must be an immutable tag whose X.Y is in the
#                 list, must sit in the same include: entry as -- and match --
#                 that entry's php-version, and together they must cover the
#                 whole list.
#   composer.json "php" must be the constraint derived from the list.
#
# Anything interpolated (${{ ... }}) is already single-sourced and is skipped.
# Cosmetic occurrences -- comments, and step names -- are deliberately not
# checked. They mislead nobody into building the wrong thing.
#
# Usage: tools/check-workflow-php-version.sh

set -euo pipefail

cd "$(dirname "$0")/.."

readonly PROGRAM_NAME="${0##*/}"
readonly WORKFLOW_DIR=".github/workflows"
readonly CANONICAL_FILE="${WORKFLOW_DIR}/ci.yml"
readonly CANONICAL_KEY="LUAEXT_PHP_VERSIONS"
readonly COMPOSER_FILE="composer.json"
readonly TOOLING_WORKFLOW="${WORKFLOW_DIR}/lint.yml"

# One version per line, sorted and unique, from a free-form list: commas,
# spaces, brackets and quotes all separate or decorate items.
normalise_list() {
	tr -d "[]'\"" | tr ',' ' ' | tr -s ' ' '\n' | sed '/^$/d' | sort -u
}

# Whether $1 is one of the newline-separated versions in $canonical. A case
# match rather than `printf | grep -q`, which races under pipefail.
is_canonical() {
	case $'\n'"$canonical"$'\n' in
	*$'\n'"$1"$'\n'*) return 0 ;;
	*) return 1 ;;
	esac
}

fail() {
	printf '%s: %s\n' "$PROGRAM_NAME" "$1" >&2
	status=1
}

canonical_raw=$(
	awk -v key="$CANONICAL_KEY" '
		$1 == key ":" {
			value = $0
			sub(/^[^:]*:[[:space:]]*/, "", value)
			sub(/[[:space:]]+#.*$/, "", value)
			print value
			exit
		}
	' "$CANONICAL_FILE"
)

canonical=$(printf '%s\n' "$canonical_raw" | normalise_list)

if [ -z "$canonical" ]; then
	printf '%s: no %s in %s -- the canonical list has moved or been renamed.\n' \
		"$PROGRAM_NAME" "$CANONICAL_KEY" "$CANONICAL_FILE" >&2
	exit 2
fi

canonical_display=$(printf '%s\n' "$canonical" | paste -sd ' ' -)
echo "check-workflow-php-version: canonical ${CANONICAL_KEY} = ${canonical_display}"

# Every PHP version a workflow actually acts on, one record per occurrence:
#
#   file:line:kind:item item ...
#
# kind is `single` (a pin in a matrix include entry), `pin` (any other single
# literal), `set` (a matrix or a list, which must be the whole list), `ref` (a
# php-src tag) or `fail` (a structural problem found while parsing). Shapes:
#
#   php-version: '8.6'             single or pin
#   php-version: ['8.5', '8.6']    set      (flow matrix)
#   php-version:                   set      (block matrix, items below)
#     - '8.5'
#   php-version-list: '8.5, 8.6'   set      (php/php-windows-builder)
#   php-version:                   single   (a workflow_call input's default)
#     default: '8.6'
#   php_src_ref: 'php-8.6.0'       ref
findings=$(
	awk '
		function normalise(raw,    value) {
			value = raw
			sub(/^[^:]*:[[:space:]]*/, "", value)
			gsub(/[[:space:]]+$/, "", value)
			return value
		}

		function emit(kind, items) {
			if (items ~ /\$\{\{/ || items == "") { return }
			gsub(/[\[\]'"'"'"]/, "", items)
			gsub(/[[:space:]]*,[[:space:]]*/, " ", items)
			gsub(/^[[:space:]]+|[[:space:]]+$/, "", items)
			printf "%s:%d:%s:%s\n", last_file, record_line, kind, items
		}

		# A block matrix is emitted once it ends, with every item it collected.
		function flush_block() {
			if (in_block && block_items != "") {
				emit("set", block_items)
			} else if (in_block && !block_seen && !block_input) {
				# A matrix key with nothing recognisable under it: say so
				# rather than pass. (A workflow_call input with no default
				# is fine -- it has no version of its own to check.)
				emit("set", "none")
			}
			in_block = 0
			block_seen = 0
			block_input = 0
			block_items = ""
		}

		function report(message) {
			printf "%s:%d:fail:%s\n", last_file, last_line, message
		}

		# One include entry ends: its php_src_ref must be a tag of THAT entry'"'"'s
		# php-version, or swapping two refs would pass as a set.
		function flush_entry(    ref_series, parts) {
			if (entry_ref != "") {
				if (entry_version == "") {
					report("include entry has a php_src_ref but no php-version")
				} else {
					split(entry_ref, parts, ".")
					ref_series = parts[1] "." parts[2]
					sub(/^php-/, "", ref_series)
					if (ref_series != entry_version) {
						report("include entry pairs php-version " entry_version " with php_src_ref " entry_ref)
					}
				}
			}
			entry_ref = ""
			entry_version = ""
		}

		function end_section() {
			flush_entry()
			section = ""
		}

		# A matrix whose include entries carry php-version but which has no
		# php-version axis would collapse, under include semantics, to one job
		# per entry -- losing every combination the axis was multiplying.
		function end_matrix() {
			if (in_matrix && include_pins && !matrix_axis) {
				printf "%s:%d:fail:matrix has php-version include entries but no php-version axis\n", last_file, matrix_line
			}
			in_matrix = 0
			include_pins = 0
			matrix_axis = 0
		}

		# Whatever the previous file left open is closed under that files name;
		# last_file and last_line are what every report below is attributed to.
		FNR == 1 { flush_block(); end_section(); end_matrix() }
		{ last_file = FILENAME; last_line = FNR }

		{
			line = $0
			sub(/#.*$/, "", line)
			indent = match(line, /[^[:space:]]/) - 1
		}

		# Structure tracking, on every non-blank line: which matrix we are in,
		# and whether inside its include: or exclude: list.
		line ~ /[^[:space:]]/ {
			if (section != "" && (indent < section_indent ||
					(indent == section_indent && line !~ /^[[:space:]]*-/))) {
				end_section()
			}
			if (in_matrix && indent <= matrix_indent) {
				end_matrix()
			}
			if (line ~ /^[[:space:]]*matrix:[[:space:]]*$/) {
				in_matrix = 1
				matrix_indent = indent
				matrix_line = FNR
			} else if (in_matrix && section == "" && line ~ /^[[:space:]]*(include|exclude):[[:space:]]*$/) {
				section = line
				sub(/^[[:space:]]*/, "", section)
				sub(/:.*$/, "", section)
				section_indent = indent
				item_indent = -1
			}
			if (section != "" && line ~ /^[[:space:]]*-[[:space:]]/) {
				if (item_indent < 0) { item_indent = indent }
				if (indent == item_indent) { flush_entry() }
			}
		}

		# Nothing about the PHP version may be excluded: it would silently
		# shrink the very list this script holds every matrix to.
		section == "exclude" && line ~ /php-version|php_src_ref/ {
			report("a PHP version under exclude: -- every supported version must run everywhere")
			next
		}

		# A line at or outside the key indent closes a block, unless it is a
		# nested default or a sequence item that belongs to it.
		in_block && line ~ /[^[:space:]]/ && indent <= block_indent {
			flush_block()
		}

		in_block && line ~ /^[[:space:]]*-[[:space:]]*[^[:space:]]/ {
			item = line
			sub(/^[[:space:]]*-[[:space:]]*/, "", item)
			gsub(/[[:space:]]+$/, "", item)
			block_items = block_items " " item
			block_seen = 1
			next
		}

		in_block && line ~ /^[[:space:]]*(type|description|required):/ {
			block_input = 1
			next
		}

		in_block && line ~ /^[[:space:]]*default:[[:space:]]*[^[:space:]]/ {
			record_line = FNR
			emit("single", normalise(line))
			block_seen = 1
			next
		}

		# php-version-list is always a set; php-version is a single pin unless
		# it is a flow sequence.
		line ~ /^[[:space:]-]*php-version-list:[[:space:]]*[^[:space:]]/ {
			record_line = FNR
			emit("set", normalise(line))
			next
		}

		line ~ /^[[:space:]-]*php-version:[[:space:]]*[^[:space:]]/ {
			record_line = FNR
			value = normalise(line)
			if (value ~ /^\[/ || value ~ /\$\{\{/) {
				if (in_matrix && section == "") { matrix_axis = 1 }
				emit("set", value)
			} else if (section == "include") {
				# A pin in an include entry is fine only under a matrix that
				# has the full axis; end_matrix() checks that.
				entry_version = value
				gsub(/['"'"'"]/, "", entry_version)
				include_pins = 1
				emit("single", value)
			} else {
				emit("pin", value)
			}
			next
		}

		# A bare key opens a block: a matrix (items follow) or a workflow_call
		# input (a default follows). Record the key indent so siblings of the
		# default, such as description and type, do not end it early.
		line ~ /^[[:space:]-]*php-version(-list)?:[[:space:]]*$/ {
			flush_block()
			in_block = 1
			block_indent = indent
			record_line = FNR
			if (in_matrix && section == "") { matrix_axis = 1 }
			next
		}

		line ~ /^[[:space:]-]*php_src_ref:[[:space:]]*[^[:space:]]/ {
			record_line = FNR
			value = normalise(line)
			if (section == "include") {
				entry_ref = value
				gsub(/['"'"'"]/, "", entry_ref)
			} else {
				report("php_src_ref outside a matrix include entry")
			}
			emit("ref", value)
			next
		}

		END { flush_block(); end_section(); end_matrix() }
	' "$WORKFLOW_DIR"/*.yml
)

status=0
checked=0
ref_versions=""

while IFS= read -r finding; do
	[ -n "$finding" ] || continue

	location="${finding%%:*}"
	remainder="${finding#*:}"
	location="${location}:${remainder%%:*}"
	remainder="${remainder#*:}"
	kind="${remainder%%:*}"
	items="${remainder#*:}"
	checked=$((checked + 1))

	case "$kind" in
	fail)
		fail "${location} ${items}"
		;;
	pin)
		# A literal single version is allowed only in the tooling jobs of
		# lint.yml. Anywhere else it is a matrix or input that stopped
		# covering the list.
		if [ "${location%%:*}" != "$TOOLING_WORKFLOW" ]; then
			fail "${location} pins a single PHP version (${items}) outside ${TOOLING_WORKFLOW}; use a matrix over every supported version"
		fi
		for item in $items; do
			if ! is_canonical "$item"; then
				fail "${location} pins PHP ${item}, which is not in ${CANONICAL_KEY} (${canonical_display})"
			fi
		done
		;;
	single)
		for item in $items; do
			if ! is_canonical "$item"; then
				fail "${location} pins PHP ${item}, which is not in ${CANONICAL_KEY} (${canonical_display})"
			fi
		done
		;;
	set)
		found=$(printf '%s\n' "$items" | normalise_list)
		if [ "$found" != "$canonical" ]; then
			found_display=$(printf '%s\n' "$found" | paste -sd ' ' -)
			fail "${location} lists PHP ${found_display}, but ${CANONICAL_KEY} is ${canonical_display}"
		fi
		;;
	ref)
		if [[ ! "$items" =~ ^php-([0-9]+\.[0-9]+)\.[0-9]+$ ]]; then
			fail "${location} php-src ref '${items}' is not an immutable php-X.Y.Z tag"
			continue
		fi
		ref_version="${BASH_REMATCH[1]}"
		if ! is_canonical "$ref_version"; then
			fail "${location} php-src ref '${items}' is PHP ${ref_version}, which is not in ${CANONICAL_KEY} (${canonical_display})"
		fi
		ref_versions="${ref_versions}${ref_version}"$'\n'
		;;
	esac
done <<-EOF
	$findings
EOF

if [ "$checked" -eq 0 ]; then
	printf '%s: found no php-version literals at all -- the extractor has gone stale.\n' \
		"$PROGRAM_NAME" >&2
	exit 2
fi

# The sanitizer legs build php-src from source, so each supported version needs
# a pinned tag of its own; the per-ref check above cannot see a missing one.
covered=$(printf '%s' "$ref_versions" | sed '/^$/d' | sort -u)
if [ "$covered" != "$canonical" ]; then
	covered_display=$(printf '%s\n' "$covered" | paste -sd ' ' -)
	fail "the php_src_ref pins cover PHP ${covered_display:-nothing}, but ${CANONICAL_KEY} is ${canonical_display}"
fi

# composer.json is what PIE honours, so a list the workflows test but the
# manifest does not allow (or the reverse) is a release nobody tested.
expected_constraint=$(printf '%s\n' "$canonical" | sed 's/.*/~&.0/' | paste -sd '|' - | sed 's/|/ || /g')
actual_constraint=$(
	awk -F'"' '/^[[:space:]]*"php":[[:space:]]*"/ { print $4; exit }' "$COMPOSER_FILE"
)
if [ "$actual_constraint" != "$expected_constraint" ]; then
	fail "${COMPOSER_FILE} requires php '${actual_constraint}', but ${CANONICAL_KEY} derives '${expected_constraint}'"
fi

if [ "$status" -ne 0 ]; then
	printf '\nChange every workflow, and composer.json, together, or the release builds\nagainst a PHP the CI legs never tested.\n' >&2
	exit 1
fi

echo "check-workflow-php-version: ok -- ${checked} occurrence(s), all within ${canonical_display}; composer.json '${expected_constraint}'"
