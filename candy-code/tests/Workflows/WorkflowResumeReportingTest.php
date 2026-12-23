<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Workflows\Tasks;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * What `/workflow resume` and `/workflow pause` TELL the user (AUDIT WF-2).
 *
 * `/workflow resume` printed `**Workflow 'x' resumed and completed**` for every
 * result, so a resumed run that failed again read as a success with
 * `Status: failed` underneath; it also ran synchronously inside `update()`, so
 * the TUI froze for the resumed run's length and the run could not be paused.
 * And a `/workflow run` paused while live reported "completed".
 */
final class WorkflowResumeReportingTest extends TestCase
{
    use \SugarCraft\Code\Tests\Support\DrivesWorkflowRunsTrait;

    private string $tempDir;
    private WorkflowEngine $engine;

    /** Set by a test: b fails while true. */
    public bool $failB = true;

    /** Set by a test: the executor suspends its fiber once, inside stage a. */
    public bool $suspendInA = false;

    /** Set by the executor once it has suspended. */
    public bool $suspended = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/candy_code_wf_resume_report_' . uniqid('', true);
        mkdir($this->tempDir . '/workflows', 0755, true);
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register(
            (new WorkflowBuilder())
                ->name('three')
                ->description('a then b then c')
                ->stage('a', Tasks::agent('coder')->prompt('do a'))
                ->stage('b', Tasks::agent('coder')->prompt('do b using {{a.output}}'))
                ->stage('c', Tasks::agent('coder')->prompt('do c using {{b.output}}'))
                ->build(),
        );

        $test = $this;
        $executor = new class ($test) implements ExecutorInterface {
            public function __construct(private readonly WorkflowResumeReportingTest $test)
            {
            }

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                if ($this->test->suspendInA && str_starts_with($subAgent->task, 'do a') && \Fiber::getCurrent() !== null) {
                    $this->test->suspendInA = false;
                    $this->test->suspended = true;
                    // Stands for AgentWorkerPool::idle() yielding to the loop
                    // while a forked agent works. The loop is stopped first so
                    // the test gets control in that gap rather than on a tick
                    // that has already resumed the fiber.
                    Loop::get()->stop();
                    \Fiber::suspend();
                }

                if ($this->test->failB && str_starts_with($subAgent->task, 'do b')) {
                    return new AgentResult(
                        agentId: $subAgent->id,
                        status: AgentStatus::Failed,
                        error: new \RuntimeException('b broke'),
                        startedAt: new \DateTimeImmutable(),
                        completedAt: new \DateTimeImmutable(),
                    );
                }

                return new AgentResult(
                    agentId: $subAgent->id,
                    status: AgentStatus::Completed,
                    output: 'OUT[' . $subAgent->task . ']',
                    tokensUsed: 10,
                    startedAt: new \DateTimeImmutable(),
                    completedAt: new \DateTimeImmutable(),
                );
            }

            public function executeStream(SubAgent $subAgent, CompleteRequest $request): \Generator
            {
                yield $this->execute($subAgent, $request);
            }

            public function cancel(string $agentId): void
            {
            }

