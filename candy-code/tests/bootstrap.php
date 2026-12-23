<?php

declare(strict_types=1);

use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Code\Cli\NonInteractive;
use SugarCraft\Code\Hooks\BuiltIn\AuditHook;
use SugarCraft\Code\Support\ToolIpcFiles;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;

require __DIR__ . '/../vendor/autoload.php';

/*
 * The root refusal, as the FIRST executable statement after the autoload that
 * makes it possible — before the launch-HOME capture below, before the skip
 * roster, before any block in this file touches the filesystem.
 *
 * The decision itself is {@see \SugarCraft\Code\Support\RootRunGuard}; the
 * call site is one line and the message is three, because the branch this
 * guards can never be taken by the suite that pins it (see the class doc-block
 * for why the polarities live in `tests/Support/RootRunGuardTest.php` and the
 * wiring is pinned over this file's token stream by
 * `tests/SuiteRootRunRefusalTest.php`). A `sys_get_temp_dir()` call is
 * deliberately absent from this block: the ordering contract below owns the
 * first resolution.
 */
$rootRunRefusal = \SugarCraft\Code\Support\RootRunGuard::suiteRefusal();
if ($rootRunRefusal !== null) {
    \fwrite(\STDERR, $rootRunRefusal);
    exit(1);
}

/*
 * ISS-125, captured FIRST: the HOME the suite was LAUNCHED with, in both
 * spellings, before any block in this file moves the environment.
 *
 * The pin below redirects HOME at a sandbox; `tests/SuiteHomeSandboxContractTest.php`
 * is what reads these two entries to prove the pin replaced a real location
 * rather than dressing the same one up, and to name the directory no suite
 * write may appear under. Snapshot-first is house discipline here for the same
 * reason `HomeSandboxTrait` users must capture before any env-clearing loop
 * (the lane-cf poisoning, and the ordering arm of `OneSidedHomeSandboxTest`):
 * a snapshot taken after the clearing captures the corpse and restores it.
 *
 * Stored in `$GLOBALS` for the same reason as every other entry this file
 * publishes: PHPUnit includes this bootstrap from inside a private method of
 * `Application`, so a bare local does not outlive the include.
 *
 * UNDER PARATEST THE LAUNCH HOME IS INHERITED, NOT READ. ParaTest's parent
 * process includes this file to build the suite, so the pin below has already
 * moved the parent's HOME when it starts its workers, and Symfony Process
 * builds a worker's environment from `$_SERVER`, which the pin writes. Read
 * naively, every worker's "launch home" was the sandbox itself: measured, the
 * contract test's "the sandbox IS the launch home" red, and its share-export
 * check reporting a sandbox write as a write to the real home. So the first
 * bootstrap in a process tree publishes the HOME it was launched with as
 * CANDY_CODE_SUITE_LAUNCH_HOME (both spellings, so proc_open and Symfony
 * Process children both get it), and a bootstrap that finds it set reads the
 * launch home from there.
 */
$inheritedLaunchHome = getenv('CANDY_CODE_SUITE_LAUNCH_HOME');
$GLOBALS['__candyCodeLaunchHomeEnv'] = getenv('CANDY_CODE_SUITE_LAUNCH_HOME') ?: getenv('HOME');
$GLOBALS['__candyCodeLaunchHomeServer'] = \is_string($inheritedLaunchHome) && $inheritedLaunchHome !== ''
    ? $inheritedLaunchHome
    : ($_SERVER['HOME'] ?? null);
if (!\is_string($inheritedLaunchHome) && \is_string($GLOBALS['__candyCodeLaunchHomeEnv'])) {
    putenv('CANDY_CODE_SUITE_LAUNCH_HOME=' . $GLOBALS['__candyCodeLaunchHomeEnv']);
    $_SERVER['CANDY_CODE_SUITE_LAUNCH_HOME'] = $GLOBALS['__candyCodeLaunchHomeEnv'];
}
unset($inheritedLaunchHome);

/*
 * The suite's skip roster, armed before the first test event.
 *
 * "Exactly one test skipped" has been this plan's proof that a run was WHOLE --
 * and therefore that the assertion total printed beside it is comparable to the
 * last one -- for fifty-four rounds, checked by eye every time and asserted
 * nowhere. `SuiteSkipRoster` turns it into a set compared by NAME, so a second
 * skip appearing anywhere in `tests/` fails the run instead of quietly re-basing
 * every figure that follows it.
 *
 * Installed here rather than in a test because skips happen throughout the run
 * in discovery order: a test can only see the ones that ran before it, and
 * roughly half the tree runs after any given file. The class's doc-block carries
 * the mechanism, the three checks, the pid guard, and -- stated rather than left
 * to be discovered -- what it does on a non-Linux runner, which is report and
 * not fail.
 *
 * Registration happens here because PHPUnit loads this file BEFORE it seals its
 * event facade.
 *
 * WHAT THIS USED TO SAY: that the call is "a no-op in the several test files
 * that `require` this bootstrap in a plain child PHP process: no facade,
 * nothing registered, nothing armed." WHAT IS TRUE NOW: those children DO arm
 * it. MEASURED, PHP 8.3.6 -- a `php` script whose only statement is a `require`
 * of this file reports `SuiteSkipRoster::live()` non-null and exits 0. The
 * facade class autoloads out of `vendor/` like anything else. They stay
 * harmless because nothing is ever PREPARED in them and the verdict returns
 * null with nothing to judge, which is pinned by
 * `SuiteSkipRosterTest::testAPlainChildProcessThatRequiresTheBootstrapExitsZero()`.
 */
\SugarCraft\Code\Tests\Support\SuiteSkipRoster::install();

/*
 * Pin the suite's shared event loop to StreamSelectLoop.
 *
 * DO NOT "clean this up" — it fixes a measured ~33% flake (2 failures in 6
 * runs, on this change AND on the untouched baseline) in the three tests that
 * bound their wait with a Loop safety timer: BinCandyCodeWiringTest,
 * StreamingWiringTest and SystemPromptWiringTest.
 *
 * Loop::get() autodetects, and where ext-uv is installed it hands back
 * ExtUvLoop. libuv computes a timer's deadline against the loop's CACHED
 * clock (`loop->time`), which is only refreshed from the OS inside uv_run().
 * A PHPUnit process runs the loop in short bursts with long stretches of
 * ordinary synchronous test code in between, so by the time a test calls
 * run() the cached clock can be many seconds stale. A timer armed for 10s
 * against a clock that is 10s behind is already overdue, so it fires on the
 * FIRST tick and run() returns immediately. Those three tests arm exactly
 * such a safety timeout to bound their wait, so the safety net fires instead
 * of the work: effective delay is `delay - idle_since_last_run`. Measured on
 * this suite: 8s idle => run() returned after 2.0013s; 10.5s idle => 0.0002s;
 * 12s idle => 0.0002s. The tests then fail having consumed no wall time.
 *
 * StreamSelectLoop recomputes microtime(true) every iteration, so it has no
 * stale-clock window at all: the same probe at 4s and 11s of idle returns
 * 10.0003s and 10.0010s. Production is unaffected either way — there
 * sugar-core's Program::run() drives one continuous uv_run(), which keeps
 * libuv's cached clock fresh, so this is a test-harness concern only and the
 * pin deliberately does not reach into src/.
 *
 * The one global side effect to know about: StreamSelectLoop's constructor
 * calls pcntl_async_signals(true) process-wide. That is what sugar-core's
 * Program::run() does in production anyway, nothing in this repo uses
 * Loop::addSignal(), and 30 runs of tests/Agents with and 30 without the pin
 * were identical, so it is recorded rather than worked around.
 */
