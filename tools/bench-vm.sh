#!/usr/bin/env bash
#
# What the vendored patches cost, measured against stock Lua 5.5.1.
#
# Builds third_party/lua-5.5.1/src/ TWICE from the same files, the same
# compiler and the same flags, differing only in LUAEXT_LUA_HOOKS:
#
#   0  every patch compiles out -- this is upstream 5.5.1, byte for byte
#   1  the interpreter luaext actually ships
#
# so the number it prints is the patches and nothing else. Timing a system
# `lua` binary instead would measure that distribution's compiler flags at
# least as much as it measured us.
#
# Usage:
#   tools/bench-vm.sh [runs]        # default 5, best-of
#   tools/bench-vm.sh --build-only  # build all three interpreters, run nothing
#
# --build-only is what `make check` runs: a few seconds, offline, and it fails
# when the benchmark no longer links against the patched interpreter.
#
# This measures the INTERPRETER only: no PHP boundary, no conversion, no
# callback bridge, no watchdog thread. That is deliberate -- it is the only
# figure comparable to a Lua author's own benchmark, and the only one worth
# quoting as "what the sandbox costs to run Lua".

set -euo pipefail

runs=5
build_only=0
case "${1:-}" in
	--build-only) build_only=1 ;;
	"") ;;
	-*)
		echo "bench-vm: unknown option '$1' (usage: bench-vm.sh [runs | --build-only])" >&2
		exit 2
		;;
	*) runs="$1" ;;
esac
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
src="$root/third_party/lua-5.5.1/src"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

for required in bench/vm-bench.c bench/hook-stubs.c third_party/lua-5.5.1/SOURCES; do
	if [ ! -f "$root/$required" ]; then
		echo "bench-vm: $required is missing" >&2
		exit 1
	fi
done

# CC may carry arguments ("ccache cc", "cc -O1"): split it into words.
read -r -a cc <<<"${CC:-cc}"
if [ "${#cc[@]}" -eq 0 ]; then
	cc=(cc)
fi
if ! command -v "${cc[0]}" >/dev/null 2>&1; then
	echo "bench-vm: no C compiler found ('${cc[0]}'); install one or set CC" >&2
	exit 1
fi

# Every translation unit the manifest lists, minus nothing: the same set the
# extension links, so the interpreter under test is the interpreter that ships.
# (A read loop, not mapfile: macOS ships bash 3.2.)
sources=()
while IFS= read -r source_name; do
	sources+=("$source_name")
done < <(grep -vE '^[[:space:]]*(#|$)' "$root/third_party/lua-5.5.1/SOURCES")
if [ "${#sources[@]}" -eq 0 ]; then
	echo "bench-vm: SOURCES lists no files" >&2
	exit 1
fi

# -O2 because that is what a release build of the extension uses; a -O0
# comparison would flatter the patched build by drowning it in dispatch cost.
flags=(-O2 -std=gnu11 -w -I"$src")

build() {
	local hooks="$1"
	local hook_mode="$2"
	local out="$3"
	# Declared separately: bash expands the whole `local` line before assigning,
	# so a later name referring to an earlier one on the same line reads empty.
	local object_dir="$work/obj$hooks$hook_mode"
	local objects=()
	local defines=(-DLUAEXT_LUA_HOOKS="$hooks" -DLUAEXT_BENCH_HOOK="$hook_mode")

	mkdir -p "$object_dir"

	for file in "${sources[@]}"; do
		"${cc[@]}" "${flags[@]}" "${defines[@]}" \
			-c "$src/$file" -o "$object_dir/${file%.c}.o"
		objects+=("$object_dir/${file%.c}.o")
	done

	# The stubs go in with the benchmark: every host function the patched
	# interpreter calls, shared with tools/check-lua-suite.sh.
	for harness in vm-bench hook-stubs; do
		"${cc[@]}" "${flags[@]}" "${defines[@]}" \
			-c "$root/bench/$harness.c" -o "$object_dir/$harness.o"
		objects+=("$object_dir/$harness.o")
	done

	"${cc[@]}" "${objects[@]}" -lm -o "$out"
}

