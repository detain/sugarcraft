<?php

declare(strict_types=1);

namespace SugarCraft\Tools\Tests;

require_once __DIR__ . '/_bootstrap.php';

use PHPUnit\Framework\TestCase;

/**
 * The guard for `scripts/sync-sugarcraft-decision.php` — the decision arms of
 * `scripts/sync-sugarcraft-local.sh`, extracted from 630 lines of bash into a
 * pure predicate so every fate is table-testable (tooling-005).
 *
 * WHY THIS FILE EXISTS. The sync runner bulk-publishes to ~60 sugarcraft/*
 * remotes, and its safety IS its bail logic: the CI-conclusion gate (OD-7,
 * "publish only from a tested commit"), the force_all semantics (a parse
 * failure must fall back to pushing everything — and an UNPARSEABLE verdict
 * must push nothing), and the dry-run status classification. Before this
 * extraction nothing exercised any of them: the only witnesses were `bash -n`
 * plus a ScriptsShellHygieneTest roster row admitting "no CI gate". Two of
 * those fates lived only in prose. Each now has an arm here, and the runner
 * asks the predicate instead of deciding inline.
 *
 * THE PATTERN IS ParatestConservationTest in this directory: the decision is
 * a standalone CLI, every exit path is pinned against argv fixtures, and the
 * shell consumer inherits the table's coverage by construction.
 *
 * NON-VACUITY (rule 25). The bail/fatal arms are load-bearing, proven by
 * mutation at the time of writing: forcing the conclusion arm to always
 * answer "publish" reddens the three non-success arms; forcing the roster arm
 * to answer "affected" on an empty force_all reddens the fatal arms;
 * re-ordering the status sentinels below the sha match reddens the two
 * precedence arms.
 *
 * The last two tests drive the RUNNER itself (not the predicate) for the
 * confirmation gate (tooling-005's second half): a real run piped from
 * /dev/null with no --yes must refuse with the remediation line BEFORE any
 * token probe, rev resolution or network touch, and --dry-run must skip the
 * gate entirely — proven with a zero-network usage refusal that can only be
 * reached if the gate let the run through.
 *
 * @internal
 */
final class SyncSugarcraftDecisionTest extends TestCase
{
    /**
     * @param list<string> $args
     * @return array{int, string, string} [exit code, stdout, stderr]
     */
    private function decide(array $args): array
    {
        $script = \dirname(__DIR__, 2) . '/scripts/sync-sugarcraft-decision.php';
        $this->assertFileExists($script);
        $process = \proc_open(
            [\PHP_BINARY, $script, ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__, 2),
        );
        $this->assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        return [\proc_close($process), $out, $err];
    }

    // --- roster arm: force_all semantics + the empty/unknown fatal ----------

    public function testForceAllYesPicksTheWholeRoster(): void
    {
        [$code, $out, $err] = $this->decide(['roster', '--force-all', 'yes']);

        $this->assertSame(0, $code, $err);
        $this->assertSame("all\n", $out, 'the runner echoes "force_all=yes — pushing all libs" and calls all_libs on exactly this verdict');
    }

    public function testForceAllNoPicksTheAffectedRoster(): void
    {
        [$code, $out, $err] = $this->decide(['roster', '--force-all', 'no']);

        $this->assertSame(0, $code, $err);
        $this->assertSame("affected\n", $out);
    }

    /**
     * The prose-only fate tooling-005 named: force_all arriving empty (or any
     * third value) used to fall through the bash `if [ "$force_all" = "yes" ]`
     * into the AFFECTED arm — a silent pick of a push arm on a verdict that
     * means neither. It now fatals, so the runner never chooses blind.
     */
    public function testAnEmptyForceAllFatalsInsteadOfPickingAnArm(): void
    {
        foreach (['', 'maybe', 'YES', 'true', '0'] as $verdict) {
            [$code, $out, $err] = $this->decide(['roster', '--force-all', $verdict]);

            $this->assertSame(1, $code, "force_all='{$verdict}' must be fatal, not a silent arm");
            $this->assertSame('', $out, 'a fatal verdict must print no arm on stdout — the runner consumes stdout as the arm');
            $this->assertStringContainsString("neither 'yes' nor 'no'", $err);
            $this->assertStringContainsString('refusing to pick a push arm blind', $err);
        }
    }