Loop::set(new StreamSelectLoop());

// Fail the run (naming the test) when a test leaves timers/streams armed on the shared loop.
\SugarCraft\Code\Tests\Support\SharedLoopResidueGuard::install();

// Remove a protocol fixture a test left standing; fail the run when the test had passed.
\SugarCraft\Code\Tests\Server\Support\ProtocolFixtureGuard::install();

/*
 * The suite is hermetic against the terminal it happens to be run from.
 *
 * `CANDY_CODE_BACKGROUND` is a supported escape hatch that outranks every other
 * source of the background colour, and `COLORFGBG` is the pre-OSC-11 inference
 * below it — so a developer whose shell exports either was running a DIFFERENT
 * suite from CI's. MEASURED on this tree at the commit that added
 * tests/Tui/ShellContrastTest.php: `CANDY_CODE_BACKGROUND=dark` turned 10 of its
 * 12 tests red and `=light` another 10, plus 2 in TerminalBackgroundTest, and
 * every message blamed the shell's colours rather than the environment.
 *
 * Unset here rather than defended per-test: the tests that exercise the two
 * variables set them explicitly and restore them (including back to unset, which
 * `putenv()` only does when handed a bare name), so clearing the inherited value
 * is the one thing that makes both the pinned and the ambient case reachable.
 * ShellContrastTest asserts they are absent, so deleting these two lines fails
 * loudly instead of quietly re-tiering every background in the suite.
 */
putenv('CANDY_CODE_BACKGROUND');
putenv('COLORFGBG');

/*
 * The same hermeticity for the colour TIER. On a pipe sugar-core's
 * ColorProfile::detect() answers NoTty, and PaneFrame's side-frame fade stays
 * off - unless `FORCE_COLOR` or `CLICOLOR_FORCE` is truthy, which forces
 * TrueColor through the pipe. Some shells export `FORCE_COLOR=3`, and a suite
 * run from one was a different suite: MEASURED 2026-09-28, ShellContrastTest's
 * two `ansi` cases went red under it and green without it. The truecolour
 * terminal is not left untested by clearing these: ShellContrastTest renders
 * under it ON PURPOSE (and restores it), which is how the two real bugs it
 * exposed - a slot-to-slot fade inventing truecolour, and a fade dipping below
 * the contrast floor - are held fixed. It asserts both are absent, so deleting
 * these lines fails loudly.
 */
putenv('FORCE_COLOR');
putenv('CLICOLOR_FORCE');

/*
 * And for where `/memory import claude` looks (audit R11). Claude Code's own
 * `CLAUDE_CONFIG_DIR` moves `~/.claude`, and `ForeignMemoryImporter` now
 * follows it, so a developer running the suite under a relocated Claude Code
 * would have every default-home import test read THEIR Claude memory instead of
 * the sandboxed HOME's. ForeignMemoryImporterTest sets both variables itself
 * when it exercises them, and restores them to unset.
 */
putenv('CLAUDE_CONFIG_DIR');
putenv('CLAUDE_CODE_PROJECT_DIR_NAME');

/*
 * And for the model database (roadmap 5.13a). ProviderFactory hands the
 * `openai`, `anthropic` and `custom` providers a ModelMetadata that reads
 * `~/.candy-code/cache/` and, when that file is stale, downloads LiteLLM's
 * model file in the background. Off for the whole suite, children included:
 * no test may reach the network, or take a window or a price from a file in
 * the developer's home. ModelMetadataTest drives the database through its
 * explicit seams, which this switch does not reach.
 */
putenv('CANDY_CODE_DISABLE_MODEL_METADATA=1');

/*
 * And for the system prompt's symbol map (roadmap 5.5-5). EngineBackend
 * captures it before a turn's fork, rooted at the turn's project directory —
 * for a test that never names a root, this package — and a test that sandboxes
 * HOME has an empty tag cache, so every such forked turn would tokenize the
 * whole tree against the capture's extraction budget. Off for the suite; the
 * tests that exercise the map unset it themselves.
 */
putenv('CANDY_CODE_DISABLE_SYMBOL_MAP=1');

// A turn waits for the snapshot of its files, which a child process takes. A
// test that submits one and settles its backend in the next statement would
// then race that child, so the suite takes snapshots in this process; the
// tests about the child turn it back on through AwaitsForkedWorkTrait.
\SugarCraft\Code\Support\ForkedWork::inlineForTesting(true);

/*
 * And for the compiled-file cache (Support\OpcacheFlags), which lives under
 * HOME: every test with a home of its own would fill some 40 MB there and then
 * fail to remove a directory it did not expect. OpcacheFlagsTest and the
 * spawn-site tests unset it.
 */
putenv('CANDY_CODE_NO_OPCACHE=1');

