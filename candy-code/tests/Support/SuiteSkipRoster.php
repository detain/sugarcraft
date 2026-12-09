<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Event\Code\Test;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;
use PHPUnit\Event\Test\Skipped;
use PHPUnit\Event\Test\SkippedSubscriber;
use PHPUnit\Event\TestSuite\Skipped as TestSuiteSkipped;
use PHPUnit\Event\TestSuite\SkippedSubscriber as TestSuiteSkippedSubscriber;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Tools\Sandbox\Bubblewrap;

/**
 * The suite's skip roster: WHICH tests are allowed to opt out of running, by
 * name, checked against what actually happened.
 *
 * ## Why this exists at all
 *
 * "The suite skips exactly one test" has been the canary for fifty-four rounds
 * of this plan -- the cheap, one-glance proof that a run was WHOLE and that the
 * assertion total beside it therefore means something. It was checked by eye,
 * every time, and it was asserted NOWHERE. A second skip appearing anywhere in
 * the tree silently re-bases the figure and every comparison made against it,
 * and the only thing standing between that and a plan full of incomparable
 * numbers was a human reading a summary line.
 *
 * ## Why it NAMES the test instead of counting to one
 *
 * A count of 1 is satisfied by ANY one skip. Swap the roster entry below for a
 * brand-new environment gate somewhere else in the tree and a counting guard
 * stays green while the suite is now running one fewer real test AND skipping
 * one it never skipped before. The roster is therefore a SET, compared by
 * identity, and the guard reports the difference in both directions:
 *
 *   1. a skip whose `Class::method` is not on the roster            -> red;
 *   2. more skip EVENTS than roster entries -- which is how a second
 *      data-provider row of an already-rostered method would slip past
 *      check 1, since rows collapse to one method key                -> red;
 *   3. a rostered test that RAN and did NOT skip -- the count moving
 *      DOWN is a re-base too, and it silently retires this guard's
 *      only positive evidence that it can see a skip at all          -> red;
 *   4. an entire test CLASS skipping                                 -> red.
 *
 * Check 3 fires only when the rostered test was actually PREPARED, so a
 * `--filter`ed run that never reaches it is silent rather than red. That is the
 * whole reason preparation is tracked separately from skipping.
 *
 * ## Why check 4 is a separate event family, and why it is UNCONDITIONALLY red
 *
 * The `Skipped: N` line PHPUnit prints is a SUM of two unrelated event families,
 * and reading it as one number is what this guard was built to stop. MEASURED in
 * `vendor/phpunit/phpunit/src/TextUI/Output/SummaryPrinter.php`: the figure is
 * `numberOfTestSuiteSkippedEvents() + numberOfTestSkippedEvents()`.
 *
 *  - `Test\Skipped` is one test opting out from its own body or from a
 *    requirement attribute. It has a `Class::method`, so it can be rostered.
 *  - `TestSuite\Skipped` is an entire CLASS opting out -- a `setUpBeforeClass()`
 *    that calls `markTestSkipped()`, or class-level `#[Requires…]` metadata.
 *    MEASURED in `Framework/TestSuite.php::invokeMethodsBeforeFirstTest()`: it
 *    emits `testSuiteSkipped()` and then `return false`, so the class's test
 *    methods never run and never emit `Test\Prepared` or `Test\Skipped` at all.
 *
 * That second family is the LARGER silent re-base of the two, and the roster was
 * blind to it for its whole first day. MEASURED on this box, PHP 8.3.6, PHPUnit
 * 10.5.64: a child suite of one two-method class skipping from
 * `setUpBeforeClass()` plus one ordinary passing test printed
 * `OK, but some tests were skipped! / Tests: 1, Assertions: 1, Skipped: 1` and
 * exited 0 -- the skipped class's TWO tests gone from the `Tests:` total, and
 * not one byte of roster output. The same harness, same session, with a
 * body-level skip and with an attribute skip, exited 1 and named both.
 *
 * It is unconditionally red rather than roster-able because there is no key to
 * roster it BY: `TestSuite\Skipped` carries a
 * {@see \PHPUnit\Event\TestSuite\TestSuite} value object, not a
 * {@see \PHPUnit\Event\Code\Test}, so {@see keyOf()} cannot accept it and the
 * `Class::method` roster has nothing to compare against. This suite has no
 * class-level skip today (checked) and the day it acquires one is a decision
 * about the suite floor that should be made deliberately, not absorbed.
 *
 * ## What it does on a non-Linux runner, stated rather than left to be
 * discovered
 *
 * The roster is a LINUX figure. MEASURED on this box, PHP 8.3.6, `PHP_OS_FAMILY`
 * `Linux`: two skips, the entries below. It cannot be a constant across platforms,
 * because a large family of gates in this suite reads procfs -- `commOf()` reads
 * `/proc/<pid>/comm`, `directChildPids()` reads `/proc/self/task/<tid>/children`
 * -- and every one of them fires on a kernel without it. Those gates observe the
 * real process tree; there is no double for "this kernel has no procfs", so they
 * cannot be replaced by one (E438 measured this and it is why E413 was refuted
 * rather than implemented).
 *
 * So: **off Linux this guard REPORTS and does not fail.** It writes the same
 * diagnostic to STDERR, headed by a line saying the roster was measured on Linux
 * and is not being enforced on this platform, and leaves the exit code alone.
 * That is safe rather than lax because the other half of the pair already
 * exists: `BackgroundSupervisorReapTest::testThisSuiteIsNotOptedIntoAnyNonLinuxCiRunner()`
 * reds the day `candy-code` is added to `WINDOWS_LIBS` or `MACOS_LIBS` in
 * `scripts/affected-libs.php`, i.e. the day a non-Linux runner could produce a
 * figure anyone quotes. Until then a non-Linux run is a developer's own box, and
 * reddening it would be asserting a number nobody measures.
 *
 * ## How it fails a run, and why not from inside a test method
 *
 * Skips happen throughout the run, in file-discovery order. A test asserting on
 * them can only see the ones that ran BEFORE it, so a plain test placed anywhere
 * in `tests/` is blind to roughly half the tree -- which is a guard that looks
 * like a guard and is not one. The check therefore runs from a shutdown handler
 * armed by {@see install()}, after the last event, and `exit(1)` from a shutdown
 * function does change the process status (MEASURED, PHP 8.3.6: a script whose
 * body is `exit(0)` and whose shutdown handler is `exit(7)` exits 7).
 *
 * Three things keep that handler from firing where it should not, and it is
 * worth being exact about which of them is load-bearing, because the obvious
 * answer is wrong.
 *
 *  - WHAT THIS USED TO SAY: that the handler "is armed only if the subscribers
 *    actually registered, so the several test files that
 *    `require tests/bootstrap.php` in a plain child PHP process -- no PHPUnit,
 *    no event facade -- arm nothing". WHAT IS TRUE NOW: registration SUCCEEDS in
 *    a plain child. MEASURED on this box, PHP 8.3.6 -- a `php` script whose only
 *    statement is `require tests/bootstrap.php` reports `live()` non-null and
 *    exits 0. `PHPUnit\Event\Facade` is autoloadable straight out of `vendor/`
 *    and an unsealed facade accepts subscribers from anyone. So the `try`/`catch`
 *    around registration STILL EARNS ITS PLACE -- it is what makes a SEALED
 *    facade, or a PHPUnit that moved the class, a no-op instead of a fatal in
 *    every one of those children -- but it is not what keeps them quiet.
 *  - What actually keeps them quiet is the NEXT one: {@see report()} returns
 *    null when no test was ever prepared. In a plain child nothing is prepared,
 *    nothing is skipped, and there is nothing to judge. This is the load-bearing
 *    half, and it is pinned by
 *    {@see \SugarCraft\Code\Tests\SuiteSkipRosterTest::testAPlainChildProcessThatRequiresTheBootstrapExitsZero()}.
 *  - it returns immediately in a `pcntl_fork()`ed child. This suite forks a
 *    great deal, a child inherits the parent's shutdown handlers, and a child
 *    that exited 1 because of its PARENT's skip bookkeeping would be a fault
 *    injected by the guard itself. The owning pid is captured at arm time.
 *
 * The cost of enforcing from a shutdown handler, stated because it is not
 * obvious: `exit(1)` from one ABORTS every shutdown function registered after
 * it. MEASURED, PHP 8.3.6: of two handlers, the first calling `exit(3)`, the
 * second never runs and the process exits 3. This handler is armed from the
 * first statement of `tests/bootstrap.php`, so it precedes the
 * `register_shutdown_function` in `src/Cli/Bootstrap.php` that stops MCP
 * servers -- on a VIOLATING run those children are left unstopped. That is
 * accepted rather than fixed: the run is already red and already
 * non-comparable, and moving the verdict earlier would make it blind to the
 * back half of the tree, which is the whole reason it lives here.
 *
 * The mechanism end to end -- registration, accumulation, verdict, shutdown,
 * exit status -- is pinned in BOTH polarities by
 * {@see \SugarCraft\Code\Tests\SuiteSkipRosterTest}, which drives a real child
 * `phpunit` over a synthetic suite: one that skips off-roster (must exit
 * non-zero and name the test) and one that does not (must exit zero). An
 * assertion that a run was clean is worth nothing unless something in the same
 * test proves the scanner can still see a dirty one.
 */
