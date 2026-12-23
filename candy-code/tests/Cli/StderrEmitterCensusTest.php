<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\ArgvParser;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Tests\Support\DropsInsignificantTokensTrait;
use SugarCraft\Code\Tests\Support\FlattensSourceProseTrait;
use SugarCraft\Code\Tests\Support\RefusesAnUnreadableSourceTrait;
use SugarCraft\Code\Tests\Support\SplitsTopLevelArgumentsTrait;

/**
 * Every place in `src/` and `bin/` that can put a line on the user's stderr,
 * counted by channel, so a new one cannot arrive unnoticed.
 *
 * THAT FIRST SENTENCE IS A CLAIM AND NOT A SLOGAN, so here is what it rests
 * on. Channels 1 and 2 are complements over the `STDERR` constant, which makes
 * the pair exhaustive over every use of it — `fprintf(STDERR, …)` and
 * `fputs(STDERR, …)` land in channel 2 without anyone widening anything.
 * Channel 3 covers `error_log()`, channel 5 the funnel whose prefix is applied
 * at the emitter, and
 * {@see testNoStderrChannelOutsideTheScannedOnesHasAppeared()} asserts that the
 * remaining ways to acquire a handle on fd 2 — a `php://` stream,
 * `error_log()`'s destination form, and an import that renames one of the
 * names those channels key on ({@see ALIASABLE_STDERR_NAMES}) — are still
 * unused. What is NOT covered: a
 * child process this application spawns with fd 2 inherited, which is a
 * property of the spawn and not of a call site here. The sentence held false
 * once already, for channel 5's whole family; see below.
 *
 * WHY THIS FILE EXISTS (E120). A full suite run prints 62 lines matching
 * `candy-code:` — reproduced independently at `06126017` by the supervisor and
 * again here — and nothing anywhere would have noticed a 63rd. That is not a
 * cosmetic complaint: this application takes the alternate screen roughly half
 * a second after launch (MEASURED elsewhere in this class family at 0.47s on a
 * real pty), and an unaccounted stderr write lands either on a frame it
 * corrupts or in a scrollback the user never sees. Which of those it is depends
 * on the call site, which is the argument for knowing what the call sites ARE.
 *
 * THIS DOES NOT ASSERT THE 62. Running the suite from inside the suite is not
 * available, the figure moves with the tests rather than with the application,
 * and it is a property of the HARNESS — the 62 are child-process launches whose
 * stderr the PHPUnit process inherits, and most of them are lines a test
 * deliberately provoked and then asserted on. What is pinned here is the
 * SOURCE: how many sites, in which files, on which channel. A 63rd runtime line
 * that comes from a new emitter reds here; a 63rd that comes from an existing
 * emitter being exercised once more by a new test does not, and should not.
 *
 * THE CHANNELS, AND THE LAST TWO ARE THE POINT OF THE EXERCISE. The census this
 * project already had —
 * {@see \SugarCraft\Code\Tests\Integration\BinCandyCodeAutoloadGuardTest}'s
 * doc-block, "the real census of raw `fwrite(STDERR, …)` call sites across
 * `src/` and `bin/` is NINETEEN" — is CORRECT, and this file asserts that it
 * stays correct ({@see testTheInheritedCensusStillAgreesWithTheScan()}).
 * It is also answering a narrower question than its readers have been taking
 * it to answer, and the gap is a matter of ALPHABET rather than of arithmetic:
 *
 *  1. `fwrite(STDERR, …)` — sixty-four sites (2026-12-22: +1 in `candy-code workflow` — the run named as it starts, under `--format json`; 2026-12-21: +2 in `bin/candy-code` — the exception guard's exit report and the resume line; 2026-12-18: +2 in the `candy-code workflow` not-found refusal — the two 'workflow tiers:' lines naming a tier the launch never constructed or one it refused after construction, stderr-alone by the same one-shot detached-verb decision as the funnel's own writer; W-1 cc-eval-1106 2026-11-09: +2 in the `candy-code workflow` refusal funnel + signal-pause mirror, stderr alone; BM-1 RS-DRIVER 2026-11-07: +4 in the `NonInteractive::run()` --batch continuation loop — per-row mirrors of the single-run failure arms, stderr alone; gc-cli-1106 2026-11-06: +4 in
 *     `Subcommands` — the gc verb family writers: the vacuum headroom notice, the
 *     live-seat lock-refusal pair and the corrupt-store funnel, each a one-shot
 *     notice printed by a detached CLI verb and Stderr alone by the same
 *     detached-process decision as every sibling subcommand writer; RS-DRIVER.b
 *     2026-11-06: +1 in
 *     `NonInteractive::run()` — the stream-json ignored-lines notice,
 *     stderr-alone because the run continues past the shapes it counts;
 *     CC-QA-2 2026-11-05: +1 in
 *     `Backend\AbandonsActiveChildren` — the quit-mid-turn backend-child
 *     announce, stderr-alone by the dying-process decision: its bin funnel
 *     twin fires after teardown with no transcript left to carry it;
 *     X-CORE1 2026-11-04: -2 — the bin
 *     guard's abnormal-exit restore line and its attach twin retire under
 *     OD-17; sugar-core's shutdown backstop is the single terminal-release
 *     path, so neither consumer announcement survives; 2026-11-04: +1 in
 *     `Subcommands::sessionStoreForVerbs()` — CC-QA-1: a corrupt session.db
 *     now announces its funnel notice on stderr at exit 1 instead of dying
 *     as an uncaught PDOException at 255, stderr-alone by the same
 *     detached-terminal decision as every sibling subcommand writer;
 *     2026-11-03: +1 in
 *     `Attach::runTui()`'s abnormal-exit restore announcement, stderr-alone
 *     by the same detached-terminal decision as the subcommand writers below;
 *     C-TOOL-6.j 2026-10-31: +9 in
 *     the forked `PtyRelay` pump — the relay's own refusal and degrade lines,
 *     stderr-alone by the same detached-process decision as the bridge below:
 *     the relay is the child the spawner launches, its stderr is captured to
 *     the session's `<id>.err` sidecar, and there is no live transcript on
 *     this path to fold any of them into;
 *     C-TOOL-4.g 2026-10-31: +1 in
 *     `EgressBridge::runFromArgv()` for the bridge-argv contract line,
 *     stderr-alone by the same sibling-process decision as the subcommand
 *     writers below: the bridge is the jail's pre-exec relay, there is no
 *     live transcript to fold it into and the relay exits 2 WITHOUT running
 *     the command, so the refusal is the whole of what it reports;
 *     C-TOOL-5.d 2026-10-30: +1 in
 *     `Subcommands::lsp()` for the install-result line, stderr-alone by the
 *     sibling-subcommand decision: a separate process, no live transcript;
 *     C-SES-7.b 2026-10-29: +1 in
 *     `Subcommands::sessionImport()` for the import-refused line — the source file
 *     was refused, the session and store are intact, and the same refusal rides
 *     the JSON document under `--output-format json`; C-AGT-6.c 2026-10-28: +1 in
 *     `MainWorktree` for the kept-tree announce, stderr-alone like every other
 *     end-of-process line; C-AGT-7.b 2026-10-28: +1 in
 *     `NonInteractive` for the `json_schema_unapplied` report line, stderr-alone
 *     like every other answer-shaping note: stdout carries the answer (or the
 *     document) on all three formats and the fact the line reports rides the
 *     document itself as `json_schema_applied: false`; the `session_save_failed`
 *     line MOVED inside the same file in the same step and costs nothing;
 *     D1-fix 2026-10-21: +1 in
 *     `NonInteractive::noticeUnpricedModel()`, the `-p` unpriced-model line
 *     beside the attachment notice, stderr-only because stdout carries the
 *     answer and its stop trailer; 1021 INFO-4 2026-10-21: +1 in
 *     `ArgvParser::noticePromptOverride()`, the duplicate-prompt notice,
 *     stderr-alone like the usage errors the parser already hands off; PLG-1 2026-10-19: +1 in
 *     `bundles` — the installer's refusals and the listing's warning echoes
 *     share the one `bundlesLine` writer; AUT-4 2026-10-19: +1 in
 *     `NonInteractive::failJsonSchemaUnsupported()`, stderr-alone beside the usage line;
 *     AUT-2 2026-10-19: +2 in
 *     `NonInteractive::run()` for the session-funnel and save degrade lines,
 *     stderr-alone like every other answer-shaping note; ISS-026 residual 2026-10-18: +1 in
 *     `Bootstrap::openSession()` for the cross-project `--resume` pick notice,
 *     stderr-alone like its `--continue` twin below; ISS-026 2026-10-17: +1 in
 *     `Bootstrap::openSession()` for the cross-project `--continue` notice,
 *     stderr-alone by the same decision as the retention rows; ISS-080 2026-10-17: +1 in
 *     `NonInteractive` for the stdin-silent grace line; N-2 2026-10-17: +1 in
 *     `Subcommands::warnSkippedMcpEntries()` — `mcp list` naming each entry it
 *     skips, stderr-alone like the launch warning it quotes; f-app-launch 2026-10-14: +2 in
 *     `bin/candy-code` — the rv-qa-1 TTY-guard refusal line and the rv-tui-1
 *     recovery line, both stderr-alone by decision: neither names a lost
 *     capability and both must land on a channel the dying process still
 *     owns). The channel that census describes.
 *     (Roadmap 5.9: `Acp::stderr()`, `acp`'s one funnel — stdout is the
 *     editor's protocol, so everything else goes here. And `/new`'s
 *     `SessionRelaunch::tell()`, after the TUI has exited.)
 *     (O-3a: `Serve::stderr()`, `serve`'s one funnel for its startup lines,
 *     request log and stop notice. E710: `Subcommands::mcpImportLine()` joined it — the import verb's
 *     notes and post-read failures, one funnel site, stderr-only by design.
 *     Audit MCP-5: `Subcommands::mcpTrust()`'s one failure line, stderr-only
 *     because the verb runs no session to carry a transcript row.
 *     Audit C2a: `bin/candy-code`'s TUI fatal-error line, the one notice left
 *     on the tty once PHP's own diagnostics go to the log file.
 *     Audit 15b-15: `NonInteractive::noticeAttachment()`, the `-p` path's
 *     mention and unseen-image notices, stderr-only because stdout is the
 *     answer. Step 3.D-2: `NonInteractive::fireSessionEnd()`'s one line when
 *     a SessionEnd hook refuses, stderr-only because the session is over.)
 *  2. `STDERR` captured into a variable or property and written through later —
 *     THREE sites: {@see \SugarCraft\Code\Cli\HeadlessPermissionPrompt}, whose
 *     `$err` defaults to `\STDERR` and which writes FOUR distinct
 *     `candy-code: ` shapes through it, plan_rename.md 8A's
 *     `bin/candy-code`, which hands the constant to `LegacyMigration::run()`
 *     as the launch's notice channel before any sink exists (DST-3's SelfUpdate
 *     held a fourth until S-L01 moved its report into sugar-releases), and x1102's `NonInteractive::fireSessionEndDetached()`, which flushes the
 *     handle from inside a detached daemon ahead of its self-SIGKILL exit —
 *     `Daemonize` has pointed fd 2 at the TUI log by then, so nothing here can
 *     reach a terminal a person has already gone back to using.
 *     A grep for `fwrite(STDERR` cannot see any of these files at all.
 *  3. `error_log(…)` — ONE site, in one file. MEASURED on this
 *     box, PHP 8.3.6, `ini_get('error_log')` is `''` and `php -r
 *     'error_log("x");' 2>file` puts `x` in the file: with no `error_log`
 *     destination configured, this IS stderr. As of W7-C the one file is
 *     `src/Support/Log.php`: the twenty-five emitters this roster counted at
 *     its height (and the thirty-eight its earlier revisions named) now fold
 *     behind the facade's channel methods, byte-identical on the wire. The
 *     roster is the CHOKE-POINT PIN: a raw `error_log()` written anywhere
 *     else in `src/` reds here, and the honest answer is to name a channel,
 *     not to touch a number. THE COUNT IS STILL DELIBERATE FRICTION — it just
 *     moved one floor up: a second call inside the sink itself would split
 *     the quiet gate's coverage, and that is the moment this roster is for.
 *     The falls it recorded before the fold, kept for the reader who meets a
 *     stale comment about any of them: round 46 funneled `CommandLoader`'s
 *     five calls to one (emitters, not messages — thirty-eight to
 *     thirty-four); rounds 47 and 48 (E192) routed eighteen of the parsers'
 *     and `WorktreeManager`'s diagnostics onto
 *     {@see \SugarCraft\Code\Diagnostics\RuntimeNoticeSink::warn()}, which
 *     still writes the line — channel 6 counts those emitters; E154 moved no
 *     site and grew the `candy-code: ` literals on channel 4 by nine files,
 *     whose inline credit W7-C then folded into the facade's envelope (the
 *     E154 paragraphs in both rosters below describe the day they landed,
 *     and predate that last move). A NAIVE `grep -c 'error_log('` OVER `src/`
 *     DISAGREES with the roster by more than twenty, and the census is the
 *     one that is right: the surplus is this application's own doc-blocks
 *     discussing `error_log()`, which it does more often than it calls it.
 *     {@see testTheNaiveGrepCountReconcilesWithTheTokenScan()} asserts the
 *     identity per file rather than restating either figure.
 *  4. Literal message SHAPES that themselves carry the `candy-code: ` prefix.
 *     A LITERAL-BORNE PREFIX AND NOT "THE ROSTER A USER READS", which is what
 *     this line said when it was written, and the difference is the whole of
 *     the paragraph below. SINCE E154 EVERY RETAINED CHANNEL-3 EMITTER IN THE
 *     nine agent/skill/rule/memory/command/parser files lands here too — the
 *     files whose routing decision was "stderr alone", and whose messages now
 *     say so in their own bytes.
 *  5. Call sites of the `warnPermissionConfig*` family — the funnel that
 *     applies the prefix at the EMITTER, via
 *     {@see \SugarCraft\Code\Cli\Bootstrap::STDERR_LINE_FORMAT}, to a
 *     message that does not carry it.
 *  6. Call sites of
 *     {@see \SugarCraft\Code\Diagnostics\RuntimeNoticeSink::warn()} — FIFTY-EIGHT
 *     of them, in TWENTY-SIX files. THE SECOND EMITTER-SIDE FUNNEL, and the same
 *     alphabet trap as channel 5 one round later: `warn()` writes
 *     `error_log()` from inside the sink, so channel 3 credits the whole family
 *     with the ONE site in `src/Diagnostics/RuntimeNoticeSink.php` and cannot
 *     see the places that decided to emit. Not a subset of another channel and
 *     not double-counted by one, and the
 *     TWO HALVES OF THAT ARE NOT ESTABLISHED THE SAME WAY — this line said
 *     both were asserted, and only one is. WHAT IT SAID: "these sites contain
 *     no `error_log(` token and no `candy-code:` literal, which
 *     {@see testTheTwoEmitterFunnelsDoNotCountTheSameWrite()} asserts rather
 *     than assumes." WHAT IS TRUE NOW, and was already: that test asserts the
 *     `candy-code:` half only, and since E154 it asserts it per SITE rather
 *     than per FILE — three of these files now deliberately carry
 *     `candy-code: ` literals on their RETAINED channel-3 sites, so a per-FILE
 *     absence would red on true facts. The per-SITE instrument
 *     ({@see seamArgumentsCarryingPrefix()}) is the claim that is actually true
 *     of the roster: no `warn(` call carries a prefixed literal in its own
 *     argument list. The `error_log(`
 *     half is asserted nowhere and cannot be asserted as phrased — several of
 *     these files carry `error_log()` call sites of their own, in the
 *     numbers {@see ERROR_LOG_SITES} credits them with, which are pinned by
 *     {@see testTheErrorLogRosterIsUnchanged()} and deliberately not restated
 *     here. What is true
 *     is the per-SITE claim, and it is true BY CONSTRUCTION rather than by
 *     measurement: a site here is the token sequence
 *     `RuntimeNoticeSink` `::` `warn` `(`, which contains no `error_log`
 *     token, so one write cannot be counted on both channels. WHY THE
 *     SENTENCE STILL EARNS ITS PLACE: the disjointness claim is the whole
 *     reason channel 6 is a channel and not a re-count, and the half that
 *     CAN drift — a call site growing a `candy-code: ` literal — is the half
 *     the test guards.
 *     WHAT ITS ALPHABET COULD NOT EXPRESS, stated here rather than discovered
 *     later (E195's roster of blind shapes, kept as written because three of
 *     its rows still describe the truth). It named ONE blind shape, an aliased
 *     import; MEASURED on PHP 8.3.6 by running {@see scan()} over a fixture per
 *     shape, there were at least FOUR, and every one of them scanned as zero:
 *       - an aliased import — `use … as X; X::warn()`; NOW CLOSED AT THE
 *         CHANNEL — {@see runtimeNoticeSinkAliases()} resolves top-level class
 *         imports and {@see isRuntimeNoticeSinkCall()} accepts a receiver that
 *         is an alias of the sink;
 *       - `self::warn()` and `static::warn()`, which is how the sink itself
 *         would spell a call to its own funnel;
 *       - a variable class name — `$c = RuntimeNoticeSink::class; $c::warn()`;
 *       - `call_user_func([RuntimeNoticeSink::class, 'warn'], …)`.
 *     There is none of any shape today in `src/` — and the aliased row was
 *     exactly the one E195 measured as census-invisible even though the
 *     partition would catch it: the scanner now reads it, so the roster itself
 *     is no longer blind there. The scanner reads the class token
 *     before `::` and accepts the bare, qualified and fully-qualified
 *     spellings, so the remaining spellings make a site INVISIBLE rather than
 *     mis-attributed — which is the failure mode rule 14 warns about.
 *     TWO OF THE THREE REMAINING ARE BOUNDED RATHER THAN MERELY NAMED (E195).
 *     `self::`, `static::` and a variable class name are all visible to
 *     {@see methodCallSites()}, which is keyed on the CALL rather than on the
 *     receiver, and
 *     {@see testEveryWarnCallInSrcIsEitherASeamSiteOrOnTheNonSeamRoster()}
 *     asserts across all of `src/` that the difference between what that
 *     scanner counts and what channel 6 counts is exactly
 *     {@see NON_SEAM_WARN_SITES}. A seam write in any of those spellings
 *     therefore reds instead of vanishing — and since the alias resolver
 *     landed, an aliased write reds the ROSTER directly and not only through
 *     the partition.
 *     THE LAST — `call_user_func([RuntimeNoticeSink::class, 'warn'], …)` —
 *     reaches the name as a STRING and no scanner keyed on a call site can see
 *     it. There is no such site, and E195's own Step judges the instrument not
 *     worth building until there is; that judgement is recorded on
 *     {@see NON_SEAM_WARN_SITES} rather than left as a silence.
 *     The narrower question of whether the sink calls its own `warn()` is
 *     still asked separately by
 *     {@see testTheTwoEmitterFunnelsDoNotCountTheSameWrite()}.
 *
 * WHY CHANNEL 5 EXISTS, AND IT IS THIS FILE'S OWN ALPHABET TRAP SPRUNG ON
 * ITSELF. WHAT THE LINE ABOVE SAID: channel 4 is "the roster a user actually
 * reads". WHAT IS TRUE NOW, measured: channel 4 counts a literal that CONTAINS
 * `candy-code:`, and the largest producer of user-visible stderr in this
 * application does not write one. `Bootstrap`'s warnings are handed to
 * {@see \SugarCraft\Code\Cli\Bootstrap::STDERR_LINE_FORMAT}, which adds the
 * prefix on the way out, so the message literals are invisible to a scan for
 * it — FIFTY-FIVE call sites in `src/Cli/Bootstrap.php` (f-app-launch 2026-10-14
 * added three: the rv-sec-1 bypass banner, the rv-sec-3 policy-freshness notice
 * and the rv-enduser-1 unselectable-override row; PLG-1 added three more: the
 * bundles() warning drain and the two declined-surface notices, and C-SEC-7.d
 * three more still: autoReviewModel's not-a-string, bad-shape and unusable
 * warnings, and C-SEC-6.b one more: the project-narrowing notice, and C-SEC-7.a one more:
 * the headless-default banner that now names `-p`'s new asking default; and C-SEC-7.b two more still: useRestricted()'s and useSafeMode()'s
 * one-launch notices each, and C-SEC-7.e one more: the once-per-session
 * implicit-autoReview launch notice that rides the seam when the default engages, and C-TOOL-6.e one more: the per-file skip announcements for user script tools, and C-SEC-3.b two more: trustedOriginNames()'s not-a-list and not-a-name-entry warnings; and the trust-tier ruling of 2026-11-20 one more: the project-tier trusted-name notice in bundles(); and 2026-12-18 one more: autoReviewModel's unmapped-tier note), each producing a
 * distinct `candy-code: ` line, against a channel-4 credit of seven for that
 * file (ISS-026's envelope-carrying resume notice joined the six as a raw
 * fwrite line, and its rv6 `--resume` pick twin joined the seven; D1
 * RS-DRIVER.a's two --session-id collision legs joined the nine and ten
 * where they were minted, inside sessionLaunchError() — the wf-driverfix M6
 * ratchet extraction relocated them, still RETURNED for failUsage to print,
 * to CarriesSessionLaunchPreset.php, whose own row carries that +2; each
 * still produces one distinct
 * `candy-code: ` line, the same shape as the resume-not-found row that
 * stayed beside them here). Off by
 * roughly five times, in the blind direction.
 *
 * IT WAS NOT A THEORY. Round 45's review added one
 * `self::warnPermissionConfigOnce('a brand new user visible warning nobody
 * censused');` to `Bootstrap::reportProjectTierToolRemovals()` and ran all four
 * rosters: `OK (55 tests, 221 assertions)`, rc 0 — and PHPUnit's own output
 * carried the new line. A user-visible stderr write arrived unnoticed in the
 * same process as the census built to notice it, which is the defect this file
 * names in its first sentence.
 *
 * SO THE HEADLINE IS NOT "ELEVEN WAS WRONG", it is that a census reports what
 * its alphabet can express and this one's alphabet was written to match the
 * sites already known. Round 43's headline finding came from widening a fuzz's
 * pattern alphabet; round 45's first attempt at this file repeated the mistake
 * one channel over, and channel 5 is the repair. WHEN A CENSUS HERE REPORTS A
 * NUMBER, ASK WHAT ITS ALPHABET CANNOT EXPRESS BEFORE BELIEVING IT — the
 * shapes this one still cannot express are named by
 * {@see testNoStderrChannelOutsideTheScannedOnesHasAppeared()}, which is
 * the closest thing here to a claim of exhaustiveness.
 *
 * TRIAGE — WHY NOTHING IS SILENCED HERE, and silencing was the tempting
 * default. The baseline capture yields 36 distinct shapes under the
 * normalisation this round's report states — collapse `/tmp` paths and runs of
 * digits — and the round's brief reports 32 under a normalisation it does not
 * state. The two are NOT reconciled, and neither is quoted as a finding: a
 * shape count is an artefact of its normalisation, which is why the only figure
 * treated as a measurement here is the raw 62. Of those shapes, the large
 * majority are launch warnings a test PROVOKED and then ASSERTED on:
 * {@see BootstrapLaunchNoticeRoutingTest} reads the provider-fallback and
 * retention lines off stderr by design, {@see BootstrapToolAndPermissionSettingsTest}
 * reads the `disabledTools` line, {@see BootstrapHookFileTest} the untrusted
 * `hooks.yaml` line, {@see \SugarCraft\Code\Tests\Cli\NonInteractiveTest} the
 * one-shot refusals. Those lines are the assertion. Muting them at the source
 * would delete the guard; muting them in the harness — teaching each child
 * spawn to keep stderr on its pipe instead of inheriting fd 2 — is a real and
 * separate improvement, in test files this lane does not own, and it is
 * recorded as a deferred finding rather than half-done here.
 *
 * E95 IS NOT REOPENED. The one MCP line is accepted permanently and round 44
 * rewrote its doc-block to argue from 62 rather than from 1. This file makes
 * the 62 visible; it does not relitigate the one.
 */
final class StderrEmitterCensusTest extends TestCase
{
    use DropsInsignificantTokensTrait;
    use RefusesAnUnreadableSourceTrait;

    /**
     * E196/E224. The trait's doc-block carries the union of what this file's
     * copy and the sibling census's copy each said; nothing was picked between
     * them. This consumer's own known-positive control for the flattener is the
     * first assertion in
     * {@see testEveryCardinalityThisFileStatesInProseHasItsGenerator()}, and it
     * stays here rather than moving into the trait for the reason that test's
     * doc-block gives: sharing the code is not sharing the control.
     */
    use FlattensSourceProseTrait;

    /**
     * E228's sweep —
     * {@see testEveryZeroShapedFixtureInTheCensusFamilyCarriesAKnownPositiveArm()}
     * — reads assertion argument lists whose subjects are heredoc fixtures,
     * the exact shape the trait's array-token openers (E161) and index-span
     * contract exist for. This is a named consumer, not a fourth copy (E174).
     */
    use SplitsTopLevelArgumentsTrait;

    /**
     * Channel 1: a literal `fwrite(STDERR, …)`.
     *
     * @var array<string, int>
     */
    private const DIRECT_SITES = [
        // X-CORE1 2026-11-04: -1 — the guard's abnormal-exit restore line
        // retired with the hand-rolled byte list (OD-17); sugar-core owns the
        // release. The TTY-guard refusal line and the fatal writer stand.
        // 2026-12-21: +2 — the exit report of a TUI the exception guard gave up
        // on, and the resume line after the fatal writer's reason. Both are
        // written once the terminal is the operator's again, so stderr alone.
        'bin/candy-code' => 5,
        // CC-QA-2 2026-11-05: +1 — the abandon-trait's quit-mid-turn announce.
        'src/Backend/AbandonsActiveChildren.php' => 1,
        // C-TOOL-6.j 2026-10-31: +9 — the forked pty relay's own report lines:
        // bad launch argv, pty mechanism unavailable, staged command file
        // unreadable, no pcntl_fork, the pump fork failing, SIGTERM arming
        // failing (relay and pump arms), the pty or shell not starting, and
        // the transcript sinks not opening. Stderr alone, the EgressBridge
        // decision again: the relay IS the detached child — no live transcript
        // exists on this path, and the spawner captures the relay's stderr to
        // the session's `<id>.err` sidecar, so these lines are its whole log.
        'src/Background/PtyRelay.php' => 9,
        // Roadmap 5.9: `acp`'s one funnel (Acp::stderr()) for whatever PHP
        // would have printed onto the protocol, and the launch warnings.
        // Stderr alone: stdout is the editor's JSON-RPC stream, and an editor
        // shows an agent's stderr as its log.
        'src/Cli/Acp.php' => 1,
        // 1021 INFO-4 2026-10-21: +1 — `noticePromptOverride()`, the one line
        // saying a second `-p`/`--prompt` value overrides an earlier one.
        // Stderr alone: stdout is the answer (or the document) on every
        // format, and the notice fires before the parser knows which it is.
        'src/Cli/ArgvParser.php' => 1,
        // O-8a: `attach`'s fail(), the one line saying why it could not reach
        // a server. Stderr alone: it is written before any TUI or session
        // exists, and the verb then exits 1.
        // X-CORE1 2026-11-04: -1 — the 2026-11 attach guard's abnormal-exit
        // restore line retired with its byte list (OD-17); the library's
        // shutdown backstop is the single terminal-release path now.
        'src/Cli/Attach.php' => 1,
        // +1 in ISS-026: the cross-project --continue notice. Stderr alone,
        // the same decision as the retention detail line beside it: the launch
        // succeeded, there is nothing the session can no longer DO, and the
        // transcript seam's call-site census lives in docs this writes may
        // not touch.
        // +1 in ISS-026 residual (rv6): the --resume pick's crossed-project
        // twin, stderr-alone by the identical decision.
        'src/Cli/Bootstrap.php' => 4,
        // C-AGT-6.c: MainWorktree's kept-tree announce, written by the parent's
        // shutdown hook. Stderr alone: the session has already ended, so no
        // transcript is left to carry it — the fireSessionEnd() decision below,
        // applied to the process's own last line.
        'src/Cli/MainWorktree.php' => 1,
        // +1 in wave 11 (audit 15b-15 residual): noticeAttachment(), the
        // headless twin of the TUI's UI-only attachment notices - a `-p`
        // mention that matched nothing, a refused file, an image the model
        // could not see. Stderr alone: stdout is the answer.
        // +1 in step 3.D-2: fireSessionEnd()'s one line when a SessionEnd
        // hook refuses or throws. Stderr alone: the session is over, so no
        // transcript is left to carry it, and on the TUI path the terminal
        // is the operator's again by the time it is written.
        // +1 in ISS-080: readStdinIfPiped()'s stdin-silent grace line. Stderr
        // alone: no answer exists yet and stdout is the answer alone.
        // +2 in AUT-2: the session-funnel degrade line (store cannot open —
        // the answer proceeds without history) and the save-degrade line
        // (answer already echoed; a failed persist cannot retract it). Both
        // stderr alone by design: stdout is the answer and nothing else.
        // +1 in C-AGT-7.b: the json_schema_unapplied report line. Stderr alone
        // like every other answer-shaping note: stdout carries the answer (or
        // the document) on all three formats, and the fact this reports rides
        // the document itself as json_schema_applied: false.
        'src/Cli/NonInteractive.php' => 20, // +1 C-AGT-7.b 2026-10-28 json_schema_unapplied (was +1 D1-fix 2026-10-21 noticeUnpricedModel, +1 AUT-4 failJsonSchemaUnsupported at 13) | +1 D2 RS-DRIVER.b 2026-11-06 ignored-stream-lines notice (stderr alone: the run continues past unusable shapes, the driver sees the count once — nothing to name in a transcript) | +4 BM-1 RS-DRIVER 2026-11-07 --batch continuation loop mirrors (backend failure label, schema notice, session save failure, encoding failure) — per-row copies of the single-run arms, stderr alone
        // O-3a: `serve`'s one funnel (Serve::stderr()) for its startup lines,
        // request log and stop notice. Stderr alone: no session exists to
        // carry a transcript notice, and the terminal running the server is
        // its log.
        'src/Cli/Serve.php' => 1,
        // N-2 2026-10-17: +1 — `mcp list` names each skipped .mcp.json entry on
        // stderr, the same sentence the launch loop has printed since ISS-091.
        // PLG-1 2026-10-19: +1 — the `bundles` verb's one shared stderr
        // writer (`bundlesLine`): a subcommand is a separate process with no
        // live transcript to name, the same decision as every sibling.
        // C-SES-7.b 2026-10-29: +1 — `session import`'s import-refused line,
        // stderr-alone by the same decision: the source file (not the session)
        // was refused, and under `--output-format json` the refusal rides the
        // document as `import-refused`.
        // C-TOOL-5.d 2026-10-30: +1 — `lsp install`'s result line (the
        // announce or refusal `LspInstaller` returns), stderr-alone: a
        // subcommand is a separate process with no live transcript,
        // the same decision as every sibling writer.
        // CC-QA-1 2026-11-04: +1 — sessionStoreForVerbs()' funnel notice for
        // a session.db that will not open at all; the six session verbs share
        // the one door, so the file gains one site, not six.
        'src/Cli/Subcommands.php' => 18, // 2026-12-22: +1 raw writer — the workflow verb's line naming the run as it starts, under --format json only, where stdout is one document | 2026-12-18: +2 raw writers — the workflow not-found refusal's two 'workflow tiers:' lines (tier skipped / tier refused after construction), stderr-alone by the same one-shot detached-verb decision as the refusal funnel above | W-1 (cc-eval-1106 wf/w1) 2026-11-09: +2 raw writers — the workflow verb's refusal funnel and signal-pause mirror, stderr alone, the same detached-process decision as every sibling subcommand writer | gc-cli-1106 closeout 2026-11-06: +4 raw writers in the
            // gc verb family — the vacuum headroom notice, the two live-seat
            // lock-refusal doors (held-seat refusal and the orphan-sweep
            // announcement), and the corrupt-store funnel — each a one-shot
            // notice printed by a detached CLI verb and Stderr alone by the same
            // detached-process decision as every sibling subcommand writer;
        // `/new` into another directory: SessionRelaunch::tell(), the one
        // line saying why candy-code could not restart there (no
        // pcntl_exec, an unenterable directory, a failed exec) and the
        // command that does it by hand. Stderr alone: the TUI has exited and
        // the terminal is the user's shell again; no transcript is left.
        'src/Support/SessionRelaunch.php' => 1,
        // C-TOOL-4.g: the jail bridge's argv-contract line. Stderr alone:
        // the bridge is the jail's pre-exec relay — a separate process
        // image with no transcript to fold into — and it refuses the
        // command outright (exit 2, never run) when the prefix is
        // malformed, so naming the shape it expected IS the remedy.
        'src/Tools/Sandbox/EgressBridge.php' => 1,
    ];