/*
 * A temp directory for the suite's own throwaway files, and the two things that
 * keep `vendor/bin/phpunit` from garbage-collecting the developer's real /tmp.
 *
 * ToolIpcFiles::sweepOnce() is wired into Bootstrap::backend()/backendFor(),
 * and a dozen test files reach those — so whichever one PHPUnit happened to run
 * first spent the process's one sweep on the REAL sys_get_temp_dir(), unlinking
 * every sc_chat_tool_* / sc_runtime_tool_* / crush-hook-payload-* file over an
 * hour old that this uid owns. Harmless for the suite, hostile to the machine:
 * running the tests is not a request to reap another candy-code's files.
 *
 * 1. The latch is per-process and idempotent, so tripping it here leaves no
 *    sweep for any test to spend on the real directory. ToolIpcFilesTest resets
 *    it by reflection where it needs to exercise the sweep itself.
 *
 * 2. TMPDIR covers the real `bin/candy-code` processes this suite spawns,
 *    which get a genuine startup sweep of their own that no in-process latch
 *    can reach. (WHAT THIS SAID: "eighteen test files". WHAT IS TRUE: nobody
 *    can re-derive that. Three generators over `tests/` at 85a34cc1 answer
 *    41 files mentioning the path at all, 15 of those also containing a spawn
 *    primitive, and 13 naming it outside a comment — none of them eighteen.
 *    WHY THE SENTENCE STILL EARNS ITS PLACE: what it is FOR is that the set
 *    is not empty and the children are real processes, and that is why TMPDIR
 *    has to be exported rather than merely resolved in here.) It works on a CHILD and only on a child: the
 *    `putenv()` below cannot move the temp directory of THIS process, because
 *    the `sys_get_temp_dir()` on the line that builds `$sandbox` has already
 *    resolved it — so this suite keeps building its sandboxes under the real
 *    one and every test that does so keeps working. A child is a fresh process
 *    that resolves it after inheriting this. Tests that hand their child a
 *    whitelist environment forward it explicitly.
 *
 *    THAT IS AN ORDERING GUARANTEE, NOT AN INTERPRETER GUARANTEE, and the
 *    difference cost this plan a red CI for days. See the block above the
 *    resolution below; `tests/SuiteTempSandboxContractTest.php` pins both
 *    halves.
 *
 * What that leaves is one test: ToolIpcFilesTest's wiring proof deliberately
 * resets the latch so a real Bootstrap::backend() sweep runs, in-process, on
 * the real temp directory. That is the production contract executing as
 * written — abandoned payloads of ours, older than an hour, owned by this uid —
 * and it is the only place the suite reaches the machine's /tmp at all.
 *
 * The directory is stable rather than per-run, and nothing here tears it down
 * (scripts/paratest.sh and scripts/parallel-tests.sh give a whole run a temp
 * directory of its own and remove that, this one included): it has to outlive
 * the process (tempnam() fails when TMPDIR names anything that is not a
 * writable directory), a shutdown hook would be inherited by every forked
 * child and run at the wrong time, and the sweep above prunes it on the next
 * run anyway. Per-uid because /tmp is shared.
 *
 * PER-UID AND NOT PER-CHECKOUT, which E242 proposed and which was measured
 * before it was declined (round 49). Three findings, all on PHP 8.3.6 and all
 * pinned by `tests/SuiteTempSandboxContractTest.php` so 8.4 answers for itself:
 *
 *  - THE KEY CANNOT HAVE CAUSED WHAT IT WAS BLAMED FOR. E242's one observed
 *    failure was two processes opening one `tasklist_test_<id>.sqlite3`, and
 *    that path is built from `sys_get_temp_dir()`. By the paragraph above, the
 *    `putenv()` below never moves THIS process's answer to that, because the
 *    resolution happens first — so it was the machine's real temp directory,
 *    not this sandbox, at any key. The same is true of every in-process
 *    `ToolIpcFiles::reserve()`, whose names are `sys_get_temp_dir()`-based too.
 *    Re-keying moves none of them.
 *
 *    WHAT THIS SAID: "measured in both orderings, including putenv before the
 *    first call". WHAT IS TRUE: that second ordering was never measured on an
 *    interpreter that could show the difference. MEASURED here, PHP 8.3.6, with
 *    `TMPDIR=/tmp` in the launch environment and `$T` a real directory:
 *    `php    -r 'putenv("TMPDIR=$T"); echo sys_get_temp_dir();'` prints `/tmp`,
 *    but `php -n -r` (the same statement, no ini files) prints `$T`. Bisected
 *    one conf.d file at a time, the ONLY extension on this box that produces
 *    the first answer is `swoole`: it resolves the temp directory during module
 *    startup, so user code always finds the cache warm. CI has no swoole, which
 *    is why this line's old claim failed there and nowhere else. The
 *    CONCLUSION survives — but on the ordering below, not on the interpreter.
 *  - THERE IS ALMOST NOTHING IN HERE TO COLLIDE ON. Sampled every 0.5s across
 *    a full 9,508-test run, the only entries this directory ever held were 20
 *    `crush-hook-payload-*` files, every one named by `tempnam()` — which is
 *    atomic and collision-free by construction, not by luck.
 *  - AND A PER-CHECKOUT KEY WOULD ADD A LEAK THIS ONE DOES NOT HAVE. The
 *    sandbox is pruned only by the next run's own bootstrap sweep. Keyed by
 *    uid there is exactly one per user and every run of any checkout prunes
 *    it; keyed by uid plus checkout path there is one per checkout, and a
 *    deleted lane worktree leaves a directory no bootstrap will ever sweep
 *    again — five of those a round, forever.
 *
 * WHAT THE RE-KEY WOULD HAVE DONE TO `ToolIpcFiles::sweepOnce()`, since E242's
 * Step asked and the answer is "less than it looks": nothing. The sweep above
 * is spent HERE to trip the per-process latch, and by the first finding the
 * payloads this suite reserves in-process are not in the directory it is
 * pointed at anyway. Its `$dir` argument only has to be somewhere harmless.
 * The uid filter inside `ToolIpcFiles::sweep()` keeps its stated reason too —
 * courtesy on a shared `/tmp` — because the one place the suite genuinely
 * sweeps the real `/tmp` is `ToolIpcFilesTest`'s wiring proof, which resets
 * the latch itself and never consults this key.
 *
 * WHAT E242 ACTUALLY SAW is the descriptor-0 block recorded at the bottom of
 * this file, which reproduces with one process on an idle box.
 */
/*
 * THE ORDER OF THE NEXT TWO STATEMENTS IS THE WHOLE CONTRACT. Resolve first,
 * export second. Do not hoist the `putenv()`, and do not replace the
 * resolution with a literal `/tmp` or a cached constant.
 *
 * WHAT PHP ACTUALLY DOES, measured on this box rather than assumed: PHP caches
 * its temporary directory on the FIRST resolution and reads `getenv('TMPDIR')`
 * AT THAT MOMENT — not at startup. So `putenv()` participates or not purely on
 * whether anything has already asked. MEASURED, PHP 8.3.6, `TMPDIR=/tmp` in
 * the launch environment, `$T` a real directory:
 *
 *   php -n -r '$b=sys_get_temp_dir(); putenv("TMPDIR=$T"); echo sys_get_temp_dir();'
 *       -> /tmp   (resolve first: the export cannot move it — THIS ordering)
 *   php -n -r 'putenv("TMPDIR=$T"); echo sys_get_temp_dir();'
 *       -> $T     (export first: it moves, and every in-process temp path
 *                  in this suite would move with it)
 *
 * Without `-n` both print `/tmp`, because `swoole` — bisected, the only
 * extension on this box that does it — resolves the temp directory during
 * module startup. That accident is what hid the difference locally while CI,
 * which has no swoole, failed on it.
 *
 * SO THE INVARIANT IS TRUE BY CONSTRUCTION HERE, on any extension set: the
 * resolution below warms the cache with the REAL temp directory before the
 * export points TMPDIR at the sandbox. That is what keeps this suite's own
 * in-process `sys_get_temp_dir()` — and therefore every
 * `ToolIpcFiles::reserve()` name and every `tasklist_test_<id>.sqlite3` path —
 * on the machine's real temp directory while spawned children get the sandbox.
 *
 * Pinned from both ends by `tests/SuiteTempSandboxContractTest.php`: the
 * ordering is asserted over this file's own token stream, and the interpreter
 * behaviour that makes the ordering matter is asserted in cold-cache children.
 */
$realTempDir = sys_get_temp_dir();

// Published for the contract test, which has no other way to see the value
// this process resolved BEFORE the export below. `$GLOBALS` rather than a
// local for the same reason as `__candyCodeSuiteStdin` at the foot of this
// file: PHPUnit includes this bootstrap from inside a private method of
// `Application`, so a bare local here does not outlive the include.
$GLOBALS['__candyCodeRealTempDir'] = $realTempDir;

