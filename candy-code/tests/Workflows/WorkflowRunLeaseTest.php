<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowNotRunningException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunLease;

/**
 * One driver per plan run: the process executing a run holds its lease from
 * the moment it claims or resumes it, and a second driver — a foreground
 * resume while the daemon runs it, or two daemons — is refused instead of
 * executing the same stages twice against the same record.
 */
final class WorkflowRunLeaseTest extends TestCase
{
    private const LEASE_PLAN = "name: lease\nstages:\n  - name: a\n    prompt: do a\n";

    private string $tempDir;
    private WorkflowRegistry $registry;

    /** @var list<string> */
    public array $prompts = [];

    /** @var list<?array<string, mixed>> the lease as each agent saw it */
    public array $leaseSeen = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/candy_code_wf_lease_' . uniqid('', true);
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
    public function dispatch(SubAgent $agent, string $runId): AgentResult
    {
        $this->prompts[] = $agent->task;
        $lease = json_decode((string) @file_get_contents(WorkflowRunLease::pathFor($this->runningDir(), $runId)), true);
        $this->leaseSeen[] = is_array($lease) ? $lease : null;

        return new AgentResult(agentId: $agent->id, status: AgentStatus::Completed, output: 'done', tokensUsed: 10, completedAt: new \DateTimeImmutable());
    }

    public function testAResumeIsRefusedWhileAnotherLiveProcessDrivesTheRun(): void
    {
        $engine = $this->engine();
        $runId = $engine->claimPlanRun(self::LEASE_PLAN);
        $this->foreignLease($runId, live: true);

        try {
            $engine->resumePlan($runId);
            self::fail('a second driver was let in');
        } catch (WorkflowNotRunningException $e) {
            self::assertStringContainsString('is running in another process (pid ' . posix_getppid() . ')', $e->getMessage());
        }
        self::assertSame([], $this->prompts, 'no stage ran twice');
    }

    public function testALeaseWhoseHolderIsGoneDoesNotHoldTheRun(): void
    {
        $engine = $this->engine();
        $runId = $engine->claimPlanRun(self::LEASE_PLAN);
        $this->foreignLease($runId, live: false);

        self::assertNull(WorkflowRunLease::liveHolder($this->runningDir(), $runId), 'a recycled pid is not the holder');
        $result = $engine->resumePlan($runId);

        self::assertTrue($result->isSuccess());
        self::assertSame(['do a'], $this->prompts);
    }

    public function testTheDriverHoldsTheLeaseWhileItRunsAndGivesItBackAfter(): void
    {
        $engine = $this->engine();
        $result = $engine->runPlan($this->registry->fromYamlString(self::LEASE_PLAN), self::LEASE_PLAN);

        self::assertTrue($result->isSuccess());
        self::assertSame((int) getmypid(), $this->leaseSeen[0]['pid'] ?? null, 'the running stage saw this process hold the lease');
        self::assertFileDoesNotExist(WorkflowRunLease::pathFor($this->runningDir(), $result->workflowId), 'released at the end');
    }

    private function foreignLease(string $runId, bool $live): void
    {
        $pid = posix_getppid();
        $started = BackgroundSupervisor::procStartTime($pid);
        if ($started === null) {
            self::markTestSkipped('no /proc start time to prove a holder with');
        }
        file_put_contents(WorkflowRunLease::pathFor($this->runningDir(), $runId), (string) json_encode([
            'runId' => $runId,
            'pid' => $pid,
            'pidStartedAt' => $live ? $started : $started + 1,
            'acquiredAt' => time(),
        ]));
    }

    private function runningDir(): string
    {
        return $this->tempDir . '/workflows/.running';
    }

    private function engine(): WorkflowEngine
    {
        $executor = new class ($this) implements ExecutorInterface {
            public string $runId = '';

            public function __construct(private readonly WorkflowRunLeaseTest $test)
            {
            }

            public function execute(SubAgent $agent, CompleteRequest $request): AgentResult
            {
                return $this->test->dispatch($agent, $this->runId);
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

        $engine = new WorkflowEngine($this->registry, new AgentWorkerPool(executor: $executor), environmentRoot: $this->tempDir);
        $engine->setRunStartedSink(static function (string $runId) use ($executor): void {
            $executor->runId = $runId;
        });

        return $engine;
    }
}
