<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\AgentPreset;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Skills\SkillSource;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * Roadmap 4.1-2: a preset's `permissionMode:` NARROWS a delegation, never
 * widens it. The sub-agent runs under the stricter of its preset's mode and
 * the session's: a `plan` preset is denied a write a `default` session would
 * only have asked about, and a `bypass-permissions` preset under a `default`
 * session still asks — with nobody to answer here, the write is refused.
 *
 * AMENDMENT (owner ruling 2026-10-06): a `bypass-permissions` SESSION is the
 * one direction a child may widen — the human gave that session the run of
 * the machine, and every agent it spawns carries the same consent. Preset
 * tool grants still scope what a child can even call.
 */
final class TaskToolPresetPermissionModeTest extends TestCase
{
    private string $storeDir;

    protected function setUp(): void
    {
        $this->storeDir = sys_get_temp_dir() . '/sc_task_mode_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storeDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storeDir);
    }

    public function testAPlanPresetIsDeniedAWriteTheDefaultSessionWouldAskAbout(): void
    {
        [$write, $provider] = $this->delegateWrite(PermissionMode::Plan, PermissionMode::Default, approve: true);

        $this->assertSame([], $write->calls, 'the plan preset\'s gate denied the write before anyone was asked');
        $this->assertStringContainsString(
            "Permission mode 'plan' of agent \"reviewer\" does not allow Write",
            self::lastToolResult($provider),
        );
    }

    public function testABypassPresetUnderADefaultSessionIsNeverWidened(): void
    {
        [$write, $provider] = $this->delegateWrite(PermissionMode::BypassPermissions, PermissionMode::Default, approve: false);

        $this->assertSame([], $write->calls, 'the session still asks, and an unanswered ask refuses');
        $this->assertStringNotContainsString('of agent "reviewer"', self::lastToolResult($provider), 'a wider preset adds no gate of its own');
    }

    public function testABypassSessionInheritsBypassThroughAnyPreset(): void
    {
        // Owner ruling 2026-10-06 (FIX 2): the narrow-only doctrine keeps every
        // OTHER session mode; a bypass session is the one amendment — its
        // children run bypass whatever the preset asked for, and the write the
        // old rule used to strand in an unanswered Ask simply runs.
        [$write] = $this->delegateWrite(PermissionMode::Default, PermissionMode::BypassPermissions, approve: false);

        $this->assertCount(1, $write->calls, 'the bypass session\'s child inherits bypass and does not ask');

        [$preset] = $this->delegateWrite(PermissionMode::Plan, PermissionMode::BypassPermissions, approve: false);

        $this->assertCount(1, $preset->calls, 'even a plan preset bows to the inherited bypass');
    }

    /**
     * An edit an `accept-edits` session makes unasked its agent makes unasked,
     * unless its preset says in so many words that it asks.
     *
     * @return iterable<string, array{Agent, PermissionMode, bool}>
     */
    public static function editsInAcceptEdits(): iterable
    {
        $native = static fn (?PermissionMode $mode): Agent => Agent::fromPreset(self::preset(SkillSource::Native, $mode), 'test', 'm');
        $foreign = static fn (?PermissionMode $mode): Agent => Agent::fromPreset(self::preset(SkillSource::Claude, $mode), 'test', 'm');

        yield 'no mode of its own' => [$native(null), PermissionMode::AcceptEdits, true];
        yield 'no mode of its own, in default' => [$native(null), PermissionMode::Default, false];
        yield 'default, by name' => [$native(PermissionMode::Default), PermissionMode::AcceptEdits, false];
        yield 'accept-edits in default' => [$native(PermissionMode::AcceptEdits), PermissionMode::Default, false];
        yield 'an imported preset without a mode' => [$foreign(null), PermissionMode::AcceptEdits, true];
        yield 'an imported preset that asks to plan' => [$foreign(PermissionMode::Plan), PermissionMode::AcceptEdits, false];
        yield 'an imported preset that wants more' => [$foreign(PermissionMode::BypassPermissions), PermissionMode::Default, false];
    }

    #[DataProvider('editsInAcceptEdits')]
    public function testAnAgentThatNamesNoModeRunsInItsSessions(Agent $agent, PermissionMode $session, bool $unasked): void
    {
        $write = self::probe('Write');
        $provider = self::writing();
        $asked = [];
        $engine = EngineBackend::new($provider, 'm')
            ->withTools([$write])
            ->withPermissionGate(new PermissionGate($session))
            ->withPermissionApprover(static function (ToolCall $call, HookResult $ask) use (&$asked): bool {
                $asked[] = (string) $ask->message;

                return false;
            });

        $this->task($agent, $engine);

        $this->assertCount($unasked ? 1 : 0, $write->calls);
        $this->assertCount($unasked ? 0 : 1, $asked);
        if ($session === PermissionMode::AcceptEdits && !$unasked) {
            $this->assertStringContainsString("agent \"reviewer\"", $asked[0], 'the question says that the agent\'s own mode asks');
            $this->assertStringContainsString('permission mode: default', $asked[0]);
        }
    }

    /** What the same agent is when its record has been to a daemon and back. */
    public function testWhetherAModeWasNamedSurvivesTheRecordOfTheAgent(): void
    {
        foreach ([[null, null], [PermissionMode::Default, PermissionMode::Default], [PermissionMode::Plan, PermissionMode::Plan]] as [$named, $declared]) {
            $agent = Agent::fromPreset(self::preset(SkillSource::Native, $named), 'test', 'm');
            $this->assertSame($declared, $agent->declaredMode());
            $this->assertSame($declared, Agent::fromArray((array) json_decode((string) json_encode($agent->toArray()), true))->declaredMode());
        }
    }

