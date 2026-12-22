<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Workflows\WorkflowAgentObserver;
use SugarCraft\Code\Workflows\WorkflowProgress;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowProgressTail;
use SugarCraft\Code\Workflows\WorkflowResumeRequest;
use SugarCraft\Code\Workflows\WorkflowRunId;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowRunSidecars;

/**
 * A run's progress journal and the tail that folds it: the stage in flight,
 * its agents, the spend, read incrementally and in bounded slices, so a
 * reader on another process can show where a background run stands.
 */
final class WorkflowProgressJournalTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cc_wf_journal_' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->dir);
    }

    public function testTheTailFoldsTheStageInFlightItsAgentsAndTheSpend(): void
    {
        $journal = WorkflowProgressJournal::forRun($this->dir, 'plan-00000001-1');
        $tail = WorkflowProgressTail::at($journal->path());
        $journal->runStarted('plan-00000001-1', 'demo', ['scan', 'fix', 'verify']);
        $journal->stage('scan', 'started');
        $journal->agentStarted('scan-1', 'coder');
        $journal->agentStarted('scan-2', 'coder');
        $journal->agentSettled('scan-1', 'coder', 'completed', 1500, 0.02);

        self::assertTrue($tail->poll());
        self::assertSame('scan 1/3 · 1 running · 1 ok · 1.5k tokens', $tail->snapshot()->summary());

        $journal->agentSettled('scan-2', 'coder', 'failed', 500, 0.01, "provider said\nno");
        $journal->stage('scan', 'failed', 0, 'one agent failed');
        self::assertTrue($tail->poll());
        $progress = $tail->snapshot();
        self::assertSame('scan 1/3 · 1 ok · 1 failed · 2.0k tokens', $progress->summary());
        self::assertSame('scan: one agent failed', $progress->lastError);
        self::assertEqualsWithDelta(0.03, $progress->costUsd, 0.0001);

        $journal->stage('fix', 'started');
        self::assertTrue($tail->poll());
        self::assertSame('fix 2/3 · 2.0k tokens', $tail->snapshot()->summary(), 'a new stage starts its agent counts over');

        $journal->runEnded('paused', 2000, 0.03);
        self::assertTrue($tail->poll());
        self::assertSame('paused', $tail->snapshot()->ended);
        self::assertFalse($tail->poll(), 'nothing new, nothing read');
    }

    public function testTheTailReadsInBoundedWholeLines(): void
    {
        $journal = WorkflowProgressJournal::forRun($this->dir, 'plan-00000002-1');
        $journal->runStarted('plan-00000002-1', 'demo', ['a']);
        for ($i = 0; $i < 50; $i++) {
            $journal->agentStarted('a-' . $i, 'coder');
        }
        $tail = WorkflowProgressTail::at($journal->path());

        $tail->poll(400);
        $partial = $tail->snapshot()->running;
        self::assertGreaterThan(0, $partial);
        self::assertLessThan(50, $partial, 'one poll read one bounded slice');

        self::assertSame(50, $tail->drain()->running, 'drain reads on to the end');
        self::assertGreaterThan(1, $tail->reads());
    }

    public function testALineLongerThanTheWindowIsSkippedNotStalledOn(): void
    {
        $path = WorkflowProgressJournal::pathFor($this->dir, 'plan-00000003-1');
        file_put_contents($path, str_repeat('x', 1000) . "\n" . json_encode(['e' => 'run', 'name' => 'demo', 'stages' => ['a']]) . "\n");
        $tail = WorkflowProgressTail::at($path);

        $tail->drain();

        self::assertSame('demo', $tail->snapshot()->name);
    }

    public function testAnEmptyProgressSaysNothingAndALabelWordsTheCounts(): void
    {
        self::assertTrue((new WorkflowProgress())->isEmpty());
        self::assertSame('', (new WorkflowProgress())->summary());

        $progress = new WorkflowProgress(name: 'demo', stages: ['a', 'b'], stage: 'b', stageIndex: 2, stageCount: 2, running: 2, failed: 1, tokens: 1_260_000);
        self::assertFalse($progress->isEmpty());
        self::assertSame('b 2/2 · 2 running · 1 failed · 1.3M tokens', $progress->summary());
        self::assertSame('b 2/2 · running=2 · failed=1 · tokens=1.3M', $progress->summary(static fn (string $part, string $count): string => $part . '=' . $count));
    }

    public function testTheObserverJournalsEachAgentAndKeepsItsTranscript(): void
    {
        $journal = WorkflowProgressJournal::forRun($this->dir, 'plan-00000006-1');
        $observer = new WorkflowAgentObserver($journal, 'plan-00000006-1', $this->dir . '/subagents');
        $agent = new SubAgent(
            id: 'scan-1',
            agent: new Agent(name: 'coder', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'scan the tree',
        );

        $observer->started($agent);
        $observer->settled($agent, new AgentResult(agentId: 'scan-1', status: AgentStatus::Completed, output: 'found 3', tokensUsed: 900, completedAt: new \DateTimeImmutable()));

        $tail = WorkflowProgressTail::at($journal->path());
        $tail->drain();
        self::assertSame(1, $tail->snapshot()->ok);
        self::assertSame(900, $tail->snapshot()->tokens);
        $transcript = $this->dir . '/subagents/plan-00000006-1/scan-1.jsonl';
        self::assertFileExists($transcript);
        $log = (string) file_get_contents($transcript);
        self::assertStringContainsString('scan the tree', $log);
        self::assertStringContainsString('found 3', $log);
        @unlink($transcript);
        @rmdir(\dirname($transcript));
        @rmdir($this->dir . '/subagents');
    }

    public function testAResumeRequestIsReadOnceAndIsPrivate(): void
    {
        $token = WorkflowResumeRequest::write($this->dir, 'plan-00000004-1', "stages: []\n", ['k' => 'v']);
        $path = WorkflowResumeRequest::pathFor($this->dir, 'plan-00000004-1');
        self::assertSame(0o600, fileperms($path) & 0o777);

        self::assertSame(['plan' => "stages: []\n", 'saved' => false, 'context' => ['k' => 'v']], WorkflowResumeRequest::take($this->dir, 'plan-00000004-1', $token));
        self::assertNull(WorkflowResumeRequest::take($this->dir, 'plan-00000004-1', $token), 'taken once');
    }

    /**
     * An edit staged for one daemon is never run by another: a daemon with
     * another token, or with none (an id-only resume), finds it stale and
     * removes it unrun.
     */
    public function testAResumeRequestIsTakenOnlyByTheDaemonItWasStagedFor(): void
    {
        $runId = 'plan-00000007-1';
        foreach ([str_repeat('0', 32), null] as $other) {
            WorkflowResumeRequest::write($this->dir, $runId, "stages: []\n", null);

            self::assertNull(WorkflowResumeRequest::take($this->dir, $runId, $other));
            self::assertFileDoesNotExist(WorkflowResumeRequest::pathFor($this->dir, $runId), 'the stale edit is gone, not left for later');
        }
    }

    /**
     * A run id from outside the process names no path: one that climbs is
     * refused before the journal or the staged resume is built from it.
     */
    public function testARunIdThatClimbsNamesNoFile(): void
    {
        file_put_contents($this->dir . '/victim' . WorkflowResumeRequest::SUFFIX, '{"runId":"../victim"}');

        self::assertNull(WorkflowResumeRequest::take($this->dir . '/records', '../victim', null));
        self::assertFileExists($this->dir . '/victim' . WorkflowResumeRequest::SUFFIX, 'nothing outside the record directory is removed');
        self::assertFalse(WorkflowRunId::isValid('plan-00000001-1/../../x'));
        self::assertTrue(WorkflowRunId::isValid('plan-0a1b2c3d-12'));

        $this->expectException(\InvalidArgumentException::class);
        WorkflowProgressJournal::forRun($this->dir . '/records', '../../outside/evil');
    }

    /**
     * A tail part-way through the journal when it rotates still folds the
     * lines written to the old file after its last read: an agent's settle
     * there is not lost, so the running count does not stay high.
     */
    public function testARotationMidReadLosesNoSettle(): void
    {
        $journal = WorkflowProgressJournal::forRun($this->dir, 'plan-00000008-1');
        $journal->runStarted('plan-00000008-1', 'demo', ['a']);
        $journal->stage('a', 'started');
        $journal->agentStarted('a-1', 'coder');
        $journal->agentStarted('a-2', 'coder');
        $pad = json_encode(['e' => 'pad', 'x' => str_repeat('p', 1000)]) . "\n";
        clearstatcache();
        $room = WorkflowProgressJournal::MAX_BYTES - (int) filesize($journal->path()) - 10;
        file_put_contents($journal->path(), str_repeat($pad, intdiv($room, \strlen($pad))), FILE_APPEND);
        clearstatcache();
        // Topped up to just under the bound, so the next line crosses it.
        $short = WorkflowProgressJournal::MAX_BYTES - (int) filesize($journal->path()) - 20;
        file_put_contents($journal->path(), json_encode(['e' => 'pad', 'x' => str_repeat('p', max(0, $short - 20))]) . "\n", FILE_APPEND);
        $tail = WorkflowProgressTail::at($journal->path());
        $tail->drain();
        self::assertSame(2, $tail->snapshot()->running);

        $journal->agentSettled('a-1', 'coder', 'completed', 10, 0.0);
        $journal->agentSettled('a-2', 'coder', 'completed', 10, 0.0);
        self::assertFileExists($journal->path() . '.1', 'the second settle rotated the journal');

        $tail->drain();
        self::assertSame(0, $tail->snapshot()->running, 'the settle left in the rotated file was read');
        self::assertSame(2, $tail->snapshot()->ok);
    }

    /** A killed writer, or a full disk, leaves part of a line: the next one, often the run's last word, must stand. */
    public function testALineAfterATornOneIsRead(): void
    {
        $path = $this->dir . '/plan-0000000a-1.progress.jsonl';
        $journal = WorkflowProgressJournal::at($path);
        $journal->agentStarted('a', 'x');
        file_put_contents($path, '{"e":"agent","t":17', FILE_APPEND);
        $tail = WorkflowProgressTail::at($path);
        self::assertSame(1, $tail->drain()->running);

        $journal->agentSettled('a', 'x', 'failed', 5, 0.0, 'killed');
        $journal->runEnded('failed', 5, 0.0);

        self::assertSame(['failed', 1], [$tail->drain()->ended, $tail->snapshot()->failed]);
        self::assertSame(1, WorkflowProgressTail::at($path)->drain()->failed);
    }

    public function testARotatedFileThatEndsInATornLineIsReadPast(): void
    {
        $path = $this->dir . '/plan-0000000a-1.progress.jsonl';
        $journal = WorkflowProgressJournal::at($path);
        $journal->agentStarted('a', 'x');
        file_put_contents($path, '{"e":"agent","t":17', FILE_APPEND);
        rename($path, $path . '.1');
        $journal->agentSettled('a', 'x', 'completed', 5, 0.0);

        $progress = WorkflowProgressTail::fromOldest($path)->drain();

        self::assertSame([0, 1], [$progress->running, $progress->ok]);
    }

    /**
     * The size check, the rotation and the append happen under the journal's
     * lock, so a writer waits while another holds it — two writers can never
     * both rotate, and no line lands in a file already renamed away.
     */
    public function testAWriterWaitsForTheJournalLock(): void
    {
        if (!\function_exists('proc_open')) {
            self::markTestSkipped('needs proc_open');
        }
        $journal = WorkflowProgressJournal::forRun($this->dir, 'plan-00000009-1');
        $journal->runStarted('plan-00000009-1', 'demo', []);
        $lock = fopen($journal->path() . WorkflowProgressJournal::LOCK_SUFFIX, 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        $script = $this->dir . '/writer.php';
        file_put_contents($script, '<?php require $argv[1]; touch($argv[2] . ".ready"); '
            . '\\SugarCraft\\Code\\Workflows\\WorkflowProgressJournal::at($argv[2])->runEnded("completed", 1, 0.0);');
        $log = $this->dir . '/writer.log';
        $child = proc_open(
            [PHP_BINARY, $script, \dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php', $journal->path()],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
        );
        self::assertIsResource($child);
        fclose($pipes[0]);
        try {
            for ($i = 0; $i < 1000 && !is_file($journal->path() . '.ready'); $i++) {
                \SugarCraft\Code\Tests\Support\SupervisorPump::pace(0.01);
            }
            self::assertFileExists($journal->path() . '.ready', (string) @file_get_contents($log));
            \SugarCraft\Code\Tests\Support\SupervisorPump::pace(0.3);
            self::assertStringNotContainsString('"e":"end"', (string) file_get_contents($journal->path()), 'the writer waits for the lock');
            self::assertTrue(proc_get_status($child)['running']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            for ($i = 0; $i < 1000 && proc_get_status($child)['running']; $i++) {
                \SugarCraft\Code\Tests\Support\SupervisorPump::pace(0.01);
            }
            proc_close($child);
        }
        self::assertStringContainsString('"e":"end"', (string) file_get_contents($journal->path()), 'and writes once it has it');
    }

    public function testPruningARunRemovesItsSidecarsAndTranscripts(): void
    {
        $runId = 'plan-00000005-1';
        WorkflowProgressJournal::forRun($this->dir, $runId)->runStarted($runId, 'demo', []);
        WorkflowResumeRequest::write($this->dir, $runId, null, ['k' => 'v']);
        WorkflowRunLease::acquire($this->dir, $runId);
        file_put_contents(WorkflowRunSidecars::reportPath($this->dir, $runId), 'report');
        $transcripts = $this->dir . '/subagents';
        mkdir($transcripts . '/' . $runId, 0o700, true);
        file_put_contents($transcripts . '/' . $runId . '/a-1.jsonl', '{}');
        mkdir($transcripts . '/plan-00000005-2', 0o700);

        WorkflowRunSidecars::remove($this->dir, $runId, $transcripts);

        self::assertSame([], glob($this->dir . '/' . $runId . '*') ?: []);
        self::assertDirectoryDoesNotExist($transcripts . '/' . $runId, 'the transcripts go with the record');
        self::assertDirectoryExists($transcripts . '/plan-00000005-2', 'and only that run\'s');
        rmdir($transcripts . '/plan-00000005-2');
        rmdir($transcripts);
    }
}
