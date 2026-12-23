<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Sessions\StoppableDaemonFixtureTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;

/**
 * Roadmap 4.3-2: `Task(background: true)` — or an agent whose preset says
 * `background: true` — returns `{agent_id}` at once ("DO NOT sleep or poll")
 * and runs as a background session; the host adopts the session the turn's
 * forked child spawned on its next poll and settles it like any `/bg`.
 *
 * The daemons here run with `CANDY_CODE_BACKEND_CMD` set, which hands the
 * daemon a command backend rather than an engine: a background agent needs the
 * engine, so the session settles Failed at once naming why — the whole
 * spawn → handoff → adopt → reap round trip, with no provider anywhere.
 */
final class TaskToolBackgroundTest extends TestCase
{
    use StoppableDaemonFixtureTrait;
    use \SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;

    /** Scratch temp root for the supervisors. SHORT: socket paths must fit 108 bytes. */
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['proc_open', 'pcntl_fork', 'posix_setsid', 'posix_getuid', 'stream_socket_server'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("{$fn}() unavailable");
            }
        }

        $this->root = sys_get_temp_dir() . '/tb' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o700);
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

    public function testTheSchemaOffersBackground(): void
    {
        $schema = (new TaskTool())->inputSchema();

        $this->assertSame('boolean', $schema['properties']['background']['type'] ?? null);
        $this->assertStringContainsString('do NOT sleep or poll', $schema['properties']['background']['description']);
        $this->assertNotContains('background', $schema['required'], 'optional: the preset decides when the call does not');
        $this->assertStringContainsString('`background`', (new TaskTool())->description());
    }

    public function testABackgroundCallFromAForkedTurnReturnsItsIdAtOnceAndTheHostAdoptsIt(): void
    {
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $task = $this->task($supervisor);
        $out = $this->fixtureHome . '/result.json';

        // The turn child: the call runs in a process forked from the host.
        $pid = $this->forkTracked();
        if ($pid === 0) {
            $result = $task->execute(['id' => 'call_1', 'description' => 'Audit the parser', 'prompt' => 'audit src/Parser', 'agent' => 'coder', 'background' => true]);
            file_put_contents($out, (string) json_encode(['error' => $result->isError(), 'content' => $result->content()]));
            \SugarCraft\Code\Support\ForkedChild::exitNow();
        }
        pcntl_waitpid($pid, $status);

        $result = json_decode((string) file_get_contents($out), true);
        $this->assertFalse($result['error'], $result['content']);
        $this->assertMatchesRegularExpression('/\A\{"agent_id":"(sess_\d{14}_[0-9a-f]{8})","status":"running"\}\n\n/', $result['content']);
        $this->assertStringContainsString('DO NOT sleep or poll', $result['content']);
        preg_match('/"agent_id":"([^"]+)"/', $result['content'], $m);
        $id = $m[1];

        $record = json_decode((string) file_get_contents($this->indexDir() . '/' . $id . '.json'), true);
        $this->assertSame(getmypid(), $record['owner']['pid'], 'the session is the host\'s, not the turn child\'s');
        $this->assertTrue($record['handoff'], 'and marked for the host to adopt');
        $this->assertContains('agent:coder', $record['tags']);
        $this->assertContains('parent:conv-parent', $record['tags'], 'the conversation whose agent the result is for');
        $this->assertSame('Audit the parser (@coder)', $record['name']);
        $this->trackDaemon($record);

        // The host's own supervisor — a different instance — adopts it on its
        // next poll; a second poll does not adopt it twice.
        $host = new BackgroundSupervisor(tempRoot: $this->root);
        $this->assertTrue($host->hasActiveSessions(), 'the adopted session arms the host\'s background poll');
        $this->assertSame(BackgroundSessionStatus::Running, $host->getSession($id)?->status);
        $this->assertSame([], $host->adoptHandedOff());
        $this->assertSame([], (new BackgroundSupervisor(tempRoot: $this->root))->adoptHandedOff(), 'adopted once');

        $this->pollUntil(static function () use ($host, $id): bool {
            $host->tick();

            return !($host->getSession($id)?->isActive() ?? false);
        });

        $settled = $host->getSession($id);
        $this->assertSame(BackgroundSessionStatus::Failed, $settled?->status);
        $this->assertStringContainsString('needs the engine backend', (string) $settled->error);
        $this->assertStringContainsString("[Background session {$id} ('Audit the parser (@coder)') failed]", $settled->announcement());
    }

    /**
     * A background run the turn started, that the host adopted between polls
     * (its poll gate, hasActiveSessions(), is where a handed-off session
     * joins) and that settled before the host's next poll, is announced like
     * any other. The poll's tick settles it, so it is no longer active, and
     * the host never saw it running: it used to fall between the two lists
     * the poll reports from, and its result was lost. Mid-turn, the result
     * goes to the running turn's inbox, drained at its next step, once.
     */
    public function testARunThatSettledBeforeTheHostsFirstPollReachesTheRunningTurnOnce(): void
    {
        $host = new BackgroundSupervisor(tempRoot: $this->root);
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm')->withoutHooks()->withSessionId('bg-handoff-' . bin2hex(random_bytes(4)));
        $inbox = $engine->backgroundResultInbox();
        if ($inbox === null) {
            self::markTestSkipped('no owned home for the background result inbox');
        }
        $busy = new \SugarCraft\Code\Chat(
            history: [\SugarCraft\Code\Message::user('go')],
            backend: $engine,
            inFlight: true,
            generation: 1,
            liveToolEvents: new \ArrayObject(),
            backgroundSupervisor: $host,
        );

        try {
            $id = $this->spawnFromAForkedTurn(new BackgroundSupervisor(tempRoot: $this->root));

            // The Program's reconcile asks for the subscriptions after every
            // Msg; that is where the host adopts the handed-off session.
            $this->assertTrue($busy->subscriptions()?->has('code.background-poll') ?? false);
            $this->assertSame(BackgroundSessionStatus::Running, $host->getSession($id)?->status, 'adopted, not yet polled');
            $this->waitForTheDaemonToExit($id);

            [$polled, $cmd] = $busy->update(new \SugarCraft\Code\App\BackgroundTickMsg());

            $this->assertNull($cmd, 'nothing new starts while a turn runs');
            $this->assertSame(BackgroundSessionStatus::Failed, $host->getSession($id)?->status);
            $notices = array_map(static fn (\SugarCraft\Code\Message $m): string => $m->content, $polled->history);
            $this->assertContains("Background session {$id} ('Audit the parser (@coder)') is now failed.", $notices);
            [$entry] = $polled->queuedEntries();
            $this->assertNotNull($entry->backgroundResultId);
            $this->assertTrue($inbox->holds($entry->backgroundResultId), 'left for the running turn\'s next step');

            $rows = $inbox->drain(2);
            $this->assertCount(1, $rows);
            $this->assertStringContainsString("[Background session {$id} ('Audit the parser (@coder)') failed]", $rows[0]->content());

            [$again] = $polled->update(new \SugarCraft\Code\App\BackgroundTickMsg());
            $this->assertSame($polled->history, $again->history, 'announced once');
            $this->assertSame([], $inbox->drain(3));
            $this->assertFileDoesNotExist($this->indexDir() . '/' . $id . '.json', 'the inbox holds it now, so the index record is released');
        } finally {
            $this->removeTree($inbox->directory());
        }
    }

    /** The serve host's poll has the same gap: such a run still gets its `bg.completed`. */
    public function testTheHostReportsARunThatSettledBeforeItsFirstPoll(): void
    {
        $host = new BackgroundSupervisor(tempRoot: $this->root);
        $events = [];
        $background = \SugarCraft\Code\Host\BackgroundEvents::new($host, $this->fixtureHome, static function (string $type, array $payload) use (&$events): void {
            $events[] = [$type, $payload['bgId'] ?? $payload['id'] ?? null];
        });

        $id = $this->spawnFromAForkedTurn(new BackgroundSupervisor(tempRoot: $this->root));
        $this->assertTrue($host->hasActiveSessions(), 'adopted by the poll gate');
        $this->waitForTheDaemonToExit($id);

        $background->poll();
        $background->poll();

        $this->assertSame(['bg.started', 'bg.completed'], array_column($events, 0), 'reported settled, once');
        $this->assertSame('failed', $background->reported()[$id] ?? null);
        $this->assertFileDoesNotExist($this->indexDir() . '/' . $id . '.json', '`bg.completed` was the hand-off');
    }

    /**
     * A record handed off already settled (the turn child reaped the run
     * before the host adopted it) is adopted with its kept result, arms the
     * host's poll although nothing is active, and is reported once.
     */
    public function testAHandedOffRecordThatAlreadyHoldsItsResultIsReportedOnce(): void
    {
        $id = $this->spawnFromAForkedTurn(new BackgroundSupervisor(tempRoot: $this->root));
        $this->waitForTheDaemonToExit($id);
        $path = $this->indexDir() . '/' . $id . '.json';
        $record = json_decode((string) file_get_contents($path), true);
        $record[\SugarCraft\Code\Background\SettledRecord::KEY] = ['status' => 'completed', 'output' => 'KEPT-ANSWER', 'error' => null, 'tokens' => 7, 'cost' => 0.0, 'unpriced' => false, 'completedAt' => time()];
        file_put_contents($path, (string) json_encode($record));

        $host = new BackgroundSupervisor(tempRoot: $this->root);
        $events = [];
        $background = \SugarCraft\Code\Host\BackgroundEvents::new($host, $this->fixtureHome, static function (string $type, array $payload) use (&$events): void {
            $events[] = [$type, $payload['bgId'] ?? $payload['id'] ?? null];
        });
        $this->assertTrue($host->hasActiveSessions(), 'a settled adoption still arms the poll');
        $this->assertSame('KEPT-ANSWER', $host->getSession($id)?->output);

        $background->poll();
        $background->poll();

        $this->assertSame(['bg.started', 'bg.completed'], array_column($events, 0), 'reported settled, once');
        $this->assertSame('completed', $background->reported()[$id] ?? null);
        $this->assertFalse($host->hasActiveSessions(), 'and the poll disarms after');
        $this->assertFileDoesNotExist($path);
    }

    /**
     * A host that reaped a run and died before handing its result to the
     * agent leaves the result in the run's index record. The next launch of
     * the project adopts it settled and announces it, as a turn when idle;
     * that hand-off releases the record, so a third launch finds nothing.
     */
    public function testAResultReapedByAHostThatDiedIsDeliveredByTheNextLaunchOnce(): void
    {
        $out = $this->fixtureHome . '/dead-host.json';
        $pid = $this->forkTracked();
        if ($pid === 0) {
            // The host that dies: it spawns, reaps the settled run, and exits
            // before announcing anything.
            $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
            $result = $this->task($supervisor)->execute(['id' => 'c1', 'description' => 'Audit the parser', 'prompt' => 'audit src/Parser', 'agent' => 'coder', 'background' => true]);
            preg_match('/"agent_id":"([^"]+)"/', $result->content(), $m);
            $id = $m[1] ?? '';
            $this->pollUntil(static function () use ($supervisor, $id): bool {
                $supervisor->tick();

                return $supervisor->getSession($id)?->isSettled() ?? true;
            });
            file_put_contents($out, (string) json_encode(['id' => $id, 'status' => $supervisor->getSession($id)?->status->value]));
            \SugarCraft\Code\Support\ForkedChild::exitNow();
        }
        pcntl_waitpid($pid, $status);
        $dead = json_decode((string) file_get_contents($out), true);
        $id = (string) ($dead['id'] ?? '');
        $this->assertSame('failed', $dead['status'] ?? null, 'the dead host reaped it');
        $record = json_decode((string) file_get_contents($this->indexDir() . '/' . $id . '.json'), true);
        $this->assertSame('failed', $record[\SugarCraft\Code\Background\SettledRecord::KEY]['status'] ?? null, 'and its record kept the result');

        // The next launch, as Bootstrap::chat() builds it.
        $next = new BackgroundSupervisor(tempRoot: $this->root);
        $adopted = $next->reconnect($this->fixtureHome);
        $this->assertSame([$id], array_keys($adopted));
        $this->assertSame(BackgroundSessionStatus::Failed, $adopted[$id]->status);
        $this->assertStringContainsString('needs the engine backend', (string) $adopted[$id]->error);
        $chat = new \SugarCraft\Code\Chat(
            backend: new \SugarCraft\Code\Backend\EchoBackend(),
            backgroundSupervisor: $next,
            backgroundStatuses: [$id => BackgroundSupervisor::ADOPTED_STATUS],
        );

        [$announced] = $chat->update(new \SugarCraft\Code\App\BackgroundTickMsg());

        $this->assertTrue($announced->inFlight, 'an idle launch sends the result as a turn');
        $rows = array_values(array_filter(
            $announced->history,
            static fn (\SugarCraft\Code\Message $m): bool => $m->role === \SugarCraft\Code\Role::User && str_contains($m->content, "[Background session {$id} ('Audit the parser (@coder)') failed]"),
        ));
        $this->assertCount(1, $rows);
        $this->assertFileDoesNotExist($this->indexDir() . '/' . $id . '.json', 'the turn carrying it released the record');
        $this->assertSame([], (new BackgroundSupervisor(tempRoot: $this->root))->reconnect($this->fixtureHome), 'a third launch announces nothing again');
    }

    public function testAPresetThatSaysBackgroundRunsInTheBackgroundAndFalseOverridesIt(): void
    {
        $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
        $task = $this->task($supervisor, presetBackground: true, script: [new CompleteResponse(content: 'ran in the foreground')]);

        $background = $task->execute(['id' => 'c1', 'description' => 'd', 'prompt' => 'p', 'agent' => 'coder']);
        $this->assertFalse($background->isError(), $background->content());
        $this->assertStringStartsWith('{"agent_id":"sess_', $background->content(), 'the preset backgrounds it');
        preg_match('/"agent_id":"([^"]+)"/', $background->content(), $m);
        $this->assertNotNull($supervisor->getSession($m[1]), 'spawned in-process, held by the spawning supervisor');
        $this->trackDaemon(json_decode((string) file_get_contents($this->indexDir() . '/' . $m[1] . '.json'), true));

        $foreground = $task->execute(['id' => 'c2', 'description' => 'd', 'prompt' => 'p', 'agent' => 'coder', 'background' => false]);
        $this->assertFalse($foreground->isError(), $foreground->content());
        $this->assertStringContainsString('ran in the foreground', $foreground->content(), '`background: false` wins over the preset');
    }

    /** The daemon makes the worktree, so nobody else can see that the run has one. */
    public function testARunThatGetsAWorktreeSaysSo(): void
    {
        foreach ([[null, false], [\SugarCraft\Code\Agents\Isolation::Worktree, true]] as [$isolation, $isolated]) {
            $supervisor = new BackgroundSupervisor(tempRoot: $this->root);
            $started = $this->task($supervisor, presetBackground: true, isolation: $isolation)->execute(['id' => 'c1', 'description' => 'd', 'prompt' => 'p', 'agent' => 'coder']);
            preg_match('/"agent_id":"([^"]+)"/', $started->content(), $m);
            $this->trackDaemon(json_decode((string) file_get_contents($this->indexDir() . '/' . $m[1] . '.json'), true));

            $this->assertSame($isolated, $supervisor->getSession($m[1])?->isolated());
            $this->assertSame(!$isolated, $supervisor->getSession($m[1])->worksIn($this->fixtureHome));
        }
    }

    /**
     * `task.backgroundDefault` backgrounds a call that names no `background`
     * even when the preset does not ask; the call's own `false` still wins.
     * Read through boardMember(), which resolves the same choice without
     * spawning a daemon: a run headed for the background joins no board.
     */
    public function testTheSessionBackgroundDefaultBackgroundsACallThatNamesNone(): void
    {
        $task = $this->task(new BackgroundSupervisor(tempRoot: $this->root));
        $call = ['description' => 'd', 'prompt' => 'p', 'agent' => 'coder'];

        $this->assertNotNull($task->boardMember($call), 'neither preset nor session asks: foreground');
        $this->assertNull($task->withBackgroundDefault(true)->boardMember($call), 'the session default backgrounds it');
        $this->assertNotNull($task->withBackgroundDefault(true)->boardMember($call + ['background' => false]), "the call's own false wins");
        $this->assertStringContainsString('task.backgroundDefault', json_encode($task->inputSchema()['properties']['background']) ?: '');
    }

    public function testWithNoSupervisorABackgroundRequestRunsInTheForegroundAndSaysSo(): void
    {
        $task = $this->task(null, script: [new CompleteResponse(content: 'the report')]);

        $result = $task->execute(['id' => 'c1', 'description' => 'd', 'prompt' => 'p', 'agent' => 'coder', 'background' => true]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringStartsWith('[background was requested, but this launch cannot start background sessions', $result->content());
        $this->assertStringContainsString('the report', $result->content());
    }

    public function testAFailedSpawnIsRefusedNamingTheForegroundRoute(): void
    {
        // A temp root that is a FILE: no private IPC directory can go there.
        $blocked = $this->root . '/blocked';
        file_put_contents($blocked, '');
        $task = $this->task(new BackgroundSupervisor(tempRoot: $blocked));

        $result = $task->execute(['id' => 'c1', 'description' => 'd', 'prompt' => 'p', 'agent' => 'coder', 'background' => true]);

        $this->assertTrue($result->isError());
        $this->assertStringContainsString('could not be started in the background', $result->content());
        $this->assertStringContainsString('omit `background`', $result->content());
    }

    // ── harness ─────────────────────────────────────────────────────────

    /** @param list<CompleteResponse> $script */
    private function task(?BackgroundSupervisor $supervisor, bool $presetBackground = false, array $script = [], ?\SugarCraft\Code\Agents\Isolation $isolation = null): TaskTool
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [], toolUniverse: []);
        // RosterAgent's, but with no provider name — the daemon then builds
        // the launch backend, which CANDY_CODE_BACKEND_CMD makes a command
        // one — and the preset's `background` as given.
        $manager->register(new Agent(
            name: 'coder',
            description: 'test agent coder',
            prompt: 'You are coder.',
            model: 'test-model',
            provider: '',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true,
            background: $presetBackground,
            isolation: $isolation,
            inheritsModel: true,
        ));

        $task = (new TaskTool($manager))
            ->withEngine(EngineBackend::new(new ScriptedProvider($script), 'm')->withoutHooks()->withTools([])->withSessionId('conv-parent'))
            ->withTranscriptRoot($this->fixtureHome . '/subagents');

        return $supervisor === null ? $task : $task->withBackgroundSupervisor($supervisor, $this->fixtureHome);
    }

    /** Run a background Task in a process forked from this one, as a turn does, and answer its session id. */
    private function spawnFromAForkedTurn(BackgroundSupervisor $supervisor): string
    {
        $task = $this->task($supervisor);
        $out = $this->fixtureHome . '/result-' . bin2hex(random_bytes(4)) . '.json';
        $pid = $this->forkTracked();
        if ($pid === 0) {
            $result = $task->execute(['id' => 'call_1', 'description' => 'Audit the parser', 'prompt' => 'audit src/Parser', 'agent' => 'coder', 'background' => true]);
            file_put_contents($out, (string) json_encode(['content' => $result->content()]));
            \SugarCraft\Code\Support\ForkedChild::exitNow();
        }
        pcntl_waitpid($pid, $status);
        $content = (string) (json_decode((string) file_get_contents($out), true)['content'] ?? '');
        $this->assertMatchesRegularExpression('/"agent_id":"(sess_\d{14}_[0-9a-f]{8})"/', $content);
        preg_match('/"agent_id":"([^"]+)"/', $content, $m);
        $this->trackDaemon(json_decode((string) file_get_contents($this->indexDir() . '/' . $m[1] . '.json'), true));

        return $m[1];
    }

    /** Wait, bounded, until the daemon of session $id has exited (it fails at once: no engine backend). */
    private function waitForTheDaemonToExit(string $id): void
    {
        $daemon = end($this->fixtureDaemons);
        $this->assertIsArray($daemon);
        $this->pollUntil(static fn (): bool => !posix_kill((int) $daemon['pid'], 0));
        $this->assertFalse(posix_kill((int) $daemon['pid'], 0), "the daemon of {$id} exited");
    }

    /** Re-check $done every 50 ms until it holds or 20 s have passed; the caller asserts the outcome. */
    private function pollUntil(\Closure $done): void
    {
        $deadline = microtime(true) + 20.0;
        while (!$done() && microtime(true) < $deadline) {
            usleep(50_000);
        }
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
}
