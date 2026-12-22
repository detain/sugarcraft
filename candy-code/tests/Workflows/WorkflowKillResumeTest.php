<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tests\Workflows\Support\ReviewFixHarness;
use SugarCraft\Code\Workflows\ItemJournal;
use SugarCraft\Code\Workflows\Queue\QueueWave;
use SugarCraft\Code\Workflows\WorkflowAgentObserver;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowFeedAttachment;
use SugarCraft\Code\Workflows\WorkflowNotRunningException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Code\Workflows\WorkflowStep;
use SugarCraft\Code\Workflows\WorkflowStepFeed;

/**
 * A run killed with SIGKILL at each point between two durable writes, and what
 * a resume makes of what it left behind. {@see \SugarCraft\Code\Workflows\Queue\QueueWave}
 * and {@see \SugarCraft\Code\Workflows\MapItemLedger} state the answers.
 *
 * The run is driven in a forked child that kills itself on reaching the point
 * (a named checkpoint of the engine, or a dispatch), so where the kill lands is
 * decided by the run's own progress. Every agent answers inline.
 *
 * What is said of a resume beforehand ({@see \SugarCraft\Code\Workflows\PlanResumePreview},
 * {@see \SugarCraft\Code\Workflows\PlanResumeInside}) is held against what it then does.
 */
final class WorkflowKillResumeTest extends TestCase
{
    use ReapsForkedChildrenTrait;

    private const QUEUE_PLAN = <<<'YAML'
        name: drive
        stages:
          - name: rows
            type: map
            from: {queue: board.tsv, chunk: 1, settle: {done: {note: "by {{work.output}}"}}}
            steps:
              - {name: work, prompt: "work {{item.id}}"}
              - {name: check, prompt: "check {{item.id}}"}
        YAML;

    private string $root;

    /** @var array<string, string> prompt => answer */
    private array $answers = [];

    /** @var array<string, int> prompt => how many of its next runs fail */
    private array $failures = [];

    /** @var array<string, string> prompt => all that the agents given it by this process were sent ({@see withFeed()}) */
    private array $told = [];

    /** @var ?\Closure(string): void told every point first, to change the world at one */
    private ?\Closure $interfere = null;

