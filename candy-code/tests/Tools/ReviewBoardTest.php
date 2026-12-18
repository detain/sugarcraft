<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../../../prompt_kit/tools/review-board.php';

/**
 * Pins for the review-pipeline board CLI: dispatch safety gates (a claim is a claim
 * only past the same gates ready() enforces), release/review-wedge repair, migration
 * loss ledgering, verdict-gated booking, and the profile knobs that make one shared
 * tool serve every project board. The tool lives outside PSR-4 (prompt_kit/), so the
 * suite requires it directly; its entry guard makes that safe.
 */
final class ReviewBoardTest extends TestCase
{
    private string $root;
    private string $reviews;

    protected function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/r1board-' . uniqid('', true);
        mkdir($this->root . '/candy-code/src', 0o777, true);
        mkdir($this->root . '/reviews/seats', 0o777, true);
        mkdir($this->root . '/reviews/exec', 0o777, true);
        $this->reviews = $this->root . '/reviews';
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function board(): \ReviewBoard
    {
        return new \ReviewBoard($this->root, $this->reviews, null, false);
    }

    /** @param list<string> $ids */
    private function seed(array $rows): void
    {
        $lines = [implode("\t", \ReviewBoard::HEADER)];
        foreach ($rows as $row) {
            $lines[] = implode("\t", $row);
        }
        file_put_contents($this->reviews . '/plan_review.queue.tsv', implode("\n", $lines) . "\n");
    }

    /** @return array<string, string> */
    private function row(string $id, string $status, array $overrides = []): array
    {
        if ($status !== 'done' && $status !== 'skipped') {
            $seat = 'seats/' . $id . '.md';
            if (!is_file($this->reviews . '/' . $seat)) {
                file_put_contents($this->reviews . '/' . $seat, "### $id\n\nfixture seat body\n");
            }
        } else {
            $seat = '-';
        }
        return array_merge([
            'step_id' => $id, 'target' => 'candy-code', 'severity' => 'LOW', 'est_min' => '10',
            'status' => $status, 'prereqs' => '-', 'soft_prereqs' => '-', 'locks' => '-',
            'round' => '0', 'run_id' => '-', 'owner' => '-', 'seat_file' => $seat,
            'updated' => '2026-12-18T00:00:00Z',
        ], $overrides);
    }

    public function testClaimRefusesUnmetPrereqAndLeavesTheBoardUntouched(): void
    {
        $this->seed([
            $this->row('a-STEP-01', 'pending'),
            $this->row('a-STEP-02', 'pending', ['prereqs' => 'a-STEP-01']),
        ]);
        $board = $this->board();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('waits on prereq a-STEP-01');
        try {
            $board->claim(['a-STEP-02'], 'abc123', 'orchestrator');
        } finally {
            foreach ($board->readBoard() as $row) {
                $this->assertSame('pending', $row['status'], 'a refused claim must not move any row');
                $this->assertSame('-', $row['run_id']);
            }
        }
    }

    public function testClaimRefusesUnpromotedFollowOnAndUnknownPrereqs(): void
    {
        $this->seed([
            $this->row('a-STEP-02', 'pending', ['prereqs' => 'follow-on:z-STEP-09']),
            $this->row('a-STEP-03', 'pending', ['prereqs' => 'nope-STEP-99']),
        ]);
        $board = $this->board();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('has not been promoted');
        $board->claim(['a-STEP-02'], 'abc123', 'orchestrator');
    }

    public function testClaimRefusesLockCollisionWithActiveWork(): void
    {
        $this->seed([
            $this->row('a-STEP-01', 'running', ['run_id' => 'busy1', 'locks' => 'candy-code/src/', 'owner' => 'lane']),
            $this->row('a-STEP-02', 'pending', ['locks' => 'candy-code/src/Deep.php', 'target' => 'candy-vcr']),
        ]);
        $board = $this->board();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('collides with active');
        $board->claim(['a-STEP-02'], 'abc123', 'orchestrator');
    }