$sandbox = $realTempDir . '/sc_suite_tmp_' . (function_exists('posix_geteuid') ? posix_geteuid() : 'x');
@mkdir($sandbox, 0o700, true);
// ROOTFIX creator-side stamp (see SafeDelete). This is why the line is here
// rather than inside the home branch below: sweepOnce() may one day gate on
// provenance too, and the sandbox root is created unconditionally either way.
\SugarCraft\Code\Support\SafeDelete::stampSentinel($sandbox);

ToolIpcFiles::sweepOnce($sandbox);

// Not in ParaTest's own process, which runs no test: a worker inherits this
// variable when the launch had one, would take the sandbox for the real temp
// directory and make its own inside it, where the paths of the background
// sessions' sockets are longer than a socket's may be.
if (!str_starts_with(basename((string) ($_SERVER['argv'][0] ?? '')), 'paratest')) {
    putenv('TMPDIR=' . $sandbox);
    // Windows PHP resolves its temp directory from TMP, then TEMP, and never
    // reads TMPDIR: the same export, spelled for that host, so the children this
    // suite spawns land in the sandbox there too.
    if (\DIRECTORY_SEPARATOR === '\\') {
        putenv('TMP=' . $sandbox);
        putenv('TEMP=' . $sandbox);
    }
}

/*
 * ISS-125: ...and HOME gets the same treatment the temp directory already had.
 *
 * THE DEFECT, measured before this line existed: `ShareCommand` constructed
 * with no `$exportsDir` resolves its default through
 * {@see \SugarCraft\Code\Support\HomeDirectory::owned()} — `$HOME/.candy-code/exports`,
 * created 0700 on first write — and `PaletteClickTest`'s palette sweep drives
 * the `Share session` row through exactly that constructor. One idle sweep
 * writes two exports (the click and the Enter), each a transcript of the bare
 * fixture's empty history. The developer's real `~/.candy-code/exports` held
 * 174 of these zero-byte files, dated over twelve days of suite runs, when
 * A3/V3 filed it.
 *
 * THE FIX IS THE PIN, not the one row. ShareCommand is the reporter, not the
 * disease: anything under `src/` that roots at home — config, sessions, teams,
 * memory, skills, the `/websearch` cache — resolves through the same
 * environment variable, and every one of them is a latent 174-files. TMPDIR
 * got its sandbox for exactly this reason (see the block above); HOME gets one
 * here, PER-UID AND STABLE for all the reasons that block records, under the
 * same `$sandbox` so the machine's real temp directory never grows a second
 * residue tree.
 *
 * BOTH SPELLINGS MOVE — `putenv()` and `$_SERVER['HOME']` — because half a
 * sandbox is not a sandbox ({@see HomeSandboxTrait}'s opening sentence, and
 * `OneSidedHomeSandboxTest`'s whole reason to exist). `$_ENV` is deliberately
 * NOT touched: nothing under `src/` reads it, and the census counts a write to
 * only that spelling as the worst shape of all, so moving it here would buy
 * noise. Children inherit the pin for free: they read `HOME` after inheriting
 * this process's environment, which is the half the spawned `bin/candy-code`
 * tests need and no in-process seam can reach — the same asymmetry TMPDIR
 * documents two blocks up.
 *
 * THE SANDBOX SATISFIES THE POLICY IT IS PINNED THROUGH. `owned()` requires
 * absolute, existing, directory, not world-writable, owned by this euid; the
 * directory is created 0700 under a 0700 per-uid parent, so a launch that
 * would have REFUSED a hostile `HOME` accepts this one for the same reason it
 * accepts a real home — and every refusal arm in `src/` stays reachable by
 * tests that point HOME at fixtures of their own, which is what
 * `HomeSandboxTrait` users have always done and still do: their snapshot now
 * captures the sandbox instead of the developer's home, so their restore
 * re-arms the sandbox and the whole process never sees the real location
 * again.
 *
 * GROWTH IS BOUNDED BY THE PRUNE BELOW, because "never torn down" was
 * affordable for a latch and is not for a home: a suite run writes exports and
 * session state here the way it wrote them to the real home before, and twelve
 * days of runs is twelve days of files. Regular files older than a day are
 * deleted at install; directories, symlinks and the tree's shape survive.
 * One day is not a number pulled from the air: it clears the residue of a
 * normal dev loop (yesterday's runs) while every in-flight run — the ~40-minute
 * full serial is the longest thing this suite does — stays hours under the
 * blade, and shards that run concurrently share this directory exactly the
 * way they have always shared the real home, so the age window is also what
 * keeps one lane's install from eating a live sibling's fixtures.
 */
$homeSandbox = $sandbox . '/home';
if (!is_dir($homeSandbox)) {
    @mkdir($homeSandbox, 0o700, true);
    // ROOTFIX creator-side stamp: we made this directory, so the courtesy
    // prune is licensed to empty stale entries from it on later runs.
    \SugarCraft\Code\Support\SafeDelete::stampSentinel($homeSandbox);
}

// ROOTFIX: prune only a home sandbox we can prove we created; the refuse-
// unstamped gate, the age window, and the walk itself live, once, in
// SuiteHomeSandbox::pruneCourtesy(). Round F (rv7 F-1) moved the loop out of
// this file because the inline walk unlinked the creator sentinel when it
// aged — deleting its own licence and permanently disabling this prune — and
// the helper now skips the sentinel by name, a rule pinned behaviorally by
// tests/Support/SuiteHomeSandboxTest.php rather than by a scan of this file.
\SugarCraft\Code\Tests\Support\SuiteHomeSandbox::pruneCourtesy($homeSandbox, time());

putenv('HOME=' . $homeSandbox);
$_SERVER['HOME'] = $homeSandbox;

// Published for the contract test, which must be able to name what the pin
// installed WITHOUT re-deriving it — an assertion that recomputes the path
// the same way bootstrap does passes even when bootstrap has stopped pinning
// at all, which is the vacuity rule 15 exists to kill.
$GLOBALS['__candyCodeHomeSandbox'] = $homeSandbox;

// Fail the run (naming the test) when a test leaves HOME changed, or when
// anything appears under a launch home made for this run.
\SugarCraft\Code\Tests\Support\SuiteHomeSandboxGuard::install(
    $homeSandbox,
    \is_string($GLOBALS['__candyCodeLaunchHomeEnv']) ? $GLOBALS['__candyCodeLaunchHomeEnv'] : null,
);