    /**
     * Channel 2: `STDERR` reached anywhere OTHER than as `fwrite()`'s first
     * argument — captured into a property, defaulted into a parameter, passed
     * on. The complement of channel 1 by construction, which is what makes the
     * pair exhaustive over the `STDERR` constant.
     *
     * @var array<string, int>
     */
    private const INDIRECT_SITES = [
        // plan_rename.md 8A: bin/candy-code passes the STDERR constant into
        // LegacyMigration::run() as its notice channel. The routing decision:
        // stderr alone — the fold notices fire BEFORE the TUI, the transcript
        // seam, or the notice sink exist, and they name startup mechanics,
        // not something the session can no longer do.
        'bin/candy-code' => 1,
        'src/Cli/HeadlessPermissionPrompt.php' => 1,
        // x1102: the detached SessionEnd daemon flushes the handle before its
        // self-SIGKILL exit, so a buffered refusal line is not lost with it.
        // The routing decision: nowhere the transcript cares — `Daemonize`
        // points the daemon's stderr at the TUI log, so nothing here can reach
        // the operator's terminal, and the session is over by design.
        'src/Cli/NonInteractive.php' => 1,
        // S-L01: SelfUpdate's report() moved into sugar-releases; the adapter holds no stderr handle.
    ];

    /**
     * Channel 3: `error_log()`, which with no `error_log` ini destination is
     * stderr.
     *
     * THE COUNTS ARE PINNED PER FILE AND THAT IS DELIBERATE FRICTION. Adding a
     * debug `error_log()` to a TUI application is a change worth a moment's
     * thought — the alternate screen is up, and a line written to fd 2 lands on
     * a frame the renderer believes it owns. This test is that moment. Bumping
     * the number is a perfectly good response; not noticing is not.
     *
     * E154 GREW NO ROW HERE AND MOVED NO SITE: twenty-one of these call sites,
     * in the nine files the routing decision left on stderr-alone, now emit
     * messages that carry the `candy-code: ` literal themselves. The rows
     * RETAIN because this channel counts CALLS, not prefixes; the literals are
     * credited on {@see MESSAGE_SHAPES}, which grew by exactly those nine
     * files' counts in the same commit.
     *
     * @var array<string, int>
     */
    private const ERROR_LOG_SITES = [
        // W7-C folded every remaining site behind the facade; this single row
        // IS the choke point. Producers name a channel
        // (Log::channel/sub/raw) and the sink in that file is where PHP's
        // error log() is written — keeping the ini-target mechanism
        // (TuiErrorLog's redirect, the capture helpers) exactly as the audit
        // C2a chain built it. A new raw call anywhere else in src/ reds on the
        // roster assertion, which is the friction this channel has always
        // sold.
        'src/Support/Log.php' => 1,
    ];

    /**
     * Channel 4: string literals carrying the user-visible `candy-code: `
     * prefix.
     *
     * COUNTS AND NOT TEXTS. Pinning the message texts would red on a typo fix,
     * which teaches people to update the fixture without reading it — the exact
     * failure that let a count go stale for three rounds elsewhere in this
     * family. A count reds on a message being ADDED or REMOVED, which is the
     * event worth a decision.
     *
     * @var array<string, int>
     */
    private const MESSAGE_SHAPES = [
        // +1 in C-AGT-6.c: the `--worktree` refusal hand-off passes the
        // prefixed message through failUsage like every other exit-2 door here.
        // X-CORE1 2026-11-04: -1 — the guard's 'exited abnormally' shape left
        // with the byte list.
        'bin/candy-code' => 7,
        // CC-QA-2 2026-11-05: +1 — the abandon announce's prefixed literal.
        'src/Backend/AbandonsActiveChildren.php' => 1,
        // W7-C NOTE, reads forward: the nine E154 files whose in-code
        // `candy-code: ` literals sat only on error_log lines (AgentWorkerPool,
        // ForeignAgentPresetRegistry, CommandLoader, RuleLoader,
        // ForeignMemoryImporter, SglangProvider, DsmlToolCallParser,
        // MinimaxXmlFallbackToolCallParser, SkillLoader) folded those literals
        // into the facade's envelope and left this roster; Bootstrap's eight
        // and the sink-translated line ride raw(), so their literals stayed
        // where they were. The paragraph below describes E154's landing day.
        // The nine files below are E154's: each `error_log()` message they
        // retained now carries the prefix in its own literal instead of
        // arriving at fd 2 anonymous. Counts are per LITERAL (the shape arm
        // counts tokens, not calls), so a call whose argument list spells the
        // prefix in one literal is one row here and its message on channel 3
        // is one row there — the two rosters agree on these nine files by
        // construction, and MEASURED to do so when the literals were written.
        // Not stderr: roadmap 5.14a's terminal notifications (turn finished,
        // goal settled, waiting for approval) carry the app's name as the
        // OSC 9 / bell notification's title, written to the TERMINAL through
        // Tui\TerminalNotifier — a desktop notification, not a diagnostic.
        // W5-A moved one of Chat's three literals (the awaiting-approval
        // title) into Permissions/PermissionPrompt.php with armAsk(); the
        // roster follows the code, the decision above is unchanged.
        // W7-S4 moved one of the two remaining literals (the turn-finished
        // title) out of route() into the turn-completion family handler; the
        // roster follows the code, the decision above is unchanged.
        // C-AGT-5.c took this back to two: the heartbeat-alert title added in
        // pumpBackgroundSessions() rides the SAME terminalNotification()
        // OSC 9 / bell seam as the goal-settled title above — a desktop
        // notification, not a diagnostic, the same not-stderr decision.
        'src/Chat.php' => 2,
        'src/Chat/Handlers/HandlesTurnCompletion.php' => 1,
        // +2 each for the session-launch flags: ArgvParser's two refusals
        // (--continue with --resume, either with -p) and Bootstrap's two
        // --resume target errors. All four are pre-launch usage errors printed
        // by NonInteractive::failUsage() at exit 2 — stderr alone, because no
        // session exists yet for a transcript row to land in.
        // Audit CLI-2 took sixteen to twenty-one, same decision: the two
        // strict `--root` value errors (list ended, option given) and
        // resolveOperands()'s three leftover-operand refusals (second project
        // root, word after the prompt, stray word), all pre-launch exit 2.
        // P-A3 took it to twenty-four: the subcommand-scoped flag errors (a
        // switch given a value, a value flag with none or an empty one), the
        // same pre-launch exit-2 usage decision.
        // GAP wave took it to twenty-eight: --max-cost's three refusals
        // (missing value, flag-shaped value, empty value), the same
        // pre-launch exit-2 usage decision.
        // AUT-5 took it to thirty-one: --max-turns' same three refusal shapes,
        // the same pre-launch exit-2 usage decision.
        // C-AGT-7.b took it to thirty-six: the --json-schema-without-a-prompt
        // hint carries its own `candy-code: ` envelope, the same pre-launch
        // exit-2 usage decision as the family above it.
        // CC5-ARGV-4 2026-12-08: 64 -> 35. The parse moved onto sugar-cli's
        // CommandSpec, and the value-option refusals (missing, flag-shaped and
        // empty value, per option and per verb flag) that each carried their own
        // literal now share one envelope per family in valueError() and
        // verbValueError(). No message was added or removed: every one is still
        // emitted, and testTheArgvParserValueRefusalsKeepTheirEnvelope() pins
        // them by parsing, so a refusal family added or removed there still
        // needs this decision. History of the 64 follows.
        'src/Cli/ArgvParser.php' => 35, // +1 C-SES-7.c --incognito combination refusal (stderr-only: the usage error exits 2 before any session exists, so there is no transcript to name it in) | +3 AUT-4 --json-schema refusal family; +1 INFO-4 duplicate-prompt notice (1021); +1 C-AGT-7.b requires_prompt hint; +1 C-AGT-6.c serve-refusal message; +4 C-CTX-4.g --append-system-prompt refusal family | +9 D1 RS-DRIVER.a --session-id refusal family (empty/missing/flag value arms, shape, continue-resume clash, incognito clash, requires-prompt, subcommand clash) — all the same pre-launch exit-2 usage decision, stderr alone | +4 D2 RS-DRIVER.b --input-format refusal family (value arms share one message, membership, subcommand clash, requires-prompt) — same pre-launch exit-2 usage decision, subcommand clash) — same pre-launch exit-2 usage decision, stderr alone | +1 BM-1 --batch needs-stream-json clash door — same pre-launch exit-2 usage decision, stderr alone
        // +1 in ISS-026: SESSION_RESUME_CROSS_PROJECT_FORMAT carries its own
        // `candy-code: ` envelope, like the retention detail line.
        // +1 in ISS-026 residual (rv6): the --resume pick twin carries its own
        // envelope too.
        'src/Cli/Bootstrap.php' => 7, // the +2 D1 RS-DRIVER.a collision legs moved to CarriesSessionLaunchPreset.php with the M6 ratchet extraction — decision unchanged (stderr-alone), the credit follows the bytes
        // +2 D1 RS-DRIVER.a (re-keyed 2026-11-06 by the wf-driverfix M6 extraction from
        // Bootstrap::sessionLaunchError()): the --session-id collision legs (already-stored,
        // store-unreadable) carry their own `candy-code: ` envelope. The strings are RETURNED
        // for failUsage to print — the same stderr-alone decision as the resume-not-found
        // legs they sit beside; nothing about the decision moved, only the file.
        'src/Cli/CarriesSessionLaunchPreset.php' => 2,
        'src/Cli/HeadlessPermissionPrompt.php' => 4,
        // 8A: the three migration notices (env fold, running-server refusal,
        // per-directory move), all stderr-alone — see INDIRECT_SITES' row for
        // why none of them can ride the transcript seam or the notice sink.
        // +1 in ROOTFIX: the escape-shaped legacy-link refusal line (same
        // stderr-alone channel — the migration is deciding per pair before
        // any home exists to attach a notice to).
        'src/Cli/LegacyMigration.php' => 4,
        // +1 in wave 11: noticeAttachment()'s prefix literal (channel 1's note).
        // +1 in step 3.D-2: fireSessionEnd()'s refusal line (channel 1's note).
        // +1 in ISS-080: the stdin-silent grace line (channel 1's note).
        // +1 in ISS-006: failUsage()'s spend-cap refusal argument (channel 1's note).
        // +1 in ISS-041: the turn-hook document's message prefix (channel 1's note).
        // +3 in AUT-2: the defensive picker failUsage, the session-funnel
        // degrade line, and the save-degrade line — all stderr-only, the same
        // pre-launch/after-answer exit-shape decision as --max-cost's family.
        // 1021 F-7 took it BACK to ten: the single-choke label — one
        // ERROR_LABEL const owns the prefix on stderr, the three document
        // emitters (failUsage, failJsonSchemaUnsupported, failUnusableProvider)
        // ship raw `error.message`, and the eight literals this file baked into
        // caller arguments and document arguments are gone. The ten that
        // remain are stderr-alone notices that never reach a document.
        // +1 in C-AGT-7.b: the json_schema_unapplied literal carries its own
        // envelope — a stderr-alone notice that never reaches a document
        // (channel 1's note; the document reports the same fact through the
        // json_schema_applied key).
        'src/Cli/NonInteractive.php' => 18, // +2 AUT-4 refusal prefixes (gate line + decode failUsage); +1 C-AGT-7.b json_schema_unapplied; +1 C-CTX-4.g non-engine honesty gate | +3 D2 RS-DRIVER.b 2026-11-06 --input-format run doors (no-stdin failUsage, the ignored-lines stderr notice, the malformed-line throw message routed through failUsage) — same stderr-only usage decision as every sibling: the refusal exits 2 before any session work begins | +3 BM-1 --batch loop mirrors carrying the candy-code: prefix (schema notice, session save failure, encoding failure)
        // E701: mcpAuth's five failUsage shapes (no action, unknown action,
        // JSON refusal, bad --timeout, missing server) took eleven to sixteen.
        // E710: mcpImport adds the funnel prefix literal plus its five door
        // messages (no source, unknown source, no file, extra operand, cannot
        // read) — sixteen to twenty-two. Same stderr-only decision: malformed
        // CLI usage or an unreadable operand, session never existed, nothing
        // was written anywhere.
        // P-A3: the session verbs' usage doors (a flag for another action,
        // a bad --limit, a stray operand, a missing title, an ambiguous id
        // prefix) took twenty-three to twenty-eight — same stderr-only
        // decision, nothing was opened or changed.
        // +1 in ISS-079: refuseLiveLockedSession()'s envelope-carrying
        // refusal line (usage channel, stderr + JSON document both via
        // NonInteractive::failUsage).
        // +1 in N-2: warnSkippedMcpEntries()'s per-entry 'candy-code: ' skip line.
        // +3 in plan_comparison W4 (PRV-4 tier 2): the `login <provider>` door —
        // usage, too_many_operands and unknown_provider. Same stderr-only
        // decision as every sibling here: a separate CLI process, no live
        // session transcript to name, nothing was opened or changed.
        // PLG-1 2026-10-19: +4 — the two `bundles` dispatch refusals, the
        // installer's needs_source refusal, and the shared `bundlesLine`
        // writer all carry the `candy-code: ` message prefix.
        // DST-3: two `candy-code: ` envelope literals in SelfUpdate's failUsage
        // doors — the flag-exclusivity refusal and the unexpected-operand
        // refusal. Same stderr-only decision as every sibling: the verb runs
        // before any session exists, so there is no transcript to name.
        // +1 in PHA (self-update channels): the `--channel` value door rides
        // the same failUsage envelope, same stderr-only decision.
        // C-EXT-4.b 2026-10-28: +1 — bundlesUsage()'s shared usage-door
        // envelope for the marketplace/search verbs (unknown action, missing
        // operand). Same stderr-only decision as every sibling here.
        // S-L01: three failUsage doors collapsed into the one validate()-driven door.
        'src/Cli/SelfUpdate.php' => 1,
        // C-MCP-4.d 2026-10-28: +2 — the `mcp import --write` doors: the
        // unknown-tier refusal and the unowned-home refusal, both failUsage
        // envelopes fired BEFORE any read or write is attempted. Same
        // stderr-only decision as every sibling here: malformed CLI usage or
        // an unwritable place, session never existed, nothing was written.
        // The write-path refusals and every note ride the existing
        // `mcpImportLine` funnel and the failUsage door, so the DIRECT_SITES
        // roster stayed 6 for this file.
        // C-SEC-8.f 2026-10-29: +1 — the login --keychain not-a-key-arm
        // refusal (the `--keychain` door for a provider whose key candy-code
        // does not store itself), a failUsage envelope fired BEFORE any
        // prompt or spawn. Same stderr-only decision as every sibling here:
        // a separate CLI process, no live session transcript to name,
        // nothing was opened or changed.
        // C-SES-7.b 2026-10-29: +3 — the `session import` arm's own
        // `candy-code: ` envelopes: the missing-operand usage door, the
        // unknown --format usage door, and the import-refused line.
        // C-SES-8.e 2026-10-30: +2 — the `usage` arm's two usage doors (the
        // extra-operand refusal and the bad-window refusal); its store/ledger
        // and --session doors print through renderUsage()/resolveSessionTarget
        // and add no new envelope literal.
        // C-TOOL-5.d 2026-10-30: +5 — the lsp doors: the no-action and
        // unknown-action refusals (a ternary pair), install's missing-language
        // and unexpected-operand refusals, and the install-result writer's
        // own envelope literal beside its fwrite.
        // C-TUI-5.b 2026-10-30: +3 — the `import` verb's three usage doors
        // (no source, unknown source, unexpected operand) each spell the
        // prefix into the message {@see NonInteractive::failUsage()} carries;
        // the verb's own prose never touches stderr — preview, refusals and
        // the settle lines are all stdout echoes on the login arm's model.
        'src/Cli/Subcommands.php' => 93, // 2026-12-18: +2 the workflow not-found refusal's two 'candy-code: workflow tiers: ' prefixed literals — one-shot CLI-verb output on the stderr channel, the same decision as the funnel line they follow | W-1 (cc-eval-1106 wf/w1) 2026-11-09: +10 the workflow verb family's prefixed literals (no-action/unknown-action/flag-does-not-apply/bad-format/need-name/need-id/bad-param usage refusals, the refusal funnel, the signal-pause line) — one-shot CLI-verb output on the stderr channel | CC-QA-1: the funnel notice literal | +21 gc-cli-1106 (2026-11-06): the gc verb family's prefixed literals across its usage refusals (the action-arg match arm's + 640KiB/128MiB/512MiB vacuum headroom + two live-seat lock-refusal + purge/vacuum decline and lock-refusal doors + the corrupt-store funnel + per-action corrupt/usage lines), the status/sessions/analyze/purge/vacuum settle-line literals, and the orphan-sweep/seat-lock/usage/preflight refusal literals the status leg now names — all one-shot CLI-verb output on the stderr channel, the same detached-process decision as every sibling subcommand writer | m54 (2026-11-11): +1 the session-rename reserved-'agent:' usage-door refusal literal — stderr-only one-shot usage error, the same decision class as the adjacent no_title door
        // C-EXT-6.b: the three prefixed reason strings of a refused hook-log
        // write (directory not private, symlinked leaf, throwing append). All
        // three ride RuntimeNoticeSink::warn() behind a once-per-process latch
        // — the AuditHook decision in the channel-6 roster, mirrored: the
        // user's config is intact and the session is unaffected, so this is
        // neither the transcript seam nor silence; it is a notice that the
        // LOG died.
        'src/Hooks/HookLog.php' => 3,
        'src/Observability/BatchEventSink.php' => 2, // the OTLP export-failure line and its shutdown summary: operator telemetry, stderr alone (no session owns the exporter)
        'src/Permissions/PermissionPrompt.php' => 1,
        // Not a message: the protocol schema's `$id` URN
        // (`urn:sugarcraft:candy-code:protocol:v1`, roadmap O-3c) spells the
        // prefix's bytes without its space. Counted so the roster stays a
        // census of the literal; nothing here reaches stderr.
        'src/Protocol/Schema/ProtocolSchema.php' => 1,
        // The first line of the exit report `bin/candy-code` writes (above).
        'src/Tui/FatalExit.php' => 1,
        // 3 until audit 15a A9 - the same coerceValue() site as channel 3.

    ];

    /**
     * Channel 5: call sites of the `warnPermissionConfig*` family.
     *
     * THE ONE CHANNEL WHOSE MESSAGES CHANNEL 4 CANNOT SEE, and the reason it
     * exists — see this class's doc-block. The prefix these lines carry is
     * applied by {@see \SugarCraft\Code\Cli\Bootstrap::STDERR_LINE_FORMAT}
     * at the emitter, so the message literal at the call site contains no
     * `candy-code:` for channel 4 to count.
     *
     * COUNTED AS CALL SITES AND NOT AS MESSAGES, which is a real difference:
     * one call site inside a loop is one row here and any number of lines on
     * the terminal. The event this roster exists to notice is a new PLACE that
     * warns, because that is the thing that gets a routing decision — stderr
     * alone, the transcript seam, or nowhere. How many times it then fires is a
     * property of the run.
     *
     * @var array<string, int>
     */
    private const PREFIXED_WRITER_SITES = [
        // +2 in step 5.11-2: autoReview's two once-per-process warnings (a
        // non-boolean value; on with no provider to review with). Stderr
        // only: the user's config is off, the session is intact and auto
        // mode keeps its old deny-and-strike answer.
        // +1 in ISS-088: foreignAgentPresets() gained its own seam call for
        // the skip/change envelope beside the one the outer catch already raised.
        // +3 in PLG-1 (plan_comparison W6, w6a): the bundles() choke's warning
        // drain, the hooks-declined notice, and the mcp-not-started notice —
        // all THREE on the transcript seam: each names something the session
        // can no longer do with a bundle's surface (read it, run its hooks,
        // talk to its servers), which is exactly channel 5's subject.
        // +3 in C-SEC-7.d: autoReviewModel's three once-per-process warnings
        // (not a string; not spelled provider/model; a provider this build
        // cannot configure). Stderr only, same shape as autoReview's pair:
        // the override is malformed, the session is intact, and the reviewer
        // simply stays OFF rather than burning money on a half-understood
        // guess.
        // +1 in C-SEC-6.b: the project-narrowing notice rides the transcript
        // seam from projectNarrowingRules() — the same routing as the
        // bypass-mode banner it sits beside in the gate build.
        // +1 in C-SEC-7.a: the headless-default notice rides the transcript
        // seam from permissionGate() — the same routing, and the same sibling,
        // as the bypass-mode banner it replaced for the `-p` surface.
        // +2 in C-SEC-7.b: the two launch-narrowing notices ride the transcript
        // seam from useRestricted()/useSafeMode() — the same routing as the
        // bypass-mode banner: stderr stays the complete record, the shelf
        // carries each switch's one row.
        // +1 in C-SEC-7.e: the implicit-autoReview launch notice rides the
        // transcript seam from permissionGate() — same routing, same sibling.
        // +2 in C-SEC-3.b: the two wrong-shape warnings in trustedOriginNames()
        // — a name list whose value is not a list, and an entry that is not a
        // name — ride warnPermissionConfigOnce, the same sibling as every other
        // config-shape notice; the pair parses both opt-in lists, so both arms
        // of the parse warn once each.
        // +1 in the trust-tier ruling (2026-11-20): the project-tier trusted-name
        // notice in Bootstrap::bundles() rides the transcript seam, the same sibling
        // as the hooks-declined and MCP-not-started notices beside it.
        // +1 (2026-12-18): an autoReviewModel naming a Claude Code tier no
        // modelAliases entry maps rides warnPermissionConfigOnce, stderr alone:
        // the reviewer still runs, on the session's model, so the session can
        // still do everything it could; the note is a config-shape notice.
        'src/Cli/Bootstrap.php' => 55,
        // +3 in P1 FIX-2 (L-P1FIX): the three transcript-seam notices of the
        // trusted-bundle hooks arm — uncontained, loose bytes, refused file —
        // moved with the arm's bytes into the TrustedBundleHooks trait under
        // the size ratchet's M6 path. The credit follows the bytes, the same
        // way CarriesSessionLaunchPreset's collision rows above did; the
        // Bootstrap row above is its pre-extraction figure again.
        'src/Cli/TrustedBundleHooks.php' => 1,
    ];

    /**
     * Channel 6: call sites of `RuntimeNoticeSink::warn()`.
     *
     * THE SECOND EMITTER-SIDE FUNNEL — see this class's doc-block. Channel 3
     * sees one `error_log()` inside the sink; these are the places that decided
     * a user should hear about something.
     *
     * WHAT A MOVE HERE MEANS, AND IT IS NOT WHAT A MOVE IN CHANNEL 3 MEANS.
     * Every site here writes stderr AND appends a row to the transcript. That
     * row used to be sent to the model on every subsequent turn; since audit
     * 15b-03 it is a UI-only notice (`Message::$uiOnly`, filtered at every
     * wire encoder), so a new row costs the user's attention in the
     * transcript rather than tokens on every later request - still more than
     * a line on a terminal. The question to answer before bumping this is the routing
     * rule the two parsers' class doc-blocks state: did the parser fail to
     * produce the call the model asked for? If it recovered, the notice belongs
     * on `error_log()` and in channel 3.
     *
     * @var array<string, int>
     */
    private const RUNTIME_NOTICE_SITES = [
        // Roadmap P-C1: a finished Task sub-agent the parent could not store
        // as a child session. The routing decision: the run is gone from the
        // session's reach — it cannot be reopened — which the user cannot see
        // from anywhere else. One site, fired at most once per finished run.
        'src/Agents/AgentManager.php' => 1,
        // E192, round 48: all four of this class's diagnostics, plus E259's
        // fifth — the cleanupStaleWorktrees() catch that used to skip
        // silently. Its own doc-block records the per-site decision, including
        // the one that looks like a recovery and is not — a failed
        // `git worktree remove` leaves the path registered and `prunable`, so
        // the NEXT createWorktree() for that agent id is refused.
        'src/Agents/WorktreeManager.php' => 5,
        // C-AGT-5.e: outbound webhook deliveries report their terminal
        // failures through the sink, never through a raw emitter — one site
        // per failure episode (the exhausted-ladder drop) and one per queue
        // overflow episode, both gated by in-class once-per-streak latches.
        'src/Automation/WebhookDispatcher.php' => 2,
        // P10.S3 (wave 11): the one-time prompt-cache health notice - three
        // consecutive replies that reported no cache buckets while marks
        // were sent. The routing decision: the session is paying full price
        // for a cache it believes it has, which the user cannot see from
        // anywhere else. One site behind a once-per-process-tree latch.
        // Roadmap 3.B-5 (DCP P2-10): the second, the cache that did not
        // recover after a context rewrite - two requests in a row that lost
        // the prefix the one before had cached. Same routing decision (each
        // such request is billed at full input price, invisibly), its own
        // once-per-session latch.
        'src/Backend/CacheHealthWatch.php' => 2,
        // Roadmap 5.3-2: a configured `embeddingModel` whose embeddings failed,
        // so memory recall ranks by keyword only. The routing decision: the
        // user opted into semantic recall and is silently not getting it,
        // which nothing else on screen says. One site behind
        // MemoryRecallBlock::firstReportOf(), so once per reason per process.
        // ISS-070 added the second: the one call in surfaceMemoryFlushRows(),
        // shared by both pre-compaction memory-flush sites — the row names
        // notes the model saved out of a summarisation that is about to drop
        // what it read them from, invisible from anywhere else.
        'src/Backend/EngineBackend.php' => 3, // +1 the symbol-map rebuild notice (chat.symbol_map.rebuilding): first-turn work the user would otherwise see only as a stall
        // plan_comparison W4 (TUI-4a/TUI-5): the five notice-seam writes in
        // Bootstrap — reload_unchanged, reloaded, the collision rows riding the
        // same sink, the macOS Option-as-Meta launch fallback, and the TUI-5
        // reload_refused row (a keybindings file that stopped parsing: the
        // session keeps its live keymap, but the edit the user just made is
        // dead, which nothing else on screen says). The routing
        // decision was made IN THE LANE: these ride the RuntimeNoticeSink
        // deliberately and never a second launch banner, so the keymap state a
        // live session is running on stays visible without a restart notice.
        'src/Cli/Bootstrap.php' => 5,
        // The file `--config` named was removed while the session ran, so what
        // is to be saved is lost. The routing decision: the session can no
        // longer save a setting, and its panes move without a word otherwise.
        // Once per launch.
        'src/Cli/LaunchContext.php' => 1,
        // Audit R1's last residual (wave 11): a nested CLAUDE.md/AGENTS.md
        // that loadForPath() refused or deferred mid-session. The routing
        // decision: a file the user wrote and expects obeyed is NOT being
        // obeyed in full, which is something the session can no longer do —
        // the seam, not stderr alone. One site, once per refused file per
        // session (the loader's announced set), so it cannot grow per turn.
        'src/Context/InstructionFileLoader.php' => 1,
        // S-X07: a stored intent when-path glob that cannot be compiled is disclosed once per
        // tracker - a rule the user wrote is not matching, which the session cannot otherwise say.
        'src/Context/RulePathNudge.php' => 1,
        // Round 49, lane b (E345): the once-per-process notice for a refused audit
        // write. One call site behind a latch, so it is one row and stays one.
        'src/Hooks/BuiltIn/AuditHook.php' => 1,
        // ISS-090(c): the first PCRE evaluation failure of each matcher
        // pattern announces itself where the user can act on it — the same
        // per-turn notice drain AuditHook above uses (a match happens
        // mid-frame; a raw line would land inside a frame the renderer owns).
        // Latched per pattern per object, so the row is one SITE regardless
        // of how often the pathological matcher is exercised.
        'src/Hooks/HookDispatcher.php' => 2, // +1 the matcher-failed-to-evaluate arm, identical wording to HookRegistry's so one drain batch keeps one row
        // C-EXT-6.b: the once-per-process notice for a refused hook-log write
        // (foreign directory, symlinked leaf, or a throwing append). One call
        // site behind a latch, so it is one row and stays one — the AuditHook
        // shape above, mirrored for the same reason: a broken log must announce
        // itself once and never fail the chain it describes.
        'src/Hooks/HookLog.php' => 1,
        'src/Hooks/HookRegistry.php' => 2, // +1 the matcher-failed-to-evaluate arm (ISS-090(c)): same notice-drain decision as the dispatcher's twin
        // X-31a / audit 15a A4: the end-of-stream tool-call flush's two drop
        // warnings (never-streamed payload on a truncated end; arguments that
        // are not a complete JSON object), in the streamed tool-call
        // reassembly OpenAIProvider and - since the W2 handoff -
        // CustomProvider share; CustomProvider's own copy of the flush is
        // gone. Each one is a call the model asked for that will NOT run -
        // the routing rule's "failed to produce the call" arm, decided
        // exactly like SglangProvider's Q7 flush warnings below.
        // S-O21: an over-budget tool-result image/document is dropped from the request; the
        // row names what the model will no longer see, once per payload - the seam, not stderr.
        'src/Providers/AttachmentEncoding.php' => 1,
        'src/Providers/Concerns/ReassemblesStreamedToolCalls.php' => 2,
        // Roadmap 5.13b: a request that moved to the next `fallbackModels`
        // entry. The routing decision: the reply the user reads came from a
        // model they did not choose, priced at its rate — which nothing else
        // on screen says (Part II #37: a fallback must not be silent). One
        // site, one row per switch, and a transient switch pins for a minute,
        // so a dead primary costs one row per minute, not one per request.
        'src/Providers/FallbackProvider.php' => 1,
        // E192, round 48: the two argument-decode refusals, plus the three
        // tool-call flush warnings the Q7 truncation hardening added — a
        // dropped or half-decoded buffered argument is the data corruption
        // this seam exists to record, so they route through it exactly like
        // the refusals do (lane decision 2026-09-04, riding the Q9 commit).
        // The one site round 48 left on error_log() stayed on channel 3 —
        // see its entry there.
        // Audit 15a A18 added two more, both behind the once-per-provider
        // discovery memo so each is at most one row per session: a served
        // model of another family than the configured one (every
        // model-keyed default is then the wrong family's - DeepSeek's
        // effort 400s every Qwen request), and a server launched without
        // `--tool-call-parser` while no textual fallback is armed (every tool
        // call the model asks for would then be lost - the routing rule's
        // "failed to produce the call" arm, predicted rather than observed).
        // Neither is recoverable by this process, and in the TUI error_log()
        // alone lands in a file the user never sees.
        'src/Providers/SglangProvider.php' => 7,
        // A reply cut where the model wrote its template's control tokens: the
        // person sees an answer end early, or a pause while it is asked again.
        'src/Providers/TemplateLeak.php' => 1,
        'src/Providers/ToolCallParser/DsmlToolCallParser.php' => 4,
        'src/Providers/ToolCallParser/MinimaxXmlFallbackToolCallParser.php' => 4,
        // ISS-074 (W1 review fix): a honoured Retry-After is announced through
        // the seam before the sleep. The routing decision: a wait the user
        // cannot see is indistinguishable from a hang — the reply WILL come,
        // but the silence is the session doing something it did not announce,
        // which is exactly what the seam exists to record. One site; the
        // announcement is per breach, throttled by the retry loop itself.
        'src/Providers/TransientFailure.php' => 1,
        // C-TOOL-7.e (CC-new#12): the one-line notice each wholly-malformed
        // tool-call reply emits before the same request is re-issued, one
        // site in each of Runtime::runBatch() and Runtime::runStreaming().
        // The routing decision: the seam, exactly like the Retry-After
        // announcement directly above — a reply the session threw away and
        // re-asked for is the step doing something it did not announce,
        // invisible anywhere else, and it is NOT the transcript arm (the
        // step still completes; nothing was lost permanently). Per discard,
        // bounded by MAX_MALFORMED_RESAMPLES, so a pathological provider
        // costs at most two rows per step.
        'src/Runtime.php' => 2,
        // Item 3.A-2 (the 3.A-1 hand-off): a turn whose file snapshot was
        // refused or failed. The routing decision: `/rewind --files` and
        // `/undo` will not be able to bring those files back, which the user
        // cannot learn from anywhere else until they try. One site behind a
        // once-per-directory-and-reason latch, so a refusal that repeats on
        // every turn (the home directory) is one row per session.
        // SES-1 grew the second: appendUsageRecord()'s dropped spend row, same
        // once-per-process latch shape, same routing answer — a ledger that
        // reads low is something the session can no longer DO with its money
        // figures, invisible anywhere else until /usage is believed.
        'src/Session/EnhancedSessionStore.php' => 2,
        // The system-prompt skill listing cut by its byte budget. The routing
        // decision: a listing the user did not know was cut is exactly what the
        // notice seam is for — "this session got smaller", the same family as
        // the fallback-provider and audit-hook notices. Latched once per
        // process, so one row per session.
        'src/Skills/SkillMatcher.php' => 1,
        // C-TUI-4.a: the custom-theme-file notices, routed through this seam
        // BY DESIGN. The routing decision: a theme name that silently degrades
        // to the default is something the user must see in the transcript, not
        // only on stderr — the session keeps running, but it is not running
        // the theme the user asked for, and no other surface says so. Four
        // sites (name missing, file refused, file malformed, file carries
        // notes), each behind Theme's own once-per-name `$warned` latches, so
        // at most one row per shape per session.
        'src/Theme.php' => 4,
        // Old workflow runs are not pruned while the settings that say how many
        // to keep cannot be read. The routing decision: only the user can
        // correct the file, and nothing else shows that the runs pile up. One
        // site, reached when a run starts and there is a run it would have
        // judged.
        'src/Workflows/WorkflowRunRetention.php' => 1,
    ];