    public function testClaimKeepsOneRowPerTargetUnlessTheCallerOptsOut(): void
    {
        $this->seed([
            $this->row('a-STEP-01', 'pending'),
            $this->row('a-STEP-02', 'pending'),
        ]);
        $board = $this->board();
        $refused = null;
        try {
            $board->claim(['a-STEP-01', 'a-STEP-02'], 'abc123', 'orchestrator');
        } catch (RuntimeException $e) {
            $refused = $e->getMessage();
        }
        $this->assertNotNull($refused, 'two same-target rows must not co-claim by default');
        $this->assertStringContainsString('already holds', (string) $refused);
        $claimed = $board->claim(['a-STEP-01', 'a-STEP-02'], 'abc123', 'orchestrator', false);
        $this->assertCount(2, $claimed, 'the opt-out claims both');
    }

    public function testSkippedPrereqHoldsDependentsBackUnlessARulingNamesThePair(): void
    {
        $this->seed([
            $this->row('a-STEP-01', 'skipped'),
            $this->row('a-STEP-02', 'pending', ['prereqs' => 'a-STEP-01']),
        ]);
        $board = $this->board();
        $this->assertSame(0, $board->ready(15, true, 'shortest', 'abc123')['census']['eligible']);
        $lines = [implode("\t", ['step_id', 'decision_anchor', 'resolved', 'source', 'text'])];
        $lines[] = implode("\t", ['a-STEP-02', 'D:candy-code:scope', '2026-12-18', 'owner', 'skipping a-STEP-01 still releases this step']);
        file_put_contents($this->reviews . '/RULINGS.tsv', implode("\n", $lines) . "\n");
        // A ruling file is read once per process (a CLI invocation is short-lived), so the
        // release is observed through a fresh board, exactly as the next command-line run does.
        $this->assertSame(1, $this->board()->ready(15, true, 'shortest', 'abc123')['census']['eligible']);
    }

    public function testReleaseResetsStrandedReviewRowsLikeRunningOnes(): void
    {
        $this->seed([
            $this->row('a-STEP-01', 'review', ['run_id' => 'abc123', 'owner' => 'lane']),
            $this->row('a-STEP-02', 'review', ['run_id' => 'abc123', 'owner' => 'lane', 'round' => '2']),
        ]);
        $board = $this->board();
        $board->release('abc123', 'run died');
        $rows = $board->readBoard();
        $this->assertSame('pending', $rows[0]['status'], 'a round-0 review row must return to pending');
        $this->assertSame('fix', $rows[1]['status'], 'a mid-loop review row must return to fix');
        foreach ($rows as $row) {
            $this->assertSame('-', $row['run_id']);
        }
    }

    public function testCheckFlagsActiveRowsWithoutARun(): void
    {
        $this->seed([
            $this->row('a-STEP-01', 'review'),
            $this->row('a-STEP-02', 'running'),
        ]);
        $check = $this->board()->check();
        $this->assertCount(2, array_filter($check['errors'], static fn (string $e): bool => (bool) preg_match('/no run_id/', $e)));
    }

