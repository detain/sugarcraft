#!/usr/bin/env bash
# Sharded parallel PHPUnit runner for any lib's suite (default: candy-code).
#
# Usage:
#   scripts/parallel-tests.sh [K] [--junit <xml>] [--durations <tsv>]
#                             [--lib <slug>] [--against-json <suite-figure.json>]
#                             [--out <dir>] [--timeout <secs>] [--manifest] [--clover]
#
#   K            shard count (default: min(nproc, 24) — re-swept 2026-10-18 on
#                a 64-core box: K=24 is the measured optimum for the heavy
#                candy-code suite (median 102.5s vs 185s at the old K=8 cap)
#                and within noise of light-lib optima (candy-top peaks at
#                K=16, K=24 costs it ~0.05s). The wall is bound by the
#                slowest single test file, not by K — see "Measured
#                discipline" below.)
#                CI pins K=min(nproc,4) explicitly — its GitHub-hosted
#                ubuntu-latest runners are 2-4 vCPU and must not be
#                oversubscribed.)
#   --lib        lib directory slug of the suite to shard (default: candy-code).
#                Launches <slug>/vendor/bin/phpunit with -c <slug>/phpunit.xml and
#                refuses to start if either file is missing. Shard lists stay
#                repo-root-relative (<slug>/tests/...) — the shape the committed
#                scripts/parallel-tests-durations.tsv carries and the shape the
#                junit-derived fallbacks strip to.
#   --junit      baseline JUnit XML from a serial run — the duration source for
#                the LPT manifest, and the conservation reference. Without it,
#                --durations, or a previous <out>/durations.tsv, there is no
#                duration source and the run refuses to start.
#   --durations  explicit per-file durations TSV (e.g. the committed
#                scripts/parallel-tests-durations.tsv). Lets CI shard WITHOUT
#                a serial baseline run. Takes effect only when --junit is
#                absent; <out>/durations.tsv from a prior --junit run still
#                wins over nothing, exactly as before.
#                REGENERATION when tests are added/moved: run once with
#                `--junit <serial-baseline.xml> --out <dir>`, then
#                `cp <dir>/durations.tsv scripts/parallel-tests-durations.tsv`
#                and re-pin suite-figure.json — conservation pins both to the
#                same live enumeration; an unrefreshed TSV goes RED by design.
#   --against-json  conservation reference is a pinned suite-figure.json
#                (tests/assertions/failures/skipped) instead of a baseline
#                junit. This is the fail-closed CI shape: a test file present
#                in the tree but absent from the durations manifest silently
#                runs nowhere, its tests never enter the shard sums, and the
#                pinned figure (re-derived LIVE by
#                ReadmeSuiteFigureDriftTest::testArtifactIsNotStaleAgainstTheLiveEnumeration
#                at every merge) then refuses the shortfall.
#   --out        run directory (default: ${TMPDIR:-/tmp}/parallel-tests)
#   --timeout    per-shard wall guard in seconds (default: 900, via timeout(1))
#   --manifest   (re)generate the deterministic LPT manifests, run nothing
#   --clover     each shard additionally writes --coverage-clover <out>/clover-<i>.xml
#                (E691 — the sharded candy-code coverage job). Default OFF: shard
#                argv stays byte-identical to a plain run. Merge the reports after:
#                  php scripts/merge-clover.php <out> <K> <dest.xml>
#                Resume caveat: done-<i> markers are clover-agnostic — a shard marked
#                done by an earlier NON-clover run of the same --out dir produces no
#                clover file, and merge-clover.php fails closed on exactly that.
#                CI always starts from a fresh --out.
#
# Measured discipline (probe lane P @round-62 base, re-validated at b2790b1a2):
#  * Bucketing: longest-processing-time (LPT) over per-file durations extracted
#    from the baseline junit. Deterministic: same input => byte-identical
#    manifests, so a resumed run rebuilds the same plan (done-markers).
#  * Per shard: own --cache-directory, explicit file args, same -c config,
#    </dev/null, --colors=never, no coverage unless --clover opts in (E691),
#    and CANDY_CODE_MCP_DISABLE=1 as a command prefix on the phpunit launch
#    (E737 — shards run at the checkout root, where an operator's own trusted
#    `.mcp.json` must not let the suite spawn its servers; serial launches do
#    not go through this script and keep the default-on behavior). The gate is
#    prefixed for every --lib suite: only candy-code's Bootstrap reads the
#    variable, so it is inert for all other libs. Each shard re-runs
#    tests/bootstrap.php in its own process (TMPDIR sandbox, loop pin, stdin
#    pin, HOME handling are all per-process).
#  * The shards share one temporary directory of this run's own directly below
#    the caller's TMPDIR (sctest.XXXXXX). When the script ends, whatever the
#    way, it goes, and so does every process still using it
#    (scripts/suite-tmpdir.sh). --out is not in it.
#  * CRITICAL RUNNER REQUIREMENT (measured 2026-09-10): do NOT wrap shards in
#    `setsid -w` — util-linux 2.39.3 setsid dies with SIGHUP/rc=129 after
#    ~90s when sibling shards run concurrently (killed 2/4 shards in run-k4;
#    the identical command runs green WITHOUT setsid).
#  * CTTY caveat: a runner WITHOUT a controlling terminal (CI steps, pipes)
#    falls to the documented 60x200 TuiRenderer size default. A runner WITH a
#    ctty (dev tty, PTY sessions) previously hit the E655 ambient-size
#    fragility (CompactModelSummaryTest + MouseModalGuardTest); lane-G's
#    size-pin (d8efb147b) landed on master 2026-09-10, so both shapes are now
#    safe — keep the pin intact.
#  * Conservation is asserted from per-shard junit roots vs the baseline junit
#    root (tests/assertions/errors/failures/skipped) in a final table.
#  * MEASURED K-SCALING (re-swept 2026-10-18 on a 64-core box, tree
#    @15f197607, 23,434-test era; 2 runs per K, all CONSERVATION PASS):
#    candy-code medians K=8 185.0s, K=16 108.5s, K=24 102.5s, K=32 105.5s —
#    the wall is floor-bound by the slowest single test file (KeyHelpTest
#    ~108.6s recorded duration; actual shard runs land slightly under), not
#    by shard count. Light suites cross over sooner: candy-top (2,117T)
#    medians K=8 3.44s, K=16 2.585s (optimum), K=24 2.635s, K=32 2.675s —
#    every K>=16 still beats 8. The old default min(nproc, 8) dated from the
#    11,566-test tree @56501908d ("beyond K=8 contention outpaces the
#    gains"); that claim is REFUTED here — K=8 measured the worst of every K
#    tested. Hence the local default min(nproc, 24); CI stays at
#    K=min(nproc, 4) because its runners are 2-4 vCPU.
set -u