final class SuiteSkipRoster
{
    /**
     * The one {@see EXPECTED} key whose rostering is a function of the vendor
     * layout, as a constant so the table and {@see expectedForLayout()} cannot
     * drift apart.
     */
    private const CONDITIONAL =
        'SugarCraft\Code\Tests\Tools\BuiltIn\GitignoreAwarenessTest::testTheMonorepoPathRepoSymlinksAreNotFollowed';

    /**
     * The second conditionally-rostered key: the W7.7 live sglang smoke, whose
     * arm is an environment variable rather than the vendor layout. Same
     * mechanism as {@see CONDITIONAL} — {@see liveSglangSmokeArmed()} mirrors
     * the test body's own gate, and {@see expectedForLayout()} lifts the entry
     * out of the roster exactly when that predicate says the test will RUN.
     */
    private const LIVE_SGLANG_SMOKE =
        'SugarCraft\Code\Tests\Integration\LiveSglangSmokeTest::testTheLiveDiscoveryLadderNamesSglangDiffusion';

    /**
     * The DST-1 built-phar smoke key: the heavy release arm of
     * {@see \SugarCraft\Code\Tests\Integration\PharCompatTest}, gated on
     * `CANDY_CODE_PHAR` naming a built archive. Same mechanism as
     * {@see LIVE_SGLANG_SMOKE} — {@see builtPharSmokeArmed()} is the gate the
     * test body itself calls, so predicate and skip cannot drift.
     */
    private const PHAR_SMOKE =
        'SugarCraft\Code\Tests\Integration\PharCompatTest::testTheBuiltPharBehavesLikeTheInstalledApplication';

    /**
     * The DST-1 premise key: the glob-vs-scandir asymmetry test, which can only
     * mint its fixture archive where the phar extension can write. The body
     * gate calls {@see pharWritingPossible()} directly.
     */
    private const PHAR_PREMISE =
        'SugarCraft\Code\Tests\Integration\PharCompatTest::testTheMeasuredPremiseGlobSeesNothingInsideAPharAndScandirDoes';

    /**
     * The C-SES-6.a key: the renamed-install fallback arm, which mints a real
     * miniature archive exactly like the premise test's fixture and so rides
     * the SAME gate — the body calls {@see pharWritingPossible()} directly.
     */
    private const PHAR_RENAME =
        'SugarCraft\Code\Tests\Integration\PharCompatTest::testARenamedPharBootsItsOwnArchiveThroughTheMapPharFallback';

