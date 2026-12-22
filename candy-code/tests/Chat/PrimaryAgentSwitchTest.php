<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Backend;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Role;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * C-AGT-4.b: the session's PRIMARY AGENT switch, wired end to end.
 *
 * `/agent use <preset>` and `Alt+A` both land on Chat's own apply path, and
 * this file pins that path from each door that actually opens in production:
 * the typed command (through the public `runCommand`), the chord (through
 * `update(KeyMsg)`), the mid-turn refusal (the mode-switch shape, restated
 * here because a primary-agent swap rebuilds the launch backend while a turn
 * is reading it), the hand-over on a session switch (the record belongs to
 * the session that picked it), the cycle's presenting rule (a preset that
 * declares `mode: subagent` is never offered, because presenting is a claim
 * the preset frontmatter — not the loaded Agent — owns), the echo-backend
 * refusal, and the status badge the switch paints.
 *
 * The narrowing itself is C-AGT-4.a's contract and lives in
 * {@see \SugarCraft\Code\Tests\Agents\PrimaryAgentTest}; here the pins are
 * that the switch APPLIES and UNDOES it through the roster's real objects
 * and says so in the operator's language.
 */
final class PrimaryAgentSwitchTest extends TestCase
{
    use HomeSandboxTrait;

    private string $sandbox = '';

