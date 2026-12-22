<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tools\BuiltIn\PlanQueueTool;
use SugarCraft\Code\Tools\ToolResult;

/**
 * The PlanQueue tool front end: ready rows with the blocked summary, the
 * compare-and-swap claim and settle, and confinement of the board path to
 * the workspace root.
 */
final class PlanQueueToolTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/candy_code_planqueue_tool_' . uniqid('', true);
        mkdir($this->root . '/plan', 0755, true);
        file_put_contents(
            $this->root . '/plan/board.tsv',
            "id\test_min\tprereqs\tlocks\tstatus\n"
            . "A\t5\t-\tsrc/a.php\tdone (LANDED abc)\n"
            . "B\t5\tA\tsrc/b.php\tpending\n"
            . "C\t5\tB\tsrc/c.php\tpending\n"
            . "D\t5\t-\tsrc/b.php\tpending\n"
            . "E\t5\tZ\tsrc/e.php\tpending\n",
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/plan/*') ?: [] as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->root . '/plan');
        @rmdir($this->root);
    }

    public function testNextReturnsTheReadyRowsInFileOrderWithTheBlockedSummary(): void
    {
        $result = $this->call(['action' => 'next', 'file' => 'plan/board.tsv', 'n' => 5]);

        self::assertFalse($result->isError(), $result->content());
        $payload = json_decode($result->content(), true);
        self::assertSame(['B'], array_column($payload['ready'], 'id'), 'D shares B\'s lock, C waits on B, E waits on a row that does not exist');
        self::assertSame('pending=4 blocked_by_prereq=2 lock_conflict=0 eligible=2', $payload['counts']);
        self::assertContains('E: waiting on Z (no such row)', $payload['blockers']);
    }

    public function testClaimAndSettleRewriteOnlyTheStatusCells(): void
    {
        $claim = $this->call(['action' => 'claim', 'file' => 'plan/board.tsv', 'ids' => ['B', 'C'], 'runId' => 'r1']);
        self::assertSame(['claimed' => ['B'], 'refused' => ['C']], json_decode($claim->content(), true));
        $board = (string) file_get_contents($this->root . '/plan/board.tsv');
        self::assertStringContainsString("B\t5\tA\tsrc/b.php\trunning run r1\n", $board);
        self::assertStringContainsString("A\t5\t-\tsrc/a.php\tdone (LANDED abc)\n", $board, 'other rows keep every byte');

        $next = json_decode($this->call(['action' => 'next', 'file' => 'plan/board.tsv', 'n' => 5])->content(), true);
        self::assertSame([], $next['ready'], 'D\'s lock is held by the running B');

        $settle = $this->call(['action' => 'settle', 'file' => 'plan/board.tsv', 'id' => 'B', 'state' => 'done', 'note' => 'LANDED def', 'runId' => 'r1']);
        self::assertFalse($settle->isError(), $settle->content());
        self::assertStringContainsString("B\t5\tA\tsrc/b.php\tdone LANDED def\n", (string) file_get_contents($this->root . '/plan/board.tsv'));

        $again = $this->call(['action' => 'settle', 'file' => 'plan/board.tsv', 'id' => 'B', 'state' => 'done']);
        self::assertTrue($again->isError(), 'a row no longer running cannot be settled twice');
        self::assertStringContainsString('is not running on the live board', $again->content());
    }

    public function testARowAnotherRunHoldsIsNotSettled(): void
    {
        $this->call(['action' => 'claim', 'file' => 'plan/board.tsv', 'ids' => ['B'], 'runId' => 'wf-live']);

        $refused = $this->call(['action' => 'settle', 'file' => 'plan/board.tsv', 'id' => 'B', 'state' => 'done']);

        self::assertTrue($refused->isError());
        self::assertStringContainsString('row B is claimed by run "wf-live", not by "tool"', $refused->content());
        self::assertStringContainsString('running run wf-live', (string) file_get_contents($this->root . '/plan/board.tsv'));
        self::assertFalse($this->call(['action' => 'settle', 'file' => 'plan/board.tsv', 'id' => 'B', 'state' => 'done', 'runId' => 'wf-live'])->isError());
        self::assertTrue($this->call(['action' => 'settle', 'file' => 'plan/board.tsv', 'id' => 'B', 'state' => 'done', 'runId' => 'two words'])->isError());
    }

    public function testARowMarkedRunningByHandCanBeSettled(): void
    {
        $board = (string) file_get_contents($this->root . '/plan/board.tsv');
        file_put_contents($this->root . '/plan/board.tsv', str_replace("src/b.php\tpending\nC", "src/b.php\trunning\nC", $board));

        self::assertFalse($this->call(['action' => 'settle', 'file' => 'plan/board.tsv', 'id' => 'B', 'state' => 'done'])->isError());
    }

    public function testAClaimHoldsTheReadyRuleOnTheLiveBoard(): void
    {
        $claim = json_decode($this->call(['action' => 'claim', 'file' => 'plan/board.tsv', 'ids' => ['B', 'D']])->content(), true);

        self::assertSame(['claimed' => ['B'], 'refused' => ['D']], $claim, 'D shares B\'s lock, so one call cannot claim both');
    }

    public function testABlockedSettleCanCascadeToItsDependents(): void
    {
        $this->call(['action' => 'claim', 'file' => 'plan/board.tsv', 'ids' => ['B']]);
        $this->call(['action' => 'settle', 'file' => 'plan/board.tsv', 'id' => 'B', 'state' => 'blocked', 'cascade' => true]);

        $rows = array_column(json_decode($this->call(['action' => 'show', 'file' => 'plan/board.tsv'])->content(), true)['rows'], 'status', 'id');
        self::assertSame('blocked', $rows['B']);
        self::assertSame('skipped', $rows['C'], 'C waited on the blocked row');
    }

    public function testACycleIsRefusedByLint(): void
    {
        file_put_contents($this->root . '/plan/cycle.jsonl', '{"id":"X","prereqs":["Y"],"status":"pending"}' . "\n" . '{"id":"Y","prereqs":["X"],"status":"pending"}' . "\n");

        $result = $this->call(['action' => 'lint', 'file' => 'plan/cycle.jsonl']);

        self::assertTrue($result->isError());
        self::assertStringContainsString('cycle', $result->content());
    }

    public function testABoardOutsideTheRootIsRefused(): void
    {
        $result = $this->call(['action' => 'show', 'file' => '../../etc/passwd']);

        self::assertTrue($result->isError());
        self::assertStringContainsString('outside workspace root', $result->content());
    }

    public function testBadArgumentsAreToolErrorsNotThrows(): void
    {
        self::assertTrue($this->call(['action' => 'explode', 'file' => 'plan/board.tsv'])->isError());
        self::assertTrue($this->call(['action' => 'next', 'file' => 'plan/missing.tsv'])->isError());
        self::assertTrue($this->call(['action' => 'next', 'file' => 'plan/board.tsv', 'n' => 0])->isError());
        self::assertTrue($this->call(['action' => 'claim', 'file' => 'plan/board.tsv', 'ids' => []])->isError());
        self::assertTrue($this->call(['action' => 'settle', 'file' => 'plan/board.tsv', 'id' => 'B', 'state' => 'running'])->isError());
        self::assertTrue($this->call(['action' => 'settle', 'file' => 'plan/board.tsv', 'id' => 'B', 'state' => 'done', 'note' => "two\nlines"])->isError());
    }

    /** @param array<string, mixed> $args */
    private function call(array $args): ToolResult
    {
        return (new PlanQueueTool($this->root))->execute($args);
    }
}
