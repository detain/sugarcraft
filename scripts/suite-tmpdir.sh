# shellcheck shell=bash
# Sourced by scripts/paratest.sh and scripts/parallel-tests.sh — not an entrypoint.
#
# Gives one test run a temporary directory of its own. When the script ends,
# also by a Ctrl-C or a TERM, it ends what is left of the run and removes the
# directory. Tests leave files behind (a candy-code run about 500 entries), and
# in the shared /tmp they stayed for good. Only a script that was killed
# outright leaves its directory, and that is one entry: sctest.XXXXXX.

RUN_TMP=""

# Makes the directory directly below the temporary directory in force, and
# exports it as TMPDIR. Call it only where the run is certain to start.
run_tmp_make() {
	local base=${TMPDIR:-/tmp}
	if [ ! -d "$base" ] || [ ! -w "$base" ]; then base=/tmp; fi
	base=$(cd "$base" && pwd) || return 1
	trap run_tmp_remove EXIT
	trap 'exit 129' HUP
	trap 'exit 130' INT
	trap 'exit 143' TERM
	RUN_TMP=$(mktemp -d "${base%/}/sctest.XXXXXX") || {
		RUN_TMP=""
		return 1
	}
	# The tests' sockets are up to 70 bytes long below it, and 107 is the most.
	if [ "${#RUN_TMP}" -gt 37 ]; then
		echo "$(basename "$0"): $RUN_TMP is long; tests that use sockets may fail, a shorter TMPDIR helps" >&2
	fi
	export TMPDIR="$RUN_TMP"
}

# Kills what is left of the run: every process of this user that was started
# with the directory, or one below it, as its TMPDIR (the suite's bootstrap
# hands on a sandbox in it). A signal to the process group is not enough, since
# candy-code starts commands and background sessions in sessions of their own.
# Without /proc it does nothing.
run_kill_all() {
	local file pid up entry found spare=" $$ " try
	case "$RUN_TMP" in */sctest.??????) ;; *) return 0 ;; esac
	up=$$
	while up=$(sed -n 's/^PPid:[[:space:]]*//p' "/proc/$up/status" 2>/dev/null) && [ "${up:-0}" -gt 0 ]; do
		spare="$spare$up "
	done
	# Killing can take turns: a process may start another one meanwhile.
	for try in 1 2 3 4 5; do
		found=0
		while IFS= read -r file; do
			pid=${file#/proc/}
			pid=${pid%/environ}
			case "$spare" in *" $pid "*) continue ;; esac
			[ -O "/proc/$pid" ] || continue
			while IFS= read -r -d '' entry; do
				case "$entry" in
				"TMPDIR=$RUN_TMP" | "TMPDIR=$RUN_TMP/"*)
					found=1
					kill -KILL "$pid" 2>/dev/null
					break
					;;
				esac
			done 2>/dev/null <"$file"
		done < <(grep -lsaF -- "TMPDIR=$RUN_TMP" /proc/[0-9]*/environ)
		[ "$found" = 1 ] || return 0
		sleep "0.$try"
	done
}

# The EXIT trap. It removes RUN_TMP and nothing else: rm does not follow the
# links in it, and a link in its place is left alone.
run_tmp_remove() {
	local status=$? try
	trap - EXIT
	trap '' INT TERM HUP
	[ -n "$RUN_TMP" ] || exit "$status"
	# What this function starts must not look like a part of the run.
	unset TMPDIR
	run_kill_all
	for try in 1 2 3 4 5; do
		if [ -L "$RUN_TMP" ] || [ ! -d "$RUN_TMP" ]; then break; fi
		if rm -rf -- "$RUN_TMP" 2>/dev/null; then break; fi
		# A directory a test took the permissions from keeps rm out.
		find "$RUN_TMP" -type d ! -perm -700 -exec chmod u+rwx {} \; 2>/dev/null
		sleep "0.$try"
	done
	if [ -e "$RUN_TMP" ] || [ -L "$RUN_TMP" ]; then
		echo "$(basename "$0"): could not remove $RUN_TMP" >&2
	fi
	exit "$status"
}