            public function cancelAll(): void
            {
            }
        };

        $this->engine = new WorkflowEngine($registry, new AgentWorkerPool(1, $executor));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    private function reply(string $command): string
    {
        return $this->runWorkflowCommandToReply(new Chat(inputBuf: $command, workflowEngine: $this->engine));
    }

    /** What a command that runs nothing answers at once. */
    private function answer(string $command): string
    {
        [$next, $cmd] = (new Chat(inputBuf: $command, workflowEngine: $this->engine))->update(new KeyMsg(KeyType::Enter, ''));
        self::assertNull($cmd, $command);

        return $next->history[1]->content;
    }

    /** A failed run, paused for recovery; returns the printed run ID. */
    private function pausedFailedRun(): string
    {
        $run = $this->engine->run('three');
        $this->assertSame(WorkflowStatus::Failed, $run->status);
        $this->engine->pause($run->workflowId);

        return $run->workflowId;
    }

    public function testAResumeThatFailsAgainIsReportedAsFailedWithTheStageError(): void
    {
        $id = $this->pausedFailedRun();

        $response = $this->reply("/workflow resume {$id}");

        $this->assertStringContainsString("**Workflow 'three' resumed and failed**", $response);
        $this->assertStringNotContainsString('resumed and completed', $response);
        $this->assertStringContainsString('Status: failed', $response);
        $this->assertStringContainsString("Stage 'b': b broke", $response);
    }

    public function testAResumeThatSucceedsIsReportedAsCompletedWithTheWholeRunsCounts(): void
    {
        $id = $this->pausedFailedRun();
        $this->failB = false;

        $response = $this->reply("/workflow resume {$id}");

        $this->assertStringContainsString("**Workflow 'three' resumed and completed**", $response);
        $this->assertStringContainsString('Stages completed: 3', $response);
        // a's 10 from the paused leg carried over, plus b and c.
        $this->assertStringContainsString('Total tokens: 30', $response);

        $this->assertStringContainsString(
            "Workflow run {$id} completed, so there is nothing left to do",
            $this->answer("/workflow resume {$id}"),
        );
    }

    /** The resume runs off update()'s stack, like /workflow run: Enter returns a Cmd and a live turn. */
    public function testResumeIsDrivenAsAnAsyncTurnNotInsideUpdate(): void
    {
        $id = $this->pausedFailedRun();
        $this->failB = false;

        [$next, $cmd] = $this->submitWorkflowCommand(new Chat(inputBuf: "/workflow resume {$id}", workflowEngine: $this->engine));

        $this->assertTrue($next->inFlight, 'a resume occupies the session like a run does');
        $this->assertCount(1, $next->history, 'nothing has run yet: only the command is echoed');
        $this->assertSame(WorkflowStatus::Paused, $this->engine->status($id), 'not started on the update() tick');

        $this->settleWorkflowCmd($cmd);
        $this->assertSame(WorkflowStatus::Completed, $this->engine->status($id));
    }

    /**
     * `/workflow pause` reaching a LIVE run — the run's fiber suspended
     * mid-stage, the turn released (as double-Escape releases it), and the
     * command typed into the session. The run stops before b and its own
     * report says paused, with how to continue it.
     */
    public function testALivePauseFromChatStopsTheRunAndItsReportSaysPaused(): void
    {
        $this->failB = false;
        $this->suspendInA = true;

        [, $cmd] = $this->submitWorkflowCommand(new Chat(inputBuf: '/workflow run three', workflowEngine: $this->engine));
        $async = $cmd();
        $this->assertInstanceOf(AsyncCmd::class, $async);

        $loop = Loop::get();
        $resolved = null;
        $async->promise->then(static function ($msg) use (&$resolved, $loop): void {
            $resolved = $msg;
            $loop->stop();
        });

        $safety = $loop->addTimer(20.0, static fn () => $loop->stop());
        $loop->run();
        $this->assertTrue($this->suspended, 'the run never reached stage a');
        $this->assertNull($resolved, 'the run must still be live');
        $this->assertSame(WorkflowStatus::Running, $this->engine->status('three'));

        [$paused] = (new Chat(inputBuf: '/workflow pause three', workflowEngine: $this->engine))
            ->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertStringContainsString('Pause requested', $paused->history[1]->content);
        $this->assertSame(WorkflowStatus::Paused, $this->engine->status('three'));

        if ($resolved === null) {
            $loop->run();
        }
        $loop->cancelTimer($safety);

        $this->assertInstanceOf(AssistantMsg::class, $resolved);
        $report = $resolved->message->content;
        $this->assertStringContainsString("**Workflow 'three' paused**", $report);
        $this->assertStringContainsString('Stages completed: 1', $report);
        $this->assertMatchesRegularExpression('/Continue it with `\/workflow resume three-[0-9a-f]{8}`/', $report);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : @unlink($path);
        }

        @rmdir($dir);
    }

    public function testAFailedRunIsGoneOnWithByTheCommandItsReportNames(): void
    {
        $report = $this->reply('/workflow run three');
        self::assertSame(1, preg_match('/\nContinue it with `(\/workflow resume (three-[0-9a-f]{8}))`\.$/', $report, $named), $report);
        [, $command, $runId] = $named;

        $status = $this->answer('/workflow status ' . $runId);
        self::assertStringContainsString('**failed**', $status);
        self::assertStringEndsWith("\nContinue it with `{$command}`.", $status);

        $this->failB = false;
        $resumed = $this->reply($command);
        self::assertStringContainsString("resumed and completed**", $resumed);
        self::assertStringNotContainsString('Continue it with', $resumed);
        self::assertStringContainsString("Workflow run {$runId} completed, so there is nothing left to do", $this->answer($command));
        self::assertStringContainsString("The last run of 'three', {$runId}, completed, so there is nothing left to do", $this->answer('/workflow resume three'));
    }

    public function testANameTakesUpAFailureOnlyWhileNothingNewerRan(): void
    {
        $this->reply('/workflow run three');
        $this->failB = false;
        self::assertStringContainsString('resumed and completed**', $this->reply('/workflow resume three'));

        $this->failB = true;
        preg_match('/three-[0-9a-f]{8}/', $this->reply('/workflow run three'), $failed);
        $this->failB = false;
        preg_match('/three-[0-9a-f]{8}/', $this->reply('/workflow run three'), $later);

        $refused = $this->answer('/workflow resume three');
        self::assertStringContainsString("the last run of it here, {$later[0]}, completed. Name the run to go on with by its ID:\n- {$failed[0]}, started ", $refused);
        self::assertStringContainsString('failed after 1 of 3 stages', $refused);
        self::assertStringContainsString('resumed and completed**', $this->reply('/workflow resume ' . $failed[0]));
    }
}