usage() {
	# Sentinel-bounded: print the header comment block itself (line 2 up to
	# the first non-comment line) — no hardcoded end line number to rot when
	# the tuning notes above grow.
	awk 'NR>1 && /^#/ {sub(/^# ?/, ""); print; next} NR>1 {exit}' "$0"
}

REPO=$(git rev-parse --show-toplevel 2>/dev/null) || {
	echo "parallel-tests: not inside a git repository" >&2
	exit 1
}
# shellcheck source=scripts/suite-tmpdir.sh
. "$REPO/scripts/suite-tmpdir.sh"

K=$(nproc)
if [ "$K" -gt 24 ]; then K=24; fi
LIB=candy-code
OUT="${TMPDIR:-/tmp}/parallel-tests"
BASE_JUNIT=""
DURATIONS=""
AGAINST_JSON=""
CLOVER=""
SHARD_TIMEOUT=900
MODE=run

while [ $# -gt 0 ]; do
	case "$1" in
	--junit)
		BASE_JUNIT=${2:?--junit needs a file}
		shift 2
		;;
	--durations)
		DURATIONS=${2:?--durations needs a file}
		shift 2
		;;
	--against-json)
		AGAINST_JSON=${2:?--against-json needs a file}
		shift 2
		;;
	--lib)
		LIB=${2:?--lib needs a slug}
		shift 2
		;;
	--out)
		OUT=${2:?--out needs a directory}
		shift 2
		;;
	--timeout)
		SHARD_TIMEOUT=${2:?--timeout needs seconds}
		shift 2
		;;
	--manifest)
		MODE=--manifest
		shift
		;;
	--clover)
		CLOVER=1
		shift
		;;
	-h | --help)
		usage
		exit 0
		;;
	'' | *[!0-9]*)
		echo "parallel-tests: unknown argument: $1" >&2
		usage >&2
		exit 1
		;;
	*)
		K=$1
		shift
		;;
	esac
