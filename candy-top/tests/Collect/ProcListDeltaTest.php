<?php

declare(strict_types=1);

namespace SugarCraft\Top\Tests\Collect;

use PHPUnit\Framework\TestCase;
use SugarCraft\Top\Collect\Process;
use SugarCraft\Top\Collect\ProcList;
use SugarCraft\Top\Collect\ProcSnapshot;
use SugarCraft\Top\Tests\Collect\Support\FixtureTree;

/**
 * candy-top-STEP-05 (candy-top-003): the scan memos its previous pid set, so
 * an unchanged /proc listing skips the digit-filter walk and the numeric sort
 * instead of redoing them every tick. Everything here pins the boundary the
 * memo must NOT cross: stat stays a per-tick read for every live pid, and the
 * reused ordering is exactly the rebuilt one. Data-driven only — the memo is
 * never timed (E646 spirit).
 */
final class ProcListDeltaTest extends TestCase
{
    private FixtureTree $tree;

    /** @var array<int, int> uid → lookup count */
    private array $lookups = [];

    protected function setUp(): void
    {
        $this->tree = FixtureTree::copy();
    }

    protected function tearDown(): void
    {
        $this->tree->destroy();
    }

    private function procs(): ProcList
    {
        return ProcList::new($this->tree->paths(), false, false, 4096, 100, function (int $uid): ?string {
            $this->lookups[$uid] = ($this->lookups[$uid] ?? 0) + 1;

            return $uid === 0 ? 'root' : null;
        });
    }

    private static function byPid(ProcSnapshot $snap, int $pid): ?Process
    {
        foreach ($snap->processes as $p) {
            if ($p->pid === $pid) {
                return $p;
            }
        }

        return null;
    }

    /** @return list<int> */
    private static function pids(ProcSnapshot $snap): array
    {
        return array_map(static fn (Process $p): int => $p->pid, $snap->processes);
    }

    private function advance(int $aggregate, int $pid42CpuT): void
    {
        $this->tree->write('proc/stat', "cpu  {$aggregate} 0 0 0 0 0 0 0 0 0\ncpu0 1 0 0 0\ncpu1 1 0 0 0\n");
        $utime = $pid42CpuT - 100;
        $this->tree->write('proc/42/stat', "42 (my (weird) app) R 1 42 42 0 -1 4194304 500 0 0 0 {$utime} 100 0 0 20 5 4 0 1000 50000000 2500 0\n");
    }

    /**
     * A fresh pid-99 python with its own stat/cmdline/status so it is visible
     * as a churn event against the fixture's own pids.
     */
    private function spawnPython(): void
    {
        $this->tree->write('proc/99/stat', "99 (python3) S 1 99 99 0 -1 4194304 100 0 0 0 40 10 0 0 20 5 3 0 999000 50000000 500 0\n");
        $this->tree->write('proc/99/cmdline', "python3\0-m\0http.server\0");
        $this->tree->write('proc/99/status', "Name:\tpython3\nUid:\t1000\t1000\t1000\t1000\n");
    }

    public function testReusedScanStillReadsLiveStatOnEveryTick(): void
    {
        [$first, $procs] = $this->procs()->sample();
        $this->assertSame([1, 2, 3, 42], self::pids($first));

        $this->advance(11000, 650);
        [$snap, $next] = $procs->sample();
        $this->assertSame(25.0, self::byPid($snap, 42)?->cpu, 'the reused listing must not freeze cpu%');

        $this->advance(12000, 900);
        [$snap2, $next2] = $next->sample();
        $this->assertSame(25.0, self::byPid($snap2, 42)?->cpu, 'the second reused tick re-reads stat too');

        $this->advance(13000, 950);
        [$snap3] = $next2->sample();
        $this->assertSame(5.0, self::byPid($snap3, 42)?->cpu, 'the live baseline carries across reused scans');
        $this->assertSame([1, 2, 3, 42], self::pids($snap3), 'every fixture survives the reused ticks');
    }

    public function testOrderingIsIdenticalAcrossRebuiltAndReusedScans(): void
    {
        [$s1, $p1] = $this->procs()->sample();
        $this->assertSame([1, 2, 3, 42], self::pids($s1));

        $this->spawnPython(); // listing changed → rebuild path
        [$s2, $p2] = $p1->sample();
        $this->assertSame([1, 2, 3, 42, 99], self::pids($s2), 'the new pid lands in ascending order');

        [$s3, $p3] = $p2->sample(); // listing unchanged → reused path
        $this->assertSame(self::pids($s2), self::pids($s3), 'a reused listing replays the same order');

        $this->tree->remove('proc/99'); // listing changed again → rebuild
        [$s4] = $p3->sample();
        $this->assertSame([1, 2, 3, 42], self::pids($s4));
    }

    public function testNewPidReadsStaticsOnRebuildAndSurvivesReuse(): void
    {
        [, $p1] = $this->procs()->sample();

        $this->spawnPython();
        [$s2, $p2] = $p1->sample();
        $py = self::byPid($s2, 99);
        $this->assertNotNull($py, 'a pid that appeared in the changed listing must be sampled');
        $this->assertSame('python3 -m http.server', $py->cmd);
        $this->assertSame(1000, $py->uid);
        $this->assertSame('S', $py->state);
        $this->assertSame(3, $py->threads);
        $this->assertSame(0.0, $py->cpu, 'first sight enters flat against its own baseline');

        $this->advance(11000, 650); // the aggregate moves...
        // ...and pid 99's cpuT moves with it: utime 40 → 90 (cpuT 50 → 100).
        $this->tree->write('proc/99/stat', "99 (python3) S 1 99 99 0 -1 4194304 100 0 0 0 90 10 0 0 20 5 3 0 999000 50000000 500 0\n");
        [$s3] = $p2->sample();      // listing unchanged → reused scan
        $py2 = self::byPid($s3, 99);
        $this->assertNotNull($py2);
        $this->assertSame('python3 -m http.server', $py2->cmd, 'static columns ride the memo across reused scans');
        $this->assertSame(5.0, $py2->cpu, 'the new pid is measured against its own first-sight baseline');
        $this->assertSame(1, $this->lookups[1000] ?? 0, 'the users memo, too, rides the reused scan unread');
    }

    public function testVanishedPidIsPrunedAndStaysPrunedAcrossReusedScans(): void
    {
        [$s1, $p1] = $this->procs()->sample();
        $this->assertSame([1, 2, 3, 42], self::pids($s1));

        $this->tree->remove('proc/42'); // listing changed → rebuild
        [$s2, $p2] = $p1->sample();
        $this->assertSame([1, 2, 3], self::pids($s2), 'a vanished pid drops out of the list');
        $this->assertNull(self::byPid($s2, 42));

        [$s3, $p3] = $p2->sample(); // listing unchanged → reused
        $this->assertSame([1, 2, 3], self::pids($s3), 'the reuse replays the pruned list');
        $this->assertNull(self::byPid($s3, 42));

        $this->tree->write('proc/42/stat', "42 (my (weird) app) R 1 42 42 0 -1 4194304 500 0 0 0 300 100 0 0 20 5 4 0 1000 50000000 2500 0\n");
        $this->tree->write('proc/42/cmdline', "/usr/bin/app\0--flag\0");
        $this->tree->write('proc/42/status', "Name:\tmy (weird) app\nUid:\t1000\t1000\t1000\t1000\n");
        [$s4] = $p3->sample(); // pid 42 came back with a fresh start stamp
        $this->assertSame([1, 2, 3, 42], self::pids($s4), 'a pid that came back is sampled again');
        $this->assertNotNull(self::byPid($s4, 42));
    }
}