/*
 * ...and the built-in audit hook writes into the sandbox too (E351).
 *
 * `HookManager::registerBuiltIns()` constructs `new BuiltIn\AuditHook()` with
 * no argument, and several suites reach it, so a plain `vendor/bin/phpunit`
 * CREATED AND POPULATED THE PRODUCTION AUDIT DIRECTORY on the developer's own
 * box — observed at round 49 as `/tmp/candy-code-audit-<uid>/` with an
 * `audit.log` grown to 29165 bytes by a suite run and by no real `candy-code`.
 * `AuditHookTest` was rewritten at E298 to stop driving writes at that path
 * and no longer does; the leak was every OTHER suite.
 *
 * THE `putenv()` ABOVE CANNOT MOVE IT, which is why this needs a seam of its
 * own. MEASURED, PHP 8.3.6: `sys_get_temp_dir()` still answers `/tmp` here
 * after `putenv('TMPDIR=…')`, because PHP caches the temp directory on the
 * FIRST resolution and the block above deliberately resolves it before it
 * exports — the same fact `ToolIpcFiles::sweep()`'s doc-block records for its
 * `$dir` parameter. (Not an unconditional property of `putenv()`: on an
 * interpreter where nothing has resolved yet, `putenv()` DOES move it. See the
 * ordering block above.)
 *
 * THE GUARDS ARE NOT SWITCHED OFF BY THIS, only pointed elsewhere:
 * `AuditHook::append()` still refuses a directory that is a symlink, is not a
 * directory, is not this euid's, or is reachable by anybody else, and the
 * suite's own tests of those arms pass their own paths in. What moves is where
 * an UNCONFIGURED hook writes.
 *
 * `tests/Hooks/AuditHookProductionPathIsolationTest.php` asserts this line did
 * its job, because deleting it fails as a file quietly appearing under /tmp
 * rather than as a red.
 */
AuditHook::pinDefaultLogDirectory($sandbox . '/audit');

/*
 * The store for large tool results, for the same reason: a plain
 * `vendor/bin/phpunit` put some 80 MB a run into `/tmp/sc-tool-out-<uid>`, the
 * developer's own, and candy-code keeps a file there for seven days. Named as a
 * child process names it, which has the sandbox as its temp directory.
 * `tests/Support/ToolOutputSpillProductionPathIsolationTest.php` asserts it.
 */
\SugarCraft\Code\Support\ToolOutputSpill::pinDefaultDirectory(
    $sandbox . '/' . basename(\SugarCraft\Code\Support\PrivateRetainedDir::forCurrentUser(\SugarCraft\Code\Support\ToolOutputSpill::DIR_NAME)),
);
// The sandbox outlives the run, and the store's own seven days would let it fill.
\SugarCraft\Code\Support\PrivateRetainedDir::sweep((string) \SugarCraft\Code\Support\ToolOutputSpill::defaultDirectoryPin(), 86_400, 'suite spill');

/*
 * C-EXT-6.b: and the hook log rides the same lesson. `HookRegistry::scan()`
 * appends one entry per configured, NON-built-in hook run, and several suites
 * drive exactly that through `executeHooks()` — without this pin every one of
 * them would populate the developer's own `~/.candy-code/hooks-log.jsonl`
 * with test traffic, the E351 audit-log leak repeated one file over. The
 * guards stay armed on whatever path is pinned; only where an UNCONFIGURED
 * log writes moves. `tests/Hooks/HookLogTest.php` asserts this line held.
 */
\SugarCraft\Code\Hooks\HookLog::pinDefaultLogFile($sandbox . '/hooks-log.jsonl');

/*
 * Sub-agent transcript logs (roadmap P-C1), pinned for the audit log's
 * reason: a Task test whose engine carries a session id writes one, and
 * without the pin it lands in the developer's own ~/.candy-code/subagents.
 */
\SugarCraft\Code\Agents\Live\SubAgentTranscriptLog::pinDefaultRoot($sandbox . '/subagents');

/*
 * The ↑/↓ prompt history, pinned into the sandbox for the same reason as the
 * audit log above: a test that presses Enter on a Bootstrap::chat()-built Chat
 * appends its prompt, and without the pin that lands in the developer's own
 * ~/.candy-code/prompt_history.jsonl and resurfaces under their next ↑. Per
 * process and cleared at start, so one run's prompts never seed the next.
 */
$promptHistoryPin = $sandbox . '/prompt_history.' . getmypid() . '.jsonl';
if (is_file($promptHistoryPin)) {
    unlink($promptHistoryPin);
}
$GLOBALS['__candyCodePromptHistoryPin'] = $promptHistoryPin;
\SugarCraft\Code\Cli\Bootstrap::pinPromptHistoryPath($promptHistoryPin);
// Owner-pid guarded: suites that pcntl_fork() run shutdown functions in every
// child too, and a child deleting the file would pull it out from under the
// runner that is still using it.
$promptHistoryOwner = getmypid();
register_shutdown_function(static function () use ($promptHistoryPin, $promptHistoryOwner): void {
    if (getmypid() === $promptHistoryOwner && is_file($promptHistoryPin)) {
        unlink($promptHistoryPin);
    }
});

/*
 * The background-session index, one directory per user in the system temp dir.
 * A supervisor built without a temp root of its own would leave its records
 * there, where the developer's next launch looks for sessions to adopt.
 */
$backgroundIndexPin = $sandbox . '/bg_index.' . getmypid();
@mkdir($backgroundIndexPin, 0o700, true);
\SugarCraft\Code\Background\BackgroundSupervisor::pinIndexRootForTesting($backgroundIndexPin);
$backgroundIndexOwner = getmypid();
register_shutdown_function(static function () use ($backgroundIndexPin, $backgroundIndexOwner): void {
    if (getmypid() === $backgroundIndexOwner) {
        array_map('unlink', glob($backgroundIndexPin . '/*/*') ?: []);
        array_map('rmdir', glob($backgroundIndexPin . '/*') ?: []);
        @rmdir($backgroundIndexPin);
    }
});