    /** @var ?\Closure(string): void told `run <prompt>` before each dispatch */
    private ?\Closure $observer = null;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('needs ext-pcntl and ext-posix');
        }
        $this->root = sys_get_temp_dir() . '/candy_code_wf_kill_' . uniqid('', true);
        mkdir($this->root . '/workflows', 0755, true);
        $this->board(['B' => 'pending', 'D' => 'pending', 'F' => 'pending']);
    }

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
        if (!isset($this->root)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($this->root);
    }

    /** @return iterable<string, array{string, int, list<string>}> the point, which pass of it, and the prompts run twice */
    public static function queueKillPoints(): iterable
    {
        yield 'rows on the record, none claimed' => ['queue-intended', 1, []];
        yield 'rows claimed, no item started' => ['queue-claimed', 1, []];
        yield 'inside the first item, no step done' => ['run work B', 1, ['work B']];
        yield 'inside the second item' => ['run work D', 1, ['work D']];
        yield "an item's first step on the record" => ['step-recorded', 1, []];
        yield "inside an item's second step" => ['run check D', 1, ['check D']];
        yield 'item on the record, its row not written' => ['item-recorded', 1, []];
        yield 'row written' => ['item-settled', 1, []];
        yield 'last item on the record, its row not written' => ['item-recorded', 3, []];
        yield 'every row written, the stage not settled' => ['item-settled', 3, []];
    }

    /**
     * @dataProvider queueKillPoints
     * @param list<string> $twice
     */
    public function testAKilledQueueMapFinishesItsOwnRowsOnce(string $point, int $pass, array $twice): void
    {
        $runId = $this->runKilledAt(self::QUEUE_PLAN, $point, $pass);

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['B' => 'completed', 'D' => 'completed', 'F' => 'completed'], self::itemStatuses($resumed));
        self::assertSame(['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'done by ok'], $this->rows());
        $expected = ['work B', 'check B', 'work D', 'check D', 'work F', 'check F', ...$twice];
        $ran = $this->prompts();
        sort($expected);
        sort($ran);
        self::assertSame($expected, $ran, 'only what the kill interrupted runs again');
    }

    private const CHAIN_PLAN = <<<'YAML'
        name: drain
        stages:
          - name: rows
            type: map
            loop: {max: 9, until: {stage: rows, pointer: /items, empty: true}}
            from: {queue: board.tsv}
            steps:
              - {name: work, prompt: "work {{item.id}} in {{round}}"}
          - {name: after, agent: coder, prompt: "after {{round}}"}
        YAML;

    private const CHAIN = ["A\t-\t-\tpending", "B\tA\t-\tpending", "C\tB\t-\tpending"];

    public function testALoopedQueueMapTakesTheRowsEachRoundMadeReady(): void
    {
        $this->boardLines(self::CHAIN);

        $result = $this->engine()->runPlan($this->plans()->fromYamlString(self::CHAIN_PLAN), self::CHAIN_PLAN, ['round' => 'mine']);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['work A in 1', 'work B in 2', 'work C in 3', 'after mine'], $this->prompts());
        self::assertSame(['A' => 'done', 'B' => 'done', 'C' => 'done'], $this->rows());
    }

    /** @return iterable<string, array{string, int, list<string>}> the point, which pass of it, and all prompts after the resume */
    public static function loopedKillPoints(): iterable
    {
        yield 'round 2 on the record, its row not claimed' => ['queue-intended', 2, ['work A in 1', 'work B in 2', 'work C in 3', 'after mine']];
        yield "inside round 2's row" => ['run work B in 2', 1, ['work A in 1', 'work B in 2', 'work B in 2', 'work C in 3', 'after mine']];
        yield 'between round 1 and round 2' => ['item-settled', 1, ['work A in 1', 'work B in 2', 'work C in 3', 'after mine']];
    }

    /**
     * @dataProvider loopedKillPoints
     * @param list<string> $prompts
     */
    public function testAKilledLoopedQueueMapResumesInTheRoundItWasIn(string $point, int $pass, array $prompts): void
    {
        $this->boardLines(self::CHAIN);
        $runId = $this->runKilledAt(self::CHAIN_PLAN, $point, $pass, context: ['round' => 'mine']);

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($prompts, $this->prompts());
        self::assertSame(['A' => 'done', 'B' => 'done', 'C' => 'done'], $this->rows());
    }

    private const SWEEP_PLAN = <<<'YAML'
        name: sweep
        stages:
          - name: each
            type: map
            from: {glob: "files/*.txt"}
            steps:
              - {name: work, prompt: "work {{path}}"}
        YAML;

    /** @return iterable<string, array{bool}> whether the ledger is the one an older version wrote */
    public static function ledgerAges(): iterable
    {
        yield 'this version' => [false];
        yield 'an older one' => [true];
    }

    /** A saved workflow's resume counts what the whole run spent, so each finished item must say so when it is written down. */
    public function testAKilledSavedRunIsStillChargedForItsFinishedItems(): void
    {
        $this->files('a', 'b', 'c');
        file_put_contents($this->root . '/workflows/sweep.yaml', self::SWEEP_PLAN);
        $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->run('sweep'), 'run work files/c.txt');

        $resumed = $this->engine()->resume('sweep');

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(3, $resumed->totalTokens, 'two before the kill, one after it');
    }

    /** As a run of a version whose runs of a workflow all use the one record does when it ends. */
    public function testARunGoesOnKeepingItsItemsWhenItsRecordIsTakenAway(): void
    {
        file_put_contents($this->root . '/workflows/sweep.yaml', str_replace(['glob: "files/*.txt"', '{{path}}'], ['context: rows', '{{item}}'], self::SWEEP_PLAN));
        $this->interfere = function (string $reached): void {
            if ($reached === 'run work c') {
                foreach (['sweep.json', 'sweep.items.jsonl'] as $file) {
                    self::assertTrue(unlink($this->root . '/workflows/.running/' . $file));
                }
            }
        };
        $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->run('sweep', ['rows' => range('a', 'f')]), 'run work e');
        unlink($this->root . '/prompts');

        $resumed = $this->engine()->resume('sweep');

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['work e', 'work f'], $this->prompts());
    }

    /** @return array<string, string> run ID by record name */
    private function records(): array
    {
        $ids = [];
        foreach (glob($this->root . '/workflows/.running/*.json') ?: [] as $file) {
            $ids[basename($file, '.json')] = json_decode((string) file_get_contents($file), true)['workflowId'];
        }
        ksort($ids);

        return $ids;
    }

    private function pausedRelease(string $version): string
    {
        $paused = $this->engine()->run('release', ['version' => $version], budgetTokens: 1);
        self::assertSame(WorkflowStatus::Paused, $paused->status);

        return $paused->workflowId;
    }

    public function testEveryPausedRunOfAWorkflowStaysResumable(): void
    {
        file_put_contents($this->root . '/workflows/release.yaml', self::RELEASE_PLAN);
        $first = $this->pausedRelease('1');
        $second = $this->pausedRelease('2');
        $third = $this->pausedRelease('3');
        self::assertSame(WorkflowStatus::Completed, $this->engine()->run('release', ['version' => '4'])->status);
        self::assertEquals(['release' => $first, $second => $second, $third => $third], $this->records());
        touch($this->root . "/workflows/.running/{$second}.json", time() + 9);

        // Its own record is all that a resume uses up, whatever pauses meanwhile.
        $fifth = null;
        $this->observer = function (string $reached) use (&$fifth): void {
            if ($reached === 'run ship 1 ok') {
                $fifth = $this->pausedRelease('5');
            }
        };
        self::assertSame($first, $this->engine()->resume($first)->workflowId);
        $this->observer = null;
        self::assertSame($second, $this->engine()->resume('release')->workflowId, 'the name is the record written last');
        self::assertSame($third, $this->engine()->resume($third)->workflowId);
        self::assertSame([$fifth => $fifth], $this->records());
        self::assertSame($fifth, $this->engine()->resume('release')->workflowId);

        self::assertSame(['build 1', 'build 2', 'build 3', 'build 4', 'ship 4 ok', 'ship 1 ok', 'build 5', 'ship 2 ok', 'ship 3 ok', 'ship 5 ok'], $this->prompts());
        self::assertSame([], $this->records());
        self::assertSame([], glob($this->root . '/workflows/.running/*.lease'));
    }

    /** A record is first written as the first stage starts, and a start does more than that. */
    public function testARunStartedBeforeAnotherHasWrittenItsRecordKeepsItsOwn(): void
    {
        file_put_contents($this->root . '/workflows/release.yaml', self::RELEASE_PLAN);
        $this->killedAt(function (WorkflowEngine $engine): WorkflowResult {
            $engine->setRunStartedSink(fn (): string => $this->pausedRelease('2'));

            return $engine->run('release', ['version' => '1']);
        }, 'run ship 1 ok');
        $records = $this->records();
        self::assertCount(2, $records);
        self::assertArrayHasKey('release', $records);

        foreach ($records as $runId) {
            self::assertSame($runId, $this->engine()->resume($runId)->workflowId);
        }
        self::assertEqualsCanonicalizing(['build 1', 'build 2', 'ship 1 ok', 'ship 1 ok', 'ship 2 ok'], $this->prompts());
    }

    public function testARunInAnotherProcessHasTheNameBeforeItWritesARecord(): void
    {
        file_put_contents($this->root . '/workflows/release.yaml', self::RELEASE_PLAN);
        mkdir($this->root . '/workflows/.running', 0700);
        $lease = $this->root . '/workflows/.running/release.lease';
        // The parent of this process is alive and is not this one.
        file_put_contents($lease, $held = (string) json_encode(['runId' => 'release', 'pid' => posix_getppid()]));

        $runId = $this->pausedRelease('1');

        self::assertSame([$runId => $runId], $this->records());
        self::assertSame($held, file_get_contents($lease));
        self::assertSame($runId, $this->engine()->resume('release')->workflowId);
    }

    public function testPausingByNameReachesTheRunThatFoundTheNameTaken(): void
    {
        file_put_contents($this->root . '/workflows/release.yaml', self::RELEASE_PLAN);
        $first = $this->pausedRelease('1');
        $engine = $this->engine();
        $this->observer = static function (string $reached) use ($engine): void {
            if ($reached === 'run build 2') {
                self::assertSame(WorkflowStatus::Running, $engine->status('release'));
                $engine->pause('release');
            }
        };

        $second = $engine->run('release', ['version' => '2']);

        self::assertSame(WorkflowStatus::Paused, $second->status);
        self::assertSame(['release' => $first, $second->workflowId => $second->workflowId], $this->records());
    }

    /** Pausing a run that has ended records it, but not over a run that has the name by now. */
    public function testAnEndedRunIsPausedUnderItsOwnIdOnceTheNameIsTaken(): void
    {
        file_put_contents($this->root . '/workflows/release.yaml', self::RELEASE_PLAN);
        $engine = $this->engine();
        $ended = $engine->run('release', ['version' => '1'])->workflowId;
        $paused = $this->pausedRelease('2');

        $engine->pause($ended);

        self::assertSame(['release' => $paused, $ended => $ended], $this->records());
        foreach ([$ended, $paused] as $runId) {
            self::assertSame($runId, $this->engine()->resume($runId)->workflowId);
        }
        $engine->run('release', ['version' => '3']);
        $this->expectException(WorkflowNotRunningException::class);
        $engine->pause($ended);
    }

    /** The lease on the name is the live run's, and a refused resume must not give it back. */
    public function testAResumeRefusedByARunInThisProcessLeavesItTheName(): void
    {
        file_put_contents($this->root . '/workflows/release.yaml', self::RELEASE_PLAN);
        $refusal = '';
        $lease = null;
        $this->observer = function (string $reached) use (&$refusal, &$lease): void {
            if ($reached === 'run ship 1 ok') {
                try {
                    $this->engine()->resume('release');
                } catch (\Throwable $e) {
                    $refusal = $e->getMessage();
                }
                $lease = is_file($this->root . '/workflows/.running/release.lease');
            }
        };

        self::assertSame(WorkflowStatus::Completed, $this->engine()->run('release', ['version' => '1'])->status);
        self::assertStringContainsString('live in another process', $refusal);
        self::assertTrue($lease);
    }

    public function testARunThatFailsLeavesThePauseOfAnotherRunOfItsWorkflow(): void
    {
        file_put_contents($this->root . '/workflows/release.yaml', self::RELEASE_PLAN);
        $this->failures = ['build 2' => 1];
        $this->observer = function (string $reached): void {
            if ($reached === 'run build 2') {
                self::assertSame(WorkflowStatus::Paused, $this->engine()->run('release', ['version' => '1'], budgetTokens: 1)->status);
            }
        };

        self::assertSame(WorkflowStatus::Failed, $this->engine()->run('release', ['version' => '2'])->status);
        $this->observer = null;
        $resumed = $this->engine()->resume('release');

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['build 2', 'build 1', 'ship 1 ok'], $this->prompts());
    }

    /** @dataProvider ledgerAges */
    public function testLooseningMinSuccessRunsOnlyTheItemThatFailed(bool $older): void
    {
        $this->files('a', 'b', 'c');
        $this->failures = ['work files/b.txt' => 9];
        $failed = $this->engine()->runPlan($this->plans()->fromYamlString(self::SWEEP_PLAN), self::SWEEP_PLAN);
        self::assertSame(WorkflowStatus::Failed, $failed->status);
        if ($older) {
            $this->olderLedger($failed->workflowId, self::SWEEP_PLAN);
        }
        unlink($this->root . '/prompts');

        $edited = str_replace('type: map', "type: map\n    minSuccess: 1", self::SWEEP_PLAN);
        $resumed = $this->engine()->resumePlan($failed->workflowId, $this->plans()->fromYamlString($edited), $edited);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['work files/b.txt'], $this->prompts());
    }

    public function testAGrownListRunsOnlyWhatIsNew(): void
    {
        $this->files('b', 'c');
        $this->failures = ['work files/c.txt' => 1];
        $failed = $this->engine()->runPlan($this->plans()->fromYamlString(self::SWEEP_PLAN), self::SWEEP_PLAN);
        unlink($this->root . '/prompts');
        $this->files('a');

        $resumed = $this->engine()->resumePlan($failed->workflowId);

        self::assertSame(['work files/a.txt', 'work files/c.txt'], $this->prompts());
        self::assertSame([0, 1, 2], array_column(json_decode((string) $resumed->stageResults[0]->output, true)['items'], 'index'));
    }

    private const PARALLEL_PLAN = <<<'YAML'
        name: fan
        config: {maxConcurrent: 1}
        stages:
          - name: fan
            type: parallel
            agents:
              - {type: coder, name: a0, prompt: "do a0"}
              - {type: coder, name: a1, prompt: "do a1"}
              - {type: coder, name: a2, prompt: "do a2", timeout: 60}
              - {type: coder, name: a3, prompt: "do a3"}
          - {name: after, agent: coder, prompt: "after {{a0.results}} {{a2.results}}"}
        YAML;

    public function testAParallelStageRunsOnlyTheAgentThatFailed(): void
    {
        $this->answers = ['do a0' => 'zero', 'do a2' => 'two'];
        $this->failures = ['do a2' => 1];
        $failed = $this->engine()->runPlan($this->plans()->fromYamlString(self::PARALLEL_PLAN), self::PARALLEL_PLAN);
        self::assertSame("Parallel stage 'fan': 1 of 4 agents failed: a2 (provider error)", $failed->firstFailure()?->error);
        unlink($this->root . '/prompts');

        $edited = str_replace('timeout: 60', 'timeout: 600', self::PARALLEL_PLAN);
        $resumed = $this->engine()->resumePlan($failed->workflowId, $this->plans()->fromYamlString($edited), $edited);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['do a2', 'after zero two'], $this->prompts());
        self::assertSame(2, $resumed->totalTokens, 'a carried agent costs this call nothing');
    }

    public function testAnAgentAskedSomethingElseRunsAgain(): void
    {
        $this->failures = ['do a2' => 1];
        $failed = $this->engine()->runPlan($this->plans()->fromYamlString(self::PARALLEL_PLAN), self::PARALLEL_PLAN);
        unlink($this->root . '/prompts');

        $edited = str_replace('"do a1"', '"redo a1"', self::PARALLEL_PLAN);
        $this->engine()->resumePlan($failed->workflowId, $this->plans()->fromYamlString($edited), $edited);

        self::assertSame(['redo a1', 'do a2', 'after ok ok'], $this->prompts());
    }

    /** @return iterable<string, array{string, int, list<string>, string}> the point, which pass of it, what the resume dispatches, and the plan's config */
    public static function parallelKillPoints(): iterable
    {
        foreach (['one at a time' => 'config: {maxConcurrent: 1}', 'three' => 'config: {maxConcurrent: 3}', 'as many as there are' => ''] as $width => $config) {
            yield "{$width}: inside the third agent" => ['run do a2', 1, ['do a2', 'do a3', 'after ok ok'], $config];
            yield "{$width}: an agent on the record, the next not started" => ['agent-recorded', 2, ['do a2', 'do a3', 'after ok ok'], $config];
            yield "{$width}: every agent on the record, the stage not" => ['agent-recorded', 4, ['after ok ok'], $config];
        }
    }

    /**
     * @dataProvider parallelKillPoints
     * @param list<string> $dispatched
     */
    public function testAKilledParallelStageKeepsTheAgentsThatCompleted(string $point, int $pass, array $dispatched, string $config): void
    {
        $runId = $this->runKilledAt(str_replace("config: {maxConcurrent: 1}\n", $config === '' ? '' : $config . "\n", self::PARALLEL_PLAN), $point, $pass);
        unlink($this->root . '/prompts');

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($dispatched, $this->prompts());
    }

    /** A done row somebody set back to pending is to be done again, whatever the ledger says. */
    public function testARowResetOnTheBoardRunsAgain(): void
    {
        $this->failures = ['work D' => 1];
        $failed = $this->engine()->runPlan($this->plans()->fromYamlString(self::QUEUE_PLAN), self::QUEUE_PLAN);
        $this->board(['B' => 'pending', 'D' => 'pending', 'F' => 'done']);
        unlink($this->root . '/prompts');

        $this->engine()->resumePlan($failed->workflowId);

        self::assertSame(['work B', 'check B', 'work D', 'check D'], $this->prompts());
    }

    /** The wave was only an intention when the run died, so a row it lost is not a failure of its own. */
    public function testRowsAnotherRunnerTookBeforeTheClaimAreLeftOutOfTheResume(): void
    {
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'queue-intended');
        $this->board(['B' => 'pending', 'D' => 'running run other', 'F' => 'pending']);

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['B' => 'completed', 'F' => 'completed'], self::itemStatuses($resumed));
        self::assertSame('running run other', $this->rows()['D']);
    }

    /** Older versions could write the row and lose the item's settle; their records name neither board nor fan-out. */
    public function testAnOlderRecordWhoseLastSettleWasLostCarriesTheFinishedItem(): void
    {
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'item-settled');
        $this->editRecord($runId, static function (array $record): array {
            unset($record['dynamicWaves']['rows']['queue'], $record['dynamicWaves']['rows']['fanOut'], $record['dynamicWaves']['rows']['round']);
            $record['mapProgress']['items'][0]['status'] = 'running';

            return $record;
        });

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(1, \count(array_keys($this->prompts(), 'work B', true)));
        self::assertSame(['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'done by ok'], $this->rows());
    }

    /** With the fan-out edited the recorded rows no longer apply; their claims must not outlive them. */
    public function testAnEditedFanOutGivesTheDeadRunsClaimsBack(): void
    {
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'run work D');
        $edited = str_replace('queue: board.tsv,', 'queue: board.tsv, take: 1,', self::QUEUE_PLAN);

        $resumed = $this->engine()->resumePlan($runId, $this->plans()->fromYamlString($edited), $edited);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['D' => 'completed'], self::itemStatuses($resumed));
        self::assertSame(['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'pending'], $this->rows());
    }

    /** @return iterable<string, array{string, bool, string, int, array<string, string>}> edit, killed, point, pass, the board after the resume */
    public static function refusedWrites(): iterable
    {
        $all = ['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'done by ok'];
        yield 'the stage failed over it' => ['', false, '', 0, $all];
        yield 'killed right after it' => ['', true, 'item-settled', 1, $all];
        yield 'killed in the next item' => ['', true, 'run work D', 1, $all];
        yield 'killed right after it, the fan-out edited' => ['take: 1, ', true, 'item-settled', 1, ['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'pending']];
    }

    /**
     * The board is owed the row, not the work again.
     *
     * @dataProvider refusedWrites
     * @param array<string, string> $rows
     */
    public function testAnItemWhoseRowTheBoardRefusedIsSettledByTheResumeAndNotRunAgain(string $edit, bool $killed, string $point, int $pass, array $rows): void
    {
        $seen = 0;
        $this->interfere = function (string $reached) use (&$seen): void {
            // Refused for the first item alone, and good again for the second.
            if ($reached === 'item-recorded' && ++$seen === 1) {
                @unlink($this->root . '/board.tsv.lock');
                mkdir($this->root . '/board.tsv.lock');
            } elseif ($reached === 'item-recorded' && $seen === 2) {
                rmdir($this->root . '/board.tsv.lock');
            }
        };
        if ($killed) {
            $runId = $this->runKilledAt(self::QUEUE_PLAN, $point, $pass);
        } else {
            $failed = $this->engine(true)->runPlan($this->plans()->fromYamlString(self::QUEUE_PLAN), self::QUEUE_PLAN);
            self::assertStringContainsString('refused a write-back', (string) $failed->firstFailure()?->error);
            $runId = $failed->workflowId;
        }
        self::assertStringStartsWith('running', $this->rows()['B'], 'the write was refused');
        if (is_dir($this->root . '/board.tsv.lock')) {
            rmdir($this->root . '/board.tsv.lock');
        }
        $this->interfere = null;
        $plan = str_replace('chunk: 1', $edit . 'chunk: 1', self::QUEUE_PLAN);

        $resumed = $this->engine()->resumePlan($runId, $this->plans()->fromYamlString($plan), $plan);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($rows, $this->rows());
        $ran = array_count_values($this->prompts());
        self::assertSame(1, $ran['work B'], 'its work is done');
        self::assertSame(1, $ran['check B']);
    }

    /** The next round is not a retry of the round before: its finished rows are settled first. */
    public function testALoopSettlesTheRowARoundCouldNotWriteBeforeItTakesMore(): void
    {
        $this->boardLines(self::CHAIN);
        $seen = 0;
        $this->interfere = function (string $reached) use (&$seen): void {
            if ($reached === 'item-recorded' && ++$seen === 1) {
                @unlink($this->root . '/board.tsv.lock');
                mkdir($this->root . '/board.tsv.lock');
            } elseif ($reached === 'item-settled' && $seen === 1) {
                rmdir($this->root . '/board.tsv.lock');
            }
        };

        $result = $this->engine(true)->runPlan($this->plans()->fromYamlString(self::CHAIN_PLAN), self::CHAIN_PLAN);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['work A in 1', 'work B in 2', 'work C in 3', 'after {{round}}'], $this->prompts());
        self::assertSame(['A' => 'done', 'B' => 'done', 'C' => 'done'], $this->rows());
    }

    /** A stage that ran to its end holds no claim: running it again takes what is ready now. */
    public function testAStageThatFailedReadsTheBoardAfresh(): void
    {
        $this->failures = ['work B' => 1];
        $failed = $this->engine()->runPlan($this->plans()->fromYamlString(self::QUEUE_PLAN), self::QUEUE_PLAN);
        self::assertSame(WorkflowStatus::Failed, $failed->status);
        $this->board(['B' => 'pending', 'D' => 'done', 'F' => 'done', 'G' => 'pending']);

        $resumed = $this->engine()->resumePlan($failed->workflowId);

        self::assertSame(['B' => 'completed', 'G' => 'completed'], self::itemStatuses($resumed));
    }

    /** @return iterable<string, array{bool, string, int, list<string>}> in a map, the point, which pass, what the resume dispatches */
    public static function roundKillPoints(): iterable
    {
        foreach (['top level' => false, 'map step' => true] as $where => $inMap) {
            yield "{$where}: inside round 2's review" => [$inMap, 'run review r2', 1, ['review r2', 'fix r2', 'review r3']];
            yield "{$where}: inside round 2's fix" => [$inMap, 'run fix r2', 1, ['review r2', 'fix r2', 'review r3']];
            yield "{$where}: inside round 3's review" => [$inMap, 'run review r3', 1, ['review r3']];
            yield "{$where}: a round on the record, the next not started" => [$inMap, 'round-recorded', 2, ['review r3']];
        }
    }

    /**
     * @dataProvider roundKillPoints
     * @param list<string> $dispatched
     */
    public function testAKilledReviewFixLoopResumesAtTheRoundItWasIn(bool $inMap, string $point, int $pass, array $dispatched): void
    {
        $loop = ['name' => 'loop', 'type' => 'review-fix', 'max' => 5,
            'reviewers' => [['name' => 'r', 'prompt' => 'review r{{round}}']], 'fixer' => ['name' => 'fix', 'prompt' => 'fix r{{round}}']];
        $plan = (string) json_encode(['name' => 'rf', 'stages' => [$inMap
            ? ['name' => 'rows', 'type' => 'map', 'from' => ['queue' => 'board.tsv', 'take' => 1], 'steps' => [$loop]]
            : $loop]]);
        $this->answers = [
            'review r1' => ReviewFixHarness::verdict([['major', 'x']]),
            'review r2' => ReviewFixHarness::verdict([['major', 'y']]),
            'review r3' => ReviewFixHarness::verdict([]),
        ];
        $runId = $this->runKilledAt($plan, $point, $pass);
        unlink($this->root . '/prompts');

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($dispatched, $this->prompts());
    }

    private const RELEASE_PLAN = <<<'YAML'
        name: release
        stages:
          - {name: build, agent: coder, prompt: "build {{version}}"}
          - {name: ship, agent: coder, prompt: "ship {{version}} {{build.output}}"}
        YAML;

    /** @return iterable<string, array{bool, string, string, list<string>}> an older record, how the first run ended, where the second stopped, what the third dispatches */
    public static function changedContexts(): iterable
    {
        foreach (['this version' => false, 'an older one' => true] as $by => $older) {
            yield "{$by}: killed run, resume killed before it started" => [$older, 'run ship 1 built 1', 'plan-stored', ['build 2', 'ship 2 built 2']];
            yield "{$by}: killed run, resume killed in its first stage" => [$older, 'run ship 1 built 1', 'run build 2', ['build 2', 'ship 2 built 2']];
            yield "{$by}: finished run, resume killed in its first stage" => [$older, '', 'run build 2', ['build 2', 'ship 2 built 2']];
            yield "{$by}: killed run, resume killed in its second stage" => [$older, 'run ship 1 built 1', 'run ship 2 built 2', ['ship 2 built 2']];
        }
    }

    /**
     * @dataProvider changedContexts
     * @param list<string> $dispatched
     */
    public function testAResumeWithANewContextKilledEarlyNeverHandsTheOldResultsOn(bool $older, string $first, string $second, array $dispatched): void
    {
        $this->answers = ['build 1' => 'built 1', 'build 2' => 'built 2'];
        $runId = $first === ''
            ? $this->engine()->runPlan($this->plans()->fromYamlString(self::RELEASE_PLAN), self::RELEASE_PLAN, ['version' => '1'])->workflowId
            : $this->runKilledAt(self::RELEASE_PLAN, $first, context: ['version' => '1']);
        if ($older) {
            $this->editRecord($runId, static fn (array $record): array => array_diff_key($record, ['planContext' => true]));
        }
        $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId, context: ['version' => '2']), $second);
        unlink($this->root . '/prompts');

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($dispatched, $this->prompts());
        self::assertSame('built 2', $resumed->stageResults[0]->output);
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<string, mixed>, string, ?string, list<string>}> the step's prompt, both contexts, what the preview says, what it refuses over, what the resume dispatches */
    public static function changedLists(): iterable
    {
        $abc = ['a', 'b', 'c'];
        yield 'the same list' => ['do {{item}}', ['xs' => $abc], ['xs' => $abc], '0 of 1 stage carried; `rows` resumes with 1 of 3 items settled; first live stage: `rows`', null, ['do b', 'do c']];
        yield 'a longer list' => ['do {{item}}', ['xs' => $abc], ['xs' => ['z', ...$abc]], '0 of 1 stage carried; `rows` resumes with 1 of 4 items settled; first live stage: `rows`', null, ['do z', 'do b', 'do c']];
        yield 'a list without the settled item' => ['do {{item}}', ['xs' => $abc], ['xs' => ['b', 'c']], '0 of 1 stage carried; 1 finished item of `rows` is not in the new list: a; first live stage: `rows`', '1 finished item of `rows` is not in the new list: a.', ['do b', 'do c']];
        yield 'an empty list' => ['do {{item}}', ['xs' => $abc], ['xs' => []], '0 of 1 stage carried; 1 finished item of `rows` is not in the new list: a; first live stage: `rows`', 'one that is gone would be left out of the result', []];
        yield 'a key each item reads' => [
            'do {{item}} {{how}}', ['xs' => $abc, 'how' => 'x'], ['xs' => $abc, 'how' => 'y'],
            '0 of 1 stage carried; first live stage: `rows` (it reads the changed context key "how")', 'what `rows` had done', ['do a y', 'do b y', 'do c y'],
        ];
    }

    /**
     * @dataProvider changedLists
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param list<string> $dispatched
     */
    public function testAMapStoppedHalfwayKeepsTheItemsAChangedContextLeavesAlone(string $prompt, array $before, array $after, string $line, ?string $lost, array $dispatched): void
    {
        $plan = "name: rows\nconfig: {maxConcurrent: 1}\nstages:\n  - {name: rows, type: map, from: {context: xs}, steps: [{name: s, prompt: '{$prompt}'}]}\n";
        $runId = $this->runKilledAt($plan, 'item-recorded', context: $before);
        unlink($this->root . '/prompts');

        $preview = $this->engine()->resumePreview($runId, context: $after);
        self::assertSame($line, $preview?->line());
        $lost === null ? self::assertNull($preview->refusal()) : self::assertStringContainsString($lost, (string) $preview->refusal());

        $resumed = $this->engine()->resumePlan($runId, context: $after);
        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($dispatched, $this->prompts());
    }

    /** @return iterable<string, array{string, list<array<string, mixed>>, list<string>, list<string>}> the stage, the new list, the finished items it no longer has, what the resume dispatches */
    public static function changedItems(): iterable
    {
        $map = 'type: map, from: {context: xs, key: /id}, steps: [{name: s, prompt: "do {{item.id}}"}]';
        yield 'members in another order' => [$map, [['n' => 1, 'id' => 'a'], ['n' => 1, 'id' => 'b'], ['n' => 1, 'id' => 'c']], [], ['do c']];
        yield 'items in another order' => [$map, [['id' => 'c', 'n' => 1], ['id' => 'b', 'n' => 1], ['id' => 'a', 'n' => 1]], [], ['do c']];
        yield 'one finished item edited' => [$map, [['id' => 'a', 'n' => 2], ['id' => 'b', 'n' => 1], ['id' => 'c', 'n' => 1]], ['a'], ['do a', 'do c']];
        yield 'an unfinished item edited' => [$map, [['id' => 'a', 'n' => 1], ['id' => 'b', 'n' => 1], ['id' => 'c', 'n' => 2]], [], ['do c']];
        yield 'every item has a new member' => [$map, [['id' => 'a', 'n' => 1, 'x' => 0], ['id' => 'b', 'n' => 1, 'x' => 0], ['id' => 'c', 'n' => 1, 'x' => 0]], ['a', 'b'], ['do a', 'do b', 'do c']];
        yield 'a finished item behind a lower max' => [str_replace('key: /id', 'key: /id, max: 3', $map), [['id' => 'z', 'n' => 1], ['id' => 'y', 'n' => 1], ['id' => 'a', 'n' => 1], ['id' => 'b', 'n' => 1]], ['b'], ['do z', 'do y']];
        $parallel = 'type: parallel, from: {context: xs, key: /id}, prompt: "do {{item.id}} {{item.n}}"';
        yield 'agents side by side, one item edited' => [$parallel, [['id' => 'b', 'n' => 1], ['id' => 'a', 'n' => 2], ['id' => 'c', 'n' => 1]], ['rows_a'], ['do a 2', 'do c 1']];
    }

    /**
     * @dataProvider changedItems
     * @param list<array<string, mixed>> $list
     * @param list<string> $gone
     * @param list<string> $dispatched
     */
    public function testAFinishedItemIsKnownByWhatItSaysAndNamedWhenTheNewListHasItNot(string $stage, array $list, array $gone, array $dispatched): void
    {
        $plan = "name: rows\nconfig: {maxConcurrent: 1}\nstages:\n  - {name: rows, {$stage}}\n";
        $runId = $this->runKilledAt($plan, str_contains($stage, 'map') ? 'item-recorded' : 'agent-recorded', 2, ['xs' => [['id' => 'a', 'n' => 1], ['id' => 'b', 'n' => 1], ['id' => 'c', 'n' => 1]]]);
        unlink($this->root . '/prompts');

        $preview = $this->engine()->resumePreview($runId, context: ['xs' => $list]);
        self::assertSame($gone, $preview?->unmatched);
        $gone === [] ? self::assertNull($preview->refusal()) : self::assertStringContainsString('of `rows` ' . (count($gone) === 1 ? 'is' : 'are') . ' not in the new list: ' . implode(', ', $gone), (string) $preview->refusal());

        $resumed = $this->engine()->resumePlan($runId, context: ['xs' => $list]);
        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($dispatched, $this->prompts());
    }

    /** The record of the old context is still the right answer to the old context. */
    public function testGoingBackToTheOldContextCarriesItsResults(): void
    {
        $runId = $this->runKilledAt(self::RELEASE_PLAN, 'run ship 1 ok', context: ['version' => '1']);
        $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId, context: ['version' => '2']), 'plan-stored');
        unlink($this->root . '/prompts');

        $this->engine()->resumePlan($runId, context: ['version' => '1']);

        self::assertSame(['ship 1 ok'], $this->prompts());
    }

    /** With a new context every row still to do is asked again, a finished one is not. */
    public function testANewContextKeepsWhatTheBoardSaysIsDone(): void
    {
        $plan = str_replace('work {{item.id}}', 'work {{item.id}} {{version}}', self::QUEUE_PLAN);
        $runId = $this->runKilledAt($plan, 'item-recorded', 2, ['version' => '1']);
        $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId, context: ['version' => '2']), 'plan-stored');
        unlink($this->root . '/prompts');

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['work F 2', 'check F'], $this->prompts());
        self::assertSame(['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'done by ok'], $this->rows());
    }

    /** An older ledger is translated by the plan it was written under, which a killed resume has replaced. */
    public function testAnOlderLedgerSurvivesAKilledResumeWithAnEditedPlan(): void
    {
        $this->files('a', 'b');
        $runId = $this->runKilledAt(self::SWEEP_PLAN, 'run work files/b.txt');
        $this->olderLedger($runId, self::SWEEP_PLAN);
        $edited = str_replace('type: map', "type: map\n    minSuccess: 1", self::SWEEP_PLAN);
        $this->killedAt(fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId, $this->plans()->fromYamlString($edited), $edited), 'plan-stored');
        unlink($this->root . '/prompts');

        $this->engine()->resumePlan($runId);

        self::assertSame(['work files/b.txt'], $this->prompts());
    }

    /** A record that says its run was running when it died is read like one that says paused. */
    public function testARecordLeftRunningStillHoldsItsRows(): void
    {
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'run work D');
        $this->editRecord($runId, static fn (array $record): array => array_replace($record, ['status' => 'running']));

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['B' => 'completed', 'D' => 'completed', 'F' => 'completed'], self::itemStatuses($resumed));
        self::assertSame(['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'done by ok'], $this->rows());
    }

    /** @return iterable<string, array{string, int, string}> the plan's head, how often B's agent fails, B's row afterwards */
    public static function haltsOverAnotherItem(): iterable
    {
        yield 'the agent ceiling' => ['config: {maxAgents: 1}', 0, 'pending'];
        yield 'fail fast' => ['config: {stopOnFirstFailure: true}', 1, 'blocked provider error'];
    }

    /**
     * An item stopped between two steps because of another one has not failed:
     * its row and the rows waiting on it stay to be done.
     *
     * @dataProvider haltsOverAnotherItem
     */
    public function testARowStoppedOverAnotherItemIsNotBlocked(string $head, int $failures, string $culprit): void
    {
        $this->boardLines(["A\t-\t-\tpending", "B\t-\t-\tpending", "C\t-\t-\tpending", "D\tC\t-\tpending"]);
        $plan = <<<YAML
            name: halt
            {$head}
            stages:
              - name: rows
                type: map
                from: {queue: board.tsv, chunk: 3, cascade: skip, settle: {blocked: {note: "provider error"}}}
                steps:
                  - {name: gate, type: command, command: ["sh", "-c", "[ ! -p hold-{{item.id}} ] || cat hold-{{item.id}}"]}
                  - {name: work, prompt: "work {{item.id}}"}
            YAML;
        $this->failures = ['work B' => $failures];
        // All three start together; B's first step ends when A has settled,
        // and C's when B has.
        $next = ['B', 'C'];
        foreach ($next as $id) {
            posix_mkfifo($this->root . "/hold-{$id}", 0600);
        }
        $this->interfere = function (string $reached) use (&$next): void {
            if ($reached === 'item-settled' && $next !== []) {
                file_put_contents($this->root . '/hold-' . array_shift($next), 'go');
            }
        };

        $halted = $this->engine(true)->runPlan($this->plans()->fromYamlString($plan), $plan);

        self::assertSame(WorkflowStatus::Failed, $halted->status);
        self::assertSame(['A' => 'done', 'B' => $culprit, 'C' => 'pending', 'D' => 'pending'], $this->rows());
        self::assertSame('cancelled', self::itemStatuses($halted)['C']);
        $this->interfere = null;

        $resumed = $this->engine()->resumePlan($halted->workflowId, budgetTokens: 50);

        self::assertContains('C', array_keys(self::itemStatuses($resumed)), 'the resume takes it up');
    }

    /** A row given back is anybody's, and so are its locks: the resume asks for them like a first claim. */
    public function testARowGivenBackWaitsForTheLockAnotherRunnerTookSince(): void
    {
        $this->boardLines(["A\t-\tsrc/x\tpending", "Z\t-\tsrc/x\tpending"]);
        $paused = $this->engine()->runPlan($this->plans()->fromYamlString(self::QUEUE_PLAN), self::QUEUE_PLAN, budgetTokens: 1);
        self::assertSame(['A' => 'pending', 'Z' => 'pending'], $this->rows());
        $this->boardLines(["A\t-\tsrc/x\tpending", "Z\t-\tsrc/x\trunning run other"]);

        $refused = $this->engine()->resumePlan($paused->workflowId);

        self::assertStringContainsString('A (not started: the plan row is not ready any more', (string) $refused->firstFailure()?->error);
        self::assertSame(['A' => 'pending', 'Z' => 'running run other'], $this->rows());
        self::assertSame(['work A'], $this->prompts());

        $this->boardLines(["A\t-\tsrc/x\tpending", "Z\t-\tsrc/x\tdone"]);
        $resumed = $this->engine()->resumePlan($paused->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['work A', 'check A'], $this->prompts(), 'the step it had finished is still finished');
    }

    /** The board outranks a record that lost an item's last step to a kill: older versions could lose one second of them. */
    public function testARowTheBoardReadsDoneIsReportedDoneThoughAStepIsMissing(): void
    {
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'item-settled');
        $this->editRecord($runId, static function (array $record): array {
            $record['mapProgress']['items'][0]['status'] = 'running';
            unset($record['mapProgress']['items'][0]['steps']['check']);

            return $record;
        });

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        $item = json_decode((string) $resumed->stageResults[0]->output, true)['items'][0];
        self::assertSame(['completed', 'not run again: the plan board reads done', ['work']], [$item['status'], $item['note'], array_keys($item['steps'])]);
        self::assertSame(1, \count(array_keys($this->prompts(), 'work B', true)));
    }

    /** What a killed run recorded of a failed item is what its resume reports of it. */
    public function testAFailedItemWhoseRowIsWrittenKeepsItsReason(): void
    {
        $this->failures = ['work B' => 9];
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'item-settled');

        $resumed = $this->engine()->resumePlan($runId);

        self::assertStringContainsString("B (step 'work' failed: ", (string) $resumed->firstFailure()?->error);
        self::assertStringStartsWith('blocked', $this->rows()['B']);
        self::assertSame(1, \count(array_keys($this->prompts(), 'work B', true)));
    }

    /** A done row set back to pending while the run was down is done again, though the run would carry it. */
    public function testARowResetWhileTheRunWasDownRunsAgain(): void
    {
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'run work D');
        $this->board(['B' => 'pending'] + $this->rows());

        $this->engine()->resumePlan($runId);

        self::assertSame(2, \count(array_keys($this->prompts(), 'work B', true)));
        self::assertSame(['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'done by ok'], $this->rows());
    }

    /** @return iterable<string, array{string, int, list<string>}> the point, which pass of it, and the prompts run twice */
    public static function includedKillPoints(): iterable
    {
        yield 'rows claimed, no item started' => ['queue-claimed', 1, []];
        yield 'inside the second item' => ['run check D', 1, ['check D']];
        yield 'a row written' => ['item-settled', 2, []];
        yield 'an item finished, its row not written' => ['item-recorded', 2, []];
    }

    /**
     * @dataProvider includedKillPoints
     * @param list<string> $twice
     */
    public function testAKilledQueueMapOfAnIncludedWorkflowTakesItsRowsBack(string $point, int $pass, array $twice): void
    {
        file_put_contents($this->root . '/workflows/drive.yaml', self::QUEUE_PLAN);
        $this->board(['B' => 'pending', 'D' => 'pending', 'F' => 'pending', 'X' => 'running run other']);
        $runId = $this->runKilledAt("name: outer\nstages:\n  - {name: all, uses: drive}\n", $point, $pass);

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'done by ok', 'X' => 'running run other'], $this->rows());
        $expected = ['work B', 'check B', 'work D', 'check D', 'work F', 'check F', ...$twice];
        $ran = $this->prompts();
        sort($expected);
        sort($ran);
        self::assertSame($expected, $ran);
    }

    /** @return iterable<string, array{bool}> */
    public static function savedOrPlan(): iterable
    {
        yield 'a saved workflow' => [true];
        yield 'a plan' => [false];
    }

    /**
     * Killed twice, so that what the first resume carried has to be kept too.
     *
     * @dataProvider savedOrPlan
     */
    public function testAnIncludedQueueMapAnswersAfterAKillWhatADirectOneDoes(bool $saved): void
    {
        $inner = self::QUEUE_PLAN . "\n  - {name: after, agent: coder, prompt: \"after {{rows.results}}\"}\n";
        $told = [];
        foreach (['direct' => $inner, 'included' => "name: outer\nstages:\n  - {name: all, uses: drive}\n"] as $kind => $plan) {
            $this->board(['B' => 'pending', 'D' => 'pending', 'F' => 'pending']);
            @unlink($this->root . '/prompts');
            file_put_contents($this->root . '/workflows/drive.yaml', $inner);
            if ($saved) {
                file_put_contents($this->root . "/workflows/{$kind}.yaml", $plan);
                $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->run($kind), 'run check D');
                $resume = static fn (WorkflowEngine $engine): WorkflowResult => $engine->resume($kind);
            } else {
                $runId = $this->runKilledAt($plan, 'run check D');
                $resume = static fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId);
            }
            $this->killedAt($resume, 'run check F');
            self::assertSame(WorkflowStatus::Completed, $resume($this->engine())->status);
            $told[$kind] = $this->prompts();
        }

        self::assertSame($told['direct'], $told['included']);
        self::assertSame(['work B', 'check B', 'work D', 'check D', 'check D', 'work F', 'check F', 'check F'], \array_slice($told['included'], 0, -1));
        $last = (string) end($told['included']);
        self::assertStringContainsString('"steps":{"work":', $last);
        self::assertStringNotContainsString('not run again', $last);
    }

    /** A version that kept no items there left the rows alone, and the board answers for them. */
    public function testAnIncludedWaveWithoutItemsIsReadByTheBoard(): void
    {
        file_put_contents($this->root . '/workflows/drive.yaml', self::QUEUE_PLAN);
        $runId = $this->runKilledAt("name: outer\nstages:\n  - {name: all, uses: drive}\n", 'run check D');
        $this->editRecord($runId, static function (array $record): array {
            self::assertCount(1, $record['dynamicWaves']);
            unset($record['dynamicWaves'][array_key_first($record['dynamicWaves'])]['progress']);

            return $record;
        });

        self::assertSame(WorkflowStatus::Completed, $this->engine()->resumePlan($runId)->status);
        self::assertSame(['work B', 'check B', 'work D', 'check D', 'work D', 'check D', 'work F', 'check F'], $this->prompts());
    }

    /** @return iterable<string, array{string, int}> the point and which pass of it */
    public static function includedReportPoints(): iterable
    {
        yield 'inside the last item' => ['run work F', 1];
        yield 'the map settled, inside the stage after it' => ['run after', 1];
    }

    /**
     * The finished items of its map are not run again, nor is the map when it had settled.
     *
     * @dataProvider includedReportPoints
     */
    public function testTheStageAfterAnIncludedQueueMapSeesTheRowsFinishedBeforeTheKill(string $point, int $pass): void
    {
        file_put_contents($this->root . '/workflows/drive.yaml', self::QUEUE_PLAN . "\n  - {name: after, agent: coder, prompt: \"after\", when: {stage: rows, pointer: /items/0/key, equals: B}}\n");
        $this->boardLines(["B\t-\t-\tpending", "D\t-\t-\tpending", "F\t-\t-\tpending", "G\tF\t-\tpending"]);
        $plan = "name: outer\nstages:\n  - {name: all, uses: drive}\n  - {name: again, uses: drive}\n";
        $runId = $this->runKilledAt($plan, $point, $pass);
        unlink($this->root . '/prompts');

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame("rows: completed\nafter: completed", $resumed->stageResults[0]->output);
        self::assertSame("rows: completed\nafter: skipped", $resumed->stageResults[1]->output);
        self::assertSame(
            [...($point === 'run after' ? [] : ['work F', 'check F']), 'after', 'work G', 'check G'],
            $this->prompts(),
            'and the same workflow, included once more, takes the rows ready then',
        );
    }

    /** The rows were taken for what the map said then. */
    public function testAnIncludedQueueMapThatWasEditedWhileTheRunWasDownReadsTheBoardAfresh(): void
    {
        $inner = "name: drive\nstages:\n  - {name: rows, type: map, from: {queue: board.tsv, chunk: 1}, steps: [{name: work, prompt: 'work {{item.id}}'}]}\n";
        file_put_contents($this->root . '/workflows/drive.yaml', $inner);
        $this->boardLines(["A\t-\t-\tpending", "B\t-\t-\tpending", "C\t-\t-\tpending"]);
        $runId = $this->runKilledAt("name: outer\nstages:\n  - {name: all, uses: drive}\n", 'run work B');
        unlink($this->root . '/prompts');
        file_put_contents($this->root . '/workflows/drive.yaml', str_replace('chunk: 1', 'chunk: 1, take: 1', $inner));

        self::assertSame(WorkflowStatus::Completed, $this->engine()->resumePlan($runId)->status);
        self::assertSame(['work B'], $this->prompts());
        self::assertSame(['A' => 'done', 'B' => 'done', 'C' => 'pending'], $this->rows());
    }

    /** Both includes of it are the same words in the same place, but only one of them was killed. */
    public function testAnIncludedQueueMapReachedTwiceTakesItsRecordedRowsOnce(): void
    {
        file_put_contents($this->root . '/workflows/drive.yaml', self::QUEUE_PLAN);
        file_put_contents($this->root . '/workflows/mid.yaml', "name: mid\nstages:\n  - {name: one, uses: drive}\n  - {name: two, uses: drive}\n");
        $this->boardLines(["B\t-\t-\tpending", "F\t-\t-\tpending", "G\tF\t-\tpending"]);
        $runId = $this->runKilledAt("name: outer\nstages:\n  - {name: all, uses: mid}\n", 'run work F');
        unlink($this->root . '/prompts');

        self::assertSame(WorkflowStatus::Completed, $this->engine()->resumePlan($runId)->status);
        self::assertSame(['work F', 'check F', 'work G', 'check G'], $this->prompts());
    }

    /** The included run keeps no record, so the including one has to say what its agents used. */
    public function testTheCeilingOfARunHoldsOverAKillInAnIncludedStage(): void
    {
        file_put_contents($this->root . '/workflows/drive.yaml', self::QUEUE_PLAN);
        file_put_contents($this->root . '/workflows/outer.yaml', "name: outer\nconfig: {maxTokens: 4}\nstages:\n  - {name: all, uses: drive}\n");
        $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->run('outer'), 'run check D');
        [$record] = glob($this->root . '/workflows/.running/*.json') ?: [''];
        $fold = ItemJournal::fold($record, json_decode((string) file_get_contents($record), true));
        self::assertSame([3, 3], [$fold['totalTokens'], $fold['agentsDispatched']]);

        $paused = $this->engine()->resume('outer');

        self::assertSame(WorkflowStatus::Paused, $paused->status);
        self::assertSame(4, $paused->totalTokens);
        self::assertSame(['work B', 'check B', 'work D', 'check D', 'check D'], $this->prompts());
    }

    public function testAPauseAtTheCeilingKeepsWhatTheItemsOfAnIncludedMapHaveDone(): void
    {
        file_put_contents($this->root . '/workflows/drive.yaml', self::QUEUE_PLAN);
        $outer = "name: outer\nconfig: {maxTokens: %d}\nstages:\n  - {name: all, uses: drive}\n";
        file_put_contents($this->root . '/workflows/outer.yaml', sprintf($outer, 3));
        self::assertSame(WorkflowStatus::Paused, $this->engine()->run('outer')->status);
        file_put_contents($this->root . '/workflows/outer.yaml', sprintf($outer, 99));

        self::assertSame(WorkflowStatus::Completed, $this->engine()->resume('outer')->status);
        self::assertSame(['work B', 'check B', 'work D', 'check D', 'work F', 'check F'], $this->prompts());
    }

    private const NINE_ITEMS = "name: nine\nconfig: {maxConcurrent: 1, %s}\nstages:\n  - {name: rows, type: map, from: {context: xs}, steps: [{name: work, prompt: 'work {{item}}'}]}\n";

    /** @return iterable<string, array{string, bool, WorkflowStatus, list<int>}> the ceiling, whether the workflow is a saved one, the end, and the items started over all calls */
    public static function ceilings(): iterable
    {
        foreach (['a saved workflow' => true, 'a plan' => false] as $kind => $saved) {
            yield "tokens, {$kind}" => ['maxTokens: 4', $saved, WorkflowStatus::Paused, [1, 2, 3, 3, 4, 4]];
            yield "agents, {$kind}" => ['maxAgents: 5', $saved, WorkflowStatus::Failed, [1, 2, 3, 3, 4, 4, 5]];
        }
    }

    /**
     * What the agent a kill stopped used is not known, so it does not count.
     *
     * @dataProvider ceilings
     * @param list<int> $started
     */
    public function testACeilingHoldsForTheRunHoweverOftenItIsKilled(string $ceiling, bool $saved, WorkflowStatus $end, array $started): void
    {
        $plan = sprintf(self::NINE_ITEMS, $ceiling);
        $context = ['xs' => range(1, 9)];
        if ($saved) {
            file_put_contents($this->root . '/workflows/nine.yaml', $plan);
            $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->run('nine', $context), 'run work 3');
            $resume = static fn (WorkflowEngine $engine): WorkflowResult => $engine->resume('nine');
        } else {
            $runId = $this->runKilledAt($plan, 'run work 3', context: $context);
            $resume = static fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId);
        }
        $this->killedAt($resume, 'run work 4');

        self::assertSame($end, $resume($this->engine())->status);
        self::assertSame(array_map(static fn (int $item): string => "work {$item}", $started), $this->prompts());
    }

    /** What is carried, and whether the run had ended, makes no difference to what its ID has used. */
    public function testAPlansCeilingCountsEveryCallAndItsBudgetOnlyTheOneItIsGivenTo(): void
    {
        $plan = "name: calls\nconfig: {maxTokens: %d}\nstages:\n  - {name: rows, type: map, from: {context: xs}, steps: [{name: work, prompt: 'work {{item}}'}]}\n";
        $resume = function (int $ceiling, array $items, ?int $budget = null) use ($plan, &$runId): WorkflowResult {
            $yaml = sprintf($plan, $ceiling);

            return $this->engine()->resumePlan($runId, $this->plans()->fromYamlString($yaml), $yaml, ['xs' => $items], budgetTokens: $budget);
        };
        $yaml = sprintf($plan, 3);
        $first = $this->engine()->runPlan($this->plans()->fromYamlString($yaml), $yaml, ['xs' => [1, 2, 3]]);
        $runId = $first->workflowId;
        self::assertSame([WorkflowStatus::Completed, 3], [$first->status, $first->totalTokens]);

        self::assertSame([WorkflowStatus::Paused, 0], [($again = $resume(3, [4]))->status, $again->totalTokens]);
        self::assertStringContainsString('budget exhausted (spent 3 of 3 tokens)', (string) $again->firstFailure()?->error);
        self::assertSame([WorkflowStatus::Completed, 1], [($raised = $resume(9, [4]))->status, $raised->totalTokens], 'the totals are of one call');
        $engine = $this->engine();
        $yaml = sprintf($plan, 9);
        $engine->resumePlan($runId, $this->plans()->fromYamlString($yaml), $yaml, ['xs' => [5]]);
        $engine->pause($runId);
        $capped = $resume(9, [6, 7, 8], budget: 2);
        self::assertSame([WorkflowStatus::Paused, 2], [$capped->status, $capped->totalTokens]);
        $record = json_decode((string) file_get_contents($this->root . "/workflows/.running/{$runId}.json"), true);
        self::assertSame([7, 7], [$record['totalTokens'], $record['agentsDispatched']], 'a pause of the finished run kept them too');
    }

    public function testABudgetStopInsideAnIncludedWorkflowNamesTheCeiling(): void
    {
        file_put_contents($this->root . '/workflows/drive.yaml', self::QUEUE_PLAN);
        $plan = "name: outer\nconfig: {maxTokens: 2}\nstages:\n  - {name: all, uses: drive}\n";

        $paused = $this->engine()->runPlan($this->plans()->fromYamlString($plan), $plan);

        self::assertSame(WorkflowStatus::Paused, $paused->status);
        self::assertSame(
            'included workflow "drive" stopped: budget exhausted (spent 2 of 2 tokens); the run is paused: raise the ceiling and resume',
            $paused->firstFailure()?->error,
        );
    }

    public function testAnIncludedClaimIsOneRunsOwn(): void
    {
        $claim = QueueWave::includedClaim('/r', 'plan-1', ['outer'], 'rows');

        self::assertSame($claim, QueueWave::includedClaim('/r', 'plan-1', ['outer'], 'rows'));
        self::assertCount(5, array_unique([
            $claim,
            QueueWave::includedClaim('/other', 'plan-1', ['outer'], 'rows'),
            QueueWave::includedClaim('/r', 'plan-2', ['outer'], 'rows'),
            QueueWave::includedClaim('/r', 'plan-1', ['outer', 'inner'], 'rows'),
            QueueWave::includedClaim('/r', 'plan-1', ['outer'], 'more'),
        ]));
    }

    private const STEPS_PLAN = <<<'YAML'
        name: steps
        stages:
          - name: each
            type: map
            from: {glob: "files/*.txt"}
            steps:
              - {name: a, prompt: "a"}
              - {name: b, prompt: "b on {{a.output}}"}
              - {name: s, prompt: "s", when: {step: a, contains: "never"}}
              - {name: c, prompt: "c on {{prevResult}}"}
              - {name: d, prompt: "d"}
        YAML;

    public function testAFileNameThatIsNotUtf8KeepsItsCreditOverAKill(): void
    {
        array_map('unlink', glob($this->root . '/files/*') ?: []);
        @mkdir($this->root . '/files');
        foreach (["0\xE7", "a\xE8", "a\xE9", 'b', "c\xFF"] as $name) {
            if (@file_put_contents("{$this->root}/files/{$name}.txt", 'x') === false) {
                self::markTestSkipped('this file system refuses a file name that is not UTF-8');
            }
        }
        $plan = "name: names\nconfig: {maxConcurrent: 1}\nstages:\n  - name: each\n    type: map\n    from: {glob: \"files/*.txt\"}\n    steps: [{name: work, prompt: \"work {{path}}\"}]\n";
        $runId = $this->runKilledAt($plan, 'run work files/b.txt');
        unlink($this->root . '/prompts');
        // The first one stays and is not run again. The name at the second one's
        // place is another file's now.
        unlink($this->root . "/files/a\xE8.txt");
        rename($this->root . "/files/a\xE9.txt", $this->root . "/files/a\xEA.txt");

        self::assertSame(WorkflowStatus::Completed, $this->engine()->resumePlan($runId)->status);
        self::assertSame(["work files/a\xEA.txt", 'work files/b.txt', "work files/c\xFF.txt"], $this->prompts());
    }

    public function testABoardRowThatIsNotUtf8KeepsItsAnswersOverAKill(): void
    {
        file_put_contents($this->root . '/board.tsv', "id\tprereqs\tlocks\tstatus\ttitle\nA\t-\t-\tpending\tcaf\xE9\nB\t-\t-\tpending\tb\n");
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'run work B');

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status);
        $rows = json_decode((string) $resumed->stageResults[0]->output, true)['items'];
        self::assertSame(['work', 'check'], array_keys($rows[0]['steps']));
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> the edit, and what the resume runs */
    public static function stepEdits(): iterable
    {
        yield 'none' => [[], ['d']];
        yield 'a middle step' => [['"b on {{a.output}}"' => '"b2 on {{a.output}}"'], ['b2 on ok', 'c on ok', 'd']];
        yield 'a step taken out' => [['      - {name: b, prompt: "b on {{a.output}}"}' . "\n" => ''], ['c on ok', 'd']];
        yield 'a step put in' => [['      - {name: b,' => "      - {name: n, prompt: \"n\"}\n      - {name: b,"], ['n', 'b on ok', 'c on ok', 'd']];
        yield 'a skipped step no longer skipped' => [['contains: "never"' => 'contains: "ok"'], ['s', 'c on ok', 'd']];
    }

    /**
     * A step's answer was made from the answers before it, so an item goes on
     * from the first step that differs and keeps nothing after it.
     *
     * @dataProvider stepEdits
     * @param array<string, string> $edit
     * @param list<string> $dispatched
     */
    public function testAnItemRunsAgainFromTheFirstStepThatChanged(array $edit, array $dispatched): void
    {
        $this->files('a');
        $runId = $this->runKilledAt(self::STEPS_PLAN, 'run d');
        unlink($this->root . '/prompts');
        $edited = strtr(self::STEPS_PLAN, $edit);
        self::assertSame($edit === [], $edited === self::STEPS_PLAN);

        $resumed = $this->engine()->resumePlan($runId, $this->plans()->fromYamlString($edited), $edited);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame($dispatched, $this->prompts());
    }

    /** Until the first stage settles the record says nothing of the resume under way. */
    public function testASavedRunBeingResumedCannotBeResumedByAnotherProcess(): void
    {
        file_put_contents($this->root . '/workflows/release.yaml', self::RELEASE_PLAN);
        $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->run('release', ['version' => '1']), 'run ship 1 ok');
        $refusal = null;
        $this->interfere = function (string $reached) use (&$refusal): void {
            if ($reached === 'run ship 1 ok' && $refusal === null) {
                $refusal = '';
                $pid = $this->forkTracked();
                if ($pid === 0) {
                    $this->interfere = null;
                    try {
                        $said = 'resumed: ' . $this->engine()->resume('release')->status->value;
                    } catch (\Throwable $e) {
                        $said = $e->getMessage();
                    }
                    file_put_contents($this->root . '/second', $said);
                    ForkedChild::exitNow(0);
                }
                pcntl_waitpid($pid, $status);
                $this->forgetForkedChild($pid);
                $refusal = (string) file_get_contents($this->root . '/second');
            }
        };
        $this->observer = $this->interfere;

        $resumed = $this->engine()->resume('release');

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertStringContainsString('is running in another process (pid ' . getmypid() . ')', $refusal);
        self::assertSame(['build 1', 'ship 1 ok', 'ship 1 ok'], $this->prompts());
        self::assertSame([], glob($this->root . '/workflows/.running/*.lease') ?: []);
    }

    /** @return iterable<string, array{string}> what puts the byte there */
    public static function strayBytes(): iterable
    {
        yield 'a command prints it' => ['printf "caf\\351 {{item.id}}"'];
        yield 'a command is cut inside a character' => ['printf x; yes é | tr -d "\n" | head -c 1200000'];
        yield 'the board holds it' => ['echo plain'];
    }

    /**
     * A byte that is not UTF-8 costs nothing but itself.
     *
     * @dataProvider strayBytes
     */
    public function testARecordIsKeptWhateverBytesTheRunMeets(string $command): void
    {
        $plan = (string) json_encode(['name' => 'bytes', 'stages' => [['name' => 'rows', 'type' => 'map', 'from' => ['queue' => 'board.tsv', 'chunk' => 1], 'steps' => [
            ['name' => 'say', 'type' => 'command', 'command' => ['sh', '-c', $command]],
            ['name' => 'work', 'prompt' => 'work {{item.id}}'],
        ]]]]);
        $title = $command === 'echo plain' ? "caf\xe9" : 'cafe';
        file_put_contents($this->root . '/board.tsv', "id\tstatus\ttitle\nB\tpending\t{$title}\nD\tpending\tplain\n");
        $runId = $this->runKilledAt($plan, 'run work D');

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['work B', 'work D', 'work D'], $this->prompts());
        self::assertSame(2, substr_count((string) file_get_contents($this->root . '/board.tsv'), "\tdone"));
        $record = json_decode((string) file_get_contents(glob($this->root . "/workflows/.running/{$runId}.json")[0]), true);
        self::assertSame('completed', $record['status']);
        if ($command !== 'echo plain') {
            self::assertCount(2, self::itemStatuses($resumed), 'the stage document is whole');
        }
    }

    /**
     * Two hundred rows with output, and the record is written whole a handful
     * of times: each item goes to the journal, which is still ahead of the board.
     */
    public function testEachItemOfALongQueueCostsWhatItProduced(): void
    {
        $ids = array_map(static fn (int $n): string => "R{$n}", range(1, 200));
        $this->board(array_fill_keys($ids, 'pending'));
        $this->answers = array_fill_keys(array_map(static fn (string $id): string => "work {$id}", $ids), str_repeat('x', 3000));
        $plan = str_replace(', settle: {done: {note: "by {{work.output}}"}}', '', self::QUEUE_PLAN);
        $bases = [];
        $behind = [];
        $this->interfere = function (string $reached) use (&$bases, &$behind): void {
            if ($reached !== 'item-recorded') {
                return;
            }
            [$file] = glob($this->root . '/workflows/.running/plan-*.json');
            $record = json_decode((string) file_get_contents($file), true);
            $bases[$record['itemJournal']] = true;
            $settled = \count(array_filter(ItemJournal::fold($file, $record)['mapProgress']['items'], static fn (array $item): bool => $item['status'] === 'completed'));
            $done = substr_count((string) file_get_contents($this->root . '/board.tsv'), "\tdone");
            if ($settled !== $done + 1) {
                $behind[] = [$settled, $done];
            }
        };

        $result = $this->engine(true)->runPlan($this->plans()->fromYamlString($plan), $plan);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame([], $behind, 'the item is on disk before its row says so');
        self::assertLessThanOrEqual(5, \count($bases), 'whole writes of the record while 200 items settled');
        self::assertSame([], glob($this->root . '/workflows/.running/*' . ItemJournal::SUFFIX), 'a settled stage needs none');
    }

    /** The first run's journal is all that is known of its items until the resumed one has written its own record. */
    public function testAResumeKilledBeforeItWroteAnythingLosesNothing(): void
    {
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'run work F');
        $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId), 'run work F');
        $this->killedAt(static fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId), 'step-recorded');

        $resumed = $this->engine()->resumePlan($runId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['work B', 'check B', 'work D', 'check D', 'work F', 'work F', 'work F', 'check F'], $this->prompts());
        self::assertSame(['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'done by ok'], $this->rows());
    }

    /** A budget pause is not the row's failure, so it is not written on the board as one. */
    public function testAnItemABudgetStoppedGoesBackToPendingAndResumes(): void
    {
        $plan = $this->plans()->fromYamlString(self::QUEUE_PLAN);
        $paused = $this->engine()->runPlan($plan, self::QUEUE_PLAN, budgetTokens: 3);
        self::assertSame(WorkflowStatus::Paused, $paused->status);
        self::assertSame(['B' => 'done by ok', 'D' => 'pending', 'F' => 'pending'], $this->rows());

        $resumed = $this->engine()->resumePlan($paused->workflowId);

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['work B', 'check B', 'work D', 'check D', 'work F', 'check F'], $this->prompts());
        self::assertSame(['B' => 'done by ok', 'D' => 'done by ok', 'F' => 'done by ok'], $this->rows());
    }

    public function testAKilledQueueRunsFinishedRowsAreInItsFeedAndInTheResumedRun(): void
    {
        $runId = $this->runKilledAt(self::QUEUE_PLAN, 'run check D', feed: true);

        self::assertSame(
            ['B work completed', 'B check completed', 'D work completed', 'D check interrupted'],
            $this->feed($runId),
        );

        $resumed = $this->withFeed(static fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId));

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        self::assertSame(['B' => 'completed', 'D' => 'completed', 'F' => 'completed'], self::itemStatuses($resumed));
        self::assertSame(
            ['B work completed', 'B check completed', 'D work completed', 'D check interrupted', 'D check completed', 'F work completed', 'F check completed'],
            $this->feed($runId),
            'one story: what the resume carried is not told twice',
        );
    }

    /** @return iterable<string, array{string, string, list<string>, \Closure(self): void}> plan, the prompt the kill lands in, the steps of both legs from there on, and what changes before the resume */
    public static function interruptedAgents(): iterable
    {
        $nothing = static function (): void {};
        yield "a queue map's row" => [self::QUEUE_PLAN, 'work D', ['D work interrupted', 'D work completed'], $nothing];
        yield 'a row of a later round of a looped map' => [self::CHAIN_PLAN, 'work B in 2', ['B work 2 interrupted', 'B work 2 completed'], $nothing];
        yield 'an item that has moved' => [self::SWEEP_PLAN, 'work files/c.txt', ['files/c.txt work interrupted', 'files/a.txt work completed', 'files/c.txt work completed'], static fn (self $test) => $test->files('a')];
        $loop = ['name' => 'loop', 'type' => 'review-fix', 'max' => 5,
            'reviewers' => [['prompt' => 'review r{{round}}']], 'fixer' => ['prompt' => 'fix r{{round}}']];
        $map = ['name' => 'rows', 'type' => 'map', 'from' => ['queue' => 'board.tsv', 'take' => 1], 'steps' => [$loop]];
        foreach (['at top level' => [$loop, ' loop'], 'in a map' => [$map, 'B loop']] as $where => [$stage, $name]) {
            yield "a later round's reviewer {$where}" => [(string) json_encode(['name' => 'rf', 'stages' => [$stage]]), 'review r2', [
                "{$name} reviewer 1 2 interrupted", "{$name} reviewer 1 2 completed",
            ], $nothing];
        }
    }

    /**
     * The agent that does the interrupted work again reads what the killed one
     * was told, and nobody else does.
     *
     * @dataProvider interruptedAgents
     * @param list<string> $steps
     * @param \Closure(self): void $meanwhile
     */
    public function testWhatAKilledAgentWasToldReachesTheOneThatDoesItsWorkAgain(string $plan, string $prompt, array $steps, \Closure $meanwhile): void
    {
        $this->files('b', 'c');
        $plan === self::CHAIN_PLAN && $this->boardLines(self::CHAIN);
        $this->answers = ['review r1' => ReviewFixHarness::verdict([['major', 'x']]), 'review r2' => ReviewFixHarness::verdict([])];
        $this->interfere = function (string $reached) use ($prompt): void {
            if ($reached !== 'run ' . $prompt) {
                return;
            }
            [$record] = glob($this->root . '/workflows/.running/*.plan') ?: [''];
            $runId = basename($record, '.plan');
            foreach (WorkflowStepFeed::forRun(\dirname($record), $runId)->drain()->steps() as $step) {
                if ($step->isRunning()) {
                    WorkflowAgentObserver::mailboxes($runId, $this->root . '/subagents')?->send($step->id, AgentMessage::new(AgentMessage::FROM_PARENT, 'leave the lock file'));
                }
            }
        };
        $runId = $this->runKilledAt($plan, 'run ' . $prompt, feed: true);
        $this->interfere = null;
        $meanwhile($this);

        $resumed = $this->withFeed(static fn (WorkflowEngine $engine): WorkflowResult => $engine->resumePlan($runId));

        self::assertSame(WorkflowStatus::Completed, $resumed->status, (string) $resumed->firstFailure()?->error);
        $feed = $this->feed($runId);
        self::assertSame($steps, \array_slice($feed, (int) array_search($steps[0], $feed, true), \count($steps)));
        self::assertSame([$prompt], array_keys(array_filter($this->told, static fn (string $said): bool => str_contains($said, 'leave the lock file'))));
        self::assertSame(1, substr_count($this->told[$prompt], 'leave the lock file'));
    }

    /** @return list<string> the run's agents in the order they started: item, step, part, round past the first, status */
    private function feed(string $runId): array
    {
        return array_map(
            static fn (WorkflowStep $step): string => preg_replace('/(?<=.) {2,}/', ' ', implode(' ', [
                $step->label->item, $step->label->step ?? $step->label->stage, $step->label->role, $step->label->round > 1 ? $step->label->round : '', $step->status,
            ])) ?? '',
            WorkflowStepFeed::forRun($this->root . '/workflows/.running', $runId)->drain()->steps(),
        );
    }

    /**
     * Drive a run whose agents run in the real executor and that has a feed.
     *
     * @param \Closure(WorkflowEngine): WorkflowResult $drive
     */
    private function withFeed(\Closure $drive): WorkflowResult
    {
        $provider = new ScriptedProvider([function (CompleteRequest $request): CompleteResponse {
            // Not the environment: it quotes the diff of the working tree, this file's too.
            $said = array_map(static fn ($message): string => preg_match('~^<(env|turn-context)>~', $message->content()) === 1 ? '' : $message->content(), $request->messages);
            $prompt = array_values(preg_grep('/^(work|check|review|fix|after) /', $said) ?: [''])[0];
            $this->told[$prompt] = ($this->told[$prompt] ?? '') . implode("\n", $said);

            return new CompleteResponse(content: (string) $this->reply($prompt));
        }]);
        $engine = $this->engine(executor: new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([])));
        $engine->setCheckpointObserver($this->observer);

        return WorkflowFeedAttachment::around($engine, static fn (): WorkflowResult => $drive($engine), null, $this->root . '/subagents');
    }

    /**
     * Run $plan in a child that kills itself the $pass-th time it reaches
     * $point; returns the run's id.
     *
     * @param array<string, mixed> $context the plan's context
     * @param bool $feed whether it is run {@see withFeed()}
     */
    private function runKilledAt(string $plan, string $point, int $pass = 1, array $context = [], bool $feed = false): string
    {
        $run = fn (WorkflowEngine $engine): WorkflowResult => $engine->runPlan($this->plans()->fromYamlString($plan), $plan, $context);
        $this->killedAt($feed ? fn (): WorkflowResult => $this->withFeed($run) : $run, $point, $pass);

        return 'plan-' . substr(hash('sha256', $plan), 0, 8) . '-1';
    }

    /**
     * Drive a run in a child that kills itself the $pass-th time it reaches $point.
     *
     * @param \Closure(WorkflowEngine): WorkflowResult $drive
     */
    private function killedAt(\Closure $drive, string $point, int $pass = 1): void
    {
        $pid = $this->forkTracked();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            $this->runToThePoint($drive, $point, $pass);
        }
        pcntl_waitpid($pid, $status);
        $this->forgetForkedChild($pid);
        self::assertTrue(pcntl_wifsignaled($status));
        self::assertFileDoesNotExist($this->root . '/ended', (string) @file_get_contents($this->root . '/ended'));
    }

    /**
     * The child's half of {@see killedAt()}: a run that never reaches the
     * point leaves a note, which the parent refuses. (Its exit says nothing:
     * a forked child leaves by SIGKILL either way.)
     *
     * @param \Closure(WorkflowEngine): WorkflowResult $drive
     */
    private function runToThePoint(\Closure $drive, string $point, int $pass): never
    {
        try {
            $interfere = $this->interfere;
            $this->observer = static function (string $reached) use ($point, &$pass, $interfere): void {
                $interfere === null || $interfere($reached);
                if ($reached === $point && --$pass === 0) {
                    posix_kill((int) getmypid(), \SIGKILL);
                }
            };
            $engine = $this->engine();
            $engine->setCheckpointObserver($this->observer);
            $ended = $drive($engine)->status->value;
        } catch (\Throwable $e) {
            $ended = $e->getMessage();
        }
        file_put_contents($this->root . '/ended', "{$ended} without reaching \"{$point}\"");
        ForkedChild::exitNow(0);
    }

    /** Give the record's item ledger the name an older version would have. */
    private function olderLedger(string $runId, string $plan): void
    {
        $stage = $this->plans()->fromYamlString($plan)->stages[0];
        unset($stage['steps']);
        $this->editRecord($runId, static fn (array $record): array => array_replace_recursive($record, [
            'mapProgress' => ['hash' => hash('sha256', (string) json_encode($stage, \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION))],
        ]));
    }

    /**
     * Rewrite the record as a version without a journal would have it.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $edit
     */
    private function editRecord(string $runId, \Closure $edit): void
    {
        [$file] = glob($this->root . "/workflows/*/{$runId}.json") ?: glob($this->root . "/workflows/.*/{$runId}.json");
        file_put_contents($file, json_encode($edit(array_diff_key(ItemJournal::fold($file, json_decode((string) file_get_contents($file), true)), ['itemJournal' => true]))));
        @unlink(ItemJournal::pathFor($file));
    }

    /** @param array<string, string> $rows id => status cell */
    private function board(array $rows): void
    {
        $this->boardLines(array_map(static fn (string $id, string $status): string => "{$id}\t-\t-\t{$status}", array_keys($rows), $rows));
    }

    private function files(string ...$names): void
    {
        @mkdir($this->root . '/files');
        foreach ($names as $name) {
            touch($this->root . "/files/{$name}.txt");
        }
    }

    /** @param list<string> $lines */
    private function boardLines(array $lines): void
    {
        file_put_contents($this->root . '/board.tsv', implode("\n", ["id\tprereqs\tlocks\tstatus", ...$lines]) . "\n");
    }

    /** @return array<string, string> */
    private function rows(): array
    {
        $rows = [];
        foreach (\array_slice(explode("\n", trim((string) file_get_contents($this->root . '/board.tsv'))), 1) as $line) {
            [$id, , , $status] = explode("\t", $line);
            $rows[$id] = $status;
        }

        return $rows;
    }

    /** @return array<string, string> */
    private static function itemStatuses(WorkflowResult $result): array
    {
        return array_column(json_decode((string) $result->stageResults[0]->output, true)['items'], 'status', 'key');
    }

    /** @return list<string> every prompt dispatched, by the killed run and by the resume */
    private function prompts(): array
    {
        // A run that dispatched nothing left no file.
        return is_file($this->root . '/prompts') ? (file($this->root . '/prompts', \FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    /** @internal the executor's body */
    public function answer(SubAgent $agent): AgentResult
    {
        $output = $this->reply($agent->task);

        return new AgentResult(
            agentId: $agent->id,
            status: $output === null ? AgentStatus::Failed : AgentStatus::Completed,
            output: $output,
            error: $output === null ? new \RuntimeException('provider error') : null,
            tokensUsed: 1,
        );
    }

    /** What $prompt is answered with; null when this run of it fails. */
    private function reply(string $prompt): ?string
    {
        file_put_contents($this->root . '/prompts', $prompt . "\n", \FILE_APPEND);
        if ($this->observer !== null) {
            ($this->observer)('run ' . $prompt);
        }
        if (($this->failures[$prompt] ?? 0) > 0) {
            --$this->failures[$prompt];

            return null;
        }

        return $this->answers[$prompt] ?? 'ok';
    }

    private function plans(): WorkflowRegistry
    {
        return new WorkflowRegistry($this->root . '/workflows');
    }

    /** @param bool $interfering whether {@see $interfere} watches this engine's run */
    private function engine(bool $interfering = false, ?ExecutorInterface $executor = null): WorkflowEngine
    {
        $executor ??= new class ($this) implements ExecutorInterface {
            public function __construct(private readonly WorkflowKillResumeTest $test) {}

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                return $this->test->answer($subAgent);
            }

            public function executeStream(SubAgent $subAgent, CompleteRequest $request): \Generator
            {
                yield $this->execute($subAgent, $request);
            }

            public function cancel(string $agentId): void {}

            public function cancelAll(): void {}
        };

        $engine = new WorkflowEngine($this->plans(), new AgentWorkerPool(1, $executor), environmentRoot: $this->root);
        $engine->setCheckpointObserver($interfering ? $this->interfere : null);

        return $engine;
    }
}
