<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Workflows\Queue\PlanQueue;
use SugarCraft\Code\Workflows\Queue\PlanQueueFormat;

/**
 * The plan queue: tsv and jsonl boards whose status cells carry notes, the
 * ready rule (prereq satisfaction plus directory-aware lock overlap), the
 * compare-and-swap claim that refuses rows changed underneath, and the graph
 * lint that names cycles and blockers instead of swallowing them.
 *
 * @see PlanQueue
 */
final class PlanQueueTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candy_code_plan_queue_' . uniqid((string) getmypid(), true);
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->dir);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function board(string $name, string ...$lines): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, implode("\n", $lines) . "\n");

        return $path;
    }

    /**
     * @param array<string, string> $row
     *
     * @return array<string, string>
     */
    private function findRow(array $rows, string $id): array
    {
        foreach ($rows as $row) {
            if ($row->id === $id) {
                return $row->toArray();
            }
        }
        $this->fail("row '{$id}' is gone");
    }

    public function testTsvRowsParseWithListsDashesNotesAndExtras(): void
    {
        $file = $this->board('roster.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status', 'owner']),
            implode("\t", ['a', '1', '', 'src/a/', 'pending', 'ada']),
            implode("\t", ['b', '2', 'a', 'goldens', 'pending', 'bob']),
            implode("\t", ['c', '', '', '', 'done (LANDED abc)', 'cy']),
        );
        $rows = PlanQueueFormat::parse($file);

        $a = $this->findRow($rows, 'a');
        $this->assertSame('pending', $a['status']);
        $this->assertSame(['src/a/'], $a['locks']);
        $this->assertSame(1, $a['est_min']);
        $this->assertSame('ada', $a['owner'], 'an extra column rides as its own field');

        $b = $this->findRow($rows, 'b');
        $this->assertSame(['a'], $b['prereqs']);

        $c = $this->findRow($rows, 'c');
        $this->assertSame('done', $c['status'], 'the state is the first word of the cell');
        $this->assertSame('(LANDED abc)', $c['note'], 'the rest of the cell is a preserved note');
    }

    public function testJsonlRowsParseWithAliasesSemicolonsAndDashNone(): void
    {
        $file = $this->board('roster.jsonl',
            json_encode(['step_id' => 'j1', 'est_min' => 3, 'prereqs' => 'x;y', 'locks' => ['tag-x'], 'status' => 'pending']),
            json_encode(['id' => 'j2', 'prereqs' => [], 'locks' => '—', 'status' => 'done (LANDED 12e547e70)', 'target' => 'pkg']),
        );
        $rows = PlanQueueFormat::parse($file);

        $j1 = $this->findRow($rows, 'j1');
        $this->assertSame(['x', 'y'], $j1['prereqs'], "';' splits a text list");
        $this->assertSame(3, $j1['est_min']);

        $j2 = $this->findRow($rows, 'j2');
        $this->assertSame([], $j2['locks'], 'a dash means no locks, not a lock named dash');
        $this->assertSame('done', $j2['status']);
        $this->assertSame('(LANDED 12e547e70)', $j2['note']);
        $this->assertSame('pkg', $j2['target']);
    }

    public function testAMalformedJsonlLineNamesItself(): void
    {
        $file = $this->board('broken.jsonl', '{"id": "ok"}', '{not json}');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('(line 2)');
        PlanQueueFormat::parse($file);
    }

    public function testReadySkipsPrereqBlockersAndDirectoryConflicts(): void
    {
        $file = $this->board('ready.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status']),
            implode("\t", ['a', '', '', 'src/a/', 'pending']),
            implode("\t", ['b', '', 'e', 'goldens', 'pending']),
            implode("\t", ['d', '', '', 'src/a/sub/', 'running']),
            implode("\t", ['e', '', '', '', 'done']),
        );
        $ids = array_map(static fn (array $row): string => $row['id'], array_map(
            static fn (\SugarCraft\Code\Workflows\Queue\PlanQueueRow $row): array => $row->toArray(),
            PlanQueue::ready($file, 5),
        ));
        $this->assertSame(['b'], $ids, 'a is directory-conflicted with the running d; e has settled');

        $withSkipped = array_map(static fn (\SugarCraft\Code\Workflows\Queue\PlanQueueRow $row): string => $row->id,
            PlanQueue::ready($file, 5, 'file', ['done', 'blocked']),
        );
        $this->assertSame(['b'], $withSkipped);
    }

    public function testReadyRefusesASecondRowWhoseLockTheBatchAlreadyTook(): void
    {
        $file = $this->board('batch.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status']),
            implode("\t", ['a', '', '', 'src/a/', 'pending']),
            implode("\t", ['a2', '', '', 'src/a/x/', 'pending']),
        );
        $picked = PlanQueue::ready($file, 2);
        $this->assertCount(1, $picked);
        $this->assertSame('a', $picked[0]->id, 'a2 overlaps the lock this very batch took for a');
    }

    public function testOrderModesSortEstimeAscendingAndPriorityDescending(): void
    {
        $file = $this->board('order.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status', 'priority']),
            implode("\t", ['p1', '5', '', 'tag-1', 'pending', '5']),
            implode("\t", ['p2', '1', '', 'tag-2', 'pending', '9']),
            implode("\t", ['p3', '3', '', 'tag-3', 'pending', '']),
        );
        $byEst = array_map(static fn (\SugarCraft\Code\Workflows\Queue\PlanQueueRow $row): string => $row->id, PlanQueue::ready($file, 3, 'est_min'));
        $this->assertSame(['p2', 'p3', 'p1'], $byEst);

        $byPriority = array_map(static fn (\SugarCraft\Code\Workflows\Queue\PlanQueueRow $row): string => $row->id, PlanQueue::ready($file, 3, 'priority'));
        $this->assertSame(['p2', 'p1', 'p3'], $byPriority, 'the biggest number leads and an absent priority sorts last');
    }

    public function testLintCountsPendingBlockedAndConflictedAndNamesBlockers(): void
    {
        $file = $this->board('lint.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status']),
            implode("\t", ['a', '', '', 'src/a/', 'pending']),
            implode("\t", ['b', '', 'gone', '', 'pending']),
            implode("\t", ['d', '', '', 'src/a/sub/', 'running']),
            implode("\t", ['e', '', '', '', 'done']),
        );
        $report = PlanQueue::lint($file);
        $this->assertSame('pending=2 blocked_by_prereq=1 lock_conflict=1 eligible=0', $report['counts']);
        $this->assertStringContainsString('b: waiting on gone', implode("\n", $report['blockers']), 'a missing row is named as a blocker, not silently dropped');
        $this->assertContains('a: locked by d', $report['blockers']);
    }

    public function testACycleIsRefusedByNameNotScheduled(): void
    {
        $file = $this->board('cycle.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status']),
            implode("\t", ['x', '', 'y', '', 'pending']),
            implode("\t", ['y', '', 'x', '', 'pending']),
        );
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(' -> ');
        PlanQueue::lint($file);
    }

    public function testClaimMovesRowsToRunningAndRefusesWhatIsNotPending(): void
    {
        $file = $this->board('claim.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status']),
            implode("\t", ['a', '', '', 'tag-a', 'pending']),
            implode("\t", ['c', '', '', '', 'done']),
        );
        $first = PlanQueue::claim($file, ['a', 'c', 'gone'], 'run-1');
        $this->assertSame(['a'], $first['claimed']);
        $this->assertSame(['c', 'gone'], $first['refused']);

        $again = PlanQueue::claim($file, ['a'], 'run-2');
        $this->assertSame([], $again['claimed'], 'the row changed underneath: it is running now');
        $this->assertSame(['a'], $again['refused']);

        $row = $this->findRow(PlanQueueFormat::parse($file), 'a');
        $this->assertSame('running', $row['status']);
        $this->assertSame('run run-1', $row['note']);
    }

    public function testTheSwapForwardsEveryByteItDoesNotOwn(): void
    {
        $file = $this->board('bytes.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status', 'owner']),
            implode("\t", ['a', '1', '', 'tag-a', 'pending', 'ada']),
            implode("\t", ['z', '2', 'a', 'tag-z', 'pending', 'zi']),
        );
        $before = file_get_contents($file);
        PlanQueue::claim($file, ['a'], 'run-1');
        $after = (string) file_get_contents($file);

        $beforeLines = explode("\n", (string) $before);
        $afterLines = explode("\n", $after);
        $this->assertSame($beforeLines[0], $afterLines[0], 'the header is forwarded untouched');
        $this->assertSame($beforeLines[2], $afterLines[2], 'a row nobody claimed is forwarded byte for byte');
        $this->assertNotSame($beforeLines[1], $afterLines[1]);
        $this->assertStringContainsString("tag-a\trunning run run-1\tada", $afterLines[1], 'only the status cell moved');
    }

    public function testSettleRoundTripsAndRefusesTheWrongShape(): void
    {
        $file = $this->board('settle.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status']),
            implode("\t", ['a', '', '', 'tag-a', 'pending']),
            implode("\t", ['p', '', '', '', 'pending']),
        );
        PlanQueue::claim($file, ['a'], 'run-1');
        $this->assertTrue(PlanQueue::settle($file, 'a', 'done', 'noted'));
        $row = $this->findRow(PlanQueueFormat::parse($file), 'a');
        $this->assertSame('done', $row['status']);
        $this->assertSame('noted', $row['note']);

        $this->assertFalse(PlanQueue::settle($file, 'p', 'done'), 'a pending row was never claimed');

        $this->expectException(\InvalidArgumentException::class);
        PlanQueue::settle($file, 'a', 'skipped');
    }

    public function testBlockingWithCascadeSkipsTransitiveDependents(): void
    {
        $file = $this->board('cascade.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status']),
            implode("\t", ['b', '', '', 'tag-b', 'pending']),
            implode("\t", ['f', '', 'b', '', 'pending']),
            implode("\t", ['g', '', 'f', '', 'pending']),
        );
        PlanQueue::claim($file, ['b'], 'run-1');
        $this->assertTrue(PlanQueue::settle($file, 'b', 'blocked', null, true));

        $rows = PlanQueueFormat::parse($file);
        $f = $this->findRow($rows, 'f');
        $this->assertSame('skipped', $f['status']);
        $this->assertSame('cascade: b', $f['note']);
        $this->assertSame('skipped', $this->findRow($rows, 'g')['status'], 'the skip rides through the chain');
    }

    public function testResumeResetFlipsOnlyThisRunsRows(): void
    {
        $file = $this->board('reset.tsv',
            implode("\t", ['id', 'est_min', 'prereqs', 'locks', 'status']),
            implode("\t", ['a', '', '', 'tag-a', 'pending']),
            implode("\t", ['b', '', '', 'tag-b', 'pending']),
        );
        PlanQueue::claim($file, ['a'], 'run-1');
        PlanQueue::claim($file, ['b'], 'run-2');

        $this->assertSame(1, PlanQueue::resumeReset($file, 'run-1'));
        $rows = PlanQueueFormat::parse($file);
        $a = $this->findRow($rows, 'a');
        $this->assertSame('pending', $a['status']);
        $this->assertSame('', $a['note']);
        $this->assertSame('running', $this->findRow($rows, 'b')['status'], "another run's rows are not ours to free");
    }

    public function testADirectoryLockWrittenWithATrailingSlashContainsItsFiles(): void
    {
        self::assertTrue(\SugarCraft\Code\Workflows\Queue\LockSet::overlaps(['pkg-b/'], ['pkg-b/README.md']), 'trimming the cover spelling must not demote a directory lock to a tag');
        self::assertTrue(\SugarCraft\Code\Workflows\Queue\LockSet::overlaps(['pkg-b/.'], ['pkg-b/src/x.php']));
        self::assertFalse(\SugarCraft\Code\Workflows\Queue\LockSet::overlaps(['pkg-b/'], ['pkg-bb/README.md']));
        self::assertFalse(\SugarCraft\Code\Workflows\Queue\LockSet::overlaps(['goldens'], ['goldens/x']), 'a tag only matches the same tag');
        self::assertFalse(\SugarCraft\Code\Workflows\Queue\LockSet::overlaps(['src/'], ['src/'], 'pkg-a', 'pkg-b'), 'each side resolves against its own base');
        self::assertTrue(\SugarCraft\Code\Workflows\Queue\LockSet::overlaps(['src/'], ['pkg-a/src/x.php'], 'pkg-a'));
        self::assertFalse(\SugarCraft\Code\Workflows\Queue\LockSet::overlaps(['.github/'], ['github/x']), 'a leading dot of a name is not a ./ prefix');
    }

    public function testLockRootTargetResolvesEachRowsLocksUnderItsOwnTarget(): void
    {
        $file = $this->dir . '/roots.tsv';
        file_put_contents($file, "id\tprereqs\tlocks\tstatus\ttarget\nR\t-\tsrc/\trunning run x\tpkg-a\nA\t-\tsrc/\tpending\tpkg-b\nB\t-\tsrc/\tpending\tpkg-a\nC\t-\tsrc/\tpending\tpkg-c\n");

        self::assertSame(['A', 'C'], array_map(static fn ($row): string => $row->id, PlanQueue::ready($file, 5, 'file', [PlanQueue::DONE], 'target')), 'B shares pkg-a/src with the running row; A and C have their own targets');
        self::assertSame([], PlanQueue::ready($file, 5), 'without lockRoot the same relative lock contends everywhere, so the running row holds them all off');
    }
}