    protected function setUp(): void
    {
        $this->sandbox = sys_get_temp_dir() . '/crush-primary-agent-' . bin2hex(random_bytes(6));
        $this->useHomeSandbox($this->sandbox . '/home');
        mkdir($this->sandbox . '/project', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        if ($this->sandbox !== '' && is_dir($this->sandbox)) {
            exec('rm -rf ' . escapeshellarg($this->sandbox) . ' 2>&1');
        }
    }

    // ---------------------------------------------- another provider or model

    /**
     * The new engine is built from the launch's collaborators and knows
     * nothing of the agent: its limits, and a mode chosen since the launch,
     * have to be put on it.
     */
    public function testAProviderSwitchKeepsThePrimaryAgentsLimits(): void
    {
        $launchGate = new PermissionGate(PermissionMode::BypassPermissions);
        $registry = [$this->probeTool('Bash'), $this->probeTool('drop')];
        $chat = $this->chat(registry: $registry, agents: [
            $this->agent('scoped', tools: ['Bash(git log*)'], permissionMode: PermissionMode::AcceptEdits, inheritsModel: true),
        ], factory: static fn (string $name): Backend => EngineBackend::new(new ScriptedProvider([]), 'other-model')
            ->withTools($registry)->withPermissionGate($launchGate), gate: $launchGate);

        [$used] = $chat->runCommand('/agent use scoped');
        foreach (['/model anthropic', '/model anthropic chosen'] as $command) {
            [$switched] = $used->runCommand($command);

            self::assertSame('scoped', $switched->primaryAgentName());
            $backend = $switched->backend();
            self::assertInstanceOf(EngineBackend::class, $backend);
            self::assertSame($command === '/model anthropic' ? 'other-model' : 'chosen', $backend->model());
            self::assertSame(['Bash'], array_map(static fn (Tool $t): string => $t->name(), $backend->tools()));
            self::assertNotNull($backend->agentInstructions());
            self::assertSame(PermissionMode::AcceptEdits, $backend->permissionGate()?->mode());
            self::assertNotNull((new \ReflectionProperty(EngineBackend::class, 'primaryGrant'))->getValue($backend), 'scoped rules hold on every call');

            [$back] = $switched->runCommand('/agent use default');
            $plain = $back->backend();
            self::assertInstanceOf(EngineBackend::class, $plain);
            self::assertSame(['Bash', 'drop'], array_map(static fn (Tool $t): string => $t->name(), $plain->tools()));
            self::assertSame($command === '/model anthropic' ? 'other-model' : 'chosen', $plain->model(), 'default means the new provider, not the launch');
            self::assertSame(PermissionMode::BypassPermissions, $plain->permissionGate()?->mode());
        }
    }

    public function testASwitchToABackendThatCannotHoldTheAgentIsRefused(): void
    {
        $chat = $this->chat(registry: [$this->probeTool('keep')], agents: [$this->agent('worker', tools: ['keep'])], factory: static fn (string $name): Backend => new EchoBackend());
        [$used] = $chat->runCommand('/agent use worker');

        [$refused] = $used->runCommand('/model anthropic');

        self::assertSame('worker', $refused->primaryAgentName());
        self::assertSame($used->backend(), $refused->backend(), 'the session stays where its limits hold');
        $row = $refused->history[\count($refused->history) - 1];
        self::assertTrue($row->error);
        self::assertStringContainsString(Lang::t('host.agents.use_not_held', ['name' => 'worker']), $row->content);

        [$plain] = $chat->runCommand('/model anthropic');
        self::assertInstanceOf(EchoBackend::class, $plain->backend(), 'without an agent there is nothing to hold');
    }

    /** The factory hands out the gate of the launch, and the user may have left its mode. */
    public function testAModeChosenThisSessionSurvivesTheProviderSwitchAndTheAgent(): void
    {
        $launchGate = new PermissionGate(PermissionMode::Default);
        $chat = $this->chat(agents: [$this->agent('worker', permissionMode: PermissionMode::AcceptEdits)], factory: static fn (string $name): Backend => EngineBackend::new(new ScriptedProvider([]), 'm')
            ->withPermissionGate($launchGate), gate: $launchGate);
        $mode = static fn (Chat $c): ?PermissionMode => $c->backend() instanceof EngineBackend ? $c->backend()->permissionGate()?->mode() : null;

        [$planned] = $chat->runCommand('/permissions mode plan');
        self::assertSame(PermissionMode::Plan, $mode($planned));
        [$switched] = $planned->runCommand('/model anthropic');
        self::assertSame(PermissionMode::Plan, $mode($switched));

        [$used] = $chat->runCommand('/agent use worker');
        [$planned] = $used->runCommand('/permissions mode plan');
        [$back] = $planned->runCommand('/agent use default');
        self::assertSame(PermissionMode::Plan, $mode($back), 'leaving the agent does not undo the mode chosen under it');
    }

    /** An agent that plans does not start editing because the session's mode was loosened. */
    public function testALooserModeDoesNotLiftTheAgentsOwn(): void
    {
        $chat = $this->chat(agents: [$this->agent('planner', permissionMode: PermissionMode::Plan)], gate: new PermissionGate(PermissionMode::Default));

        [$used] = $chat->runCommand('/agent use planner');
        [$loosened] = $used->runCommand('/permissions mode accept-edits');
        self::assertInstanceOf(EngineBackend::class, $loosened->backend());
        self::assertSame(PermissionMode::Plan, $loosened->backend()->permissionGate()?->mode());

        [$back] = $loosened->runCommand('/agent use default');
        self::assertInstanceOf(EngineBackend::class, $back->backend());
        self::assertSame(PermissionMode::AcceptEdits, $back->backend()->permissionGate()?->mode());
    }

    // ------------------------------------------------------ the typed command

    public function testTheUseVerbNarrowsTheBackendAndNamesThePrimaryAgent(): void
    {
        $chat = $this->chat(registry: [$this->probeTool('keep'), $this->probeTool('drop')], agents: [
            $this->agent('worker', tools: ['keep']),
        ]);

        [$next] = $chat->runCommand('/agent use worker');

        self::assertSame('worker', $next->primaryAgentName());
        $backend = $next->backend();
        self::assertInstanceOf(EngineBackend::class, $backend);
        self::assertSame(['keep'], \array_map(static fn (Tool $t): string => $t->name(), $backend->tools()),
            'the preset narrows the roster down to what it declares');
    }

    public function testUseDefaultRevertsTheRecordedSliceByValue(): void
    {
        $chat = $this->chat(registry: [$this->probeTool('keep'), $this->probeTool('drop')], agents: [
            $this->agent('worker', tools: ['keep']),
        ]);

        [$narrowed] = $chat->runCommand('/agent use worker');
        [$back] = $narrowed->runCommand('/agent use default');

        self::assertNull($back->primaryAgentName(), 'default is a REAL choice, not a no-op spelling');
        $backend = $back->backend();
        self::assertInstanceOf(EngineBackend::class, $backend);
        self::assertSame(['keep', 'drop'], \array_map(static fn (Tool $t): string => $t->name(), $backend->tools()),
            'revert restores the launch roster, in launch order');
    }

    public function testUseOfAnUnknownRosterNameRefusesWithoutTouchingAnything(): void
    {
        $chat = $this->chat(agents: [$this->agent('worker')]);

        [$next] = $chat->runCommand('/agent use ghost');

        self::assertNull($next->primaryAgentName());
        self::assertTrue($chat->backend() instanceof EngineBackend);
        $last = $next->history[\count($next->history) - 1];
        self::assertSame(Role::System, $last->role, 'a refusal lands as a notice row, not as a reply');
        self::assertStringContainsString('ghost', $last->content, 'the refusal names what was refused');
    }

    public function testASecondUseReplacesThePreviousPickWholesale(): void
    {
        $chat = $this->chat(registry: [$this->probeTool('keep'), $this->probeTool('drop')], agents: [
            $this->agent('worker', tools: ['keep']),
            $this->agent('sweeper', tools: ['drop']),
        ]);

        [$first] = $chat->runCommand('/agent use worker');
        [$second] = $first->runCommand('/agent use sweeper');

        self::assertSame('sweeper', $second->primaryAgentName());
        $backend = $second->backend();
        self::assertInstanceOf(EngineBackend::class, $backend);
        self::assertSame(['drop'], \array_map(static fn (Tool $t): string => $t->name(), $backend->tools()),
            'the second apply narrows the LAUNCH roster, not the first preset\'s slice');
    }

    public function testTheEchoSessionSaysTheSwitchIsUnavailable(): void
    {
        $chat = $this->chat(backend: new EchoBackend(), agents: [$this->agent('worker')]);

        [$next] = $chat->runCommand('/agent use worker');

        self::assertNull($next->primaryAgentName());
        self::assertSame(
            Lang::t('host.agents.use_unavailable'),
            $next->history[\count($next->history) - 1]->content,
        );
    }

    // --------------------------------------------------------- mid-turn door

    public function testTheChordRefusesMidTurnWithoutTakingARecord(): void
    {
        $chat = $this->chat(inFlight: true, agents: [$this->agent('alpha')]);

        [$next] = $chat->update(new KeyMsg(KeyType::Char, 'a', alt: true));

        self::assertNull($next->primaryAgentName(), 'no record is taken while a turn is reading the launch backend');
        $this->assertNotice($next, Lang::t('host.agents.use_turn_running'),
            'the door says the between-turns law out loud');
        self::assertTrue($next->inFlight, 'the chord never cancels or waits — it refuses');
    }

    // ------------------------------------------------------------- Alt+A

    public function testTheChordWalksTheRosterAndReturnsToTheDefault(): void
    {
        $chat = $this->chat(agents: [$this->agent('bravo'), $this->agent('alpha')]);
        $press = new KeyMsg(KeyType::Char, 'a', alt: true);

        [$one] = $chat->update($press);
        self::assertSame('alpha', $one->primaryAgentName(), 'the offer walks by name, not by registration order');
        $this->assertNotice($one, Lang::t('host.agents.use_switched', ['name' => 'alpha']));

        [$two] = $one->update($press);
        self::assertSame('bravo', $two->primaryAgentName());

        [$back] = $two->update($press);
        self::assertNull($back->primaryAgentName(), 'the cycle returns to the plain default');
        $this->assertNotice($back, Lang::t('host.agents.use_default'));
    }

    public function testTheChordSkipsPresetsThatDeclareModeSubagent(): void
    {
        $ghost = $this->agent('ghost', sourcePath: $this->presetFile('ghost', 'subagent'));
        $seen = $this->agent('seen', sourcePath: $this->presetFile('seen', 'primary'));
        $chat = $this->chat(agents: [$ghost, $seen, $this->agent('builtinless')]);

        $press = new KeyMsg(KeyType::Char, 'a', alt: true);
        [$one] = $chat->update($press);
        [$two] = $one->update($press);
        [$three] = $two->update($press);

        self::assertSame('builtinless', $one->primaryAgentName(), 'a definition without a preset file still presents');
        self::assertSame('seen', $two->primaryAgentName());
        self::assertNull($three->primaryAgentName(), 'three presses walk default→builtinless→seen→default — ghost was never offered');
    }

    public function testAPresetNamingAToolThatDoesNotExistIsRefusedAndTheAgentStays(): void
    {
        $chat = $this->chat(registry: [$this->probeTool('keep'), $this->probeTool('drop')], agents: [
            $this->agent('worker', tools: ['keep']),
            $this->agent('typo', tools: ['keep', 'Reed', 'Raed']),
        ]);
        [$worker] = $chat->runCommand('/agent use worker');

        foreach ([$worker->runCommand('/agent use typo')[0], $worker->withLaunchPrimaryAgent('typo')] as $next) {
            self::assertSame('worker', $next->primaryAgentName());
            $backend = $next->backend();
            self::assertInstanceOf(EngineBackend::class, $backend);
            self::assertSame(['keep'], \array_map(static fn (Tool $t): string => $t->name(), $backend->tools()));
            self::assertCount(1, \array_filter(
                $next->history,
                static fn ($row): bool => \str_contains($row->content, 'typo cannot be the primary agent')
                    && \str_contains($row->content, 'names Reed, Raed, which'),
            ), 'one row names the agent and every wrong entry');
        }
    }

    public function testTheChordStepsOverAPresetThatCannotRun(): void
    {
        $chat = $this->chat(agents: [
            $this->agent('alpha', tools: ['Reed']),
            $this->agent('bravo'),
            $this->agent('charlie', tools: ['Bash(git *']),
        ]);
        $press = new KeyMsg(KeyType::Char, 'a', alt: true);

        [$one] = $chat->update($press);
        self::assertSame('bravo', $one->primaryAgentName());
        $said = \implode("\n", \array_map(static fn ($row): string => $row->content, $one->history));
        self::assertStringContainsString('alpha cannot be the primary agent', $said);

        [$two] = $one->update($press);
        self::assertNull($two->primaryAgentName(), 'the lap ends at the default instead of stalling on a bad preset');
        self::assertInstanceOf(EngineBackend::class, $two->backend());
    }

    public function testARosterOfOnlyBrokenPresetsLeavesTheDefault(): void
    {
        $chat = $this->chat(agents: [$this->agent('alpha', tools: ['Reed'])]);

        [$next] = $chat->update(new KeyMsg(KeyType::Char, 'a', alt: true));

        self::assertNull($next->primaryAgentName());
        self::assertStringContainsString('Reed', $next->history[\count($next->history) - 1]->content);
    }

    public function testTheChordStandsQuietWhenTheRosterIsEmpty(): void
    {
        $chat = $this->chat();

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Char, 'a', alt: true));