    /**
     * The C-TOOL-6.c jail key: the scripted child's jail arm can only run
     * where bubblewrap actually starts. Same mechanism as
     * {@see LIVE_SGLANG_SMOKE} — {@see scriptJailRuns()} IS the gate the test
     * body calls, and {@see expectedForLayout()} lifts the entry exactly when
     * the probe answers that the jail runs.
     */
    private const SCRIPT_JAIL =
        'SugarCraft\Code\Tests\Tools\Script\ScriptRunnerTest::testTheJailBlocksProjectWritesAndNetworkButTheBridgeStillAnswers';

    /**
     * The C-TOOL-6.d jail key: the SCRIPT TOOL's own end-to-end arm can only
     * run where bubblewrap actually starts, for exactly the reason stated on
     * {@see SCRIPT_JAIL} — same predicate, same lift. The tool layer adds a
     * nested Read/Write through the bridge under the jail, which is the arm
     * the runner's own jail test does not cover.
     */
    private const SCRIPT_JAIL_TOOL =
        'SugarCraft\Code\Tests\Tools\BuiltIn\ScriptToolTest::testAJailedEndToEndRunReadsAndEditsThroughTheBridge';

    /**
     * The C-TUI-6.d Windows keys: the Bash smoke arms can only run on a real
     * Windows runner, where the Git-for-Windows locate ladder and the
     * taskkill tree ladder exist to be driven — {@see windowsSmokeRuns()} IS
     * the gate the bodies call, and {@see expectedForLayout()} lifts all
     * three entries exactly where it answers true (the windows-smoke CI job).
     * On this Linux box they are dormant skips, never silent absences.
     */
    private const WINDOWS_BASH_VERBATIM =
        'SugarCraft\Code\Tests\Windows\WindowsBashSmokeTest::testBashAnswersAGitForWindowsLineVerbatim';

    /**
     * The C-TUI-6.d Windows key: the timeout tree-kill leg needs the real
     * `taskkill /T /F` ladder, which only exists on a Windows runner. Same
     * predicate and lift as {@see WINDOWS_BASH_VERBATIM}.
     */
    private const WINDOWS_BASH_TREE_KILL =
        'SugarCraft\Code\Tests\Windows\WindowsBashSmokeTest::testTheTimeoutKillsTheWholeProcessTree';

    /**
     * The C-TUI-6.d Windows key: PtyRun's ConPTY leg needs a real ConPTY host
     * (`Windows 10 1809+`, PHP 8.4, ext-ffi), which only the windows-smoke CI
     * job is. Same predicate and lift as {@see WINDOWS_BASH_VERBATIM}.
     */
    private const WINDOWS_PTYRUN_CONPTY =
        'SugarCraft\Code\Tests\Windows\WindowsPtyRunSmokeTest::testPtyRunDrivesAReadPromptOverConPty';

    /**
     * The Windows capture-pipe key: a proc_open pipe that blocks despite
     * stream_set_blocking(false) exists only on Windows, so the
     * WindowsPipes::readAvailable() live leg needs a Windows runner. Same
     * predicate and lift as {@see WINDOWS_BASH_VERBATIM}.
     */
    private const WINDOWS_CAPTURE_PIPE =
        'SugarCraft\Code\Tests\Windows\WindowsBashSmokeTest::testCaptureReadsDoNotBlockOnASilentLivePipe';

    /**
     * The Windows chatty-child key: the capture arm's every-pass deadline
     * check runs only on a Windows PHP runtime. Same predicate and lift as
     * {@see WINDOWS_BASH_VERBATIM}.
     */
    private const WINDOWS_CHATTY_TIMEOUT =
        'SugarCraft\Code\Tests\Windows\WindowsBashSmokeTest::testAChildThatNeverStopsWritingStillTimesOut';

    /**
     * The CIF-9 Windows async tree-kill key: killTreeAsync()'s loop-polled
     * MSYS step and walk need a real Git-for-Windows bash and taskkill, which
     * only a Windows runner has. Same predicate and lift as
     * {@see WINDOWS_BASH_VERBATIM}.
     */
    private const WINDOWS_ASYNC_TREE_KILL =
        'SugarCraft\Code\Tests\Windows\WindowsBashSmokeTest::testKillTreeAsyncKillsTheWholeProcessTreeOnTheLoop';

    /**
     * The LANE-CC macOS keys: the native-setsid preference pin can only
     * prefer a wrapper that exists, and stock macOS ships no setsid(1) — the
     * body calls {@see ProcessContainment::locateOnPath()} itself and skips
     * under the same predicate, and {@see expectedForLayout()} lifts the
     * entry exactly where that locate finds the binary (Linux, every ubuntu
     * runner). Same shape as the jail and Windows families: the predicate IS
     * the body gate, so the roster never licenses a silent absence elsewhere.
     */
    private const SETSID_PREFERENCE =
        'SugarCraft\Code\Tests\Support\ProcessContainmentPhpSetsidTest::testARealSetsidIsStillPreferredWhenPresent';

    /**
     * The root-temp-dir child keys: `SuiteRootRunRefusalTest` proves the
     * bootstrap refuses `TMPDIR=/` by starting a child php with exactly that
     * environment, which proves something only where php itself can start
     * with it. Swoole 6.2.0 aborts every CLI php started with `TMPDIR=/`
     * before a line of PHP runs (`std::out_of_range`, exit 134; measured
     * 2026-11-21), so on a host with it loaded the child dies before the guard
     * can refuse anything. {@see rootTmpdirChildStarts()} IS the gate both
     * bodies call, and {@see expectedForLayout()} lifts both entries wherever
     * it answers true (CI, and any host without such an extension).
     */
    private const ROOT_TMPDIR_REFUSAL =
        'SugarCraft\Code\Tests\SuiteRootRunRefusalTest::testAChildBootstrapWithTmpdirRootRefusesTheLaunch';

