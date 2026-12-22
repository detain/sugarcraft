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
use SugarCraft\Code\Support\ProcessTree;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowNotRunningException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResumeRequest;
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

    /** Until its parent asks for its exit status, a killed process keeps its pid and its start time. */
    public function testAKilledHolderNobodyHasReapedDoesNotHoldTheRun(): void
    {
        $child = proc_open([PHP_BINARY, '-n', '-r', 'echo "up\n"; fgets(STDIN);'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        $pid = proc_get_status($child)['pid'];
        try {
            self::assertSame("up\n", fgets($pipes[1]));
            $started = BackgroundSupervisor::procStartTime($pid);
            if ($started === null) {
                self::markTestSkipped('no /proc to read a state from');
            }
            @mkdir($this->runningDir(), 0o700, true);
            file_put_contents(WorkflowRunLease::pathFor($this->runningDir(), 'plan-00000001-1'), (string) json_encode(['pid' => $pid, 'pidStartedAt' => $started]));
            self::assertSame($pid, WorkflowRunLease::liveHolder($this->runningDir(), 'plan-00000001-1'));

            posix_kill($pid, SIGKILL);
            // Its files are closed a moment before it is a zombie.
            self::assertSame('', stream_get_contents($pipes[1]));
            $deadline = hrtime(true) + 10_000_000_000;
            while ((ProcessTree::stat($pid)['state'] ?? '') !== 'Z' && hrtime(true) < $deadline) {
                $none = [$pipes[1]];
                $write = $except = null;
                stream_select($none, $write, $except, 0, 1_000);
            }

            self::assertSame('Z', ProcessTree::stat($pid)['state'] ?? null, 'nobody has reaped it');
            self::assertSame($started, BackgroundSupervisor::procStartTime($pid));
            self::assertNull(WorkflowRunLease::liveHolder($this->runningDir(), 'plan-00000001-1'));
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($child);
        }
    }

    public function testTheDriverHoldsTheLeaseWhileItRunsAndGivesItBackAfter(): void
    {
        $engine = $this->engine();
        $result = $engine->runPlan($this->registry->fromYamlString(self::LEASE_PLAN), self::LEASE_PLAN);

        self::assertTrue($result->isSuccess());
        self::assertSame((int) getmypid(), $this->leaseSeen[0]['pid'] ?? null, 'the running stage saw this process hold the lease');
        self::assertFileDoesNotExist(WorkflowRunLease::pathFor($this->runningDir(), $result->workflowId), 'released at the end');
    }

    /**
     * A resume that throws after it took the lease — a stored plan that no
     * longer parses, a reserved context key — gives the lease back, so this
     * process does not hold the run for the rest of its life.
     */
    public function testAResumeThatThrowsGivesTheLeaseBack(): void
    {
        $engine = $this->engine();
        $runId = $engine->claimPlanRun(self::LEASE_PLAN);
        $lease = WorkflowRunLease::pathFor($this->runningDir(), $runId);

        $caught = null;
        try {
            $engine->resumePlan($runId, null, null, ['@bad' => 1]);
        } catch (\InvalidArgumentException $e) {
            $caught = $e;
        }
        self::assertNotNull($caught, 'a reserved key was refused');
        self::assertFileDoesNotExist($lease, 'a refused context leaves no lease');

        $planFile = $this->runningDir() . '/' . $runId . '.plan';
        $stored = json_decode((string) file_get_contents($planFile), true);
        $stored['plan'] = "name: lease\nstages: [[[ not yaml";
        file_put_contents($planFile, (string) json_encode($stored));
        $caught = null;
        try {
            $engine->resumePlan($runId);
        } catch (WorkflowLoadException $e) {
            $caught = $e;
        }
        self::assertNotNull($caught, 'an unparsable plan was refused');
        self::assertFileDoesNotExist($lease, 'an unparsable plan leaves no lease');
        self::assertNull(WorkflowRunLease::liveHolder($this->runningDir(), $runId, true));
        self::assertSame([], $this->prompts);
    }

    public function testARunThatThrowsBeforeItsFirstStageGivesTheLeaseBack(): void
    {
        $engine = $this->engine();
        $engine->setRunStartedSink(static function (string $runId): void {
            throw new \RuntimeException('sink failed for ' . $runId);
        });

        $caught = null;
        try {
            $engine->runPlan($this->registry->fromYamlString(self::LEASE_PLAN), self::LEASE_PLAN);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        self::assertNotNull($caught, 'the sink threw');
        $runId = substr($caught->getMessage(), \strlen('sink failed for '));
        self::assertFileDoesNotExist(WorkflowRunLease::pathFor($this->runningDir(), $runId));
    }

    /**
     * An edit staged for a daemon that never took it (it failed to boot, or
     * was stopped first) is discarded by a newer resume here, so it can never
     * run later in place of what this resume ran.
     */
    public function testAResumeDiscardsAnEditStagedForADaemonThatNeverTookIt(): void
    {
        $engine = $this->engine();
        $runId = $engine->claimPlanRun(self::LEASE_PLAN);
        WorkflowResumeRequest::write($this->runningDir(), $runId, "name: lease\nstages:\n  - name: a\n    prompt: stale edit\n", null);

        $result = $engine->resumePlan($runId);

        self::assertTrue($result->isSuccess());
        self::assertSame(['do a'], $this->prompts);
        self::assertFileDoesNotExist(WorkflowResumeRequest::pathFor($this->runningDir(), $runId), 'the stale edit cannot run later');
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
