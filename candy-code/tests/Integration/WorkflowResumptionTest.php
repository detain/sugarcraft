<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Workflows\Tasks;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * Integration tests for workflow resumption from paused state.
 *
 * Tests the pause/resume cycle:
 * - pause() writes a valid pause file with current state
 * - resume() reloads state and continues from where it left off
 * - Completed stages are not re-run on resume
 * - Context is preserved across pause/resume
 */
final class WorkflowResumptionTest extends TestCase
{
    use \SugarCraft\Code\Tests\Support\HomeSandboxTrait;

    /**
     * THE PER-TEST TIME LIMIT DOES NOT REACH A FORKED CHILD. `phpunit.xml`'s
     * `enforceTimeLimit`/`defaultTimeLimit` is `pcntl_alarm()`, which fires in
     * the process that armed it and is not inherited across `pcntl_fork()` -
     * so an abort here stops the parent and leaves every child of this test
     * running with no clock at all, writing into a temp tree the parent's own
     * `tearDown()` is about to delete. {@see ReapsForkedChildrenTrait} for the
     * measurement behind that, and for why `tearDown()` is the right place to
     * put the net.
     */
    use \SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;

    private string $tempDir;
    private WorkflowRegistry $registry;
    private ExecutorInterface $mockExecutor;
    private AgentWorkerPool $pool;
    private WorkflowEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/candy-code-resume-test-' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);

        // Override HOME so pause files go to our temp directory. BOTH forms:
        // WorkflowEngine resolves ~ through
        // {@see \SugarCraft\Code\Support\HomeDirectory}, which reads
        // `getenv()` — and the env var is also what the SIGTERM subprocess
        // below inherits, which `$_SERVER` alone never was.
        $this->useHomeSandbox($this->tempDir);

        $this->registry = new WorkflowRegistry();

        // Mock the executor so no real LLM calls are made
        $this->mockExecutor = $this->getMockBuilder(ExecutorInterface::class)
            ->onlyMethods(['execute', 'executeStream', 'cancel', 'cancelAll'])
            ->getMock();

