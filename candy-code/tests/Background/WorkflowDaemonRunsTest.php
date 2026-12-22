<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Background;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundStopOutcome;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\WorkflowDaemonRun;
use SugarCraft\Code\Background\WorkflowDaemonRuns;
use SugarCraft\Code\Tests\Support\SleeperChild;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;

/**
 * Background workflow runs as any process of the user finds them: through
 * the daemon's on-disk session index, not one supervisor's memory — the
 * supervisor in a turn child knows only that turn's spawns — with liveness
 * re-proved from the daemon's pid and start time, and a timed-out run ended.
 */
final class WorkflowDaemonRunsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        if (!\function_exists('posix_getuid')) {
            self::markTestSkipped('the session index needs ext-posix');
        }
        $this->root = sys_get_temp_dir() . '/cc_wf_daemon_runs_' . bin2hex(random_bytes(5));
        mkdir($this->root, 0o700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->indexDir() . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->indexDir());
        foreach (glob($this->root . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root);
    }

    public function testARunAnotherProcessStartedIsFoundLiveThroughTheIndex(): void
    {
        $journal = $this->root . '/plan-0000000a-1' . WorkflowProgressJournal::SUFFIX;
        $this->record('sess_20261218120000_aaaaaaa1', 'plan-0000000a-1', 'conv-1', posix_getppid(), journal: $journal);

        $runs = (new WorkflowDaemonRuns($this->indexedSupervisor()))->forScope('conv-1');

        self::assertCount(1, $runs);
        self::assertTrue($runs[0]->live);
        self::assertSame('plan-0000000a-1', $runs[0]->runId);
        self::assertSame('running', $runs[0]->status);
        self::assertSame($journal, $runs[0]->journal);
        self::assertSame([], (new WorkflowDaemonRuns($this->indexedSupervisor()))->forScope('conv-2'), 'another conversation\'s run is not listed');
    }

    /** A page that shows a run asks for it every two seconds, whatever else the index holds. */
    public function testARecordThatDidNotChangeIsReadOnce(): void
    {
        for ($n = 1; $n <= 5; $n++) {
            $id = "sess_20261218120000_bbbbbbb{$n}";
            $this->record($id, "plan-0000000{$n}-1", 'conv-' . $n, posix_getppid());
            touch($this->indexDir() . "/{$id}.json", 1_766_000_000);
        }
        $supervisor = $this->indexedSupervisor();
        $runs = new WorkflowDaemonRuns($supervisor);
        for ($poll = 0; $poll < 10; $poll++) {
            self::assertCount(1, $runs->forScope('conv-3'));
        }
        self::assertSame(5, $supervisor->indexReads());

        $this->record('sess_20261218120000_bbbbbbb3', 'plan-00000003-1', 'conv-3', posix_getppid(), settled: ['status' => 'completed']);
        self::assertFalse($runs->forScope('conv-3')[0]->live, 'what is written is seen at once');
        self::assertSame(6, $supervisor->indexReads());
        unlink($this->indexDir() . '/sess_20261218120000_bbbbbbb3.json');
        self::assertSame([], $runs->forScope('conv-3'));
    }

    public function testASettledOrDeadRunIsNotLive(): void
    {
        $this->record('sess_20261218120000_aaaaaaa2', 'plan-0000000b-1', 'conv-1', posix_getppid(), settled: ['status' => 'completed']);
        $this->record('sess_20261218120000_aaaaaaa3', 'plan-0000000c-1', 'conv-1', posix_getppid(), startTimeOffset: 1);

        $runs = (new WorkflowDaemonRuns($this->indexedSupervisor()))->forScope('conv-1');

        self::assertCount(2, $runs);
        self::assertFalse($runs[0]->live);
        self::assertSame('completed', $runs[0]->status);
        self::assertFalse($runs[1]->live, 'a recycled pid is not the daemon');
        self::assertNull((new WorkflowDaemonRuns($this->indexedSupervisor()))->liveFor('plan-0000000c-1'));
    }

    public function testATimedOutRunHasEnded(): void
    {
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $supervisor->addSession(self::session('sess_20261218120000_aaaaaaa4', 'plan-0000000d-1', BackgroundSessionStatus::TimedOut));

        $runs = (new WorkflowDaemonRuns($supervisor))->forScope('conv-1');

        self::assertCount(1, $runs);
        self::assertFalse($runs[0]->live, 'timed out is settled, not running');
        self::assertSame('timed_out', $runs[0]->status);
    }

    public function testAStaleCopyOfTheTableIsNotEvidenceWhenTheIndexExists(): void
    {
        $this->record('sess_20261218120000_aaaaaaa5', 'plan-0000000e-1', 'conv-1', posix_getppid());
        $supervisor = $this->indexedSupervisor();
        $supervisor->addSession(self::session('sess_20261218120000_aaaaaaa6', 'plan-0000000f-1', BackgroundSessionStatus::Running));

        $runs = (new WorkflowDaemonRuns($supervisor))->forScope('conv-1');

        self::assertSame(['plan-0000000e-1'], array_map(static fn ($run): string => $run->runId, $runs), 'the session the index no longer holds was settled and announced');
    }

    public function testASettledCopyKeepsTheRunAndNamesHowItEnded(): void
    {
        $run = new WorkflowDaemonRun('sess_1', 'plan-1', 'workflow: demo', 'conv-1', 5, true, 'running', '/j', 42, 7);

        $ended = $run->settledAs('failed', 'boom');

        self::assertFalse($ended->live);
        self::assertSame(['failed', 'boom', 'plan-1', 42], [$ended->status, $ended->error, $ended->runId, $ended->pid]);
        self::assertTrue($run->live, 'the original is unchanged');
    }

    public function testStoppingARunThisProcessDoesNotHoldSignalsItsDaemon(): void
    {
        $daemon = SleeperChild::start();
        try {
            $this->record('sess_20261218120000_aaaaaaa7', 'plan-00000010-1', 'conv-1', $daemon->pid);
            $runs = new WorkflowDaemonRuns($this->indexedSupervisor());
            $run = $runs->liveFor('plan-00000010-1');
            self::assertNotNull($run);

            self::assertSame(BackgroundStopOutcome::StoppedViaSignal, $runs->stop($run));
            self::assertSame(SIGTERM, $daemon->endedBySignal(), 'the daemon received the stop');
        } finally {
            $daemon->stop();
        }
    }

    /**
     * Without a start time to prove the pid still names the daemon (no
     * /proc, or a record without one), a reused pid would look alive — so
     * the stop refuses to signal it rather than hit an unrelated process.
     */
    public function testARunWhoseDaemonCannotBeProvedIsNeverSignalled(): void
    {
        $stranger = SleeperChild::start();
        try {
            $this->record('sess_20261218120000_aaaaaaa8', 'plan-00000011-1', 'conv-1', $stranger->pid, proven: false);
            $runs = new WorkflowDaemonRuns($this->indexedSupervisor());
            $run = $runs->liveFor('plan-00000011-1');
            self::assertNotNull($run, 'the pid exists, so the run may still be running');

            self::assertSame(BackgroundStopOutcome::CouldNotStop, $runs->stop($run));
            self::assertNull($stranger->endedBySignal(0.3), 'no signal went to a process the index cannot vouch for');
        } finally {
            $stranger->stop();
        }
    }

    private function indexedSupervisor(): BackgroundSupervisor
    {
        return new BackgroundSupervisor(tempRoot: $this->root);
    }

    /** @param ?array<string, mixed> $settled */
    private function record(string $id, string $runId, string $parent, int $pid, ?array $settled = null, int $startTimeOffset = 0, ?string $journal = null, bool $proven = true): void
    {
        if (!is_dir($this->indexDir())) {
            mkdir($this->indexDir(), 0o700);
        }
        $startTime = BackgroundSupervisor::procStartTime($pid);
        if ($startTime === null) {
            self::markTestSkipped('no /proc start time to prove liveness with');
        }
        $record = [
            'id' => $id,
            'name' => 'workflow: demo',
            'tags' => array_values(array_filter([
                'workflow',
                'workflow-run:' . $runId,
                $journal === null ? null : 'workflow-journal:' . $journal,
                BackgroundSession::PARENT_TAG_PREFIX . $parent,
            ])),
            'createdAt' => 1_766_000_000 + (int) substr($id, -1),
            'pid' => $pid,
            'startTime' => $startTime + $startTimeOffset,
        ];
        if (!$proven) {
            unset($record['startTime']);
        }
        if ($settled !== null) {
            $record['settled'] = $settled;
        }
        file_put_contents($this->indexDir() . '/' . $id . '.json', (string) json_encode($record));
    }

    private function indexDir(): string
    {
        return $this->root . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . posix_getuid() . BackgroundSupervisor::INDEX_DIR_SUFFIX;
    }

    private static function session(string $id, string $runId, BackgroundSessionStatus $status): BackgroundSession
    {
        return new BackgroundSession(
            id: $id,
            name: 'workflow: demo',
            agent: new Agent(name: 'workflow', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'demo task',
            workingDirectory: '/tmp',
            tags: ['workflow', 'workflow-run:' . $runId, BackgroundSession::PARENT_TAG_PREFIX . 'conv-1'],
            status: $status,
        );
    }
}
