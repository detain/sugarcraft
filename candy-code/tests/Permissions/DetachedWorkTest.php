<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\DelegatedPermissionGate;
use SugarCraft\Code\Background\Schedule;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Channels\ChannelsStore;
use SugarCraft\Code\Channels\ChannelToolPolicyService;
use SugarCraft\Code\Host\Commands\BackgroundCommand;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\ForkCommand;
use SugarCraft\Code\Host\Commands\HostCommand;
use SugarCraft\Code\Host\Commands\SchedulesCommand;
use SugarCraft\Code\Host\Commands\WorkflowDaemonControl;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\ChannelToolScope;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\CodexInvocation;
use SugarCraft\Code\Providers\CodexProvider;
use SugarCraft\Code\Providers\ProviderException;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * A chat channel's tool limits live on one session's gate, so work that would
 * leave that session is refused by every door that starts it: the tools, the
 * commands a person types, and a provider that runs tools of its own.
 */
final class DetachedWorkTest extends TestCase
{
    use HomeSandboxTrait;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/dw' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/home', 0o700, true);
        $this->useHomeSandbox($this->dir . '/home');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        ProtocolFixture::removeTree($this->dir);
    }

    /** @return iterable<string, array{ToolCall, bool}> the call, and whether it leaves the session */
    public static function calls(): iterable
    {
        yield 'a background agent' => [new ToolCall('Task', ['agent' => 'coder', 'prompt' => 'look', 'background' => true]), true];
        yield 'a foreground agent' => [new ToolCall('Task', ['agent' => 'coder', 'prompt' => 'look', 'background' => false]), false];
        yield 'a background workflow' => [new ToolCall('Workflow', ['name' => 'review', 'background' => true]), true];
        yield 'a foreground workflow' => [new ToolCall('Workflow', ['name' => 'review', 'background' => false]), false];
        yield 'a schedule' => [new ToolCall('Schedule', ['action' => 'create', 'name' => 'n', 'every' => '1h', 'prompt' => 'look']), true];
        yield 'a message to another session' => [new ToolCall('SendMessage', ['to' => ' session:abc', 'text' => 'hi']), true];
        yield 'a message to its own agent' => [new ToolCall('SendMessage', ['to' => 'run-1', 'text' => 'hi']), false];
    }

    #[DataProvider('calls')]
    public function testOnlyALimitedSessionIsKeptFromHandingItsWorkOver(ToolCall $call, bool $leaves): void
    {
        $open = new PermissionGate(PermissionMode::BypassPermissions);
        $this->assertSame(PermissionDecision::Allow, $open->evaluate($call));

        $limited = $open->withChannelScope(self::limits());
        $this->assertSame($leaves ? PermissionDecision::Deny : PermissionDecision::Allow, $limited->evaluate($call));
        if ($leaves) {
            $this->assertStringContainsString('would not keep them', (string) $limited->lastChannelReason());
        }
    }

    public function testARefusedBackgroundCallIsToldToRunInTheForeground(): void
    {
        $gate = (new PermissionGate(PermissionMode::BypassPermissions))->withChannelScope(self::limits());
        $gate->evaluate(new ToolCall('Task', ['background' => true]));

        $this->assertStringContainsString('run it in the foreground: make the same call with background: false', (string) $gate->lastChannelReason());
    }

    /** The call says nothing about the background, so only the tool knows. */
    public function testAnAgentWhosePresetRunsInTheBackgroundIsRefusedByTheTool(): void
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [], toolUniverse: []);
        $manager->register(new Agent(
            name: 'coder',
            description: 'coder',
            prompt: 'You are coder.',
            model: 'm',
            provider: '',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true,
            background: true,
            inheritsModel: true,
        ));
        $task = (new TaskTool($manager))
            ->withEngine($this->engine())
            ->withBackgroundSupervisor($this->supervisor(), $this->dir);

        $result = $task->execute(['id' => 'c', 'agent' => 'coder', 'prompt' => 'look']);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('make the same call with background: false', $result->content());
    }

    /** `workflow.background` is on by default, so a call that names nothing would go to the daemon. */
    public function testAWorkflowThatGoesToTheBackgroundByDefaultIsRefusedByTheTool(): void
    {
        $spawned = [];
        $tool = (new WorkflowTool($this->dir))
            ->withEngine($this->engine())
            ->withBackgroundSupervisor($this->supervisor())
            ->withBackgroundSpawner(static function (array $named) use (&$spawned): BackgroundSession {
                $spawned[] = $named;
                throw new \RuntimeException('not started');
            });

        $result = $tool->execute(['plan' => "stages:\n  - {name: a, prompt: go, tools: []}\n"]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('make the same call with background: false', $result->content());
        $this->assertSame([], $spawned);
    }

    /** @return iterable<string, array{HostCommand, string}> */
    public static function typedCommands(): iterable
    {
        yield 'a background session' => [new BackgroundCommand(), '/bg look around'];
        yield 'a fork in the background' => [new ForkCommand(), '/fork look around'];
        yield 'a schedule' => [new SchedulesCommand(), '/schedules add n 1h look around'];
        yield 'a schedule switched on' => [new SchedulesCommand(), '/schedules enable kept'];
    }

    #[DataProvider('typedCommands')]
    public function testATypedCommandDoesNotHandTheWorkOverEither(HostCommand $command, string $text): void
    {
        $store = new EnhancedSessionStore($this->dir . '/session.db');
        $store->createSession('s', 'p', 'm');
        $registry = ScheduleRegistry::inMemory();
        $registry->add(new Schedule(name: 'kept', everySeconds: 60, prompt: 'x', nextDue: 60, enabled: false, persisted: false, sessionId: 's'));

        $result = $command->run(CommandContext::new(
            sessionId: 's',
            root: $this->dir,
            sessionStore: $store,
            backgroundSupervisor: $this->supervisor(),
            scheduleRegistry: $registry,
            permissionGate: $this->gate(),
        ), $text);

        $this->assertSame([], $result->effects);
        $this->assertSame(Lang::t($command instanceof ForkCommand ? 'host.fork.limited' : 'host.bg.limited'), $result->rows[1]->content);
        $this->assertStringContainsString('would not keep them', $result->rows[1]->content);
        $this->assertCount(1, $store->listSessions(), 'no copy of the conversation was made');
        $this->assertCount(1, $registry->all());
        $this->assertFalse($registry->get('kept')?->enabled);
    }

    /** @return iterable<string, array{PermissionMode, PermissionMode}> the backend's own mode, and the one asked for */
    public static function delegations(): iterable
    {
        yield 'bypass is inherited' => [PermissionMode::Default, PermissionMode::BypassPermissions];
        yield 'the same mode' => [PermissionMode::Default, PermissionMode::Default];
        yield 'a stricter mode' => [PermissionMode::AcceptEdits, PermissionMode::Plan];
    }

    /** No door hands such a session's work over today; if one ever does, the limits go along. */
    #[DataProvider('delegations')]
    public function testAGateMadeForDelegatedWorkCarriesTheLimits(PermissionMode $own, PermissionMode $asked): void
    {
        $limited = (new PermissionGate($own))->withChannelScope(self::limits());
        $backend = EngineBackend::new(new ScriptedProvider([]), 'm')->withPermissionGate($limited);

        $clamped = DelegatedPermissionGate::clamp($backend, $asked->value, 'this run')->permissionGate();
        $this->assertSame($asked, $clamped?->mode());
        $this->assertSame($limited->channelScope(), $clamped->channelScope());
        $this->assertSame($limited->channelScope(), DelegatedPermissionGate::foresee($limited)->channelScope());
    }

    public function testATypedWorkflowRunsInThisProcessInstead(): void
    {
        mkdir($this->dir . '/workflows');
        file_put_contents($this->dir . '/workflows/review.yaml', "name: review\nstages:\n  - {name: judge, type: command, command: [git, status]}\n");
        $registry = new WorkflowRegistry($this->dir . '/workflows');
        $context = CommandContext::new(
            sessionId: 's',
            root: $this->dir,
            backend: $this->engine(),
            backgroundSupervisor: $this->supervisor(),
            permissionGate: $this->gate(),
        );

        $this->assertSame(Lang::t('host.workflow.here_limited'), WorkflowDaemonControl::run($context, '/workflow run review', 'review', [], $registry));
    }

    public function testAClientCannotStartBackgroundWorkFromALimitedSession(): void
    {
        file_put_contents($this->dir . '/channels.json', '{"channels":{"candy-discord|discord":{"tools":{"deny":["WebFetch"]}}}}');
        $fixture = ProtocolFixture::new(
            supervisor: $this->supervisor(),
            permissionGate: new PermissionGate(PermissionMode::Default),
            arrange: fn (WorkspaceContext $workspace): WorkspaceContext => $workspace->withService(
                ChannelToolPolicyService::class,
                ChannelToolPolicyService::forStore(ChannelsStore::new(fn (): string => $this->dir), ['candy-discord']),
            ),
        );
        try {
            $client = $fixture->client();
            $fixture->store->createSession('limited', 'p', 'm', name: 'agent:main:discord:group:g1');

            $error = $client->request('bg.spawn', ['sessionId' => 'limited', 'task' => 'look'])['error'] ?? [];

            $this->assertSame('channel_limited', $error['data']['kind'] ?? null);
        } finally {
            $fixture->tearDown();
        }
    }

    /** The policy of a person is as little known to a process of its own as the limits of a channel are. */
    public function testABackgroundSessionOfAGuardedOneIsRefusedOverTheWire(): void
    {
        $fixture = ProtocolFixture::new(supervisor: $this->supervisor(), permissionGate: new PermissionGate(PermissionMode::Default));
        try {
            $client = $fixture->client();
            $fixture->store->createSession('guarded', 'p', 'm');
            $this->assertTrue($fixture->store->guardSession('guarded'));

            $error = $client->request('bg.spawn', ['sessionId' => 'guarded', 'task' => 'look'])['error'] ?? [];

            $this->assertSame('channel_limited', $error['data']['kind'] ?? null);
        } finally {
            $fixture->tearDown();
        }
    }

    public function testAProviderThatRunsItsOwnToolsIsNotUsedForALimitedSession(): void
    {
        // Never started: the binary does not exist, and the refusal comes first.
        $provider = new CodexProvider(new CodexInvocation($this->dir . '/no-such-program'));
        $engine = EngineBackend::new($provider, 'm')->withoutHooks()->withPermissionGate($this->gate());

        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('runs tools of its own that they do not reach');
        $engine->complete([\SugarCraft\Code\Message::user('hi')]);
    }

    private static function limits(): ChannelToolScope
    {
        return ChannelToolScope::of('the channel', 'channel', allow: [], alsoAllow: [], deny: ['WebFetch']);
    }

    private function gate(): PermissionGate
    {
        return (new PermissionGate(PermissionMode::BypassPermissions))->withChannelScope(self::limits());
    }

    private function engine(): EngineBackend
    {
        return EngineBackend::new(new ScriptedProvider([]), 'm')->withoutHooks()->withTools([])->withSessionId('s')->withPermissionGate($this->gate());
    }

    /** One that cannot start anything: its directory is a file. */
    private function supervisor(): BackgroundSupervisor
    {
        $blocked = $this->dir . '/blocked';
        file_put_contents($blocked, '');

        return new BackgroundSupervisor(tempRoot: $blocked);
    }
}