        $this->pool = new AgentWorkerPool(5, $this->mockExecutor);
        $this->engine = new WorkflowEngine($this->registry, $this->pool);
    }

    protected function tearDown(): void
    {
        // BEFORE the temp tree goes, not after: an orphan still running when
        // the directory is removed goes on writing into a path that no longer
        // exists, and the next test inherits the wreckage. Runs on the abort
        // path too - PHPUnit swallows the time-limit TimeoutException in
        // runBare() and calls tearDown() anyway.
        $this->reapTrackedForkedChildren();

        $this->restoreHomeSandbox();

        // Clean up temp directory
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    private function successfulAgentResult(string $output, int $tokens = 100, float $cost = 0.01): AgentResult
    {
        return new AgentResult(
            agentId: 'agent-' . uniqid((string) getmypid(), true),
            status: AgentStatus::Completed,
            output: $output,
            tokensUsed: $tokens,
            costUsd: $cost,
            startedAt: new \DateTimeImmutable(),
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * testPauseCreatesValidPauseFile: running a workflow and then calling
     * pause() should produce a valid JSON pause file with all state needed
     * to resume.
     */
    public function testPauseCreatesValidPauseFile(): void
    {
        $workflow = (new WorkflowBuilder())
            ->name('pause-file-test')
            ->description('Test pause creates valid pause file')
            ->stage('stage-1', Tasks::agent('coder')->prompt('Do first task'))
            ->stage('stage-2', Tasks::agent('coder')->prompt('Do second task'))
            ->build();

        $this->registry->register($workflow);

        $callCount = 0;
        $this->mockExecutor
            ->expects($this->exactly(2))
            ->method('execute')
            ->willReturnCallback(function () use (&$callCount) {
                $callCount++;
                return $this->successfulAgentResult("output-{$callCount}");
            });

        // Run the workflow to completion
        $result = $this->engine->run('pause-file-test', []);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(2, $callCount);

        // Now pause it
        $this->engine->pause('pause-file-test');

        // Verify pause file exists
        $pauseFile = $this->tempDir . '/.candy-code/workflows/.running/pause-file-test.json';
        $this->assertFileExists($pauseFile);

        // Verify pause file contents
        $data = json_decode(file_get_contents($pauseFile), true);
        // `workflowId` is the RUN's own `<name>-<hash>` — the identifier the
        // transcript prints and `/workflow pause|resume|status` now accept —
        // while `workflowPath` is the loadable name resume() hands the registry.
        // The two fields used to hold the same string, which is what made a pause
        // file taken after a resume-by-ID unloadable.
        $this->assertMatchesRegularExpression('/^pause-file-test-[0-9a-f]{8}$/', $data['workflowId']);
        $this->assertSame('pause-file-test', $data['workflowPath']);
        $this->assertSame('paused', $data['status']);
        $this->assertSame(2, $data['stagesCompleted']);
        $this->assertSame('output-1', $data['context']['stage-1.output']);
        $this->assertSame('output-2', $data['context']['stage-2.output']);
        $this->assertSame(200, $data['totalTokens']);
        $this->assertSame(0.02, $data['totalCost']);

        // Verify stageResults array is present
        $this->assertCount(2, $data['stageResults']);
        $this->assertSame('stage-1', $data['stageResults'][0]['stageName']);
        $this->assertSame('stage-2', $data['stageResults'][1]['stageName']);
    }

    /**
     * testResumeContinuesFromPausedState: simulate a workflow that was
     * interrupted after stage 1, then resume and verify stage 2 completes.
     */
    public function testResumeContinuesFromPausedState(): void
    {
        $workflow = (new WorkflowBuilder())
            ->name('resume-continue-test')
            ->description('Test resume continues from paused state')
            ->stage('stage-1', Tasks::agent('coder')->prompt('First step'))
            ->stage('stage-2', Tasks::agent('coder')->prompt('Second step'))
            ->stage('stage-3', Tasks::agent('coder')->prompt('Third step'))
            ->build();

        $this->registry->register($workflow);

        $callCount = 0;
        $this->mockExecutor
            ->expects($this->any())
            ->method('execute')
            ->willReturnCallback(function () use (&$callCount) {
                $callCount++;
                return $this->successfulAgentResult("output-{$callCount}");
            });

        // Create the .running directory and simulate a pause file for a workflow where only stage 1 completed
        mkdir($this->tempDir . '/.candy-code/workflows/.running', 0755, true);
        $pauseFile = $this->tempDir . '/.candy-code/workflows/.running/resume-continue-test.json';
        $pauseData = [
            'workflowId' => 'resume-continue-test',
            'workflowPath' => 'resume-continue-test',
            'status' => 'paused',
            'stagesCompleted' => 1,
            'context' => [
                'stage-1.output' => 'output-1',
            ],
            'stageResults' => [
                [
                    'stageName' => 'stage-1',
                    'status' => 'completed',
                    'output' => 'output-1',
                    'error' => null,
                    'agents' => [
                        [
                            'agentId' => 'agent-1',
                            'status' => 'completed',
                            'output' => 'output-1',
                            'error' => null,
                            'tokensUsed' => 100,
                            'costUsd' => 0.01,
                            'startedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                            'completedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                        ],
                    ],
                    'startedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                    'completedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                ],
            ],
            'totalTokens' => 100,
            'totalCost' => 0.01,
            'startedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'pausedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];
        file_put_contents($pauseFile, json_encode($pauseData, JSON_PRETTY_PRINT) . "\n");

        // Resume should continue from stage 2 (index 1)
        $resumeResult = $this->engine->resume('resume-continue-test');

        $this->assertTrue($resumeResult->isSuccess());
        $this->assertSame(WorkflowStatus::Completed, $resumeResult->status);

        // Context from pause file should be preserved
        $this->assertSame('output-1', $resumeResult->context['stage-1.output']);

        // stage-2.output is from the first resumed call (callCount started at 0 since no run() was called)
        // stage-3.output is from the second resumed call
        $this->assertSame('output-1', $resumeResult->context['stage-2.output'] ?? null);
        $this->assertSame('output-2', $resumeResult->context['stage-3.output'] ?? null);
    }

    /**
     * testCompletedStagesNotReRun: verify that when a workflow is resumed,
     * stages that were already completed are skipped and not re-executed.
     */
    public function testCompletedStagesNotReRun(): void
    {
        $workflow = (new WorkflowBuilder())
            ->name('no-rerun-test')
            ->description('Test completed stages not re-run on resume')
            ->stage('alpha', Tasks::agent('worker')->prompt('Alpha task'))
            ->stage('beta', Tasks::agent('worker')->prompt('Beta task'))
            ->stage('gamma', Tasks::agent('worker')->prompt('Gamma task'))
            ->build();

        $this->registry->register($workflow);

        $executionLog = [];
        $callCount = 0;
        $this->mockExecutor
            ->expects($this->any())
            ->method('execute')
            ->willReturnCallback(function ($agent, CompleteRequest $request) use (&$executionLog, &$callCount) {
                $callCount++;
                $content = $request->messages[0]['content'];
                $executionLog[] = "call-{$callCount}: {$content}";
                return $this->successfulAgentResult("result-{$callCount}");
            });

        // Create the .running directory and a pause file indicating stage 1 (alpha) completed
        mkdir($this->tempDir . '/.candy-code/workflows/.running', 0755, true);
        $pauseFile = $this->tempDir . '/.candy-code/workflows/.running/no-rerun-test.json';
        $pauseData = [
            'workflowId' => 'no-rerun-test',
            'workflowPath' => 'no-rerun-test',
            'status' => 'paused',
            'stagesCompleted' => 1,
            'context' => [
                'alpha.output' => 'result-1',
            ],
            'stageResults' => [
                [
                    'stageName' => 'alpha',
                    'status' => 'completed',
                    'output' => 'result-1',
                    'error' => null,
                    'agents' => [],
                    'startedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                    'completedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                ],
            ],
            'totalTokens' => 100,
            'totalCost' => 0.01,
            'startedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'pausedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];
        file_put_contents($pauseFile, json_encode($pauseData, JSON_PRETTY_PRINT) . "\n");

        // Resume should execute only beta and gamma, NOT alpha
        $resumeResult = $this->engine->resume('no-rerun-test');

        $this->assertTrue($resumeResult->isSuccess());

        // Verify only 2 calls were made (beta and gamma), not 3
        $this->assertCount(2, $executionLog);

        // Verify alpha was not re-run
        foreach ($executionLog as $log) {
            $this->assertStringNotContainsString('Alpha task', $log);
        }

        // Verify beta and gamma were run
        $this->assertStringContainsString('Beta task', $executionLog[0]);
        $this->assertStringContainsString('Gamma task', $executionLog[1]);
    }

    /**
     * testResumeWithPartialParallelStage: test resuming when a parallel
     * stage was partially complete (not fully supported in current impl,
     * but verifies graceful handling).
     */
    public function testResumeWithContextPreservation(): void
    {
        $workflow = (new WorkflowBuilder())
            ->name('context-preserve-test')
            ->description('Test context is preserved across pause/resume')
            ->stage('init', Tasks::agent('setup')->prompt('Initialize {{project}}'))
            ->stage('process', Tasks::agent('processor')->prompt('Process {{init.output}}'))
            ->build();

        $this->registry->register($workflow);

        $callCount = 0;
        $this->mockExecutor
            ->expects($this->any())
            ->method('execute')
            ->willReturnCallback(function () use (&$callCount) {
                $callCount++;
                return $this->successfulAgentResult("phase-{$callCount}-result");
            });

        // Create the .running directory and a pause file with initial context
        mkdir($this->tempDir . '/.candy-code/workflows/.running', 0755, true);
        $pauseFile = $this->tempDir . '/.candy-code/workflows/.running/context-preserve-test.json';
        $pauseData = [
            'workflowId' => 'context-preserve-test',
            'workflowPath' => 'context-preserve-test',
            'status' => 'paused',
            'stagesCompleted' => 1,
            'context' => [
                'project' => 'my-app',
                'init.output' => 'phase-1-result',
            ],
            'stageResults' => [
                [
                    'stageName' => 'init',
                    'status' => 'completed',
                    'output' => 'phase-1-result',
                    'error' => null,
                    'agents' => [],
                    'startedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                    'completedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                ],
            ],
            'totalTokens' => 100,
            'totalCost' => 0.01,
            'startedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'pausedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];
        file_put_contents($pauseFile, json_encode($pauseData, JSON_PRETTY_PRINT) . "\n");

        // Resume should preserve the 'project' initial context
        $resumeResult = $this->engine->resume('context-preserve-test');

        $this->assertTrue($resumeResult->isSuccess());

        // Original initial context should still be present
        $this->assertSame('my-app', $resumeResult->context['project']);

        // init.output is from the pause file (no run() was called first, so callCount=0 on resume)
        // process.output is from the first resumed call -> 'phase-1-result'
        $this->assertSame('phase-1-result', $resumeResult->context['init.output']);
        $this->assertSame('phase-1-result', $resumeResult->context['process.output']);
    }

    /**
     * testGetStatusReturnsCorrectPausedStatus: verify getStatus() correctly
     * reads the status from a pause file.
     */
    public function testGetStatusReturnsCorrectPausedStatus(): void
    {
        $workflow = (new WorkflowBuilder())
            ->name('status-check-test')
            ->description('Test getStatus returns paused status')
            ->stage('step1', Tasks::agent('worker')->prompt('Do work'))
            ->build();

        $this->registry->register($workflow);

        // Create the .running directory and a pause file directly
        mkdir($this->tempDir . '/.candy-code/workflows/.running', 0755, true);
        $pauseFile = $this->tempDir . '/.candy-code/workflows/.running/status-check-test.json';
        $pauseData = [
            'workflowId' => 'status-check-test',
            'workflowPath' => 'status-check-test',
            'status' => 'paused',
            'stagesCompleted' => 1,
            'context' => [],
            'stageResults' => [],
            'totalTokens' => 100,
            'totalCost' => 0.01,
            'startedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'pausedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];
        file_put_contents($pauseFile, json_encode($pauseData));

        $status = $this->engine->status('status-check-test');

        $this->assertSame(WorkflowStatus::Paused, $status);
    }

    /**
     * testRealSigtermMidWorkflowCapturesInFlightState (R28): forks a child
     * process that runs a REAL workflow through the real WorkflowEngine::run()
     * (no engine-level mocking — only the LLM-calling ExecutorInterface at
     * the very bottom is a stand-in, so no network calls happen in CI), then
     * the parent sends the child a genuine SIGTERM while it is blocked mid
     * second-stage execution. Asserts a real pause file materializes on disk
     * reflecting exactly the one stage that had genuinely finished — proving
     * the pcntl handlers registered around the stage-execution loop actually
     * fire on a real signal and capture real in-flight state, not a fabricated
     * one. Gated on pcntl availability; skips gracefully otherwise.
     */
    public function testRealSigtermMidWorkflowCapturesInFlightState(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix extensions are not available in this environment.');
        }

        $pauseFile = $this->tempDir . '/.candy-code/workflows/.running/real-sigterm-test.json';
        $stageTwoMarker = $this->tempDir . '/real-sigterm-stage2.mark';

        $pid = $this->forkTracked();
        if ($pid === -1) {
            $this->fail('pcntl_fork() failed.');
        }

        if ($pid === 0) {
            // --- Child process ---
            // Build a fresh registry/engine locally (not $this->engine, which
            // uses the setUp() mock) and drive it through the REAL run()
            // entry point end-to-end. Only the bottom-most ExecutorInterface
            // is a stand-in for an actual LLM call, so this exercises the
            // genuine stage-execution loop, context bookkeeping, and the
            // real SIGTERM handler installed by WorkflowEngine itself.
            $this->logErrorsOfThisChild();
            $registry = new WorkflowRegistry();
            $workflow = (new WorkflowBuilder())
                ->name('real-sigterm-test')
                ->description('Real interrupt test workflow')
                ->stage('quick', Tasks::agent('worker')->prompt('Quick step'))
                ->stage('slow', Tasks::agent('worker')->prompt('Slow step'))
                ->stage('never-reached', Tasks::agent('worker')->prompt('Should not run'))
                ->build();
            $registry->register($workflow);

            $executor = new class implements ExecutorInterface {
                private int $calls = 0;

                public string $stageTwoMarker = '';

                public function execute(SubAgent $agent, CompleteRequest $request): AgentResult
                {
                    $this->calls++;
                    // Stage 1 ("quick") returns immediately. Stage 2 ("slow")
                    // sleeps long enough for the parent to deliver a real
                    // SIGTERM while this call is genuinely blocked.
                    if ($this->calls >= 2) {
                        // The readiness signal the parent polls: written from
                        // INSIDE the second execute() call, after the engine
                        // has registered its handlers and entered the stage,
                        // so a SIGTERM delivered after this file exists cannot
                        // race the handler installation.
                        if ($this->stageTwoMarker !== '') {
                            file_put_contents($this->stageTwoMarker, (string) getmypid());
                        }
                        sleep(10);
                    }

                    return new AgentResult(
                        agentId: $agent->id,
                        status: AgentStatus::Completed,
                        output: "output-{$this->calls}",
                        startedAt: new \DateTimeImmutable(),
                        completedAt: new \DateTimeImmutable(),
                    );
                }

                public function executeStream(SubAgent $agent, CompleteRequest $request): \Generator
                {
                    yield from [];
                }

                public function cancel(string $agentId): void
                {
                }

                public function cancelAll(): void
                {
                }
            };

            $executor->stageTwoMarker = $stageTwoMarker;
            $pool = new AgentWorkerPool(5, $executor);
            $engine = new WorkflowEngine($registry, $pool);

            $engine->run('real-sigterm-test', []);

            // Should be unreachable: the real SIGTERM handler exits the
            // process from inside sleep(10) above, well before run() can
            // return. A distinct exit code here means the fix did NOT
            // actually interrupt execution.
            exit(99);
        }

        // --- Parent process ---
        // POLL the child's stage-2 marker, then deliver a real SIGTERM while it
        // is genuinely blocked in sleep(10). The previous fixed 800 ms lead was
        // a readiness proxy: the child still had to boot the registry, run stage
        // 1 through the pool, register the engine's signal handlers and enter
        // execute() #2 inside that window. On a starved shard it could miss —
        // and the miss did not merely delay the kill, it landed BEFORE the
        // handlers existed, so a default-TERM death reddened the exit-143
        // assertions with a "handler didn't fire" message. The marker is written
        // from inside execute() #2 itself: after it exists, the handler is live
        // and the 10 s sleep window holds the child still blocked while the
        // parent acts. The deadline only fails loudly when the child never
        // reaches stage 2 at all.
        if (!self::waitFor(static fn (): bool => is_file($stageTwoMarker), 5.0)) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
            $this->fail(
                'the forked workflow child never reached stage 2 within 5s — the interrupt '
                . 'window this test drives does not exist, so no timing below means anything',
            );
        }
        posix_kill($pid, SIGTERM);

        $status = null;
        pcntl_waitpid($pid, $status);

        $this->assertTrue(pcntl_wifexited($status), 'Child process should have exited normally after the real SIGTERM.');
        $this->assertNotSame(99, pcntl_wexitstatus($status), 'Child ran to completion instead of being genuinely interrupted mid-run.');
        $this->assertSame(143, pcntl_wexitstatus($status), 'Child should exit with the SIGTERM-convention code from the real interrupt handler. ' . $this->errorsOfTheChild());

        $this->assertFileExists($pauseFile, 'A real SIGTERM mid-workflow should materialize a genuine pause file on disk.');

        $data = json_decode(file_get_contents($pauseFile), true);
        // Same two fields as the cooperative pause above, and asserted here
        // BECAUSE this is the interrupt path: the two used to be keyed
        // differently by the two code paths (run() by name, the SIGINT handler by
        // the generated ID), so which spelling `/workflow pause` accepted
        // depended on how the run had ended.
        $this->assertMatchesRegularExpression('/^real-sigterm-test-[0-9a-f]{8}$/', $data['workflowId']);
        $this->assertSame('real-sigterm-test', $data['workflowPath']);
        $this->assertSame('paused', $data['status']);
        $this->assertSame(1, $data['stagesCompleted'], 'Only the already-finished "quick" stage should be captured.');
        $this->assertSame('quick', $data['stageResults'][0]['stageName']);
        $this->assertSame('output-1', $data['context']['quick.output']);
        $this->assertArrayNotHasKey('slow.output', $data['context'], 'The in-flight "slow" stage must not appear as if it completed.');
    }

    /**
     * Read sets an error handler that throws while it reads. The handler of the
     * signal never returns to it, so it stood until the process was gone, and a
     * silenced warning in a shutdown function ended the run with 255.
     */
    public function testAnErrorHandlerOfWhatWasInterruptedDoesNotChangeHowTheRunEnds(): void
    {
        [$code, $record] = $this->interruptedRun(static function (): void {
            register_shutdown_function(static fn (): bool => @unlink('/nonexistent/file'));
            set_error_handler(static fn (int $level, string $message): bool => throw new \RuntimeException($message));
            try {
                posix_kill((int) getmypid(), SIGTERM);
                self::waitFor(static fn (): bool => false, 20.0);
            } finally {
                restore_error_handler();
            }
        });

        $this->assertSame(143, $code, $this->errorsOfTheChild());
        $this->assertTrue($record['pausedCleanly'] ?? null);
    }

    /**
     * The handler of the signal waited five seconds for the lock of the write it
     * had interrupted, gave up, and the run had no record at all. The context is
     * large so that the write takes long enough to be met; when it is missed the
     * signal arrives in the stage, which must do as well.
     */
    public function testASignalWhileTheRecordIsWrittenLosesNeither(): void
    {
        $directory = $this->tempDir . '/.candy-code/workflows/.running';

        [$code, $record] = $this->interruptedRun(
            static fn (): bool => self::waitFor(static fn (): bool => false, 20.0),
            ['large' => str_repeat('x', 30_000_000)],
            static function (int $pid) use ($directory): void {
                self::waitFor(static fn (): bool => (glob($directory . '/.interrupted.json.tmp.*') ?: []) !== [], 20.0);
                posix_kill($pid, SIGTERM);
            },
        );

        $this->assertSame(143, $code, $this->errorsOfTheChild());
        $this->assertTrue($record['pausedCleanly'] ?? null, 'the run has no pause record');
        $this->assertSame([], glob($directory . '/.interrupted.json.tmp.*'), 'half a record was left');
    }

    /**
     * Run a workflow of one stage in a child until a signal ends it.
     *
     * @param \Closure(): mixed $stage what the stage does
     * @param array<string, string> $context
     * @param (\Closure(int): void)|null $meanwhile gets the pid of the child
     *
     * @return array{int, array<string, mixed>} the exit code (-1 for none) and the pause record
     */
    private function interruptedRun(\Closure $stage, array $context = [], ?\Closure $meanwhile = null): array
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix extensions are not available in this environment.');
        }
        $pid = $this->forkTracked();
        if ($pid === 0) {
            $this->logErrorsOfThisChild();
            $executor = $this->createStub(ExecutorInterface::class);
            $executor->method('execute')->willReturnCallback(static function () use ($stage): never {
                $stage();
                ForkedChild::exitNow(99);
            });
            $registry = new WorkflowRegistry();
            $registry->register((new WorkflowBuilder())->name('interrupted')->description('Interrupted')->stage('only', Tasks::agent('worker')->prompt('Wait'))->build());
            (new WorkflowEngine($registry, new AgentWorkerPool(1, $executor)))->run('interrupted', $context);
            ForkedChild::exitNow(98);
        }
        $this->assertGreaterThan(0, $pid);
        if ($meanwhile !== null) {
            $meanwhile($pid);
        }
        pcntl_waitpid($pid, $status);
        $file = $this->tempDir . '/.candy-code/workflows/.running/interrupted.json';

        return [pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1, is_file($file) ? json_decode((string) file_get_contents($file), true) : []];
    }

    /**
     * @param \Closure(): bool $come
     *
     * @return bool false when it did not come in time
     */
    private static function waitFor(\Closure $come, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (!$come()) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(200);
        }

        return true;
    }

    /** What ends a child before its time is said on the worker's stderr, which nobody keeps. */
    private function logErrorsOfThisChild(): void
    {
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        ini_set('error_log', $this->tempDir . '/child-errors.log');
    }

    private function errorsOfTheChild(): string
    {
        $file = $this->tempDir . '/child-errors.log';

        return is_file($file) ? 'It said: ' . file_get_contents($file) : 'It logged no error.';
    }

    /**
     * testForkedChildDoesNotRacePauseFileOnRealSignal (R28.fix): regression
     * test for a real fork/signal-inheritance race a reviewer found in the
     * original R28 fix. pcntl_signal() dispositions are inherited across
     * pcntl_fork() — if a real SIGTERM lands while a 'parallel' stage's
     * AgentWorkerPool has live forked children (see
     * AgentWorkerPool::startAgent()), every forked child independently
     * re-enters the SAME handler closure installed by
     * installInterruptHandlers() and, before this fix, would call pause()
     * too — racing an unsynchronized file write against the true parent.
     *
     * This drives installInterruptHandlers() directly (it's private) to
     * install the real signal handler in this test process, forks a real
     * child exactly the way AgentWorkerPool::startAgent() does, and
     * delivers a real SIGTERM to ONLY the forked child — never to this
     * process. Asserts the child leaves through the handler's forked-child
     * branch, but critically never creates the pause file, proving the
     * getmypid() guard stops a forked child from calling pause() at all.
     *
     * WHAT THE ASSERTIONS USED TO SAY, and why they changed (E178). They read
     * `pcntl_wifexited()` plus `wexitstatus() === 143`, because the handler's
     * forked-child branch was a plain `exit(143)`. The branch is now
     * `ForkedChild::exitNow()`, which SIGKILLs itself, so the child is
     * signalled rather than exited and the shape a waiter sees is
     * `wifsignaled()`/`wtermsig() === SIGKILL`.
     *
     * WHAT THIS PARAGRAPH USED TO SAY about WHY that plain exit was wrong:
     * that it ran PHP's whole shutdown sequence "under PHPUnit, PHPUnit's own
     * after-test hooks" a second time in this child. WHAT IS TRUE NOW,
     * measured rather than reasoned about — a two-process probe under this
     * lane's own vendored PHPUnit 10.5.64 on PHP 8.3.6, forking from inside a
     * test method and logging `getmypid()` from `tearDown()` and from a
     * `register_shutdown_function` callback. The shutdown callback fired
     * under the CHILD's pid; `tearDown()` fired exactly once, under the
     * PARENT's. PHPUnit's after-test hooks are driven by
     * `TestCase::runBare()` RETURNING, and a child that exits never returns
     * anywhere. So what a plain exit re-runs here is the inherited object
     * graph's own cleanup — every destructor and every
     * `register_shutdown_function` callback in the copy this child holds —
     * and NOT PHPUnit's hooks. The shape that does re-run those is a child
     * that FALLS THROUGH, which is a different defect with a different
     * blast radius; {@see \SugarCraft\Code\Tests\Support\ForkedChildExitConventionTest}
     * carries the probe that separates the two.
     *
     * WHY THIS STILL EARNS ITS PLACE: the conclusion is unchanged — a plain
     * exit in this child was wrong and `exitNow()` is the fix — but naming
     * the wrong mechanism sends the next reader hunting for the damage in the
     * test runner instead of in the object graph, and a reader who looks
     * there and finds nothing deletes the guard.
     *
     * That is why the `exit(98)` sentinel below STAYS a plain exit and is not
     * "fixed" to match. It is the discriminator: an exited-98 status means the
     * handler never fired at all, and a SIGKILL status means it did. Convert
     * the sentinel and the two outcomes become the same wait status, which
     * would delete the thing this test measures. It is also unreachable on the
     * passing path — the signal always lands first — so the shutdown-in-a-
     * child hazard it carries can only materialise on a run that is failing
     * anyway.
     */
    public function testForkedChildDoesNotRacePauseFileOnRealSignal(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix extensions are not available in this environment.');
        }

        $workflowId = 'fork-guard-test';
        $pauseFile = $this->tempDir . '/.candy-code/workflows/.running/' . $workflowId . '.json';

        $context = [];
        $stageResults = [];
        $totalTokens = 0;
        $totalCost = 0.0;
        $startedAt = new \DateTimeImmutable();

        $installMethod = new \ReflectionMethod(WorkflowEngine::class, 'installInterruptHandlers');
        $installMethod->setAccessible(true);
        $previousAsyncSignals = $installMethod->invokeArgs($this->engine, [
            $workflowId,
            $workflowId,
            // $loadPath: the registry name the interrupted run could be reloaded
            // from, threaded so a pause file taken by the signal handler records a
            // loadable `workflowPath` rather than whatever identifier the caller
            // happened to use.
            $workflowId,
            $startedAt,
            &$context,
            &$stageResults,
            &$totalTokens,
            &$totalCost,
        ]);

        $this->assertNotNull($previousAsyncSignals, 'Handlers should install successfully when pcntl is available.');

        try {
            $pid = $this->forkTracked();
            if ($pid === -1) {
                $this->fail('pcntl_fork() failed.');
            }

            if ($pid === 0) {
                // --- Forked child ---
                // Inherits the SIGTERM handler just installed above, exactly
                // as a real AgentWorkerPool worker child would inherit it
                // from mid-parallel-stage. Sleeps so the parent has time to
                // deliver a real signal before the child would exit on its
                // own.
                sleep(5);
                exit(98); // Unreachable if the signal is delivered as expected.
            }

            // --- Parent (this test process) ---
            // This is the same process that called installInterruptHandlers()
            // above, so getmypid() here matches the $installPid captured by
            // the handler closure. Signal only the forked CHILD, never
            // ourselves, so this process's own pause()/handler path is never
            // exercised here.
            usleep(200_000);
            posix_kill($pid, SIGTERM);

            $status = null;
            pcntl_waitpid($pid, $status);

            $this->assertFalse(
                pcntl_wifexited($status) && pcntl_wexitstatus($status) === 98,
                'The forked child ran its sleep(5) to completion and hit the sentinel — the '
                    . 'inherited SIGTERM handler never fired, so nothing below proves anything.',
            );
            $this->assertTrue(
                pcntl_wifsignaled($status),
                'The handler\'s forked-child branch leaves through ForkedChild::exitNow(), which '
                    . 'SIGKILLs itself rather than running PHP\'s shutdown sequence over a copy '
                    . 'of this process\'s object graph — so the child must be SIGNALLED, not exited.',
            );
            $this->assertSame(
                SIGKILL,
                pcntl_wtermsig($status),
                'ForkedChild::exitNow() signals SIGKILL specifically; any other terminating '
                    . 'signal means the child died of something else on the way.',
            );
            $this->assertFileDoesNotExist(
                $pauseFile,
                'A forked child must never call pause() itself — only the process that installed the handler may.'
            );
        } finally {
            $restoreMethod = new \ReflectionMethod(WorkflowEngine::class, 'restoreInterruptHandlers');
            $restoreMethod->setAccessible(true);
            $restoreMethod->invoke($this->engine, $previousAsyncSignals ?? false);
        }
    }

    /**
     * testAsyncSignalsSettingRestoredAfterRun (R28.fix): regression test for
     * a global-state leak a reviewer found in the original R28 fix.
     * installInterruptHandlers() unconditionally called pcntl_async_signals(true)
     * but restoreInterruptHandlers() never turned it back off, so every
     * run()/resume() permanently flipped the whole calling process (including
     * this very PHPUnit process) into async-signal-dispatch mode with no
     * corresponding cleanup. Sets a known baseline before run(), then asserts
     * run() restores exactly that baseline once it finishes normally.
     */
    public function testAsyncSignalsSettingRestoredAfterRun(): void
    {
        if (!function_exists('pcntl_async_signals')) {
            $this->markTestSkipped('pcntl extension is not available in this environment.');
        }

        $workflow = (new WorkflowBuilder())
            ->name('async-signals-restore-test')
            ->description('Test pcntl_async_signals is restored after run()')
            ->stage('only-stage', Tasks::agent('worker')->prompt('Do the only thing'))
            ->build();

        $this->registry->register($workflow);

        $this->mockExecutor
            ->expects($this->once())
            ->method('execute')
            ->willReturn($this->successfulAgentResult('done'));

        // Start from a known baseline so we prove run() puts it back to
        // exactly this value, not just that it happens to already match.
        $originalSetting = pcntl_async_signals(false);

        try {
            $result = $this->engine->run('async-signals-restore-test', []);
            $this->assertTrue($result->isSuccess());

            $this->assertFalse(
                pcntl_async_signals(),
                'run() must restore pcntl_async_signals() to what it was before the run, not leave async dispatch enabled process-wide.'
            );
        } finally {
            pcntl_async_signals($originalSetting);
        }
    }

    /**
     * testResumeMissingPauseFileThrows: verify resume() throws when no
     * pause file exists.
     */
    public function testResumeMissingPauseFileThrows(): void
    {
        $this->expectException(\SugarCraft\Code\Workflows\WorkflowNotRunningException::class);
        $this->expectExceptionMessageMatches('/No workflow run to resume was found/');

        $this->engine->resume('nonexistent-pause-file');
    }

    /**
     * Recursively remove a directory and its contents.
     */
    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = array_diff(scandir($dir), ['.', '..']);
        foreach ($items as $item) {
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