    /** The hatch arm of the same child, under the same predicate and lift as {@see ROOT_TMPDIR_REFUSAL}. */
    private const ROOT_TMPDIR_HATCH =
        'SugarCraft\Code\Tests\SuiteRootRunRefusalTest::testAChildBootstrapWithTheHatchStillRefusesTheTempRoot';

    /**
     * The tests this suite is allowed to skip, `Class::method` => why.
     *
     * Every entry is conditional on a layout, environment or platform gate -- the
     * former unconditional placeholder (McpClient::loadConfig()'s read-failure arm)
     * was replaced by a real test and deleted, so no entry skips on every runner.
     *
     * The first is LAYOUT-CONDITIONAL, and the condition is implemented, not
     * merely described: {@see expectedForLayout()} lifts it out of the roster
     * a run is actually judged against exactly when {@see hasPathRepoSymlinks()}
     * finds symlinks under `vendor/sugarcraft` -- CI's injected path-repo
     * layout, where the test runs and asserts instead of skipping. Where the
     * siblings resolved from packagist the farm holds only real directories,
     * the test skips itself, and the entry is rostered. The const itself keeps
     * every entry so the name-existence loop in `SuiteSkipRosterTest` still
     * polices both names; it is {@see install()} that hands the constructor
     * the layout-computed subset.
     *
     * The second is ENV-CONDITIONAL on the same mechanism: the W7.7 live smoke
     * skips while `CANDY_CODE_LIVE_SGLANG` differs from `1` (every normal run,
     * so the local and CI floors count it as a skip) and runs against the live
     * server once the operator arms it, at which point
     * {@see liveSglangSmokeArmed()} drops it from the effective roster — the
     * test-only env deliberately unread by `src/`, so `EnvRosterDriftTest`
     * (which censuses `src/` and `bin/`) demands no docs/ENVIRONMENT.md row
     * for it.
     *
     * The DST-1 pair is conditional on the same mechanism: the heavy built-phar
     * smoke skips while `CANDY_CODE_PHAR` names no existing archive, and the
     * premise test skips where the process cannot mint a fixture archive
     * (`phar.readonly` armed, or the extension absent). Both gates are
     * implemented, not described — `builtPharSmokeArmed()` and
     * `pharWritingPossible()` are the very predicates the test bodies call, and
     * {@see expectedForLayout()} lifts each entry exactly when it reads armed.
     * The C-SES-6.a renamed-install arm mints its miniature the same way the
     * premise does, so its key rides `pharWritingPossible()` too — the two
     * phar-writing entries lift and rejoin the roster together.
     *
     * The C-TOOL-6.c jail entry is conditional the same way again: it is
     * rostered wherever `scriptJailRuns()` cannot start bubblewrap (no bwrap
     * on PATH, or a kernel that refuses the user namespaces it needs — the
     * common Debian/Ubuntu posture), where the jail arm skips itself. On a
     * runner where the probe answers, the entry lifts and the jail assertions
     * judge the child for real.
     */
    public const EXPECTED = [
        self::CONDITIONAL
            => 'conditional layout gate: rostered only while vendor/sugarcraft holds no path-repo '
                . 'symlinks -- the packagist-resolved checkout, where the test skips itself. '
                . 'expectedForLayout() drops it from the effective roster the moment the symlinks '
                . 'are present, as they are wherever CI injects the path repositories, and the '
                . 'test runs and asserts there; hasPathRepoSymlinks() mirrors the test body\'s own '
                . 'gate exactly',
        self::LIVE_SGLANG_SMOKE
            => 'conditional live-smoke gate: rostered while CANDY_CODE_LIVE_SGLANG differs from 1 '
                . '-- every ordinary run, where the W7.7 smoke skips itself. '
                . 'expectedForLayout() drops it the moment liveSglangSmokeArmed() reads the armed '
                . 'env and the test runs its GET-only ladder against the real server instead; the '
                . 'predicate mirrors the test body\'s own gate exactly',
        self::PHAR_SMOKE
            => 'conditional built-phar gate: rostered while CANDY_CODE_PHAR does not name an '
                . 'existing archive -- every ordinary run, where the DST-1 heavy release smoke '
                . 'skips itself. expectedForLayout() drops it the moment builtPharSmokeArmed() '
                . 'points at a built phar (the release workflow, or a local build with '
                . 'CANDY_CODE_PHAR exported), where the smoke boots the real archive instead; '
                . 'the predicate IS the gate the test body calls, so the two cannot drift',
        self::PHAR_PREMISE
            => 'conditional phar-writing gate: rostered while this process cannot mint a '
                . 'fixture archive (phar.readonly armed, or the phar extension absent) -- the '
                . 'DST-1 premise test skips itself there. Where pharWritingPossible() is true the '
                . 'test runs and asserts the measured asymmetry (glob reads nothing under '
                . 'phar://, scandir does), and expectedForLayout() lifts the entry; again the '
                . 'predicate IS the body gate',
        self::PHAR_RENAME
            => 'conditional phar-writing gate: rostered while this process cannot mint a '
                . 'fixture archive -- the C-SES-6.a renamed-install arm needs the same '
                . 'new-Phar() mint as the premise test, so it skips on the same predicate it '
                . 'calls in its body, and expectedForLayout() lifts both together wherever '
                . 'pharWritingPossible() is true',
        self::SCRIPT_JAIL
            => 'conditional jail gate: rostered while this process cannot start bubblewrap -- no '
                . 'bwrap on PATH, or a kernel refusing the user namespaces it needs. The '
                . 'C-TOOL-6.c jail arm skips itself there; where scriptJailRuns() probes the same '
                . 'two-stage start the backend answers and finds it runs, the test asserts the '
                . 'jailed script loses project writes and network but keeps its fd-3 bridge, and '
                . 'expectedForLayout() lifts the entry; the predicate IS the body gate',
        self::SCRIPT_JAIL_TOOL
            => 'conditional jail gate (C-TOOL-6.d): the Script TOOL end-to-end arm needs the same '
                . 'working bubblewrap as the runner jail key above, and skips under the same '
                . 'scriptJailRuns() predicate its body calls; where the probe answers that the '
                . 'jail starts, the test Reads and Writes a temp file through the bridge from a '
                . 'confined child, and expectedForLayout() lifts both entries together',
        self::WINDOWS_BASH_VERBATIM
            => 'conditional platform gate (C-TUI-6.d): rostered while this host is not Windows — '
                . 'the Bash arm drives a real Git-for-Windows bash.exe and asserts the cmd.exe '
                . 'shapes (%PATH%, !x) survive it verbatim. windowsSmokeRuns() IS the body gate; '
                . 'the windows-smoke CI job runs on a Windows runner where the lift drops this '
                . 'entry and the assertion judges live',
        self::WINDOWS_BASH_TREE_KILL
            => 'conditional platform gate (C-TUI-6.d): the timeout leg proves the taskkill /T /F '
                . 'tree ladder really collects backgrounded grandchildren on Windows, which only '
                . 'a Windows runner has. Same windowsSmokeRuns() body gate and same lift as '
                . 'WINDOWS_BASH_VERBATIM',
        self::WINDOWS_PTYRUN_CONPTY
            => 'conditional platform gate (C-TUI-6.d): the PtyRun leg drives `read` over a real '
                . 'ConPTY allocation, which needs the Windows API this host does not have; the '
                . 'windows-smoke CI job (PHP 8.4 + ext-ffi on windows-latest) runs the same body '
                . 'under the same predicate, and expectedForLayout() lifts all three C-TUI-6.d '
                . 'entries together wherever windowsSmokeRuns() is true',
        self::WINDOWS_CAPTURE_PIPE
            => 'conditional platform gate: a proc_open pipe that blocks despite '
                . 'stream_set_blocking(false) exists only on Windows, and the leg proves '
                . 'WindowsPipes::readAvailable() answers at once on one. Same windowsSmokeRuns() '
                . 'body gate and same lift as WINDOWS_BASH_VERBATIM',
        self::WINDOWS_CHATTY_TIMEOUT
            => 'conditional platform gate: the Windows capture arm (fstat-driven reads) runs only '
                . 'on a Windows PHP runtime, and the leg proves a child that never stops writing '
                . 'still hits its deadline there. Same windowsSmokeRuns() body gate and same lift '
                . 'as WINDOWS_BASH_VERBATIM',
        self::WINDOWS_ASYNC_TREE_KILL
            => 'conditional platform gate (CIF-9): the async leg proves killTreeAsync() collects '
                . 'backgrounded grandchildren on Windows with its MSYS step and walk polled on the '
                . 'loop, which needs a real Git-for-Windows bash and taskkill. Same '
                . 'windowsSmokeRuns() body gate and same lift as WINDOWS_BASH_VERBATIM',
        self::SETSID_PREFERENCE
            => 'conditional platform gate (LANE-CC macOS): rostered while no native setsid(1) is '
                . 'located on PATH — stock macOS ships none, so the preference pin skips itself '
                . 'there. Where ProcessContainment::locateOnPath("setsid") is non-empty (Linux, '
                . 'including this box and the ubuntu CI legs) expectedForLayout() lifts the entry '
                . 'and the pin asserts native-wrapper preference for real; the predicate IS the '
                . 'body gate',
        self::ROOT_TMPDIR_REFUSAL
            => 'conditional host gate: rostered while php itself cannot start with TMPDIR=/ on '
                . 'this host (swoole 6.2.0 aborts every CLI php so started, exit 134), so the '
                . 'child dies before the guard it exists to prove can refuse anything. Where '
                . 'rootTmpdirChildStarts() answers true (CI, and any host without such an '
                . 'extension) expectedForLayout() lifts the entry and the child judges the '
                . 'refusal for real; the predicate IS the body gate',
        self::ROOT_TMPDIR_HATCH
            => 'conditional host gate: the hatch arm of the same TMPDIR=/ child, under the same '
                . 'rootTmpdirChildStarts() body gate and the same lift as ROOT_TMPDIR_REFUSAL',
        'SugarCraft\Code\Tests\Cli\HelpTest::testAPoisonedCataloguePageIsSanitizedWithoutLosingItsRows'
            => 'accepted local red quarantine (owner ruling 2026-11-18, "HelpTest poison"): the body '
                . 'is kept unchanged and skips itself with markTestSkipped() until the poisoned-catalogue '
                . 'sanitizing lands; remove this row together with that skip',
    ];