    /**
     * The EMITTER-SIDE FUNNELS: static methods in `src/` that write fd 2 on
     * behalf of callers who do not — file => declarations of the family. This
     * is what makes the "two" in
     * {@see testTheTwoEmitterFunnelsDoNotCountTheSameWrite()} a measurement
     * rather than a name (E269).
     *
     * A FUNNEL, NOT A SITE: `Bootstrap` declares THREE (`warnPermissionConfig`,
     * `...Once`, `...InTranscript`) and they share the channel-5 roster as one
     * family; the sink declares ONE. The derived count is of DECLARATIONS,
     * keyed by what a new funnel would have to add — a `static function
     * warn…(` line — which is why the family prefix filter and the T_STATIC
     * requirement are both load-bearing: an INSTANCE `warn()` is a private
     * helper that formats, not a funnel that emits, and
     * `src/Agents/ForeignAgentPresetRegistry.php`'s one is exactly that (its
     * three calls live on {@see NON_SEAM_WARN_SITES}, and its declaration
     * deliberately does not land here).
     *
     * @var array<string, int>
     */
    private const EMITTER_SIDE_FUNNELS = [
        'src/Cli/Bootstrap.php' => 3,
        'src/Diagnostics/RuntimeNoticeSink.php' => 1,
    ];

    /**
     * The names channels 1, 2 and 3 key on, which an alias can rename out from
     * under them.
     *
     * MEASURED, PHP 8.3.6 — and the measurement is that both of these are real,
     * working PHP rather than a lexer curiosity: `use const STDERR as E;
     * fwrite(E, "x")` runs and writes to fd 2, and `use function fwrite as w;
     * w(STDERR, "x")` runs and does the same. Under the first, channel 1 scores
     * 0 (its scanner needs the token `STDERR` as `fwrite`'s first argument) and
     * channel 2 scores 1 — for the `use` LINE, not for the write — so three
     * writes through `E` are one row on the wrong channel. Under the second the
     * write moves from channel 1 to channel 2, which is milder: the two are
     * complements over the `STDERR` constant, so the pair stays exhaustive and
     * the write is mis-filed rather than lost.
     *
     * SO THIS IS A CHANNEL AND NOT A REPAIR OF CHANNEL 1. Teaching channel 1 to
     * follow an alias means a `use`-resolver, which at the token level must
     * tell an import from a trait `use Foo;` inside a class body — the same
     * token sequence — and a resolver that gets that wrong INVENTS an alias.
     * The unscanned-channel scan already exists to say "a way to reach fd 2
     * that no roster here covers has appeared", and an alias of one of these
     * three names is exactly that. There is none in `src/` or `bin/` today;
     * when one arrives it reds, and whoever adds it decides where it is
     * counted.
     *
     * @var list<string>
     */
    private const ALIASABLE_STDERR_NAMES = [
        'fwrite', 'fputs', 'fprintf', 'vfprintf', 'error_log', 'STDERR',
    ];

    /**
     * Every function that writes to a stream handed to it as its first
     * argument, which is what channel 1 actually means by "an `fwrite(STDERR,
     * …)` site".
     *
     * WHAT THE ALPHABET USED TO BE: `fwrite`, alone.
     *
     * WHAT IS TRUE NOW, and why a one-name alphabet was the wrong size. PHP
     * ships `fputs` as an ALIAS of `fwrite` — same function, no import needed,
     * one token's difference at the call site — so `fputs(STDERR, 'x')` was a
     * direct fd-2 write that scored 0 on channel 1 and landed on channel 2
     * instead (MEASURED, PHP 8.3.6), i.e. on the channel whose reasoning treats
     * a `STDERR` mention as benign because nothing is written through it.
     * `fprintf`/`vfprintf` take the stream first too. That is rule 11's shape
     * exactly: the alphabet had been drawn around the aliasing mechanism the
     * round was already thinking about — `use function fwrite as w` — and it
     * could not express PHP's own aliases, which need no import at all.
     *
     * LATENT AND NOT LIVE. There are no `fputs`, `fprintf` or `vfprintf` calls
     * in `src/` or `bin/` (MEASURED, PHP 8.3.6), so widening the alphabet moved
     * no site between channels and changed no roster. It is the next one that
     * this catches.
     */
    private const STREAM_WRITE_FUNCTIONS = ['fwrite', 'fputs', 'fprintf', 'vfprintf'];

    /**
     * Calls of a method named `warn` in `src/` that are NOT channel-6 sites,
     * per file.
     *
     * THE COMPLEMENT THAT MAKES CHANNEL 6 CHECKABLE (E195). Channel 6's scanner
     * requires the receiver token — `RuntimeNoticeSink` in one of the three
     * spellings PHP lexes differently — and that requirement is what makes it
     * correct AND what makes it blind. MEASURED on PHP 8.3.6, each of these
     * scans as 0 on channel 6 where the bare spelling scans 1:
     * `self::warn()`, `static::warn()`, `$c = RuntimeNoticeSink::class;
     * $c::warn()`, `call_user_func([RuntimeNoticeSink::class, 'warn'])`, and
     * `use … as Sink; Sink::warn()`. They fail QUIET — the site becomes
     * INVISIBLE rather than mis-attributed, which is the shape rule 14 warns
     * about, and it is strictly worse than an over-count: nothing anywhere
     * reports a number that looks wrong.
     *
     * SO EVERY `warn(` CALL IN `src/` IS ACCOUNTED FOR, on channel 6 or here.
     * {@see methodCallSites()} is receiver-agnostic — its doc-block and its
     * own known-positive fixture cover `self::`, `static::`, `$this->`, an
     * aliased import and a variable class name — so the difference between
     * what it counts and what channel 6 counts is exactly the set of `warn`
     * calls channel 6 cannot see. Today that difference is one file's eight
     * `$this->warn(` calls, which are a private method of
     * {@see \SugarCraft\Code\Agents\ForeignAgentPresetRegistry} and have no
     * relation to this seam. A fourth would be a decision, which is the point.
     *
     * WHY THE PARTITION, AND WHY IT IS NOW A CEILING RATHER THAN THE ONLY
     * DEFENCE, AND THIS PARAGRAPH IS E195'S MEASUREMENT KEEPING ITS OWN
     * PREDICTION. WHAT THIS SAID (round 48, declining E195's prescribed
     * `use`-resolver): the resolver "would close the alias case and would also
     * strengthen channels 1, 2 and 5. The channel-5 half is FALSE: channel 5
     * keys on the METHOD name plus a scope operator and never looks at the
     * receiver, so an aliased class cannot hide anything from it — MEASURED,
     * PHP 8.3.6, `use X\Bootstrap as B; B::warnPermissionConfigOnce("x")`
     * already scans 1. And a token-level `use` resolver has to tell an IMPORT
     * from a trait `use Foo;` inside a class body, which is the same token
     * sequence; a resolver that gets that wrong INVENTS an alias, which is a
     * worse failure than the blindness it replaces." WHAT IS TRUE NOW: the
     * channel-5 half of that verdict stands unamended (E225), and the
     * disambiguation fear was real but SOLVABLE — {@see
     * runtimeNoticeSinkAliases()} resolves imports only at brace-depth ZERO,
     * where only imports can live. The trait-`use` collision the paragraph
     * refused the resolver over is not merely avoided by convention, it is
     * avoided by the LANGUAGE: MEASURED, PHP 8.3.6, `class C { use T as X; }`
     * is a PARSE ERROR, so a depth-gated walk can never meet an `as` it should
     * not read as an alias, and the invented-alias failure mode is closed at
     * the source rather than argued about. The alias row above therefore now
     * reds the ROSTER directly; this partition remains the bound for the two
     * spellings no receiver-keyed scan can read — `self::`/`static::` inside
     * another class and a variable class name.
     *
     * THE FOURTH REMAINS OPEN AND IS NAMED RATHER THAN LEFT TO BE FOUND:
     * `call_user_func([RuntimeNoticeSink::class, 'warn'], …)` reaches the name
     * as a STRING, so no scanner keyed on a `T_STRING` call site can see it.
     * There is no site of that shape in `src/` today and E195's own Step judges
     * it not worth an instrument until there is; this file agrees, and says so
     * here so that the agreement is a recorded decision rather than an
     * omission.
     *
     * @var array<string, int>
     */
    private const NON_SEAM_WARN_SITES = [
        // `$this->warn(` calls on the registry's own private helper
        // (ISS-086 grew the importer's name/flag coercion paths).
        'src/Agents/ForeignAgentPresetRegistry.php' => 7,
        // The same for the translator the registry hands opencode files to:
        // both only collect notices the launch then shows.
        'src/Agents/OpencodeToolRules.php' => 12,
    ];

    /**
     * The three operators a method call can be spelled with, and the two
     * partitions of them that
     * {@see testEveryWarnCallInSrcIsEitherASeamSiteOrOnTheNonSeamRoster()}
     * measures separately.
     *
     * EXHAUSTIVE BY CONSTRUCTION, and asserted to be: a method call in PHP
     * 8.3.6 reaches its name through `::`, `->` or `?->` and through nothing
     * else, so the two partitions must sum to the whole. That sum is checked
     * per file rather than assumed, because a fourth spelling appearing in some
     * later PHP is exactly the kind of change that would otherwise make both
     * partitions quietly under-count at once.
     */
    private const WARN_CALL_OPERATORS = [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];

    private const SCOPED_CALL_OPERATORS = [T_DOUBLE_COLON];

