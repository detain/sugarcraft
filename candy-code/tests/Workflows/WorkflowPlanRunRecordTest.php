<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Workflows\ContextKeyReads;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowNotRunningException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowRunEntry;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowRunRetention;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Code\Tests\Support\HostFs;
use SugarCraft\Code\Workflows\WorkflowTask;

/**
 * wf-impl P1-8: Workflow-tool plan runs leave a resumable record —
 * `plan-<sha8>-<n>` IDs, the stored plan beside the record, the record kept
 * at every terminal, and a resume that carries the longest unchanged prefix.
 */
final class WorkflowPlanRunRecordTest extends TestCase
{
    private string $tempDir;
    private WorkflowRegistry $registry;

    /** @var list<string> */
    public array $prompts = [];

    /** @var list<string> prompt prefixes that fail */
    public array $failing = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/candy_code_wf_planrun_' . uniqid('', true);
        mkdir($this->tempDir . '/workflows', 0755, true);
        $this->registry = new WorkflowRegistry($this->tempDir . '/workflows');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($this->tempDir);
    }

    /** @internal the fake executor's body */
    public function dispatch(SubAgent $agent): AgentResult
    {
        $this->prompts[] = $agent->task;
        foreach ($this->failing as $prefix) {
            if (str_starts_with($agent->task, $prefix)) {
                return new AgentResult(agentId: $agent->id, status: AgentStatus::Failed, error: new \RuntimeException('boom'), completedAt: new \DateTimeImmutable());
            }
        }

        return new AgentResult(agentId: $agent->id, status: AgentStatus::Completed, output: 'OUT[' . $agent->task . ']', tokensUsed: 100, completedAt: new \DateTimeImmutable());
    }

    /** Also the plan {@see \SugarCraft\Code\Tests\Tools\WorkflowToolResumeTest} runs: one provider, not two copies. */
    public const PLAN = "name: tri\nstages:\n  - name: a\n    prompt: do a\n  - name: b\n    prompt: 'do b after {{a.output}}'\n  - name: c\n    prompt: do c\n";

    public function testAPlanRunGetsADigestIdAndKeepsItsCompletedRecordAndPlan(): void
    {
        $result = $this->runPlan(self::PLAN);

        $digest = substr(hash('sha256', self::PLAN), 0, 8);
        self::assertTrue($result->isSuccess());
        self::assertSame("plan-{$digest}-1", $result->workflowId);

        $record = $this->record($result->workflowId);
        self::assertSame('completed', $record['status']);
        self::assertTrue($record['planRun']);
        self::assertSame(3, $record['stagesCompleted']);
        self::assertSame(['a', 'b', 'c'], array_keys($record['planStageHashes']));
        HostFs::assertModeBits(0600, $this->runningDir() . '/' . $result->workflowId . '.json');

        $stored = json_decode((string) file_get_contents($this->runningDir() . '/' . $result->workflowId . '.plan'), true);
        self::assertSame(self::PLAN, $stored['plan']);
        self::assertSame(['k' => 'v'], $stored['context']);

        self::assertSame(WorkflowStatus::Completed, $this->engine()->status($result->workflowId), 'a fresh engine reads the kept record');
        self::assertSame("plan-{$digest}-2", $this->runPlan(self::PLAN)->workflowId, 'the same plan again is the next n');
    }

    public function testSamePlanSameContextCarriesEveryStageAtNoCost(): void
    {
        $first = $this->runPlan(self::PLAN);
        $this->prompts = [];

        $again = $this->engine()->resumePlan($first->workflowId, $this->registry->fromYamlString(self::PLAN), self::PLAN, ['k' => 'v']);

        self::assertTrue($again->isSuccess());
        self::assertSame([], $this->prompts, 'nothing was dispatched');
        self::assertSame(3, $again->stagesCarried);
        self::assertSame(0, $again->totalTokens, 'carried stages cost nothing this call');
        self::assertSame($first->workflowId, $again->workflowId, 'the run keeps its ID');
        self::assertCount(3, $again->stageResults);
    }

    public function testAnEditedStageAndEverythingAfterItRunLive(): void
    {
        $first = $this->runPlan(self::PLAN);
        $this->prompts = [];

        $edited = str_replace('do b after', 'do B after', self::PLAN);
        $again = $this->engine()->resumePlan($first->workflowId, $this->registry->fromYamlString($edited), $edited, null);

        self::assertTrue($again->isSuccess());
        self::assertSame(1, $again->stagesCarried);
        self::assertSame(['do B after OUT[do a]', 'do c'], $this->prompts, 'c is unchanged but downstream of the edit, so it re-runs (prefix rule)');
        self::assertSame(200, $again->totalTokens);

        $stored = json_decode((string) file_get_contents($this->runningDir() . '/' . $first->workflowId . '.plan'), true);
        self::assertSame($edited, $stored['plan'], 'the stored plan follows the edit, so a TUI resume runs what was last asked');
    }

    public function testAFailedRunIsKeptAndResumesFromTheFailure(): void
    {
        $this->failing = ['do b'];
        $first = $this->runPlan(self::PLAN);
        self::assertSame(WorkflowStatus::Failed, $first->status);
        self::assertSame('failed', $this->record($first->workflowId)['status']);

        $this->failing = [];
        $this->prompts = [];
        // The registry door (`/workflow resume <runId>`) reaches the same
        // plan resume, from the stored plan.
        $again = $this->engine()->resume($first->workflowId);

        self::assertTrue($again->isSuccess());
        self::assertSame(['do b after OUT[do a]', 'do c'], $this->prompts);
        self::assertSame('completed', $this->record($first->workflowId)['status'], 'the record is kept, not consumed');
    }

    public function testAStageReadsTheKeysItsTokensAndItsListName(): void
    {
        $stage = ['name' => 's', 'type' => 'map', 'from' => ['context' => 'rows'], 'steps' => [['name' => 'a', 'task' => new WorkflowTask('coder', 'do {{item.id}} in {{mode}}, {{spec.output}}, not {mood}', ['Read'])]]];

        self::assertSame(['rows', 'mode', 'spec'], ContextKeyReads::of($stage, ['rows', 'mode', 'mood', 'spec', 'id', 'coder']));
        self::assertSame(['mode'], ContextKeyReads::of($stage, ['rows', 'mode'], items: false), 'a changed list alone does not change what is done with an item');

        $before = ContextKeyReads::identities(['a' => 1, 'b' => 2, 'c' => 3], json_encode(...));
        $changed = ContextKeyReads::changed($before, ContextKeyReads::identities(['c' => 3, 'a' => 9, 'd' => 4], json_encode(...)));
        sort($changed);
        self::assertSame(['a', 'b', 'd'], $changed);
    }

    /** @return iterable<string, array{string, int}> the plan, and what a resume with another `k` carries of it */
    public static function readersOfAKey(): iterable
    {
        yield 'nobody' => [self::PLAN, 3];
        yield 'the first stage' => [str_replace("'do b", "'do b {{k}}", str_replace('prompt: do a', "prompt: 'do a {{k}}'", self::PLAN)), 0];
        yield 'the last stage' => [str_replace('prompt: do c', "prompt: 'do c {{k}}'", self::PLAN), 2];
        yield 'a fan-out over it' => ["stages:\n  - {name: a, prompt: do a}\n  - {name: each, type: map, from: {context: k}, steps: [{name: s, prompt: 'x {{item}}'}]}\n", 1];
        yield 'a command' => ["stages:\n  - {name: a, prompt: do a}\n  - {name: run, type: command, command: [echo, '{{k}}']}\n", 1];
        yield 'a value handed to an included workflow' => ["stages:\n  - {name: a, prompt: do a}\n  - {name: in, uses: inner, with: {v: ['{{k}}']}}\n", 1];
    }

    /** @dataProvider readersOfAKey */
    public function testAChangedKeyCostsTheStagesFromTheFirstThatReadsIt(string $plan, int $carried): void
    {
        file_put_contents($this->tempDir . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: i, prompt: 'in {{v}}'}\n");
        $workflow = $this->registry->fromYamlString($plan);
        $engine = $this->engine();
        $first = $engine->runPlan($workflow, $plan, ['k' => ['v']]);
        self::assertTrue($first->isSuccess(), (string) $first->firstFailure()?->error);
        $this->prompts = [];

        self::assertSame($carried, $this->engine()->resumePreview($first->workflowId, $workflow, ['k' => ['other']])?->carried);
        $again = $this->engine()->resumePlan($first->workflowId, $workflow, $plan, ['k' => ['other']]);

        self::assertSame($carried, $again->stagesCarried);
        self::assertTrue($again->isSuccess(), (string) $again->firstFailure()?->error);
    }

    public function testAWhenSkipIsCarriedAsASettledFact(): void
    {
        $plan = "stages:\n  - name: a\n    prompt: do a\n  - name: s\n    prompt: do s\n    when: {stage: a, equals: never}\n  - name: c\n    prompt: do c\n";
        $first = $this->runPlan($plan);
        self::assertSame(WorkflowStatus::Skipped, $first->stageResults[1]->status);
        $this->prompts = [];

        $again = $this->engine()->resumePlan($first->workflowId, $this->registry->fromYamlString($plan), $plan, null);
        self::assertSame(3, $again->stagesCarried);
        self::assertSame([], $this->prompts);
    }

    public function testUnknownForeignAndMalformedIdsAreRefusedWithNothingDispatched(): void
    {
        $engine = $this->engine();
        foreach (['plan-deadbeef-9', 'deploy-1234abcd', '../plan-x'] as $id) {
            try {
                $engine->resumePlan($id);
                self::fail("{$id} should be refused");
            } catch (WorkflowNotRunningException $e) {
                self::assertStringContainsString('nothing was dispatched', strtolower($e->getMessage()));
            }
        }

        // A saved workflow's record under a plan-looking name is still foreign.
        mkdir($this->runningDir(), 0700, true);
        file_put_contents($this->runningDir() . '/plan-0000aaaa-1.json', json_encode(['workflowId' => 'plan-0000aaaa-1', 'workflowPath' => 'x', 'status' => 'paused']));
        try {
            $engine->resumePlan('plan-0000aaaa-1');
            self::fail('a non-plan record must be refused');
        } catch (WorkflowNotRunningException $e) {
            self::assertStringContainsString("saved workflow's run", $e->getMessage());
        }
        self::assertSame([], $this->prompts);
    }

    public function testARunBelongsToTheSessionThatStartedItWhoeverResumesIt(): void
    {
        $engine = $this->engine();
        $engine->setSession('first');
        $run = $engine->runPlan($this->registry->fromYamlString(self::PLAN), self::PLAN);
        self::assertSame('first', $this->record($run->workflowId)['session']);

        $later = $this->engine();
        $later->setSession('second');
        $told = [];
        $later->setRunStartedSink(static function (string $runId, Workflow $workflow, ?string $session) use (&$told): void {
            $told[] = $session;
        });
        $later->resumePlan($run->workflowId);

        self::assertSame(['first'], $told);
        self::assertSame('first', $this->record($run->workflowId)['session']);
        self::assertSame([$run->workflowId], array_map(static fn (WorkflowRunEntry $entry): string => $entry->id, WorkflowRunCatalog::in($this->runningDir())->ofSession('first')));
    }

    /** A run of a version that did not write its session down is nobody's: a guess would file it under the wrong one. */
    public function testARunWithoutASessionStaysWithoutOne(): void
    {
        $run = $this->runPlan(self::PLAN);
        self::assertArrayNotHasKey('session', $this->record($run->workflowId));

        $engine = $this->engine();
        $engine->setSession('second');
        $engine->resumePlan($run->workflowId);

        self::assertArrayNotHasKey('session', $this->record($run->workflowId));
    }

    /** An id read earlier must never come back as another run's, however many were deleted since. */
    public function testAPrunedRunsIdIsNeverGivenOutAgain(): void
    {
        $plan = "stages:\n  - name: a\n    prompt: do a\n    capture: true\n";
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $ids[] = $this->runPlan($plan)->workflowId;
            // Long enough ago to be deleted by the hundredth newer run.
            foreach (glob($this->runningDir() . '/' . end($ids) . '.{plan,json}', GLOB_BRACE) ?: [] as $file) {
                touch($file, time() - 30 * 86_400 + $i);
            }
            if ($i === 9) {
                $this->fillWithNewerRuns(WorkflowRunRetention::KEEP_RUNS);
            }
        }

        self::assertCount(25, array_unique($ids));
        self::assertFileDoesNotExist($this->runningDir() . '/' . $ids[0] . '.json');
        self::assertDirectoryDoesNotExist($this->runningDir() . '/' . $ids[0] . '.stages', 'its captures go with it');
        $this->prompts = [];
        foreach (['resumePlan', 'resume', 'status'] as $verb) {
            try {
                $this->engine()->{$verb}($ids[0]);
                self::fail("{$verb} of a pruned run must be refused");
            } catch (WorkflowNotRunningException $e) {
                self::assertStringContainsString("Run {$ids[0]} was pruned", $e->getMessage());
            }
        }
        self::assertSame([], $this->prompts);
    }

    /** Only the count remembers the highest number once its run is gone. */
    public function testTheNumberAfterAPrunedLastRunIsANewOne(): void
    {
        $first = $this->runPlan(self::PLAN)->workflowId;
        $last = $this->runPlan(self::PLAN)->workflowId;
        foreach (glob($this->runningDir() . '/' . substr($first, 0, -1) . '*.{plan,json}', GLOB_BRACE) ?: [] as $file) {
            touch($file, time() - 30 * 86_400);
        }
        $this->fillWithNewerRuns(WorkflowRunRetention::KEEP_RUNS);

        $this->runPlan("stages:\n  - name: other\n    prompt: do other\n");

        self::assertFileDoesNotExist($this->runningDir() . '/' . $last . '.plan');
        self::assertSame(substr($first, 0, -1) . '3', $this->runPlan(self::PLAN)->workflowId);
    }

    /** Old runs are none of a new one's business: whatever goes wrong with them, it starts. */
    public function testARunStartsWhateverStopsThePruning(): void
    {
        $this->runPlan(self::PLAN);
        $old = $this->runningDir() . '/plan-0000eeee-1.plan';
        file_put_contents($old, '{}');
        touch($old, time() - 30 * 86_400);
        $log = ini_set('error_log', $this->tempDir . '/error.log');
        $thrown = 0;
        // A host whose error handler throws, `@` or not.
        set_error_handler(static function (int $level, string $message) use (&$thrown): bool {
            if (str_contains($message, 'plan-0000eeee-1')) {
                $thrown++;

                throw new \ErrorException($message);
            }

            return false;
        });

        try {
            $run = $this->runPlan(self::PLAN);
        } finally {
            restore_error_handler();
            ini_set('error_log', (string) $log);
        }

        self::assertTrue($run->isSuccess());
        self::assertGreaterThan(0, $thrown);
        self::assertStringContainsString('old workflow runs were not pruned', (string) file_get_contents($this->tempDir . '/error.log'));
    }

    /** A resume that waited for the lease of a run being deleted must not bring half of it back. */
    public function testAResumeThatWaitedForThePruneIsRefused(): void
    {
        if (!is_readable('/proc/locks')) {
            self::markTestSkipped('/proc/locks says when the resume is waiting');
        }
        $id = $this->runPlan(self::PLAN)->workflowId;
        $lease = WorkflowRunLease::pathFor($this->runningDir(), $id);
        $prune = <<<'PHP'
            $lease = fopen($argv[1], 'c+');
            flock($lease, LOCK_EX);
            echo "held\n";
            $waiting = '/-> FLOCK\s+ADVISORY\s+WRITE\s+' . $argv[2] . '\s/';
            for ($i = 0; $i < 2000 && preg_match($waiting, file_get_contents('/proc/locks')) !== 1; $i++) {
                usleep(5000);
            }
            array_map('unlink', [...array_slice($argv, 3), $argv[1]]);
            PHP;
        $base = $this->runningDir() . '/' . $id;
        $child = proc_open([PHP_BINARY, '-r', $prune, '--', $lease, (string) getmypid(), $base . '.plan', $base . '.json'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        self::assertSame("held\n", fgets($pipes[1]));
        $this->prompts = [];

        try {
            $this->engine()->resumePlan($id);
            self::fail('a deleted run cannot be resumed');
        } catch (WorkflowNotRunningException $e) {
            self::assertStringContainsString("Run {$id} was pruned", $e->getMessage());
        } finally {
            fclose($pipes[1]);
            proc_close($child);
        }
        self::assertSame([], $this->prompts);
        self::assertFileDoesNotExist($base . '.plan');
    }

    private function fillWithNewerRuns(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            file_put_contents($this->runningDir() . '/plan-0000ffff-' . $i . '.plan', '{}');
        }
    }

    public function testABudgetPauseIsKeptPausedAndResumesUnderARaisedBudget(): void
    {
        $first = $this->engine()->runPlan($this->registry->fromYamlString(self::PLAN), self::PLAN, [], null, 150);
        self::assertSame(WorkflowStatus::Paused, $first->status);
        self::assertSame('paused', $this->record($first->workflowId)['status']);

        $this->prompts = [];
        $again = $this->engine()->resumePlan($first->workflowId, budgetTokens: 1000);
        self::assertTrue($again->isSuccess());
        self::assertGreaterThanOrEqual(1, $again->stagesCarried);
    }

    /** @param array<string, mixed> $context */
    private function runPlan(string $plan, array $context = ['k' => 'v']): \SugarCraft\Code\Workflows\WorkflowResult
    {
        return $this->engine()->runPlan($this->registry->fromYamlString($plan), $plan, $context);
    }

    private function runningDir(): string
    {
        return $this->tempDir . '/workflows/.running';
    }

    /** @return array<string, mixed> */
    private function record(string $runId): array
    {
        $data = json_decode((string) file_get_contents($this->runningDir() . '/' . $runId . '.json'), true);
        self::assertIsArray($data);

        return $data;
    }

    private function engine(): WorkflowEngine
    {
        $test = $this;
        $executor = new class ($test) implements ExecutorInterface {
            public function __construct(private readonly WorkflowPlanRunRecordTest $test)
            {
            }

            public function execute(SubAgent $agent, CompleteRequest $request): AgentResult
            {
                return $this->test->dispatch($agent);
            }

            public function executeStream(SubAgent $agent, CompleteRequest $request): \Generator
            {
                yield $this->execute($agent, $request);
            }

            public function cancel(string $agentId): void
            {
            }

            public function cancelAll(): void
            {
            }
        };

        return new WorkflowEngine($this->registry, new AgentWorkerPool(executor: $executor), environmentRoot: $this->tempDir);
    }
}