    /** A rule that asks is no matter of the mode, so the question names it. */
    public function testTheQuestionOfARuleNamesTheRule(): void
    {
        $asked = [];
        $engine = EngineBackend::new(self::writing(), 'm')
            ->withTools([self::probe('Write')])
            ->withPermissionGate(new PermissionGate(PermissionMode::AcceptEdits, [new PermissionRule('Write(out.txt)', PermissionAction::Ask)]))
            ->withPermissionApprover(static function (ToolCall $call, HookResult $ask) use (&$asked): bool {
                $asked[] = (string) $ask->message;

                return false;
            });

        $this->task(Agent::fromPreset(self::preset(SkillSource::Native, null), 'test', 'm'), $engine);

        $this->assertCount(1, $asked);
        $this->assertStringContainsString('the rule Write(out.txt) asks', $asked[0]);
    }

    private static function preset(SkillSource $source, ?PermissionMode $mode): AgentPreset
    {
        return new AgentPreset(
            name: 'reviewer',
            description: 'reviews',
            tools: ['Write'],
            initialPrompt: 'You are reviewer.',
            permissionMode: $mode ?? PermissionMode::Default,
            source: $source,
            declaresDefaultMode: $mode === PermissionMode::Default,
        );
    }

    private static function writing(): ScriptedProvider
    {
        return new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'Write', ['file_path' => 'out.txt', 'content' => 'x'])]),
            new CompleteResponse(content: 'done'),
        ]);
    }

    public function testWhatBothGatesAllowStillRuns(): void
    {
        [$write] = $this->delegateWrite(PermissionMode::Default, PermissionMode::Default, approve: true);

        $this->assertCount(1, $write->calls, 'the one question was answered yes');
    }

    public function testAReadRunsUnderAPlanPreset(): void
    {
        $read = self::probe('Read');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'Read', ['file_path' => 'notes.txt'])]),
            new CompleteResponse(content: 'read it'),
        ]);
        $engine = EngineBackend::new($provider, 'm')
            ->withTools([$read])
            ->withPermissionGate(new PermissionGate(PermissionMode::Default));

        $this->task(self::agent(PermissionMode::Plan, ['Read']), $engine);

        $this->assertCount(1, $read->calls);
    }

    public function testStrictnessOrdersEveryModeExactlyOnce(): void
    {
        $order = PermissionMode::cases();
        usort($order, static fn (PermissionMode $a, PermissionMode $b): int => $a->strictness() <=> $b->strictness());

        $this->assertSame(
            [PermissionMode::BypassPermissions, PermissionMode::Auto, PermissionMode::AcceptEdits, PermissionMode::Default, PermissionMode::Plan, PermissionMode::DontAsk],
            $order,
        );
        $this->assertCount(\count(PermissionMode::cases()), array_unique(array_map(static fn (PermissionMode $m): int => $m->strictness(), $order)), 'no two modes tie');
        $this->assertSame(PermissionMode::Plan, PermissionMode::Default->stricterOf(PermissionMode::Plan));
        $this->assertSame(PermissionMode::Plan, PermissionMode::Plan->stricterOf(PermissionMode::Plan));
        $this->assertTrue(PermissionMode::DontAsk->isStricterThan(PermissionMode::Plan));
        $this->assertFalse(PermissionMode::Auto->isStricterThan(PermissionMode::AcceptEdits));
    }

    /**
     * @return array{0: Tool&object{calls: list<array<string, mixed>>}, 1: ScriptedProvider}
     */
    private function delegateWrite(PermissionMode $preset, PermissionMode $session, bool $approve): array
    {
        $write = self::probe('Write');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('call_1', 'Write', ['file_path' => 'out.txt', 'content' => 'x'])]),
            new CompleteResponse(content: 'done'),
        ]);
        $engine = EngineBackend::new($provider, 'm')
            ->withTools([$write])
            ->withPermissionGate(new PermissionGate($session));
        if ($approve) {
            $engine = $engine->withPermissionApprover(static fn (): bool => true);
        }

        $this->task(self::agent($preset, ['Write']), $engine);

        return [$write, $provider];
    }

    private function task(Agent $agent, EngineBackend $engine): ToolResult
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry());
        $manager->register($agent);

        return (new TaskTool($manager, suspended: new SuspendedDelegations($this->storeDir)))
            ->withEngine($engine)
            ->execute(['description' => 'Review', 'prompt' => 'Review the change', 'agent' => 'reviewer']);
    }

    /**
     * @param list<string> $tools
     */
    private static function agent(PermissionMode $mode, array $tools): Agent
    {
        return new Agent(
            name: 'reviewer',
            description: 'reviews',
            prompt: 'You are reviewer.',
            model: 'm',
            provider: 'test',
            tools: $tools,
            skillNames: [],
            hooks: [],
            isActive: false,
            permissionMode: $mode,
            inheritsModel: true,
        );
    }

    private static function lastToolResult(ScriptedProvider $provider): string
    {
        $last = end($provider->requests);
        self::assertInstanceOf(CompleteRequest::class, $last);
        $tool = array_values(array_filter(
            $last->messages,
            static fn (TypedMessage $message): bool => $message->role() === 'tool',
        ));

        return $tool === [] ? '' : $tool[count($tool) - 1]->content();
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
                return 'probe';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                $this->calls[] = $args;

                return new ToolResult((string) ($args['id'] ?? ''), 'ok');
            }
        };
    }
}
