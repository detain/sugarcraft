<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\ExecutorInterface;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Workflows\TaskBuilder;
use SugarCraft\Code\Workflows\Tasks;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowLoadException;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Code\Workflows\WorkflowTask;

/**
 * S2: a stage's `model:` ask rides the SAME channel a delegation's model
 * override rides (EngineBackend::withModel → the App the Runtime stamps onto
 * every request), decided by the ONE ladder ({@see
 * \SugarCraft\Code\Agents\ModelChoice}) TaskTool consults. An ask the
 * session cannot answer runs on the session's model — the workflow engine
 * resolves it in the parent and announces it once per asked name per run;
 * `modelAliases` routes names first. Absent, the dial is byte-identical to
 * the session default.
 */
final class StageModelSelectionTest extends TestCase
{
    use HomeSandboxTrait;

    private string $tempDir;

    /** @var list<SubAgent> */
    private array $modelDispatched = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/candy_code_wf_model_' . uniqid('', true);
        mkdir($this->tempDir . '/workflows', 0755, true);
        $this->useHomeSandbox($this->tempDir . '/home');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        foreach (glob($this->tempDir . '/workflows/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir . '/workflows');
        if (is_dir($this->tempDir . '/home')) {
            $tree = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tempDir . '/home', \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($tree as $node) {
                $node->isDir() && !$node->isLink() ? @rmdir($node->getPathname()) : @unlink($node->getPathname());
            }
            @rmdir($this->tempDir . '/home');
        }
        @rmdir($this->tempDir);
    }

    // ------------------------------------------------------------------ builder boundary

    public function testAModelAskPassesThroughTheBuilderTrimmed(): void
    {
        $task = (new TaskBuilder())->agent('coder')->prompt('work')->model(' fast-x ')->build();

        self::assertSame('fast-x', $task->model, 'the boundary trims; internals trust');
    }

    public function testATaskWithoutAModelCarriesNone(): void
    {
        self::assertNull((new TaskBuilder())->agent('coder')->prompt('work')->build()->model);
    }

    public function testABlankModelAskFailsClosedAtBuildTime(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/names no model/');

        (new TaskBuilder())->agent('coder')->prompt('work')->model('  ')->build();
    }

    public function testTheSubAgentWireCarriesTheModelBesideItsSiblings(): void
    {
        $wire = $this->stageWithModel('wire-me')->toArray();

        self::assertSame('wire-me', $wire['model'], 'the model ask is part of the run record');
    }

    // ------------------------------------------------------------------ engine threading

    public function testEveryStageDispatchCarriesItsOwnModelAsk(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register(
            (new WorkflowBuilder())
                ->name('models-thread')
                ->stage('work', [
                    Tasks::agent('coder')->prompt('asked')->model('x'),
                    Tasks::agent('coder')->prompt('plain'),
                    Tasks::agent('coder')->prompt('asked-again')->model('y'),
                ])
                ->build(),
        );

        $result = $this->threadEngine($registry)->run('models-thread');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(
            ['x', null, 'y'],
            array_map(static fn (SubAgent $agent): ?string => $agent->model, $this->modelDispatched),
            'each model ask reaches its own SubAgent; the unset task stays null',
        );
    }

    public function testAParallelStageCarriesEachAgentsModelSeparately(): void
    {
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register(
            (new WorkflowBuilder())
                ->name('models-fanout')
                ->parallel('work', [
                    Tasks::agent('coder')->prompt('left')->model('fast-l'),
                    Tasks::agent('coder')->prompt('right'),
                ])
                ->build(),
        );

        $result = $this->threadEngine($registry)->run('models-fanout');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        $byTask = [];
        foreach ($this->modelDispatched as $agent) {
            $byTask[$agent->task] = $agent->model;
        }
        self::assertSame(['left' => 'fast-l', 'right' => null], $byTask);
    }

    // ------------------------------------------------------------------ EngineExecutor legs

    public function testThePinnedModelIsTheOneDialedAndReported(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'structured answer')]);
        $agent = $this->stageWithModel('other-model');

        $result = (new EngineExecutor(EngineBackend::new($provider, 'm')))->execute(
            $agent,
            $this->modelWire(),
        );

        self::assertSame(AgentStatus::Completed, $result->status, (string) $result->error?->getMessage());
        self::assertSame('other-model', $provider->requests[0]->model, 'the ask pinned the dial');
        self::assertSame('other-model', $agent->runModel, 'and the run reports the model it dialed');
        self::assertSame('', $agent->askedModel, 'the ladder answered with the name it was given');
        self::assertSame('other-model', $agent->modelPair(), 'so the pair is just that name');
    }

    public function testAClaudeTierNameTheSessionCannotAnswerForRunsOnTheSessionModel(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'stage report')]);
        $agent = $this->stageWithModel('sonnet');

        $result = (new EngineExecutor(EngineBackend::new($provider, 'm')))->execute($agent, $this->modelWire());

        self::assertSame(AgentStatus::Completed, $result->status, (string) $result->error?->getMessage());
        self::assertSame('m', $provider->requests[0]->model, 'an unservable name never stops the stage');
        self::assertSame('m', $agent->runModel, 'and the row reports the model that really answered');
        self::assertSame('sonnet', $agent->askedModel, 'the tier name the stage spoke is kept beside it');
        self::assertSame('sonnet → m', $agent->modelPair(), 'and the row shows both names when they differ');
    }

    public function testAnIdThatIsNotAModelRunsOnTheSessionModel(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'stage report')]);

        $result = (new EngineExecutor(EngineBackend::new($provider, 'm')))->execute(
            $this->stageWithModel('two words'),
            $this->modelWire(),
        );

        self::assertSame(AgentStatus::Completed, $result->status, (string) $result->error?->getMessage());
        self::assertSame('m', $provider->requests[0]->model);
    }

    public function testAnAbsentModelAskDialsTheSessionDefaultUnchanged(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'stage report')]);
        $agent = $this->stageWithModel(null);

        $result = (new EngineExecutor(EngineBackend::new($provider, 'm')))->execute($agent, $this->modelWire());

        self::assertSame(AgentStatus::Completed, $result->status);
        self::assertSame('m', $provider->requests[0]->model, 'the legacy dial is byte-identical');
        self::assertSame('', $agent->runModel, 'nothing wrote the run model — the field keeps its pre-S2 shape');
        self::assertSame('', $agent->askedModel, 'no ask, no spoken name to keep');
        self::assertSame('stage report', $result->output);
    }

    public function testAStageAskingTheSessionModelRunsUntouchedButReported(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'stage report')]);
        $agent = $this->stageWithModel('m');

        $result = (new EngineExecutor(EngineBackend::new($provider, 'm')))->execute($agent, $this->modelWire());

        self::assertSame(AgentStatus::Completed, $result->status, 'asking the session model is never a refusal');
        self::assertSame('m', $provider->requests[0]->model);
        self::assertSame('m', $agent->runModel, 'the run model is reported whenever the stage named one');
        self::assertSame('', $agent->askedModel, 'the name it dialed was the name it spoke');
    }

    public function testInheritDefersToThePresetAndNeverRefuses(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'stage report')]);
        $agent = $this->stageWithModel('inherit');

        $result = (new EngineExecutor(EngineBackend::new($provider, 'm')))->execute($agent, $this->modelWire());

        self::assertSame(AgentStatus::Completed, $result->status, (string) $result->error?->getMessage());
        self::assertSame('m', $provider->requests[0]->model, 'a bare coder preset has no model of its own — session floor');
    }

    // ------------------------------------------------------------------ parent-side resolution

    /** A map whose preset asks for an unservable name runs every item, on the session model, with ONE notice. */
    public function testAMapStageAskingAnUnservableNameAnnouncesOncePerRun(): void
    {
        [$result, $provider] = $this->runReviewerMap(3);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['qwen', 'qwen', 'qwen'], array_map(static fn (CompleteRequest $r): string => $r->model, $provider->requests));
        $notices = array_values(array_filter($result->announcements, static fn (string $line): bool => str_contains($line, 'Model "sonnet"')));
        self::assertCount(1, $notices, implode("\n", $result->announcements));
        self::assertStringContainsString('(preset "reviewer"), a Claude Code tier name no scripted model answers to', $notices[0]);
        self::assertStringContainsString('runs on "qwen"', $notices[0]);
        self::assertStringContainsString('modelAliases', $notices[0]);
    }

    public function testAMappedNameDialsItsTargetWithATrailLineAndNoNotice(): void
    {
        Bootstrap::writeUserConfig(['modelAliases' => ['sonnet' => 'big/model']]);

        [$result, $provider] = $this->runReviewerMap(2);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['big/model', 'big/model'], array_map(static fn (CompleteRequest $r): string => $r->model, $provider->requests));
        self::assertSame(
            ['model: big/model (sonnet via modelAliases)'],
            array_values(array_filter($result->announcements, static fn (string $line): bool => str_contains($line, 'sonnet'))),
            'one quiet trail line per spoken name, never a fallback notice',
        );
        self::assertSame(['sonnet', 'sonnet'], self::askedModels($result), 'each run knows the name it was asked by, for its row pair');
    }

    /**
     * A pool with no engine to judge against (a process pool) still dials a
     * stage's name through modelAliases: a mapped name dispatches its target
     * with the trail line, and an unmapped tier name dispatches none, so the
     * worker runs its own default, with the tier notice.
     */
    public function testAProcessPoolStageIsDialedThroughTheAliasMapToo(): void
    {
        Bootstrap::writeUserConfig(['modelAliases' => ['x' => 'mapped/x']]);
        $registry = new WorkflowRegistry($this->tempDir . '/workflows');
        $registry->register(
            (new WorkflowBuilder())
                ->name('models-dialed')
                ->stage('work', [
                    Tasks::agent('coder')->prompt('mapped')->model('x'),
                    Tasks::agent('coder')->prompt('tier')->model('opus'),
                    Tasks::agent('coder')->prompt('typed')->model('typed/id'),
                ])
                ->build(),
        );

        $result = $this->threadEngine($registry)->run('models-dialed');

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(
            ['mapped/x', null, 'typed/id'],
            array_map(static fn (SubAgent $agent): ?string => $agent->model, $this->modelDispatched),
        );
        self::assertSame(['x', 'opus', ''], array_map(static fn (SubAgent $agent): string => $agent->askedModel, $this->modelDispatched));
        $lines = implode("\n", $result->announcements);
        self::assertStringContainsString('model: mapped/x (x via modelAliases)', $lines);
        self::assertStringContainsString((string) \SugarCraft\Code\Agents\ModelAliases::none()->tierNotice('opus', 'task "coder"'), $lines);
    }

    /**
     * The spoken name the parent judged rides into the run (which sees only
     * the pin, or none on a fallback) and back out on its result, so the
     * stage's row pairs `sonnet → <model>` the way a delegation's does.
     */
    public function testAFallenBackStageCarriesTheNameItWasAskedBy(): void
    {
        [$result] = $this->runReviewerMap(2);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['sonnet', 'sonnet'], self::askedModels($result));
    }

    public function testAnInheritAliasRunsOnTheSessionModelSilently(): void
    {
        Bootstrap::writeUserConfig(['modelAliases' => ['SONNET' => 'inherit']]);

        [$result, $provider] = $this->runReviewerMap(2);

        self::assertSame(WorkflowStatus::Completed, $result->status, (string) $result->firstFailure()?->error);
        self::assertSame(['qwen', 'qwen'], array_map(static fn (CompleteRequest $r): string => $r->model, $provider->requests));
        self::assertSame([], array_values(array_filter($result->announcements, static fn (string $line): bool => str_contains($line, 'sonnet'))));
    }

    // ------------------------------------------------------------------ YAML boundary

    public function testTheYamlModelKeyLandsOnTheTaskDtoInEveryForm(): void
    {
        $yaml = <<< "YAML"
        name: models-forms
        description: every spelling of the stage model key
        stages:
          - name: single
            agent: coder
            prompt: one
            model: fast-a
          - name: padded
            agent: coder
            prompt: two
            model: '  spaced  '
          - name: fanned
            parallel: true
            agents:
              - name: left
                prompt: three
                model: fast-b
              - name: right
                prompt: four
          - name: listed
            tasks:
              - agent: coder
                prompt: five
                model: fast-c
        YAML;

        $workflow = (new WorkflowRegistry($this->tempDir . '/workflows'))->fromYamlString($yaml, 'models-forms');

        self::assertSame('fast-a', $this->modelTaskOf($workflow, 0, 0)->model, 'a stage carries it');
        self::assertSame('spaced', $this->modelTaskOf($workflow, 1, 0)->model, 'the boundary trims');
        self::assertSame('fast-b', $this->modelTaskOf($workflow, 2, 0)->model, 'parallel agents carry their own');
        self::assertNull($this->modelTaskOf($workflow, 2, 1)->model, 'a sibling without one stays null');
        self::assertSame('fast-c', $this->modelTaskOf($workflow, 3, 0)->model, 'task-list entries carry their own');
    }

    public function testAModelKeyThatNamesNothingFailsTheLoad(): void
    {
        $cases = [
            'a number names no model' => ['model: 7', '/must be a string naming a model/'],
            'a list names no model' => ["model:\n      - fast", '/must be a string naming a model/'],
            'blank is refused, not read as session' => ['model: "   "', '/names no model/'],
        ];

        foreach ($cases as $why => [$line, $shape]) {
            $yaml = "name: closed\n"
                . "description: {$why}\n"
                . "stages:\n"
                . "  - name: work\n"
                . "    agent: coder\n"
                . "    prompt: check\n"
                . "    {$line}\n";

            $failed = false;
            try {
                (new WorkflowRegistry($this->tempDir . '/workflows'))->fromYamlString($yaml, 'closed');
            } catch (WorkflowLoadException $refusal) {
                $failed = true;
                self::assertMatchesRegularExpression($shape, $refusal->getMessage(), $why);
            }
            self::assertTrue($failed, $why . ' — a key the author wrote must name something');
        }
    }

    public function testTheStageTaskCollisionGuardCoversTheModelKey(): void
    {
        $yaml = "name: collide\n"
            . "description: the key belongs on each task\n"
            . "stages:\n"
            . "  - name: work\n"
            . "    model: fast-x\n"
            . "    tasks:\n"
            . "      - agent: coder\n"
            . "        prompt: check\n";

        $this->expectException(WorkflowLoadException::class);
        $this->expectExceptionMessageMatches('/"model" belongs on each task/');

        (new WorkflowRegistry($this->tempDir . '/workflows'))->fromYamlString($yaml, 'collide');
    }

    // ------------------------------------------------------------------ helpers

    /** @internal the capturing fake's body; public only so the anonymous class can reach it */
    public function captureModelDispatch(SubAgent $subAgent): AgentResult
    {
        $this->modelDispatched[] = $subAgent;

        return new AgentResult(
            agentId: $subAgent->id,
            status: AgentStatus::Completed,
            output: 'OUT[' . $subAgent->task . ']',
            error: null,
            tokensUsed: 1,
            costUsd: 0.0,
            startedAt: new \DateTimeImmutable(),
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * A map of $items items whose one step runs as a `reviewer` preset that
     * says `model: sonnet`, on an engine-backed pool whose session runs "qwen".
     *
     * @return array{0: \SugarCraft\Code\Workflows\WorkflowResult, 1: ScriptedProvider}
     */
    private function runReviewerMap(int $items): array
    {
        $provider = new ScriptedProvider(array_fill(0, $items, new CompleteResponse(content: 'reviewed')));
        $engine = new WorkflowEngine(
            new WorkflowRegistry($this->tempDir . '/workflows'),
            new AgentWorkerPool(1, new EngineExecutor(EngineBackend::new($provider, 'qwen'))),
        );
        $engine->setAgentRoster([new Agent(
            name: 'reviewer',
            description: 'reviews',
            prompt: 'You review.',
            model: 'sonnet',
            provider: 'x',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: false,
        )]);
        $workflow = (new WorkflowRegistry())->fromYamlString(<<<'YAML'
            name: review-map
            stages:
              - name: per
                type: map
                from: {context: items}
                steps:
                  - {name: r1s, preset: reviewer, prompt: "review {{item}}", tools: []}
            YAML);

        return [$engine->runFromPhp(static fn () => $workflow, ['items' => array_map(static fn (int $i): string => 'item' . $i, range(1, $items))]), $provider];
    }

    /**
     * Every agent result's spoken model name, in run order.
     *
     * @return list<?string>
     */
    private static function askedModels(\SugarCraft\Code\Workflows\WorkflowResult $result): array
    {
        $asked = [];
        foreach ($result->stageResults as $stage) {
            foreach ($stage->agents as $agent) {
                $asked[] = $agent->askedModel;
            }
        }

        return $asked;
    }

    private function threadEngine(WorkflowRegistry $registry): WorkflowEngine
    {
        return new WorkflowEngine($registry, new AgentWorkerPool(1, $this->capturingExecutor()));
    }

    private function capturingExecutor(): ExecutorInterface
    {
        return new class ($this) implements ExecutorInterface {
            public function __construct(private readonly StageModelSelectionTest $test)
            {
            }

            public function execute(SubAgent $subAgent, CompleteRequest $request): AgentResult
            {
                return $this->test->captureModelDispatch($subAgent);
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
    }

    private function stageWithModel(?string $model): SubAgent
    {
        return new SubAgent(
            id: 'stage-model-' . bin2hex(random_bytes(4)),
            agent: RosterAgent::named('coder'),
            task: 'check the lib',
            timeout: 30,
            model: $model,
        );
    }

    private function modelWire(): CompleteRequest
    {
        return new CompleteRequest(model: 'm', messages: [['role' => 'user', 'content' => 'check the lib']]);
    }

    private function modelTaskOf(Workflow $workflow, int $stageIndex, int $taskIndex): WorkflowTask
    {
        return $workflow->stages[$stageIndex]['tasks'][$taskIndex];
    }
}
