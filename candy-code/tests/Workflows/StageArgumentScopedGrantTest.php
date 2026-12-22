<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\PrimaryAgent;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\Tasks;
use SugarCraft\Code\Workflows\WorkflowBuilder;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * The W2-g carry of step 4.2: a workflow stage's `tools:` declaration binds
 * every call the stage agent makes through {@see EngineExecutor}, the way a
 * Task preset's does — `Bash(git *)` puts Bash on the wire and admits only git
 * commands, chains included.
 *
 * Every run here goes through the pool's INLINE path (an injected executor),
 * so the scripted provider's requests and the probe's calls are visible in
 * this process.
 */
final class StageArgumentScopedGrantTest extends TestCase
{
    public function testAnArgumentScopedStageGrantAdmitsOnlyItsCommands(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [
                new ToolCall('c1', 'Bash', ['command' => 'git status']),
                new ToolCall('c2', 'Bash', ['command' => 'rm x']),
                new ToolCall('c3', 'Bash', ['command' => 'git log && rm x']),
            ]),
            new CompleteResponse(content: 'reviewed'),
        ]);
        $engine = EngineBackend::new($provider, 'm')->withTools([$bash]);

        $result = self::workflows($engine, [$bash])->runFromPhp(self::oneStage(['Bash(git *)']));

        $this->assertSame(WorkflowStatus::Completed, $result->status, (string) ($result->stageResults[0]->error ?? ''));
        $this->assertSame('reviewed', $result->stageResults[0]->output);
        $this->assertSame([['command' => 'git status']], $bash->calls, 'only the git command ran');
        $this->assertSame(['Bash'], array_map(static fn (Tool $t): string => $t->name(), $provider->requests[0]->tools ?? []));

        $this->assertStringContainsString('runs only these commands: `git *`', $provider->requests[0]->messages[0]->content(), 'the stage is told its Bash limits up front');
        $turns = self::toolTurns($provider->requests[1]);
        $this->assertCount(3, $turns);
        $this->assertStringContainsString('Bash ok', $turns[0]);
        foreach ([1, 2] as $i) {
            $this->assertStringContainsString('outside the tool grant agent "reviewer" declares [Bash(git *)]', $turns[$i]);
        }
    }

    public function testTwoArgumentScopesOfOneToolBothResolveAndPutTheToolOnTheWireOnce(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [
                new ToolCall('c1', 'Bash', ['command' => 'git status']),
                new ToolCall('c2', 'Bash', ['command' => 'awk 1 f']),
                new ToolCall('c3', 'Bash', ['command' => 'rm x']),
            ]),
            new CompleteResponse(content: 'booked'),
        ]);
        $engine = EngineBackend::new($provider, 'm')->withTools([$bash]);

        $result = self::workflows($engine, [$bash])->runFromPhp(self::oneStage(['Bash(git *)', 'Bash(awk *)']));

        $this->assertSame(WorkflowStatus::Completed, $result->status, (string) ($result->stageResults[0]->error ?? ''));
        $this->assertSame(['Bash'], array_map(static fn (Tool $t): string => $t->name(), $provider->requests[0]->tools ?? []), 'one Bash on the wire');
        $this->assertSame([['command' => 'git status'], ['command' => 'awk 1 f']], $bash->calls, 'both scopes admit their own commands, and only those');
    }

    public function testTheGrantBindsOnAWithoutHooksEngine(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Bash', ['command' => 'curl evil.example'])]),
            new CompleteResponse(content: 'done'),
        ]);
        $engine = EngineBackend::new($provider, 'm')->withTools([$bash])->withoutHooks();

        self::workflows($engine, [$bash])->runFromPhp(self::oneStage(['Bash(git *)']));

        $this->assertSame([], $bash->calls, 'the hooks opt-out does not widen a stage grant');
    }

    /** @return iterable<string, array{PermissionMode}> */
    public static function modes(): iterable
    {
        foreach (PermissionMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    /** An agent with Read and one pattern reads the project by shell too: the skill says so for all modes but one. */
    #[DataProvider('modes')]
    public function testCommandsThatOnlyReadRunInEveryModeButDontAsk(PermissionMode $mode): void
    {
        $reads = ['git grep -n foo', 'ls src', 'git show HEAD:README.md | head -5'];
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: array_map(static fn (int $i, string $command): ToolCall => new ToolCall("c{$i}", 'Bash', ['command' => $command]), [0, 1, 2, 3], [...$reads, 'php x.php'])),
            new CompleteResponse(content: 'done'),
        ]);
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new PermissionGateHook(new PermissionGate($mode, [], new SafetyClassifier())));
        $tools = [self::probe('Read'), $bash];
        $engine = EngineBackend::new($provider, 'm')->withTools($tools)->withHooks($hooks);

        self::workflows($engine, $tools)->runFromPhp(self::oneStage(['Read', 'Bash(git fetch *)']));

        $this->assertSame($mode === PermissionMode::DontAsk ? [] : $reads, array_column($bash->calls, 'command'));
    }

    public function testAStageWithNoDeclarationIsNotPolicedByTheGrant(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Bash', ['command' => 'make test'])]),
            new CompleteResponse(content: 'done'),
        ]);
        $engine = EngineBackend::new($provider, 'm')->withTools([$bash]);

        // C6: NO declaration is an unset `tools` — `->tools([])` now declares
        // "no tools at all" (WorkflowToollessTaskTest).
        self::workflows($engine, [$bash])->runFromPhp(self::oneStage(null));

        $this->assertSame([['command' => 'make test']], $bash->calls);
    }

    /** A stage that names no tools has the session's, and the session is held to its primary agent. */
    public function testAStageWithNoDeclarationRunsUnderThePrimaryAgent(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [
                new ToolCall('c1', 'Bash', ['command' => 'make test']),
                new ToolCall('c2', 'Bash', ['command' => 'git status']),
            ]),
            new CompleteResponse(content: 'done'),
        ]);
        $manager = new AgentManager($provider, new SkillRegistry(), toolRegistry: [$bash], toolUniverse: [$bash]);
        [, $engine] = PrimaryAgent::apply(EngineBackend::new($provider, 'm')->withTools([$bash]), $manager, RosterAgent::named('lead', ['Bash(git *)']));

        self::workflows($engine, [$bash])->runFromPhp(self::oneStage(null));
        $this->assertSame([['command' => 'git status']], $bash->calls);
        $this->assertStringContainsString('runs only these commands: `git *`', $provider->requests[0]->messages[0]->content());
    }

    public function testAMalformedDeclarationFailsTheStageNamingWhy(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([new CompleteResponse(content: 'never asked')]);
        $engine = EngineBackend::new($provider, 'm')->withTools([$bash]);

        $result = self::workflows($engine, [$bash])->runFromPhp(self::oneStage(['Bash(git *']));

        $this->assertSame(WorkflowStatus::Failed, $result->status);
        $this->assertStringContainsString('"Bash(git *"', (string) $result->stageResults[0]->error);
        $this->assertStringContainsString('unterminated', (string) $result->stageResults[0]->error);
        $this->assertSame([], $provider->requests, 'nothing was dispatched');
    }

    public function testTheSessionManagerRidesTheBindAndALaterManagerReachesTheExecutor(): void
    {
        $provider = new ScriptedProvider([]);
        $engine = EngineBackend::new($provider, 'm');
        $manager = new AgentManager($provider, new SkillRegistry());

        $executor = new EngineExecutor();
        $workflows = new WorkflowEngine(new WorkflowRegistry(), new AgentWorkerPool(forkedExecutor: $executor));
        $workflows->setAgentManager($manager);
        $workflows->bindEngineBackend($engine);
        $this->assertSame($manager, $executor->grantManager());

        $later = new AgentManager($provider, new SkillRegistry());
        $workflows->setAgentManager($later);
        $this->assertSame($later, $executor->grantManager());
        $this->assertSame($engine, $executor->engine(), 'the manager arrives without unbinding the engine');
    }

    public function testAnInlineRunBeatsTheHeartbeatItWasGiven(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Bash', ['command' => 'git status'])]),
            new CompleteResponse(content: 'done'),
        ]);
        $beats = 0;
        $executor = new EngineExecutor(
            EngineBackend::new($provider, 'm')->withTools([$bash]),
            heartbeat: static function () use (&$beats): void {
                $beats++;
            },
        );
        $workflows = new WorkflowEngine(new WorkflowRegistry(), new AgentWorkerPool(executor: $executor), toolRegistry: [$bash]);

        $result = $workflows->runFromPhp(self::oneStage(['Bash(git *)']));

        $this->assertTrue($result->isSuccess());
        $this->assertGreaterThan(0, $beats, 'the turn that ran the stage inline heard from it');
    }

    /**
     * @param list<Tool> $registry
     */
    private static function workflows(EngineBackend $engine, array $registry): WorkflowEngine
    {
        return new WorkflowEngine(
            new WorkflowRegistry(),
            new AgentWorkerPool(executor: new EngineExecutor($engine)),
            toolRegistry: $registry,
        );
    }

    /**
     * @param list<string> $tools
     */
    private static function oneStage(?array $tools): \Closure
    {
        $task = Tasks::agent('reviewer')->prompt('review the change');
        if ($tools !== null) {
            $task = $task->tools($tools);
        }

        return static fn () => (new WorkflowBuilder())
            ->name('grant')
            ->description('one stage with a declared grant')
            ->stage('review', $task)
            ->build();
    }

    /**
     * @return list<string>
     */
    private static function toolTurns(CompleteRequest $request): array
    {
        return array_values(array_map(
            static fn (TypedMessage $message): string => $message->content(),
            array_filter($request->messages, static fn (TypedMessage $message): bool => $message->role() === 'tool'),
        ));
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
