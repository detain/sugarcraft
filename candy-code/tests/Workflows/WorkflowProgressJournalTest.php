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
        WorkflowResumeRequest::write($this->dir, 'plan-00000004-1', "stages: []\n", ['k' => 'v']);
        $path = WorkflowResumeRequest::pathFor($this->dir, 'plan-00000004-1');
        self::assertSame(0o600, fileperms($path) & 0o777);

        self::assertSame(['plan' => "stages: []\n", 'context' => ['k' => 'v']], WorkflowResumeRequest::take($this->dir, 'plan-00000004-1'));
        self::assertNull(WorkflowResumeRequest::take($this->dir, 'plan-00000004-1'), 'taken once');
    }

    public function testPruningARunRemovesItsSidecars(): void
    {
        $runId = 'plan-00000005-1';
        WorkflowProgressJournal::forRun($this->dir, $runId)->runStarted($runId, 'demo', []);
        WorkflowResumeRequest::write($this->dir, $runId, null, ['k' => 'v']);
        WorkflowRunLease::acquire($this->dir, $runId);
        file_put_contents(WorkflowRunSidecars::reportPath($this->dir, $runId), 'report');

        WorkflowRunSidecars::remove($this->dir, $runId);

        self::assertSame([], glob($this->dir . '/' . $runId . '*') ?: []);
    }
}
