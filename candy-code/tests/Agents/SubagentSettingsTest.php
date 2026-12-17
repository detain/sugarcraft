<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentLimits;
use SugarCraft\Code\Agents\AgentPoolConfig;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\BlankReturnResume;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\LayeredSettings;
use SugarCraft\Code\Config\Settings\RiskClass;
use SugarCraft\Code\Config\Settings\SettingsSchema;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolLimits;
use SugarCraft\Code\Tools\ToolResult;

/**
 * Roadmap N-P4f: the sub-agent constants are settings.
 *
 * `subagentMaxTurns` and `subagentTimeoutSeconds` are the step cap and the
 * wall-clock bound for a run whose call and preset set none; neither has a
 * default, because an agent carries no default bound.
 * `subagentMaxConcurrent` is the per-batch `Task` cap and the pool width, fed
 * by `Bootstrap::agentPoolConfig()`. `subagentMaxDepth` and
 * `subagentMaxActive` are the session `Task`'s delegation caps, handed over
 * per turn through `ToolLimits::applyTo()` → `TaskTool::withDelegationLimits()`.
 * All are Spend, so no project file can set them, and each default IS
 * the constant it replaced.
 */
final class SubagentSettingsTest extends TestCase
{
    use HomeSandboxTrait;

    private const KEYS = [
        AgentLimits::MAX_TURNS_SETTINGS_KEY,
        AgentLimits::TIMEOUT_SETTINGS_KEY,
        AgentPoolConfig::MAX_CONCURRENT_SETTINGS_KEY,
        ToolLimits::SUBAGENT_MAX_DEPTH_KEY,
        ToolLimits::SUBAGENT_MAX_ACTIVE_KEY,
    ];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/sc_subagent_settings_' . bin2hex(random_bytes(6));
        $this->useHomeSandbox($this->dir . '/home');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        $this->removeTree($this->dir);

