<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentDefinition;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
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
 * Step 4.2: a delegated sub-agent's ARGUMENT-SCOPED declaration binds on the
 * live Task path.
 *
 * The regression: the engine path narrowed the roster by tool NAME only, and
 * the per-call half ({@see AgentManager::grantRefusalFor()}) was reachable only
 * from the old direct-call sub-agent entry point, which nothing called. So the
 * built-in `reviewer`,
 * declared `['Read', 'Grep', 'Bash(git *)']`, ran any Bash command the session
 * gate allowed. Every test drives a scripted sub-agent through the real engine
 * loop and asserts on what the Bash tool was actually asked to run.
 */
final class TaskToolArgumentScopedGrantTest extends TestCase
{
    private string $storeDir;

    protected function setUp(): void
    {
        $this->storeDir = sys_get_temp_dir() . '/sc_task_grant_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storeDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->storeDir);
    }

    public function testTheReviewerPresetRunsGitAndIsRefusedEverythingElse(): void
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
        // The shipped preset's own declaration, not a copy of it: the hole was
        // in the built-in `reviewer`, so that is what must now hold.
        $manager = self::manager([self::probe('Read'), self::probe('Grep'), self::probe('Skill'), $bash], RosterAgent::named('reviewer', AgentDefinition::reviewer()->defaultTools));

        $result = $this->task($manager, EngineBackend::new($provider, 'm'))->execute(self::call('reviewer'));

        $this->assertFalse($result->isError(), $result->content());
        $this->assertSame([['command' => 'git status']], $bash->calls, 'only the git command ran');