/*
 * The suite never reads the runner's own descriptor 0 (E212).
 *
 * `NonInteractive::run()` — the `-p "<prompt>"` one-shot path — calls
 * `readStdinIfPiped()`, whose default was the `\STDIN` constant. Roughly
 * thirty direct `run()` calls across tests/Cli therefore read whatever
 * descriptor 0 the process running PHPUnit happened to inherit, and the three
 * shapes that takes are not equally harmless: a terminal returns null, a
 * `/dev/null` or already-closed pipe returns `''` (also null), and a pipe that
 * is OPEN AND NEVER WRITTEN blocks inside `stream_get_contents()` with no
 * timeout. That last one hangs the ENTIRE run — no failure, no output, no
 * verdict — and it is the ordinary shape when a CI job or a supervising
 * process holds the child's stdin open. An ambient pipe that DOES carry bytes
 * is the quieter version of the same defect: those bytes are prepended to the
 * prompt of every `-p` test as stdin context.
 *
 * An empty `php://memory` stream is the pin: `stream_isatty()` is false for it
 * (so the tty short-circuit is NOT what answers, and the read path stays the
 * one production takes), and the read returns `''` immediately, so
 * `readStdinIfPiped()` answers null in bounded time whatever the runner's
 * stdin is doing.
 *
 * THIS LINE IS NOT THE REDIRECT OF FD 0 — but it is no longer true that there
 * ISN'T one, and this paragraph used to say there could not be.
 *
 * WHAT THIS SAID: "Not a redirect of fd 0: `\STDIN` is a constant bound at
 * startup and PHP has no `dup2`, so the descriptor itself cannot be replaced
 * from here."
 *
 * WHAT IS TRUE NOW: the second half is false, and the block at the FOOT of
 * this file does exactly the thing it forbids. `fclose(\STDIN)` frees
 * descriptor 0 and the next `fopen()` lands on the lowest free descriptor,
 * which is 0 — no `dup2` required. The half that survives is the premise, not
 * the conclusion: `\STDIN` really is bound at startup, which is why the repair
 * has to close the CONSTANT rather than re-point it, and why
 * `is_resource(\STDIN)` is false afterwards while `defined('STDIN')` stays
 * true. See "THE REPAIR IS THE DESCRIPTOR ITSELF" below, which carries the
 * measurements and the five attempts.
 *
 * WHY THIS PARAGRAPH STILL EARNS ITS PLACE: the two repairs are independent,
 * both are needed, and the descriptor replacement did NOT make this line
 * redundant — which is the first thing a reader who has just met the block
 * below will wonder. Two reasons, neither of them about spawned children:
 *
 *  - THE REPLACEMENT IS SKIPPED ON A TERMINAL, on purpose — it is guarded by
 *    `!stream_isatty(\STDIN)` so a developer running the suite from a shell
 *    keeps their own stdin. On that run fd 0 is the terminal, and without this
 *    pin `readStdinIfPiped()` would answer through the TTY SHORT-CIRCUIT
 *    instead of the read path production takes, which is precisely what the
 *    `php://memory` stream above is chosen to avoid.
 *  - AND THE PIN IS ON THE DEFAULT ONLY. A test that passes its own stream
 *    still gets it, and `src/`/`bin/` never call `pinStdinDefault()`, so
 *    production reads `\STDIN` exactly as before. The descriptor replacement
 *    has no such seam: it is process-wide.
 *
 * Deleting either repair leaves a real hole, and they fail differently — this
 * one as a test that quietly stops exercising the production path, the other
 * as a hang.
 *
 * `tests/Cli/NonInteractiveStdinPinTest.php` asserts this line did its job,
 * because deleting it fails as a HANG rather than as a red.
 */
NonInteractive::pinStdinDefault(fopen('php://memory', 'r+'));

