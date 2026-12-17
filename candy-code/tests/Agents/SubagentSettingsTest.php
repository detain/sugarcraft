<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
 * `subagentMaxTurns` is the step cap for a run whose preset declares none.
 * `subagentMaxConcurrent` is the per-batch `Task` cap and the pool width, fed
 * by `Bootstrap::agentPoolConfig()`. `subagentMaxDepth` and
 * `subagentMaxActive` are the session `Task`'s delegation caps, handed over
 * per turn through `ToolLimits::applyTo()` → `TaskTool::withDelegationLimits()`.
 * All four are Spend, so no project file can raise them, and each default IS
 * the constant it replaced.
 */
final class SubagentSettingsTest extends TestCase
{
    use HomeSandboxTrait;

    private const KEYS = [
        EngineExecutor::MAX_TURNS_SETTINGS_KEY,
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
        self::assertSame(EngineExecutor::DEFAULT_MAX_TURNS, TaskTool::DEFAULT_MAX_TURNS, 'one default for both delegation paths');
        self::assertSame(200, EngineExecutor::DEFAULT_MAX_TURNS);
        self::assertNull((new AgentPoolConfig())->maxConcurrent, 'the pool ships uncapped');
        self::assertNull(TaskTool::MAX_CONCURRENT_AGENTS, 'the session ships uncapped');

        self::assertSame(EngineExecutor::DEFAULT_MAX_TURNS, SettingsSchema::byKey(EngineExecutor::MAX_TURNS_SETTINGS_KEY)?->default);
        self::assertSame(TaskTool::MAX_DELEGATION_DEPTH, SettingsSchema::byKey(ToolLimits::SUBAGENT_MAX_DEPTH_KEY)?->default);

        // The two width keys deliberately have NO default: unset caps nothing,
        // and the table says so rather than printing a number nobody chose.
        foreach ([AgentPoolConfig::MAX_CONCURRENT_SETTINGS_KEY, ToolLimits::SUBAGENT_MAX_ACTIVE_KEY] as $key) {
            $definition = SettingsSchema::byKey($key);
            self::assertNull($definition?->default, $key);
            self::assertSame('no cap', $definition?->defaultText, $key);
            self::assertSame(0, $definition?->min, $key . ' accepts 0 as the no-cap spelling');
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

    #[DataProvider('maxTurns')]
    public function testTheDefaultStepCapHonoursOnlyAValidSetting(mixed $value, int $expected): void
    {
        self::assertSame($expected, EngineExecutor::defaultMaxTurns([EngineExecutor::MAX_TURNS_SETTINGS_KEY => $value]));
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    public static function maxTurns(): array
    {
        return [
            'set' => [40, 40],
            'one' => [1, 1],
            'integral float' => [12.0, 12],
            'zero' => [0, EngineExecutor::DEFAULT_MAX_TURNS],
            'negative' => [-5, EngineExecutor::DEFAULT_MAX_TURNS],
            'numeric string' => ['40', EngineExecutor::DEFAULT_MAX_TURNS],
            'unset' => [null, EngineExecutor::DEFAULT_MAX_TURNS],
        ];
    }

    /** A workflow-stage run with no `maxTurns` stops at the saved cap, not at 200. */
    public function testAStageRunWithNoPresetCapStopsAtTheSavedOne(): void
    {
        Bootstrap::writeUserConfig([EngineExecutor::MAX_TURNS_SETTINGS_KEY => 2]);
        self::assertSame(2, EngineExecutor::defaultMaxTurns());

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
        Bootstrap::writeUserConfig([EngineExecutor::MAX_TURNS_SETTINGS_KEY => 2]);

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
