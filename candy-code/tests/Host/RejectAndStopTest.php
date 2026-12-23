<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * "Reject & stop" on a question of a run whose agents work beside each other,
 * and of a run the model started inside a turn: what was refused, seen or not,
 * is work still to be done, and the resume asks for all of it.
 */
final class RejectAndStopTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs pcntl_fork()');
        }
        $this->dir = sys_get_temp_dir() . '/cc_reject_stop_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/project', 0o700, true);
        mkdir($this->dir . '/workflows', 0o700, true);
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2: list<string>}> the stage, what it asks for in all, and what is done without a question */
    public static function agentsBesideEachOther(): iterable
    {
        yield 'parallel agents' => ['type: parallel, agents: [{name: l, prompt: ask l}, {name: m, prompt: ask m}, {name: r, prompt: ask r}]', ['l', 'm', 'r'], []];
        yield 'parallel agents of which one is enough' => ['type: parallel, minSuccess: 1, agents: [{name: l, prompt: ask l}, {name: m, prompt: ask m}, {name: r, prompt: quiet r}]', ['l', 'm'], ['r']];
        yield 'the items of a map' => ["type: map, from: {context: items}, steps: [{name: x, prompt: 'ask {{item}}'}]", ['f1', 'f2', 'f3'], []];
        yield 'the items of a map of which one is enough' => ["type: map, from: {context: items}, minSuccess: 1, steps: [{name: x, prompt: 'ask {{item}}'}]", ['f1', 'f2', 'f3'], []];
        yield 'parallel agents in a step of an item' => ['type: map, from: {context: one}, steps: [{name: x, type: parallel, minSuccess: 1, agents: [{name: l, prompt: ask l}, {name: r, prompt: quiet r}]}]', ['l'], ['r']];
    }

    /**
     * @param list<string> $asks
     * @param list<string> $quiet
     */
    #[DataProvider('agentsBesideEachOther')]
    public function testAResumeAsksForEverythingThatWasRefused(string $stage, array $asks, array $quiet): void
    {
        // All three at once on every host: one that still waited for a place at
        // the stop has not run, and the resume rightly runs it.
        file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nconfig: {maxConcurrent: 3}\nstages:\n  - {name: build, {$stage}}\n  - {name: check, prompt: quiet check}\n");
        $host = $this->host();
        $host->submit(<<<'CMD'
            /workflow run --wait ship items:='["f1","f2","f3"]' one:='["f"]'
            CMD);
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
        $host->rejectAndStop($host->pendingAsks()[0]->askId, byUser: true);
        $this->until($host, static function () use ($host): bool {
            if ($host->pendingAsks() !== []) {
                self::fail('it asked again');
            }

            return !$host->isBusy();
        });
        self::assertSame([], $this->lines('touched'));
        self::assertNotContains('quiet check', $this->lines('asked'));
        if ($this->dataName() === 'parallel agents of which one is enough') {
            self::assertStringContainsString('you stopped the run before all of it was done', self::text($host->history()));
        }

        self::assertSame(1, preg_match('/`\/workflow resume ([^`]+)`/', self::text($host->history()), $id));
        file_put_contents($this->dir . '/asked', '');
        $host->submit("/workflow resume {$id[1]}");
        $this->until($host, static function () use ($host): bool {
            foreach ($host->pendingAsks() as $ask) {
                $host->answer($ask->askId, PermissionReply::Once, byUser: true);
            }

            return !$host->isBusy();
        });

        $touched = $this->lines('touched');
        sort($touched);
        self::assertSame($asks, $touched, self::text($host->history()));
        $said = $this->lines('asked');
        self::assertContains('quiet check', $said);
        foreach ($quiet as $name) {
            self::assertNotContains("quiet {$name}", $said, 'what was done is not done again');
        }
    }

    /** The run is stopped as one of `--wait`; the turn ends after it. */
    public function testAWorkflowCallInATurnStopsAndItsClosingStagesAsk(): void
    {
        $host = $this->host("stages:\n  - {name: build, prompt: ask build}\n  - {name: check, prompt: ask check}\n  - {name: log, always: true, prompt: ask log}\n  - {name: tidy, always: true, prompt: ask tidy}\n");
        $host->submit('plan it');
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
        self::assertSame('build', $host->pendingAsks()[0]->arguments['path']);
        $host->rejectAndStop($host->pendingAsks()[0]->askId, byUser: true);

        $asked = [];
        $this->until($host, static function () use ($host, &$asked): bool {
            foreach ($host->pendingAsks() as $ask) {
                $asked[] = $ask->arguments['path'];
                // A plain refusal of a closing stage does not stop anything.
                $host->answer($ask->askId, $ask->arguments['path'] === 'log' ? PermissionReply::Reject : PermissionReply::Once, byUser: true);
            }

            return !$host->isBusy();
        });

        self::assertSame(['log', 'tidy'], $asked);
        self::assertSame(['tidy'], $this->lines('touched'), 'the call after the workflow is refused unseen');
        self::assertSame(['plan it', 'ask build', 'ask log', 'ask log', 'ask tidy', 'ask tidy'], $this->lines('asked'), 'the turn does not go on after it');
        $result = self::text($host->history());
        self::assertStringContainsString('"status": "cancelled"', $result);
        self::assertStringContainsString(EngineExecutor::REFUSED_AND_STOPPED, $result);
    }

    /** One sub-agent runs in the turn's process, two of a step in forks of it. */
    #[TestWith([1])]
    #[TestWith([2])]
    public function testAStoppedSubAgentsModelIsNotAskedAgain(int $agents): void
    {
        $host = $this->host();
        $host->submit("tasks {$agents}");
        $this->until($host, static fn (): bool => $host->pendingAsks() !== []);
        $host->rejectAndStop($host->pendingAsks()[0]->askId, byUser: true);
        $this->until($host, static function () use ($host): bool {
            if ($host->pendingAsks() !== []) {
                self::fail('it asked again');
            }

            return !$host->isBusy();
        });

        $said = $this->lines('asked');
        sort($said);
        self::assertSame([...array_map(static fn (int $n): string => "ask {$n}", range(1, $agents)), "tasks {$agents}"], $said);
        self::assertSame([], $this->lines('touched'));
    }

    /**
     * `ask <name>` calls `touch` once, `quiet <name>` does not, `plan it` calls the Workflow tool with $plan and `touch` after it,
     * `tasks <n>` hands `ask 1` to `ask <n>` to sub-agents.
     */
    private function host(string $plan = ''): SessionHost
    {
        $asked = $this->dir . '/asked';
        $answer = static function (CompleteRequest $request) use ($asked, $plan): CompleteResponse {
            $prompt = '';
            $results = 0;
            foreach ($request->messages as $message) {
                if ($message->role() === 'user' && preg_match('/^(ask|quiet|plan|tasks) \w+$/m', $message->content(), $found) === 1) {
                    [$prompt, $results] = [$found[0], 0];
                }
                $results += $message->role() === 'tool' ? 1 : 0;
            }
            file_put_contents($asked, $prompt . "\n", FILE_APPEND | LOCK_EX);
            [$kind, $name] = explode(' ', $prompt) + ['', ''];
            if ($kind === 'quiet' || $results > 0) {
                return new CompleteResponse(content: 'done');
            }

            if ($kind === 'tasks') {
                return new CompleteResponse(content: '', toolCalls: array_map(
                    static fn (int $n): ToolCall => new ToolCall("call_{$n}", 'Task', ['description' => 'ask', 'prompt' => "ask {$n}", 'agent' => 'coder']),
                    range(1, (int) $name),
                ));
            }

            return new CompleteResponse(content: '', toolCalls: [
                ...($kind === 'plan' ? [new ToolCall('call_plan', 'Workflow', ['plan' => $plan, 'background' => false])] : []),
                new ToolCall("call_{$name}", 'touch', ['path' => $name]),
            ]);
        };
        $gate = new PermissionGate(PermissionMode::Default, [new PermissionRule('Workflow', PermissionAction::Allow), new PermissionRule('Task', PermissionAction::Allow)]);
        $hooks = new HookManager(new HookRegistry());
        $hooks->register(new PermissionGateHook($gate));
        $store = new EnhancedSessionStore($this->dir . '/session.db');
        $store->createSession('a', 'p', 'm');
        $touch = self::tool($this->dir . '/touched');
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [$touch], toolUniverse: [$touch]);
        $manager->register(RosterAgent::named('coder', ['touch'], maxTurns: 3));

        return SessionHost::new('a', WorkspaceContext::new(
            root: $this->dir . '/project',
            sessionStore: $store,
            backend: EngineBackend::new(new ScriptedProvider(array_fill(0, 20, $answer)), 'm')
                ->withHooks($hooks)
                ->withPermissionGate($gate)
                ->withRoot($this->dir . '/project')
                ->withTools([$touch, new TaskTool($manager), (new WorkflowTool($this->dir . '/project'))->withWorkflowsPath($this->dir . '/workflows')]),
            workflowEngine: new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'), new AgentWorkerPool(null, forkedExecutor: new EngineExecutor())),
        ), customCommands: []);
    }

    private static function tool(string $file): Tool
    {
        return new class ($file) implements Tool {
            public function __construct(private readonly string $file)
            {
            }

            public function name(): string
            {
                return 'touch';
            }

            public function description(): string
            {
                return 'touch a file';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]];
            }

            public function execute(array $arguments): ToolResult
            {
                file_put_contents($this->file, $arguments['path'] . "\n", FILE_APPEND | LOCK_EX);

                return new ToolResult((string) ($arguments['id'] ?? ''), 'touched');
            }
        };
    }

    /** @return list<string> */
    private function lines(string $file): array
    {
        return is_file("{$this->dir}/{$file}") ? (array) file("{$this->dir}/{$file}", FILE_IGNORE_NEW_LINES) : [];
    }

    /** @param list<Message> $history */
    private static function text(array $history): string
    {
        return implode("\n", array_map(static fn (Message $m): string => $m->content, $history));
    }

    /** @param \Closure(): bool $done */
    private function until(SessionHost $host, \Closure $done): void
    {
        $met = false;
        $poll = Loop::addPeriodicTimer(0.01, static function () use ($host, $done, &$met): void {
            $host->pump();
            if ($done()) {
                $met = true;
                Loop::stop();
            }
        });
        $guard = Loop::addTimer(20.0, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($poll);
        Loop::cancelTimer($guard);
        self::assertTrue($met, 'it came to that; ' . self::text($host->history()));
    }
}