    private static ?self $live = null;

    /** @var array<string,string> every skip EVENT, full test id => message */
    private array $skipEvents = [];

    /** @var array<string,true> roster keys (Class::method) that skipped */
    private array $skippedKeys = [];

    /** @var array<string,true> roster keys that reached preparation */
    private array $preparedKeys = [];

    /**
     * Every `TestSuite\Skipped` event, suite name => message.
     *
     * A separate bucket from {@see $skipEvents} because it is a separate PHPUnit
     * event family with no `Class::method` to roster by; see check 4 in the
     * class doc-block.
     *
     * @var array<string,string>
     */
    private array $suiteSkips = [];

    /**
     * @param array<string,string> $expected roster, `Class::method` => why
     * @param string               $osFamily the value of `PHP_OS_FAMILY` to
     *                                       judge by; a parameter so the
     *                                       non-Linux arm is reachable from a
     *                                       test on this Linux box
     */
    public function __construct(
        private readonly array $expected = self::EXPECTED,
        private readonly string $osFamily = \PHP_OS_FAMILY,
    ) {
    }

    /**
     * Install the roster on the live PHPUnit run.
     *
     * Called from `tests/bootstrap.php`, which PHPUnit loads BEFORE it seals the
     * event facade (`Application::run()` loads the bootstrap script and seals
     * later in the same method), so subscriber registration from there is legal.
     * A sealed facade, a missing facade, or anything else that throws means this
     * is not a PHPUnit run at all and there is nothing to observe: the failure is
     * swallowed and nothing is armed.
     */
    public static function install(): void
    {
        if (self::$live !== null) {
            return;
        }

        // The vendor layout, the live-smoke env gate, and the DST-1 phar gates
        // decide which conditional entries are part of the roster this run is
        // judged against (see expectedForLayout()).
        $roster = new self(self::expectedForLayout(\dirname(__DIR__, 2) . '/vendor/sugarcraft'));

        try {
            EventFacade::instance()->registerSubscribers(
                new class($roster) implements PreparedSubscriber {
                    public function __construct(private readonly SuiteSkipRoster $roster)
                    {
                    }

                    public function notify(Prepared $event): void
                    {
                        $this->roster->recordPrepared(SuiteSkipRoster::keyOf($event->test()));
                    }
                },
                new class($roster) implements SkippedSubscriber {
                    public function __construct(private readonly SuiteSkipRoster $roster)
                    {
                    }

                    public function notify(Skipped $event): void
                    {
                        $this->roster->recordSkip(
                            $event->test()->id(),
                            SuiteSkipRoster::keyOf($event->test()),
                            $event->message(),
                        );
                    }
                },
                new class($roster) implements TestSuiteSkippedSubscriber {
                    public function __construct(private readonly SuiteSkipRoster $roster)
                    {
                    }

                    public function notify(TestSuiteSkipped $event): void
                    {
                        $this->roster->recordSuiteSkip(
                            $event->testSuite()->name(),
                            $event->message(),
                        );
                    }
                },
            );
        } catch (\Throwable) {
            return;
        }

        self::$live = $roster;
        $ownerPid   = getmypid();

        register_shutdown_function(static function () use ($roster, $ownerPid): void {
            // A pcntl_fork()ed child inherits this handler. Its exit status
            // belongs to whatever the fork was for, never to the parent's
            // bookkeeping.
            if (getmypid() !== $ownerPid) {
                return;
            }

            $report = $roster->report();
            if ($report === null) {
                return;
            }

            fwrite(\STDERR, \PHP_EOL . $report . \PHP_EOL);

            if ($roster->enforces()) {
                exit(1);
            }
        });
    }