    public function testRosterWithoutForceAllIsAUsageError(): void
    {
        [$code, $out, $err] = $this->decide(['roster']);

        $this->assertSame(2, $code, $err);
        $this->assertStringContainsString('needs --force-all', $err);
    }

    // --- conclusion arm: the OD-7 fail-closed gate ---------------------------

    public function testASuccessConclusionPublishes(): void
    {
        [$code, $out, $err] = $this->decide(['conclusion', '--value', 'success']);

        $this->assertSame(0, $code, $err);
        $this->assertSame("publish\n", $out);
    }

    /**
     * The other prose-only fate: a failing conclusion must BAIL. The runner
     * consults this only when SUGARCRAFT_CI_CONCLUSION names a conclusion
     * (unset keeps the documented local override: publish from a chosen
     * commit with CI-green not required); anything it does name that is not
     * exactly "success" — the real GitHub values failure and cancelled
     * included — exits 1 with the OD-7 reason.
     */
    public function testEveryNonSuccessConclusionBails(): void
    {
        foreach (['failure', 'cancelled', 'skipped', 'neutral', 'timed_out', 'action_required', 'Success', '', 'success '] as $conclusion) {
            [$code, $out, $err] = $this->decide(['conclusion', '--value', $conclusion]);

            $this->assertSame(1, $code, "conclusion '{$conclusion}' must not publish");
            $this->assertSame("bail\n", $out);
            $this->assertStringContainsString('OD-7 fail-closed', $err);
            $this->assertStringContainsString('publish only from a tested commit', $err);
        }
    }

    public function testConclusionWithoutAValueIsAUsageError(): void
    {
        [$code, $out, $err] = $this->decide(['conclusion']);

        $this->assertSame(2, $code, $err);
        $this->assertStringContainsString('needs --value', $err);
    }

    // --- status arm: the dry-run classification ------------------------------

    public function testATipMatchingTheSplitShaIsANoOp(): void
    {
        [$code, $out] = $this->decide(['status', '--tip', 'abc123', '--sha', 'abc123']);

        $this->assertSame(0, $code);
        $this->assertSame("no-op\n", $out);
    }

    public function testATipDifferingFromTheSplitShaWouldChange(): void
    {
        [$code, $out] = $this->decide(['status', '--tip', 'abc123', '--sha', 'def456']);

        $this->assertSame(0, $code);
        $this->assertSame("would-change\n", $out);
    }

    public function testTheMissingSentinelIsANewRepoAndTheErrorSentinelARemoteError(): void
    {
        [$code, $out] = $this->decide(['status', '--tip', 'MISSING', '--sha', 'abc123']);
        $this->assertSame(0, $code);
        $this->assertSame("new-repo\n", $out);

        [$code, $out] = $this->decide(['status', '--tip', 'ERROR', '--sha', 'abc123']);
        $this->assertSame(0, $code);
        $this->assertSame("remote-error\n", $out);
    }

    /**
     * Precedence, exactly as the old inline case had it: the sentinels are
     * tested BEFORE the sha equality, so an empty repo whose split sha could
     * not collide with them anyway still classifies right even in the
     * degenerate tip==sha==sentinel shape — the arm that would silently
     * report a read failure as "no-op" if the order ever flipped.
     */
    public function testTheSentinelsOutrankAnEqualSha(): void
    {
        [$code, $out] = $this->decide(['status', '--tip', 'ERROR', '--sha', 'ERROR']);
        $this->assertSame(0, $code);
        $this->assertSame("remote-error\n", $out, 'a failed read must never classify as no-op');

        [$code, $out] = $this->decide(['status', '--tip', 'MISSING', '--sha', 'MISSING']);
        $this->assertSame(0, $code);
        $this->assertSame("new-repo\n", $out, 'a missing master must never classify as no-op');
    }