echo "building stock lua 5.5.1 (no patches, no hook) ..." >&2
build 0 0 "$work/bench-stock"
echo "building the shipped interpreter (back-edge and call checks, no hook) ..." >&2
build 1 0 "$work/bench-luaext"
echo "building the rejected design (count hook armed) ..." >&2
build 0 1 "$work/bench-hooked"

if [ "$build_only" -eq 1 ]; then
	for built in bench-stock bench-luaext bench-hooked; do
		if [ ! -x "$work/$built" ]; then
			echo "bench-vm: $built was not built" >&2
			exit 1
		fi
	done
	echo "bench-vm: all three interpreters build and link" >&2
	exit 0
fi

echo "running, best of $runs ..." >&2
"$work/bench-stock" "$runs" > "$work/stock.tsv"
"$work/bench-luaext" "$runs" > "$work/luaext.tsv"
"$work/bench-hooked" "$runs" > "$work/hooked.tsv"

printf '\n%-22s %9s %9s %7s %9s %7s\n' \
	"benchmark" "stock" "shipped" "vs" "hooked" "vs"
printf '%-22s %9s %9s %7s %9s %7s\n' \
	"----------------------" "---------" "---------" "-------" "---------" "-------"

# join(1) needs both inputs sorted on the join field, in the collation it runs
# under: with an unsorted side it drops or refuses lines. Sorting under
# LC_ALL=C on both sides makes the join well defined; the rows are then put
# back in the order the benchmarks ran in (stock.tsv's order).
sorted_by_name() {
	LC_ALL=C sort -t$'\t' -k1,1 "$1"
}

LC_ALL=C join -t$'\t' <(sorted_by_name "$work/stock.tsv") <(sorted_by_name "$work/luaext.tsv") |
	LC_ALL=C join -t$'\t' - <(sorted_by_name "$work/hooked.tsv") |
	awk -F'\t' -v OFS='\t' 'NR == FNR { position[$1] = FNR; next } { print position[$1], $0 }' \
		"$work/stock.tsv" - |
	sort -t$'\t' -n -k1,1 |
	cut -f2- |
	awk -F'\t' '
		{
			stock = $2 + 0; ours = $3 + 0; hooked = $4 + 0
			r_ours = (stock > 0) ? ours / stock : 0
			r_hook = (stock > 0) ? hooked / stock : 0
			printf "%-22s %8.4fs %8.4fs %6.2fx %8.4fs %6.2fx\n", $1, stock, ours, r_ours, hooked, r_hook
			t_stock += stock; t_ours += ours; t_hook += hooked
			if (r_ours > worst) { worst = r_ours; worst_name = $1 }
		}
		END {
			printf "%-22s %9s %9s %7s %9s %7s\n", \
				"----------------------", "---------", "---------", "-------", "---------", "-------"
			printf "%-22s %8.4fs %8.4fs %6.2fx %8.4fs %6.2fx\n", \
				"total", t_stock, t_ours, t_ours / t_stock, t_hook, t_hook / t_stock
			printf "\nshipped worst case: %s at %.2fx\n", worst_name, worst
		}
	'

cat <<'NOTE'

Three interpreters, one source tree, one compiler, one run:

  stock    third_party/lua-5.5.1 with LUAEXT_LUA_HOOKS=0 -- upstream, byte
           for byte, since every patch is guarded by that macro
  shipped  what luaext actually ships: the interrupt check compiled into the
           four back edges a loop can close through and the entry of every
           Lua function call
  hooked   the design this replaced: a LUA_MASKCOUNT hook, whose body here does
           nothing at all

The gap between "shipped" and "hooked" is the whole reason for the lvm.c patch.
It is not the hook BODY -- that body is empty. Any non-zero hookmask sets
ci->u.l.trap, and a set trap makes vmfetch call luaG_traceexec once per
INSTRUCTION. Raising the hook count does not help, because the count throttles
the body and not the call.

None of this includes the PHP boundary, conversion, or the callback bridge.
This is the interpreter alone -- the only figure comparable to a Lua author's
own benchmark.
NOTE
