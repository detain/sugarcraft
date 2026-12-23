<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\LocalWorkflowRun;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Workflows\Tasks;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;

/**
 * Sessions of one server share the workflow engine, and each has its own
 * permission gate: a run is judged by the gate of the session that started it
 * from start to end, whatever another session does meanwhile.
 */
final class WorkflowRunGateTest extends TestCase
{
    private WorkflowEngine $engine;

    /** What a stage's agent does for real: the bound session's backend, with its gate. */
    private EngineExecutor $stages;

    /** @var list<array{0: ?PermissionGate, 1: ?EngineBackend}> what each stage's agent was held to, in order */
    private array $heldTo = [];

    private PermissionGate $launch;

    protected function setUp(): void
    {
        $registry = new WorkflowRegistry();
        $registry->register((new WorkflowBuilder())->name('plan')->description('Waits in both stages')
            ->stage('first', Tasks::agent('coder')->prompt('Work'))
            ->stage('second', Tasks::agent('coder')->prompt('Work'))
            ->build());
        $this->stages = new EngineExecutor();
        $executor = $this->createMock(ExecutorInterface::class);
        $executor->method('execute')->willReturnCallback(function (SubAgent $agent): AgentResult {
            // Where a real stage waits for its agents, and other sessions go on.
            \Fiber::suspend();
            $this->heldTo[] = [$agent->permissionGate, $this->stages->engine()];

            return new AgentResult($agent->id, AgentStatus::Completed, 'done', tokensUsed: 1, costUsd: 0.0, startedAt: new \DateTimeImmutable(), completedAt: new \DateTimeImmutable());
        });
        $this->launch = new PermissionGate(PermissionMode::Default);
        $this->engine = new WorkflowEngine($registry, new AgentWorkerPool(5, $executor, forkedExecutor: $this->stages), permissionGate: $this->launch);
    }

    #[TestWith([PermissionAction::Allow, PermissionAction::Deny])]
    #[TestWith([PermissionAction::Deny, PermissionAction::Allow])]
    public function testARunKeepsItsOwnGateWhileAnotherSessionStartsOne(PermissionAction $mine, PermissionAction $theirs): void
    {
        $a = self::session($mine);
        $b = self::session($theirs);
        $first = $this->start($a);
        $first->start();

        $second = $this->start($b);
        $refused = null;
        try {
            $second->start();
        } catch (\RuntimeException $e) {
            $refused = $e;
        }
        self::assertStringContainsString('already running', (string) $refused?->getMessage(), 'two runs share the bookkeeping of one engine');
        // What a tab of the terminal does with every message it handles.
        $this->engine->bindEngineBackend($b);
        self::finish($first);

        self::assertSame([[$a->permissionGate(), $a], [$a->permissionGate(), $a]], $this->heldTo);
        self::assertSame($b, $this->stages->engine(), 'the backend handed over meanwhile is there for the next run');

        $this->heldTo = [];
        self::finish($this->start($b));

        self::assertSame([[$b->permissionGate(), $b], [$b->permissionGate(), $b]], $this->heldTo);
    }

    /** Both runs are typed before either has started, which happens on a later tick. */
    #[TestWith([PermissionAction::Allow, PermissionAction::Deny])]
    #[TestWith([PermissionAction::Deny, PermissionAction::Allow])]
    public function testARunTypedBeforeAnotherOneIsStillJudgedByItsOwnGate(PermissionAction $mine, PermissionAction $theirs): void
    {
        $a = self::session($mine);
        $b = self::session($theirs);
        $first = $this->start($a);
        $second = $this->start($b);

        self::finish($first);
        self::finish($second);

        self::assertSame([$a->permissionGate(), $a->permissionGate(), $b->permissionGate(), $b->permissionGate()], array_column($this->heldTo, 0));
    }

    public function testASessionWithoutAGateDoesNotGetTheOneOfTheRunBefore(): void
    {
        self::finish($this->start(self::session(PermissionAction::Allow)));
        $this->heldTo = [];

        self::finish($this->start(EngineBackend::new(new ScriptedProvider([]), 'm')));

        self::assertSame([$this->launch, $this->launch], array_column($this->heldTo, 0));
    }

    /** The gate goes with the run, so a run that failed leaves none behind. */
    public function testARunThatThrowsLeavesNoGateBehind(): void
    {
        $b = self::session(PermissionAction::Allow);
        $run = $this->start(self::session(PermissionAction::Deny));
        $run->start();
        try {
            $run->throw(new \Error('the stage broke'));
        } catch (\Throwable) {
            // However the engine reports it.
        }
        while (!$run->isTerminated()) {
            $run->resume();
        }
        $this->heldTo = [];

        self::finish($this->start($b));

        self::assertSame([$b->permissionGate(), $b->permissionGate()], array_column($this->heldTo, 0));
    }

    private static function session(PermissionAction $bash): EngineBackend
    {
        return EngineBackend::new(new ScriptedProvider([]), 'm')
            ->withPermissionGate(new PermissionGate(PermissionMode::Default, [new PermissionRule('Bash', $bash)]));
    }

    /** @return \Fiber<mixed, mixed, WorkflowResult, mixed> the run as `/workflow run --wait` makes it */
    private function start(EngineBackend $backend): \Fiber
    {
        $local = LocalWorkflowRun::on($this->engine, CommandContext::new(workflowEngine: $this->engine, root: sys_get_temp_dir(), backend: $backend), CancellationSource::new());

        return new \Fiber(fn (): WorkflowResult => $local->execute(fn (): WorkflowResult => $this->engine->run('plan')));
    }

    /** @param \Fiber<mixed, mixed, WorkflowResult, mixed> $run */
    private static function finish(\Fiber $run): void
    {
        $run->isStarted() || $run->start();
        while (!$run->isTerminated()) {
            $run->resume();
        }
        self::assertTrue($run->getReturn()->isSuccess());
    }
}
