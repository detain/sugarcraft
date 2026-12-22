<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Sessions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Isolation;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\AgentTranscriptTail;
use SugarCraft\Code\Agents\Live\SubAgentActivityBuffer;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\WorktreeManager;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Context\DelegatedOutputFence;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Background\BackgroundSessionRunner;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\AgentResume;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Workspace\GitRunner;

/**
 * Roadmap 4.3-2, the daemon half: a background `Task` session runs the roster
 * agent through `TaskTool` — the preset's grant, the step loop, the resume id —
 * rather than the one bare completion a `/bg` session makes, and never under a
 * wider permission mode than the session that started it.
 */
final class BackgroundAgentRunnerTest extends TestCase
{
    use HomeSandboxTrait;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/crush_bg_agent_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o700, true);
        $this->useHomeSandbox($this->dir . '/home');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        $this->removeTree($this->dir);
    }

    public function testTheDaemonRunsTheRosterAgentAndBuffersItsFencedReportAndResumeId(): void
    {
        $probe = self::probe('Grep', 'two matches');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Grep', ['pattern' => 'TODO'])], tokensUsed: 300, costUsd: 0.01),
            new CompleteResponse(content: 'found two TODOs', tokensUsed: 200, costUsd: 0.005),
        ]);

        $exit = $this->runner(['agent' => 'reviewer', 'description' => 'Find TODOs'])
            ->executeTask(EngineBackend::new($provider, 'm')->withoutHooks()->withTools([$probe]), null, $this->manager($probe, ['Grep']));

        $buffer = $this->buffer();
        $this->assertSame(0, $exit, $buffer);
        $this->assertCount(1, $probe->calls, 'a whole agentic run, not one completion');
        $this->assertStringContainsString(DelegatedOutputFence::wrap('found two TODOs'), $buffer);
        $this->assertMatchesRegularExpression('/\[sub-agent "reviewer" finished; .*"resume": "[0-9a-f]{16}"/', $buffer, 'the result names the id a later Task call continues it by');
        $this->assertMatchesRegularExpression('/^\[session:usage\] tokens=[1-9]\d* cost=0\.0\d+$/m', $buffer, 'what the run cost reaches the stats line');
        $this->assertStringEndsWith("[session:task:complete]\n", $buffer);
        $this->assertStringContainsString('You are reviewer.', serialize($provider->requests[0]->messages), 'the preset\'s own prompt');
    }

    /**
     * A run killed mid-step writes no closing usage record, so what its
     * finished steps cost must already be in the buffer while it works. The
     * figure rides the run's activity frames, which leave at most four times
     * a second: the first tool outlasts that interval, so by the time the
     * second step's tool runs the first step's spend has been written.
     */
    public function testWhatTheFinishedStepsCostIsBufferedWhileTheRunStillWorks(): void
    {
        $probe = self::probe('Grep', 'two matches');
        $seen = [];
        $now = 0.0;
        $probe->during = function () use (&$seen, &$now): void {
            $seen[] = $this->buffer();
            // The tool outlasts the flush interval, without a wall-clock wait.
            $now += SubAgentActivityBuffer::FLUSH_INTERVAL_SECONDS + 0.05;
        };
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Grep', ['pattern' => 'TODO'])], tokensUsed: 300, costUsd: 0.01),
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c2', 'Grep', ['pattern' => 'FIXME'])], tokensUsed: 200, costUsd: 0.005),
            new CompleteResponse(content: 'found two TODOs', tokensUsed: 100, costUsd: 0.001),
        ]);

        $this->runner(['agent' => 'reviewer', 'description' => 'Find TODOs'], activityClock: static function () use (&$now): float {
            return $now;
        })
            ->executeTask(EngineBackend::new($provider, 'm')->withoutHooks()->withTools([$probe]), null, $this->manager($probe, ['Grep']));

        $this->assertCount(2, $seen, 'both tools ran');
        $this->assertMatchesRegularExpression('/^\[session:usage\] tokens=[1-9]\d* cost=0\.0\d+$/m', $seen[1], 'the finished step\'s spend, before the run ends');
        $this->assertStringNotContainsString('[session:task:complete]', $seen[1]);
    }

    /** The record's contract says what the test above pins: a figure per billed step, not one write at the end. */
    public function testTheUsageRecordsContractNamesTheProvisionalFigures(): void
    {
        $doc = (string) (new \ReflectionClassConstant(BackgroundSessionRunner::class, 'USAGE_RECORD'))->getDocComment();

        $this->assertStringNotContainsString('written once', $doc);
        $this->assertStringContainsString('after' . "\n     * " . 'each billed step as a provisional figure', $doc);
        $this->assertStringContainsString('the closing' . "\n     * " . 'figure, before the completion record', $doc);
    }

    /** A `/bg` session is an agent of its own: what it does can be followed and the user can talk to it ({@see \SugarCraft\Code\Background\SessionTranscript}). */
    public function testABgSessionKeepsATranscriptAndReadsTheUsersMessages(): void
    {
        $session = 'sess_20261004120000_abcdef01';
        $log = SubAgentTranscriptLog::forRun($session, AgentRunCards::MAIN);
        // The test home outlives a run of the suite.
        @unlink($log->path());
        $inbox = AgentInbox::forSession($session);
        self::assertNotNull($inbox);
        $probe = self::probe('Grep', 'two matches');
        $probe->during = static function () use ($inbox): void {
            $inbox->send(AgentRunCards::MAIN, AgentMessage::fromUser('and the tests too'));
        };
        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'Looking.', toolCalls: [new ToolCall('c1', 'Grep', ['pattern' => 'TODO'])]),
            new CompleteResponse(content: 'found two TODOs'),
        ]);

        $exit = $this->runner([])->executeTask(EngineBackend::new($provider, 'm')->withoutHooks()->withTools([$probe]));

        $this->assertSame(0, $exit, $this->buffer());
        $this->assertStringContainsString('<user-message via="agent-view">', serialize($provider->requests[1]->messages), 'read at its next step, as the user\'s');
        $items = array_map(static fn (array $item): string => $item['t'] . ':' . ($item['text'] ?? $item['tool'] ?? $item['outcome']), AgentTranscriptTail::readAll($log->path()));
        $this->assertSame([
            'user:look for TODOs in src/', 'assistant:Looking.', 'tool_call:Grep', 'tool_result:Grep',
            'inbox:and the tests too', 'assistant:found two TODOs', 'status:complete',
        ], $items);
    }

    /** Sent while the last step was already running: the sender may be gone by the time the result is read. */
    #[\PHPUnit\Framework\Attributes\DataProvider('kindsOfRun')]
    public function testAMessageTheRunEndedBeforeReadingIsCountedInItsResult(bool $delegated): void
    {
        $session = 'sess_20261004120000_' . bin2hex(random_bytes(4));
        $inbox = AgentInbox::forSession($session);
        self::assertNotNull($inbox);
        $provider = new ScriptedProvider([static function () use ($inbox, $session): CompleteResponse {
            // A delegated run has an id of its own, which its log is named by.
            [$log] = glob(SubAgentTranscriptLog::defaultRoot() . '/' . $session . '/*.jsonl') ?: [''];
            $inbox->send(basename($log, '.jsonl'), AgentMessage::fromUser('and the tests too'));

            return new CompleteResponse(content: 'done');
        }]);
        $probe = self::probe('Grep', 'x');

        $exit = $this->runner($delegated ? ['agent' => 'reviewer', 'description' => 'Find TODOs'] : [], session: $session)
            ->executeTask(EngineBackend::new($provider, 'm')->withoutHooks()->withTools([$probe]), null, $delegated ? $this->manager($probe, ['Grep']) : null);

        $this->assertSame(0, $exit, $this->buffer());
        $this->assertStringContainsString("[session:unread] messages=1\n", $this->buffer());
        $this->assertStringEndsWith("[session:task:complete]\n", $this->buffer());
    }

    /** @return iterable<string, array{bool}> */
    public static function kindsOfRun(): iterable
    {
        yield 'a background prompt' => [false];
        yield 'a background agent' => [true];
    }

    /** What the finished background run left is what a follow-up from its parent conversation continues. */
    public function testTheUserCanContinueAFinishedBackgroundRun(): void
    {
        // Its own scope: the test home outlives a run of the suite.
        $scope = 'conversation-' . bin2hex(random_bytes(4));
        $probe = self::probe('Grep', 'two matches');
        $manager = $this->manager($probe, ['Grep']);
        $this->runner(['agent' => 'reviewer', 'description' => 'Find TODOs', 'scope' => $scope])
            ->executeTask(EngineBackend::new(new ScriptedProvider([new CompleteResponse(content: 'found two TODOs')]), 'm')->withoutHooks()->withTools([$probe]), null, $manager);
        $card = AgentRunCards::runs($scope)[0] ?? null;
        self::assertNotNull($card);
        self::assertSame('sess_20261004120000_abcdef01', $card['background']);
        self::assertTrue(SubAgentTranscriptLog::isLogPath($card['log']));

        $provider = new ScriptedProvider([new CompleteResponse(content: 'and one FIXME')]);
        $frames = [];
        $result = null;
        AgentResume::new(EngineBackend::new($provider, 'm')->withoutHooks()->withTools([$probe, new TaskTool($manager)])->withSessionId($scope))
            ->withoutFork()
            ->run('reviewer', $card['resumeId'], 'any FIXMEs?', 'Find TODOs', static function (SubAgentActivity $frame) use (&$frames): void {
                $frames[] = $frame;
            })
            ->then(static function (ToolResult $settled) use (&$result): void {
                $result = $settled;
            });

        self::assertFalse($result?->isError() ?? true, (string) $result?->content());
        $asked = serialize($provider->requests[0]->messages);
        self::assertStringContainsString('found two TODOs', $asked, 'the conversation goes on');
        self::assertStringContainsString('any FIXMEs?', $asked);
        self::assertSame($card['log'], $frames[0]->transcriptLog, 'in the same transcript');
    }

    public function testARefusedDelegationSettlesFailedWithItsReason(): void
    {
        $exit = $this->runner(['agent' => 'ghost'])
            ->executeTask(EngineBackend::new(new ScriptedProvider([]), 'm')->withoutHooks(), null, $this->manager(self::probe('Grep', ''), ['Grep']));

        $this->assertSame(1, $exit);
        $this->assertMatchesRegularExpression('/^\[session:task:failed\] agent "ghost" is not in the session roster/m', $this->buffer());
    }

    /**
     * Roadmap 4.1-1, relaxed: a model the session's provider cannot serve —
     * here a Claude Code tier name on a non-Claude session — does not fail
     * the background run; it runs on the session's model and the buffered
     * result (what the parent conversation reads) says so.
     */
    public function testAModelTheProviderCannotServeRunsOnTheSessionModelWithANote(): void
    {
        $probe = self::probe('Grep', '');
        $provider = new ScriptedProvider([new CompleteResponse(content: 'found nothing')]);

        $exit = $this->runner(['agent' => 'reviewer', 'model' => 'sonnet'])
            ->executeTask(EngineBackend::new($provider, 'Qwen/Qwen3.8-Flash-Next')->withoutHooks()->withTools([$probe]), null, $this->manager($probe, ['Grep']));

        $buffer = $this->buffer();
        $this->assertSame(0, $exit, $buffer);
        $this->assertSame('Qwen/Qwen3.8-Flash-Next', $provider->requests[0]->model);
        $this->assertStringContainsString('[model: Qwen/Qwen3.8-Flash-Next (this Task call asked for "sonnet", a Claude Code tier name', $buffer);
        $this->assertStringEndsWith("[session:task:complete]\n", $buffer);
    }

    /**
     * The daemon's gate is the headless launch's (`bypass-permissions` by
     * default) and the agent's own mode does not narrow it here, so the only
     * thing that can stop the write is the delegating session's mode.
     */
    public function testTheSessionsStricterPermissionModeGovernsTheDaemon(): void
    {
        foreach (['plan' => 0, '' => 1] as $sessionMode => $writes) {
            $write = self::probe('Write', 'wrote it');
            $provider = new ScriptedProvider([
                new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Write', ['file_path' => 'x.txt', 'content' => 'x'])]),
                new CompleteResponse(content: 'done'),
            ]);
            $backend = EngineBackend::new($provider, 'm')
                ->withTools([$write])
                ->withRoot($this->dir)
                ->withPermissionGate(new PermissionGate(PermissionMode::BypassPermissions));
            $delegation = $sessionMode === '' ? ['agent' => 'writer'] : ['agent' => 'writer', 'permissionMode' => $sessionMode];

            $exit = $this->runner($delegation)->executeTask($backend, null, $this->manager($write, ['Write'], PermissionMode::BypassPermissions));

            $this->assertSame(0, $exit, $this->buffer());
            $this->assertCount($writes, $write->calls, $sessionMode === ''
                ? 'with no session mode passed the daemon\'s own gate decides (control)'
                : 'a `plan` session\'s background agent cannot write, whatever the daemon\'s own mode');
            @unlink($this->dir . '/session.buffer');
        }

        // The amendment (owner ruling 2026-10-06): the direction flips only
        // for bypass — a bypass session widens a stricter daemon's gate, with
        // the daemon's own rules riding the new gate.
        $write = self::probe('Write', 'wrote it');
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Write', ['file_path' => 'x.txt', 'content' => 'x'])]),
            new CompleteResponse(content: 'done'),
        ]);
        $backend = EngineBackend::new($provider, 'm')
            ->withTools([$write])
            ->withRoot($this->dir)
            ->withPermissionGate(new PermissionGate(PermissionMode::Default));

        $exit = $this->runner(['agent' => 'writer', 'permissionMode' => 'bypass-permissions'])
            ->executeTask($backend, null, $this->manager($write, ['Write'], PermissionMode::Default));

        $this->assertSame(0, $exit, $this->buffer());
        $this->assertCount(1, $write->calls, 'a bypass session\'s background agent inherits bypass');
        @unlink($this->dir . '/session.buffer');
    }

    /**
     * Roadmap 4.9 in the daemon: a background `Task` for an
     * `isolation: worktree` preset gets a git worktree of the daemon's working
     * tree, as the launch's own `Task` does — not a refusal for want of a
     * worktree manager. Needs a real `git`.
     */
    public function testAnIsolatedPresetRunsInAWorktreeOfTheDaemonsCheckout(): void
    {
        if (!GitRunner::available()) {
            self::markTestSkipped('needs a git executable');
        }
        $saved = [];
        foreach (['CANDY_CODE_WORKTREES_DIR', 'CANDY_CODE_WORKTREES_DIR'] as $name) {
            $saved[$name] = getenv($name);
            putenv($name);
        }
        try {
            $repo = $this->dir . '/repo';
            mkdir($repo, 0o700, true);
            $git = GitRunner::new($repo);
            self::assertTrue($git->run('init', '-q', '-b', 'main')['ok']);
            file_put_contents($repo . '/a.txt', "one\n");
            self::assertTrue($git->run('add', 'a.txt')['ok']);
            self::assertTrue($git->run('-c', 'user.name=t', '-c', 'user.email=t@t', 'commit', '-q', '-m', 'initial')['ok']);

            $probe = self::probe('Grep', 'two matches');
            $provider = new ScriptedProvider([
                new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'Grep', ['pattern' => 'TODO'])]),
                new CompleteResponse(content: 'found two TODOs'),
            ]);
            $agents = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [$probe], toolUniverse: [$probe]);
            $agents->register(RosterAgent::named('isolated', ['Grep'], maxTurns: 5, isolation: Isolation::Worktree));

            $exit = $this->runner(['agent' => 'isolated'], $repo)
                ->executeTask(EngineBackend::new($provider, 'm')->withoutHooks()->withRoot($repo)->withTools([$probe]), null, $agents);

            $buffer = $this->buffer();
            $this->assertStringNotContainsString('no worktree manager', $buffer);
            $this->assertSame(0, $exit, $buffer);
            $this->assertCount(1, $probe->calls, 'the isolated run did its work');
            $this->assertStringContainsString(DelegatedOutputFence::wrap('found two TODOs'), $buffer);
            $this->assertDirectoryExists($repo . '/.candy-code/worktrees', 'its tree was made under the daemon\'s checkout');
            $this->assertSame([], WorktreeManager::new($repo)->listWorktrees(), 'and removed with the run, which left no work');
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    public function testABackendWithNoEngineFailsNamingWhy(): void
    {
        $exit = $this->runner(['agent' => 'reviewer'])->executeTask(new EchoBackend(), null, $this->manager(self::probe('Grep', ''), ['Grep']));

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('needs the engine backend', $this->buffer());
    }

    public function testTheSpawnConfigCarriesTheDelegationAndOnlyStrings(): void
    {
        $code = (new BackgroundSupervisor(tempRoot: $this->dir))->buildSessionDaemonCode(
            '/s.sock', '/b.buffer', '/t.token', 'sess_1', 'task', $this->dir, '', '', 60,
            delegation: ['agent' => 'reviewer', 'resume' => 'abc'],
        );
        $this->assertStringContainsString('"delegation":{"agent":"reviewer","resume":"abc"}', $code);

        $runner = BackgroundSessionRunner::fromConfig([
            'sessionId' => 'sess_1',
            'bufferPath' => '/b',
            'socketPath' => '/s',
            'delegation' => ['agent' => 'reviewer', 'model' => ['x'], 'scope' => 'sess-a', 'junk' => 'y'],
        ]);
        $this->assertSame(['agent' => 'reviewer', 'scope' => 'sess-a'], $runner->delegation);
        $this->assertSame([], BackgroundSessionRunner::fromConfig(['delegation' => ['model' => 'm']])->delegation, 'no agent, no delegation');
        $this->assertSame([], BackgroundSessionRunner::fromConfig([])->delegation);
    }

    // ── harness ─────────────────────────────────────────────────────────

    /** @param array<string, string> $delegation */
    private function runner(array $delegation, ?string $workingDirectory = null, ?\Closure $activityClock = null, string $session = 'sess_20261004120000_abcdef01'): BackgroundSessionRunner
    {
        return new BackgroundSessionRunner(
            sessionId: $session,
            socketPath: $this->dir . '/s.sock',
            bufferPath: $this->dir . '/session.buffer',
            task: 'look for TODOs in src/',
            workingDirectory: $workingDirectory ?? $this->dir,
            delegation: $delegation,
            activityClock: $activityClock,
        );
    }

    /** @param list<string> $grant */
    private function manager(Tool $tool, array $grant, ?PermissionMode $writerMode = null): AgentManager
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [$tool], toolUniverse: [$tool]);
        $manager->register(RosterAgent::named('reviewer', $grant, maxTurns: 5));
        if ($writerMode !== null) {
            $manager->register(new Agent(
                name: 'writer',
                description: 'test agent writer',
                prompt: 'You are writer.',
                model: 'test-model',
                provider: 'test',
                tools: $grant,
                skillNames: [],
                hooks: [],
                isActive: true,
                permissionMode: $writerMode,
                maxTurns: 5,
                inheritsModel: true,
            ));
        }

        return $manager;
    }

    private function buffer(): string
    {
        return (string) @file_get_contents($this->dir . '/session.buffer');
    }

    /**
     * @return Tool&object{calls: list<array<string, mixed>>, during: ?\Closure}
     */
    private static function probe(string $name, string $output): Tool
    {
        return new class ($name, $output) implements Tool {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            /** Run while the call executes, to look at the run from inside a step. */
            public ?\Closure $during = null;

            public function __construct(private string $name, private string $output)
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
                if ($this->during !== null) {
                    ($this->during)();
                }

                return new ToolResult(toolCallId: $id, content: $this->output);
            }
        };
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);

            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }
}