/*
 * ...and neither does anything the suite SPAWNS (E212's other half).
 *
 * The pin above is on `NonInteractive`'s in-process default only, and says so:
 * "`src/`/`bin/` never call `pinStdinDefault()`, so production reads `\STDIN`
 * exactly as before". Many test files spawn a real `bin/candy-code`, and
 * `exec()`/`proc_open()` hand a child THIS process's descriptor 0. So the
 * hazard the pin removed from the runner was still live one process down.
 *
 * MEASURED on PHP 8.3.6, `bin/candy-code -p "hi"` with a sandbox HOME, timing
 * only the descriptor-0 shape:
 *
 *   stdin = /dev/null                 0.110s
 *   stdin = closed                    0.105s
 *   stdin = open, never-written pipe  blocks; SIGKILLed at 25s
 *
 * and, with a writer that sends one line after four seconds and then closes,
 * the run finishes at 4.1s with those bytes PREPENDED TO THE PROMPT
 * ("You said: > LATE-STDIN-CONTEXT ... > hi"). The block is
 * `stream_get_contents()` inside
 * {@see NonInteractive::readStdinIfPiped()} — bounded above by nothing —
 * and the child's own output places it there: the two `Bootstrap` notices
 * that immediately precede that call are printed, and nothing after it is.
 *
 * WHY THIS IS NOT A THEORETICAL SHAPE. `phpunit.xml` sets
 * `enforceTimeLimit="true" defaultTimeLimit="60"`, so each such test costs a
 * full minute and is reported as RISKY ("aborted after 60 seconds"), not as a
 * failure naming stdin. Observed in this tree while measuring E242:
 * `BootstrapSkillSkipsTest`'s two `-p` cases — 0.4s for the whole file when
 * run from a terminal — were both aborted at 60s in a full run whose runner
 * had been started with its stdin held open by a supervising process. That is
 * the "crawling, not CPU-bound, wall-clock waits" symptom E242 recorded and
 * attributed to concurrency; it reproduces with ONE process on an idle box and
 * has nothing to do with how many suites are running.
 *
 * THE REPAIR IS THE DESCRIPTOR ITSELF, AND IT TOOK FIVE ATTEMPTS OVER THREE
 * ROUNDS TO GET BACK TO THE ONE THAT WAS TRIED FIRST. Every attempt is kept,
 * because what killed each of them is the useful part.
 *
 * ATTEMPT 1 — `fclose(\STDIN)` then `fopen('/dev/null', 'r')`, which lands on
 * the lowest free descriptor, i.e. 0. PHP has no `dup2`, so this is the only
 * way to REPLACE the descriptor from in here. MEASURED, PHP 8.3.6, reading
 * `/proc/self/fd/0` either side, with fd 0 a held-open pipe and again with fd 0
 * `/dev/null`: `pipe:[…]` → (nothing, the descriptor is gone) → `/dev/null`,
 * both times. `is_resource(\STDIN)` is then false while `defined('STDIN')`
 * stays true, which is the trap for anyone testing for the constant's presence
 * rather than the handle's liveness.
 *
 * WHAT ATTEMPT 1 WAS REFUTED BY, AND WHY THAT REFUTATION NO LONGER HOLDS —
 * this is the whole story of E296, and it is a lesson about measurement rather
 * than about descriptors.
 *
 * WHAT WAS SAID: attempt 1 is unaffordable. A full suite with it applied
 * produced `9500 tests, 107 errors, rc 2`, every error
 * `Error: Undefined constant SugarCraft\ColorProfile\Probe\Capability::Iterm2Image`.
 * The census behind the attempt had looked in `candy-code/src`, `bin` and
 * `tests` for `\STDIN`, and the reader that mattered was in a SIBLING LIBRARY:
 * {@see \SugarCraft\Image\Detect} resolved its probe stream as
 * `self::$probeStdin ?? STDIN` and handed it on unguarded, `Mosaic::auto()`
 * caught the resulting throw, and the fallback it landed in named a
 * `Capability` case that does not exist. 107 became the price of option (a)
 * and it stalled the repair for two rounds.
 *
 * WHAT IS TRUE NOW: it was never 107 costs. It was ONE defect multiplied by
 * every test that reached it. The enum name was fixed in sugar-image (E302);
 * the unguarded read underneath it was fixed in the same class (E318), whose
 * `stdinFd()` now answers null for a dead handle instead of passing it to
 * `stream_select()`. RE-MEASURED here, PHP 8.3.6, full suite, this exact
 * change alone against a green 9661/142165/1-skipped baseline at the same
 * head: `9661 tests, 1 error, 2 failures, 1 skipped` — and not one
 * sugar-image error of any kind. All three are in tests whose entire subject
 * is this repair, and all three are rewritten alongside it. Nobody re-ran the
 * experiment for a round because 107 is a number that ends a conversation; a
 * blocking measurement has to be re-taken after anything in its causal chain
 * changes, and the chain here was one enum case name in another repository.
 *
 * ATTEMPT 2 — `stream_set_blocking(\STDIN, false)`, which SETS `O_NONBLOCK`
 * (the polarity is written out because two rounds of prose here had it
 * backwards: MEASURED from `/proc/self/fdinfo/0`, the flag is clear at
 * startup, SET by `stream_set_blocking($s, false)`, and clear again after
 * `stream_set_blocking($s, true)`). The flag lives on the open file
 * DESCRIPTION, which is what `fork(2)` and `exec(2)` share, so it reached every
 * inherited child without touching the descriptor or the constant. MEASURED,
 * PHP 8.3.6, three takes each, a parent whose own fd 0 is an open never-written
 * pipe `exec()`ing a child that calls `stream_get_contents(\STDIN)`:
 *
 *   inherited as-is                     child SIGKILLed at 8s, rc 137   3/3
 *   stream_set_blocking(\STDIN, false)  child read 0 bytes in 0.000s    3/3
 *   close fd 0 + reopen /dev/null       child read 0 bytes in 0.000s    3/3
 *
 * — indistinguishable to the child, and that last row is attempt 1. It shipped
 * for a round and it is what this change replaces.
 *
 * WHY THE FLAG WAS NEVER ENOUGH, which is the reason to pay attempt 1's price
 * rather than a matter of taste. `O_NONBLOCK` changes when a read RETURNS; it
 * does not change what the read returns. Bytes already sitting in the runner's
 * pipe are available, so they are read, and `NonInteractive::historyFrom()`
 * prepends them to the prompt of every spawned `-p` child. That is not
 * untidiness: it is an unbounded read of whatever handed this process
 * descriptor 0, concatenated into a prompt and sent to whatever provider is
 * configured — a build log piped into `phpunit` on a CI runner would go to a
 * model. Reproduced directly, PHP 8.3.6:
 * `printf 'MARKER\n' | php bin/candy-code -p "hi"` echoes `> MARKER` back
 * inside the turn. `/dev/null` reads empty, so replacing the descriptor closes
 * the blocking half and the prepend half at once.
 *
 * WHAT REFUTED ATTEMPT 2 SEPARATELY, kept because the guard it produced is
 * still load-bearing for other reasons. WHAT IT SAID: a flag can be cleared by
 * anything holding the same description, and this suite had such sites —
 * `new Tty(null, $injectedTermios)`, where `Tty::__construct()` is
 * `self::backend($stream ?? STDIN, $termios)` and the injected-Termios branch
 * of `PosixBackend::enableRawMode()` skips its own `isTty()` guard, so its
 * trailing `@stream_set_blocking($this->stream, false)` and `restore()`'s
 * matching `(…, true)` both landed on descriptor 0. MEASURED, PHP 8.3.6, three
 * takes each, that seam driven directly in a child whose fd 0 is a pipe: with
 * `null`, clear once the flag is set, still clear after `enableRawMode()`,
 * BLOCKED AGAIN after `restore()` — 3/3; with an explicit stream, fd 0's flag
 * never moves — 3/3; with NO `Termios` at all, also never moves — 3/3.
 *
 * WHAT IS TRUE NOW: this repair holds no flag, so no `new Tty(null, …)` can
 * erase it — the descriptor those sites would reach for is `/dev/null`, and
 * setting or clearing `O_NONBLOCK` on `/dev/null` changes nothing a child can
 * observe. WHY THAT CENSUS STILL EARNS ITS PLACE:
 * {@see \SugarCraft\Code\Tests\TtyStreamArgumentCensusTest} was never only
 * about this line. A `new Tty(null, …)` still wraps THIS process's fd 0 and
 * still puts a test in raw mode on a descriptor it does not own, and the way
 * that census was found matters more than what it guards — THREE SITES WERE
 * FOUND BY A GREP AND A FOURTH WAS NOT, because `grep -rn 'new Tty('` cannot
 * express `new \SugarCraft\Core\Util\Tty(null, …)`, which is how
 * `tests/ChatTest.php` spells it. It walks the token stream, it fails on an
 * argument list it cannot read to its close rather than skipping it, and it
 * carries known-answer fixtures for both spellings.
 *
 * WHAT THIS COSTS, stated because it is the half that has to be paid
 * deliberately:
 *
 *  - THE `\STDIN` CONSTANT IS A CLOSED RESOURCE for the rest of the run.
 *    `defined('STDIN')` stays true, so any code testing for the constant's
 *    presence rather than the handle's liveness is handed a dead resource.
 *    {@see \SugarCraft\Code\Tests\StdinConstantReaderCensusTest} is the roster
 *    of every reachable place that names descriptor 0 — this package's `src`
 *    and `bin` plus each sibling's `src` — and it is a test, so a new reader
 *    arrives red rather than arriving as a surprise. Its doc-block also
 *    carries the four THIRD-PARTY packages that name fd 0, one of which is
 *    inside PHPUnit's own dependency tree: `sebastian/environment`'s
 *    `Console::getNumberOfColumns()` is handed the closed handle and degrades
 *    to 80 columns, because `isInteractive()` opens with `is_resource()`.
 *  - IT IS DELIBERATELY NOT A `dup2`. The replacement handle is parked in
 *    `$GLOBALS` rather than a local, and that is load-bearing rather than
 *    belt-and-braces: PHPUnit `include_once`s this file from inside a private
 *    METHOD of `Application`, so a bare local here is a function-scoped
 *    variable that is freed on return — which closes fd 0 again. MEASURED,
 *    PHP 8.3.6 / PHPUnit 10.5.64, three takes each, two three-line bootstraps
 *    identical but for `$GLOBALS['__keep']` versus a bare `$keep`, each
 *    included from inside such a method, then `readlink('/proc/self/fd/0')`:
 *    `$GLOBALS` → `/dev/null` 3/3; the bare local → `false`, i.e. fd 0 closed,
 *    3/3.
 *
 * ONLY WHEN FD 0 IS NOT A TERMINAL, for two reasons rather than one. A
 * developer running the suite from a shell keeps their terminal, and a tty is
 * harmless anyway (`stream_isatty()` is the first thing `readStdinIfPiped()`
 * checks, and it returns null on it). It is also where descriptors 0, 1 and 2
 * most often ARE one description, and closing fd 0 there would be closing the
 * developer's own terminal out from under an interactive run.
 *
 * WHAT IT DOES TO E243: nothing, because E243 is CLOSED.
 * WHAT THIS SAID: "E243 stays NARROWED, not closed — a developer running the
 * suite from a real terminal skips this whole block, `\STDIN` stays open,
 * blocking and interactive, and the block E243 describes is still live there."
 * WHAT IS TRUE NOW: that sentence was written when
 * `HeadlessPermissionPrompt::__construct()` was `$this->in = $in ?? \STDIN;`.
 * It is `$this->in = $in ?? NonInteractive::stdinDefault();` — verified by
 * symbol — so the class shares the pin installed above rather than reading the
 * constant, and `tests/Cli/HeadlessPermissionPromptStdinDefaultTest.php` pins
 * that. The terminal case the sentence describes cannot arise any more: the
 * default is the suite's `php://memory` stream whether or not fd 0 is a tty.
 * WHY THE PARAGRAPH STILL EARNS ITS PLACE: the two `?? \STDIN` defaults were
 * one hazard family with one seam, and a reader who finds only the
 * `NonInteractive` half will not know the second one was folded into it rather
 * than left alone.
 *
 * Pinned by `tests/SuiteChildStdinIsolationTest.php`, which spawns the real
 * binary from a runner whose own stdin is an open, never-written pipe — and
 * runs the un-bootstrapped control through the same harness first, because
 * "it did not hang" is also what a harness that never started the child says —
 * and by `tests/SuiteChildStdinPrependResidualTest.php`, which does the same
 * with BYTES on that pipe and asserts they do not reach the child's prompt.
 * Both run the bootstrap in a child of their own, so no in-process seam can
 * reach them.
 */