        parent::tearDown();
    }

    public function testEveryDefaultIsTheConstantItReplaced(): void
    {
        self::assertFalse(\defined(TaskTool::class . '::DEFAULT_MAX_TURNS'), 'an agent carries no default step cap');
        self::assertFalse(\defined(EngineExecutor::class . '::DEFAULT_MAX_TURNS'), 'an agent carries no default step cap');
        self::assertNull((new AgentPoolConfig())->maxConcurrent, 'the pool ships uncapped');
        self::assertNull((new AgentPoolConfig())->defaultTimeoutSeconds, 'the pool ships unbounded in time');
        self::assertNull(TaskTool::MAX_CONCURRENT_AGENTS, 'the session ships uncapped');

        self::assertSame(TaskTool::MAX_DELEGATION_DEPTH, SettingsSchema::byKey(ToolLimits::SUBAGENT_MAX_DEPTH_KEY)?->default);

        // These keys deliberately have NO default: unset bounds nothing, and
        // the table says so rather than printing a number nobody chose.
        $noDefault = [
            AgentPoolConfig::MAX_CONCURRENT_SETTINGS_KEY => 'no cap',
            ToolLimits::SUBAGENT_MAX_ACTIVE_KEY => 'no cap',
            AgentLimits::MAX_TURNS_SETTINGS_KEY => 'no cap',
            AgentLimits::TIMEOUT_SETTINGS_KEY => 'no limit',
        ];
        foreach ($noDefault as $key => $text) {
            $definition = SettingsSchema::byKey($key);
            self::assertNull($definition?->default, $key);
            self::assertSame($text, $definition?->defaultText, $key);
            self::assertSame(0, $definition?->min, $key . ' accepts 0 as the no-bound spelling');
        }
    }

    public function testEveryKeyIsSpendAndUserTierOnly(): void
    {
        foreach (self::KEYS as $key) {
            $definition = SettingsSchema::byKey($key);
            self::assertNotNull($definition, $key);
            self::assertSame(RiskClass::Spend, $definition->riskClass, $key);
            self::assertTrue($definition->layered, $key);
            self::assertFalse($definition->projectSettable, $key);
            self::assertContains($key, LayeredSettings::userTierOnlyKeys());
        }
    }

    #[DataProvider('bounds')]
    public function testTheFallbackBoundsHonourOnlyAValidPositiveSetting(mixed $value, ?int $expected): void
    {
        self::assertSame($expected, AgentLimits::maxTurns([AgentLimits::MAX_TURNS_SETTINGS_KEY => $value]));
        self::assertSame($expected, AgentLimits::timeoutSeconds([AgentLimits::TIMEOUT_SETTINGS_KEY => $value]));
    }

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function bounds(): array
    {
        return [
            'set' => [40, 40],
            'one' => [1, 1],
            'integral float' => [12.0, 12],
            'zero is no bound' => [0, null],
            'negative' => [-5, null],
            'numeric string' => ['40', null],
            'unset is no bound' => [null, null],
        ];
    }

    /** An agent with no cap anywhere runs past the old 200-step default. */
    public function testAStageRunWithNoCapAnywhereIsNotStoppedAtTwoHundredSteps(): void
    {
        $script = [];
        for ($step = 1; $step <= 205; $step++) {
            $script[] = new CompleteResponse(content: '', toolCalls: [new ToolCall('call_' . $step, 'probe', ['step' => $step])]);
        }
        $script[] = new CompleteResponse(content: 'done after 205 steps');
        $provider = new ScriptedProvider($script);
        $executor = new EngineExecutor(EngineBackend::new($provider, 'm')->withTools([self::probe()]));

        $agent = new SubAgent(id: 'uncapped', agent: RosterAgent::named('coder'), task: 'loop');
        $result = $executor->execute($agent, new CompleteRequest(model: 'm', messages: [['role' => 'user', 'content' => 'loop']]));

        self::assertSame(AgentStatus::Completed, $result->status, (string) $result->error?->getMessage());
        self::assertSame('done after 205 steps', $result->output);
        self::assertCount(206, $provider->requests, 'every step ran, and no step-budget summary was asked for');
    }

    /** The Task call's own `max_turns` wins over the preset's, which wins over the setting. */
    public function testATaskCallsOwnStepCapWinsOverThePresetAndTheSetting(): void
    {
        Bootstrap::writeUserConfig([AgentLimits::MAX_TURNS_SETTINGS_KEY => 5]);

        $caps = [];
        foreach ([[null, null], [null, 4], [2, 4]] as [$call, $preset]) {
            $tools = [self::probe()];
            $manager = new \SugarCraft\Code\Agents\AgentManager(new ScriptedProvider([]), new \SugarCraft\Code\Skills\SkillRegistry(), toolRegistry: $tools, toolUniverse: $tools);
            $manager->register(RosterAgent::named('coder', ['probe'], maxTurns: $preset));
            $frames = [];
            $task = (new TaskTool($manager, suspended: new \SugarCraft\Code\Agents\SuspendedDelegations($this->dir . '/suspended')))
                ->withEngine(EngineBackend::new(new ScriptedProvider([new CompleteResponse(content: 'ok')]), 'm')->withTools($tools))
                ->withSubAgentEmitter(static function (\SugarCraft\Code\Events\SubAgentActivity $activity) use (&$frames): void {
                    $frames[] = $activity->stats['maxSteps'] ?? null;
                });

            $task->execute(['description' => 'Cap', 'prompt' => 'go', 'agent' => 'coder'] + ($call === null ? [] : ['max_turns' => $call]));
            $caps[] = max(array_filter($frames, 'is_int'));
        }
        self::assertSame([5, 4, 2], $caps, 'setting, then preset over setting, then call over preset');
    }

    /** A Task call's `timeout` stops the run at its next step, failed as timed out and resumable. */
    public function testATaskCallsTimeoutStopsTheRunResumably(): void
    {
        $tools = [self::probe()];
        $manager = new \SugarCraft\Code\Agents\AgentManager(new ScriptedProvider([]), new \SugarCraft\Code\Skills\SkillRegistry(), toolRegistry: $tools, toolUniverse: $tools);
        $manager->register(RosterAgent::named('coder', ['probe']));
        $script = [];
        for ($step = 1; $step <= 5; $step++) {
            $script[] = new CompleteResponse(content: '', toolCalls: [new ToolCall('call_' . $step, 'probe', ['step' => $step])]);
        }
        $script[] = new CompleteResponse(content: 'never reached');
        $provider = new ScriptedProvider($script);
        // Each read of the clock moves it ten seconds: the bound is crossed
        // within a step or two, with no real waiting.
        $now = 0.0;
        $task = (new TaskTool($manager, suspended: new \SugarCraft\Code\Agents\SuspendedDelegations($this->dir . '/suspended')))
            ->withEngine(EngineBackend::new($provider, 'm')->withTools($tools))
            ->withActivityClock(static function () use (&$now): float {
                return $now += 10.0;
            });

        $result = $task->execute(['description' => 'Slow', 'prompt' => 'go', 'agent' => 'coder', 'timeout' => 30]);

        self::assertTrue($result->isError(), $result->content());
        self::assertStringContainsString('sub-agent "coder" timed out', $result->content());
        self::assertStringContainsString('30 s timeout', $result->content());
        self::assertMatchesRegularExpression('/resume/i', $result->content(), 'a timed-out run keeps its resume id');
        self::assertLessThan(6, \count($provider->requests), 'the run stopped before its script ran out');
    }

    public function testATaskCallRefusesANonPositiveBound(): void
    {
        $manager = new \SugarCraft\Code\Agents\AgentManager(new ScriptedProvider([]), new \SugarCraft\Code\Skills\SkillRegistry());
        $manager->register(RosterAgent::named('coder'));
        $task = (new TaskTool($manager))->withEngine(EngineBackend::new(new ScriptedProvider([]), 'm'));

        foreach (['max_turns' => 0, 'timeout' => -1] as $key => $value) {
            $result = $task->execute(['description' => 'Bad', 'prompt' => 'go', 'agent' => 'coder', $key => $value]);
            self::assertTrue($result->isError(), $key);
            self::assertStringContainsString('"' . $key . '" must be a whole number of at least 1', $result->content());
        }
    }

    public function testThePoolConfigTakesTheTimeoutSetting(): void
    {
        $config = new AgentPoolConfig();

        self::assertSame(90, $config->withSettings([AgentLimits::TIMEOUT_SETTINGS_KEY => 90])->defaultTimeoutSeconds);
        self::assertNull($config->withDefaultTimeoutSeconds(30)->withSettings([AgentLimits::TIMEOUT_SETTINGS_KEY => 0])->defaultTimeoutSeconds, '0 lifts a bound');
        self::assertNull($config->withSettings([])->defaultTimeoutSeconds);
    }

    /** A workflow-stage run with no `maxTurns` stops at the saved cap, not at 200. */
    public function testAStageRunWithNoPresetCapStopsAtTheSavedOne(): void
    {
        Bootstrap::writeUserConfig([AgentLimits::MAX_TURNS_SETTINGS_KEY => 2]);
        self::assertSame(2, AgentLimits::maxTurns());

        $script = [];
        for ($step = 1; $step <= 6; $step++) {
            $script[] = new CompleteResponse(content: '', toolCalls: [new ToolCall('call_' . $step, 'probe', ['step' => $step])]);
        }
        $executor = new EngineExecutor(EngineBackend::new(new ScriptedProvider($script), 'm')->withTools([self::probe()]));

        $agent = new SubAgent(id: 'stage-cap', agent: RosterAgent::named('coder'), task: 'loop');
        $result = $executor->execute($agent, new CompleteRequest(model: 'm', messages: [['role' => 'user', 'content' => 'loop']]));

        self::assertSame(AgentStatus::Failed, $result->status);
        self::assertStringContainsString('(step cap 2)', (string) $result->error?->getMessage());

        // A preset's own `maxTurns` still wins over the setting.
        $declared = new SubAgent(id: 'stage-declared', agent: RosterAgent::named('coder', maxTurns: 3), task: 'loop');
        $again = (new EngineExecutor(EngineBackend::new(new ScriptedProvider($script), 'm')->withTools([self::probe()])))
            ->execute($declared, new CompleteRequest(model: 'm', messages: [['role' => 'user', 'content' => 'loop']]));
        self::assertStringContainsString('(step cap 3)', (string) $again->error?->getMessage());
    }

    /** W9 integration: a `Task` delegation with no `maxTurns` stops at the saved cap too. */
    public function testATaskRunWithNoPresetCapStopsAtTheSavedOne(): void
    {
        Bootstrap::writeUserConfig([AgentLimits::MAX_TURNS_SETTINGS_KEY => 2]);

        $script = [];
        for ($step = 1; $step <= 6; $step++) {
            $script[] = new CompleteResponse(content: '', toolCalls: [new ToolCall('call_' . $step, 'probe', ['step' => $step])]);
        }
        $tools = [self::probe()];
        $manager = new \SugarCraft\Code\Agents\AgentManager(new ScriptedProvider([]), new \SugarCraft\Code\Skills\SkillRegistry(), toolRegistry: $tools, toolUniverse: $tools);
        $manager->register(RosterAgent::named('coder', ['probe']));
        $provider = new ScriptedProvider($script);
        $task = (new TaskTool($manager, suspended: new \SugarCraft\Code\Agents\SuspendedDelegations($this->dir . '/suspended')))
            ->withEngine(EngineBackend::new($provider, 'm')->withTools($tools));

        $result = $task->execute(['description' => 'Loop', 'prompt' => 'loop until stopped', 'agent' => 'coder']);

        // The blank-return policy re-asks a silent run once per consecutive blank
        // until the ten-attempt budget is spent ({@see BlankReturnResume}), so the
        // tally is each attempt's two tool steps plus its closing summary ask,
        // times the whole budget — and the run ends in the honest stall refusal.
        self::assertCount(3 * BlankReturnResume::MAX_CONSECUTIVE_BLANKS, $provider->requests, 'two tool steps and a summary ask per silent attempt, times the ten-attempt blank budget — not 200 steps');
        self::assertStringContainsString('budget of 2 tool steps', (string) $provider->requests[2]->messages[\count($provider->requests[2]->messages) - 1]->content());
        self::assertStringContainsString('blank-return stall', $result->content());
    }

    public function testThePoolConfigTakesTheFanOutSetting(): void
    {
        $config = new AgentPoolConfig(workerProvider: ['type' => 'echo']);

        $set = $config->withSettings([AgentPoolConfig::MAX_CONCURRENT_SETTINGS_KEY => 3]);
        self::assertSame(3, $set->maxConcurrent);
        self::assertSame(['type' => 'echo'], $set->workerProvider, 'every other field is kept');

        // The old 1..16 range capped what an operator could even ask for; the
        // floor moved to 0 (no cap) and the ceiling is gone.
        $wide = $config->withSettings([AgentPoolConfig::MAX_CONCURRENT_SETTINGS_KEY => 64]);
        self::assertSame(64, $wide->maxConcurrent);

        foreach (['3', null, 'many', -4] as $refused) {
            self::assertSame($config, $config->withSettings([AgentPoolConfig::MAX_CONCURRENT_SETTINGS_KEY => $refused]), var_export($refused, true));
        }

        // 0 is how an operator spells "no cap" without deleting the line.
        self::assertNull($config->withSettings([AgentPoolConfig::MAX_CONCURRENT_SETTINGS_KEY => 0])->maxConcurrent);
    }

    /** The launch's pool — and so the engine's per-batch Task cap — reads it. */
    public function testTheLaunchPoolConfigReadsTheMergedConfig(): void
    {
        $launch = new \ReflectionMethod(Bootstrap::class, 'agentPoolConfig');

        self::assertNull($launch->invoke(null)->maxConcurrent, 'an unset key leaves the launch uncapped');

        Bootstrap::writeUserConfig([AgentPoolConfig::MAX_CONCURRENT_SETTINGS_KEY => 2]);
        self::assertSame(2, $launch->invoke(null)->maxConcurrent);
    }

    public function testTheSessionTaskTakesTheDelegationCaps(): void
    {
        $task = new TaskTool();

        self::assertSame($task, ToolLimits::fromConfig([])->applyTo($task), 'nothing set: the Task is kept as built');

        $bound = ToolLimits::fromConfig([ToolLimits::SUBAGENT_MAX_DEPTH_KEY => 1, ToolLimits::SUBAGENT_MAX_ACTIVE_KEY => 4])->applyTo($task);
        self::assertSame(1, $this->field($bound, 'maxDelegationDepth'));
        self::assertSame(4, $this->field($bound, 'maxConcurrentAgents'));

        $depthOnly = ToolLimits::fromConfig([ToolLimits::SUBAGENT_MAX_DEPTH_KEY => 2])->applyTo($task);
        self::assertSame(2, $this->field($depthOnly, 'maxDelegationDepth'));
        self::assertSame(TaskTool::MAX_CONCURRENT_AGENTS, $this->field($depthOnly, 'maxConcurrentAgents'));

        foreach ([0, 6, 2.5] as $refused) {
            self::assertSame($task, ToolLimits::fromConfig([ToolLimits::SUBAGENT_MAX_DEPTH_KEY => $refused])->applyTo($task), var_export($refused, true));
        }
    }

    /**
     * `task.backgroundDefault` reaches the session's Task through the same
     * rebind, alone or beside the caps; it is a user-tier Tuning key, since
     * where a run executes changes when its result arrives, not its bill.
     */
    public function testTheSessionTaskTakesTheBackgroundDefault(): void
    {
        $task = new TaskTool();
        self::assertFalse($this->field($task, 'backgroundDefault'), 'Task ships foreground-by-default');

        $on = ToolLimits::fromConfig([ToolLimits::TASK_BACKGROUND_DEFAULT_KEY => true])->applyTo($task);
        self::assertTrue($this->field($on, 'backgroundDefault'));
        self::assertSame(TaskTool::MAX_DELEGATION_DEPTH, $this->field($on, 'maxDelegationDepth'), 'the caps stay as built');

        $both = ToolLimits::fromConfig([ToolLimits::TASK_BACKGROUND_DEFAULT_KEY => true, ToolLimits::SUBAGENT_MAX_DEPTH_KEY => 2])->applyTo($task);
        self::assertTrue($this->field($both, 'backgroundDefault'));
        self::assertSame(2, $this->field($both, 'maxDelegationDepth'));

        self::assertSame($task, ToolLimits::fromConfig([ToolLimits::TASK_BACKGROUND_DEFAULT_KEY => 'yes'])->applyTo($task), 'a non-bool is not honoured');

        $definition = SettingsSchema::byKey(ToolLimits::TASK_BACKGROUND_DEFAULT_KEY);
        self::assertNotNull($definition);
        self::assertFalse($definition->default);
        self::assertSame(RiskClass::Tuning, $definition->riskClass);
        self::assertFalse($definition->projectSettable);
    }

    /** A nested Task carries the caps of the run that delegated it; the rebind leaves it alone. */
    public function testANestedTaskKeepsTheCapsItWasHanded(): void
    {
        $nested = (new TaskTool())->nestedFor(1, 'parent-run', static function (): void {
        }, 'scope');

        self::assertSame($nested, ToolLimits::fromConfig([ToolLimits::SUBAGENT_MAX_DEPTH_KEY => 1])->applyTo($nested));
    }

    private static function probe(): Tool
    {
        return new class () implements Tool {
            public function name(): string
            {
                return 'probe';
            }

            public function description(): string
            {
                return 'answers probed';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                return new ToolResult(toolCallId: (string) ($args['id'] ?? ''), content: 'probed');
            }
        };
    }

    private function field(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            @unlink($path);

            return;
        }
        foreach ((array) scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