    public function testStatusWithoutBothSidesIsAUsageError(): void
    {
        [$code, $out, $err] = $this->decide(['status', '--tip', 'abc']);
        $this->assertSame(2, $code, $err);
        $this->assertStringContainsString('needs --sha', $err);

        [$code, $out, $err] = $this->decide(['status', '--sha', 'abc']);
        $this->assertSame(2, $code, $err);
        $this->assertStringContainsString('needs --tip', $err);
    }

    // --- usage surface --------------------------------------------------------

    public function testAnUnknownArmOrStrayArgumentIsAUsageErrorNeverAVerdict(): void
    {
        foreach ([[], ['rosterz'], ['publish'], ['roster', 'yes'], ['status', '--tip', 'a', '--sha', 'b', 'stray']] as $args) {
            [$code, $out, $err] = $this->decide($args);

            $this->assertSame(2, $code, 'args: ' . \implode(' ', $args));
            $this->assertStringContainsString('usage:', $err);
        }
    }

    // --- runner legs: the confirmation gate (tooling-005, second half) -------

    /**
     * The gate must fire FIRST — before the token probe, the rev resolution,
     * the splitsh fetch and any remote contact — because the finding it
     * answers is "an operator with a token set who runs it to see what
     * happens publishes". A TTY-less pipe with no --yes therefore refuses on
     * the remediation line naming both sanctioned shapes: --yes and --dry-run.
     */
    public function testARealRunWithNoYesUnderAPipeRefusesWithTheRemediationLine(): void
    {
        [$code, $out, $err] = $this->runRunner([]);

        $this->assertSame(1, $code, "a piped real run must refuse, got: {$out}{$err}");
        $this->assertStringContainsString('--yes', $err, 'the refusal must name the flag that answers it');
        $this->assertStringContainsString('--dry-run', $err, 'and the read-only rehearsal');
        $this->assertStringNotContainsString('ls-remote', $out);
    }

    /**
     * --dry-run skips the gate: proven with an unresolvable --rev, the first
     * stop past the gate. Exit 2 with the rev-resolution message is only
     * reachable if the early gate let the piped run through — a gate that
     * forgot the dry_run condition would print the --yes refusal and exit 1
     * here. --libs was avoided: roster validation sits BEHIND the splitsh
     * resolution, which would download a 3 MB binary on an uncached host
     * just to answer a usage question.
     */
    public function testDryRunSkipsTheGate(): void
    {
        [$code, $out, $err] = $this->runRunner(['--dry-run', '--rev', 'definitely-not-a-ref']);

        $this->assertSame(2, $code, "expected the rev refusal past the gate, got: {$out}{$err}");
        $this->assertStringContainsString('does not resolve to a commit', $err);
        $this->assertStringNotContainsString('--yes', $err, 'the dry run must not be stopped by the confirmation gate');
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function runRunner(array $args): array
    {
        $script = \dirname(__DIR__, 2) . '/scripts/sync-sugarcraft-local.sh';
        $this->assertFileExists($script);
        $env = [
            'PATH' => \dirname(\PHP_BINARY) . ':/usr/bin:/bin',
            // No SUGARCRAFT_SYNC_TOKEN: the refusal must not depend on token
            // state, and a token here would only prove the later gate fires.
            'HOME' => $_SERVER['HOME'] ?? '/root',
        ];
        $process = \proc_open(
            ['/bin/bash', $script, ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            \dirname(__DIR__, 2),
            $env,
        );
        $this->assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        return [\proc_close($process), $out, $err];
    }
}
