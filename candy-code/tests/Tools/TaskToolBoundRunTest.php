<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;

/**
 * The bounds of a delegated run, proven end to end.
 *
 * A bound that parses correctly but never stops the runaway is decoration.
 * Each test here drives a provider whose loop does NOT end on its own and
 * asserts that the run stops where the bound says — a call's own `max_turns`
 * overriding the preset's, a `timeout` stopping a looping run where the
 * cooperative clock says it must, a refused bound costing zero provider
 * calls, and an agent with no bound anywhere never being clipped at the
 * number the old defaults once carried. State is asserted, never elapsed
 * time; the timeout legs run on injected or minimal real clocks so no
 * assertion reads the wall.
 */
final class TaskToolBoundRunTest extends TestCase
{
    private string $storeDir;

    private SuspendedDelegations $store;

    protected function setUp(): void
    {
        $this->storeDir = sys_get_temp_dir() . '/sc_task_bound_' . bin2hex(random_bytes(6));
        $this->store = new SuspendedDelegations($this->storeDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storeDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storeDir);
    }

    public function testTheCallsMaxTurnsOverridesThePresetsCapAndKeepsTheRunResumable(): void
    {
        $probe = self::probe('probe');
        // Two looping steps, then the cap's no-tools summary answer. Preset
        // cap 5 would need five looping steps before it ever spoke.
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'probe', [])]),
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_2', 'probe', [])]),
            new CompleteResponse(content: 'done: probed twice; remaining: everything else'),
        ]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe'], maxTurns: 5));
        $engine = EngineBackend::new($provider, 'm')->withTools([$probe]);

        $result = (new TaskTool($manager, suspended: $this->store))
            ->withEngine($engine)
            ->execute(self::call(['max_turns' => 2]));

        self::assertFalse($result->isError(), $result->content());
        self::assertStringContainsString('stopped at its step cap (2)', $result->content(), 'the CALL set the cap, not the preset');
        self::assertStringNotContainsString('(5)', $result->content());
        self::assertCount(2, $probe->calls);
        self::assertCount(3, $provider->requests, 'two looping steps and the cap summary');
        self::assertTrue($manager->subAgentsOf('coder')[0]->stepCapped, 'the row reads the cap off the call');
        self::assertNotNull($this->store->load(self::resumeId($result->content())), 'the capped run stays resumable');
    }

    public function testABoundThatIsNotAPositiveWholeNumberIsRefusedBeforeTheRun(): void
    {
        $probe = self::probe('probe');
        $provider = new ScriptedProvider([new CompleteResponse(content: 'never reached')]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe'], maxTurns: 5));
        $engine = EngineBackend::new($provider, 'm')->withTools([$probe]);
        $tool = (new TaskTool($manager, suspended: $this->store))->withEngine($engine);

        foreach ([['max_turns', 'three'], ['max_turns', 0], ['timeout', -5], ['timeout', '10m']] as [$key, $value]) {
            $result = $tool->execute(self::call([$key => $value]));

            self::assertTrue($result->isError(), "a {$key} of {$value} must not launch a run");
            self::assertStringContainsString('must be a whole number of at least 1', $result->content());
            self::assertStringContainsString("\"{$key}\"", $result->content(), 'the refusal names the bound it rejected');
        }

        self::assertSame([], $provider->requests, 'a refused bound costs no provider call');
        self::assertSame([], $probe->calls);
        self::assertSame([], $manager->subAgentsOf('coder'), 'nothing was even recorded');
    }

    public function testTheCallsTimeoutStopsALoopingForegroundRunAndKeepsItsResumeId(): void
    {
        $probe = self::probe('probe');
        // The script never answers with a report: only the bound stops this.
        // A closure entry answers at call time, so every step calls the probe
        // with fresh arguments: the loop is real, and the repeat-call guard
        // must not race the bound. The injected clock advances a fixed notch
        // per read, so the run steps at least once before the deadline passes
        // and never touches the wall.
        $provider = new ScriptedProvider([
            static function (): CompleteResponse {
                static $step = 0;
                $step++;

                return new CompleteResponse(content: '', toolCalls: [new ToolCall("call_{$step}", 'probe', ['path' => "loop-{$step}"])]);
            },
        ]);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe']));
        $engine = EngineBackend::new($provider, 'm')->withTools([$probe]);
        $now = 0.0;
        $clock = static function () use (&$now): float {
            $read = $now;
            $now += 0.6;

            return $read;
        };

        $result = (new TaskTool($manager, suspended: $this->store))
            ->withEngine($engine)
            ->withActivityClock($clock)
            ->execute(self::call(['timeout' => 1]));

        self::assertTrue($result->isError());
        self::assertStringContainsString('timed out', $result->content());
        self::assertStringContainsString('ran past its 1 s timeout', $result->content(), 'the refusal carries the bound that fired');
        self::assertGreaterThanOrEqual(1, \count($provider->requests), 'the run really stepped before it stopped');
        self::assertLessThanOrEqual(6, \count($provider->requests), 'the bound stopped the loop, not the script');
        $resumeId = self::resumeId($result->content());
        self::assertNotNull($this->store->load($resumeId), 'the timed-out run is resumable');
        self::assertStringContainsString('"resume": "' . $resumeId . '"', $result->content());
    }

    public function testAnEngineExecutorRunPastItsAgentsTimeoutSettlesAsTimedOut(): void
    {
        // The pool's forking path kills the child from outside; this door is
        // the synchronous path, where only the run's own cooperative check
        // can stop it. Fresh arguments per step keep the repeat-call guard
        // out of the race. One real second, no timing assertions.
        $probe = self::probe('probe');
        $provider = new ScriptedProvider([
            static function (): CompleteResponse {
                static $step = 0;
                $step++;

                return new CompleteResponse(content: '', toolCalls: [new ToolCall("call_{$step}", 'probe', ['path' => "spin-{$step}"])]);
            },
        ]);
        $subAgent = new SubAgent(
            id: 'slow-' . bin2hex(random_bytes(4)),
            agent: RosterAgent::named('coder', ['probe']),
            task: 'loop until stopped',
            timeout: 1,
        );

        $result = (new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([$probe])))
            ->execute($subAgent, new CompleteRequest(model: 'm', messages: []));

        self::assertSame(AgentStatus::TimedOut, $result->status, 'the run stopped itself at its bound');
        self::assertGreaterThanOrEqual(1, \count($provider->requests), 'the loop ran before the deadline');
        self::assertStringContainsString('timeout', (string) $result->error?->getMessage(), 'the failure names why it stopped');
    }

    public function testAnUncappedRunWalksTwoHundredAndOneStepsWithoutBeingClipped(): void
    {
        // The old defaults clipped every agent at the ceiling of the day;
        // with no bound set anywhere the cap must simply not exist.
        $probe = self::probe('probe');
        $script = [];
        for ($step = 1; $step <= 200; $step++) {
            $script[] = new CompleteResponse(content: '', toolCalls: [new ToolCall("call_{$step}", 'probe', ['path' => "step-{$step}"])]);
        }
        $script[] = new CompleteResponse(content: 'all done');
        $provider = new ScriptedProvider($script);
        $manager = self::manager([$probe], RosterAgent::named('coder', ['probe']));
        $engine = EngineBackend::new($provider, 'm')->withTools([$probe]);

        $result = (new TaskTool($manager, suspended: $this->store))
            ->withEngine($engine)
            ->execute(self::call());

        self::assertFalse($result->isError(), $result->content());
        self::assertStringStartsWith(\SugarCraft\Code\Context\DelegatedOutputFence::wrap('all done'), $result->content());
        self::assertStringNotContainsString('cap', $result->content(), 'no cap was hit on the way');
        self::assertCount(201, $provider->requests);
        self::assertCount(200, $probe->calls);
    }

    /**
     * A Task tool with no engine bound dispatches through the worker pool,
     * which reads the run's bounds off the SubAgent: the call's own timeout
     * and turn cap must reach it there too, else the preset's.
     */
    public function testTheUnboundFallbackCarriesTheCallsAndThePresetsBounds(): void
    {
        $executor = new class implements \SugarCraft\Code\Agents\ExecutorInterface {
            public function execute(SubAgent $agent, CompleteRequest $request): \SugarCraft\Code\Agents\AgentResult
            {
                return new \SugarCraft\Code\Agents\AgentResult($agent->id, AgentStatus::Completed, sprintf('timeout=%d turns=%s', $agent->timeout, var_export($agent->agent->maxTurns, true)));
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
        $pool = new \SugarCraft\Code\Agents\AgentWorkerPool(maxConcurrent: 1, executor: $executor);
        $preset = new Agent(name: 'coder', description: 'd', prompt: 'p', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true, maxTurns: 7, timeout: 90);

        $called = (new TaskTool(self::manager([], $preset), $pool, suspended: $this->store))->execute(self::call(['timeout' => 30, 'max_turns' => 3]));
        self::assertStringContainsString('timeout=30 turns=3', $called->content(), $called->content());

        $own = (new TaskTool(self::manager([], $preset), $pool, suspended: $this->store))->execute(self::call());
        self::assertStringContainsString('timeout=90 turns=7', $own->content(), $own->content());
    }

    /**
     * The unbound fallback dials the spoken name through modelAliases: a
     * mapped name sends its target, and an unmapped tier name or `inherit`
     * sends none, so the worker runs its provider's own model.
     */
    public function testTheUnboundFallbackDialsTheModelThroughTheAliasMap(): void
    {
        $executor = new class implements \SugarCraft\Code\Agents\ExecutorInterface {
            public function execute(SubAgent $agent, CompleteRequest $request): \SugarCraft\Code\Agents\AgentResult
            {
                return new \SugarCraft\Code\Agents\AgentResult($agent->id, AgentStatus::Completed, 'model=[' . $request->model . ']');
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
        $pool = new \SugarCraft\Code\Agents\AgentWorkerPool(maxConcurrent: 1, executor: $executor);
        $preset = new Agent(name: 'coder', description: 'd', prompt: 'p', model: 'inherit', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true);
        $run = fn (array $args): string => (new TaskTool(self::manager([], $preset), $pool, suspended: $this->store))->execute(self::call($args))->content();

        \SugarCraft\Code\Config\Settings\SessionSettings::apply(['modelAliases' => ['sonnet' => 'served/sonnet']]);
        try {
            self::assertStringContainsString('model=[served/sonnet]', $run(['model' => 'sonnet']));
            self::assertStringContainsString('model=[]', $run(['model' => 'opus']), 'an unmapped tier name sends no name');
            self::assertStringContainsString('model=[]', $run([]), 'the preset\'s inherit is not a model name');
        } finally {
            \SugarCraft\Code\Config\Settings\SessionSettings::reset();
        }
    }

    // ------------------------------------------------------------------ shared harness

    private static function call(array $overrides = []): array
    {
        return $overrides + [
            'description' => 'Audit sugar-core',
            'prompt' => 'Audit sugar-core and report the findings',
            'agent' => 'coder',
        ];
    }

    private static function resumeId(string $refusal): string
    {
        self::assertMatchesRegularExpression('/"resume": "([0-9a-f]{16})"/', $refusal, 'the refusal names a resume id');
        preg_match('/"resume": "([0-9a-f]{16})"/', $refusal, $m);

        return $m[1];
    }

    /**
     * @param list<Tool> $registry
     */
    private static function manager(array $registry, Agent $agent): AgentManager
    {
        $manager = new AgentManager(
            new ScriptedProvider([]),
            new SkillRegistry(),
            toolRegistry: $registry === [] ? null : $registry,
            toolUniverse: $registry === [] ? null : $registry,
        );
        $manager->register($agent);

        return $manager;
    }

    /**
     * @return Tool&object{calls: list<array<string, mixed>>}
     */
    private static function probe(string $name): Tool
    {
        return new class ($name) implements Tool {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function __construct(private string $name)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return 'records its calls';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                $id = (string) ($args['id'] ?? '');
                unset($args['id']);
                $this->calls[] = $args;

                return new ToolResult(toolCallId: $id, content: $this->name . ' ok');
            }
        };
    }
}