done

case "$LIB" in
'' | .* | */* | *[!A-Za-z0-9._-]*)
	# Slug whitelist closes the `;$()`-space accept class before the
	# intentional unquoted $PHPUNIT expansion further down.
	echo "parallel-tests: --lib must be a plain lib directory slug: $LIB" >&2
	exit 1
	;;
esac
[ -f "$REPO/$LIB/vendor/bin/phpunit" ] || {
	echo "parallel-tests: missing $LIB/vendor/bin/phpunit — install/refresh the lib's vendor first" >&2
	exit 1
}
[ -f "$REPO/$LIB/phpunit.xml" ] || {
	echo "parallel-tests: missing $LIB/phpunit.xml" >&2
	exit 1
}

DUR=$OUT/durations.tsv
if [ -n "$BASE_JUNIT" ]; then
	[ -s "$BASE_JUNIT" ] || {
		echo "parallel-tests: missing junit: $BASE_JUNIT" >&2
		exit 1
	}
	SOURCE="$BASE_JUNIT"
elif [ -n "$DURATIONS" ]; then
	[ -s "$DURATIONS" ] || {
		echo "parallel-tests: missing durations: $DURATIONS" >&2
		exit 1
	}
	SOURCE="$DURATIONS"
elif [ -s "$DUR" ]; then
	SOURCE="$DUR"
else
	echo "parallel-tests: no durations yet — pass --junit <xml> once to measure, or --durations <tsv> (see --help)" >&2
	exit 1
fi
[ -z "$AGAINST_JSON" ] || [ -s "$AGAINST_JSON" ] || {
	echo "parallel-tests: missing suite-figure json: $AGAINST_JSON" >&2
	exit 1
}

mkdir -p "$OUT"
php "$REPO/scripts/parallel-tests-make-shards.php" "$SOURCE" "$K" "$OUT" "$LIB" || exit 1
if [ "$MODE" = --manifest ]; then
	cat "$OUT/plan-k$K.tsv"
	exit 0
fi

cd "$REPO" || exit 1
PHPUNIT="php $LIB/vendor/bin/phpunit"
CONFIG="$LIB/phpunit.xml"
if [ -n "$CLOVER" ]; then
	# A coverage shard is one long process that keeps, for every line, the id
	# of each test that covered it: on CI a quarter of candy-code outgrew the
	# 1G the config allows, and PHP ended the shard a third of the way in. The
	# limit catches runaway tests, so only coverage shards get a higher one. A
	# config's <ini> beats `php -d`, hence a copy with absolute paths.
	CONFIG="$OUT/phpunit-clover.xml"
	php "$REPO/scripts/paratest-lpt-config.php" "$REPO/$LIB" none "$CONFIG" >"$OUT/clover-config.log" 2>&1 || {
		cat "$OUT/clover-config.log" >&2
		exit 1
	}
	sed -i 's/<ini name="memory_limit" value="1G"/<ini name="memory_limit" value="3G"/' "$CONFIG"
fi
declare -a PIDS
run_tmp_make || exit 1
START=$(date -u +%s)

for i in $(seq 0 $((K - 1))); do
	[ -s "$OUT/shard-$i.list" ] || continue
	if [ -f "$OUT/done-$i" ]; then
		echo "shard $i: DONE (skipped, resumable)"
		PIDS[$i]=""
		continue
	fi
	mapfile -t FILES <"$OUT/shard-$i.list"
	COV_ARGS=()
	if [ -n "$CLOVER" ]; then
		COV_ARGS=(--coverage-clover "$OUT/clover-$i.xml")
	fi
	(
		s=$SECONDS
		# E737: the shard launch is the ONE place this run silences project
		# MCP. Shards execute at the checkout root (the `cd "$REPO"` above),
		# where an operator's own trusted `.mcp.json` is live, and any test
		# that walks the MCP launch funnel would otherwise SPAWN those servers
		# as a side effect of the suite. The assignment is a command prefix —
		# scoped to phpunit and its children only, never exported into this
		# shell — and it is set for shards ONLY: a serial run launched
		# directly (`vendor/bin/phpunit`) keeps the documented default-on
		# behavior, exactly as an operator's interactive launch does.
		CANDY_CODE_MCP_DISABLE=1 timeout "$SHARD_TIMEOUT" $PHPUNIT -c "$CONFIG" --colors=never \
			--cache-directory "$OUT/cache-k$K-$i" \
			--log-junit "$OUT/junit-$i.xml" \
			"${COV_ARGS[@]}" \
			"${FILES[@]}" </dev/null >"$OUT/shard-$i.log" 2>&1
		rc=$?
		echo $((SECONDS - s)) >"$OUT/wall-$i"
		[ $rc -eq 0 ] && touch "$OUT/done-$i"
		echo "shard $i: rc=$rc wall=$((SECONDS - s))s"
		# The subshell MUST end on the shard's own rc: `wait` below feeds
		# FAILED, and FAILED is what prints the failing shard's tail. A
		# trailing command that always succeeds (the echo above is rc 0)
		# silently swallowed every shard failure — the harness went blind.
		exit "$rc"
	) &
	PIDS[$i]=$!
done

FAILED=0
for i in $(seq 0 $((K - 1))); do
	if [ -n "${PIDS[$i]:-}" ]; then
		wait "${PIDS[$i]}" || FAILED=1
	fi
done
TOTAL=$(($(date -u +%s) - START))

echo "== run wall: ${TOTAL}s (K=$K) load=$(cat /proc/loadavg) =="
for i in $(seq 0 $((K - 1))); do
	[ -f "$OUT/shard-$i.log" ] || continue
	echo "-- shard $i: wall=$(cat "$OUT/wall-$i" 2>/dev/null || echo '?')s rc_marker=$([ -f "$OUT/done-$i" ] && echo ok || echo MISSING)"
	grep -E '^(OK|Tests:|FAILURES|ERRORS)' "$OUT/shard-$i.log" | tail -2
done

if [ -n "$CLOVER" ]; then
	echo "== clover shards: $OUT/clover-0.xml .. $OUT/clover-$((K - 1)).xml =="
	echo "   merge: php scripts/merge-clover.php $OUT $K <dest.xml>"
fi

# On any red, dump the tail of each failing shard inline: CI keeps only the
# --out dir between steps, and a conservation FAIL without the offender's
# failure block forces a re-run just to read the error.
if [ "$FAILED" -ne 0 ]; then
	for i in $(seq 0 $((K - 1))); do
		[ -f "$OUT/shard-$i.log" ] || continue
		if [ ! -f "$OUT/done-$i" ]; then
			echo "== failing shard $i — last 60 lines =="
			tail -n 60 "$OUT/shard-$i.log"
		fi
	done
fi

if [ -n "$BASE_JUNIT" ]; then
	echo "== conservation (shard junit roots vs baseline) =="
	php -r '
$out = $argv[1]; $K = (int)$argv[2]; $base = $argv[3];
$sum = ["tests"=>0,"assertions"=>0,"errors"=>0,"failures"=>0,"skipped"=>0,"time"=>0.0];
for ($i=0;$i<$K;$i++){
  $f="$out/junit-$i.xml"; if(!is_file($f)) { fwrite(STDERR,"missing shard junit $i\n"); exit(2); }
  $d=new DOMDocument(); $d->load($f);
  $r=$d->getElementsByTagName("testsuite")->item(0); if(!$r) exit(2);
  foreach(["tests","assertions","errors","failures"] as $k){ $sum[$k]+= (int)($r->getAttribute($k) ?: 0); }
  $sum["time"] += (float)$r->getAttribute("time");
  $x=new DOMXPath($d); $sum["skipped"] += iterator_count($x->query("//testcase/skipped"));
}
$b=new DOMDocument(); $b->load($base); $br=$b->getElementsByTagName("testsuite")->item(0);
$bx=new DOMXPath($b); $bs=[
  "tests"=>(int)$br->getAttribute("tests"), "assertions"=>(int)$br->getAttribute("assertions"),
  "errors"=>(int)$br->getAttribute("errors"), "failures"=>(int)$br->getAttribute("failures"),
  "skipped"=>iterator_count($bx->query("//testcase/skipped"))];
printf("shards: tests=%d assertions=%d errors=%d failures=%d skipped=%d sumTime=%.1fs\n",$sum["tests"],$sum["assertions"],$sum["errors"],$sum["failures"],$sum["skipped"],$sum["time"]);
printf("base:   tests=%d assertions=%d errors=%d failures=%d skipped=%d\n",$bs["tests"],$bs["assertions"],$bs["errors"],$bs["failures"],$bs["skipped"]);
printf("delta:  assertions=%+d\n",$sum["assertions"]-$bs["assertions"]);
$ok = $sum["tests"]==$bs["tests"] && $sum["skipped"]==$bs["skipped"] && $sum["errors"]==0 && $sum["failures"]==0
    && $sum["assertions"]==$bs["assertions"];
printf("CONSERVATION: %s\n", $ok?"PASS":"FAIL");
exit($ok?0:1);
' "$OUT" "$K" "$BASE_JUNIT" || FAILED=1
fi

if [ -n "$AGAINST_JSON" ]; then
	echo "== conservation (shard junit roots vs pinned suite figure) =="
	php -r '
$out = $argv[1]; $K = (int)$argv[2]; $figFile = $argv[3];
$fig = json_decode((string)file_get_contents($figFile), true, 512, JSON_THROW_ON_ERROR);
foreach (["tests", "assertions", "failures", "skipped"] as $k) {
  if (!isset($fig[$k]) || !is_int($fig[$k])) { fwrite(STDERR, "figure missing int key: $k\n"); exit(2); }
}
$sum = ["tests"=>0,"assertions"=>0,"errors"=>0,"failures"=>0,"skipped"=>0,"time"=>0.0];
for ($i=0;$i<$K;$i++){
  $f="$out/junit-$i.xml"; if(!is_file($f)) { fwrite(STDERR,"missing shard junit $i\n"); exit(2); }
  $d=new DOMDocument(); $d->load($f);
  $r=$d->getElementsByTagName("testsuite")->item(0); if(!$r) exit(2);
  foreach(["tests","assertions","errors","failures"] as $k){ $sum[$k]+= (int)($r->getAttribute($k) ?: 0); }
  $sum["time"] += (float)$r->getAttribute("time");
  $x=new DOMXPath($d); $sum["skipped"] += iterator_count($x->query("//testcase/skipped"));
}
printf("shards: tests=%d assertions=%d errors=%d failures=%d skipped=%d sumTime=%.1fs\n",$sum["tests"],$sum["assertions"],$sum["errors"],$sum["failures"],$sum["skipped"],$sum["time"]);
printf("figure: tests=%d assertions=%d errors=0 failures=%d skipped=%d  (%s)\n",$fig["tests"],$fig["assertions"],$fig["failures"],$fig["skipped"],$figFile);
printf("delta:  tests=%+d assertions=%+d\n",$sum["tests"]-$fig["tests"],$sum["assertions"]-$fig["assertions"]);
$tol = 250; // OWNER RULING 2026-12-11 pin-widening (q_s75myk81): assertion axis ONLY, same flat band as scripts/paratest-conservation.php ASSERTION_TOLERANCE — see the header rationale there; observed CI losses -41 paratest / -13 coverage shards, deterministic; tests/skipped/failures/errors stay exact and the --junit baseline check above stays strict; duplicated here because php -r cannot require the other file; change both together.
$adelta = $sum["assertions"]-$fig["assertions"];
$aslack = abs($adelta) <= $tol;
if ($adelta !== 0 && $aslack) printf("ASSERTION DELTA WITHIN OWNER-RULED TOLERANCE: measured=%d pinned=%d delta=%+d tol=%d (owner ruling 2026-12-11 pin-widening q_s75myk81)\n",$sum["assertions"],$fig["assertions"],$adelta,$tol);
$ok = $sum["tests"]==$fig["tests"] && $sum["skipped"]==$fig["skipped"]
    && $sum["errors"]==0 && $sum["failures"]==$fig["failures"]
    && $aslack;
printf("CONSERVATION: %s\n", $ok?"PASS":"FAIL");
exit($ok?0:1);
' "$OUT" "$K" "$AGAINST_JSON" || FAILED=1
fi

exit $FAILED