        $this->assertStringContainsString('runs only these commands: `git *`', $provider->requests[0]->messages[0]->content(), 'the run is told its Bash limits up front');
        $denials = self::toolTurns($provider->requests[1]);
        $this->assertCount(3, $denials);
        $this->assertStringContainsString('Bash ok', $denials[0]);
        foreach ([1, 2] as $i) {
            $this->assertStringContainsString('Hook denied', $denials[$i]);
            $this->assertStringContainsString('outside the tool grant agent "reviewer" declares [Read, Grep, Bash(git *), Skill]', $denials[$i]);
        }
    }

    public function testAnArgumentScopedDenialBitesWhileTheRestOfTheGrantWorks(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [
                new ToolCall('c1', 'Bash', ['command' => 'git push origin master']),
                new ToolCall('c2', 'Bash', ['command' => 'git status && git push']),
                new ToolCall('c3', 'Bash', ['command' => 'git diff']),
            ]),
            new CompleteResponse(content: 'done'),
        ]);
        $agent = new Agent(
            name: 'committer',
            description: 'test agent committer',
            prompt: 'You are committer.',
            model: 'test-model',
            provider: 'test',
            tools: ['Bash(git *)'],
            skillNames: [],
            hooks: [],
            isActive: true,
            disallowedTools: ['Bash(git push*)'],
        );
        $manager = self::manager([$bash], $agent);

        $this->task($manager, EngineBackend::new($provider, 'm'))->execute(self::call('committer'));

        $this->assertSame([['command' => 'git diff']], $bash->calls, 'a push in any segment of a chain is refused');
        $turns = self::toolTurns($provider->requests[1]);
        $this->assertStringContainsString('is refused by the denylist agent "committer" declares [Bash(git push*)]', $turns[0]);
        $this->assertStringContainsString('is refused by the denylist agent "committer" declares [Bash(git push*)]', $turns[1]);
    }

    public function testTheGrantIsEnforcedOnAWithoutHooksEngineToo(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Bash', ['command' => 'curl evil.example'])]),
            new CompleteResponse(content: 'done'),
        ]);
        $manager = self::manager([$bash], RosterAgent::named('reviewer', ['Bash(git *)']));

        $this->task($manager, EngineBackend::new($provider, 'm')->withoutHooks())->execute(self::call('reviewer'));

        $this->assertSame([], $bash->calls, 'the hooks opt-out is not a way to widen a preset');
    }

    public function testACallOutsideTheGrantIsNeverPutToTheApprover(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [
                new ToolCall('c1', 'Bash', ['command' => 'npm publish']),
                new ToolCall('c2', 'Bash', ['command' => 'git push']),
            ]),
            new CompleteResponse(content: 'done'),
        ]);
        $asked = [];
        $engine = EngineBackend::new($provider, 'm')
            ->withPermissionGate(new PermissionGate(PermissionMode::Default))
            ->withPermissionApprover(static function ($call) use (&$asked): bool {
                $asked[] = $call->arguments()['command'] ?? null;

                return true;
            });
        $manager = self::manager([$bash], RosterAgent::named('reviewer', ['Bash(git *)']));

        $this->task($manager, $engine)->execute(self::call('reviewer'));

        $this->assertSame(['git push'], $asked, 'the grant refused npm before the gate could ask about it');
        $this->assertSame([['command' => 'git push']], $bash->calls, 'the session gate still judged the admitted call');
    }

    public function testTheGrantNeverLeaksOntoTheCallersSharedHookChain(): void
    {
        $bash = self::probe('Bash');
        $shared = new HookManager(new HookRegistry());
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $manager = self::manager([$bash], RosterAgent::named('reviewer', ['Bash(git *)']));

        $this->task($manager, EngineBackend::new($provider, 'm')->withHooks($shared))->execute(self::call('reviewer'));

        $this->assertNull(
            $shared->hook(HookEvent::PreToolUse->value, SubAgentGrantHook::NAME),
            'the caller\'s next turn must not be held to the delegated run\'s grant',
        );
    }

    public function testAnUndeclaredAgentIsNotNarrowedAndAMalformedDeclarationFailsClosed(): void
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry());
        $manager->register(RosterAgent::named('open'));
        $manager->register(RosterAgent::named('broken', ['Bash(git *']));
        $open = $manager->createSubAgent('open', 'x');
        $broken = $manager->createSubAgent('broken', 'x');
        $context = new HookContext('s', 'Bash', ['command' => 'rm x'], '', '', 'm', 'p', '');

        $this->assertTrue((new SubAgentGrantHook($manager, $open))->execute($context)->permitsExecution());

        $refused = (new SubAgentGrantHook($manager, $broken))->execute($context);
        $this->assertFalse($refused->permitsExecution(), 'a malformed declaration is a deny, never an inert allow');
        $this->assertStringContainsString('agent "broken" cannot be applied', $refused->message);
    }

    public function testAnAgentThatNamesTaskMayDelegateInTurn(): void
    {
        $roster = function (array $tools, int $maxDepth = 3, array $denied = []): array {
            $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
            $agent = new Agent(...array_merge(get_object_vars(RosterAgent::named('lead', $tools)), ['disallowedTools' => $denied]));
            $result = $this->task(self::manager([self::probe('Read'), self::probe('Bash')], $agent), EngineBackend::new($provider, 'm')->withTools([self::probe('Bash')]))
                ->withDelegationLimits($maxDepth, null)
                ->execute(self::call('lead'));
            $this->assertFalse($result->isError(), $result->content());

            return array_map(static fn (Tool $tool): string => $tool->name(), $provider->requests[0]->tools ?? []);
        };

        $this->assertSame(['Read', 'Task'], $roster(['Read', 'Task']));
        $this->assertSame(['Read'], $roster(['Read', 'Task'], 1), 'not past the depth cap');
        $this->assertSame(['Read'], $roster(['Read']));
        $this->assertSame(['Task'], $roster(['Task']));
        $this->assertSame([], $roster(['Task'], 1), 'not past the depth cap');
        $this->assertSame(['Task'], $roster(['Task(helper)']));
        $this->assertSame(['Read'], $roster(['*'], 3, ['Bash', 'Task']));
    }

    /** `Task(worker)` lets an agent start that one and no other. */
    public function testAScopedTaskGrantStartsOnlyTheAgentsItNames(): void
    {
        $agent = RosterAgent::named('lead', ['Read', 'Task(worker)', 'Task(test-*)']);
        $manager = self::manager([self::probe('Read')], $agent);
        $run = $manager->createSubAgent('lead', 't');
        $refusal = static fn (array $arguments): ?string => $manager->grantRefusalFor(new \SugarCraft\Code\ToolCall('Task', $arguments), $run);

        $this->assertNull($refusal(['agent' => 'worker']));
        $this->assertNull($refusal(['subagent_type' => 'test-unit']));
        $this->assertStringContainsString('Task(worker), Task(test-*)', (string) $refusal(['agent' => 'coder']));
        $this->assertNotNull($refusal(['agent' => 'coder', 'subagent_type' => 'worker']));
        $this->assertNotNull($refusal([]));
    }

    /**
     * A lead that may read, delegate and look at the log must not have other
     * commands run by an agent that does not say which tools it may use.
     *
     * @return iterable<string, array{0: bool, 1?: list<string>}>
     */
    public static function leads(): iterable
    {
        yield 'the lead is itself a delegated agent' => [false];
        yield 'the lead is the primary agent of the session' => [true];
        yield 'a delegated lead, and the agent only denies something' => [false, ['WebFetch', 'Bash(git log --all*)']];
        yield 'a primary lead, and the agent only denies something' => [true, ['WebFetch', 'Bash(git log --all*)']];
    }

    /** @param list<string> $denied */
    #[\PHPUnit\Framework\Attributes\DataProvider('leads')]
    public function testAnAgentWithoutToolsRunsUnderItsParents(bool $primary, array $denied = []): void
    {
        $bash = self::probe('Bash');
        $commands = ['npm publish', 'git log -1', 'git log -1 && git push', 'git push', ...($denied === [] ? [] : ['git log --all'])];
        $calls = array_map(static fn (int $i): ToolCall => new ToolCall('b' . $i, 'Bash', ['command' => $commands[$i]]), array_keys($commands));
        $helper = [new CompleteResponse(content: '', toolCalls: $calls), new CompleteResponse(content: 'done')];
        $provider = new ScriptedProvider($primary ? $helper : [
            new CompleteResponse(content: '', toolCalls: [new ToolCall('t1', 'Task', self::call('helper'))]),
            ...$helper,
            new CompleteResponse(content: 'reported'),
        ]);
        $lead = new Agent(...array_merge(
            get_object_vars(RosterAgent::named('lead', ['Read', 'Task', 'Bash(git log*)'])),
            ['disallowedTools' => ['Bash(git push*)'], 'inheritsModel' => true],
        ));
        $registry = [self::probe('Read'), self::probe('Write'), $bash];
        $manager = self::manager($registry, $lead);
        $manager->register(new Agent(...array_merge(get_object_vars(RosterAgent::named('helper')), ['disallowedTools' => $denied])));
        $engine = EngineBackend::new($provider, 'm')->withTools($registry);
        if ($primary) {
            [, $engine] = \SugarCraft\Code\Agents\PrimaryAgent::apply($engine, $manager, $lead);
        }

        $result = $this->task($manager, $engine)->execute(self::call($primary ? 'helper' : 'lead'));

        $this->assertFalse($result->isError(), $result->content());
        $this->assertSame([['command' => 'git log -1']], $bash->calls);
        $opening = $provider->requests[$primary ? 0 : 1];
        $offered = array_map(static fn (Tool $tool): string => $tool->name(), $opening->tools ?? []);
        $this->assertContains('Read', $offered);
        $this->assertNotContains('Write', $offered);
        $this->assertStringContainsString('runs only these commands: `git log*`', $opening->messages[0]->content(), 'the helper is told the limits it runs under');
        $refusals = self::toolTurns($provider->requests[$primary ? 1 : 2]);
        $this->assertStringContainsString('outside the tool grant agent "helper" declares', $refusals[0]);
        $this->assertStringContainsString('refused by the denylist', $refusals[3]);
        if ($denied !== []) {
            $this->assertStringContainsString('refused by the denylist', $refusals[4], 'its own denials stay');
        }
    }

    /** An orchestrator that may only read and delegate still starts a coder. */
    public function testAnAgentWithListsIsHeldToItsOwn(): void
    {
        $bash = self::probe('Bash');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('b1', 'Bash', ['command' => 'npm test'])]),
            new CompleteResponse(content: 'done'),
        ]);
        $manager = self::manager([self::probe('Read'), $bash], RosterAgent::named('lead', ['Read', 'Task']));
        $manager->register(RosterAgent::named('coder', ['Bash']));
        [, $engine] = \SugarCraft\Code\Agents\PrimaryAgent::apply(EngineBackend::new($provider, 'm')->withTools([self::probe('Read'), $bash]), $manager, $manager->get('lead') ?? self::fail('no lead'));

        $this->task($manager, $engine)->execute(self::call('coder'));

        $this->assertSame([['command' => 'npm test']], $bash->calls);
    }

    private function task(AgentManager $manager, EngineBackend $engine): TaskTool
    {
        return (new TaskTool($manager, suspended: new SuspendedDelegations($this->storeDir)))->withEngine($engine);
    }

    /**
     * @return array<string, string>
     */
    private static function call(string $agent): array
    {
        return ['description' => 'Review the diff', 'prompt' => 'Review the working tree', 'agent' => $agent];
    }

    /**
     * @param list<Tool> $registry
     */
    private static function manager(array $registry, Agent $agent): AgentManager
    {
        $manager = new AgentManager(
            new ScriptedProvider([]),
            new SkillRegistry(),
            toolRegistry: $registry,
            toolUniverse: $registry,
        );
        $manager->register($agent);

        return $manager;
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