    /** The live roster of this run, or null when nothing was installed. */
    public static function live(): ?self
    {
        return self::$live;
    }

    /**
     * The roster key for a test: `Class::method` for a test method, and the
     * event's own id for anything else PHPUnit can skip.
     *
     * Data-provider rows share one key by design -- a provider's rows are one
     * test as far as "which test is allowed to skip" is concerned. What that
     * loses is caught by the event-count check in {@see report()} instead.
     */
    public static function keyOf(Test $test): string
    {
        if ($test instanceof TestMethod) {
            return $test->className() . '::' . $test->methodName();
        }

        return $test->id();
    }

    /**
     * True when `vendor/sugarcraft` is a path-repo SYMLINK farm: false when the
     * directory is absent, and false when it holds only real directories.
     *
     * Byte-exact mirror of the self-skip gate in
     * {@see \SugarCraft\Code\Tests\Tools\BuiltIn\GitignoreAwarenessTest::testTheMonorepoPathRepoSymlinksAreNotFollowed()}
     * -- an absent farm and a packagist farm both yield zero `is_link()` hits,
     * and the test marks itself skipped; one symlink makes it run and assert.
     * The roster may only hold the entry to that test's account when the same
     * predicate says the skip will actually happen.
     */
    public static function hasPathRepoSymlinks(string $linkFarm): bool
    {
        return array_filter(glob($linkFarm . '/*') ?: [], 'is_link') !== [];
    }

    /**
     * Whether the W7.7 live smoke will RUN this process: the same
     * `CANDY_CODE_LIVE_SGLANG=1` reading the test body makes through its
     * `liveBase()` gate, spelled here so the roster may only hold the entry to
     * that test's account when the predicate says the skip will actually happen.
     */
    public static function liveSglangSmokeArmed(): bool
    {
        return getenv('CANDY_CODE_LIVE_SGLANG') === '1';
    }

    /**
     * Whether the DST-1 built-phar smoke will RUN this process: `CANDY_CODE_PHAR`
     * naming an existing file. This is not a mirror of the test body's gate —
     * it IS the gate: {@see \SugarCraft\Code\Tests\Integration\PharCompatTest}
     * calls this predicate directly, so roster and skip cannot drift apart.
     */
    public static function builtPharSmokeArmed(): bool
    {
        $path = getenv('CANDY_CODE_PHAR');

        return \is_string($path) && $path !== '' && is_file($path);
    }

    /**
     * Whether this process can mint a fixture phar at all: the phar extension
     * loaded and `phar.readonly` not armed. Read the same way the build tool
     * reads it (`tools/build-phar.php` refuses the same shape with the same
     * boolean filter), and called directly by the premise test's body gate.
     */
    public static function pharWritingPossible(): bool
    {
        if (!\extension_loaded('phar')) {
            return false;
        }

        $readonly = ini_get('phar.readonly');

        return !($readonly !== '' && filter_var($readonly, FILTER_VALIDATE_BOOLEAN));
    }