if (!stream_isatty(\STDIN)) {
    fclose(\STDIN);
    // $GLOBALS, not a local: see the cost list above. This handle is what
    // occupies descriptor 0 for the rest of the run, and it has to outlive the
    // method PHPUnit includes this file from.
    // Windows has no /dev/null — its null device is NUL — and fopen() of a
    // missing path warns under the suite's failOnWarning before any caller
    // can notice the false handle.
    $GLOBALS['__candyCodeSuiteStdin'] = fopen(\PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r');
}

/*
 * The suite is hermetic against the terminal it runs in, INCLUDING its size.
 *
 * `TuiRenderer::getTerminalSize()` probes `(new Tty(STDOUT))->size()` whenever
 * its process-global cache is null, and every `Chat::view()` that carries no
 * explicit size reads that fallback through `Chat::rows()`/`Chat::cols()`. A
 * size-agnostic render was therefore asserting against the RUNNER: measured
 * in round 61, the published-mode full suite (STDOUT a small live tty) went
 * red on exactly two such tests — `CompactModelSummaryTest`'s "earliest
 * exchange is still verbatim" viewport assertion and `MouseModalGuardTest`'s
 * `pane:agents` bar fixture, both because the small `rows` clipped the top of
 * the render — while the linked-mode run of the same tree, same order, same
 * code (STDOUT a pipe, so the documented 60x200 fallback answers) stayed
 * green twice. Same binary, different terminal, different verdict; that is a
 * flake no reordering can fix, only hermeticity can.
 *
 * Pinning the documented fallback HERE, before the first test event, means no
 * size-agnostic render upstream of the first later `resetSizeCache()` can
 * reach the probe. That holds through the entire victims' window: the classes
 * that reset after this point live in `tests/Tui/*` and `tests/Workflows/`,
 * which path-sort after both victims. 200x60 is deliberately the SAME
 * viewport `getTerminalSize()` already answers for a non-tty STDOUT, so
 * nothing that passes today sees a change; what changes is that a tty runner
 * can no longer feed its window into a snapshot. Tests that want a specific
 * viewport still call `setSize()` themselves and are unaffected.
 *
 * The other half of the fix lives in `tests/App/AppModelTest.php`,
 * `tests/App/SlashMenuTabCompletionTest.php` and
 * `tests/App/HostedFrameReadsThePaneTest.php` — the size-touching classes
 * that run BEFORE the two victims: they re-pin to this default instead of
 * calling `resetSizeCache()`, because a reset hands the next size-agnostic
 * `view()` straight back to `Tty(STDOUT)` — which is the whole hole.
 * `tests/Tui/RendererTest.php` still exercises the null-cache fallback
 * explicitly; that probe path is its subject, taken in isolation, and it is
 * downstream of everything pinned here.
 *
 * `tests/TerminalSizeFallbackIsolationTest.php` pins this contract: it drives
 * the exact sequence — pinned default, size-agnostic render, forced small
 * ambient viewport. State the reach honestly: the pinned-default polarity
 * catches a re-introduced null handoff DETERMINISTICALLY ON TTY RUNNERS (the
 * published shape that went red), while on a pipe runner a reintroduced NULL
 * answers the same 60x200 fallback and stays silently green — the same
 * asymmetry as the original flake. That is why the same file also asserts the
 * fallback constant directly, with the probe armed by an explicit reset.
 */
TuiRenderer::setSize(200, 60);

/*
 * ...and the width COLUMNS advertises gets the same clearing the colour tier
 * above already had.
 *
 * Help::screen() re-wraps the help page when the probed terminal width
 * exceeds the 80-column authored budget, so a shell that exports COLUMNS
 * would run a DIFFERENT --help than CI's pipe does — every byte-identity pin
 * on the screen (HelpTest, CliLangCatalogueTest, the spawned-binary pins)
 * leans on the fallback shape, exactly like the colour pins above. The wide
 * render is not left untested for it: HelpTest drives it ON PURPOSE, arming
 * and clearing COLUMNS itself around each pin.
 *
 * The live arm matters the same way: since the width-defect fix Help also
 * probes the terminal window (TIOCGWINSZ through sugar-core's Tty) when no
 * credible COLUMNS is exported, so on a TTY runner an unpinned probe would
 * hand every default-shape pin the width of whatever terminal launched
 * phpunit. Pin the arm to its "cannot answer" verdict — the same neutrality
 * the env clearing above buys on a pipe — and let HelpTest arm a pretend
 * window per pin, exactly as it arms COLUMNS.
 */
putenv('COLUMNS');
unset($_ENV['COLUMNS'], $_SERVER['COLUMNS']);
\SugarCraft\Code\Cli\Help::pretendTerminalColumnsForTesting(false);

/*
 * No test may reach the developer's real clipboard. A mouse selection's
 * release returns a Cmd that, once evaluated, hands the text to the host's
 * clipboard tool ({@see \SugarCraft\Code\Support\SystemClipboard}) — and on a
 * workstation that is `tmux load-buffer -w` or `xclip`, so any test that runs
 * the Cmd would overwrite whatever the person running the suite last copied.
 * The seam is pinned to "no tool accepted it" for the whole process;
 * `tests/Support/SystemClipboardTest.php` re-arms it around the one test that
 * drives a real spawn against a stub binary.
 */
\SugarCraft\Code\Support\SystemClipboard::useRunnerForTesting(static fn (): bool => false);

/*
 * The windowed transcript's parity guard, for a whole run on demand:
 * CANDY_CODE_TRANSCRIPT_WINDOW_CHECK=1 paints every frame both windowed and
 * whole and throws on any difference in bytes, pictures, click zones, the
 * head and zone registries, scroll ceiling or selectable text (see
 * Renderer::setTranscriptWindowCheck()). Off by default: it doubles the cost
 * of every frame, which the suite's timing comparisons would notice.
 * Tests that switch the guard restore it to this default
 * (RenderMemoTest::windowCheckDefault()).
 */
if (getenv('CANDY_CODE_TRANSCRIPT_WINDOW_CHECK') === '1') {
    \SugarCraft\Code\Renderer::setTranscriptWindowCheck(true);
}