        self::assertNull($cmd);
        self::assertNull($next->primaryAgentName());
        self::assertCount(\count($chat->history), $next->history, 'nothing to offer, nothing said');
    }

    // ------------------------------------------------------------ hand-over

    public function testASessionHandOverRevertsTheNarrowedBackend(): void
    {
        $chat = $this->chat(registry: [$this->probeTool('keep'), $this->probeTool('drop')], agents: [
            $this->agent('worker', tools: ['keep']),
        ]);
        [$narrowed] = $chat->runCommand('/agent use worker');

        $mutate = new \ReflectionMethod(Chat::class, 'mutate');
        // The permissionGrants key exists (and is not null) so the hand-over
        // clause short-circuits past the transcript store this fixture has none of.
        $next = $mutate->invoke($narrowed, ['currentSessionId' => 'other-session', 'permissionGrants' => []]);

        self::assertNull($next->primaryAgentName(), 'the pick belongs to the session that picked it');
        $backend = $next->backend();
        self::assertInstanceOf(EngineBackend::class, $backend);
        self::assertSame(['keep', 'drop'], \array_map(static fn (Tool $t): string => $t->name(), $backend->tools()),
            'the next session starts on the launch roster, not the narrowed one');
    }

    // ------------------------------------------------------------- the badge

    public function testTheStatusBadgeNamesThePrimaryAgentOnlyAfterTheSwitch(): void
    {
        $badge = new \ReflectionMethod(\SugarCraft\Code\Renderer::class, 'agentBadge');

        $chat = $this->chat(agents: [$this->agent('worker')]);
        self::assertSame('', $badge->invoke(null, $chat, 120), 'a plain session renders byte-unchanged');

        [$narrowed] = $chat->runCommand('/agent use worker');
        self::assertStringContainsString('worker', $badge->invoke(null, $narrowed, 120));
        self::assertStringContainsString(
            Lang::t('tui.status.agent', ['name' => 'worker']),
            $badge->invoke(null, $narrowed, 120),
        );
    }

    // ------------------------------------------------------------- fixtures

    /**
     * @param list<Tool> $registry
     * @param list<Agent> $agents
     */
    private function chat(
        ?Backend $backend = null,
        array $registry = [],
        array $agents = [],
        bool $inFlight = false,
        ?\Closure $factory = null,
        ?PermissionGate $gate = null,
    ): Chat {
        $engine = EngineBackend::new(new ScriptedProvider([]), 'session-model')->withTools($registry);
        $manager = new AgentManager(
            new ScriptedProvider([]),
            new SkillRegistry(),
            toolRegistry: $registry,
            toolUniverse: $registry,
        );
        foreach ($agents as $agent) {
            $manager->register($agent);
        }

        return (new Chat(
            // The launch roster is the registry itself, so a revert has a
            // non-empty slice to restore — the same shape a real launch has.
            backend: $backend ?? ($gate === null ? $engine : $engine->withPermissionGate($gate)),
            agentManager: $manager,
            inFlight: $inFlight,
            backendFactory: $factory,
        ))->withSize(120, 40);
    }

    /**
     * @param list<string> $tools
     */
    private function agent(
        string $name,
        array $tools = [],
        ?string $sourcePath = null,
        PermissionMode $permissionMode = PermissionMode::Default,
        bool $inheritsModel = false,
    ): Agent {
        return new Agent(
            name: $name,
            description: "the {$name} preset",
            prompt: "You are {$name}.",
            model: 'inherit',
            provider: 'anthropic',
            tools: $tools,
            skillNames: [],
            hooks: [],
            isActive: true,
            permissionMode: $permissionMode,
            sourcePath: $sourcePath,
            inheritsModel: $inheritsModel,
        );
    }

    /** A preset file on disk declaring one presenting mode, for the cycle filter. */
    private function presetFile(string $name, string $mode): string
    {
        $path = $this->sandbox . '/project/' . $name . '.md';
        \file_put_contents($path, "---\nname: {$name}\nmode: {$mode}\n---\nBody.\n");

        return $path;
    }

    private function assertNotice(Chat $chat, string $text, string $message = 'the switch speaks through one notice row'): void
    {
        $last = $chat->history[\count($chat->history) - 1];
        self::assertSame($text, $last->content, $message);
    }

    private function probeTool(string $name): Tool
    {
        return new class ($name) implements Tool {
            public function __construct(private string $toolName)
            {
            }

            public function name(): string
            {
                return $this->toolName;
            }

            public function description(): string
            {
                return 'primary-agent-switch probe';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                return new ToolResult(toolCallId: (string) ($args['id'] ?? ''), content: 'ok');
            }
        };
    }
}
