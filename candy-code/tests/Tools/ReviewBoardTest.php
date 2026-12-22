<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentPresetRegistry;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowLinter;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use Symfony\Component\Yaml\Yaml;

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

    /**
     * A row's own locks may overlap each other (a directory beside a file inside
     * it). ready() always accepted such a row, but claim() appended each lock to
     * the batch before checking the next, so the row collided with itself and the
     * whole 50-row claim of wave w1218a (2026-12-18) was refused.
     */
    public function testClaimAcceptsARowWhoseOwnLocksOverlapButNotTwoRowsThatDo(): void
    {
        $this->seed([
            $this->row('a-STEP-01', 'pending', ['locks' => 'candy-code/src/;candy-code/src/Deep.php;candy-code/tests/*;candy-code/tests/DeepTest.php']),
            $this->row('b-STEP-01', 'pending', ['locks' => 'candy-vcr/src/', 'target' => 'candy-vcr']),
            $this->row('c-STEP-01', 'pending', ['locks' => 'candy-vcr/src/Tape.php', 'target' => 'candy-git']),
        ]);
        $board = $this->board();
        $ids = array_column($board->ready(15, true, 'shortest', 'abc123')['items'], 'id');
        $this->assertContains('a-STEP-01', $ids, 'ready picks the self-overlapping row');
        $this->assertSame(['a-STEP-01', 'b-STEP-01'], $board->claim(['a-STEP-01', 'b-STEP-01'], 'abc123', 'orchestrator'), 'claim agrees with ready');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('c-STEP-01 locks candy-vcr/src/Tape.php, which collides with active or same-call lock candy-vcr/src/');
        $board->claim(['c-STEP-01'], 'def456', 'orchestrator');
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

    public function testRejectThenApproveChainBooksDoneOnTheFinalRoundsVerdictsAlone(): void
    {
        // Round 1 is dirty by definition when it rejects; only the round the final
        // adjudication judged may gate the booking.
        $board = $this->board();
        $dirty = ['approve' => false, 'critical' => 1, 'major' => 0, 'minor' => 0, 'nit' => 0];
        $clean = ['approve' => true, 'critical' => 0, 'major' => 0, 'minor' => 0, 'nit' => 0];
        $steps = [
            'impl' => ['status' => 'completed', 'data' => ['landed' => true, 'sha' => 'abc1234', 'notes' => '']],
            'r1s' => ['status' => 'completed', 'data' => $dirty],
            'r1e' => ['status' => 'completed', 'data' => $clean],
            'adj1' => ['status' => 'completed', 'data' => ['approve' => false, 'cure_brief' => 'cure the critical']],
            'fix1' => ['status' => 'completed', 'data' => ['landed' => true, 'sha' => 'def5678', 'notes' => '']],
            'r2s' => ['status' => 'completed', 'data' => $clean],
            'r2e' => ['status' => 'completed', 'data' => $clean],
            'adj2' => ['status' => 'completed', 'data' => ['approve' => true, 'cure_brief' => '']],
        ];
        $outcome = $board->judgeItem('a-STEP-01', $steps, 0, 20, '');
        $this->assertSame('done', $outcome['status'], $outcome['why']);
        $this->assertSame(2, $outcome['round']);
        $fixRound = [
            'fix' => ['status' => 'completed', 'data' => ['landed' => true, 'sha' => 'abc1234', 'notes' => '']],
            'rs' => ['status' => 'completed', 'data' => $clean],
            're' => ['status' => 'completed', 'data' => $clean],
            'adj' => ['status' => 'completed', 'data' => ['approve' => true, 'cure_brief' => '']],
        ];
        $this->assertSame('done', $board->judgeItem('a-STEP-01', $fixRound, 3, 20, '')['status'], 'the fix-round shape reads rs + re');
        $fixRound['re']['data'] = $dirty;
        $this->assertSame('review', $board->judgeItem('a-STEP-01', $fixRound, 3, 20, '')['status'], 'a dirty final half still gates');
    }

    public function testApprovalWithAMissingReviewerHalfStaysInReview(): void
    {
        $board = $this->board();
        $clean = ['approve' => true, 'critical' => 0, 'major' => 0, 'minor' => 0, 'nit' => 0];
        $steps = [
            'impl' => ['status' => 'completed', 'data' => ['landed' => true, 'sha' => 'abc1234', 'notes' => '']],
            'r1s' => ['status' => 'failed'],
            'r1e' => ['status' => 'completed', 'data' => $clean],
            'adj1' => ['status' => 'completed', 'data' => ['approve' => true, 'cure_brief' => '']],
        ];
        $outcome = $board->judgeItem('a-STEP-01', $steps, 0, 20, '');
        $this->assertSame('review', $outcome['status'], 'one surviving half is not both halves');
        $this->assertStringContainsString('r1s', $outcome['why']);
    }

    public function testRulingsReleaseASkippedPrereqOnlyByItsWholeId(): void
    {
        $this->seed([
            $this->row('x-STEP-11', 'skipped'),
            $this->row('x-STEP-02', 'pending', ['prereqs' => 'x-STEP-11']),
        ]);
        $header = implode("\t", ['step_id', 'decision_anchor', 'resolved', 'source', 'text']);
        file_put_contents($this->reviews . '/RULINGS.tsv', $header . "\n" . implode("\t", ['x-STEP-02', '-', 'ok', 'owner-letter', 'skipping x-STEP-111 is fine']) . "\n");
        $this->assertSame(0, $this->board()->ready(15, true, 'shortest', 'abc123')['census']['eligible'], 'a ruling on x-STEP-111 says nothing about x-STEP-11');
        file_put_contents($this->reviews . '/RULINGS.tsv', $header . "\n" . implode("\t", ['x-STEP-02', '-', 'ok', 'owner-letter', 'skipping x-STEP-11, is fine']) . "\n");
        $this->assertSame(1, $this->board()->ready(15, true, 'shortest', 'abc123')['census']['eligible']);
    }

    public function testPrereqRulingsReleaseASkippedEdgeTheyLeaveOut(): void
    {
        $this->seed([
            $this->row('x-STEP-01', 'done'),
            $this->row('x-STEP-11', 'skipped'),
            $this->row('x-STEP-02', 'pending', ['prereqs' => 'x-STEP-01;x-STEP-11']),
        ]);
        $header = implode("\t", ['step_id', 'prereqs', 'soft_prereqs', 'reason']) . "\n";
        file_put_contents($this->reviews . '/PREREQ-RULINGS.tsv', $header . implode("\t", ['x-STEP-02', 'x-STEP-01;x-STEP-11', '-', 'both edges stand']) . "\n");
        $this->assertSame(0, $this->board()->ready(15, true, 'shortest', 'abc123')['census']['eligible'], 'a ruling that keeps the edge does not release it');
        file_put_contents($this->reviews . '/PREREQ-RULINGS.tsv', $header . implode("\t", ['x-STEP-02', 'x-STEP-01', '-', 'x-STEP-11 is waived']) . "\n");
        $board = $this->board();
        $this->assertSame(1, $board->ready(15, true, 'shortest', 'abc123')['census']['eligible'], 'a ruled edge set that omits the skipped prereq releases it');
        $this->assertStringNotContainsString('skipped without a ruling', implode("\n", $board->check()['warnings']));
    }

    public function testReleaseNeverSendsALandedRowBackToTheImplementer(): void
    {
        $this->seed([
            $this->row('a-STEP-01', 'review', ['run_id' => 'abc123', 'owner' => 'lane']),
            $this->row('b-STEP-01', 'review', ['run_id' => 'abc123', 'owner' => 'lane', 'target' => 'candy-vcr']),
            $this->row('c-STEP-01', 'running', ['run_id' => 'abc123', 'owner' => 'lane', 'target' => 'candy-kv']),
        ]);
        $board = $this->board();
        $board->ledger('a-STEP-01', ['event' => 'book', 'sha' => 'abc1234']);
        $board->ledger('b-STEP-01', ['event' => 'book', 'sha' => 'abc1234', 'cure' => 'tighten the guard']);
        $out = $board->release('abc123', 'run died');
        $this->assertSame(['a-STEP-01'], $out['held']);
        $this->assertSame(['b-STEP-01', 'c-STEP-01'], $out['released']);
        $rows = $board->readBoard();
        $this->assertSame(['review', 'abc123'], [$rows[0]['status'], $rows[0]['run_id']], 'a landed row with no cure waits for the orchestrator, still owned');
        $this->assertSame(['fix', '-'], [$rows[1]['status'], $rows[1]['run_id']], 'a landed row with a cure goes to a fixer');
        $this->assertSame(['pending', '-'], [$rows[2]['status'], $rows[2]['run_id']], 'a row with no landing re-dispatches');
        $this->assertSame([], array_filter($board->check()['errors'], static fn (string $e): bool => str_contains($e, 'no run_id')));
    }

    public function testSetRefusesToMakeARunlessActiveRow(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending')]);
        $board = $this->board();
        foreach (['running', 'review'] as $status) {
            $caught = null;
            try {
                $board->set('a-STEP-01', $status, 'manual');
            } catch (RuntimeException $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught, "set to $status without a run must be refused");
            $this->assertStringContainsString('--run', $caught->getMessage());
        }
        $this->assertSame('pending', $board->readBoard()[0]['status'], 'a refused set writes nothing');
        $board->set('a-STEP-01', 'review', 'manual', null, '', '', 'abc123');
        $this->assertSame([], $board->check()['errors']);
        $this->assertSame('abc123', $board->readBoard()[0]['run_id']);
    }

    public function testCheckWarnsOnALockLessRowWhoseSeatNamesRepoFilesUntilALocksNoneRuling(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending'), $this->row('a-STEP-02', 'pending')]);
        file_put_contents($this->root . '/candy-code/src/Thing.php', "x\n");
        file_put_contents($this->reviews . '/seats/a-STEP-01.md', "### a-STEP-01\n\n- What: edit `candy-code/src/Thing.php` and its pin\n");
        file_put_contents($this->reviews . '/seats/a-STEP-02.md', "### a-STEP-02\n\n- What: rule on a policy, no files\n");
        $board = $this->board();
        $warnings = implode("\n", $board->check()['warnings']);
        $this->assertStringContainsString('a-STEP-01 has no locks but its seat names candy-code/src/Thing.php', $warnings);
        $this->assertStringNotContainsString('a-STEP-02', $warnings, 'a seat that names no repo path needs no locks');
        $board->ledger('a-STEP-01', ['event' => \ReviewBoard::LOCKS_NONE_EVENT, 'text' => 'read-only probe']);
        $this->assertStringNotContainsString('a-STEP-01', implode("\n", $board->check()['warnings']));
    }

    public function testRelockDerivesLocksFromTheSeatBodyWhenTheAnnotationNamesNone(): void
    {
        mkdir($this->root . '/candy-code/bin', 0o777, true);
        foreach (['src/Thing.php', 'src/Other.php', 'bin/tool'] as $file) {
            file_put_contents($this->root . '/candy-code/' . $file, "x\n");
        }
        $this->seed([
            $this->row('a-STEP-01', 'pending'),
            $this->row('a-STEP-02', 'pending'),
            $this->row('a-STEP-03', 'pending'),
            $this->row('a-STEP-04', 'done', ['seat_file' => 'seats/a-STEP-04.md']),
        ]);
        $annotation = static fn (string $id, string $locks): string => "### $id\n- annotation id X | covers y | bucket MM | est 10 min | prereqs — | locks $locks\n\n";
        file_put_contents($this->reviews . '/seats/a-STEP-01.md', $annotation('a-STEP-01', '—.') . "- Locks: `src/Thing.php` (shared with S2), gen:candy-code-api\n- File(s): src/Other.php\n");
        file_put_contents($this->reviews . '/seats/a-STEP-02.md', $annotation('a-STEP-02', '—') . "- **File(s):** src/Other.php:12-30, src/ (new pin), src/Missing.php\n");
        file_put_contents($this->reviews . '/seats/a-STEP-03.md', $annotation('a-STEP-03', 'candy-code/bin/tool:488-489; prose with Store::x() inside'));
        file_put_contents($this->reviews . '/seats/a-STEP-04.md', $annotation('a-STEP-04', '—') . "- Locks: src/Thing.php\n");
        $board = $this->board();
        $out = $board->relock(false);
        $rows = $board->readBoard();
        $this->assertSame('@gen-docs:candy-code;candy-code/src/Thing.php', $rows[0]['locks'], 'the body Locks: line wins over File(s), tags included');
        $this->assertSame('candy-code/src/Other.php', $rows[1]['locks'], 'File(s) lines lock existing files only, never a bare directory');
        $this->assertSame('candy-code/bin/tool', $rows[2]['locks'], 'a line range on an extensionless file is a location, not a reason to drop the path');
        $this->assertSame('-', $rows[3]['locks'], 'a finished row is not re-derived');
        $sources = array_column($out['changed'], 'source', 'id');
        $this->assertSame(['a-STEP-01' => 'seat-body-locks', 'a-STEP-02' => 'seat-body-files', 'a-STEP-03' => 'annotation'], $sources);
        $version = (new \PlanParser($this->root))->normalizeLocks('10.0.8', 'candy-code');
        $this->assertSame([[], ['10.0.8']], [$version['locks'], $version['dropped']], 'a version number is not a file to lock');
    }

    public function testCheckReadsTheTwinCopyOfTheProfilesBoardFile(): void
    {
        $twin = $this->root . '/twin';
        mkdir($twin, 0o777, true);
        mkdir($this->reviews . '/queue', 0o777, true);
        $board = new \ReviewBoard($this->root, $this->reviews, $twin, false, ['board_file' => 'queue/v2.tsv']);
        $board->writeBoard([$this->row('a-STEP-01', 'pending')], 'seed');
        $this->assertFileExists($twin . '/queue/v2.tsv');
        $this->assertSame([], $board->check()['errors'], 'the twin leg must compare the file the profile names');
    }

    public function testTheBuiltInTwinIsNeverArmedForAScratchBoard(): void
    {
        // Read-only on purpose: `check` only compares md5s, so even a regression
        // cannot write a probe row into the real forensics twin from this test.
        $this->seed([$this->row('zzscr-STEP-901', 'pending')]);
        $cmd = sprintf(
            'php %s check --root %s --reviews %s --no-git 2>&1',
            escapeshellarg(__DIR__ . '/../../../prompt_kit/tools/review-board.php'),
            escapeshellarg($this->root),
            escapeshellarg($this->reviews),
        );
        $out = [];
        $code = 0;
        exec($cmd, $out, $code);
        $text = implode("\n", $out);
        $this->assertSame(0, $code, $text);
        // "for it" on a host that has the twin directory, "for this run" on one that has not.
        $this->assertStringContainsString('mirroring is off for ', $text);
        $this->assertStringNotContainsString('twin board', $text);
    }

    public function testTheForensicsTwinIsDisarmedForEveryBoardButTheLiveOne(): void
    {
        $board = new \ReviewBoard($this->root, $this->reviews, \ReviewBoard::FORENSICS_TWIN, false);
        $this->assertNotSame('', $board->twinNote, 'even an explicit twin argument cannot point a scratch board at the forensics twin');
        $other = $this->root . '/twin';
        mkdir($other, 0o777, true);
        $this->assertSame('', (new \ReviewBoard($this->root, $this->reviews, $other, false))->twinNote, 'any other twin stays armed');
    }

    /** @return array<string, array{0: bool}> */
    public static function scratchTwinShapes(): array
    {
        return ['a copied script, no flags' => [false], 'a copied board.json naming the forensics twin' => [true]];
    }

    #[DataProvider('scratchTwinShapes')]
    public function testACopiedToolOrProfileNeverArmsTheForensicsTwin(bool $profileNamesTwin): void
    {
        // Read-only on purpose: `check` only compares md5s, so even a regression
        // cannot write a probe row into the real forensics twin from this test.
        mkdir($this->root . '/prompt_kit/tools', 0o777, true);
        copy(__DIR__ . '/../../../prompt_kit/tools/review-board.php', $this->root . '/prompt_kit/tools/review-board.php');
        $this->seed([$this->row('zzcopy-STEP-901', 'pending')]);
        if ($profileNamesTwin) {
            file_put_contents($this->reviews . '/board.json', (string) json_encode(['twin' => \ReviewBoard::FORENSICS_TWIN]));
        }
        $out = [];
        $code = 0;
        exec(sprintf('php %s check --no-git 2>&1', escapeshellarg($this->root . '/prompt_kit/tools/review-board.php')), $out, $code);
        $text = implode("\n", $out);
        $this->assertSame(0, $code, $text);
        $this->assertStringContainsString('mirroring is off for ', $text);
        $this->assertStringNotContainsString('twin board', $text);
    }

    public function testReleaseHoldsARowWhoseLandingIsOnMasterEvenIfItFailedDiskVerify(): void
    {
        $repo = $this->gitRepo();
        $foreign = $this->gitCommit($repo, ['probe: landing with a body', 'free-form body text']);
        $this->seed([
            $this->row('a-STEP-01', 'running', ['run_id' => 'abc123', 'owner' => 'lane']),
            $this->row('b-STEP-01', 'running', ['run_id' => 'abc123', 'owner' => 'lane', 'target' => 'candy-vcr']),
            $this->row('c-STEP-01', 'running', ['run_id' => 'abc123', 'owner' => 'lane', 'target' => 'candy-kv']),
        ]);
        // b-STEP-01's chain died after its push: only master knows. c-STEP-011's commit
        // must not count for c-STEP-01.
        $this->gitCommit($repo, ['b-STEP-01: guard the input']);
        $this->gitCommit($repo, ['c-STEP-011: unrelated step']);
        $board = new \ReviewBoard($repo, $this->reviews, null, true);
        $capture = $this->root . '/drive.txt';
        file_put_contents($capture, (string) json_encode(['items' => [[
            'key' => 'a-STEP-01',
            'steps' => ['impl' => ['status' => 'completed', 'data' => ['landed' => true, 'phantom' => false, 'sha' => $foreign, 'notes' => '']]],
        ]]]));
        $booked = $board->bookCapture($capture, 'abc123', null, null, 20);
        $this->assertStringContainsString('disk-verify failed', $booked['review'][0]['why']);
        $out = $board->release('abc123', 'run died');
        $this->assertSame(['a-STEP-01', 'b-STEP-01'], $out['held'], 'a landing on master is never re-implemented, verified or not');
        $this->assertSame(['c-STEP-01'], $out['released']);
        $this->assertSame('pending', $board->readBoard()[2]['status']);
    }

    public function testRelockKeepsTheGenDocsTagALocksLineDeclares(): void
    {
        file_put_contents($this->root . '/candy-code/src/Other.php', "x\n");
        $this->seed([$this->row('a-STEP-01', 'pending'), $this->row('a-STEP-02', 'pending')]);
        $annotation = static fn (string $id): string => "### $id\n- annotation id X | covers y | bucket MM | est 10 min | prereqs — | locks —\n\n";
        file_put_contents($this->reviews . '/seats/a-STEP-01.md', $annotation('a-STEP-01') . "- Locks: Terminal.php (moved) · shared: GENAPI\n- File(s): src/Other.php:10\n");
        file_put_contents($this->reviews . '/seats/a-STEP-02.md', $annotation('a-STEP-02') . "- Locks: `gen:candy-code-api`\n");
        $board = $this->board();
        $board->relock(false);
        $rows = $board->readBoard();
        $this->assertSame('@gen-docs:candy-code;candy-code/src/Other.php', $rows[0]['locks'], 'a Locks: tag rides along with File(s) paths');
        $this->assertSame('@gen-docs:candy-code', $rows[1]['locks'], 'a lone tag is still a lock');
    }

    public function testCheckResolvesPackageRelativeSeatPathsAndIgnoresNamesThatAreNotFiles(): void
    {
        file_put_contents($this->root . '/candy-code/src/Thing.php', "x\n");
        $this->seed([$this->row('a-STEP-01', 'pending'), $this->row('a-STEP-02', 'pending')]);
        file_put_contents($this->reviews . '/seats/a-STEP-01.md', "### a-STEP-01\n\n- Affected: src/Thing.php :40-52\n");
        file_put_contents($this->reviews . '/seats/a-STEP-02.md', "### a-STEP-02\n\n- Release: download candy-code/latest and the v1.2.3/asset\n");
        $warnings = implode("\n", $this->board()->check()['warnings']);
        $this->assertStringContainsString('a-STEP-01 has no locks but its seat names candy-code/src/Thing.php', $warnings);
        $this->assertStringNotContainsString('a-STEP-02', $warnings, 'a release asset name is not a repo file');
    }

    public function testSweepRefusesWhileARowOfTheRunIsStillRunning(): void
    {
        $this->seed([$this->row('a-STEP-01', 'running', ['run_id' => 'abc123', 'owner' => 'lane'])]);
        $board = $this->board();
        $caught = null;
        try {
            $board->sweep('abc123', false, false);
        } catch (RuntimeException $e) {
            $caught = $e;
        }
        $this->assertNotNull($caught, 'a lane whose row is still running may be mid-flight');
        $this->assertStringContainsString('a-STEP-01', $caught->getMessage());
        $board->set('a-STEP-01', 'fix', 'booked', null, 'cure it');
        $this->assertSame('abc123', $board->sweep('abc123', false, false)['run'], 'once booked, the run sweeps');
    }

    public function testInWorkflowSweepIgnoresItsOwnWorkflowButNotAStrangersRun(): void
    {
        $run = 'zzsw' . random_int(100000, 999999);
        $script = __DIR__ . '/../../../prompt_kit/tools/review-board.php';
        $sweep = sprintf('php %s sweep --run %s --root %s --reviews %s --no-twin --no-git', escapeshellarg($script), $run, escapeshellarg($this->root), escapeshellarg($this->reviews));
        $this->seed([$this->row('a-STEP-01', 'pending')]);
        // A stranger carrying the label: a live run this sweep must not touch. It lives
        // exactly as long as this test holds its stdin open, and its "ready" line proves
        // the exec (and so its final argv) happened before the probe looks.
        $stranger = proc_open(['php', '-r', 'echo "ready\n"; fgets(STDIN);', 'workflow', 'run=' . $run], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($stranger);
        try {
            $this->assertSame("ready\n", fgets($pipes[1]));
            $this->assertTrue(\ReviewBoard::runIsLive($run, true), 'a non-ancestor carrying the label is live');
            exec($sweep . ' 2>&1', $out, $code);
            $this->assertSame(1, $code, 'the sweep refuses while a stranger carries the run');
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($stranger);
        }
        // The in-workflow shape: the sweep is a descendant of the process carrying the
        // label. The trailing `; exit` keeps bash from exec-ing php in its own place.
        $out = [];
        exec('bash -c ' . escapeshellarg($sweep . '; exit $?') . ' workflow run=' . $run . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    /** @return array<string, array{0: string, 1: string, 2: list<string>}> */
    public static function pipelineWorkflows(): array
    {
        return [
            'drive-wave' => ['drive-wave', 'drive', ['impl', 'verify', 'r1s', 'r1e', 'adj1']],
            'fix-round' => ['fix-round', 'round', ['fix', 'rs', 're', 'adj']],
        ];
    }

    /**
     * The pipeline launches through the Workflow tool in the background, which puts
     * no wall-clock bound on a run (the 21,600 s ceiling is Bash background shells
     * only). Waves are wider than the owner's 15 lanes (ruling 2026-12-18), so items
     * queue for a slot, and a stage budget, being shared by every item chain with
     * queue time counted, would cut late items off and stop the run before `book`.
     * So: no stage budget, the map's rolling window is the run's width, and every
     * step and every tail stage is bounded by its own timeout instead.
     * drive-wave carries round 1 only; every later round is a fix-round launch.
     *
     * @param list<string> $steps
     */
    #[DataProvider('pipelineWorkflows')]
    public function testPipelineWorkflowLintsCleanAndBoundsEveryStepByItsOwnTimeout(string $name, string $stage, array $steps): void
    {
        $path = __DIR__ . '/../../../.candy-code/workflows/' . $name . '.yaml';
        $yaml = (string) file_get_contents($path);
        $plan = (new WorkflowRegistry($this->root . '/wf'))->fromYamlString($yaml, $path, $name);
        // Each preset the pipeline names must ship as a repo agent file; the lint then
        // resolves exactly those (no directory walk: only the named files are read).
        $presets = ['rp-implementer', 'rp-reviewer-static', 'rp-reviewer-exec', 'rp-adjudicator', 'rp-fixer'];
        foreach ($presets as $preset) {
            $this->assertFileExists(__DIR__ . '/../../../.candy-code/agents/' . $preset . '.md');
        }
        // Every launch merges the presets into the plan before it is checked, so do it here too.
        $registry = new AgentPresetRegistry([__DIR__ . '/../../../.candy-code/agents']);
        $engine = new WorkflowEngine(new WorkflowRegistry($this->root . '/wf'), new AgentWorkerPool());
        $engine->setAgentRoster(array_map(static fn (string $preset): Agent => Agent::fromPreset($registry->load($preset), 'echo', 'm'), $presets));
        $seen = $engine->lintView($plan);
        $this->assertNotEquals($plan, $seen, 'the presets are merged');
        $lint = WorkflowLinter::lint($seen, ['run' => 'rp1'], null, null, $presets);
        $this->assertSame('', trim($lint->hasFindings() ? $lint->renderFindings() : ''), "$name lints clean with nothing but its label");
        $this->assertNull($plan->maxTokens, "$name: a run has no token ceiling its owner did not name");

        $doc = Yaml::parse($yaml);
        $map = array_values(array_filter($doc['stages'], static fn (array $s): bool => $s['name'] === $stage))[0];
        $this->assertSame($steps, array_column($map['steps'], 'name'));
        $this->assertArrayNotHasKey('timeout', $doc['config'], "$name: a shared stage budget counts queue time and would cut off items waiting for a lane");
        $this->assertSame(15, $doc['config']['maxConcurrent'], "$name: the owner's ruling is 15 lanes in flight");
        $this->assertSame($doc['config']['maxConcurrent'], $map['from']['chunk'], "$name: the rolling window is the run's width");
        foreach ($map['steps'] as $step) {
            $this->assertIsInt($step['timeout'] ?? null, "$name: step {$step['name']} must carry its own timeout");
            $this->assertGreaterThan(0, $step['timeout']);
        }
        foreach ($doc['stages'] as $other) {
            if ($other['name'] !== $stage) {
                $this->assertIsInt($other['timeout'] ?? null, "$name: stage {$other['name']} must carry its own timeout");
            }
        }
    }

    public function testARoundOneRejectionIsHandedToTheNextFixRound(): void
    {
        $this->seed([$this->row('a-STEP-01', 'running', ['run_id' => 'abc123', 'owner' => 'orchestrator'])]);
        $verdict = static fn (int $critical): array => ['approve' => $critical === 0, 'critical' => $critical, 'major' => 0, 'minor' => 0, 'nit' => 0, 'findings' => ''];
        $capture = $this->root . '/drive.txt';
        file_put_contents($capture, "[output captured to {$capture}]\n" . json_encode(['items' => [[
            'key' => 'a-STEP-01',
            'steps' => [
                'impl' => ['status' => 'completed', 'data' => ['landed' => true, 'phantom' => false, 'sha' => 'abc1234', 'notes' => '']],
                'verify' => ['status' => 'skipped'],
                'r1s' => ['status' => 'completed', 'data' => $verdict(1)],
                'r1e' => ['status' => 'completed', 'data' => $verdict(0)],
                'adj1' => ['status' => 'completed', 'data' => ['approve' => false, 'cure_brief' => 'guard the empty input']],
            ],
        ]]]));
        $board = $this->board();
        $booked = $board->bookCapture($capture, 'abc123', null, null, 20);
        $this->assertSame('a-STEP-01', $booked['fix'][0]['id']);
        $row = $board->readBoard()[0];
        $this->assertSame(['fix', '1', '-', '-'], [$row['status'], $row['round'], $row['run_id'], $row['owner']], 'unowned fix at round 1: exactly what next-round dispatches');
        $this->assertSame([], $board->check()['errors']);
        $next = $board->nextRound(15, 20, 'fx1');
        $this->assertSame([], $next['exhausted']);
        $this->assertSame('a-STEP-01', $next['items'][0]['id']);
        $this->assertSame('guard the empty input', $next['items'][0]['cure_brief']);
        $this->assertSame('abc1234', $next['items'][0]['landing']);
        $this->assertSame(['a-STEP-01'], $board->claim(['a-STEP-01'], 'fx1', 'orchestrator'), 'the fix-round can claim it');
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

    public function testASeatAmendmentRowClosesWithoutASha(): void
    {
        // The runbook closes seat:<id> rows with `set --status done`: the amendment is an
        // edit to the gitignored seat file, so there is no commit for --sha to name.
        $this->seed([$this->row('seat:a-STEP-01', 'pending', ['seat_file' => 'seats/a-STEP-01.md'])]);
        file_put_contents($this->reviews . '/seats/a-STEP-01.md', "### a-STEP-01\n");
        $out = $this->board()->set('seat:a-STEP-01', 'done', 'seat amended');
        $this->assertSame('done', $out['to']);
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
        $first = $board->set('a-STEP-01', 'running', 'first lock-taking call', null, '', '', 'abc123');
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

    /** @return array{0: int, 1: string, 2: string} exit status, stdout, stderr */
    private function rb(string ...$args): array
    {
        $command = ['php', __DIR__ . '/../../../prompt_kit/tools/review-board.php', ...$args, '--root', $this->root, '--reviews', $this->reviews, '--no-twin', '--no-git'];
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->root . '/out', 'w'], 2 => ['file', $this->root . '/err', 'w']], $pipes);
        $this->assertIsResource($process);
        $exit = proc_close($process);

        return [$exit, (string) file_get_contents($this->root . '/out'), (string) file_get_contents($this->root . '/err')];
    }

    /** @return list<string> */
    private static function ids(string $json): array
    {
        return array_column(json_decode($json, true)['items'], 'id');
    }

    /** @return array<string, string> */
    private function statuses(): array
    {
        return array_column($this->board()->readBoard(), 'status', 'step_id');
    }

    /** @param array<string, array<string, mixed>> $steps by row id */
    private function capture(array $steps): string
    {
        $items = array_map(static fn (string $id, array $s): array => ['key' => $id, 'steps' => array_map(static fn (array $data): array => ['status' => 'completed', 'data' => $data], $s)], array_keys($steps), $steps);
        file_put_contents($this->root . '/capture.txt', json_encode(['items' => $items]));

        return $this->root . '/capture.txt';
    }

    public function testStartClaimsTheNextRowsAndAnswersTheSameWhenCalledAgain(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending'), $this->row('b-STEP-01', 'pending', ['target' => 'candy-vcr', 'est_min' => '5']), $this->row('c-STEP-01', 'fix', ['target' => 'candy-git'])]);
        [$exit, $said] = $this->rb('start', '--run', 'rp1', '--owner', 'plan-1');
        $this->assertSame([0, ['b-STEP-01', 'a-STEP-01']], [$exit, self::ids($said)]);
        $this->assertSame(['a-STEP-01' => 'running', 'b-STEP-01' => 'running', 'c-STEP-01' => 'fix'], $this->statuses());

        [$exit, $again] = $this->rb('start', '--run', 'rp1', '--owner', 'plan-1');
        $this->assertSame([0, json_decode($said, true)['items']], [$exit, json_decode($again, true)['items']], 'a resumed run keeps its ID and gets its rows');

        [$exit, $said, $why] = $this->rb('start', '--run', 'rp2', '--owner', 'plan-2');
        $this->assertSame([1, ''], [$exit, $said], 'nothing to do is no success');
        $this->assertStringContainsString('no row is ready', $why);
    }

    public function testALabelBelongsToTheFirstWorkflowRunThatStartsWithIt(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending')]);
        $this->assertSame(0, $this->rb('start', '--run', 'rp1', '--owner', 'plan-1')[0]);
        foreach ([['--owner', 'plan-2'], []] as $other) {
            [$exit, $said, $why] = $this->rb('start', '--run', 'rp1', ...$other);
            $this->assertSame([1, ''], [$exit, $said]);
            $this->assertStringContainsString('belong to workflow run plan-1', $why);
        }
        $this->assertSame(0, $this->rb('release', '--run', 'rp1')[0]);
        $this->assertSame(0, $this->rb('start', '--run', 'rp1', '--owner', 'plan-2')[0], 'a run that was given up holds nothing');
    }

    public function testOfTwoWorkflowRunsThatStartAtOnceOneGetsTheRows(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending'), $this->row('b-STEP-01', 'pending', ['target' => 'candy-vcr'])]);
        $started = [];
        foreach (['plan-1', 'plan-2', 'plan-3'] as $owner) {
            $command = ['php', __DIR__ . '/../../../prompt_kit/tools/review-board.php', 'start', '--run', 'rp1', '--owner', $owner, '--root', $this->root, '--reviews', $this->reviews, '--no-twin', '--no-git'];
            $started[] = proc_open($command, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        }
        $exits = array_map(static fn ($process): int => proc_close($process), $started);
        sort($exits);
        $this->assertSame([0, 1, 1], $exits);
        $this->assertCount(1, array_unique(array_column($this->board()->readBoard(), 'owner')));
    }

    public function testStartTakesOverRowsClaimedByHand(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending', ['round' => '1']), $this->row('b-STEP-01', 'pending', ['target' => 'candy-vcr'])]);
        $this->assertSame(0, $this->rb('claim', 'a-STEP-01', '--run', 'rp1')[0]);
        [$exit, $said] = $this->rb('start', '--run', 'rp1', '--owner', 'plan-1');
        $this->assertSame([0, ['a-STEP-01']], [$exit, self::ids($said)], 'the rows picked by hand and no others, whatever their round');
        $this->assertSame(1, $this->rb('start', '--run', 'rp1', '--owner', 'plan-2')[0], 'and then they are taken');
        $this->assertStringContainsString('it is for drive-wave', $this->rb('start', '--run', 'rp1', '--owner', 'plan-1', '--fix')[2]);
    }

    public function testStartFixTakesTheRowsThatWaitForAFixRoundWithTheirCure(): void
    {
        $this->seed([$this->row('a-STEP-01', 'fix', ['round' => '1', 'locks' => 'candy-code/src/']), $this->row('b-STEP-01', 'fix', ['round' => '1', 'target' => 'candy-vcr', 'locks' => 'candy-code/src/A.php']), $this->row('c-STEP-01', 'pending', ['target' => 'candy-git'])]);
        foreach (['a-STEP-01', 'b-STEP-01'] as $id) {
            $this->board()->ledger($id, ['event' => 'book', 'run' => 'rp0', 'cure' => "mend {$id}"]);
        }
        foreach ([1, 2] as $_) {
            [$exit, $said] = $this->rb('start', '--fix', '--run', 'rp1', '--owner', 'plan-1');
            $this->assertSame([0, ['a-STEP-01']], [$exit, self::ids($said)], 'the second waits for the lock of the first');
            $this->assertSame('mend a-STEP-01', json_decode($said, true)['items'][0]['cure_brief']);
        }
        $this->assertStringContainsString('it is for fix-round', $this->rb('start', '--run', 'rp1', '--owner', 'plan-1')[2]);
    }

    public function testABookingThatBookedNothingFails(): void
    {
        $this->seed([$this->row('a-STEP-01', 'running', ['run_id' => 'rp1', 'owner' => 'lane'])]);
        $clean = ['approve' => true, 'critical' => 0, 'major' => 0, 'minor' => 0, 'nit' => 0, 'findings' => ''];
        $capture = $this->capture(['a-STEP-01' => ['impl' => ['landed' => true, 'phantom' => false, 'sha' => 'abc1234', 'notes' => ''], 'r1s' => $clean, 'r1e' => $clean, 'adj1' => ['approve' => true, 'cure_brief' => '']]]);

        [$exit, , $why] = $this->rb('book', '--from-capture', $capture, '--run', 'rp2');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('no row was booked, 1 skipped: row is owned by run rp1, not rp2', $why);

        $this->assertSame(0, $this->rb('book', '--from-capture', $capture, '--run', 'rp1')[0]);
        $this->assertSame(['a-STEP-01' => 'done'], $this->statuses());
        [$exit, $said] = $this->rb('book', '--from-capture', $capture, '--run', 'rp1');
        $this->assertSame([0, true], [$exit, json_decode($said, true)['skipped'][0]['already']], 'a repeated booking, say by a resume, is no failure');

        [$exit, , $why] = $this->rb('book', '--from-capture', $this->capture([]), '--run', 'rp1');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('the capture has no items', $why);
    }

    public function testALandingOfARowTheRunLostIsNotCalledBooked(): void
    {
        $this->seed([$this->row('a-STEP-01', 'running', ['run_id' => 'rp2', 'owner' => 'lane'])]);
        foreach (['claim', 'book', 'claim', 'release'] as $event) {
            $this->board()->ledger('a-STEP-01', ['event' => $event, 'run' => 'rp1']);
        }
        $capture = $this->capture(['a-STEP-01' => ['impl' => ['landed' => true, 'phantom' => false, 'sha' => 'abc1234', 'notes' => '']]]);
        [$exit, $said] = $this->rb('book', '--from-capture', $capture, '--run', 'rp1');
        $this->assertSame(1, $exit);
        $this->assertArrayNotHasKey('already', json_decode($said, true)['skipped'][0]);
    }

    public function testAHeldRowIsKeptOutUntilItIsLetGo(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending'), $this->row('seat:b-STEP-01', 'pending', ['target' => 'candy-vcr', 'seat_file' => '-']), $this->row('b-STEP-01', 'pending', ['target' => 'candy-vcr'])]);
        $this->assertSame(0, $this->rb('hold', 'a-STEP-01', '--reason', 'waits for the owner')[0]);
        $this->assertSame(0, $this->rb('hold', 'seat:b-STEP-01', '--reason', 'the seat only')[0]);
        $ready = json_decode($this->rb('ready', '--run', 'rp1')[1], true);
        $this->assertSame(['b-STEP-01'], array_column($ready['items'], 'id'), 'a hold on a seat amendment does not hold its step');
        $this->assertSame([['id' => 'a-STEP-01', 'reason' => 'waits for the owner']], $ready['held']);
        $this->assertStringContainsString('a-STEP-01 is held: waits for the owner', $this->rb('claim', 'a-STEP-01', '--run', 'rp1')[2]);

        $this->assertSame(0, $this->rb('unhold', 'a-STEP-01', '--reason', 'he said yes')[0]);
        $this->assertSame(1, $this->rb('unhold', 'a-STEP-01', '--reason', 'again')[0]);
        $this->assertContains('a-STEP-01', self::ids($this->rb('ready', '--run', 'rp1')[1]));
    }

    public function testPrereqsChangesWhatARowWaitsForAndRefusesWhatWouldStopTheBoard(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending'), $this->row('b-STEP-01', 'pending', ['target' => 'candy-vcr'])]);
        mkdir($this->reviews . '/follow-on');
        file_put_contents($this->reviews . '/follow-on/z.md', "### z-STEP-09\n");
        $this->assertSame(0, $this->rb('prereqs', 'b-STEP-01', '--add', 'a-STEP-01', '--reason', 'needs it')[0]);
        $this->assertSame(['a-STEP-01'], self::ids($this->rb('ready', '--run', 'rp1')[1]));
        foreach ([['a-STEP-01', 'b-STEP-01', 'cycle'], ['a-STEP-01', 'a-STEP-01', 'the row itself'], ['a-STEP-01', 'z-STEP-09', 'no board row'], ['a-STEP-01', 'follow-on:z-STEP-09', 'run `promote z-STEP-09`']] as [$id, $add, $why]) {
            [$exit, , $said] = $this->rb('prereqs', $id, '--add', $add, '--reason', 'x');
            $this->assertSame(1, $exit, $add);
            $this->assertStringContainsString($why, $said);
        }
        $this->assertSame([], $this->board()->check()['errors']);
        $this->assertSame(1, $this->rb('prereqs', 'b-STEP-01', '--drop', 'a-STEP-01')[0], 'a change needs a reason');
        $this->assertSame(0, $this->rb('prereqs', 'b-STEP-01', '--drop', 'a-STEP-01', '--reason', 'no longer')[0]);
        $this->assertCount(2, self::ids($this->rb('ready', '--run', 'rp1')[1]));
    }

    public function testTheProfileLetsRowsOfOneTargetRunTogetherWhenTheirLocksAllowIt(): void
    {
        $this->seed([
            $this->row('a-STEP-01', 'pending', ['locks' => 'candy-code/src/A.php']),
            $this->row('a-STEP-02', 'pending', ['locks' => 'candy-code/src/B.php']),
            $this->row('a-STEP-03', 'pending', ['locks' => 'candy-code/src/A.php']),
            $this->row('a-STEP-04', 'pending'),
        ]);
        $ids = fn (string ...$more): array => self::ids($this->rb('ready', '--run', 'rp1', ...$more)[1]);
        $this->assertSame(['a-STEP-01'], $ids());
        $this->assertSame(['a-STEP-01', 'a-STEP-02', 'a-STEP-04'], $ids('--many-per-target'), 'who writes the option answers for the row without locks');

        file_put_contents($this->reviews . '/board.json', '{"many_per_target": true}');
        $this->assertSame(['a-STEP-01', 'a-STEP-02'], $ids());
        $this->assertSame(['a-STEP-01', 'a-STEP-02', 'a-STEP-04'], $ids('--many-per-target'));
        $this->assertSame(['a-STEP-01'], $ids('--one-per-target'));
        $this->assertStringContainsString('names no locks', $this->rb('claim', 'a-STEP-01', 'a-STEP-04', '--run', 'rp1')[2]);
        $this->assertSame(0, $this->rb('claim', 'a-STEP-01', 'a-STEP-02', '--run', 'rp1')[0]);
    }

    public function testTheContextFileMakesItsDirectory(): void
    {
        $this->seed([$this->row('a-STEP-01', 'pending')]);
        $this->assertSame(0, $this->rb('ready', '--run', 'rp1', '--out', $this->root . '/not/there/ctx.json')[0]);
        $this->assertSame(['a-STEP-01'], array_column(json_decode((string) file_get_contents($this->root . '/not/there/ctx.json'), true), 'id'));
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