    /**
     * Whether this process can start the bubblewrap jail at all:
     * {@see Bubblewrap::probe()} run through a capture path that leaves no
     * stderr on the test runner. This IS the gate, not a mirror of it —
     * `ScriptRunnerTest`'s jail arm calls this predicate directly, so roster
     * and skip cannot drift. The verdict is process-memoised here on top of
     * the backend's own per-binary memo: the roster computation and the test
     * body share the ONE real `bwrap -- /bin/true` spawn, and a host that
     * refuses the namespaces answers the same way for both.
     */
    public static function scriptJailRuns(): bool
    {
        static $verdict = null;

        if ($verdict !== null) {
            return $verdict;
        }

        $jail = Bubblewrap::new(network: false);

        return $verdict = $jail->probe(static function (string $command): array {
            $pipes = [];
            $process = proc_open(
                ['/bin/sh', '-c', $command],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );

            if (!\is_resource($process)) {
                return ['exitCode' => 127, 'stderr' => 'the jail probe could not be spawned'];
            }

            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);

            return ['exitCode' => proc_close($process), 'stderr' => (string) $stderr];
        }) === null;
    }

    /**
     * Whether a php child can start at all with `TMPDIR=/`: `php -r 'exit(0);'`
     * in the same minimal environment the root-refusal children get, minus the
     * bootstrap, so the answer is about php starting and never about the guard
     * (a neutered guard still answers true here, and its tests run and go red).
     * This IS the gate `SuiteRootRunRefusalTest`'s two child arms call. A
     * spawn that cannot even be made answers true, so the tests run and report
     * the real failure rather than skipping it away. Process-memoised: the
     * roster computation and the two bodies share one spawn.
     */
    public static function rootTmpdirChildStarts(): bool
    {
        static $verdict = null;

        if ($verdict !== null) {
            return $verdict;
        }

        $pipes = [];
        $process = proc_open(
            [\PHP_BINARY, '-r', 'exit(0);'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => '/usr/bin:/bin', 'TMPDIR' => '/'],
        );

        if (!\is_resource($process)) {
            return $verdict = true;
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return $verdict = proc_close($process) === 0;
    }

    /**
     * Whether the C-TUI-6.d Windows smoke arms run instead of skipping: they
     * drive real Git-for-Windows bash.exe, the real `taskkill` tree ladder,
     * and a real ConPTY allocation, none of which exist on this Linux box.
     * The gate is the platform itself — {@see expectedForLayout()} lifts the
     * three rostered entries exactly where this answers true, and the test
     * bodies call THIS method, so skip and roster cannot drift. The
     * windows-smoke CI job is the runner where the assertions execute; on
     * every other shape the entries stay dormant skips, never silent
     * absences. No spawn, no FFI here — one string comparison.
     */
    public static function windowsSmokeRuns(): bool
    {
        return \PHP_OS_FAMILY === 'Windows';
    }

    /**
     * The roster this checkout's layout and environment can be judged against:
     * {@see EXPECTED} minus the layout-conditional entry wherever the path-repo
     * symlinks are present and the conditional test RUNS instead of skipping,
     * and minus the env-conditional live-smoke entry wherever the live gate is
     * armed and that test RUNS instead of skipping.
     *
     * {@see install()} feeds this to the constructor. Expressing the conditions
     * on the roster side -- rather than forcing one layout or one shell to
     * tolerate the other's skip behaviour -- is what lets a single suite be
     * green in every shape: CI's symlink farm with every gate unarmed judges
     * against the canary plus each dormant conditional (the live smoke and the
     * built-phar smoke), a packagist checkout adds the layout-conditional skip,
     * and on a runner whose `phar.readonly` is armed the premise test and the
     * C-SES-6.a renamed-install arm join the skipping set too; an armed
     * operator or release run drops exactly the entries whose tests RUN, so
     * their live assertions judge clean. Checks 1-3
     * stay fully armed for every key on the effective roster either way.
     *
     * @return array<string,string>
     */
    public static function expectedForLayout(string $linkFarm): array
    {
        $effective = self::EXPECTED;

        if (self::hasPathRepoSymlinks($linkFarm)) {
            unset($effective[self::CONDITIONAL]);
        }

        if (self::liveSglangSmokeArmed()) {
            unset($effective[self::LIVE_SGLANG_SMOKE]);
        }

        if (self::builtPharSmokeArmed()) {
            unset($effective[self::PHAR_SMOKE]);
        }

        if (self::pharWritingPossible()) {
            unset($effective[self::PHAR_PREMISE]);
            unset($effective[self::PHAR_RENAME]);
        }

        if (self::scriptJailRuns()) {
            unset($effective[self::SCRIPT_JAIL]);
            unset($effective[self::SCRIPT_JAIL_TOOL]);
        }

        if (self::windowsSmokeRuns()) {
            unset($effective[self::WINDOWS_BASH_VERBATIM]);
            unset($effective[self::WINDOWS_BASH_TREE_KILL]);
            unset($effective[self::WINDOWS_PTYRUN_CONPTY]);
            unset($effective[self::WINDOWS_CAPTURE_PIPE]);
            unset($effective[self::WINDOWS_CHATTY_TIMEOUT]);
            unset($effective[self::WINDOWS_ASYNC_TREE_KILL]);
        }

        if (ProcessContainment::locateOnPath('setsid') !== '') {
            unset($effective[self::SETSID_PREFERENCE]);
        }

        if (self::rootTmpdirChildStarts()) {
            unset($effective[self::ROOT_TMPDIR_REFUSAL]);
            unset($effective[self::ROOT_TMPDIR_HATCH]);
        }

        return $effective;
    }

    public function recordPrepared(string $key): void
    {
        $this->preparedKeys[$key] = true;
    }

    public function recordSkip(string $id, string $key, string $message): void
    {
        $this->skipEvents[$id] = $message;
        $this->skippedKeys[$key] = true;
    }

    /** Record an entire test class opting out. See check 4. */
    public function recordSuiteSkip(string $suiteName, string $message): void
    {
        $this->suiteSkips[$suiteName] = $message;
    }

    /** @return array<string,string> suite name => why, for every skipped CLASS */
    public function suiteSkips(): array
    {
        return $this->suiteSkips;
    }

    /** True when a verdict of this roster is allowed to fail the run. */
    public function enforces(): bool
    {
        return $this->osFamily === 'Linux';
    }

    /** @return list<string> skips whose test is not on the roster */
    public function unexpectedSkips(): array
    {
        $out = [];
        foreach (array_keys($this->skippedKeys) as $key) {
            if (!\array_key_exists($key, $this->expected)) {
                $out[] = $key;
            }
        }

        return $out;
    }

    /** @return list<string> rostered tests that ran and did not skip */
    public function rosterEntriesThatStoppedSkipping(): array
    {
        $out = [];
        foreach (array_keys($this->expected) as $key) {
            if (isset($this->preparedKeys[$key]) && !isset($this->skippedKeys[$key])) {
                $out[] = $key;
            }
        }

        return $out;
    }

    public function skipEventCount(): int
    {
        return \count($this->skipEvents);
    }

    public function preparedCount(): int
    {
        return \count($this->preparedKeys);
    }

    /**
     * The diagnostic for this run, or null when the observed skips match the
     * roster exactly.
     *
     * Answers null when nothing was prepared AND nothing was skipped in either
     * event family. That is not a green verdict, it is "there is nothing to
     * judge": a plain PHP process that required the bootstrap, or a run that
     * died before the first test.
     *
     * A skip WITHOUT a preparation is deliberately NOT in that quiet case, and
     * the distinction is not hypothetical in either family. A `#[Requires…]`
     * skip is emitted from `TestCase::runBare()`'s `checkRequirements()`, which
     * runs ABOVE `$emitter->testPrepared()` (MEASURED in
     * `vendor/phpunit/phpunit/src/Framework/TestCase.php`), so a `--filter` that
     * selects only such a test leaves `preparedKeys` empty while a skip really
     * did happen; a `TestSuite\Skipped` class never prepares anything at all.
     * Returning null there would report a skipped run as unjudged.
     */
    public function report(): ?string
    {
        if ($this->preparedKeys === [] && $this->skipEvents === [] && $this->suiteSkips === []) {
            return null;
        }

        $unexpected = $this->unexpectedSkips();
        $stopped    = $this->rosterEntriesThatStoppedSkipping();
        $countsOff  = $this->skipEventCount() !== \count($this->expected)
            && $this->rosterWasFullyReached();

        if ($unexpected === [] && $stopped === [] && !$countsOff && $this->suiteSkips === []) {
            return null;
        }

        $lines = [];
        $lines[] = '=================================================================';
        $lines[] = $this->enforces()
            ? 'SUITE SKIP ROSTER VIOLATION -- this run is NOT comparable to the plan floor.'
            : 'SUITE SKIP ROSTER DIFFERENCE -- reported only, NOT enforced on '
                . $this->osFamily . '. The roster is a Linux figure (see '
                . self::class . "'s doc-block); CI runs this suite on ubuntu only.";
        $lines[] = '=================================================================';

        foreach ($unexpected as $key) {
            $lines[] = '  SKIPPED BUT NOT ON THE ROSTER: ' . $key;
        }

        foreach ($stopped as $key) {
            $lines[] = '  ON THE ROSTER BUT RAN WITHOUT SKIPPING: ' . $key;
        }

        foreach ($this->suiteSkips as $suiteName => $message) {
            $lines[] = '  AN ENTIRE TEST CLASS SKIPPED: ' . $suiteName . ': ' . $message;
            $lines[] = '    Its test methods never ran and are MISSING FROM THE "Tests:" TOTAL, '
                . 'not counted as skips.';
        }

        if ($countsOff) {
            $lines[] = sprintf(
                '  SKIP EVENT COUNT IS %d, ROSTER SIZE IS %d '
                . '(a rostered method skipping in more than one data-provider row lands here)',
                $this->skipEventCount(),
                \count($this->expected),
            );
            foreach ($this->skipEvents as $id => $message) {
                $lines[] = '    - ' . $id . ': ' . $message;
            }
        }

        $lines[] = '';
        $lines[] = 'HOW TO RESOLVE THIS, and it is a decision rather than a formality:';
        $lines[] = '  * if the new skip is LEGITIMATE, add its Class::method to '
            . self::class . '::EXPECTED with the reason, AND say so wherever the';
        $lines[] = '    suite floor is quoted -- the "tests / assertions / skipped" triple in the';
        $lines[] = '    round brief moves with it, and every figure compared against the old one';
        $lines[] = '    is now comparing across a different suite.';
        $lines[] = '  * if it is NOT legitimate, the test stopped running and the fix is in the';
        $lines[] = '    test, not here. Do not add a row to silence it.';

        if ($this->suiteSkips !== []) {
            $lines[] = '  * a skipped CLASS cannot be put on the roster and there is no row to add:';
            $lines[] = '    the roster is keyed Class::method and PHPUnit\'s TestSuite\\Skipped event';
            $lines[] = '    carries a TestSuite, not a Test. Either make the class-level gate a';
            $lines[] = '    per-method one (a body markTestSkipped, or a method #[Requires...]';
            $lines[] = '    attribute) so it becomes rosterable, or remove the gate. Note that the';
            $lines[] = '    "Skipped: N" summary line ADDS suite skips to test skips, so N did not';
            $lines[] = '    move by the number of tests you just lost.';
        }

        return implode(\PHP_EOL, $lines);
    }

    /**
     * True when every rostered test was reached by this run.
     *
     * The event-count check compares against the whole roster, so it is only
     * meaningful once the whole roster has had its chance to fire; under
     * `--filter` it would otherwise report "1 event expected, 0 seen" on every
     * partial run.
     */
    private function rosterWasFullyReached(): bool
    {
        foreach (array_keys($this->expected) as $key) {
            if (!isset($this->preparedKeys[$key])) {
                return false;
            }
        }

        return true;
    }
}