    private const INSTANCE_CALL_OPERATORS = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];

    /**
     * The bracket openers PHP lexes as an ARRAY token while lexing the closer
     * that balances them as a plain one-byte string token.
     *
     * MEASURED on PHP 8.3.6 via `token_get_all()`, which is the only version
     * this box has; CI also runs 8.4 and the list is not asserted there. A
     * fourth shape arriving in a later PHP does not silently corrupt the count
     * — {@see argumentCount()} throws when the walk balances on the wrong
     * closer, which is precisely what a missing entry here looks like.
     *
     *  - `T_ATTRIBUTE` is `#[`, closed by `]`.
     *  - `T_CURLY_OPEN` is the `{` of `"{$a}"`, closed by `}`.
     *  - `T_DOLLAR_OPEN_CURLY_BRACES` is `${`, closed by `}`.
     *
     * `match (…) { … }` is NOT one of them and was checked: both its braces are
     * plain string tokens, so the plain opener list already balances it.
     *
     * @var list<int>
     */
    private const ARRAY_TOKEN_OPENERS = [T_ATTRIBUTE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];

    /**
     * Only the words a count in this file could plausibly take. A word outside
     * this map is a sentence the guard cannot read, and that is a FAILURE
     * rather than a skip.
     *
     * WIDER THAN THE ONE WORD IT READS TODAY, ON PURPOSE, and this paragraph
     * exists because a reviewer read that as softening the rule above. It does
     * not, and the reason is that BOTH arms of the guard are failures.
     * {@see testTheInheritedCensusStillAgreesWithTheScan()} does
     * `assertArrayHasKey()` and then `assertSame()` against the live scan, so
     * for a prose word this map does not carry the verdict is "the guard cannot
     * read the sentence", and for one it does carry the verdict is "the prose
     * says N and the scan counts M". A word in this map is still COMPARED; it
     * is never waved through. Adding an entry therefore cannot turn a red into
     * a green — it can only exchange the vaguer failure for the one that names
     * both numbers. What WOULD soften the rule is an `?? continue`, and there
     * is none.
     *
     * The reason to keep the list bounded at all is the other direction: a
     * sentence saying "several" or "a couple" must not be silently readable,
     * and it is not.
     *
     * @var array<string, int>
     */
    private const NUMBER_WORDS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
        'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15,
        'sixteen' => 16, 'seventeen' => 17,
        'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20,
        'twenty-one' => 21, 'twenty-two' => 22, 'twenty-three' => 23, 'twenty-four' => 24,
        'twenty-five' => 25,
        'twenty-six' => 26,
        'twenty-seven' => 27,
        'twenty-eight' => 28,
        'twenty-nine' => 29, 'thirty' => 30, 'thirty-one' => 31, 'thirty-two' => 32,
        'thirty-three' => 33, 'thirty-four' => 34, 'thirty-five' => 35, 'thirty-six' => 36,
        'thirty-seven' => 37, 'thirty-eight' => 38, 'thirty-nine' => 39, 'forty' => 40,
        'forty-one' => 41, 'forty-two' => 42, 'forty-three' => 43, 'forty-four' => 44, 'forty-five' => 45,
        'forty-six' => 46, 'forty-seven' => 47, 'forty-eight' => 48, 'forty-nine' => 49,
        'fifty' => 50, 'fifty-one' => 51, 'fifty-two' => 52, 'fifty-three' => 53, 'fifty-four' => 54, 'fifty-five' => 55, 'fifty-six' => 56, 'fifty-seven' => 57, 'fifty-eight' => 58, 'fifty-nine' => 59, 'sixty' => 60, 'sixty-one' => 61, 'sixty-two' => 62, 'sixty-three' => 63, 'sixty-four' => 64,
    ];

    public function testTheDirectFwriteStderrRosterIsUnchanged(): void
    {
        $actual = self::census('direct');
        self::assertSame(
            self::DIRECT_SITES,
            $actual,
            self::message('fwrite(STDERR, …)', self::DIRECT_SITES, $actual),
        );
    }

    public function testTheIndirectStderrHandleRosterIsUnchanged(): void
    {
        $actual = self::census('indirect');
        self::assertSame(
            self::INDIRECT_SITES,
            $actual,
            self::message('captured STDERR handle', self::INDIRECT_SITES, $actual),
        );
    }

    public function testTheErrorLogRosterIsUnchanged(): void
    {
        $actual = self::census('error_log');
        self::assertSame(
            self::ERROR_LOG_SITES,
            $actual,
            self::message('error_log()', self::ERROR_LOG_SITES, $actual),
        );
    }

    public function testTheSugarcrushMessageShapeRosterIsUnchanged(): void
    {
        $actual = self::census('shape');
        self::assertSame(
            self::MESSAGE_SHAPES,
            $actual,
            self::message('`candy-code: ` message', self::MESSAGE_SHAPES, $actual),
        );
    }

    /**
     * The value-refusal families {@see ArgvParser} emits, counted by parsing
     * rather than by literal: since CC5-ARGV-4 one envelope per family builds
     * every option's message, so the {@see MESSAGE_SHAPES} literal count no
     * longer moves when an option gains or loses a refusal. This census does:
     * each global option that needs a value refuses a missing and a
     * flag-shaped one, each that also refuses an empty one says so, and a
     * verb's value flag and switch carry the four verb-flag refusals. Every
     * one is a pre-launch exit-2 usage decision carrying the `candy-code: `
     * label, stderr alone, the decision recorded on the roster row.
     */
    public function testTheArgvParserValueRefusalsKeepTheirEnvelope(): void
    {
        $lines = [
            ['gc', '--limit'],
            ['gc', '--limit', '--help'],
            ['gc', '--limit='],
            ['gc', '--force=x'],
        ];
        foreach (ArgvParser::commandSpec()->options() as $option) {
            if (!$option->takesValue() || $option->optionalValue()) {
                continue;
            }
            $flag = '--' . $option->name();
            $lines[] = [$flag];
            $lines[] = [$flag, '--help'];
            if ($option->nonEmpty()) {
                $lines[] = [$flag . '='];
            }
        }

        $messages = [];
        foreach ($lines as $line) {
            $error = ArgvParser::parse(['candy-code', ...$line])->usageError;
            self::assertIsString($error, 'candy-code ' . implode(' ', $line) . ' is no longer refused');
            self::assertStringStartsWith('candy-code: ', $error, 'candy-code ' . implode(' ', $line) . ' lost its envelope');
            $messages[$error] = true;
        }

        self::assertCount(\count($lines), $messages, 'two refusals now print the same message, so one of them stopped naming what is wrong');
        self::assertCount(
            36,
            $messages,
            'the ArgvParser value-refusal census moved: 32 for the twelve global value options '
            . '(missing and flag-shaped each, empty for the eight that refuse it) and 4 verb-flag refusals. '
            . 'Decide where the new message belongs, then update the count.',
        );
    }

    public function testTheRuntimeNoticeSeamRosterIsUnchanged(): void
    {
        $actual = self::census('runtime_notice');
        self::assertSame(
            self::RUNTIME_NOTICE_SITES,
            $actual,
            self::message('RuntimeNoticeSink::warn()', self::RUNTIME_NOTICE_SITES, $actual),
        );
    }

    /**
     * CHANNEL 6 IS DISJOINT FROM THE OTHERS AND NOT A RE-COUNT OF ONE, AND THE
     * FUNNELS ARE EXACTLY TWO — the second clause is now a measurement (E269):
     * {@see EMITTER_SIDE_FUNNELS} is derived from the tree by
     * {@see emitterFunnelDeclarations()} in this same test, so a third funnel
     * declaring itself anywhere in `src/` reds this method's own name.
     *
     * The doc-block's claim that the two funnels describe different writes is
     * checkable, so it is checked rather than asserted in prose. If `warn()`
     * were ever inlined back to `error_log()` at a call site, or a call site
     * grew a `candy-code: ` literal of its own, two rosters would start
     * describing one write and both would look healthy.
     */
    public function testTheTwoEmitterFunnelsDoNotCountTheSameWrite(): void
    {
        foreach (self::RUNTIME_NOTICE_SITES as $file => $sites) {
            self::assertGreaterThan(0, $sites, "{$file} is on the channel-6 roster with no sites");

            $source = self::censusSource(\dirname(__DIR__, 2) . '/' . $file);

            // KNOWN-POSITIVE, IN THE SAME TEST AND IN THE SAME SCANNER (rule
            // 15). Every other assertion in this method is an absence, and an
            // absence proves nothing if the instrument is dead: with the
            // channel-6 classifier mutated to never match, all of them pass.
            // Derived from the roster rather than written as a literal, so it
            // cannot drift from it.
            self::assertSame(
                $sites,
                self::scan('runtime_notice', $source),
                "the channel-6 classifier no longer sees {$file}'s sites; every absence below is vacuous",
            );

            // PER SITE, NOT PER FILE, AND E154 IS WHY THE PER-FILE FORM DIED.
            // WHAT THIS SAID: `assertSame(0, scan('shape', $source))` — no
            // channel-6 file may carry a `candy-code: ` literal ANYWHERE. WHAT
            // IS TRUE NOW: three of these files deliberately carry such
            // literals on their RETAINED channel-3 `error_log()` sites (the
            // routing decision was stderr-alone, and E154 made those lines
            // say so in their own bytes), so the per-file absence reds on a
            // true fact and a roster bump would "fix" it by deleting the
            // wrong claim. The disjointness that is actually true of a SEAM
            // write is per-CALL: no `warn(` argument list carries the prefix,
            // because the prefix is a message-authoring choice and the seam
            // is a different emitter's decision to make.
            self::assertSame(
                0,
                self::seamArgumentsCarryingPrefix(self::significantTokens($source)),
                "{$file} routes through RuntimeNoticeSink::warn() AND carries a `candy-code: ` literal "
                    . 'inside a warn() argument list; one of the two channels is now describing the '
                    . "other's write",
            );
        }

        // KNOWN-POSITIVE FOR THAT INSTRUMENTER ITSELF, and it needs two arms
        // because the instrument's whole job is distinguishing per-SITE from
        // per-FILE: a prefixed literal beside a seam call must NOT score, and
        // one inside its arguments MUST. A file-blind mutant (fall back to
        // scan('shape')) answers 1/1 — the second arm is what kills it.
        $bothShapes = <<<'PHP'
            <?php
            error_log('candy-code: a retained channel-3 write');
            RuntimeNoticeSink::warn('an unprefixed seam write');
            PHP;
        self::assertSame(
            0,
            self::seamArgumentsCarryingPrefix(self::significantTokens($bothShapes)),
            'seamArgumentsCarryingPrefix() is counting the file, not the seam site — the per-FILE '
                . 'instrument E154 buried arriving again under a per-SITE name',
        );
        self::assertSame(
            1,
            self::seamArgumentsCarryingPrefix(self::significantTokens(
                "<?php\nRuntimeNoticeSink::warn('candy-code: one call grew a literal of its own');\n"
            )),
            'seamArgumentsCarryingPrefix() has gone blind; every per-site absence above is vacuous',
        );

        // THE FUNNELS THEMSELVES ARE TWO, WHICH IS WHAT THE METHOD NAME ALWAYS
        // CLAIMED AND NOTHING KEPT HONEST (E269). An emitter-side funnel is a
        // STATIC method named `warn` or `warnPermissionConfig*` — the two
        // families that write fd 2 on behalf of callers who do not. Derived
        // from the tree per file; a third funnel declaring itself anywhere in
        // `src/` or `bin/` lands in this map against this roster and reds with
        // the file that grew it named.
        $funnels = [];
        foreach (self::sources() as $relative => $absolute) {
            $declared = self::emitterFunnelDeclarations(self::censusSource($absolute));
            if ($declared > 0) {
                $funnels[$relative] = $declared;
            }
        }
        ksort($funnels);
        self::assertNotEmpty(
            $funnels,
            'no static warn-family funnel is declared anywhere — the roster below, and the "two" in '
                . 'this method name, are being asserted by a dead instrument',
        );
        self::assertSame(
            self::EMITTER_SIDE_FUNNELS,
            $funnels,
            self::message('static warn-family funnel declaration', self::EMITTER_SIDE_FUNNELS, $funnels),
        );

        // The sink is where the two channels legitimately meet, and since
        // W7-C the meeting is a DELEGATION: its stderr copy is the facade's
        // one Log::raw() call, the raw error_log() living only in
        // src/Support/Log.php's sink (which channel 3's roster pins).
        $sink = self::censusSource(\dirname(__DIR__, 2) . '/src/Diagnostics/RuntimeNoticeSink.php');
        self::assertSame(0, self::scan('error_log', $sink), 'the sink grew a raw error_log() again; channel 3 belongs to the facade — warn()s copy must route through Log::raw()');
        self::assertSame(1, self::methodCallSites('raw', $sink), 'the sink stopped writing stderr, or writes it twice — warn()s Log::raw() copy is the family channel for every channel-6 file above');
        self::assertSame(0, self::scan('runtime_notice', $sink), 'the sink calls its own warn()');

        // AND ASKED IN AN ALPHABET THAT CAN ACTUALLY EXPRESS THE ANSWER. The
        // line above cannot: `scan('runtime_notice', …)` requires the literal
        // class token before `::`, and the way a class calls its own static
        // funnel is `self::warn(` — which scans as 0 whether or not it is
        // there (MEASURED, PHP 8.3.6). So the assertion whose message says
        // "the sink calls its own warn()" was blind to the one spelling that
        // sentence describes. {@see methodCallSites()} is keyed on the CALL,
        // not on the receiver, so `self::`, `static::`, `$this->`, an aliased
        // import and a variable class name all count.
        self::assertSame(
            0,
            self::methodCallSites('warn', $sink),
            'the sink calls warn() from inside itself, in some spelling; channel 6 credits the funnel '
                . 'with one Log::raw() copy and would now be counting a write twice',
        );

        // KNOWN-POSITIVE for that scanner too, in the same test: five calls a
        // roster would have to catch, and two shapes that are not calls at all.
        self::assertSame(5, self::methodCallSites('warn', <<<'PHP'
            <?php
            use A\B\RuntimeNoticeSink as Sink;
            class A {
                public static function warn(string $m): void {}
                public function f(): void {
                    self::warn('a');
                    static::warn('b');
                    $this->warn('c');
                    Sink::warn('d');
                    $c = RuntimeNoticeSink::class;
                    $c::warn('e');
                    $callable = self::warn(...);
                }
            }
            PHP), 'methodCallSites() has gone blind; the assertion above is vacuous');

        // AND THE SAME FIXTURE THROUGH THE PARTITION
        // {@see testEveryWarnCallInSrcIsEitherASeamSiteOrOnTheNonSeamRoster()}
        // now measures with, since a partition whose halves are both dead sums
        // to a correct-looking whole in every file that has no calls at all.
        // Four of the five are `::` — self, static, an aliased import and a
        // variable class name, which is every spelling channel 6 cannot read —
        // and exactly one is `->`.
        $partitionFixture = <<<'PHP'
            <?php
            use A\B\RuntimeNoticeSink as Sink;
            class A {
                public static function warn(string $m): void {}
                public function f(): void {
                    self::warn('a');
                    static::warn('b');
                    $this?->warn('c');
                    Sink::warn('d');
                    $c = RuntimeNoticeSink::class;
                    $c::warn('e');
                    $callable = self::warn(...);
                }
            }
            PHP;
        self::assertSame(
            4,
            self::methodCallSites('warn', $partitionFixture, self::SCOPED_CALL_OPERATORS),
            'the scoped half of the partition has gone blind, so a seam write in any `::` spelling '
                . 'would now pass the roster it is supposed to red',
        );
        self::assertSame(
            1,
            self::methodCallSites('warn', $partitionFixture, self::INSTANCE_CALL_OPERATORS),
            'the instance half of the partition has gone blind — `?->` included, which is the spelling '
                . 'this fixture uses precisely because the bare `->` one is the obvious one to test',
        );

        self::assertArrayNotHasKey('src/Diagnostics/RuntimeNoticeSink.php', self::RUNTIME_NOTICE_SITES);
    }

    /**
     * EVERY `warn(` CALL IN `src/` IS EITHER A CHANNEL-6 SITE OR ON
     * {@see NON_SEAM_WARN_SITES} — see that constant for why (E195).
     *
     * WHAT THIS SAID: "THE ASSERTION IS THE DIFFERENCE, PER FILE, and not two
     * totals. A total would net a new hidden seam call against a removed
     * `$this->warn(` and report nothing; the per-file identity cannot."
     *
     * WHAT IS TRUE NOW, MEASURED rather than reasoned. The per-file identity
     * nets too, inside a file, and round 48's review demonstrated it: add
     * `use …\RuntimeNoticeSink as Sink;` to
     * `src/Agents/ForeignAgentPresetRegistry.php` and turn ONE of its three
     * `$this->warn(` calls into `Sink::warn(`. That was a working seam write in
     * the spelling channel 6 was blindest to. {@see methodCallSites()} is
     * receiver-agnostic and still counted 3; `scan('runtime_notice', …)`
     * scored 0; the gap was still 3; the roster still matched. The whole census
     * ran byte-identical to baseline. The netting was available in that file
     * precisely BECAUSE it is the only one carrying a non-zero non-seam budget
     * — there were three calls to displace.
     * WHAT IS TRUE SINCE E195 LANDED THE ALIAS RESOLVER: that mutation no
     * longer runs the netting at all. `scan('runtime_notice', …)` now scores 1
     * through {@see runtimeNoticeSinkAliases()}, the gap drops to 2 against a
     * roster that says 3, and the write reds the ROSTER directly — exactly the
     * outcome the paragraph below calls "twice over", upgraded from partition-
     * only to partition-plus-channel.
     *
     * WHY THIS STILL EARNS ITS PLACE, and what was added rather than removed.
     * The difference is kept, because its `assertGreaterThanOrEqual()` arm is
     * the only thing that reds when the two scanners contradict each other. But
     * the identity is no longer the whole guard: the `warn(` calls are now
     * PARTITIONED BY OPERATOR and each half pinned against its own roster.
     * `::warn(` — every spelling of a seam write, `self::`, `static::`,
     * `$class::` and an aliased import included — must equal
     * {@see RUNTIME_NOTICE_SITES} per file; `->warn(`/`?->warn(` must equal
     * {@see NON_SEAM_WARN_SITES}. A hidden seam write now reds TWICE over: it
     * appears in a file the scoped roster credits with none, and it is missing
     * from the instance roster it displaced. Displacement is what the old
     * formulation could not see, and it is the direction a partition closes and
     * a difference cannot.
     *
     * BOTH INSTRUMENTS ARE LOAD-BEARING IN BOTH DIRECTIONS, which is what makes
     * this something other than an absence assertion. A dead
     * {@see methodCallSites()} reports 0 for a file the roster credits with 3
     * and reds; a dead `scan('runtime_notice', …)` makes the gap equal the
     * whole `warn` count in four files that are supposed to have none and reds.
     * The fixture at the bottom is still there, because "both would red" is an
     * argument and the fixture is a measurement — and because it is the only
     * thing here that demonstrates what the alias resolver does and does not
     * reach: the positive import, the negative trait-`use`, and the failure it
     * refuses rather than guessing through.
     */
    public function testEveryWarnCallInSrcIsEitherASeamSiteOrOnTheNonSeamRoster(): void
    {
        $gaps = [];
        $scoped = [];
        $instance = [];

        foreach (self::sources() as $relative => $absolute) {
            $source = self::censusSource($absolute);
            $all = self::methodCallSites('warn', $source);
            $viaScope = self::methodCallSites('warn', $source, self::SCOPED_CALL_OPERATORS);
            $viaObject = self::methodCallSites('warn', $source, self::INSTANCE_CALL_OPERATORS);

            self::assertSame(
                $all,
                $viaScope + $viaObject,
                "{$relative}: the two operator partitions no longer sum to every warn() call, so a "
                    . 'method-call spelling exists that neither roster below can see',
            );

            if ($viaScope > 0) {
                $scoped[$relative] = $viaScope;
            }
            if ($viaObject > 0) {
                $instance[$relative] = $viaObject;
            }

            $gap = $all - self::scan('runtime_notice', $source);

            self::assertGreaterThanOrEqual(
                0,
                $gap,
                "{$relative}: channel 6 counts more RuntimeNoticeSink::warn() sites than there are calls of "
                    . 'a method named warn() at all. One of the two scanners is wrong; they cannot both be.',
            );

            if ($gap > 0) {
                $gaps[$relative] = $gap;
            }
        }
        ksort($gaps);
        ksort($scoped);
        ksort($instance);

        // THE PARTITION, WHICH IS WHAT CLOSES DISPLACEMENT. Every `::warn(` in
        // `src/` is a seam write in SOME spelling — this package has no other
        // static `warn()` — so the scoped half must be channel 6's roster
        // exactly. `self::`, `static::` and a variable class name all land here
        // even though `scan('runtime_notice', …)` cannot read them (an aliased
        // import it CAN now read — E195's resolver — which is what the bottom
        // fixture of this test measures), and that is the point: this roster is
        // keyed on the CALL and channel 6's is keyed on the RECEIVER, so a write
        // that hides from one is counted by the other.
        self::assertSame(
            self::RUNTIME_NOTICE_SITES,
            $scoped,
            'a `::warn(` call in src/ is not where channel 6 says the seam writes are. Either a seam '
                . 'write appeared in a spelling channel 6 cannot read (self::, static::, $class::, or an '
                . 'alias inside a braced namespace block) — in which case the census is under-counting by '
                . 'that much — or somebody added a static warn() that is not the sink\'s, which needs its '
                . 'own roster.',
        );

        self::assertSame(
            self::NON_SEAM_WARN_SITES,
            $instance,
            'an instance `->warn(` call in src/ is not on the non-seam roster. A DISAPPEARING one matters '
                . 'as much as a new one: round 48 hid a seam write by replacing exactly one of these, and '
                . 'the difference-based assertion below saw nothing because the totals still balanced.',
        );

        self::assertSame(
            self::NON_SEAM_WARN_SITES,
            $gaps,
            'a call of a method named warn() in src/ is not a channel-6 site and is not on the non-seam '
                . 'roster. Either it is somebody else\'s warn() — add it to NON_SEAM_WARN_SITES with a '
                . 'sentence saying whose — or it is a seam write in one of the spellings channel 6 cannot '
                . 'see (self::, static::, a variable class name — an aliased import it CAN see since E195, '
                . 'and reds the roster itself instead), in which case channel '
                . '6\'s roster is under-counting by that much and the census is quietly wrong.',
        );

        // WHAT THE ALIAS RESOLVER REACHES AND REFUSES, MEASURED IN THE SAME
        // TEST rather than argued (E195 closed what used to be this test's
        // blindness demonstration: an aliased import used to score 0 here and
        // the row proved the scanners DISAGREED; it now scores 1 and the row
        // proves they AGREE, which is the same instrument doing the same job on
        // the shape that motivated it). Three shapes, one drive each.
        // FIRST: the bare alias, the exact shape round 48's review planted.
        $aliased = "<?php\nuse SugarCraft\\Code\\Diagnostics\\RuntimeNoticeSink as Sink;\nSink::warn('x');\n";
        self::assertSame(
            1,
            self::scan('runtime_notice', $aliased),
            'channel 6 no longer resolves an aliased class import — the row this instrument used to '
                . 'score 0 on, which is the whole E195 defect arriving again',
        );
        self::assertSame(
            1,
            self::methodCallSites('warn', $aliased),
            'the receiver-agnostic scanner has gone blind to an aliased import, so the partition above '
                . 'cannot bound the shapes the channel still cannot read',
        );
        // SECOND: a GROUP import — `use A\B\{Sink as S}` — because the braces
        // make every naive list-parser stop at the `{`.
        self::assertSame(
            1,
            self::scan('runtime_notice', <<<'PHP'
                <?php
                use SugarCraft\Code\Diagnostics\{ForeignThing, RuntimeNoticeSink as Sink};
                Sink::warn('x');
                PHP),
            'the resolver does not read group-use clauses, so an aliased import inside braces is blind '
                . 'again — the spelling this fixture exists to keep honest',
        );
        // THIRD: the disambiguation the resolver is gated on. A trait `use`
        // inside a class body is the same T_USE token, and E195's decline was
        // written fearing a resolver would INVENT an alias from one. The depth
        // gate cannot: MEASURED, PHP 8.3.6, `class C { use T as X; }` is a
        // PARSE ERROR, so the only `as` the language allows after a depth-zero
        // `use` is an import alias. A depth-one `use Trait;` followed by a
        // top-level `TraitName::warn(` must still score 0.
        self::assertSame(
            0,
            self::scan('runtime_notice', <<<'PHP'
                <?php
                class C {
                    use LocalTrait;
                    public function f(): void {}
                }
                LocalTrait::warn('x');
                PHP),
            'the resolver is no longer gated on brace depth, so trait `use` lines can invent aliases — '
                . 'the invented-alias failure E195 was declined over until the parse error made it impossible',
        );
        // AND THE FAIL-CLOSED HALF: an import that never reaches its `;` throws
        // rather than answering with a silently empty alias map. Driven in a
        // try/catch rather than expectException because an expectException
        // ends this test at the throw, and every assertion above has to have
        // run first while the ones conceptually follow keep running after.
        $threw = null;
        try {
            self::scan('runtime_notice', "<?php\nuse SugarCraft\\Code\\Diagnostics\\RuntimeNoticeSink as Sink\n");
        } catch (\RuntimeException $e) {
            $threw = $e->getMessage();
        }
        self::assertNotNull(
            $threw,
            'an unterminated `use` import now answers the channel-6 scan with a quiet zero — rule 14 '
                . 'one level down: the resolver must refuse, not guess',
        );
        self::assertStringContainsString(
            'never reaches its',
            (string) $threw,
            'the resolver throws, but not with the named failure — a different walk broke and this '
                . 'fixture cannot tell which',
        );
    }

    /**
     * {@see \SugarCraft\Code\Agents\WorktreeManager} carries FIVE channel-6
     * sites, and since roadmap 4.9 exactly TWO files construct it —
     * `Bootstrap::tools()` (for `Task`'s isolated runs) and
     * `BackgroundCommand::spawnThunk()` (for a `/bg` worktree session) — so all
     * five are live. Until then NOTHING built it and this test pinned that
     * dormancy; the history below is why the pin exists at all, and it now pins
     * the reachability the same way.
     *
     * WHY A DORMANCY GUARD AND NOT A DELETION. "DORMANT IS NOT UNGATED" is this
     * package's own doctrine — {@see \SugarCraft\Code\Agents\WorktreeConfig}
     * is the file it was written against — and a dormant emitter's channel is
     * the channel its FIRST caller inherits. Round 48 routed all four of its
     * then-diagnostics onto the seam for that reason, E259 added the fifth
     * directly on it, and round 48 then wrote two doc-blocks describing them as
     * firing "while the alternate screen is up", which was a reachability claim
     * that had never been checked and was false. This guard exists so the next
     * such sentence is a red rather than a plausible paragraph.
     *
     * WHAT IT ASSERTS, in two halves that fail differently. The roster half
     * pins the five sites; the construction half pins the two builders. A
     * file that starts (or stops) building one reds here with a message
     * telling the reader which paragraphs may now be out of date, which is the
     * moment to REWRITE them — not to delete this test.
     *
     * WHAT THE SCANNER CANNOT SEE, named rather than left to be found:
     * `new $class` with the name in a variable. MEASURED on this tree, PHP
     * 8.3.6, there are SIX such sites and all six are in
     * `src/Providers/VertexProvider.php`, across four variables —
     * `$requestClass`, `$clientClass`, `$bodyClass`, `$valueClass` — each
     * assigned a literal `Google\…` protobuf class-name string earlier in the
     * same method, so none of them can be this class. (A previous draft of this
     * sentence said "three lines above the `new`". The six distances are 3, 4,
     * 4, 4, 4 and 6, so that was one site of six; a line-distance in a comment
     * rots on the next edit anyway, and naming the variables does not.) Also
     * invisible:
     * `(new ReflectionClass(...))->newInstance()` and container resolution,
     * neither of which this package does.
     *
     * A NOTE ON THE LEXER THAT COST A DRAFT OF THIS TEST. In `Foo::new(`, PHP
     * 8.3.6 lexes `new` as `T_NEW` and not as `T_STRING` — so the project's
     * canonical `::new()` factory is invisible to every scanner in this file
     * that keys on {@see callableName()}, {@see methodCallSites()} included.
     * That is why {@see constructionSites()} matches the factory shape on
     * `T_NEW` explicitly.
     *
     * WHAT THIS SAID: "…and why a naive 'count the `new` tokens' scan of `src/`
     * reports 285 rather than 6."
     *
     * WHAT IS TRUE NOW: no generator produces 285. MEASURED, PHP 8.3.6, token
     * walk over `src/` plus `bin/candy-code`: `T_NEW` tokens number in the
     * thousands, `T_NEW` followed by a name token slightly fewer, textual
     * occurrences of `new ` slightly fewer again — and none of the five
     * candidate readings lands anywhere near 285. The trailing "rather than 6"
     * was borrowed from a different paragraph two sentences earlier, where 6 is
     * the `new $variable` count; the fixture below asserts 5, not 6, so the
     * comparison did not even name this test's own answer.
     *
     * WHY THE POINT STILL EARNS ITS PLACE, restated over something that cannot
     * rot. A cardinality over `src/` written into prose is wrong the moment any
     * other work merges, which is half of why that figure went unchallenged.
     * The comparison is therefore made against the FIXTURE below, in the
     * fixture's own assertion: a bare `T_NEW` count over it is EIGHT where
     * {@see constructionSites()} answers FIVE (four `new` shapes and the named
     * factory line E258's second arm added). The gap is the whole reason this
     * scanner discriminates by token shape instead of counting `new`.
     */
    public function testTheWorktreeManagerSeamSitesAreLiveWhereTheTwoBuildersConstructIt(): void
    {
        self::assertSame(
            5,
            self::RUNTIME_NOTICE_SITES['src/Agents/WorktreeManager.php'] ?? 0,
            'WorktreeManager left channel 6; the dormancy reasoning below is about sites that no longer exist',
        );

        $built = [];
        foreach (self::sources() as $relative => $absolute) {
            $sites = self::constructionSites('WorktreeManager', self::censusSource($absolute));
            if ($sites > 0) {
                $built[$relative] = $sites;
            }
        }
        ksort($built);

        // Roadmap 4.9 WIRED IT, which is the day this guard was written for:
        // the pin moved from "nothing builds it" to the two builders, and the
        // four doc-blocks that argued dormancy (WorktreeManager's, Bootstrap's,
        // WorktreeConfig's, Chat::subscriptions()'s) were rewritten with it.
        // Roadmap 4.9's background-Task fix added a third builder, the
        // background daemon's BackgroundSessionRunner.
        // C-AGT-6.c added a fourth, the main-session `--worktree` door: its
        // count is 4 because this scanner reports the file's WorktreeManager
        // calls one by one — mainAgentId, ::new, and mainBranchName twice —
        // not one per construction.
        // CAND-5 (wf-g2g3, G2): +EngineExecutor — a workflow stage task that
        // asks isolation: worktree builds one lazily for its own environment
        // root when no session pool was injected. That is the stage twin of
        // LaunchContext's per-session site, and it is why the seam must stay
        // live from the pool too.
        // RS-AGENT-A5 (wf/a5): +WorktreeHandoff — the `agents handoff` report
        // builds one per invocation to read the registry (branchOf and the
        // path/dirty probes); it never creates, removes, or releases a worktree.
        // LaunchContext's second site: harnessReadRoots() builds one only to
        // read scratchBasePath() — the parent's read-only root for scratch
        // directories outside the project. It creates, releases and sweeps
        // nothing, so no seam site fires from it.
        // +LaneTail, read-only the same way: a background run cut off by a
        // timeout or a stop settles, and its announcement names the worktree
        // and branch the run kept (branchOf and worktreePath only).
        self::assertSame(
            // W5-C (v4:F5): the runner's path changed, so ksort() lands it first.
            // W7-E (2026-10-21, S1b composition split): tools()'s body — the
            // Bootstrap-side builder of the launch's WorktreeManager — moved to
            // LaunchContext, so the construction site lands there now; the
            // Bootstrap::tools() public delegate keeps the doc-blocks' claim
            // about which door builds it true.
            ['src/Agents/EngineExecutor.php' => 1, 'src/Agents/WorktreeHandoff.php' => 1, 'src/Background/BackgroundSessionRunner.php' => 1, 'src/Background/LaneTail.php' => 1, 'src/Cli/LaunchContext.php' => 2, 'src/Cli/MainWorktree.php' => 4, 'src/Host/Commands/BackgroundCommand.php' => 1],
            $built,
            'the set of files that construct — or statically call — a WorktreeManager moved. Its five '
                . 'seam sites fire wherever it is built: re-read WorktreeManager\'s class doc-block (which '
                . 'names the builders) and Chat::subscriptions()\'s in-turn clause, rewrite whichever no '
                . 'longer holds, then re-pin the set here.',
        );

        // KNOWN-POSITIVE THROUGH THE SAME SCANNER IN THE SAME TEST (rule 15).
        // An assertion of [] proves nothing unless something here proves the
        // instrument still matches. Round 44 shipped an empty census whose
        // scanner was dead and stayed green through 18,228 assertions.
        //
        // FIVE CONSTRUCTIONS AND FOUR NON-CONSTRUCTIONS, in one fixture: the
        // bare, fully-qualified and namespace-qualified `new`, the `::new()`
        // factory, and — E258's second arm, the shape that reported ZERO for
        // `SglangProvider` while a run was building one — a NAMED static
        // factory; against a different class, a `::class` reference, the
        // DECLARATION of a static method named `new`, and — the shape that
        // matters most, because it is what `src/` is full of — a `::new()`
        // factory call on some other class.
        $fixture = <<<'PHP'
            <?php
            use SugarCraft\Code\Agents\WorktreeManager;
            $a = new WorktreeManager();
            $b = new \SugarCraft\Code\Agents\WorktreeManager($config);
            $c = Agents\WorktreeManager::new('/repo');
            $d = new Agents\WorktreeManager($config);
            $h = WorktreeManager::createFromConfig('/repo');
            $e = new WorktreeConfig();
            $f = WorktreeManager::class;
            $g = WorktreeConfig::new();
            class X { public static function new(): self { return new self(); } }
            PHP;

        self::assertSame(
            5,
            self::constructionSites('WorktreeManager', $fixture),
            'constructionSites() has gone blind; the empty assertion above is vacuous',
        );

        // THE NAIVE COUNT, GENERATED HERE RATHER THAN QUOTED. Eight `T_NEW`
        // tokens against five sites this scanner answers — the four `T_NEW`
        // shapes the scanner must reject are a different class, that class's
        // `::new()` factory, the DECLARATION of a static `new()`, and `new
        // self()`, and the fifth of the scanner's answer is the named factory,
        // which carries NO `T_NEW` at all: the naive count and this scanner
        // now disagree in BOTH directions, and each direction is an E258-class
        // hole in the other instrument. This is the comparison a `src/`-wide
        // figure used to make in prose, moved onto something a merge cannot
        // invalidate.
        $naive = 0;
        foreach (self::significantTokens($fixture) as $token) {
            if (\is_array($token) && $token[0] === T_NEW) {
                $naive++;
            }
        }
        self::assertSame(
            8,
            $naive,
            'the fixture no longer carries eight `new` tokens, so the paragraph above comparing the '
                . 'naive count against this scanner\'s five is describing a fixture that is gone',
        );

        // AND THE ARM ON THE LIVE TREE, WHICH IS THE POINT E258 WAS FILED AT:
        // `src/Providers/ProviderFactory.php` constructs `SglangProvider` on
        // every run and this scanner used to answer ZERO for it — a false
        // dormancy two lanes independently wrote around. THREE static calls on
        // the class live in that file (MEASURED at E154's tree: the factory
        // openAiCompatible(), the decoder accessor argumentDecoder() fed to the
        // parser's ::new(), and the predicate isDeepSeekV4() selecting the
        // default) — the third is exactly the over-attribution the arm's
        // doc-block owns: a predicate builds nothing, but a dormancy guard that
        // cannot see a live class is the failure being retired. If the file
        // gains or loses a static call on the class, the delta names itself.
        $providerFactory = self::censusSource(\dirname(__DIR__, 2) . '/src/Providers/ProviderFactory.php');
        self::assertSame(
            3,
            self::constructionSites('SglangProvider', $providerFactory),
            'constructionSites() no longer answers 3 for SglangProvider in ProviderFactory.php — the '
                . 'three static-call sites the arm was pinned at (openAiCompatible, argumentDecoder, '
                . 'isDeepSeekV4) moved, so re-derive them here rather than restoring a zero this '
                . 'scanner cannot see through',
        );
        self::assertGreaterThan(
            0,
            \substr_count($providerFactory, 'SglangProvider::'),
            'the live arm lost its textual witness: if SglangProvider:: no longer appears in '
                . 'ProviderFactory.php, the pin above tests a fossil and the sentence naming E258\'s '
                . 'two sites needs rewriting with the file',
        );

        // AND IT MUST NOT SEE A DOC-COMMENT. `WorktreeManager`'s own doc-blocks
        // mention `new WorktreeManager()` and `WorktreeManager::new($repoRoot)`
        // five times between them (MEASURED, this tree) — a guard that read
        // them would red on its own explanation of why it is green.
        //
        // ONE COMMENTED CONSTRUCTION AND ONE LIVE ONE, ASSERTING *ONE*, and not
        // a comment-only fixture asserting zero. A comment-only fixture cannot
        // discriminate here and the first draft of this test shipped one:
        // `token_get_all()` returns a whole comment as a SINGLE `T_DOC_COMMENT`
        // or `T_COMMENT` token (MEASURED, PHP 8.3.6), so a `T_NEW` never
        // appears inside one and NO mutation of this scanner's comment handling
        // can make an all-comments source answer anything but zero. Mutating
        // `significantTokens()` out of {@see constructionSites()} entirely left
        // that assertion green. Asserting ONE fails in both directions instead:
        // a grep-shaped reimplementation counts the comments and answers two,
        // a dead scanner answers zero.
        self::assertSame(1, self::constructionSites('WorktreeManager', <<<'PHP'
            <?php
            /** Built by `new WorktreeManager()` or `WorktreeManager::new($root)`. */
            // new WorktreeManager();
            $live = new WorktreeManager();
            PHP), 'constructionSites() no longer separates a commented constructor from a called one');
    }

    /**
     * AN ANONYMOUS CLASS NAMING THE TARGET IN ITS HEADER IS A FAILURE, NOT A
     * ZERO — the third of this file's refusals, alongside
     * {@see testTheDepthWalkRedsOnAnOpenerItDoesNotRecognise()} and
     * {@see testTheAliasScanRedsOnAnImportThatNeverTerminates()}, and here for
     * the same reason: `new class extends WorktreeManager {}` constructs a
     * subclass, which lights the four seam sites exactly as thoroughly as
     * constructing the class itself, and it is the one construction shape
     * {@see constructionSites()} cannot attribute.
     *
     * NOT REACHABLE FROM THE CENSUS TODAY, which is why it needs its own test:
     * a token walk over `src/` and `bin/` found no `new class` at all when this
     * was written (MEASURED, PHP 8.3.6), so nothing else in this suite fires
     * the throw and an unfired throw is an assumption rather than a guard. The
     * file count that walk covered is deliberately NOT recorded here: a
     * cardinality over `src/` written into prose is wrong the moment any other
     * work merges, and this claim does not need one to stand up.
     *
     * THE NEGATIVE HALF MATTERS AS MUCH. An anonymous class that does NOT name
     * the target must still answer, or the refusal would make every future
     * `new class` in this package unmeasurable — so the same shape extending
     * something else scans quietly, and the live construction beside it is
     * still counted.
     */
    public function testTheConstructionScanRedsOnAnAnonymousClassItCannotAttribute(): void
    {
        self::assertSame(1, self::constructionSites('WorktreeManager', <<<'PHP'
            <?php
            $other = new class ($arg) extends WorktreeConfig implements Countable {};
            $live = new WorktreeManager();
            PHP), 'an anonymous class extending something else now derails the walk');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot attribute');

        self::constructionSites('WorktreeManager', <<<'PHP'
            <?php
            $x = new class ($config) extends WorktreeManager {};
            PHP);
    }

    /**
     * AND THE OTHER END OF THE SAME WALK: A HEADER THAT NEVER OPENS A BODY.
     *
     * {@see refuseUnattributableAnonymousClass()} has two throws and only the
     * one above was reachable from anything. MEASURED, PHP 8.3.6: replacing
     * this one with a bare `return` left the whole file GREEN — 92 tests, 4893
     * assertions, run filtered to this file, so the survival is a claim about
     * the guards in it. That is E363's shape rather than dead code: a branch
     * that fires only on input the real population cannot contain is
     * unpinnable BY that population, and the fixture has to be synthetic.
     *
     * The header below extends something that is NOT the class being counted,
     * so the first throw cannot answer for it, and the token stream simply
     * stops — which is what a truncated or hand-built stream looks like, and
     * `token_get_all()` lexes it without complaint. Quietly returning here
     * would report a construction site the walk never actually resolved.
     */
    public function testTheConstructionScanRedsOnAnAnonymousClassHeaderThatNeverOpensABody(): void
    {
        // The control first: the SAME shape, terminated, is not an error.
        self::assertSame(0, self::constructionSites('WorktreeManager', <<<'PHP'
            <?php
            $x = new class ($config) extends SomethingElse {};
            PHP), 'a terminated anonymous class extending something else is not a site and not an error');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('never opens a body');

        self::constructionSites('WorktreeManager', '<?php $x = new class ($config) extends SomethingElse');
    }

    public function testThePrefixedWriterRosterIsUnchanged(): void
    {
        $actual = self::census('prefixed');
        self::assertSame(
            self::PREFIXED_WRITER_SITES,
            $actual,
            self::message('warnPermissionConfig*()', self::PREFIXED_WRITER_SITES, $actual),
        );
    }

    /**
     * Channel 5's one file decomposes into its three entry points, and the
     * transcript one is the count `Bootstrap` already declares.
     *
     * WHY THIS IS NOT A SECOND HAND-MAINTAINED INTEGER, which is the objection
     * the sibling census raises against exactly that shape and is right to.
     * `PREFIXED_WRITER_SITES` carries channel 5's total and
     * {@see \SugarCraft\Code\Cli\Bootstrap::TRANSCRIPT_SEAM_CALL_SITES}
     * carries one of its three components; this test is what makes the second a COMPONENT of the first
     * rather than an unrelated number that happens to be smaller. Add a seam
     * call and both move together; add a stderr-only warning and only the total
     * moves, which is the distinction a reader of either census wants and
     * neither could previously make.
     *
     * WHICH CENSUS OWNS WHAT: the seam count and its ten prose sentences belong
     * to
     * {@see \SugarCraft\Code\Tests\Cli\BootstrapTranscriptSeamCallSiteCensusTest},
     * and nothing here duplicates them. This file owns the OTHER two entry
     * points, which that file does not count and no census did before channel 5.
     */
    public function testTheWarnFamilyDecomposesIntoItsThreeEntryPoints(): void
    {
        $source = self::censusSource(\dirname(__DIR__, 2) . '/src/Cli/Bootstrap.php');

        $direct = self::scan('prefixed:warnPermissionConfig', $source);
        $once = self::scan('prefixed:warnPermissionConfigOnce', $source);
        $seam = self::scan('prefixed:warnPermissionConfigInTranscript', $source);

        self::assertSame(
            Bootstrap::TRANSCRIPT_SEAM_CALL_SITES,
            $seam,
            'the transcript-seam component of channel 5 no longer equals Bootstrap::'
                . 'TRANSCRIPT_SEAM_CALL_SITES. One of the two scans is wrong, or a seam call was added '
                . 'without the sibling census noticing; do not bump either number until you know which.',
        );
        self::assertSame(1, $direct, 'the number of warnings that go to stderr and bypass the once-guard moved');
        self::assertSame(17, $once, 'the number of stderr-only, once-per-process warnings moved');
        self::assertSame(
            self::PREFIXED_WRITER_SITES['src/Cli/Bootstrap.php'],
            $direct + $once + $seam,
            'the three entry points no longer add up to the channel-5 roster; the scanner is double-counting '
                . 'or the family gained a fourth entry point',
        );
    }

    /**
     * NO STDERR CHANNEL OUTSIDE THE SCANNED ONES HAS APPEARED.
     *
     * This is the only claim of exhaustiveness this file makes, and it is
     * deliberately a narrow one: it does not prove that no other way to reach
     * fd 2 exists in PHP, it proves that the FOUR other ways this application
     * could plausibly acquire one have not been used. `php://stderr` and
     * `php://output` opened as streams; `error_log()`'s three-argument
     * destination form, which routes somewhere channel 3's reasoning about
     * `ini_get('error_log')` does not cover; and — added by E195 — a
     * `use function`/`use const` import that renames `fwrite`, `error_log` or
     * `STDERR`, which does not add a way to reach fd 2 so much as take an
     * existing one out of the other scanners' alphabet. See
     * {@see ALIASABLE_STDERR_NAMES} for what each of those does to channels 1
     * and 2, measured.
     *
     * AND THE CLAIM IS ONLY AS WIDE AS ITS ALPHABET, which is the thing to
     * attack before believing it. WHAT THIS SAID, implicitly, by listing the
     * import-renaming channel as the answer to aliasing: that renaming an
     * import is how a write becomes unrecognisable. WHAT IS TRUE NOW: PHP
     * renames two of these itself. `fputs` IS `fwrite`, no import required, and
     * `fprintf`/`vfprintf` take the stream first as well — so before
     * {@see STREAM_WRITE_FUNCTIONS} existed, `fputs(STDERR, 'x')` scored 0 on
     * channel 1 and 1 on channel 2 (MEASURED, PHP 8.3.6), landing on the
     * channel that reads a `STDERR` mention as benign. The alphabet had been
     * drawn around the aliasing mechanism the round was thinking about rather
     * than around the ones the language provides. WHY THE CLAIM STILL EARNS ITS
     * PLACE: the channels were right, the alphabet was short, and it is the
     * alphabet that was widened — no channel was added or removed, and no site
     * in `src/` moved between them.
     *
     * AN ASSERTION OF ZERO IS NOT EVIDENCE, so the positive control is IN THIS
     * TEST and not in the shared provider: round 44 emptied a census in this
     * tree, blinded the scanner, and watched "nothing is stale" pass with
     * 18,228 assertions green. If the scanner below stops working, the
     * synthetic source reds here before the zero can be believed.
     *
     * THE CONTROL WAS STILL HALF-BLIND (E228). The two synthetic arms above
     * prove `scan()` sees its channel — but the `[]` belongs to `census()`,
     * which is `scan()` plus the `sources()` walk plus the aggregation loop,
     * and a scanner with its eyes open still reports nothing when the walk or
     * the accumulator is what broke. So the census's own pipeline gets a
     * known-positive here too: `census('prefixed')` is non-empty by
     * construction (the channel-5 roster this file maintains credits dozens
     * of prefixed sites), and the arm deliberately refuses to pin HOW many —
     * a numeral there would make this control move with every unrelated
     * emitter edit, which is how controls get loosened to `>= 0` in a hurry.
     */
    public function testNoStderrChannelOutsideTheScannedOnesHasAppeared(): void
    {
        self::assertSame(
            2,
            self::scan('other', '<?php fopen("php://stderr", "w"); error_log("x", 3, "/tmp/f");'),
            'the other-channel scanner no longer sees a channel it exists to find; the [] below is vacuous',
        );
        self::assertSame(
            0,
            self::scan('other', '<?php error_log("x"); fwrite(STDERR, "y");'),
            'the other-channel scanner reports channels 1 and 3 as unscanned ones',
        );
        self::assertNotSame(
            [],
            self::census('prefixed'),
            'census() itself has gone blind — every channel answers empty, so the [] below cannot tell '
                . '"no new channel" from "no reading at all" (round 44\'s shape, and E228\'s)',
        );

        self::assertSame(
            [],
            self::census('other'),
            'src/ or bin/ acquired a stderr channel no scanner in this file covers — a php:// stream handle, '
                . 'or error_log()\'s destination form. Give it a channel and a roster: an emitter nothing '
                . 'counts is exactly what this file exists to prevent.',
        );
    }

    /**
     * THE SWEEP E228 ASKED FOR, MADE MACHINE-CHECKABLE.
     *
     * WHAT E228 IS. A census assertion whose expected value is zero — `0`,
     * `[]`, `''` — passes when the instrument is working AND when the
     * instrument is dead, and round 44 proved the tree cannot tell those
     * apart from the outside. The step's prescription: sweep the census tests
     * for FIXTURES that expect zero, ask of each "what mutation survives?",
     * and where the honest answer is "all of them", pair the fixture with a
     * known-positive arm of the same instrument in the same test method.
     *
     * WHY A GUARD AND NOT A ONE-TIME SWEEP (R67's refusal, measured). A
     * findings file says the sweep ran until something re-runs it. This test
     * re-runs it on every suite execution: it walks every census/roster test
     * file in the tree, pairs each zero-shaped fixture with same-method
     * evidence, and reds on any unpaired site. The tree-wide claim — "the
     * sweep ran" — is then a property the suite maintains, not a promise a
     * log makes.
     *
     * THE PAIRING RULE, stated so a judged exception can disagree precisely.
     * A POLICED site is `assertSame`/`assertEquals`/`assertCount` whose
     * expected argument is a zero shape (`0`, `''`, `[]`) and whose SUBJECT is
     * an instrument of the file's own family — the LEADING `self::`/`static::`
     * call of the subject expression, or a bare `$var` the method assigned
     * from such a call. TREE accumulators (`$built`, `$offenders` — lists
     * assembled in a foreach over real files) are NOT policed here: their
     * known-positive is the separate fixture test that names the same
     * instrument, and policing them would demand a synthetic source in every
     * tree census, which is a different discipline than the one E228 found
     * wanting. A site is PAIRED when the same method holds any assertion
     * whose RANGE invokes that instrument with a NON-zero expected — a
     * known-positive in the E228 sense, whatever its shape — or a
     * `assertNotSame`/`assertNotEquals`/`assertNotCount` of a zero: a
     * must-not-be-empty claim already fails when the instrument dies, so it
     * is itself a presence arm and never itself policed, and it credits both
     * every instrument inside its range and its leading subject — or an
     * `expectException` arm (a throw the instrument fires is the strongest
     * presence proof there is; see
     * {@see testTheConstructionScanRedsOnAnAnonymousClassItCannotAttribute()},
     * whose zero-control is paired exactly this way).
     *
     * THE ACCEPTED ROSTER IS EMPTY AS SHIPPED, and the sweep measured why:
     * at this tip the family policed 31 zero-shaped fixtures and exactly one
     * was unpaired — `census()` answering blind in
     * {@see testNoStderrChannelOutsideTheScannedOnesHasAppeared()} — and it
     * was FIXED by adding the positive arm rather than licensed, which is the
     * disposition E228 asked for ("where the answer is 'all mutations
     * survive', add a positive component"). Four earlier candidates the
     * first-pass rule flagged were the RULE'S defects, not the tree's: two
     * were presence claims (`assertNotSame([], …)` fails when the instrument
     * dies — they became evidence rather than policed sites) and two credited
     * a nested fixture-BUILDER inside `self::scanSource(self::fixture(…))`
     * instead of the leading subject. A licence row therefore needs both a
     * violation to match and a judgement sentence for why the pair would
     * lie; the staleness arm below deletes the licence with the violation it
     * covered, so an accepted row cannot outlive its argument.
     *
     * THE FLOORS ARE THE ANTI-BLINDNESS HALF (dc's lower-bound semantics:
     * growth stays silent, shrinkage reds). If the family walk matches fewer
     * than {@see VACUITY_FAMILY_FLOOR} files or polices fewer than
     * {@see VACUITY_POLICED_FLOOR} sites, the sweep is not clean, it is
     * blind — a renamed pattern would otherwise report an empty violation
     * list as the greenest result on the board.
     */
    public function testEveryZeroShapedFixtureInTheCensusFamilyCarriesAKnownPositiveArm(): void
    {
        $files = self::vacuityFamilyFiles();
        self::assertGreaterThanOrEqual(
            self::VACUITY_FAMILY_FLOOR,
            count($files),
            'the census-family walk found ' . count($files) . ' test files; it polices '
                . self::VACUITY_FAMILY_FLOOR . ' as a floor and an empty family is exactly the blind-sweep '
                . 'shape this guard exists to refuse',
        );

        $policed = 0;
        $violations = [];
        $liveKeys = [];
        foreach ($files as $relative => $absolute) {
            $sweep = self::sweepZeroFixtures($relative, $absolute);
            $policed += $sweep['policed'];
            foreach ($sweep['violations'] as $key => $line) {
                $liveKeys[$key] = true;
                if (!isset(self::ACCEPTED_ZERO_FIXTURES[$key])) {
                    $violations[] = $line;
                }
            }
        }

        self::assertGreaterThanOrEqual(
            self::VACUITY_POLICED_FLOOR,
            $policed,
            'the sweep policed only ' . $policed . ' zero-shaped fixtures across ' . count($files)
                . ' files (floor ' . self::VACUITY_POLICED_FLOOR . ') — the detection went blind before '
                . 'the emptiness it reports could mean anything',
        );

        self::assertSame([], $violations, implode("\n", $violations));

        $stale = array_diff_key(self::ACCEPTED_ZERO_FIXTURES, $liveKeys);
        self::assertSame(
            [],
            $stale,
            'these ACCEPTED_ZERO_FIXTURES licences cover no live violation — the pairing was added or the '
                . 'fixture deleted, and a licence outliving its violation is how rosters fossilise: '
                . implode(', ', array_keys($stale)),
        );
    }

    /**
     * Floor for the family walk: census/roster test files seen at shipping.
     * MEASURED (E228 sweep, this commit): twelve —
     * BootstrapTranscriptSeamCallSite, EnvRosterDrift, ReadmeRosterDrift,
     * this one, DenialPrefixRoster, StdinConstantReader, SuiteSkipRoster,
     * ReadPath, ReflectionLineSliceReader, SwallowingCatch, TreeWideGuard,
     * TtyStreamArgument.
     */
    private const VACUITY_FAMILY_FLOOR = 12;

    /**
     * Floor for policed sites: MEASURED 31 at this tip under the shipped
     * rule (the sweep's own counts come from {@see sweepZeroFixtures()};
     * this is only the tripwire under which the sweep is suspected of
     * blindness rather than cleanliness). The census() positive arm this
     * commit adds is a PRESENCE claim, not a policed absence — the number
     * counts `assertSame(0, …)`/`assertCount(0, …)` sites.
     */
    private const VACUITY_POLICED_FLOOR = 31;

    /**
     * Judged exceptions to the pairing rule: site key
     * `relative path::method::instrument` => the sentence that licenses it.
     *
     * EMPTY AS SHIPPED, deliberately: every unpaired zero the sweep measured
     * was fixed with a positive arm rather than licensed, and an empty
     * accepted roster is the roster that proves the sweep actually looked.
     * Adding a row is allowed only with the violation it covers reproduced
     * first — the staleness arm deletes it otherwise.
     *
     * @var array<string, string>
     */
    private const ACCEPTED_ZERO_FIXTURES = [];

    /**
     * EVERY `other`-CHANNEL FIXTURE IS REAL PHP, not merely lexable text.
     *
     * `token_get_all()` will happily lex a source the compiler rejects, so a
     * fixture written to exercise a token shape can pin a shape that cannot
     * occur — which makes the row look like coverage and buy nothing.
     * `TOKEN_PARSE` runs the parser over the same string, so a fixture that is
     * not a program reds here rather than sitting in the provider forever.
     *
     * ONLY THE `other` CHANNEL, deliberately. The channel-1/2/5 fixtures
     * include deliberate FRAGMENTS — `<?php private static function
     * warnPermissionConfig(string $m): void {}` is a method body outside a
     * class — and they are fragments on purpose, so requiring them to parse
     * would delete the rows rather than strengthen them.
     */
    public function testEveryOtherChannelFixtureIsRealPhp(): void
    {
        $checked = 0;

        foreach (self::scannerCases() as $name => [$channel, $source, $_expected]) {
            if ($channel !== 'other') {
                continue;
            }

            $checked++;
            try {
                token_get_all($source, TOKEN_PARSE);
            } catch (\ParseError $e) {
                self::fail("the `other` fixture \"{$name}\" is not valid PHP: {$e->getMessage()}");
            }
        }

        // The loop above asserts nothing when it runs zero times, which is the
        // vacuous shape this file exists to distrust.
        self::assertGreaterThan(4, $checked, 'the other-channel fixtures vanished from the provider');
    }

    /**
     * The depth walk answers for every `error_log()` call site in `src/` today
     * — since W7-C that is the facade's single sink, and the array-token
     * opener shape is carried by the scannerCases() fixtures instead.
     *
     * WHY THE SECOND HALF IS THE LOAD-BEARING ONE. The first half is an
     * absence assertion — "nothing throws" — and round 44 proved what an
     * absence is worth without a known-positive beside it. The second half
     * derives, from the tree rather than from prose, that the shape E161 called
     * latent is in fact live: `error_log()` sites with an interpolated message
     * already run through this walk on every suite run. If that ever drops to
     * zero the assertion reds, and the honest response is to keep the
     * {@see scannerCases()} rows and rewrite this paragraph — not to delete a
     * guard because the tree stopped needing it this week (rule 6).
     *
     * DERIVED AND NEVER WRITTEN DOWN (rule 18): the count lives in the failure
     * message, so a sibling lane adding or removing a site cannot make a
     * sentence here false.
     */
    public function testEveryLiveErrorLogSiteSurvivesTheDepthWalk(): void
    {
        $sites = 0;
        $withArrayTokenOpener = 0;

        foreach (self::sources() as $relative => $absolute) {
            $significant = self::significantTokens(self::censusSource($absolute));

            foreach ($significant as $i => $token) {
                if (self::callableName($token) !== 'error_log' || ($significant[$i + 1] ?? null) !== '(') {
                    continue;
                }

                $sites++;

                try {
                    self::argumentCount($significant, $i + 1);
                } catch (\RuntimeException $e) {
                    self::fail("argumentCount() cannot answer for the error_log() call in {$relative}: "
                        . $e->getMessage());
                }

                if (self::carriesArrayTokenOpener($significant, $i + 1)) {
                    $withArrayTokenOpener++;
                }
            }
        }

        self::assertGreaterThan(0, $sites, 'the walk found no error_log() call at all; the scan is dead');
        // W7-C made the opener-carrying shape GENUINELY latent in the live
        // tree, exactly the case this test's own prescription named: every
        // call site now folds behind the facade, so PHP's error log() is
        // written once, from Log::sink(), with a bare variable. Interpolated
        // and array-opener arguments are now composed one level up, at the
        // named-channel call sites, which this walk no longer governs — and a
        // raw call reintroduced with such an argument would red the channel-3
        // roster first. The shape is still exercised, by the scannerCases()
        // fixtures below rather than by derivation: the fixtures stay, the
        // live floor moves to the side that can actually be true.
        self::assertSame(
            0,
            $withArrayTokenOpener,
            "an error_log() site with an array-token opener reappeared in the live tree ({$sites} sites "
                . 'scanned) — if it is a raw call, the roster should have reddened first; if the facade '
                . 'grew a second sink, fix the facade and this walk re-derives either way.',
        );
    }

    /**
     * A bracket opener the walk does not recognise is a FAILURE, not a number.
     *
     * THE KNOWN-POSITIVE FOR {@see argumentCount()}\'s throw, and the reason it
     * is here rather than trusted: the throw exists for a token shape that does
     * not exist yet, so nothing else in this suite can ever reach it. Simulated
     * by handing the walk a token stream whose `(` is balanced by a `]` — which
     * is exactly the stream an unrecognised array-token opener produces.
     */
    public function testTheDepthWalkRedsOnAnOpenerItDoesNotRecognise(): void
    {
        // `error_log(` … `]` — a hand-built stream, because every real source
        // that produces one is a shape the openers list now balances.
        $stream = [[T_STRING, 'error_log', 1], '(', [T_LNUMBER, '1', 1], ']'];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ARRAY_TOKEN_OPENERS');

        self::argumentCount($stream, 1);
    }

    /**
     * AND THE OTHER END OF THAT WALK TOO: AN ARGUMENT LIST THAT NEVER CLOSES.
     *
     * The twin of the two throws above, and unpinned for the same reason.
     * MEASURED, PHP 8.3.6: replacing this throw with `return 0` left the file
     * GREEN — 92 tests, 4893 assertions, filtered to this file. A quiet zero
     * here is the worst possible answer, because the only caller asks `>= 3`
     * of it and a zero silently empties a census that asserts an absence.
     *
     * Hand-built, like its twin, because every real source that reaches the
     * end of the stream mid-call is one PHP would refuse to parse — but
     * `token_get_all()` does not parse, this walk runs on its output, and a
     * caller slicing a token array by index can hand it a truncated one.
     */
    public function testTheArgumentWalkRedsOnACallThatNeverCloses(): void
    {
        // The control first: the same stream, CLOSED, answers rather than throws.
        self::assertSame(1, self::argumentCount(
            [[T_STRING, 'error_log', 1], '(', [T_LNUMBER, '1', 1], ')'],
            1,
        ), 'a closed one-argument call no longer counts as one argument');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('never closes');

        self::argumentCount([[T_STRING, 'error_log', 1], '(', [T_LNUMBER, '1', 1]], 1);
    }

    /**
     * AN IMPORT THE ALIAS SCAN CANNOT FINISH READING IS A FAILURE, NOT A ZERO.
     *
     * The twin of {@see testTheDepthWalkRedsOnAnOpenerItDoesNotRecognise()},
     * and here for the same reason: the throw exists for a source shape no
     * well-formed file produces, so nothing else in this suite can reach it,
     * and an unreachable throw that has never been fired is an assumption
     * rather than a guard. REACHABLE IN ONE PLACE THAT MATTERS THOUGH —
     * {@see scan()} is also run over the hand-written fixtures in
     * {@see scannerCases()}, and a fixture whose `use function` line lost its
     * semicolon would otherwise scan as a quiet 0 and pin nothing.
     */
    public function testTheAliasScanRedsOnAnImportThatNeverTerminates(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('never reaches its `;`');

        // NOT a watched name, deliberately, and the first draft of this test
        // used one and stayed green: an import that matches returns `true` from
        // the first matching token and never walks to the `;` at all. The throw
        // is only reachable for an import the walk has to read to the END —
        // which is exactly the case where a quiet `false` would be a hole.
        self::scan('other', '<?php use function someOtherThing as w');
    }

    /**
     * The naive `substr_count('error_log(')` count reconciles, per file and
     * exactly, with the token scan plus the mentions in comments and doc-blocks.
     *
     * THE INSTRUMENT IS NAMED AS THE ONE THE CODE USES. WHAT THIS SAID: "the
     * naive `grep -c 'error_log('` count". WHAT IS TRUE NOW: the body has
     * always run `substr_count()`, and the two are different measurements —
     * `grep -c` counts LINES that match, `substr_count()` counts OCCURRENCES.
     * They agreed when this was written only because no line in `src/` happens
     * to carry two (MEASURED at `62f4e5d1`: 58 by both, over thirteen files).
     * WHY THE COMPARISON STILL EARNS ITS PLACE: the point was never the tool,
     * it is that the WEAK instrument — whichever one a reader reaches for
     * first — is reconciled against the token scan rather than trusted or
     * dismissed. Naming the tool the code actually runs is what lets the next
     * reader reproduce the number.
     *
     * WHY THIS TEST AND NOT A SENTENCE. Two counts of the same thing were in
     * circulation — the token census\'s and a `grep | uniq -c`\'s — differing by
     * twenty across thirteen files, with two files appearing in one and not the
     * other and `src/Cli/Bootstrap.php` at 10 against 1. A census disagreeing
     * with a grep by that much has an alphabet problem until proven otherwise,
     * and the proof is an IDENTITY rather than a pair of numbers: every naive
     * occurrence is either a call the scan counts or a mention inside a
     * `T_COMMENT`/`T_DOC_COMMENT`, with nothing left over. The token census is
     * the correct one; the grep was counting this application\'s own prose about
     * `error_log()`, which it writes more often than it calls it.
     *
     * THE RESIDUE IS THE POINT, IN BOTH DIRECTIONS. An occurrence that is
     * neither a call nor a comment — one inside a string literal, say, which is
     * how a `sprintf()` template or a heredoc could smuggle one past both
     * counts — reds this, and neither of the two existing rosters would notice
     * it. So does the opposite: a real call the naive count cannot SEE, which
     * `error_log ("x")` with a space before the paren already is on PHP 8.3.6
     * (MEASURED: `substr_count` 0, token scan 1). That direction used to be
     * unreachable, because the loop skipped any file whose naive count was
     * zero — 275 of the 289 files `sources()` walks, at the time that guard was
     * removed. Asserting an identity only over the files the weaker instrument
     * already agrees about is not a reconciliation.
     * {@see testTheTwoInstrumentsDisagreeOnAShapeOnlyOneCanSee()} pins the case
     * with both instruments side by side.
     *
     * NO CARDINALITY IS STATED ABOVE (rule 18). The figures are derived below
     * and appear only in failure messages, because a count written into prose
     * here is invalidated by the next lane that adds a call site.
     */
    public function testTheNaiveGrepCountReconcilesWithTheTokenScan(): void
    {
        $naiveTotal = 0;
        $callTotal = 0;
        $commentTotal = 0;
        $examined = 0;

        foreach (self::sources() as $relative => $absolute) {
            $source = self::censusSource($absolute);
            $naive = substr_count($source, 'error_log(');

            // NO `if ($naive === 0) { continue; }` HERE, deliberately. It read
            // as a cheap skip and was a hole: it dropped every file the weak
            // instrument cannot see, which is precisely the file this
            // reconciliation exists to find. For a genuinely empty file the
            // identity below is `0 === 0` and costs nothing. The `$examined`
            // counter at the bottom of this body is what keeps the skip from
            // coming back unnoticed — nothing else in this file reds when it
            // does.
            $inComments = 0;
            foreach (token_get_all($source) as $token) {
                if (\is_array($token) && \in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $inComments += substr_count($token[1], 'error_log(');
                }
            }

            $calls = self::scan('error_log', $source);

            $accounted = $calls + $inComments;
            $direction = $naive > $accounted
                ? 'occurrence(s) the token scan cannot account for, most likely inside a string literal — '
                    . 'neither the channel-3 roster nor a naive count would report that'
                : 'call(s) or mention(s) the naive count cannot SEE, which is what `error_log (` with a '
                    . 'space before the paren looks like — the roster is right and the naive figure is blind';

            self::assertSame(
                $naive,
                $accounted,
                "{$relative}: substr_count() finds {$naive} occurrences of `error_log(`, but the token scan "
                    . "counts {$calls} calls and {$inComments} mentions inside comments — a gap of "
                    . (string) abs($naive - $accounted) . ' ' . $direction
                    . '. Find it before trusting either count.',
            );

            $naiveTotal += $naive;
            $callTotal += $calls;
            $commentTotal += $inComments;
            // LAST STATEMENT IN THE BODY, so that any early exit added above
            // fails to reach it. This is what pins the removal of the
            // `if ($naive === 0) { continue; }` skip: re-adding that line
            // leaves every assertion above green (there is no file in `src/`
            // today where the two instruments disagree, which is the whole
            // reason the skip looked free), and only this count notices that
            // the reconciliation quietly stopped covering most of the tree.
            // MEASURED: with the skip re-added and this counter absent, the
            // whole of this file stayed green.
            ++$examined;
        }

        self::assertSame(
            \count(self::sources()),
            $examined,
            'the reconciliation did not reach the end of its loop body for every file `sources()` walks. '
                . 'A file skipped here is a file whose identity is not asserted, and the ones worth '
                . 'skipping — those the naive instrument reports zero for — are exactly the ones where a '
                . 'call it cannot see would hide. No cardinality is written here on purpose (rule 18): '
                . 'both sides are derived from the same walk.',
        );

        self::assertSame($naiveTotal, $callTotal + $commentTotal, 'the per-file identity holds but the totals do not');

        // KNOWN-POSITIVE, in the same test, on the same instrument. A tree
        // whose files all happened to have zero occurrences would pass every
        // assertion above without the scanner working at all.
        self::assertGreaterThan(0, $callTotal, 'the token scan sees no error_log() call anywhere in src/');
        self::assertGreaterThan(
            0,
            $commentTotal,
            'no comment in src/ mentions `error_log(` any more, so the reconciliation above is trivially '
                . 'true and proves nothing about the grep/scan gap it exists to explain',
        );
    }

    /**
     * THE TWO INSTRUMENTS, SIDE BY SIDE, ON A SHAPE ONLY ONE OF THEM CAN SEE.
     *
     * The reconciliation above asserts the two agree across `sources()`. That
     * is worth nothing unless they are capable of disagreeing, and the shape
     * that makes them disagree is not exotic: PHP allows whitespace between a
     * function name and its `(`, so `error_log ("x")` is a call the token scan
     * counts and a literal `error_log(` search cannot match. There is no such
     * site in `src/` today — which is why it needs a fixture rather than a
     * sentence, and why the loop above had to stop skipping the files where
     * the naive count is zero.
     *
     * PHP 8.3.6, the only version on this box; CI also runs 8.4 and this is not
     * asserted there.
     */
    public function testTheTwoInstrumentsDisagreeOnAShapeOnlyOneCanSee(): void
    {
        // The control: both instruments see the ordinary spelling, so a
        // disagreement below is about the SHAPE and not about a dead scanner.
        $plain = '<?php error_log("x");';
        self::assertSame(1, substr_count($plain, 'error_log('), 'the naive instrument is dead');
        self::assertSame(1, self::scan('error_log', $plain), 'the token scan is dead');

        $spaced = '<?php error_log ("x", 3, "/tmp/f");';
        self::assertSame(
            0,
            substr_count($spaced, 'error_log('),
            'a literal `error_log(` search now matches across the space, which would make this fixture '
                . 'prove nothing — pick a shape the naive instrument still cannot see',
        );
        self::assertSame(
            1,
            self::scan('error_log', $spaced),
            'the token scan no longer sees a call with whitespace before its paren, so the channel-3 '
                . 'roster is under-counting by however many of those src/ has acquired',
        );
    }

    /**
     * The prose census this file supersedes must keep agreeing with the scan.
     *
     * READ-ONLY, and pinned rather than rewritten: the sentence lives in
     * `tests/Integration/BinCandyCodeAutoloadGuardTest.php`, which is not this
     * lane's file. It is right today. The reason to anchor it anyway is that it
     * is the sentence a reader finds FIRST when they ask how many stderr writes
     * this application has, and it answers a narrower question than they asked
     * — so the day channel 1 moves, the reader's first answer must move with it.
     *
     * WHAT THIS METHOD USED TO BE CALLED, and why the name is now
     * cardinality-free (E245). It was
     * `testTheInheritedElevenSiteCensusStillAgreesWithTheScan()`. That number
     * was correct when the name was written and stopped being correct when
     * E219 added a `fwrite(\STDERR, …)` site to `src/Cli/NonInteractive.php`:
     * the rosters and the anchored prose were all bumped, because each of them
     * has a generator, and the METHOD NAME was the one statement of the count
     * with nothing to contradict it.
     * WHY THE POINT STILL EARNS ITS PLACE rather than just a quiet rename: a
     * cardinality baked into an identifier rots exactly like one baked into
     * prose, and unlike prose it cannot be anchored — there is no way to point
     * {@see selfCountAnchors()} at a method name and have the mismatch red.
     * The only available defence is not to put one there. The number this
     * method validates is derived, below, from `census('direct')`.
     */
    public function testTheInheritedCensusStillAgreesWithTheScan(): void
    {
        $path = \dirname(__DIR__, 2) . '/tests/Integration/BinCandyCodeAutoloadGuardTest.php';
        self::assertFileExists($path, 'the file carrying the prose census has moved');

        $flat = self::flattened(self::censusSource($path));

        $matched = preg_match_all(
            '/call sites across `src\/` and `bin\/` is ([A-Z]+(?:-[A-Z]+)?)/',
            $flat,
            $all,
            PREG_SET_ORDER,
        );
        self::assertSame(
            1,
            $matched,
            "the prose census sentence matches {$matched} times, not once; re-point this anchor rather than "
                . 'dropping it — an unanchored prose count is how three rounds of staleness happened',
        );

        $scanned = array_sum(self::census('direct'));
        $word = strtolower($all[0][1]);
        self::assertArrayHasKey(
            $word,
            self::NUMBER_WORDS,
            "the prose census says \"{$all[0][1]}\", which this guard cannot read",
        );

        // THE SCAN AND NOT THE ROSTER, which is what this compared against
        // when it was written while its name and its failure message both said
        // "the scan". Transitively the same thing —
        // testTheDirectFwriteStderrRosterIsUnchanged() pins roster to scan — but
        // a reader debugging this failure would have gone looking in the wrong
        // one of the two.
        self::assertSame(
            $scanned,
            self::NUMBER_WORDS[$word],
            'BinCandyCodeAutoloadGuardTest still says the raw fwrite(STDERR, …) census is "' . $word
                . '" while the token scan counts ' . $scanned,
        );
    }

    /**
     * EVERY SCANNER, RUN AGAINST A SOURCE WHOSE ANSWER IS KNOWN, IN THE SAME
     * SUITE THAT TRUSTS IT ON SOURCES WHOSE ANSWER IS NOT.
     *
     * WHAT THIS PARAGRAPH FIRST CLAIMED, and it was wrong in the direction that
     * matters: "the four assertions above are `assertSame(<map>, <scan>)`, which
     * looks like evidence and is not — a blinded scanner returns `[]` for every
     * channel and the only thing that notices is a fixture." MEASURED, by
     * blinding {@see scan()} (drop every token before classification) and
     * running `--filter
     * StderrEmitterCensusTest::testTheDirectFwriteStderrRosterIsUnchanged`
     * ALONE: `Tests: 1, Assertions: 1, Failures: 1`. The roster assertions are
     * PRESENCE assertions — they compare against a non-empty map — so a dead
     * instrument reds them on its own. That is a real difference from an
     * `assertSame([], …)` census, which is the shape round 44's dead-instrument
     * failure actually had, and this file does not have it.
     *
     * WHY THE FIXTURES STILL EARN THEIR PLACE, narrowed to what they buy. FIRST,
     * they pin the CLASSIFICATION independently of the tree: `direct` and
     * `indirect` are defined as complements over the `STDERR` constant, and
     * `\STDERR` inside a comment, inside a doc-block and inside a string must
     * all count as none of the above. A roster that reds tells you a number
     * moved; only these rows tell you whether the SCAN moved or the tree did,
     * and that is the question someone about to bump a roster is asking.
     * SECOND, they are the only guard on a channel whose expected roster is
     * empty — there is none today, and the moment one is added (a `php://stderr`
     * handle, say, expected absent) the `[]` shape and its vacuity arrive with
     * it.
     *
     * WHAT EACH ROW EXPECTING 0 ACTUALLY KILLS (E228). Round 48 shipped a
     * fixture asserting 0 whose failure message named a mutation the fixture
     * survived, so the rows here were swept the same way: mutate the
     * instrument, re-run the whole provider, and record which rows change
     * answer. MEASURED, PHP 8.3.6. The result, in three groups:
     *
     *  - CLAUSE ROWS, which kill the removal of the clause they describe and
     *    are what they claim to be. `the declaration is not a call` and
     *    `an unscoped same-named function is not one of ours` kill the scope
     *    operator; the two first-class-callable rows kill the ellipsis guard;
     *    `some other class's warn() is not the seam` kills the receiver check
     *    and `the seam class reached with an instance operator is not the seam`
     *    kills the operator check beside it; `the seam record() is not the warn
     *    funnel` kills the method-name check; three rows kill the
     *    `T_CONST`/`T_FUNCTION` disambiguation in the import walk; `a const
     *    import of something else is not a channel` kills a widened
     *    {@see ALIASABLE_STDERR_NAMES}; and the destination-form rows kill both
     *    a relaxed threshold and the loss of a {@see ARRAY_TOKEN_OPENERS}
     *    entry, the latter by making the walk THROW rather than answer.
     *  - GREP ROWS. Every row whose subject is a comment, a doc-block or a
     *    string literal — and there are seven — answers 0 under every
     *    structural mutation of the scanners, because a comment is a single
     *    token and the names never appear as a T_STRING inside one. What they
     *    kill is the channel reimplemented as a `substr_count()`, which is the
     *    exact temptation {@see scan()}'s own doc-block spends a paragraph
     *    talking a reader out of. They are load-bearing; they are just not
     *    load-bearing for the reason a reader would assume.
     *  - THE BARE CONTROLS, `<?php echo 1;` on a channel that must find nothing
     *    in it. These kill only a scanner that counts something in a source
     *    with nothing in it (measured: one that increments per significant
     *    token answers 4 — that fixture's significant-token count is a
     *    property of the fixture and does not move). They cannot kill a dead
     *    scanner and are not asked to, because most of this provider expects a
     *    non-zero count and a dead {@see scan()} therefore reds it on its own.
     *
     * AND THE SENTENCE THAT USED TO CARRY THAT LAST CLAIM WAS ALREADY WRONG
     * WHEN IT WAS COMMITTED — inside the very commit that swept this provider
     * for fixtures crediting themselves with mutations they survive. WHAT IT
     * SAID: "THE FOUR BARE CONTROLS at the bottom, `<?php echo 1;` on each
     * channel … That was measured too, by blinding {@see scan()}: thirty-two
     * rows go red."
     * WHAT WAS TRUE WHEN THAT SENTENCE WAS COMMITTED, MEASURED at round 49 by
     * inserting `return 0;` at the top of {@see scan()} and running this class
     * (PHP 8.3.6, commit `11081a38`): thirty-five rows went red, not
     * thirty-two. Thirty-two was the count BEFORE the same commit added three
     * non-zero rows to this provider, and nothing re-derived it afterwards. The
     * other two numerals were wrong in the same way — the provider carried five
     * `<?php echo 1;` rows and not four, on five of its seven channel spellings
     * and not on each, with none on `indirect` and none on `shape`. All three
     * are written in the past tense on purpose: they are quoted measurements of
     * one commit, and the sibling census's criterion is that a sentence saying
     * what a count WAS is exempt from anchoring while a sentence saying what it
     * IS is not. The present-tense form of the claim is the generator named
     * below, which is where a reader should look for today's answer.
     * WHY THE CLAIM STILL EARNS ITS PLACE: it is the entire reason the bare
     * controls are allowed to have no positive component of their own, so it
     * has to be true, and a numeral in a doc-block is the one form of it that
     * nothing keeps honest (rule 18). It is now carried by a generator
     * instead: {@see testEveryChannelInThisProviderHasARowADeadScanWouldRed()}
     * asserts the property the number was standing in for, per channel, which
     * is strictly stronger than any single total and cannot go stale when a row
     * is added.
     *
     * THE ONE HOLE THE SWEEP FOUND was the comment strip in
     * {@see \SugarCraft\Code\Tests\Support\DropsInsignificantTokensTrait::significantTokens()} —
     * no row killed its removal, on any channel. The rows added for it are
     * marked in place. There are FOUR of them and all four red when the strip
     * goes, which is one more than the sentence here used to claim: the fourth
     * is `and that write is still not indirect`, and it is the interesting one,
     * because it fails in the OPPOSITE direction. It expects 0 at head and answers 1 with the comment strip
     * gone — an unstripped comment displaces `STDERR` out of the first
     * argument position, so channel 2 starts counting a direct write as a
     * captured handle. MEASURED, PHP 8.3.6, round 49.
     *
     * @return iterable<string, array{0: string, 1: string, 2: int}>
     */
    public static function scannerCases(): iterable
    {
        yield 'a direct write' => ['direct', '<?php fwrite(STDERR, "x");', 1];
        yield 'a namespaced direct write' => ['direct', '<?php \\fwrite(\\STDERR, "x");', 1];

        // THE COMMENT STRIP, PINNED (E228).
        // {@see \SugarCraft\Code\Tests\Support\DropsInsignificantTokensTrait::significantTokens()} drops
        // T_WHITESPACE, T_COMMENT and T_DOC_COMMENT, and until this row nothing
        // in this provider noticed if it stopped dropping the last two: the
        // three rows that MENTION a comment all answer 0 whether the strip runs
        // or not, because `token_get_all()` returns a whole comment as ONE
        // token and the names these channels key on never appear as a T_STRING
        // inside one. What the strip actually buys is ADJACENCY — every channel
        // here reads `$significant[$i - 1]` and `$significant[$i + 1]` — and a
        // comment is legal in exactly those two positions. MEASURED, PHP 8.3.6:
        // this row is 1 at head, 0 with T_COMMENT/T_DOC_COMMENT out of the
        // strip, and 0 with T_WHITESPACE out of it, so it fails in both
        // directions against either half.
        yield 'a direct write with a comment before the handle' => [
            'direct',
            '<?php fwrite(/* c */ STDERR, "x");',
            1,
        ];
        yield 'and that write is still not indirect' => [
            'indirect',
            '<?php fwrite(/* c */ STDERR, "x");',
            0,
        ];
        yield 'a direct write is not indirect' => ['indirect', '<?php fwrite(STDERR, "x");', 0];

        // PHP'S OWN ALIASES OF fwrite(), which need no import and so cannot be
        // caught by the aliased-import channel. Each of these was a direct fd-2
        // write scoring 0 on channel 1 and 1 on channel 2 until
        // {@see STREAM_WRITE_FUNCTIONS} widened the alphabet — landing, that
        // is, on the channel whose reasoning is "STDERR is mentioned but not
        // written through, so it is benign".
        yield 'fputs is fwrite' => ['direct', '<?php fputs(STDERR, "x");', 1];
        yield 'fputs is not indirect' => ['indirect', '<?php fputs(STDERR, "x");', 0];
        yield 'fprintf takes the stream first' => ['direct', '<?php fprintf(STDERR, "%s", "x");', 1];
        yield 'fprintf is not indirect' => ['indirect', '<?php fprintf(STDERR, "%s", "x");', 0];
        yield 'vfprintf takes the stream first' => ['direct', '<?php vfprintf(STDERR, "%s", $a);', 1];
        yield 'a namespaced fputs' => ['direct', '<?php \\fputs(\\STDERR, "x");', 1];

        // AND STDERR NOT IN FIRST POSITION IS STILL INDIRECT, which is what
        // stops the widened alphabet from swallowing channel 2 whole: it is the
        // POSITION that makes a write, not the function name.
        yield 'STDERR passed to fputs second is indirect' => ['indirect', '<?php fputs($h, STDERR);', 1];

        // AN IMPORT RENAMING ONE OF THE ALIASES IS STILL THE OTHER CHANNEL'S
        // JOB, and it now has the names for it.
        yield 'an import renaming fputs' => ['other', '<?php use function fputs as p;', 1];
        yield 'an import renaming fprintf' => ['other', '<?php use function Ns\\fprintf as p;', 1];
        yield 'a captured handle' => ['indirect', '<?php $this->err = $err ?? \\STDERR;', 1];
        yield 'a defaulted parameter' => ['indirect', '<?php function f($h = STDERR) {}', 1];
        yield 'STDERR in a comment' => ['indirect', "<?php // fwrite(STDERR, 'x');\n\$x = 1;", 0];
        yield 'STDERR in a doc-block' => ['indirect', "<?php /** writes to STDERR */\n\$x = 1;", 0];
        yield 'the word inside a string' => ['indirect', '<?php $x = "STDERR";', 0];
        yield 'an error_log call' => ['error_log', '<?php error_log("x");', 1];
        yield 'a namespaced error_log call' => ['error_log', '<?php \\error_log("x");', 1];
        yield 'error_log named in prose' => ['error_log', "<?php // error_log() is stderr\n\$x = 1;", 0];
        yield 'a prefixed literal' => ['shape', "<?php \$x = 'candy-code: nope';", 1];
        yield 'a prefixed interpolation' => ['shape', '<?php $x = "candy-code: {$y} nope";', 1];
        yield 'the prefix only in a comment' => ['shape', "<?php // candy-code: nope\n\$x = 1;", 0];
        yield 'a warn call' => ['prefixed', '<?php self::warnPermissionConfigOnce("x");', 1];
        // The same adjacency, on the channel that reads the token BEFORE the
        // name rather than the token before the handle. 0 with the comment
        // strip removed.
        yield 'a warn call with a comment before the name' => [
            'prefixed',
            '<?php self::/* c */warnPermissionConfigOnce("x");',
            1,
        ];
        yield 'all three entry points' => [
            'prefixed',
            '<?php self::warnPermissionConfig("a"); self::warnPermissionConfigOnce("b"); '
                . 'self::warnPermissionConfigInTranscript("c");',
            3,
        ];
        yield 'one entry point out of three' => [
            'prefixed:warnPermissionConfigOnce',
            '<?php self::warnPermissionConfig("a"); self::warnPermissionConfigOnce("b"); '
                . 'self::warnPermissionConfigInTranscript("c");',
            1,
        ];
        yield 'the declaration is not a call' => [
            'prefixed',
            '<?php private static function warnPermissionConfig(string $m): void {}',
            0,
        ];
        yield 'a {@see} reference is not a call' => [
            'prefixed',
            "<?php /** {@see warnPermissionConfigOnce()} */\n\$x = 1;",
            0,
        ];
        yield 'a first-class callable is not a call' => [
            'prefixed',
            '<?php $f = self::warnPermissionConfigOnce(...);',
            0,
        ];
        yield 'an unscoped same-named function is not one of ours' => [
            'prefixed',
            '<?php warnPermissionConfigOnce("x");',
            0,
        ];
        yield 'a runtime-notice seam call' => ['runtime_notice', '<?php RuntimeNoticeSink::warn("x");', 1];
        yield 'a qualified runtime-notice seam call' => [
            'runtime_notice',
            '<?php Diagnostics\\RuntimeNoticeSink::warn("x");',
            1,
        ];
        yield 'a fully-qualified runtime-notice seam call' => [
            'runtime_notice',
            '<?php \\SugarCraft\\Code\\Diagnostics\\RuntimeNoticeSink::warn("x");',
            1,
        ];
        // And on channel 6, which reads TWO tokens back — the operator and then
        // the class — so a comment in either position blinds it without the
        // strip. 0 with the comment strip removed.
        yield 'a seam call with a comment before the name' => [
            'runtime_notice',
            '<?php RuntimeNoticeSink::/* c */warn("x");',
            1,
        ];
        yield 'some other class\'s warn() is not the seam' => ['runtime_notice', '<?php Logger::warn("x");', 0];
        yield 'an instance warn() is not the seam' => ['runtime_notice', '<?php $this->warn("x");', 0];
        // THE ROW THAT ACTUALLY PINS THE `::` REQUIREMENT, and the row above
        // does not. `$this->warn(` is rejected one clause later by the class
        // token check — `$this` is `T_VARIABLE` — so it scans as 0 with the
        // operator clause blinded too, and passes either way. MEASURED, PHP
        // 8.3.6: this row is 0 at head and 1 with
        // {@see StderrEmitterCensusTest::isRuntimeNoticeSinkCall()}'s
        // `T_DOUBLE_COLON` test replaced by `false`. Token-level, not valid
        // PHP semantics, which is all `token_get_all()` needs.
        yield 'the seam class reached with an instance operator is not the seam' => [
            'runtime_notice',
            '<?php RuntimeNoticeSink->warn("x");',
            0,
        ];
        yield 'the seam named in a doc-block is not a call' => [
            'runtime_notice',
            "<?php /** {@see RuntimeNoticeSink::warn()} */\n\$x = 1;",
            0,
        ];
        yield 'a seam first-class callable is not a call' => [
            'runtime_notice',
            '<?php $f = RuntimeNoticeSink::warn(...);',
            0,
        ];
        yield 'the seam record() is not the warn funnel' => [
            'runtime_notice',
            '<?php RuntimeNoticeSink::record("x");',
            0,
        ];
        yield 'nor on the runtime-notice channel' => ['runtime_notice', '<?php echo 1;', 0];
        yield 'a php:// stderr stream' => ['other', '<?php fopen("php://stderr", "w");', 1];
        yield 'a php:// output stream' => ['other', '<?php file_put_contents("php://output", $x);', 1];
        yield 'error_log with a destination' => ['other', '<?php error_log("x", 3, "/tmp/f");', 1];
        yield 'plain error_log is not an other channel' => ['other', '<?php error_log("x");', 0];
        // E195. Both of these RUN and both really write fd 2 (MEASURED, PHP
        // 8.3.6), which is what makes them a channel rather than a lexer
        // curiosity.
        yield 'a const import renaming STDERR' => ['other', '<?php use const STDERR as E; fwrite(E, "x");', 1];
        yield 'a function import renaming fwrite' => [
            'other',
            '<?php use function fwrite as w; w(STDERR, "x");',
            1,
        ];
        yield 'a function import renaming error_log' => [
            'other',
            '<?php use function error_log as elog; elog("x");',
            1,
        ];
        yield 'a const import of something else is not a channel' => [
            'other',
            '<?php use const PHP_EOL as NL; echo NL;',
            0,
        ];
        yield 'a plain class import is not a const or function import' => [
            'other',
            '<?php use A\\B\\STDERR; echo 1;',
            0,
        ];
        yield 'a closure use clause is not an import' => [
            'other',
            '<?php $f = function () use ($fwrite) { return $fwrite; };',
            0,
        ];
        yield 'a trait use inside a class body is not an import' => [
            'other',
            '<?php trait STDERR {} class A { use STDERR; }',
            0,
        ];
        yield 'error_log with a type but no destination' => ['other', '<?php error_log("x", 0);', 0];

        // E161's three shapes, as the `other` channel sees them. Each is a
        // REAL destination-form call that {@see argumentCount()} counted as one
        // argument before the array-token openers were recognised, so each row
        // read 0 — an absence census silently missing a channel that is there.
        // All three are valid PHP 8.3.6 and not merely lexable; the assertion
        // in {@see testEveryOtherChannelFixtureIsRealPhp()} is what says so.
        yield 'a destination form whose message interpolates' => [
            'other',
            '<?php error_log("x{$y}", 3, "/tmp/f");',
            1,
        ];
        yield 'a destination form using the dollar-brace interpolation' => [
            'other',
            '<?php error_log("x${y}", 3, "/tmp/f");',
            1,
        ];
        yield 'a destination form carrying an attribute' => [
            'other',
            '<?php error_log((string) new #[\\AllowDynamicProperties] class {}, 3, "/tmp/f");',
            1,
        ];
        yield 'an interpolating call with no destination is still not one' => [
            'other',
            '<?php error_log("x{$y}");',
            0,
        ];
        yield 'match arms do not disturb the depth walk' => [
            'other',
            '<?php error_log(match ($n) { 1 => "a", default => "b" }, 3, "/tmp/f");',
            1,
        ];
        // NULLSAFE DISPATCH, on the channel whose scanner reads an operator.
        // Not reachable through the real family (all `private static`), which
        // is exactly why the alphabet needed a fixture rather than an argument.
        yield 'a nullsafe-dispatched prefixed warning is still a call site' => [
            'prefixed',
            '<?php $b?->warnPermissionConfig("x");',
            1,
        ];
        yield 'a nullsafe first-class callable is still not a call' => [
            'prefixed',
            '<?php $b?->warnPermissionConfig(...);',
            0,
        ];
        yield 'a source with nothing at all' => ['direct', '<?php echo 1;', 0];
        yield 'and nothing on the other channels' => ['error_log', '<?php echo 1;', 0];
        yield 'nor on channel five' => ['prefixed', '<?php echo 1;', 0];
        yield 'nor on the unscanned-channel scan' => ['other', '<?php echo 1;', 0];
    }

    /** @dataProvider scannerCases */
    public function testEachScannerAnswersCorrectlyOnASourceWhoseAnswerIsKnown(
        string $channel,
        string $source,
        int $expected,
    ): void {
        self::assertSame($expected, self::scan($channel, $source));
    }

    /**
     * A channel name this file cannot answer for is a FAILURE, not a zero.
     *
     * `scan('prefixed:noSuchThing', …)` used to be indistinguishable from a
     * genuine zero, which is a hole shaped exactly like the next typo: a
     * decomposition test asking for an entry point that had been renamed would
     * have reported 0 sites and passed.
     */
    public function testTheScannerRedsOnAnEntryPointItCannotAnswerFor(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('noSuchEntryPoint');

        self::scan('prefixed:noSuchEntryPoint', '<?php echo 1;');
    }

    /**
     * Every channel spelling {@see scannerCases()} uses carries at least one
     * row a DEAD {@see scan()} would red.
     *
     * THIS IS THE GENERATOR FOR A SENTENCE THAT USED TO BE A NUMERAL. The
     * provider's doc-block licenses its bare `<?php echo 1;` controls to have
     * no positive component of their own, and the licence rests entirely on
     * "a dead scan() reds this provider anyway". That was written down as a
     * count of rows, the count was wrong the day it was committed, and a count
     * is the wrong shape for the claim regardless: what has to be true is not
     * that some total of rows reds, it is that NO CHANNEL is left where every
     * row expects 0 — because on such a channel a dead scanner is green, and
     * that is exactly the failure E228 is about.
     *
     * PER CHANNEL AND NOT IN TOTAL, which is the strengthening. A provider
     * could hold a hundred non-zero rows on `direct` and still have every
     * `shape` row expecting 0; the total would look reassuring and the `shape`
     * scanner would be untested against death. The per-channel form cannot be
     * satisfied that way, and it does not move when a row is added.
     *
     * `prefixed:<entryPoint>` IS FOLDED ONTO `prefixed` deliberately. It is not
     * a separate channel, it is a filtered view of that one — see
     * {@see scan()}, which parses the suffix and then runs the `prefixed`
     * branch — so requiring each suffix spelling to carry its own non-zero row
     * would red on a legitimate negative row for one entry point. The
     * suffixed form has its own dedicated guard for the failure that matters
     * to it, {@see testTheScannerRedsOnAnEntryPointItCannotAnswerFor()}.
     *
     * ITS OWN KNOWN-POSITIVE CONTROL, and it needs one for the reason rule 15
     * exists: the per-channel assertion is `assertArrayHasKey`, and a bucketer
     * that put every row in the non-zero bucket would satisfy it on every
     * channel while reading nothing. So this first asserts that both buckets
     * are populated AND that two rows whose expected values are known landed
     * on the correct side of the split.
     */
    public function testEveryChannelInThisProviderHasARowADeadScanWouldRed(): void
    {
        $withANonZeroRow = [];
        $zeroOnly = [];
        foreach (self::scannerCases() as $label => [$channel, , $expected]) {
            $base = str_starts_with($channel, 'prefixed:') ? 'prefixed' : $channel;
            if ($expected === 0) {
                $zeroOnly[$base][] = $label;

                continue;
            }

            $withANonZeroRow[$base][] = $label;
        }

        // THE CONTROL. Two rows this file spells out a few hundred lines up,
        // one of each kind, asserted to be on the side the split should have
        // put them. A bucketer that ignored $expected passes the loop below
        // and fails here.
        self::assertContains(
            'a direct write',
            $withANonZeroRow['direct'] ?? [],
            'the split no longer reads the expected value: a row expecting 1 is not in the non-zero bucket',
        );
        self::assertContains(
            'a direct write is not indirect',
            $zeroOnly['indirect'] ?? [],
            'the split no longer reads the expected value: a row expecting 0 is not in the zero bucket',
        );

        foreach (array_keys($zeroOnly + $withANonZeroRow) as $channel) {
            self::assertArrayHasKey(
                $channel,
                $withANonZeroRow,
                "every row on channel '{$channel}' expects 0, so a dead scan() returning 0 would leave all "
                    . 'of them green and nothing here would notice. Add a row on this channel whose expected '
                    . 'value only a live scanner can produce; do not rely on another channel\'s rows to '
                    . 'cover it.',
            );
        }
    }

    /**
     * A file the roster names but the tree does not have is a FAILURE.
     *
     * WHAT THIS SAID, and it contradicted itself inside one sentence: "deleting
     * `src/Cli/Subcommands.php` would take its two sites out of the scan AND
     * out of nothing else — the roster would simply stop mentioning a file …
     * This asserts the direction the maps cannot."
     * WHAT IS TRUE NOW: the rosters are `const`s. Deleting the file drops the
     * key from {@see census()} and leaves it in the roster, so
     * `assertSame(<roster>, <census>)` reds on its own — the clause immediately
     * after the dash says exactly that, and the claim before the dash is the
     * false one. This test is REDUNDANT with the roster assertions, in
     * both directions — the numeral that stood where "the" now does said four
     * and the rosters have since grown past it, which is the same rot this
     * file is about.
     * WHY IT STILL EARNS ITS PLACE: the message. A roster assertion failing on
     * a deleted file prints an array diff and leaves the reader to notice that
     * one key is a path that no longer exists; this prints the path and says
     * so. It is kept for the diagnosis, not for the coverage, and calling it
     * coverage is what produced the sentence above.
     */
    public function testEveryFileTheRostersNameExists(): void
    {
        $named = array_unique(array_merge(
            array_keys(self::DIRECT_SITES),
            array_keys(self::INDIRECT_SITES),
            array_keys(self::ERROR_LOG_SITES),
            array_keys(self::MESSAGE_SHAPES),
            array_keys(self::PREFIXED_WRITER_SITES),
            // The two rosters this loop used to forget. A file named only on
            // channel 6 or only as a funnel declaration was the one roster
            // deletion this guard could not see, and the paragraph above says
            // "the rosters" — the merge now matches the sentence.
            array_keys(self::RUNTIME_NOTICE_SITES),
            array_keys(self::EMITTER_SIDE_FUNNELS),
        ));
        self::assertNotSame([], $named, 'the rosters are empty, so every assertion here is vacuous');

        foreach ($named as $file) {
            self::assertFileExists(\dirname(__DIR__, 2) . '/' . $file, "{$file} is named by a roster but is gone");
        }

        // AND THE READER'S OWN REFUSAL, DRIVEN (E267). assertFileExists above
        // catches a roster naming a GONE file; it cannot catch the census
        // being handed a path that exists but is not a file — a directory
        // reads as `''` through the old `(string) file_get_contents` and every
        // channel scored it zero in silence. {@see censusSource()} grew the
        // is_file arm for exactly that; an unexercised arm is an assumption
        // (rule 14's family), so drive it on `$root`: guaranteed to exist,
        // guaranteed not to be a file, nothing left on disk, no uid or chmod
        // dependence. The control right after it is the positive half of the
        // same call, so a `censusSource()` that fails EVERYTHING cannot pass
        // this pair.
        $root = \dirname(__DIR__, 2);
        $refused = null;
        try {
            self::censusSource($root);
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $refused = $e->getMessage();
        }
        self::assertNotNull(
            $refused,
            'censusSource() took a DIRECTORY and said nothing — the exact silent-`\'\'` door E267 '
                . 'was filed at, open again',
        );
        self::assertStringContainsString(
            'not a regular file',
            (string) $refused,
            'censusSource() refused the directory, but with a different failure than its arm — '
                . 'something else broke and this fixture cannot tell which',
        );
        self::assertIsString(
            self::censusSource($root . '/src/Diagnostics/RuntimeNoticeSink.php'),
            'the same reader that refused the directory must still read a real file — a fail-everything '
                . 'mutation would pass the negative arm',
        );
    }

    /**
     * Every cardinality this file states in prose, matched to the roster that
     * generates it.
     *
     * WHY THIS EXISTS AND WHY IT IS EMBARRASSING. This file's whole subject is
     * that a count nobody derives goes stale, and it shipped a set of its own,
     * hand-typed from numbers the tests below derive, in a round whose sibling
     * census had just built the anchoring machinery for exactly this.
     *
     * AND THEN THE PARAGRAPH SAYING SO GOT ITS OWN COUNT WRONG, WHICH IS THE
     * JOKE FINISHING ITSELF. Found by round 49's review; rule 18. WHAT IT SAID,
     * in three places: "it shipped six of its own — one per channel, plus the
     * two in the channel-5 paragraph"; "All six were correct the day they were
     * written, which is the only thing that is ever true of them"; "Two of the
     * six cross a wrap."
     * WHAT IS TRUE NOW: this list holds NINE rows, and it has never held six.
     * The commit that introduced it committed SEVEN — read back out of git, not
     * inferred — so "all six were correct the day they were written" was false
     * on the day IT was written, inside the doc-block of the guard whose whole
     * purpose is to stop that. Round 48's transcript-seam channel then took the
     * list to its present size and the numeral moved with nothing, because a
     * numeral in a doc-block is the one statement of a count that has no
     * generator. The arithmetic never worked either: one per channel plus two
     * is eight.
     * WHY THE HISTORY STILL EARNS ITS PLACE: "six" is the measurement of how
     * fast this happens to the author who was thinking about the problem
     * hardest, taken on that author. What has changed is that the number in the
     * sentence above is now DERIVED like every other number in this file — the
     * last assertion in
     * {@see testEveryCardinalityThisFileStatesInProseHasItsGenerator()} reads
     * that numeral back out of this doc-block and compares it with
     * `count(self::selfCountAnchors())`, so adding a row without editing the
     * sentence reds. Verified by mutation both ways: before that assertion
     * existed, rewriting all three numerals to "nineteen" left this class
     * entirely green — 90 tests, 1346 assertions, measured at commit
     * `11081a38`, which is the class as it stood BEFORE this round's review
     * added anything to it.
     *
     * WHERE THE REGRESS STOPS, and it stops one level up exactly as the sibling
     * census stops it: how many sentences state the size of this list is not
     * written down anywhere, and the sentence above is the only one that states
     * it. If you find yourself wanting to write that size a second time, add a
     * row instead.
     *
     * MATCHED AGAINST
     * {@see \SugarCraft\Code\Tests\Support\FlattensSourceProseTrait::flattened()}
     * AND NOT THE RAW BYTES, for the reason the sibling census gives: a
     * doc-block wraps at 80 columns with ` * ` on every continuation, so a
     * sentence is never those bytes in a row. Some of these anchors cross a
     * wrap; how many is deliberately not stated here, per the paragraph above.
     * The flattener's own known-positive control is the first assertion in the
     * test, because a flattener returning `''` would make every anchor fail
     * open into a zero match — which this treats as a failure, not a skip.
     *
     * @return list<array{anchor: string, expected: int, what: string}>
     */
    private static function selfCountAnchors(): array
    {
        return [
            [
                'anchor' => '/`fwrite\(STDERR, …\)` — ([a-z]+(?:-[a-z]+)?) sites/',
                'expected' => array_sum(self::DIRECT_SITES),
                'what' => 'channel 1, the fwrite(STDERR, …) total',
            ],
            [
                'anchor' => '/written through later — ([A-Z]+) sites?/',
                'expected' => array_sum(self::INDIRECT_SITES),
                'what' => 'channel 2, the captured-handle total',
            ],
            [
                'anchor' => '/and which writes ([A-Z]+) distinct/',
                'expected' => self::MESSAGE_SHAPES['src/Cli/HeadlessPermissionPrompt.php'],
                'what' => "channel 4's credit for HeadlessPermissionPrompt",
            ],
            [
                'anchor' => '/`error_log\(…\)` — ([A-Z-]+) site, in/',
                'expected' => array_sum(self::ERROR_LOG_SITES),
                'what' => 'channel 3, the error_log() total',
            ],
            [
                'anchor' => '/site, in ([a-z]+) file\. MEASURED/',
                'expected' => \count(self::ERROR_LOG_SITES),
                'what' => 'channel 3, the number of files it spans',
            ],
            [
                'anchor' => '/RuntimeNoticeSink::warn\(\)} — ([A-Z-]+) of them, in [A-Z-]+ files/',
                'expected' => array_sum(self::RUNTIME_NOTICE_SITES),
                'what' => 'channel 6, the RuntimeNoticeSink::warn() total',
            ],
            [
                'anchor' => '/of them, in ([A-Z-]+) files\. THE SECOND EMITTER/',
                'expected' => \count(self::RUNTIME_NOTICE_SITES),
                'what' => 'channel 6, the number of files it spans',
            ],
            [
                'anchor' => '/it — ([A-Z-]+) call sites in/',
                'expected' => self::PREFIXED_WRITER_SITES['src/Cli/Bootstrap.php'],
                'what' => "channel 5's count for Bootstrap",
            ],
            [
                'anchor' => '/against a channel-4 credit of ([a-z]+) for that/',
                'expected' => self::MESSAGE_SHAPES['src/Cli/Bootstrap.php'],
                'what' => "channel 4's credit for Bootstrap, the blind one",
            ],
        ];
    }

    public function testEveryCardinalityThisFileStatesInProseHasItsGenerator(): void
    {
        // KNOWN-POSITIVE CONTROL FIRST. Assembled rather than written whole:
        // this test scans its own file, so a fixture spelling an anchor phrase
        // contiguously here becomes a second match for it and reds the
        // uniqueness assertion on the scaffolding. The sibling census measured
        // that happening; so did round 45's first attempt at its own anchors.
        $sentence = 'written through later — ' . 'NINE' . ' site,';
        $fixture = "    /**\n     * written through later —\n     * " . 'NINE' . " site, it says.\n     */\n";
        self::assertSame(
            ' /** ' . $sentence . ' it says. */ ',
            self::flattened($fixture),
            'flattened() no longer joins a wrapped doc-block sentence; every anchor below would fail open',
        );

        $own = self::flattened(self::censusSource(__FILE__));

        foreach (self::selfCountAnchors() as $site) {
            $matched = preg_match_all($site['anchor'], $own, $all, PREG_SET_ORDER);
            self::assertSame(
                1,
                $matched,
                "{$site['anchor']} matches this file {$matched} times, not once. Zero means the sentence "
                    . "stating {$site['what']} was rewritten past its anchor — re-point it, do not drop the "
                    . 'row. More than one means two sentences now state it through one anchor, and only one '
                    . 'of them is being checked.',
            );

            $word = strtolower($all[0][1]);
            self::assertArrayHasKey(
                $word,
                self::NUMBER_WORDS,
                "{$site['anchor']} captured \"{$all[0][1]}\", which is not a number word this guard can "
                    . 'read. Widen self::NUMBER_WORDS or re-point the anchor; do not leave it unparsed.',
            );
            self::assertSame(
                $site['expected'],
                self::NUMBER_WORDS[$word],
                "the prose for {$site['what']} says \"{$word}\" but its roster generates {$site['expected']}",
            );
        }

        // AND THE SIZE OF THE ANCHOR LIST ITSELF, which is the one cardinality
        // this guard used to state in prose and not derive — wrongly, in three
        // sentences, from the day it was written. See selfCountAnchors()' own
        // doc-block for the history. This is level two and there is no level
        // three: nothing states how many sentences state this.
        $anchored = preg_match('/this list holds ([A-Z]+) rows/', $own, $size);
        self::assertSame(
            1,
            $anchored,
            'selfCountAnchors() no longer states its own size where this can read it. It must state it '
                . 'exactly once, in words, or the size goes back to being a number with no generator — '
                . 're-point this anchor, do not drop it.',
        );
        self::assertArrayHasKey(
            strtolower($size[1]),
            self::NUMBER_WORDS,
            "selfCountAnchors() states its own size as \"{$size[1]}\", which is not a number word this "
                . 'guard can read. Widen self::NUMBER_WORDS; do not leave it unparsed.',
        );
        self::assertSame(
            \count(self::selfCountAnchors()),
            self::NUMBER_WORDS[strtolower($size[1])],
            'selfCountAnchors() says it holds "' . strtolower($size[1]) . '" rows and it holds '
                . \count(self::selfCountAnchors()) . '. A row was added or removed without editing the '
                . 'sentence that states the size — edit it; that sentence is the only one allowed to.',
        );
    }

    // ── the scanners ─────────────────────────────────────────────────────

    /**
     * The failure text for a roster assertion, with the per-file delta spelled
     * out rather than left to PHPUnit's array diff.
     *
     * WRITTEN FOR A READER WHO DID NOT CAUSE THE FAILURE. This census counts
     * what OTHER lanes write: it pins exact per-file cardinalities across
     * `src/`, so a lane that adds or removes one stderr write reds it at merge
     * — which is the design, and round 48 is the round that proved an exact
     * cardinality is what makes a shared census safe to merge. The person who
     * sees the red is therefore usually the person MERGING five branches, not
     * the person who moved the number. An array diff makes them read two maps
     * and spot the differing key; this names the file, what the roster claims
     * and what the scan actually found, so the resolution is a one-line edit
     * with nothing re-derived.
     *
     * DERIVED, NEVER WRITTEN DOWN (rule 18): no cardinality in this text is
     * typed anywhere, so none of it can go stale.
     *
     * AND "THE SAME CALL" IS NOW LITERALLY TRUE, WHICH IT WAS NOT WHEN THIS
     * SENTENCE WAS WRITTEN (rule 8; round 49's review). WHAT IT SAID: "both
     * sides come from the same call the assertion is making". WHAT WAS ACTUALLY
     * HAPPENING: every caller passed `self::census($channel)` a SECOND time as
     * the message argument, which PHP evaluates eagerly on the green path too —
     * so the map the reader was shown came from an independent re-scan of
     * `src/`, not from the map the assertion compared, and each roster test
     * walked and tokenised all of `src/` twice. Harmless here because
     * {@see census()} is deterministic, and measured at 0.15s per call on PHP
     * 8.3.6, so ~0.9s of the suite across the six roster tests.
     * WHY THE SENTENCE STILL EARNS ITS PLACE rather than being dropped as
     * pedantry: it is the reason each caller hoists the scan into a local
     * before asserting on it, and a reader who does not know that will inline
     * it back for tidiness and quietly restore both the double scan and the
     * gap between what is asserted and what is reported.
     *
     * ITS OWN CORRECTNESS IS TESTED, and it has to be, because a failure
     * message's generator is the one piece of a green suite that never runs. A
     * `message()` returning `''` would be invisible for as long as the census
     * stayed green and would then be missing at exactly the moment it is
     * needed. {@see testTheRosterFailureMessageNamesEveryFileThatMovedAndBothCounts()}
     * runs it on known input.
     *
     * @param array<string, int> $expected the roster
     * @param array<string, int> $actual   what the scan found
     */
    private static function message(string $channel, array $expected = [], array $actual = []): string
    {
        $moved = [];
        foreach (array_keys($expected + $actual) as $file) {
            $was = $expected[$file] ?? null;
            $now = $actual[$file] ?? null;
            if ($was === $now) {
                continue;
            }

            $moved[] = sprintf(
                '  %s: the roster says %s, the scan counts %s',
                $file,
                $was === null ? 'nothing' : (string) $was,
                $now === null ? 'nothing' : (string) $now,
            );
        }
        sort($moved);

        $delta = $moved === [] ? '' : "\n\nWHAT MOVED, per file:\n" . implode("\n", $moved) . "\n";

        return "The roster of {$channel} sites in src/ and bin/ moved. That is not automatically wrong — but "
            . 'a new stderr write in this application needs a decision: does it belong on '
            . 'Bootstrap::warnPermissionConfigInTranscript()\'s transcript seam (it names something the '
            . 'session can no longer DO), on stderr alone (the user\'s config is malformed but the session '
            . 'is intact), or nowhere (it is debug output). Make the decision, then update the roster.'
            . $delta;
    }

    /**
     * {@see message()} names every file whose count moved, in both directions,
     * and stays quiet about the ones that did not.
     *
     * THE QUIET HALF IS AN ABSENCE ASSERTION and would prove nothing on its own
     * — a dead `message()` mentions no file at all, so "it does not mention the
     * unchanged one" passes (E228, rule 15). Its positive component is the
     * three assertions above it, on the same call, in this test.
     *
     * AND THE GENERAL HALF OF E270, DERIVED BELOW rather than trusted: every
     * helper of this file that is EVER passed as an assertion's message
     * argument must also have at least one NON-message call site, because the
     * message argument is the one position that runs only on the red path.
     */
    public function testTheRosterFailureMessageNamesEveryFileThatMovedAndBothCounts(): void
    {
        $message = self::message(
            'error_log()',
            ['src/Bumped.php' => 2, 'src/Gone.php' => 1, 'src/Unchanged.php' => 3],
            ['src/Bumped.php' => 5, 'src/Arrived.php' => 1, 'src/Unchanged.php' => 3],
        );

        self::assertStringContainsString(
            'src/Bumped.php: the roster says 2, the scan counts 5',
            $message,
            'a file whose count moved is no longer named with both numbers',
        );
        self::assertStringContainsString(
            'src/Gone.php: the roster says 1, the scan counts nothing',
            $message,
            'a file the roster names and the scan no longer finds is not reported as a removal',
        );
        self::assertStringContainsString(
            'src/Arrived.php: the roster says nothing, the scan counts 1',
            $message,
            'a file the scan found and no roster names is not reported as an arrival — which is the '
                . 'direction a sibling lane adding an emitter fails in',
        );
        self::assertStringNotContainsString(
            'src/Unchanged.php',
            $message,
            'the delta lists a file that did not move, so a real one-file change would arrive buried',
        );

        // THE GENERAL GUARD E270'S STEP SKETCHED, scoped to this file — the
        // population whose helpers this census can actually enumerate without
        // crossing lanes (the tree-wide inventory went to the round-67 lane-db
        // measures artifact; a helper outside THIS file is outside this
        // assertion's reach, and saying so is the seam note). A helper that is
        // only ever an assertion's MESSAGE argument never runs while the suite
        // is green — `message()`'s exact disease. Derived per helper: message
        // sites and non-message sites, by walking this file's own token stream
        // ({@see assertionMessageSites()}).
        $sites = self::assertionMessageSites(self::significantTokens(self::censusSource(__FILE__)));

        // RULE-15 POSITIVE FIRST: the instrument must find `message` — the one
        // helper known from E270's own record to sit in message position six
        // times over. A walk that never classifies anything passes every
        // obligation check below by finding no obligations.
        self::assertArrayHasKey(
            'message',
            $sites,
            'the inventory no longer sees message() used as an assertion message — the walk is blind '
                . 'and every obligation below is vacuous',
        );

        foreach ($sites as $helper => $counts) {
            self::assertGreaterThan(
                0,
                $counts['nonMessage'],
                "self::{$helper}() is called " . $counts['message'] . ' time(s) as an assertion MESSAGE '
                    . 'and never on the green path: a version of it returning `\'\'` would stay invisible '
                    . 'exactly until the census reds and someone needs it (E270). Give it one known-input '
                    . 'drive, the way testTheRosterFailureMessageNamesEveryFileThatMovedAndBothCounts '
                    . 'drives message().',
            );
        }

        // AND THE NEGATIVE SHAPE, so the walk cannot pass by classifying
        // EVERYTHING as message-position: census() is only ever evaluated into
        // the local the assertion compares (`$actual = self::census(…)`), so
        // it must appear in the inventory — a walk that sees no calls sees no
        // violations either — while its MESSAGE count stays zero.
        self::assertArrayHasKey(
            'census',
            $sites,
            'the walk no longer sees census() called at all — it has gone blind to `self::` occurrences '
                . 'and the message-position classification above is now an assertion about nothing',
        );
        self::assertSame(
            0,
            $sites['census']['message'],
            'the walk put census() in message position — it is only ever evaluated into the local the '
                . 'assertion compares, and an instrument that mis-files its own primary scanner cannot '
                . 'be trusted to file message generators either',
        );
    }

    /**
     * This file's own `self::H(` occurrences, grouped per helper H into
     * message-position and non-message-position counts — the E270 inventory,
     * derived from the token stream rather than from a list of names.
     *
     * MESSAGE POSITION, precisely: the nearest enclosing bracket of the call is
     * the `(` of a `self::assert*(` call, AND at least two top-level commas
     * precede the call inside it — PHPUnit's assertion arities put the optional
     * message at index 2 and the compared values at 0 and 1, which is the only
     * fact that separates "the failure text" from "the thing under test" at
     * this call shape. A string literal in message position is invisible to
     * this walk on purpose — E270 is about GENERATORS, and only a `self::` call
     * has a body that can rot unrun.
     *
     * HELPERS WITH NO MESSAGE-PHASE CALL APPEAR WITH `message => 0`, which is
     * what lets census()'s zero be an assertion about the walk rather than an
     * absence the walk could fake by seeing nothing at all.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $significant
     *
     * @return array<string, array{message: int, nonMessage: int}>
     */
    private static function assertionMessageSites(array $significant): array
    {
        $out = [];
        $total = \count($significant);

        for ($i = 0; $i + 3 < $total; $i++) {
            if (
                !\is_array($significant[$i]) || $significant[$i][0] !== T_STRING
                || $significant[$i][1] !== 'self'
                || !\is_array($significant[$i + 1]) || $significant[$i + 1][0] !== T_DOUBLE_COLON
                || !\is_array($significant[$i + 2]) || $significant[$i + 2][0] !== T_STRING
                || $significant[$i + 3] !== '('
            ) {
                continue;
            }

            $helper = $significant[$i + 2][1];
            $kind = self::isAssertionMessageArgument($significant, $i) ? 'message' : 'nonMessage';
            $out[$helper] ??= ['message' => 0, 'nonMessage' => 0];
            $out[$helper][$kind]++;
        }

        return $out;
    }

    /**
     * Whether the `self::` at `$from` sits at top-level argument index >= 2 of
     * a `self::assert*(…)` call — see {@see assertionMessageSites()} for what
     * that classification is for. Walks BACK to the nearest enclosing bracket
     * (counting closers before openers), then FORWARD from that bracket's
     * matching `(` counting only the commas that balance to it.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $significant
     */
    private static function isAssertionMessageArgument(array $significant, int $from): bool
    {
        $depth = 0;
        $open = null;

        for ($k = $from - 1; $k >= 0; $k--) {
            $token = $significant[$k];

            if (\in_array($token, [')', ']', '}'], true)) {
                $depth++;

                continue;
            }
            if (\in_array($token, ['(', '[', '{'], true)) {
                if ($depth === 0) {
                    $open = $token === '(' ? $k : null;
                    break;
                }
                $depth--;
            }
        }

        if ($open === null) {
            return false;
        }

        // The `(` must belong to a call whose callable name is assert*.
        $callable = self::callableName($significant[$open - 1] ?? null);
        if ($callable === null || !str_starts_with($callable, 'assert')) {
            return false;
        }
        // `assertSame` in this file is always written `self::assertSame` —
        // require the scope operator so a bare `assert` language shape could
        // never be read as one of ours.
        $operator = $significant[$open - 2] ?? null;
        if (!\is_array($operator) || $operator[0] !== T_DOUBLE_COLON) {
            return false;
        }

        $commas = 0;
        $depth = 0;
        for ($k = $open + 1; $k < $from; $k++) {
            $token = $significant[$k];

            if (\is_array($token) && \in_array($token[0], self::ARRAY_TOKEN_OPENERS, true)) {
                $depth++;

                continue;
            }
            if (\in_array($token, ['(', '[', '{'], true)) {
                $depth++;

                continue;
            }
            if (\in_array($token, [')', ']', '}'], true)) {
                $depth--;

                continue;
            }
            if ($token === ',' && $depth === 0) {
                $commas++;
            }
        }

        return $commas >= 2;
    }

    /** @return array<string, int> file => count, files with zero omitted */
    private static function census(string $channel): array
    {
        $out = [];
        foreach (self::sources() as $relative => $absolute) {
            $n = self::scan($channel, self::censusSource($absolute));
            if ($n > 0) {
                $out[$relative] = $n;
            }
        }
        ksort($out);

        return $out;
    }

    /** @return array<string, string> relative path => absolute path */
    private static function sources(): array
    {
        $root = \dirname(__DIR__, 2);
        $out = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::KEY_AS_PATHNAME | \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::UNIX_PATHS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $out[ltrim(str_replace($root, '', $file->getPathname()), '/')] = $file->getPathname();
            }
        }
        $out['bin/candy-code'] = $root . '/bin/candy-code';

        return $out;
    }

    /**
     * THE CENSUS'S ONE READER (E267): every byte this file scans arrives
     * through here, and the reading refuses the two shapes a census cannot
     * afford.
     *
     * WHAT IT REPLACED, AND WHY THE OLD ANSWER WAS QUIET. This file used to
     * hand `(string) file_get_contents($path)` to the scanners. `(string)`
     * turns a read FAILURE into `''` — and `''` is not an error to a token
     * walk, it is a source with nothing in it: a file the census could not
     * read contributed zero occurrences on EVERY channel, and the exact
     * per-file cardinalities this whole design rests on silently lost a row.
     * Round 44's emptied-but-green census reached the same verdict through a
     * dead scanner; this door hands a LIVE scanner nothing, which is worse to
     * read because every number in the report still looks derived.
     *
     * THE TWO ARMS, and the one this file's own round-49 state already had:
     * `assertIsString()` came from the shared
     * {@see \SugarCraft\Code\Tests\Support\RefusesAnUnreadableSourceTrait}
     * (used unchanged below — the trait is not this file's to amend, and its
     * `readOrFail` name is already on the drift census's accepted-divergence
     * roster), and it catches a read that FAILS. It cannot catch the shape
     * E267 measured: `file_get_contents('/tmp')` on PHP 8.3.6 does not return
     * `false` — it returns `''` and raises a warning — so a DIRECTORY sails
     * through `assertIsString` exactly as an unreadable file never could. The
     * `is_file()` arm above is the second door, and the roster-existence test
     * drives it on `$root` itself: guaranteed to exist, guaranteed not to be
     * a file, no chmod, no uid dependence, nothing left on disk.
     *
     * WHY THE NAME IS `censusSource` AND NOT THE STEP'S `source`: the drift
     * census pairs helpers BY NAME, and `source` is too common a word to own
     * across a tree this size of test files; a unique name is the same
     * discipline the trait's own `readOrFail` row records.
     */
    private static function censusSource(string $absolute): string
    {
        if (!\is_file($absolute)) {
            self::fail(
                "the census cannot read {$absolute}: it is not a regular file. A directory reads as "
                    . '`\'\'` through file_get_contents() on PHP 8.3.6 (MEASURED — assertIsString() '
                    . 'cannot see this shape), and an empty source is a silent zero on every channel.',
            );
        }

        return self::readOrFail($absolute);
    }

    /**
     * How many sites of `$channel` are in `$source`.
     *
     * TOKENS AND NOT TEXT, for the reason the sibling seam census gives at
     * length: `grep` counts the doc-blocks, and this application's doc-blocks
     * discuss `fwrite(STDERR, …)` and `error_log()` more often than they call
     * them — MEASURED on `src/Cli/Bootstrap.php`, PHP 8.3.6, `grep -c
     * 'fwrite(STDERR'` gives 4 where the token scan gives 2, and `grep -c
     * 'error_log('` gives 10 where the scan gives 1.
     */
    private static function scan(string $channel, string $source): int
    {
        $significant = self::significantTokens($source);

        $warnFamily = [
            'warnPermissionConfig' => true,
            'warnPermissionConfigOnce' => true,
            'warnPermissionConfigInTranscript' => true,
        ];
        $onlyEntryPoint = str_starts_with($channel, 'prefixed:')
            ? substr($channel, \strlen('prefixed:'))
            : null;
        if ($onlyEntryPoint !== null && !isset($warnFamily[$onlyEntryPoint])) {
            throw new \RuntimeException("no warnPermissionConfig entry point named {$onlyEntryPoint}()");
        }

        $count = 0;
        // Lazily resolved once per runtime_notice scan — the class-alias map
        // of this source, which is what lets an aliased import count as the
        // sink (E195; {@see runtimeNoticeSinkAliases()}).
        $aliases = null;
        foreach ($significant as $i => $token) {
            $name = self::callableName($token);

            if ($channel === 'prefixed' || $onlyEntryPoint !== null) {
                if ($name === null || !isset($warnFamily[$name])) {
                    continue;
                }
                if ($onlyEntryPoint !== null && $name !== $onlyEntryPoint) {
                    continue;
                }
                if (self::isSelfScopedCall($significant, $i)) {
                    $count++;
                }

                continue;
            }

            if ($channel === 'runtime_notice') {
                $aliases ??= self::runtimeNoticeSinkAliases($significant);
                if ($name === 'warn' && self::isRuntimeNoticeSinkCall($significant, $i, $aliases)) {
                    $count++;
                }

                continue;
            }

            if ($channel === 'other') {
                if (
                    \is_array($token)
                    && \in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                    && preg_match('#php://(?:stderr|output)#i', $token[1]) === 1
                ) {
                    $count++;
                }

                // AN IMPORT THAT RENAMES ONE OF THE NAMES THE STDERR CHANNELS
                // KEY ON — see self::ALIASABLE_STDERR_NAMES. Detected at the
                // `use` and not at the call: the call is the thing that has
                // become unrecognisable, so there is nothing there left to
                // match on.
                //
                // `T_USE` FOLLOWED BY `T_CONST` OR `T_FUNCTION` IS THE WHOLE
                // DISAMBIGUATION, and it is why this clause does not need the
                // class-body tracking a general `use`-resolver would. The other
                // two things spelled `use` cannot take that shape: a closure's
                // `use` is followed by `(`, and a trait `use` is followed by a
                // name. A plain `use A\B\C;` class import is not scanned here
                // either — it cannot rename a function or a constant.
                if (
                    \is_array($token)
                    && $token[0] === T_USE
                    && self::importsAnAliasableStderrName($significant, $i)
                ) {
                    $count++;
                }

                // error_log()'s THREE-argument form: the destination argument
                // takes it somewhere channel 3's `ini_get('error_log')` is ''
                // reasoning does not describe, so it is a separate channel and
                // not a third error_log site.
                if ($name === 'error_log' && ($significant[$i + 1] ?? null) === '(') {
                    if (self::argumentCount($significant, $i + 1) >= 3) {
                        $count++;
                    }
                }

                continue;
            }

            if ($channel === 'shape') {
                if (
                    \is_array($token)
                    && \in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                    && str_contains($token[1], 'candy-code:')
                ) {
                    $count++;
                }

                continue;
            }

            if ($channel === 'error_log') {
                if ($name === 'error_log' && ($significant[$i + 1] ?? null) === '(') {
                    $count++;
                }

                continue;
            }

            if ($name !== 'STDERR') {
                continue;
            }

            $isWrittenThrough = ($significant[$i - 1] ?? null) === '('
                && \in_array(
                    self::callableName($significant[$i - 2] ?? null),
                    self::STREAM_WRITE_FUNCTIONS,
                    true,
                );

            if ($channel === 'direct' ? $isWrittenThrough : !$isWrittenThrough) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Every CALL of a method named `$method` in `$source`, WHOEVER THE RECEIVER
     * IS — the deliberate complement of {@see isRuntimeNoticeSinkCall()}.
     *
     * WHY A SECOND SCANNER RATHER THAN A WIDER CHANNEL 6. Channel 6 must know
     * the receiver: `warn` is an ordinary method name, and
     * `src/Agents/ForeignAgentPresetRegistry.php` calls `$this->warn(` three
     * times (MEASURED, PHP 8.3.6) with no relation to this seam. But requiring
     * the receiver is exactly what makes channel 6 blind to `self::warn(` and
     * `static::warn(` — and INSIDE `RuntimeNoticeSink` those are not somebody
     * else's `warn`, they are the one call the disjointness test says must not
     * exist. So the receiver requirement is dropped and the SCOPE is narrowed
     * instead: this is asked of one file, whose every call of `warn` is the
     * sink's own.
     *
     * WHAT IT MATCHES, on PHP 8.3.6: a `T_STRING` equal to `$method`, preceded
     * by `::`, `->` or `?->`, followed by `(`, and not followed by `(...)`.
     * That covers `self::`, `static::`, `$this->`, `X::`, an aliased import and
     * a variable class name, and excludes the DECLARATION (`function warn(`
     * has `T_FUNCTION` before the name, not an operator) and a first-class
     * callable. WHAT IT STILL CANNOT SEE: a name reached as a string, e.g.
     * `call_user_func([self::class, 'warn'], …)` or `$m = 'warn'; self::$m()`.
     * Named rather than left to be discovered, for the reason the class
     * doc-block's channel-6 bullet gives.
     */
    private static function methodCallSites(string $method, string $source, ?array $only = null): int
    {
        $significant = self::significantTokens($source);
        $operators = $only ?? self::WARN_CALL_OPERATORS;

        $count = 0;
        foreach ($significant as $i => $token) {
            if (self::callableName($token) !== $method) {
                continue;
            }

            $operator = $significant[$i - 1] ?? null;
            if (!\is_array($operator) || !\in_array($operator[0], $operators, true)) {
                continue;
            }

            if (($significant[$i + 1] ?? null) !== '(') {
                continue;
            }

            $after = $significant[$i + 2] ?? null;
            if (\is_array($after) && $after[0] === T_ELLIPSIS) {
                continue;
            }

            $count++;
        }

        return $count;
    }
    /**
     * How many times `$class` is CONSTRUCTED — or reached in a construction's
     * clothing — in `$source`: the `new` shapes, this project's canonical
     * `::new()` factory, and ANY static call of a name on the target (E258's
     * second arm: `Foo::openAiCompatible()` whose body is `return new self()`
     * is exactly as live as `new Foo()`, and this scanner's whole consumer is a
     * DORMANCY claim, where a name-keyed factory was answering zero for a class
     * constructed on every run).
     *
     * TOKENS AND NOT TEXT, for the reason {@see scan()} gives at length. It
     * matters more here than anywhere else in this file, because the class this
     * guard is pointed at documents its own constructor: a `grep`-based version
     * would red on the prose explaining why it is green.
     *
     * MATCHED ON THE LAST NAMESPACE SEGMENT, so `new WorktreeManager`,
     * `new \SugarCraft\Code\Agents\WorktreeManager` and
     * `Agents\WorktreeManager::new(` each count once. The cost of that
     * shortcut is that a DIFFERENT class of the same short name would count
     * too; this package has one of each, and a false POSITIVE here reds a
     * dormancy claim rather than hiding a live one, which is the direction an
     * over-eager guard should fail in.
     *
     * WHY THE FACTORY ARM KEYS ON `T_NEW` AND NOT ON A NAME. In `Foo::new(`,
     * PHP 8.3.6 lexes `new` as `T_NEW` and not as `T_STRING` — MEASURED on this
     * box — so {@see callableName()} returns `null` for it and
     * {@see methodCallSites('new', …)} cannot see the factory at all. The
     * factory arm therefore matches a `T_NEW` PRECEDED by `T_DOUBLE_COLON` and
     * reads the class name from the token before that operator. The same rule
     * is what excludes the factory's own DECLARATION, `public static function
     * new()`, whose `T_NEW` is preceded by `T_FUNCTION`.
     *
     * NO `(` IS REQUIRED ON THE CONSTRUCTOR ARM, because `new Foo;` is legal
     * PHP and constructs exactly as much as `new Foo()` does. The factory arm
     * does require one, since `Foo::new` without a call is a syntax error and a
     * bare `T_NEW` after `::` in any other position is not a construction.
     *
     * THE SECOND ARM'S ALPHABET, and its two exclusions. `Foo::bar(` counts for
     * ANY method name bar — the arm is keyed on the class token, not on a name
     * list, because "which static method returns a new instance" is a property
     * of the callee a scanner here cannot read (that is E258's whole complaint:
     * neither the factory's name nor the match-arm string selecting it is
     * visible to a T_NEW walk). `Foo::new(` is EXCLUDED because `new` after `::`
     * lexes T_NEW, not T_STRING, and the first arm already credits it — counting
     * in both arms would double every canonical factory in the tree. `Foo::bar`
     * without `(` is excluded because it is a constant, a `::class`, or an
     * uncalled reference. A dynamic `Foo::$m()` is NOT visible to this arm
     * either — `T_VARIABLE` after `::` names no method to key on; like
     * `new $variable` it is a named hole, and it shares its red with that one
     * through the same dormancy message. What the arm CAN do is OVER-count: a
     * static predicate on the class that builds nothing, like
     * `SglangProvider::isDeepSeekV4()`, scores as a site. For a dormancy claim
     * that is the right direction — the guard reds and a reader sees a class
     * being reached, which is what dormancy actually denies — and it is the
     * same over-attribution this method's qualified-name matching already
     * accepts above.
     *
     * WHAT IT REFUSES RATHER THAN MISSES: `new class … extends <target>`, which
     * constructs a subclass and so defeats a dormancy claim just as thoroughly,
     * but which this walk cannot attribute. It throws rather than answering
     * zero — a guard that quietly ignores the unparseable has a hole shaped
     * exactly like the next defect. There are no `new class` sites in `src/` or
     * `bin/` today (MEASURED, PHP 8.3.6), so the arm is a tripwire and not a
     * live path. `new $variable` it can neither see nor detect; that hole is
     * named and measured in {@see
     * testTheWorktreeManagerSeamSitesAreLiveWhereTheTwoBuildersConstructIt()}.
     */
    private static function constructionSites(string $class, string $source): int
    {
        $significant = self::significantTokens($source);
        $count = 0;

        foreach ($significant as $i => $token) {
            if (!\is_array($token) || $token[0] !== T_NEW) {
                continue;
            }

            $previous = $significant[$i - 1] ?? null;
            if (\is_array($previous) && $previous[0] === T_DOUBLE_COLON) {
                if (($significant[$i + 1] ?? null) !== '(') {
                    continue;
                }
                if (self::constructedName($significant[$i - 2] ?? null) === $class) {
                    $count++;
                }

                continue;
            }

            $named = $significant[$i + 1] ?? null;
            if (\is_array($named) && $named[0] === T_CLASS) {
                self::refuseUnattributableAnonymousClass($significant, $i + 1, $class);

                continue;
            }

            if (self::constructedName($named) === $class) {
                $count++;
            }
        }

        // ARM TWO (E258): `Class::name(` for any `name` lexed as T_STRING.
        // `Class::new(` never reaches this arm — its `new` is T_NEW, counted
        // by arm one — and `Class::CONST` / `Class::class` never satisfy the
        // `(` requirement, so the arm adds exactly the named-factory shape
        // and, deliberately, any other static call on the target: for a
        // dormancy guard every one of those is a live reach worth a red.
        $total = \count($significant);
        for ($i = 0; $i + 3 < $total; $i++) {
            if (self::constructedName($significant[$i]) !== $class) {
                continue;
            }
            $operator = $significant[$i + 1] ?? null;
            if (!\is_array($operator) || $operator[0] !== T_DOUBLE_COLON) {
                continue;
            }
            $method = $significant[$i + 2] ?? null;
            if (!\is_array($method) || $method[0] !== T_STRING) {
                continue;
            }
            if (($significant[$i + 3] ?? null) !== '(') {
                continue;
            }
            // `Class::factory(...)` is a first-class callable, not a call —
            // same exclusion methodCallSites() and isSelfScopedCall() carry.
            $after = $significant[$i + 4] ?? null;
            if (\is_array($after) && $after[0] === T_ELLIPSIS) {
                continue;
            }
            $count++;
        }

        return $count;
    }

    /**
     * The short class name a `new`-adjacent token denotes, or `null` if the
     * token names no class at all.
     *
     * Deliberately NOT {@see callableName()}, which accepts only `T_STRING` and
     * `T_NAME_FULLY_QUALIFIED` because the calls it serves are function calls.
     * A class reference is also spelled `T_NAME_QUALIFIED` — `Agents\Worktree`
     * — and two of the four constructions this file's own fixture pins arrive
     * in exactly that shape.
     */
    private static function constructedName(array|string|null $token): ?string
    {
        if (!\is_array($token)) {
            return null;
        }
        if (!\in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            return null;
        }

        $segments = explode('\\', $token[1]);
        $short = array_pop($segments);

        return $short === '' ? null : $short;
    }

    /**
     * Throw if the anonymous class whose `T_CLASS` sits at `$classToken` names
     * `$class` in its header, since {@see constructionSites()} cannot decide
     * whether that is a construction of a subclass or an unrelated mention.
     *
     * Walks to the `{` that opens the class body, tracking parenthesis depth so
     * that a constructor argument list is skipped rather than read as a header.
     * A header that never opens a body is itself unparseable and also throws.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $significant
     */
    private static function refuseUnattributableAnonymousClass(
        array $significant,
        int $classToken,
        string $class,
    ): void {
        $depth = 0;
        $total = \count($significant);

        for ($j = $classToken + 1; $j < $total; $j++) {
            $token = $significant[$j];

            if ($token === '(') {
                $depth++;

                continue;
            }
            if ($token === ')') {
                $depth--;

                continue;
            }
            if ($depth === 0 && $token === '{') {
                return;
            }
            if ($depth === 0 && self::constructedName($token) === $class) {
                throw new \RuntimeException(
                    "constructionSites() found `new class` naming {$class} in its header and cannot "
                        . 'attribute it. Teach it that shape rather than letting it answer zero.',
                );
            }
        }

        throw new \RuntimeException(
            'constructionSites() found a `new class` header that never opens a body; the token walk '
                . 'has lost sync with the source it is reading.',
        );
    }

    /**
     * Whether the `use` at `$i` is a `use function`/`use const` import naming
     * one of {@see ALIASABLE_STDERR_NAMES}.
     *
     * Every name token up to the terminating `;` is checked, aliases included:
     * an import whose ALIAS is `fwrite` is as capable of confusing a reader —
     * and a future scanner — as one whose target is.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $significant
     */
    private static function importsAnAliasableStderrName(array $significant, int $i): bool
    {
        $kind = $significant[$i + 1] ?? null;
        if (!\is_array($kind) || !\in_array($kind[0], [T_CONST, T_FUNCTION], true)) {
            return false;
        }

        for ($j = $i + 2; $j < \count($significant); $j++) {
            $token = $significant[$j];
            if ($token === ';') {
                return false;
            }

            $name = self::callableName($token);
            if ($name === null && \is_array($token) && $token[0] === T_NAME_QUALIFIED) {
                $name = $token[1];
            }
            if ($name === null) {
                continue;
            }

            $segments = explode('\\', trim($name, '\\'));
            if (\in_array(end($segments), self::ALIASABLE_STDERR_NAMES, true)) {
                return true;
            }
        }

        // A `use` that never terminates is a source this scanner cannot answer
        // for, and a quiet `false` is the hole rule 14 names.
        throw new \RuntimeException(
            'a `use function`/`use const` import opened at token ' . $i . ' never reaches its `;`; '
                . 'the unscanned-channel scan cannot answer for this source',
        );
    }

    /**
     * Whether the `warn` token at `$i` is `RuntimeNoticeSink::warn(` — in any
     * of the four spellings PHP lexes or resolves — rather than a declaration
     * or a first-class callable.
     *
     * THE CLASS TOKEN IS REQUIRED AND THAT IS THE POINT. `warn` is an ordinary
     * method name: `src/Agents/ForeignAgentPresetRegistry.php` calls
     * `$this->warn(` three times (MEASURED, PHP 8.3.6) and none of those is a
     * write of this shape. A scanner keyed on the method name alone would
     * credit channel 6 with them.
     *
     * FOUR SPELLINGS, because PHP 8.3.6 lexes them as different tokens and an
     * alphabet that knows only the first is how a census goes blind:
     * `RuntimeNoticeSink` is `T_STRING`, `Diagnostics\RuntimeNoticeSink` is
     * `T_NAME_QUALIFIED`, `\SugarCraft\…\RuntimeNoticeSink` is
     * `T_NAME_FULLY_QUALIFIED` — all three matched on their last segment —
     * and an ALIASED import (E195) is matched through `$aliases`, the map
     * {@see runtimeNoticeSinkAliases()} resolves from the file's own imports.
     * What remains beyond all of this: `self::`/`static::` in a class that is
     * not the sink, a variable class name, and a name reached as a string —
     * named on the class doc-block's channel-6 entry and bounded by the
     * partition test, not by this receiver check.
     *
     * @param list<array{0: int, 1: string}|string>       $significant
     * @param array<string, true>|null                    $aliases
     */
    private static function isRuntimeNoticeSinkCall(array $significant, int $i, ?array $aliases = null): bool
    {
        $operator = $significant[$i - 1] ?? null;
        if (!\is_array($operator) || $operator[0] !== T_DOUBLE_COLON) {
            return false;
        }

        $class = $significant[$i - 2] ?? null;
        if (
            !\is_array($class)
            || !\in_array($class[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
        ) {
            return false;
        }

        if ($class[0] === T_STRING && $aliases !== null && isset($aliases[$class[1]])) {
            // An alias this file imported. The text after `::` is exactly the
            // alias the import registered — no last-segment decomposition,
            // an alias has no namespace.
        } else {
            $segments = explode('\\', trim($class[1], '\\'));
            if (end($segments) !== 'RuntimeNoticeSink') {
                return false;
            }
        }

        if (($significant[$i + 1] ?? null) !== '(') {
            return false;
        }

        // `RuntimeNoticeSink::warn(...)` is a first-class callable, not a call.
        $after = $significant[$i + 2] ?? null;

        return !(\is_array($after) && $after[0] === T_ELLIPSIS);
    }

    /**
     * The ALIAS MAP E195 closed channel 6's last receiver blind spot with:
     * every class-import alias in `$significant` that renames
     * `RuntimeNoticeSink`, keyed alias => true.
     *
     * WHY THE DEPTH GATE IS THE WHOLE DISAMBIGUATION, and why this resolver
     * exists where round 48 declined one. The failure round 48 feared — a
     * `use`-resolver that reads a trait `use Foo;` as an import and INVENTS an
     * alias — is not avoided here by a heuristic, it is closed by the LANGUAGE.
     * A trait `use` appears only inside a class (or trait/enum) body, and PHP
     * 8.3.6 REJECTS an `as` clause on the one import shape the body case could
     * otherwise collide with: `class C { use T as X; }` is a PARSE ERROR
     * (MEASURED; trait aliasing is `use T { f as g; }` — braces and a method
     * list, not an `as` after the name). So this walk registers a name only at
     * brace-depth ZERO, where only imports can live, and an alias is credited
     * only when it renames a target whose LAST SEGMENT is the sink's name.
     *
     * WHAT A FALSE ALIAS WOULD COST, and why the gate is safe in both
     * directions: an alias credited where none exists makes
     * `X::warn(` count as a seam write, and every receiver in `src/` that is
     * not a sink import fails the last-segment test — an over-attribution reds
     * the roster against the tree (the partition test then names the file),
     * which is the direction this whole scanner family has always chosen.
     *
     * WHAT IT DOES NOT READ: imports inside a braced `namespace X { … }` block
     * (brace-depth one — no such file exists in `src/`: MEASURED, a walk for a
     * namespace declaration opening a brace finds none) and `use function` /
     * `use const` (a function or constant alias cannot rename a CLASS; those
     * are channel 'other's business — {@see importsAnAliasableStderrName()}).
     * A `use` whose statement never reaches its `;` returns `null` and the
     * CALLER throws — a quiet short read here would silently un-credit the
     * very writes this method exists to credit, and rule 14's shape is a
     * failure, not a zero.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $significant
     *
     * @return array<string, true>
     */
    private static function runtimeNoticeSinkAliases(array $significant): array
    {
        $aliases = [];
        $depth = 0;
        $total = \count($significant);

        for ($i = 0; $i < $total; $i++) {
            $token = $significant[$i];

            if (\is_array($token) && \in_array($token[0], self::ARRAY_TOKEN_OPENERS, true)) {
                $depth++;

                continue;
            }

            if ($token === '{') {
                $depth++;

                continue;
            }

            if ($token === '}') {
                $depth--;

                continue;
            }

            if (!\is_array($token) || $token[0] !== T_USE || $depth !== 0) {
                continue;
            }

            // A `use` at depth zero that is not an import: `use function`/
            // `use const` (channel 'other's alphabet, not a class rename) and
            // a closure's `use (…)` — which only lexes at depth zero if the
            // closure expression itself sits at file scope. Neither carries a
            // class list, so the walk to `;` below would read its shape as a
            // name at best; excluding them by the NEXT token is exact, because
            // an import's next token is always a name.
            $next = $significant[$i + 1] ?? null;
            if (\is_array($next) && \in_array($next[0], [T_CONST, T_FUNCTION], true)) {
                continue;
            }
            if ($next === '(') {
                continue;
            }

            $end = self::collectImportAliases($significant, $i, $aliases);
            if ($end === null) {
                throw new \RuntimeException(
                    'a `use` import opened at token ' . $i . ' never reaches its `;`; the alias resolver '
                        . 'cannot answer for this source and refuses to guess with a partial map',
                );
            }
            $i = $end;
        }

        return $aliases;
    }

    /**
     * One `use` import statement's class aliases: walk from the token after
     * `T_USE` to its terminating `;`, registering `ALIAS => true` whenever a
     * name whose last segment is `RuntimeNoticeSink` is followed by `as`.
     * Handles the comma list, the group form `use A\B\{C as X, D};` (whose
     * braces are TRANSPARENT here — they are inside the statement, not around
     * it), and a group prefix token (`A\B\`, which ends with a separator and
     * names no class).
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $significant
     * @param array<string, true>                           $aliases
     *
     * @return int|null the index of the `;` that terminated the statement, or
     *                  null when the stream ended first
     */
    private static function collectImportAliases(array $significant, int $use, array &$aliases): ?int
    {
        $lastSegment = null;
        $total = \count($significant);

        for ($j = $use + 1; $j < $total; $j++) {
            $token = $significant[$j];

            if ($token === ';') {
                return $j;
            }

            if ($token === ',' || $token === '{' || $token === '}') {
                continue;
            }

            if (!\is_array($token)) {
                continue;
            }

            if (\in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $segments = explode('\\', trim($token[1], '\\'));
                $short = (string) array_pop($segments);
                // A group prefix `A\B\` pops to '' — it selects a namespace,
                // not a class, and cannot itself be aliased.
                $lastSegment = $short === '' ? null : $short;

                continue;
            }

            if ($token[0] === T_AS) {
                $alias = $significant[$j + 1] ?? null;
                if (
                    $lastSegment === 'RuntimeNoticeSink'
                    && \is_array($alias)
                    && $alias[0] === T_STRING
                ) {
                    $aliases[$alias[1]] = true;
                }
                $j++;
                $lastSegment = null;

                continue;
            }

            $lastSegment = null;
        }

        return null;
    }

    /**
     * How many channel-6 SEAM CALL SITES carry a `candy-code: ` literal inside
     * their own argument list — the per-SITE disjointness claim E154 left the
     * per-FILE form unable to express (see
     * {@see testTheTwoEmitterFunnelsDoNotCountTheSameWrite()}).
     *
     * SITE DEFINITION, identical to the channel's: `RuntimeNoticeSink` `::`
     * `warn` `(`, alias-resolved through
     * {@see runtimeNoticeSinkAliases()} so a call this scanner cannot credit
     * cannot smuggle its literals in either. The walk to the matching `)`
     * shares {@see argumentCount()}'s depth discipline — including
     * {@see ARRAY_TOKEN_OPENERS}, because an interpolated `"{$x}"` argument is
     * exactly the shape seam messages are written in and the walk would lose
     * sync on its first one — and it REDS rather than answering on a call that
     * never closes, the same rule-14 family as the depth walk and the alias
     * walk above.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $significant
     */
    private static function seamArgumentsCarryingPrefix(array $significant): int
    {
        $aliases = self::runtimeNoticeSinkAliases($significant);
        $sites = 0;
        $total = \count($significant);

        for ($i = 0; $i < $total; $i++) {
            if (self::callableName($significant[$i]) !== 'warn') {
                continue;
            }
            if (!self::isRuntimeNoticeSinkCall($significant, $i, $aliases)) {
                continue;
            }

            $depth = 0;
            $carries = false;
            for ($j = $i + 1; $j < $total; $j++) {
                $token = $significant[$j];

                if (\is_array($token) && \in_array($token[0], self::ARRAY_TOKEN_OPENERS, true)) {
                    $depth++;

                    continue;
                }
                if (\in_array($token, ['(', '[', '{'], true)) {
                    $depth++;

                    continue;
                }
                if (\in_array($token, [')', ']', '}'], true)) {
                    $depth--;
                    if ($depth === 0) {
                        if ($token !== ')') {
                            throw new \RuntimeException(
                                "the warn() call at token {$i} balances to zero on '{$token}' rather "
                                    . "than on ')': a bracket opener inside it is lexed as an array token "
                                    . 'this walk does not know. Add its id to self::ARRAY_TOKEN_OPENERS.',
                            );
                        }
                        break;
                    }

                    continue;
                }
                if (
                    $depth >= 1
                    && \is_array($token)
                    && \in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                    && str_contains($token[1], 'candy-code:')
                ) {
                    $carries = true;
                }
            }

            if ($j >= $total && $depth !== 0) {
                throw new \RuntimeException(
                    "a warn() call opened at token {$i} never closes; the per-site scan cannot "
                        . 'answer for it — the same refusal as the depth walk',
                );
            }

            if ($carries) {
                $sites++;
            }

            $i = $j;
        }

        return $sites;
    }

    /**
     * How many EMITTER-SIDE FUNNELS `$source` DECLARES: `static function
     * warn(` and `static function warnPermissionConfig*(`. A declaration, not
     * a call — this is the roster of the things that write fd 2 on behalf of
     * callers, and the guard that makes "the two funnels" in
     * {@see testTheTwoEmitterFunnelsDoNotCountTheSameWrite()} a measurement
     * (E269).
     *
     * THE FILTER IS THE TWO KNOWN FAMILIES AND NOT EVERY `static function
     * warn*(`: `warnForkFailed()`-shaped helpers would land here as false
     * funnels, and the roster's job is to red on a THIRD funnel of the kind
     * this census counts, not on every method whose name starts with the same
     * four letters. A funnel family under a different name entirely — say a
     * future `emitNotice()` — is a census-design change and deliberately NOT
     * this filter's job; it would need its own channel, its own roster and
     * this file's doc-block rewritten, which is what a human is for.
     *
     * The T_STATIC requirement is what keeps an INSTANCE `warn()` off the
     * roster — {@see NON_SEAM_WARN_SITES}'s registry helper is declared
     * `private function warn(` and is a formatter, not an emitter.
     */
    private static function emitterFunnelDeclarations(string $source): int
    {
        $significant = self::significantTokens($source);
        $count = 0;

        foreach ($significant as $i => $token) {
            if (!\is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }

            $name = self::callableName($significant[$i + 1] ?? null);
            if ($name !== 'warn' && !str_starts_with((string) $name, 'warnPermissionConfig')) {
                continue;
            }

            $previous = $significant[$i - 1] ?? null;
            if (\is_array($previous) && $previous[0] === T_STATIC) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Whether the token at `$i` is a scoped call — `self::name(`, `$x->name(`
     * — rather than a declaration or a first-class callable.
     *
     * ALL THREE CLAUSES ARE LOAD-BEARING, and the sibling seam census measured
     * why: requiring the scope token is what excludes `function name(`, and
     * excluding `(...)` is what stops a first-class callable being counted as a
     * call — PHP 8.3.6 lexes `self::f(...)` as T_STRING, `(`, T_ELLIPSIS, `)`,
     * so the paren requirement alone does not exclude it. Round 44's review
     * planted one in that file and got a fabricated extra site out of the scan.
     *
     * @param list<array{0: int, 1: string}|string> $significant
     */
    private static function isSelfScopedCall(array $significant, int $i): bool
    {
        // T_NULLSAFE_OBJECT_OPERATOR is `?->`. It cannot occur on this channel
        // today — the whole `warnPermissionConfig*` family is `private static`
        // and reached through `self::` — so widening the list moves no count,
        // which the pinned channel-5 roster is what confirms. It is here
        // because "the operator the current call sites happen to use" is how an
        // alphabet gets written too narrow, and this is the third copy of this
        // three-token list in the lane to be caught that way.
        $previous = $significant[$i - 1] ?? null;
        if (
            !\is_array($previous)
            || !\in_array(
                $previous[0],
                [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR],
                true,
            )
        ) {
            return false;
        }
        if (($significant[$i + 1] ?? null) !== '(') {
            return false;
        }

        $after = $significant[$i + 2] ?? null;

        return !(\is_array($after) && $after[0] === T_ELLIPSIS);
    }

    /**
     * How many top-level arguments the call whose `(` sits at `$open` passes.
     *
     * Depth-tracked, so a comma inside a nested call or array is not an
     * argument of this one. A call with no arguments answers 0.
     *
     * NOT EVERY BRACKET IS A ONE-BYTE TOKEN, and the walk got that wrong
     * (E161). WHAT E161 SAID: the walk "goes negative on a PHP attribute",
     * `#[` opening a bracket the opener list does not see while its `]` closes
     * one, and "no attribute appears inside an `error_log()` call in `src/`
     * today, so this is latent". WHAT IS TRUE NOW, both halves corrected.
     * FIRST, the depth never goes negative: the loop returns the instant depth
     * reaches 0, so the unmatched closer makes it return EARLY at a spurious
     * zero and UNDER-count. SECOND, it is not latent. `#[` is only one of
     * THREE openers PHP 8.3.6 lexes as an array token whose closer it lexes as
     * a plain one-byte string — the other two are `T_CURLY_OPEN` (`{` in
     * `"{$a}"`) and `T_DOLLAR_OPEN_CURLY_BRACES` (`${`), and interpolation is
     * an everyday shape rather than an exotic one. MEASURED by
     * {@see testEveryLiveErrorLogSiteSurvivesTheDepthWalk()}, which derives the
     * figure rather than stating it: live `error_log()` sites in `src/` already
     * carry `{$` inside their argument list today.
     *
     * WHY IT MATTERS, and it is rule 15's shape exactly. The only consumer of
     * this method is the `other` channel, asking `>= 3` to find
     * `error_log()`'s destination form — and that channel asserts an ABSENCE.
     * An under-count can only push a real 3-argument call below the threshold,
     * so the miss is silent and the empty census reads as proof. It is not the
     * count being wrong that is dangerous; it is which DIRECTION it is wrong in.
     *
     * @param list<array{0: int, 1: string}|string> $significant
     */
    private static function argumentCount(array $significant, int $open): int
    {
        $depth = 0;
        $commas = 0;
        $sawToken = false;

        for ($i = $open; $i < \count($significant); $i++) {
            $token = $significant[$i];
            if (
                \is_array($token)
                && \in_array($token[0], self::ARRAY_TOKEN_OPENERS, true)
            ) {
                // Counted as content BEFORE the descent, because at depth 1 an
                // attribute or an interpolation IS the argument's first token
                // and `$sawToken` decides 0-vs-1 for the whole call.
                if ($depth === 1) {
                    $sawToken = true;
                }
                $depth++;

                continue;
            }
            if (\in_array($token, ['(', '[', '{'], true)) {
                $depth++;

                continue;
            }
            if (\in_array($token, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) {
                    // RED ON WHAT IT CANNOT PARSE, never a quiet number. The
                    // call opened on `(`, so the token that balances it must be
                    // `)`. Reaching depth 0 on `]` or `}` means an opener went
                    // by unrecognised — the exact defect above, in whatever
                    // NEW token shape a later PHP grows — and the honest answer
                    // is a failure rather than an under-count nothing notices.
                    if ($token !== ')') {
                        throw new \RuntimeException(
                            "the argument list opened at token {$open} balances to zero on '{$token}' rather "
                                . "than on ')': a bracket opener in it is lexed as an array token this walk "
                                . 'does not know. Add its id to self::ARRAY_TOKEN_OPENERS. Do NOT relax this '
                                . 'check — the only caller asks `>= 3` of the answer, so an under-count '
                                . 'silently empties a census that asserts an absence.',
                        );
                    }

                    return $sawToken ? $commas + 1 : 0;
                }

                continue;
            }
            if ($depth === 1) {
                $sawToken = true;
                if ($token === ',') {
                    $commas++;
                }
            }
        }

        throw new \RuntimeException('a call opened at this token never closes; the scan cannot answer for it');
    }

    /**
     * Whether the call whose `(` sits at `$open` contains a bracket opener PHP
     * lexes as an array token — see {@see ARRAY_TOKEN_OPENERS}.
     *
     * Its own walk rather than a flag threaded out of {@see argumentCount()},
     * because the two answer different questions and the one that reds must not
     * depend on the one being measured: a bug that made `argumentCount()` stop
     * descending would otherwise also make this report zero, and the guard in
     * {@see testEveryLiveErrorLogSiteSurvivesTheDepthWalk()} would go quiet at
     * exactly the moment it is needed.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $significant
     */
    private static function carriesArrayTokenOpener(array $significant, int $open): bool
    {
        $depth = 0;

        for ($i = $open; $i < \count($significant); $i++) {
            $token = $significant[$i];

            if (\is_array($token)) {
                if (\in_array($token[0], self::ARRAY_TOKEN_OPENERS, true)) {
                    return true;
                }

                continue;
            }
            if (\in_array($token, ['(', '[', '{'], true)) {
                $depth++;

                continue;
            }
            if (\in_array($token, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) {
                    return false;
                }
            }
        }

        return false;
    }

    /**
     * The name a `T_STRING`/`T_NAME_FULLY_QUALIFIED` token denotes, leading
     * backslash stripped — `\fwrite` and `fwrite` are the same call, and
     * `\STDERR` and `STDERR` the same constant.
     */
    private static function callableName(array|string|null $token): ?string
    {
        if (!\is_array($token)) {
            return null;
        }
        if (!\in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            return null;
        }

        return ltrim($token[1], '\\');
    }

    /**
     * Every census/roster test file in this package: relative path => absolute.
     *
     * THE FAMILY IS A NAME CONVENTION, and it is deliberately wider than this
     * file: a NEW census test that adopts the naming joins the sweep without
     * anyone editing this guard, which is the difference between a rule the
     * tree maintains and a rule one lane maintained. The floor in
     * {@see testEveryZeroShapedFixtureInTheCensusFamilyCarriesAKnownPositiveArm()}
     * is what keeps a silent match failure from passing for a clean sweep.
     *
     * @return array<string, string>
     */
    private static function vacuityFamilyFiles(): array
    {
        $root = \dirname(__DIR__, 2);
        $out = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/tests', \FilesystemIterator::KEY_AS_PATHNAME | \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::UNIX_PATHS)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $name = $file->getFilename();
            if (
                \str_ends_with($name, 'Test.php')
                && (\str_contains($name, 'Census') || \str_contains($name, 'Roster'))
            ) {
                $out[ltrim(str_replace($root, '', $file->getPathname()), '/')] = $file->getPathname();
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The E228 sweep over one family file: policed-site count and the
     * violations, keyed `relative::method::instrument`.
     *
     * TWO PASSES PER METHOD — collect evidence and sites first, evaluate
     * pairing after. A one-pass walk orders by source position and would call
     * a zero "unpaired" merely because its known-positive is written BELOW it
     * in the method (the shape that briefly red-flagged five fixtures in
     * SwallowingCatchCensusTest during the probe, before the two-pass rule
     * settled them).
     *
     * @return array{policed: int, violations: array<string, string>, sites: array<string, array<string, int>>}
     */
    private static function sweepZeroFixtures(string $relative, string $absolute): array
    {
        $tokens = self::significantTokens(self::censusSource($absolute));
        $policed = 0;
        $violations = [];
        $allSites = [];

        foreach (self::namedMethodTokenRanges($tokens) as [$method, $start, $end]) {
            $varMap = self::instrumentAssignments($tokens, $start, $end);
            $evidence = [];
            $throwArm = false;
            $sites = [];

            for ($i = $start; $i <= $end; $i++) {
                $token = $tokens[$i];
                if (!\is_array($token) || $token[0] !== T_STRING) {
                    continue;
                }
                if (\str_starts_with($token[1], 'expectException')) {
                    $throwArm = true;

                    continue;
                }
                if (!\str_starts_with($token[1], 'assert') || ($tokens[$i + 1] ?? null) !== '(') {
                    continue;
                }

                $close = self::balancedClose($tokens, $i + 1);
                if ($close === null) {
                    continue;
                }
                $args = array_values(
                    array_filter(
                        self::topLevelArguments($tokens, $i + 1, $close),
                        static fn (array $span): bool => $span[0] <= $span[1],
                    ),
                );
                if ($args === []) {
                    continue;
                }

                $zero = self::zeroShapedExpected($tokens, $args[0]);
                $inRange = self::scopedInstruments($tokens, $i, $close);
                $subject = isset($args[1])
                    ? self::leadingSubjectInstrument($tokens, $args[1], $varMap)
                    : null;

                if (!$zero || \in_array($token[1], ['assertNotSame', 'assertNotCount', 'assertNotEquals'], true)) {
                    // THE PRESENCE ARM, in either of its two shapes: a NON-zero
                    // expectation, or a negated zero (`assertNotSame([], …)`) —
                    // a must-not-be-empty claim fails when the instrument dies,
                    // so it is itself the counterpart E228 demands and never a
                    // policed site. Every instrument the call's RANGE invokes
                    // is proven alive by it (a dead inner builder empties the
                    // outer result); a bare-`$var` subject credits whatever
                    // instrument assigned it earlier in the method.
                    foreach ($inRange as $instrument) {
                        $evidence[$instrument] = $token[2];
                    }
                    if ($subject !== null) {
                        $evidence[$subject] = $token[2];
                    }
                }

                if (
                    $zero
                    // assertEquals rides with assertSame: an `assertEquals(0, …)`
                    // is the same emptiness claim wearing the loose-compare
                    // spelling, and neither exists in the family today
                    // (MEASURED) — the alphabet widens for the shape, not for
                    // a hit (E195's own lesson).
                    && \in_array($token[1], ['assertSame', 'assertEquals', 'assertCount'], true)
                    && $subject !== null
                ) {
                    // THE ABSENCE CLAIM: `assertSame(0, X)`/`assertCount(0, X)`
                    // — pass-word for a dead instrument, and policed only when
                    // the instrument IS the subject's leading call (or the
                    // variable one assigned). `array_diff(self::scan(...), …)`
                    // and the tree accumulators answer to the presence arms
                    // over their range without being policed themselves: their
                    // emptiness is a claim about SET RELATIONS, and demanding a
                    // same-method synthetic twin of every set relation would
                    // license a fixture theatre the two-polarity tests already
                    // provide elsewhere (the scan/fixture/prefix arms in
                    // SwallowingCatchCensusTest are the measured example).
                    $policed++;
                    $sites[$subject] = $token[2];
                }
            }

            foreach ($sites as $instrument => $line) {
                if (isset($evidence[$instrument]) || $throwArm) {
                    continue;
                }
                $violations[$relative . '::' . $method . '::' . $instrument] =
                    $relative . ':' . $line . '  ' . $method . '(): ' . $instrument
                    . "() answered a zero this sweep found no known-positive for — add a positive arm of the "
                    . 'same instrument to the method, or an adjudicated ACCEPTED_ZERO_FIXTURES row saying why '
                    . 'the pair would lie';
            }
            $allSites[$method] = $sites;
        }

        return ['policed' => $policed, 'violations' => $violations, 'sites' => $allSites];
    }

    /**
     * The `[name, start, end]` token ranges of every NAMED function/method in
     * a significant-token list, outermost only.
     *
     * Closures contribute no range of their own (their asserts are swept as
     * part of the enclosing method), and a nested named function inside a
     * recorded body is absorbed the same way — the pairing unit is the test
     * method a reader runs, not the innermost lexical scope.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private static function namedMethodTokenRanges(array $tokens): array
    {
        $ranges = [];
        $n = \count($tokens);

        for ($i = 0; $i < $n; $i++) {
            $token = $tokens[$i];
            if (!\is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }

            $nameToken = $tokens[$i + 1] ?? null;
            if (!\is_array($nameToken) || $nameToken[0] !== T_STRING) {
                continue;
            }

            $open = $i + 2;
            if (($tokens[$open] ?? null) !== '(') {
                continue;
            }
            $paren = self::balancedClose($tokens, $open);
            if ($paren === null) {
                continue;
            }

            // MEASURED at this tip (PHP 8.3.6): the return-type colon lexes
            // as the STRING ':', not an array token — a skip loop written
            // over "type-ish array tokens" terminates on it, mistakes the
            // method for un-bodied, and the sweep goes blind to every method
            // in the tree. Walk forward instead, stopping at whichever of
            // `;` (no body: abstract/interface) or `{` (body) arrives first.
            $body = $paren + 1;
            while ($body < $n && ($tokens[$body] ?? null) !== '{' && ($tokens[$body] ?? null) !== ';') {
                $body++;
            }
            if (($tokens[$body] ?? null) !== '{') {
                continue;
            }
            $end = self::balancedClose($tokens, $body);
            if ($end === null) {
                continue;
            }

            $nested = false;
            foreach ($ranges as [$_name, $rs, $re]) {
                if ($i > $rs && $i < $re) {
                    $nested = true;

                    break;
                }
            }
            if (!$nested) {
                $ranges[] = [$nameToken[1], $i, $end];
            }
        }

        return $ranges;
    }

    /**
     * `$var = self::instrument(` / `$var = static::instrument(` inside the
     * method: variable name => the instruments ever assigned to it this way.
     *
     * A site whose subject is a bare `$var` resolves through the LAST such
     * assignment — by the time an assertion reads the variable, the last
     * write is what its value came from. Methods that reuse one variable for
     * two instruments between asserts would defeat that reading, and the
     * sweep found none in the family as shipped (MEASURED here rather than
     * assumed: the resolution is visible in {@see leadingSubjectInstrument()}).
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array<string, list<string>>
     */
    private static function instrumentAssignments(array $tokens, int $start, int $end): array
    {
        $map = [];

        for ($i = $start; $i <= $end; $i++) {
            $var = $tokens[$i] ?? null;
            if (!\is_array($var) || $var[0] !== T_VARIABLE) {
                continue;
            }
            if (($tokens[$i + 1] ?? null) !== '=') {
                continue;
            }
            // ONE scope-word alphabet for the whole sweep (the T_STATIC
            // lesson above): the assignment shape is the same scoped-call
            // test, four tokens later.
            if (!self::isScopeResolutionInstrument($tokens, $i + 4)) {
                continue;
            }
            $instrument = self::callableName($tokens[$i + 4] ?? null);
            if ($instrument === null) {
                continue;
            }
            $map[ltrim($var[1], '$')][] = $instrument;
        }

        return $map;
    }

    /**
     * Names of every `self::x(` / `static::x(` call inside the token range:
     * the instruments an assertion's range proves alive.
     *
     * TOKEN-level on purpose. A text scan over a rendered argument would also
     * find `self::` prose inside heredoc fixtures — sources this file feeds
     * TO its scanners — and credit an instrument that was never called.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<string>
     */
    private static function scopedInstruments(array $tokens, int $from, int $to): array
    {
        $found = [];

        for ($i = $from + 1; $i <= $to; $i++) {
            $token = $tokens[$i];
            if (!\is_array($token) || $token[0] !== T_STRING) {
                continue;
            }
            if (!self::isScopeResolutionInstrument($tokens, $i)) {
                continue;
            }
            $found[$token[1]] = true;
        }

        return array_keys($found);
    }

    /**
     * Whether the T_STRING at $i opens a `self::`/`static::` CALL — scope
     * operator before, `(` after, and the scope word is exactly `self` or
     * `static`.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private static function isScopeResolutionInstrument(array $tokens, int $i): bool
    {
        $scope = $tokens[$i - 2] ?? null;
        $operator = $tokens[$i - 1] ?? null;
        $next = $tokens[$i + 1] ?? null;

        // MEASURED at this tip (PHP 8.3.6): `self` lexes T_STRING but the
        // `static` of `static::` is the T_STATIC keyword — an alphabet of
        // scope words that forgets the keyword half silently drops every
        // static-scoped fixture the self-scoped rule would have caught.
        $scopeIsSelf = \is_array($scope) && $scope[0] === T_STRING && $scope[1] === 'self';
        $scopeIsStatic = \is_array($scope) && $scope[0] === T_STATIC;

        return ($scopeIsSelf || $scopeIsStatic)
            && \is_array($operator)
            && $operator[0] === T_DOUBLE_COLON
            && $next === '(';
    }

    /**
     * The instrument an assertion's SUBJECT expression IS: the leading
     * `self::x(`/`static::x(` of the span, or — for a bare-`$var` subject —
     * the LAST instrument assigned to that variable in the method.
     *
     * LEADING, not first-found: `self::scanSource(self::fixture(...), 'n')`
     * answers a claim about `scanSource`'s verdicts, and crediting the zero to
     * the inner builder would demand a known-positive of a string-concat
     * helper that exists precisely to have no assertions of its own. Nested
     * instruments still get their presence credit from the RANGE scan in
     * {@see sweepZeroFixtures()} — asymmetry is the point: being called inside
     * someone's known-positive proves liveness; asserting emptiness THROUGH
     * someone is the claim that needs a counterpart.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @param array{0: int, 1: int} $span
     * @param array<string, list<string>> $varMap
     */
    private static function leadingSubjectInstrument(array $tokens, array $span, array $varMap): ?string
    {
        [$s, $e] = $span;

        if ($s + 3 <= $e && self::isScopeResolutionInstrument($tokens, $s + 2)) {
            // The span opens with the scope word, `::`, the name, `(` — the
            // helper re-checks all four positions, so this is the leading
            // requirement expressed once.
            $name = self::callableName($tokens[$s + 2]);
            if ($name !== null) {
                return $name;
            }
        }

        $only = $tokens[$s] ?? null;
        if ($s === $e && \is_array($only) && $only[0] === T_VARIABLE) {
            $assigned = $varMap[ltrim($only[1], '$')] ?? [];

            return $assigned === [] ? null : $assigned[array_key_last($assigned)];
        }

        return null;
    }

    /**
     * Whether the expected-value span is a zero shape: `0`, `''`, `""`, `[]`
     * in any whitespace spelling.
     *
     * The empty-array test renders and STRIPS rather than matches a pattern —
     * a `/.../` literal with a wildcard in this file would be harvested by the
     * glob-dialect differential as a glob to keep in sync with PathGlob, and
     * this claim has nothing to do with globbing (E228's own near-miss).
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @param array{0: int, 1: int} $span
     */
    private static function zeroShapedExpected(array $tokens, array $span): bool
    {
        $rendered = '';
        for ($i = $span[0]; $i <= $span[1]; $i++) {
            $rendered .= \is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
        }
        $text = trim($rendered);

        if ($text === '0' || $text === "''" || $text === '""') {
            return true;
        }

        return \strlen($text) >= 2
            && $text[0] === '['
            && substr($text, -1) === ']'
            && trim(substr($text, 1, -1), " \t\n") === '';
    }
}
