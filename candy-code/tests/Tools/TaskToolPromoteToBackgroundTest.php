<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentTranscriptTail;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Agents\Live\ForegroundDetach;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\EmbeddingsRequest;
use SugarCraft\Code\Providers\EmbeddingsResponse;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Sessions\StoppableDaemonFixtureTrait;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * Roadmap P-E3: `Ctrl+X b` in the Agent View sends a `background` control to
 * a running foreground run. The run stops at its next tool or step, saved,
 * and a background session continues the same conversation (4.3-2's
 * BackgroundSupervisor handoff), so its Task call returns at once with the
 * session's id and the parent turn goes on; the foreground leg ends with a
 * `backgrounded` finished frame naming the session.
 *
 * The daemons here run with `CANDY_CODE_BACKEND_CMD` set, which hands them a
 * command backend: a background agent needs the engine, so each settles
 * Failed at once — the spawn is real, and no provider runs anywhere.
 */
final class TaskToolPromoteToBackgroundTest extends TestCase
{
    use StoppableDaemonFixtureTrait;
    use \SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;

    /** Scratch temp root for the supervisors. SHORT: socket paths must fit 108 bytes. */
    private string $root = '';

    private string $storeDir = '';

    private string $session = '';

    /** @var list<SubAgentActivity> */
    private array $frames = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['proc_open', 'pcntl_fork', 'posix_setsid', 'posix_getuid', 'stream_socket_server'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("{$fn}() unavailable");
            }
        }

        $this->root = sys_get_temp_dir() . '/tp' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o700);
        $this->storeDir = $this->root . '/suspended';
        $this->session = 'promote-' . bin2hex(random_bytes(5));
        $this->setUpDaemonFixture();
        putenv('CANDY_CODE_BACKEND_CMD=cat >/dev/null; printf not-an-engine');
    }

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
        $this->tearDownDaemonFixture();
        $this->removeTree($this->root);

        parent::tearDown();
    }

    public function testTheRunHandsItselfToABackgroundSessionAndTheCallReturnsAtOnce(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'probe', [])]),
            new CompleteResponse(content: 'never reached in the foreground'),
        ]);
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        // The user presses Ctrl+X b while the run's tool is working.
        $probe = $this->probe(fn (): mixed => $this->inbox()->control($this->runId(), AgentInbox::BACKGROUND_VERB));

        $result = $this->task($provider, $probe, $supervisor)->execute($this->call());

        $this->assertFalse($result->isError(), $result->content());
        $this->assertMatchesRegularExpression(
            '/\A\{"backgrounded":"(sess_\d{14}_[0-9a-f]{8})","agent_id":"\1","status":"running","background":true\}\n\n/',
            $result->content(),
        );
        $this->assertStringContainsString('The user moved this sub-agent to the background after 1 step', $result->content());
        $this->assertStringContainsString('DO NOT sleep or poll', $result->content());
        $this->assertCount(1, $provider->requests, 'the foreground went no further: its next step is the session\'s');

        preg_match('/"agent_id":"([^"]+)"/', $result->content(), $m);
        $id = $m[1];
        $session = $supervisor->getSession($id);
        $this->assertNotNull($session, 'the session was spawned');
        $this->assertSame('look (@coder)', $session->name);
        $this->assertStringContainsString('moved this run to the background', $session->task, 'it is told why it picks up mid-run');
        $this->trackDaemon(json_decode((string) file_get_contents($this->indexDir() . '/' . $id . '.json'), true));

        // The foreground leg's finished frame: backgrounded, naming the
        // session, with the id the session resumes.
        $finished = $this->finished();
        $this->assertSame(SubAgentActivity::OUTCOME_BACKGROUNDED, $finished->outcome);
        $this->assertStringContainsString('goes on as background session ' . $id, $finished->tail);
        $this->assertNotNull($finished->resumeId);

        // What the session resumes is the run so far.
        $saved = (new SuspendedDelegations($this->storeDir))->load((string) $finished->resumeId);
        $this->assertNotNull($saved);
        $this->assertSame('coder', $saved['agent']);
        $this->assertNotSame([], $saved['transcript']);
        // Asked mid-tool, the run let the tool finish: its result is part of
        // what the session continues from, not work to redo.
        $this->assertStringContainsString('probed', serialize($saved['transcript']));
    }

    public function testADetachWhileTheReplyStreamsAbandonsItAtTheNextChunk(): void
    {
        $chunks = ['partial one ', 'partial two ', 'partial three ', 'partial four '];
        $provider = $this->streamingProvider(
            $chunks,
            fn (): mixed => $this->inbox()->control($this->runId(), AgentInbox::BACKGROUND_VERB),
        );
        $probeRuns = 0;
        $probe = $this->probe(static function () use (&$probeRuns): void {
            $probeRuns++;
        });
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        // Each read of the clock is a second later, so the run's quarter-second
        // control probe is never throttled: the abort window is one chunk.
        $now = 0.0;
        $task = $this->task($provider, $probe, $supervisor)->withActivityClock(static function () use (&$now): float {
            return $now += 1.0;
        });

        $result = $task->execute($this->call());

        $this->assertFalse($result->isError(), $result->content());
        $this->assertMatchesRegularExpression('/\A\{"backgrounded":"(sess_\d{14}_[0-9a-f]{8})","agent_id":"\1"/', $result->content());
        $this->assertStringContainsString('after 0 steps', $result->content());
        $this->assertSame(1, $provider->afterAsk, 'the reply was abandoned at the first chunk after the detach');
        $this->assertSame(0, $probeRuns, 'the abandoned reply\'s tool call never ran');
        $this->assertCount(1, $provider->requests);

        preg_match('/"backgrounded":"([^"]+)"/', $result->content(), $m);
        $this->trackDaemon(json_decode((string) file_get_contents($this->indexDir() . '/' . $m[1] . '.json'), true));

        // The partial reply is persisted nowhere: the session asks for it
        // again, so keeping it would put it in the conversation twice.
        $finished = $this->finished();
        $this->assertSame(SubAgentActivity::OUTCOME_BACKGROUNDED, $finished->outcome);
        $saved = (new SuspendedDelegations($this->storeDir))->load((string) $finished->resumeId);
        $this->assertNotNull($saved);
        $this->assertStringNotContainsString('partial', serialize($saved['transcript']));
        $log = SubAgentTranscriptLog::forRun($this->session, $this->runId());
        $this->assertStringNotContainsString('partial', (string) @file_get_contents($log->path()));
    }

    public function testTheMovedRunsAffinitySeedReachesTheSessionThatContinuesIt(): void
    {
        $provider = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $probe = $this->probe(static fn (): null => null);

        $this->task($provider, $probe, null)->execute($this->call());
        $this->assertSame(TaskTool::subAgentAffinityKey($this->session, $this->runId()), $provider->requests[0]->affinitySeed(), 'a new run derives its own');

        $moved = new ScriptedProvider([new CompleteResponse(content: 'done')]);
        $this->task($moved, $probe, null)->withAffinityKey("parent\0run_1")->execute($this->call());
        $this->assertSame("parent\0run_1", $moved->requests[0]->affinitySeed(), 'a continued run sends the seed it was given');

        // The seed rides the daemon's delegation block, through its argv JSON.
        $from = new \ReflectionMethod(\SugarCraft\Code\Background\BackgroundSessionRunner::class, 'delegationFrom');
        $delegation = json_decode((string) json_encode(['agent' => 'coder', 'affinity' => "parent\0run_1"]), true);
        $this->assertSame("parent\0run_1", $from->invoke(null, $delegation)['affinity'] ?? null);
    }

    public function testCancellingTheTurnAfterADetachLeavesTheSessionRunningAndItSettlesOnce(): void
    {
        AgentInbox::launchKey(); // minted here, before the fork, as the host does
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'probe', [])]),
            new CompleteResponse(content: 'never reached in the foreground'),
        ]);
        $started = $this->fixtureHome . '/started';
        $go = $this->fixtureHome . '/go';
        $out = $this->fixtureHome . '/result.json';
        $task = $this->task($provider, $this->probe(static function () use ($started, $go): void {
            touch($started);
            self::waitFor(static fn (): bool => is_file($go));
        }), $supervisor);

        // The turn child: the run works in a process forked from the host.
        $child = $this->forkTracked();
        if ($child === 0) {
            $result = $task->execute($this->call());
            file_put_contents($out, (string) json_encode(['error' => $result->isError(), 'content' => $result->content()]));
            // The turn goes on with other work until it is cancelled.
            self::waitFor(static fn (): bool => false);
            \SugarCraft\Code\Support\ForkedChild::exitNow();
        }

        $this->assertTrue(self::waitFor(static fn (): bool => is_file($started)), 'fixture: the run reached its tool');
        // The host's detach, while the tool works.
        $asked = ForegroundDetach::forSession($this->session)->detachAll();
        $this->assertCount(1, $asked, 'the one foreground run was asked');
        touch($go);

        $this->assertTrue(self::waitFor(static fn (): bool => is_file($out) && filesize($out) > 0), 'the call returned while the turn still runs');
        $result = json_decode((string) file_get_contents($out), true);
        $this->assertFalse($result['error'], $result['content']);
        $this->assertSame(1, preg_match('/\A\{"backgrounded":"([^"]+)"/', $result['content'], $m), $result['content']);
        $id = $m[1];
        $record = json_decode((string) file_get_contents($this->indexDir() . '/' . $id . '.json'), true);
        $this->trackDaemon($record);
        $this->assertTrue($record['handoff']);

        // Cancel the turn the way the host does: kill its whole tree. The
        // session is not in that tree, so the kill cannot reach it.
        if (\SugarCraft\Code\Support\ProcessTree::available()) {
            $this->assertNotContains((int) $record['pid'], \SugarCraft\Code\Support\ProcessTree::descendants($child));
        }
        \SugarCraft\Code\Support\ProcessContainment::killTree($child);
        pcntl_waitpid($child, $status);

        // The host adopts it once and it settles once, on its own outcome.
        $host = new BackgroundSupervisor(tempRoot: $this->root);
        $this->assertTrue($host->hasActiveSessions());
        $this->assertSame([], (new BackgroundSupervisor(tempRoot: $this->root))->adoptHandedOff(), 'adopted once');
        self::waitFor(static function () use ($host, $id): bool {
            $host->tick();

            return !($host->getSession($id)?->isActive() ?? false);
        });
        $settled = $host->getSession($id);
        $this->assertSame(\SugarCraft\Code\Background\BackgroundSessionStatus::Failed, $settled?->status);
        $this->assertStringContainsString('needs the engine backend', (string) $settled->error, 'it ran to its own end, not killed');
    }

    public function testWithoutADetachCancellingTheTurnStillEndsTheRun(): void
    {
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'probe', [])]),
            new CompleteResponse(content: 'never reached'),
        ]);
        $started = $this->fixtureHome . '/started';
        $task = $this->task($provider, $this->probe(static function () use ($started): void {
            touch($started);
            // Busy until the turn is cancelled.
            self::waitFor(static fn (): bool => false);
        }), $supervisor);

        $child = $this->forkTracked();
        if ($child === 0) {
            $task->execute($this->call());
            \SugarCraft\Code\Support\ForkedChild::exitNow();
        }
        $this->assertTrue(self::waitFor(static fn (): bool => is_file($started)), 'fixture: the run reached its tool');
        $cards = \SugarCraft\Code\Agents\Live\AgentRunCards::runs($this->session);
        $this->assertCount(1, $cards);
        $this->assertSame(\SugarCraft\Code\Agents\Live\AgentRunCards::STATUS_RUNNING, \SugarCraft\Code\Agents\Live\AgentRunCards::statusOf($cards[0]));

        \SugarCraft\Code\Support\ProcessContainment::killTree($child);
        pcntl_waitpid($child, $status);

        $this->assertSame(
            \SugarCraft\Code\Agents\Live\AgentRunCards::STATUS_LOST,
            \SugarCraft\Code\Agents\Live\AgentRunCards::statusOf(\SugarCraft\Code\Agents\Live\AgentRunCards::runs($this->session)[0]),
            'the run died with the turn',
        );
        $this->assertSame([], glob($this->indexDir() . '/*.json') ?: [], 'and nothing went on in the background');
        $this->assertSame([], ForegroundDetach::forSession($this->session)->detachAll(), 'a dead run is not asked');
    }

    public function testARunThatCannotGoToTheBackgroundSaysSoAndKeepsRunning(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'probe', [])]),
            new CompleteResponse(content: 'finished here'),
        ]);
        $probe = $this->probe(fn (): mixed => $this->inbox()->control($this->runId(), AgentInbox::BACKGROUND_VERB));

        // No supervisor bound: this launch starts no background sessions.
        $result = $this->task($provider, $probe, null)->execute($this->call());

        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringContainsString('finished here', $result->content());
        $this->assertSame(SubAgentActivity::OUTCOME_COMPLETE, $this->finished()->outcome);
        $this->assertContains('stayed in the foreground', $this->loggedStatuses());
    }

    public function testASessionThatCannotStartLeavesTheRunStoppedAndResumable(): void
    {
        $provider = new ScriptedProvider([
            new CompleteResponse(content: '', toolCalls: [new ToolCall('c1', 'probe', [])]),
            new CompleteResponse(content: 'never reached'),
        ]);
        // A temp root that is a FILE: no private IPC directory can go there.
        $blocked = $this->root . '/blocked';
        file_put_contents($blocked, '');
        $probe = $this->probe(fn (): mixed => $this->inbox()->control($this->runId(), AgentInbox::BACKGROUND_VERB));

        $result = $this->task($provider, $probe, new BackgroundSupervisor(tempRoot: $blocked))->execute($this->call());

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('was stopped to move it to the background, but no background session could be started', $result->content());
        $this->assertMatchesRegularExpression('/"resume": "[0-9a-f]{16}"/', $result->content(), 'it stays resumable');
        $this->assertSame(SubAgentActivity::OUTCOME_CANCELLED, $this->finished()->outcome);
    }

    // ── harness ─────────────────────────────────────────────────────────

    /** Poll $done for up to 20 s, a 20 ms tick; whether it came true. */
    private static function waitFor(\Closure $done): bool
    {
        $deadline = microtime(true) + 20.0;
        while (!$done()) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(20_000);
        }

        return true;
    }

    /**
     * A streaming provider whose first reply sends $chunks one by one, the
     * last carrying a `probe` call, and runs $ask after the first chunk is
     * taken. Its `afterAsk` counts the chunks taken after that.
     *
     * @param list<string> $chunks
     */
    private function streamingProvider(array $chunks, \Closure $ask): ProviderInterface
    {
        return new class ($chunks, $ask) implements ProviderInterface {
            /** @var list<CompleteRequest> */
            public array $requests = [];

            public ?int $afterAsk = null;

            /** @param list<string> $chunks */
            public function __construct(private array $chunks, private \Closure $ask)
            {
            }

            public function name(): string
            {
                return 'streaming';
            }

            public function supportsStreaming(): bool
            {
                return true;
            }

            public function supportsFunctionCalling(): bool
            {
                return true;
            }

            public function supportsDocuments(): bool
            {
                return false;
            }

            public function supportsVision(): bool
            {
                return false;
            }

            public function supportsJsonSchema(): bool
            {
                return false;
            }

            public function contextWindow(): int
            {
                return 100000;
            }

            public function costPer1kTokens(string $model, string $direction): float
            {
                return 0.0;
            }

            public function complete(CompleteRequest $request): CompleteResponse
            {
                $this->requests[] = $request;

                return new CompleteResponse(content: 'batch');
            }

            public function completeStream(CompleteRequest $request): \Generator
            {
                $this->requests[] = $request;
                $last = \count($this->chunks) - 1;
                foreach ($this->chunks as $i => $text) {
                    if ($i === 1) {
                        ($this->ask)();
                        $this->afterAsk = 0;
                    }
                    if ($this->afterAsk !== null) {
                        $this->afterAsk++;
                    }
                    yield new CompleteResponse(content: $text, toolCalls: $i === $last ? [new ToolCall('c1', 'probe', [])] : null);
                }
            }

            public function embeddings(EmbeddingsRequest $request): EmbeddingsResponse
            {
                return new EmbeddingsResponse([]);
            }
        };
    }

    private function runId(): string
    {
        $this->assertNotSame([], $this->frames, 'fixture: the run has started');

        return $this->frames[0]->id;
    }

    private function finished(): SubAgentActivity
    {
        $finished = array_values(array_filter(
            $this->frames,
            static fn (SubAgentActivity $frame): bool => $frame->op === SubAgentActivity::OP_FINISHED,
        ));
        $this->assertCount(1, $finished, 'one finished frame');

        return $finished[0];
    }

    private function inbox(): AgentInbox
    {
        $inbox = AgentInbox::forSession($this->session);
        $this->assertNotNull($inbox);

        return $inbox;
    }

    /**
     * @return list<string> the outcomes of the run's logged status items
     */
    private function loggedStatuses(): array
    {
        $log = SubAgentTranscriptLog::forRun($this->session, $this->runId());
        if (!is_file($log->path())) {
            return [];
        }
        $items = AgentTranscriptTail::of($log->path())->next()[0];

        return array_values(array_map(
            static fn (array $item): string => (string) ($item['outcome'] ?? ''),
            array_filter($items, static fn (array $item): bool => $item['t'] === SubAgentTranscriptLog::T_STATUS),
        ));
    }

    private function task(ProviderInterface $provider, Tool $probe, ?BackgroundSupervisor $supervisor): TaskTool
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [$probe], toolUniverse: [$probe]);
        $manager->register(RosterAgent::named('coder', ['probe'], maxTurns: 5));
        $task = (new TaskTool($manager, suspended: new SuspendedDelegations($this->storeDir)))->withEngine(
            EngineBackend::new($provider, 'm')->withoutHooks()->withTools([$probe])->withSessionId($this->session),
            null,
            function (SubAgentActivity $activity): void {
                $this->frames[] = $activity;
            },
        );

        return $supervisor === null ? $task : $task->withBackgroundSupervisor($supervisor, $this->fixtureHome);
    }

    /**
     * @return array<string, string>
     */
    private function call(): array
    {
        return ['id' => 'call_1', 'agent' => 'coder', 'prompt' => 'look around', 'description' => 'look'];
    }

    /** @param array<string, mixed> $record */
    private function trackDaemon(array $record): void
    {
        $this->fixtureDaemons[] = ['pid' => (int) $record['pid'], 'startTime' => $record['startTime'] ?? null];
        foreach (['socketPath', 'bufferPath', 'tokenPath'] as $key) {
            $this->fixtureFiles[] = (string) $record[$key];
        }
        $this->fixtureFiles[] = $record['bufferPath'] . '.log';
    }

    private function indexDir(): string
    {
        return $this->root . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . posix_getuid() . BackgroundSupervisor::INDEX_DIR_SUFFIX;
    }

    /**
     * A tool that runs $during while the run is busy with it — the moment
     * the user acts.
     */
    private function probe(\Closure $during): Tool
    {
        return new class ($during) implements Tool {
            public function __construct(private \Closure $during)
            {
            }

            public function name(): string
            {
                return 'probe';
            }

            public function description(): string
            {
                return 'acts while it runs';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                ($this->during)();

                return new ToolResult(toolCallId: (string) ($args['id'] ?? ''), content: 'probed');
            }
        };
    }
}