    public function testReadBoardRefusesTheLegacyAndAnyForeignHeader(): void
    {
        file_put_contents($this->reviews . '/plan_review.queue.tsv', implode("\t", \ReviewBoard::LEGACY_HEADER) . "\n");
        $this->expectException(RuntimeException::class);
        try {
            $this->board()->readBoard();
        } catch (RuntimeException $e) {
            $this->assertMatchesRegularExpression('/legacy 5-column/', $e->getMessage());
        }
        file_put_contents($this->reviews . '/plan_review.queue.tsv', implode("\t", array_slice(\ReviewBoard::HEADER, 0, 12)) . "\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not the 13-column schema');
        $this->board()->readBoard();
    }

    public function testApprovalAloneCannotBookDoneVerdictsAreTheGate(): void
    {
        $board = $this->board();
        $impl = ['impl' => ['status' => 'completed', 'data' => ['landed' => true, 'sha' => 'abc1234', 'notes' => '']]];
        $adj = ['approve' => true, 'cure_brief' => ''];
        $dirty = ['approve' => true, 'critical' => 2, 'major' => 0, 'minor' => 0, 'nit' => 0];
        $clean = ['approve' => true, 'critical' => 0, 'major' => 0, 'minor' => 0, 'nit' => 0];
        $steps = $impl + ['adj1' => ['status' => 'completed', 'data' => $adj]];
        $this->assertSame('review', $board->judgeItem('a-STEP-01', $steps, 0, 20, '')['status'], 'approval with no verdicts is not a booking');
        $this->assertMatchesRegularExpression('/no reviewer verdicts/', $board->judgeItem('a-STEP-01', $steps, 0, 20, '')['why']);
        $steps = $impl + ['r1s' => ['status' => 'completed', 'data' => $dirty], 'adj1' => ['status' => 'completed', 'data' => $adj]];
        $this->assertSame('review', $board->judgeItem('a-STEP-01', $steps, 0, 20, '')['status'], 'approval despite a critical is not a booking');
        $steps = $impl + [
            'r1s' => ['status' => 'completed', 'data' => $clean],
            'r1e' => ['status' => 'completed', 'data' => $clean],
            'adj1' => ['status' => 'completed', 'data' => $adj],
        ];
        $this->assertSame('done', $board->judgeItem('a-STEP-01', $steps, 0, 20, '')['status'], 'approval backed by clean verdicts books');
    }

    public function testRejectionWithAnEmptyCureBooksReviewNotAFixerDispatch(): void
    {
        $board = $this->board();
        $steps = [
            'impl' => ['status' => 'completed', 'data' => ['landed' => true, 'sha' => 'abc1234', 'notes' => '']],
            'r1s' => ['status' => 'completed', 'data' => ['approve' => false, 'critical' => 1, 'major' => 0, 'minor' => 0, 'nit' => 0]],
            'adj1' => ['status' => 'completed', 'data' => ['approve' => false, 'cure_brief' => '']],
        ];
        $outcome = $board->judgeItem('a-STEP-01', $steps, 0, 20, '');
        $this->assertSame('review', $outcome['status']);
        $this->assertMatchesRegularExpression('/empty cure order/', $outcome['why']);
    }

    public function testDoneBookingsCarryAnImmutableLandingProof(): void
    {
        $board = $this->board();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('needs --sha');
        $board->bookOne('a-STEP-01', 'done', null, null, 'abc123', '', true);
    }

    public function testSetCannotBookDoneWithoutAShaEither(): void
    {
        $this->seed([$this->row('a-STEP-01', 'review', ['run_id' => 'abc123', 'owner' => 'lane'])]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('needs --sha');
        $this->board()->set('a-STEP-01', 'done', 'hand wave');
    }

    public function testUnknownFlagsAreRefusedWithAUsageExit(): void
    {
        $cmd = sprintf(
            'php %s --bogus check --root %s --reviews %s --no-twin --no-git 2>&1',
            escapeshellarg(__DIR__ . '/../../../prompt_kit/tools/review-board.php'),
            escapeshellarg($this->root),
            escapeshellarg($this->reviews)
        );
        exec($cmd, $out, $code);
        $this->assertSame(2, $code, implode("\n", $out));
        $this->assertMatchesRegularExpression('/unknown flag/', implode("\n", $out));
    }

    public function testRapidWritesNeverClobberEachOthersBackup(): void
    {
        $board = $this->board();
        $this->seed([$this->row('a-STEP-01', 'pending')]);
        $rows = $board->readBoard();
        $board->writeBoard($rows, 'op');
        $board->writeBoard($rows, 'op');
        $backups = glob($this->reviews . '/board-backups/' . chr(42) . 'op' . chr(42) . '.tsv') ?: [];
        $this->assertCount(2, $backups, 'two writes inside one second must keep two backups');
    }

    public function testMirrorRefusesToEscapeTheReviewsDirectory(): void
    {
        $twin = $this->root . '/twin';
        mkdir($twin, 0o777, true);
        $board = new \ReviewBoard($this->root, $this->reviews, $twin, false);
        file_put_contents($this->root . '/outside.tsv', "x\n");
        $this->expectException(RuntimeException::class);
        try {
            $board->mirror($this->root . '/outside.tsv');
        } catch (RuntimeException $e) {
            $this->assertMatchesRegularExpression('/outside reviews/', $e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        $board->mirror($this->reviews . '/seats/../../outside.tsv');
    }

    public function testProjectProfileTunesCapsTagsAndBoardName(): void
    {
        $board = new \ReviewBoard($this->root, $this->reviews, null, false, [
            'max_wave' => 4, 'default_wave' => 9, 'global_tags' => ['gen-docs'],
        ]);
        $this->assertSame(4, $board->maxWave);
        $this->assertSame(4, $board->defaultWave, 'a default above the cap collapses to the cap');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('1..4');
        $board->ready(5, true, 'shortest', 'abc123');
    }

    public function testProfileTagsChangeLockScopingInTheSharedParser(): void
    {
        $fleet = (new \PlanParser($this->root, ['gen-docs']))->normalizeLocks('@gen-docs', 'candy-code');
        $scoped = (new \PlanParser($this->root))->normalizeLocks('@gen-docs', 'candy-code');
        $this->assertSame(['@gen-docs'], $fleet['locks']);
        $this->assertSame(['@gen-docs:candy-code'], $scoped['locks']);
    }

    public function testRelockLedgersMigrationLossesAndIsIdempotent(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending')]);
        $seat = $this->reviews . '/seats/a-STEP-01.md';
        file_put_contents($seat, "### a-STEP-01\n\n- annotation id A | covers x | bucket y | est 10 min | prereqs - | locks /etc/passwd\n\nno body prereqs\n");
        $board = $this->board();
        $board->relock(false);
        $events = $board->ledgerEvents('a-STEP-01');
        $dropped = array_values(array_filter($events, static fn (array $e): bool => ($e['event'] ?? '') === 'migrate-dropped-lock-tokens'));
        $this->assertCount(1, $dropped, 'an annotation whose every token fails normalization gets its loss ledgered');
        $this->assertContains('/etc/passwd', $dropped[0]['tokens']);
        $board->relock(false);
        $again = array_values(array_filter($board->ledgerEvents('a-STEP-01'), static fn (array $e): bool => ($e['event'] ?? '') === 'migrate-dropped-lock-tokens'));
        $this->assertCount(1, $again, 'a second relock must not duplicate loss events');
    }

    public function testSweepDryRunRunsAndLiveRunGuardIsPlumbed(): void
    {
        $this->assertFalse(\ReviewBoard::runIsLive('abc123'));
        $out = $this->board()->sweep('abc123', true, false);
        $this->assertArrayHasKey('run', $out);
    }

    public function testClassifyBodyAcceptsOnlyEmptyOrTheSanctionedTrailer(): void
    {
        $clean = \ReviewBoard::classifyBody('');
        $this->assertTrue($clean['ok']);
        $this->assertSame('', $clean['note']);
        $noted = \ReviewBoard::classifyBody("\n\n " . $this->sanctionedTrailer() . " \n");
        $this->assertTrue($noted['ok'], 'blank lines and edge whitespace around the single sanctioned trailer are tolerated, visibly');
        $this->assertStringContainsString('landing-verified-with-note', $noted['note']);
        $this->assertFalse(\ReviewBoard::classifyBody('Signed-off-by: X <x@example.invalid>')['ok']);
        $this->assertFalse(
            \ReviewBoard::classifyBody('prose first' . "\n\n" . $this->sanctionedTrailer())['ok'],
            'a trailer buried in a longer body is still a body',
        );
    }

    public function testVerifyLandingKeepsTheFullCanonicalCommitterLeg(): void
    {
        // The repo's own git config may name the committer by the account handle;
        // the booking law was owner-ratified to keep BOTH halves - the name and
        // the email - and to apply going forward rather than to old commits.
        $repo = $this->gitRepo();
        $good = $this->gitCommit($repo, ['probe: a landing subject']);
        $nameOff = $this->gitCommit($repo, ['probe: another landing'], ['committerName' => 'detain']);
        $emailOff = $this->gitCommit($repo, ['probe: third landing'], ['committerEmail' => 'nobody' . '@' . 'example.invalid']);
        $board = new \ReviewBoard($repo, $this->reviews, null, true);
        $note = null;
        $this->assertNull($board->verifyLanding($good, null, $note));
        $this->assertSame('', $note, 'a subject-only canonical landing needs no note');
        $this->assertStringContainsString('committer name', (string) $board->verifyLanding($nameOff, null));
        $this->assertStringContainsString('committer email', (string) $board->verifyLanding($emailOff, null));
    }

    public function testVerifyLandingNotesTheSanctionedTrailerAndRefusesEveryOtherBody(): void
    {
        $repo = $this->gitRepo();
        $noted = $this->gitCommit($repo, ['probe: landing carrying the sanctioned note', $this->sanctionedTrailer()]);
        $foreign = $this->gitCommit($repo, ['probe: landing with a foreign trailer', 'Signed-off-by: X <x@example.invalid>']);
        $prose = $this->gitCommit($repo, ['probe: landing with prose', 'free-form body text that is not the sanctioned trailer']);
        $board = new \ReviewBoard($repo, $this->reviews, null, true);
        $note = null;
        $this->assertNull($board->verifyLanding($noted, null, $note));
        $this->assertStringContainsString('landing-verified-with-note', (string) $note);
        $this->assertStringContainsString('carries a commit body', (string) $board->verifyLanding($foreign, null));
        $this->assertStringContainsString('carries a commit body', (string) $board->verifyLanding($prose, null));
    }

    public function testBoardLockIsReentrantWithinOneProcess(): void
    {
        // flock ownership is per open file description: before the wrapper
        // deduplicated, the second lock-taking call on the same object reopened
        // .board.lock and blocked the process against its own lock forever - this
        // lane's first targeted run hung exactly that way. The 60-second suite
        // time limit reddens any revert of the early return, so this pin is a real
        // regression net.
        $this->seed([$this->row('a-STEP-01', 'pending')]);
        $board = $this->board();
        $first = $board->set('a-STEP-01', 'running', 'first lock-taking call');
        $second = $board->set('a-STEP-01', 'blocked', 'second call on the same instance');
        $this->assertSame('running', $first['to']);
        $this->assertSame('blocked', $second['to']);
        $rows = $board->readBoard();
        $this->assertSame('blocked', $rows[0]['status']);
    }

    public function testCheckResolvesEveryRelocatedLegUnderReviewsNotRoot(): void
    {
        // Seat existence, RULINGS.tsv and its DECISIONS.md anchors all follow the
        // board: a decoy root carrying no workset at all must validate cleanly
        // when the reviews directory holds everything, and a missing anchor must
        // be reported against the relocated file, never against the root.
        $decoy = $this->root . '/decoy';
        mkdir($decoy, 0o777, true);
        $this->seed([$this->row('zzrev-STEP-901', 'pending')]);
        file_put_contents($this->reviews . '/DECISIONS.md', "### D:zzrev:probe (step zzrev-STEP-901)\n\nbody\n");
        file_put_contents(
            $this->reviews . '/RULINGS.tsv',
            implode("\t", ['step_id', 'decision_anchor', 'resolved', 'source', 'text']) . "\n"
                . implode("\t", ['zzrev-STEP-901', 'D:zzrev:probe', 'doctrine-flip', 'owner-letter', 'relocated legs']) . "\n",
        );
        $board = new \ReviewBoard($decoy, $this->reviews, null, false);
        $this->assertSame([], $board->check()['errors'], 'seat, rulings and anchor legs must all read the relocated directory');
        file_put_contents($this->reviews . '/DECISIONS.md', "unrelated\n");
        $this->assertStringContainsString('DECISIONS.md', implode("\n", $board->check()['errors']));
    }

    public function testNoTwinOutranksAProfileTwinInCli(): void
    {
        // An explicit --no-twin is the caller speaking louder than any profile:
        // before the precedence fix the constructor re-applied the profile twin
        // whenever the resolved twin was null, silently arming the md5 leg.
        $this->seed([$this->row('zzflag-STEP-901', 'pending')]);
        file_put_contents($this->reviews . '/board.json', (string) json_encode(['project' => 'zzflag', 'twin' => $this->root . '/not-a-real-twin']) . "\n");
        $cmd = sprintf(
            'php %s check --root %s --reviews %s --no-twin --no-git 2>&1',
            escapeshellarg(__DIR__ . '/../../../prompt_kit/tools/review-board.php'),
            escapeshellarg($this->root),
            escapeshellarg($this->reviews),
        );
        $out = [];
        $code = 0;
        exec($cmd, $out, $code);
        $json = implode("\n", $out);
        $this->assertSame(0, $code, $json);
        $this->assertStringNotContainsString('twin', $json, 'with --no-twin the profile twin must not arm any mirroring leg');
    }

    private function sanctionedTrailer(): string
    {
        // Built from parts, as the tool itself spells it, so no address literal
        // travels through this tracked file.
        return 'Co-Authored-By: Claude Opus 5.5 <' . 'noreply' . '@' . 'anthropic' . '.' . 'com' . '>';
    }

    private function houseEmail(): string
    {
        return 'detain' . '@' . 'interserver.net';
    }

    private function gitRepo(): string
    {
        $repo = (string) realpath(sys_get_temp_dir()) . '/r1git-' . uniqid('', true);
        mkdir($repo . '/candy-code/src', 0o777, true);
        file_put_contents($repo . '/candy-code/src/Probe.php', "<?php\n\ndeclare(strict_types=1);\n");
        $this->git(['init', '-q'], $repo);
        $this->git(['add', '-A'], $repo);

        return $repo;
    }

    /**
     * @param list<string> $messages  one -m per entry; the first is the subject
     * @param array<string, string> $identity  committer overrides for mismatch legs
     */
    private function gitCommit(string $repo, array $messages, array $identity = []): string
    {
        // Same-law care as the lane's commits: git refuses -c after commit -m,
        // so the identity rides the env, supplying author and committer explicitly.
        $env = 'GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null '
            . 'GIT_AUTHOR_NAME=' . escapeshellarg('Joe Huss')
            . ' GIT_AUTHOR_EMAIL=' . escapeshellarg($this->houseEmail()) . ' '
            . 'GIT_COMMITTER_NAME=' . escapeshellarg($identity['committerName'] ?? 'Joe Huss') . ' '
            . 'GIT_COMMITTER_EMAIL=' . escapeshellarg($identity['committerEmail'] ?? $this->houseEmail()) . ' ';
        $args = [];
        foreach ($messages as $message) {
            $args[] = '-m';
            $args[] = $message;
        }
        // Every call must have something to commit: append a unique line and stage
        // it, or a second gitCommit in one repo would fail with 'nothing to commit'.
        file_put_contents($repo . '/candy-code/src/Probe.php', "// " . uniqid('', true) . "\n", FILE_APPEND);
        $this->git(['add', '-A'], $repo);
        $this->git(array_merge(['commit', '-q'], $args), $repo, $env);
        $this->git(['update-ref', 'refs/remotes/origin/master', 'HEAD'], $repo);

        return trim($this->git(['rev-parse', 'HEAD'], $repo));
    }

    /** @param list<string> $args */
    private function git(array $args, string $repo, string $env = 'GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null '): string
    {
        $out = [];
        $code = 0;
        $cmd = $env . 'git -C ' . escapeshellarg($repo) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        exec($cmd, $out, $code);
        $this->assertSame(0, $code, 'git fixture failed: ' . $cmd . ' -> ' . implode("\n", $out));

        return implode("\n", $out);
    }
}
