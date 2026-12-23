<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\Tabs\CycleTabMsg;
use SugarCraft\Code\App\Tabs\OpenTabMsg;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\ForegroundAskRelayBridge;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Renderer;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Code\Agents\Agent;
use ReflectionProperty;

/**
 * The TUI permission relay: questions a background daemon asks ride into the
 * foreground modal, labeled with their run and item, answered back through
 * the daemon's answer file, and never, ever remembered as a grant.
 *
 * The bridge itself is pure bookkeeping and is tested without a filesystem
 * here; the Chat-level pins drive the real BackgroundTickMsg fold.
 */
final class BackgroundPermissionRelayTest extends TestCase
{
    /** A grammar-valid session id; adoption refuses anything else. */
    private const RELAY_SESSION_ID = 'sess_20261218000000_bee001de';

    protected function setUp(): void
    {
        $this->resetRelayStatics();
    }

    protected function tearDown(): void
    {
        $this->resetRelayStatics();
    }

    private function resetRelayStatics(): void
    {
        foreach (['relayBridge' => null, 'relayShown' => [], 'relayLabels' => []] as $name => $blank) {
            $property = new ReflectionProperty(Chat::class, $name);
            $property->setAccessible(true);
            $property->setValue(null, $blank);
        }
    }

    // ---------------------------------------------------------------- bridge

    public function testAnIdleTickArmsTheHeadQuestionOnce(): void
    {
        $bridge = new ForegroundAskRelayBridge();
        $plan = $bridge->tick(['bg1' => [$this->row('aaaa111122223333', 'tok-1', 1)]], [], [], true);

        $this->assertSame('bg1', $plan['arm']['bgId'] ?? null);
        $this->assertSame('aaaa111122223333', $plan['arm']['askId'] ?? null);
        $this->assertSame('tok-1', $plan['arm']['token'] ?? null);
        $this->assertSame('job one', $plan['arm']['row']['run'] ?? null);

        // A second tick while the first is still on screen arms nothing else.
        $again = $bridge->tick(['bg1' => [$this->row('bbbb111122223333', 'tok-2', 2)]], [], [], true);
        $this->assertNull($again['arm']);
        $this->assertSame('bg1:bbbb111122223333', $bridge->queuedKeys()[0] ?? null);
        $this->assertSame('bg1:aaaa111122223333', $bridge->shownKey());
    }

    public function testABusyForegroundParksTheQueueWithoutArming(): void
    {
        $bridge = new ForegroundAskRelayBridge();
        $plan = $bridge->tick(['bg1' => [$this->row('cccc111122223333', 'tok-3', 1)]], [], [], false);

        $this->assertNull($plan['arm']);
        $this->assertNull($bridge->shownKey());
        $this->assertSame(['bg1:cccc111122223333'], $bridge->queuedKeys());
    }

    public function testQuestionsAreServedInArrivalOrderAcrossRuns(): void
    {
        $bridge = new ForegroundAskRelayBridge();
        $rows = [
            'bgA' => [$this->row('a1a1a1a1a1a1a1a1', 'ta1', 1), $this->row('a2a2a2a2a2a2a2a2', 'ta2', 2)],
            'bgB' => [$this->row('b1b1b1b1b1b1b1b1', 'tb1', 1)],
        ];
        $plan = $bridge->tick($rows, [], [], true);
        $this->assertSame('a1a1a1a1a1a1a1a1', $plan['arm']['askId'] ?? null);

        $bridge->confirmTakenDown('bgA', 'a1a1a1a1a1a1a1a1');
        $plan = $bridge->tick($rows, [], [], true);
        $this->assertSame('a2a2a2a2a2a2a2a2', $plan['arm']['askId'] ?? null);

        $bridge->confirmTakenDown('bgA', 'a2a2a2a2a2a2a2a2');
        $plan = $bridge->tick($rows, [], [], true);
        $this->assertSame('b1b1b1b1b1b1b1b1', $plan['arm']['askId'] ?? null);
    }

    public function testASettledQuestionIsWithdrawnWhileQueued(): void
    {
        $bridge = new ForegroundAskRelayBridge();
        $rows = ['bg1' => [$this->row('d1d1d1d1d1d1d1d1', 'td1', 1), $this->row('d2d2d2d2d2d2d2d2', 'td2', 2)]];
        $bridge->tick($rows, [], [], false); // parks both behind a busy foreground

        $after = $bridge->tick($rows, ['bg1' => ['d1d1d1d1d1d1d1d1']], [], false);
        $this->assertSame(['bg1:d2d2d2d2d2d2d2d2'], $after['arm'] === null ? array_values($bridge->queuedKeys()) : []);
        $this->assertNull($after['dismissed']); // it was queued, never on screen
    }

    public function testAQuestionAlreadyAnsweredOnDiskIsNeverAnnounced(): void
    {
        // A restart can answer between the daemon's write and our first poll.
        $bridge = new ForegroundAskRelayBridge();
        $plan = $bridge->tick(
            ['bg1' => [$this->row('e1e1e1e1e1e1e1e1', 'te1', 1)]],
            [],
            ['bg1' => [['askId' => 'e1e1e1e1e1e1e1e1', 'askToken' => 'te1', 'reply' => 'once']]],
            true,
        );

        $this->assertNull($plan['arm']);
        $this->assertSame([], $bridge->queuedKeys());
    }

    public function testAReIssuedQuestionReplacesTheOneOnScreen(): void
    {
        $bridge = new ForegroundAskRelayBridge();
        $plan = $bridge->tick(['bg1' => [$this->row('f1f1f1f1f1f1f1f1', 'old', 1)]], [], [], true);
        $this->assertSame('old', $plan['arm']['token']);

        $plan = $bridge->tick(['bg1' => [$this->row('f1f1f1f1f1f1f1f1', 'new', 2)]], [], [], false);
        $this->assertSame('f1f1f1f1f1f1f1f1', $plan['dismissed']['askId'] ?? null);
        $this->assertSame('replaced', $plan['dismissed']['reason'] ?? null);
        $this->assertNull($plan['arm']); // foreground busy: the new asking waits its turn
        $this->assertSame(['bg1:f1f1f1f1f1f1f1f1'], $bridge->queuedKeys());
    }

    public function testAnAnswerForAnOldTokenDoesNotRetireAReIssuedQuestion(): void
    {
        // Same askId, fresh token: the stale row proves the OLD asking answered.
        $bridge = new ForegroundAskRelayBridge();
        $bridge->tick(['bg1' => [$this->row('g1g1g1g1g1g1g1g1', 'gen-2', 1)]], [], [], false);

        $plan = $bridge->tick(
            ['bg1' => [$this->row('g1g1g1g1g1g1g1g1', 'gen-2', 1)]],
            [],
            ['bg1' => [['askId' => 'g1g1g1g1g1g1g1g1', 'askToken' => 'gen-1', 'reply' => 'once']]],
            false,
        );

        $this->assertNull($plan['dismissed']);
        $this->assertSame(['bg1:g1g1g1g1g1g1g1g1'], $bridge->queuedKeys());

        $plan = $bridge->tick(
            ['bg1' => [$this->row('g1g1g1g1g1g1g1g1', 'gen-2', 1)]],
            [],
            ['bg1' => [['askId' => 'g1g1g1g1g1g1g1g1', 'askToken' => 'gen-2', 'reply' => 'once']]],
            false,
        );
        $this->assertNull($plan['dismissed']); // it was queued, never on screen — nothing to take down
        $this->assertSame([], $bridge->queuedKeys());
    }

    public function testADismissalSurfacesExactlyOnce(): void
    {
        $bridge = new ForegroundAskRelayBridge();
        $bridge->tick(['bg1' => [$this->row('h1h1h1h1h1h1h1h1', 'th1', 1)]], [], [], true);
        $second = $bridge->tick(['bg1' => []], ['bg1' => ['h1h1h1h1h1h1h1h1']], [], true);
        $this->assertSame('h1h1h1h1h1h1h1h1', $second['dismissed']['askId'] ?? null);
        $third = $bridge->tick(['bg1' => []], ['bg1' => ['h1h1h1h1h1h1h1h1']], [], true);
        $this->assertNull($third['dismissed']);
    }

    public function testAGoneSessionIsForgottenAndNeverResurfaces(): void
    {
        $bridge = new ForegroundAskRelayBridge();
        $bridge->tick(['bg1' => [$this->row('i1i1i1i1i1i1i1i1', 'ti1', 1)]], [], [], false);
        $bridge->forgetSession('bg1');

        $this->assertSame([], $bridge->queuedKeys());
        $this->assertSame([], $bridge->knownSessions());
    }

    // ----------------------------------------------------------- Chat fold

    public function testATickSurfacesALabeledRelayQuestionAndAnswersItOnceStrength(): void
    {
        [$chat, $supervisor] = $this->relayChat('a1b2c3d4e5f60711', 'touch the deploy file');

        $pending = $chat->pendingPermission();
        $this->assertNotNull($pending, 'the daemon question should reach the foreground modal');
        $this->assertStringContainsString('ask channel job / item 1', $pending->prompt);
        $this->assertStringContainsString('touch the deploy file', $pending->prompt);
        $this->assertSame('Bash', $pending->toolCall->name);
        $ask = $pending->pendingAsk;
        $this->assertNotNull($ask);
        $this->assertSame(['once', 'reject'], $ask->suggestions);
        $this->assertFalse($ask->offers(\SugarCraft\Code\Permissions\PermissionReply::Always));
        $this->assertFalse($chat->inFlight, 'a daemon question never parks the foreground turn');

        [$answered] = $chat->update(new KeyMsg(KeyType::Char, 'y'));
        $this->assertNull($answered->pendingPermission());
        $this->assertSame([], $answered->permissionGrants(), 'a relayed answer never widens policy');

        $rows = $supervisor->permissionAnswers(self::RELAY_SESSION_ID);
        $this->assertCount(1, $rows);
        $this->assertSame('a1b2c3d4e5f60711', $rows[0]['askId']);
        $this->assertSame('once', $rows[0]['reply']);
        $this->assertSame('tttttttttttttttttttttttttttttttt', $rows[0]['askToken'] ?? null);
    }

    /** A run of this conversation: what is allowed for one holds for the other. */
    public function testAlwaysToAQuestionOfTheOwnRunHoldsForTheSessionAndItsRuns(): void
    {
        [$chat, $supervisor, $askFile] = $this->relayChat('a1b2c3d4e5f60751', 'run it', conversation: 'here', startedBy: 'here');
        $ask = $chat->pendingPermission()?->pendingAsk;
        $this->assertNotNull($ask);
        $this->assertTrue($ask->offers(\SugarCraft\Code\Permissions\PermissionReply::Always), 'the choices of the same question in the turn');

        [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'a'));
        $this->assertNull($chat->pendingPermission());
        $this->assertSame('always', $supervisor->permissionAnswers(self::RELAY_SESSION_ID)[0]['reply']);
        $this->assertNotSame([], $chat->permissionGrants());
        $notice = $chat->history[array_key_last($chat->history)]->content;
        $this->assertStringContainsString('make build', $notice, 'and the transcript says what was allowed');

        // The next run of the session asks the same.
        $this->ask($askFile, 'a1b2c3d4e5f60752', 'make build');
        [$chat] = $chat->update(new BackgroundTickMsg());
        $this->assertNull($chat->pendingPermission(), 'answered by what was allowed');
        $this->assertSame(['always', 'once'], array_column($supervisor->permissionAnswers(self::RELAY_SESSION_ID), 'reply'));

        $this->ask($askFile, 'a1b2c3d4e5f60753', 'make install');
        [$chat] = $chat->update(new BackgroundTickMsg());
        $this->assertNotNull($chat->pendingPermission(), 'another command is another question');
    }

    /** Neither another conversation's run nor one in another directory widens what this session allows. */
    public function testAlwaysToAQuestionOfAnotherRunStaysWithThatRun(): void
    {
        foreach (['another conversation' => ['there', false], 'another directory' => ['here', true]] as $case => [$startedBy, $elsewhere]) {
            [$chat, $supervisor] = $this->relayChat('a1b2c3d4e5f60761', 'run it', conversation: 'here', startedBy: $startedBy, elsewhere: $elsewhere, grants: ['Bash(make *)' => true]);
            $this->assertNotNull($chat->pendingPermission(), $case . ': what this session allows does not answer it');
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'a'));

            $this->assertSame('always', $supervisor->permissionAnswers(self::RELAY_SESSION_ID)[0]['reply'], $case);
            $this->assertSame(['Bash(make *)' => true], $chat->permissionGrants(), $case);
            $this->assertStringNotContainsString('Bash(make build', implode("\n", array_map(static fn (\SugarCraft\Code\Message $row): string => $row->content, $chat->history)), $case);
            $this->resetRelayStatics();
        }
    }

    /** The question is another run's: the turn on screen goes on, and says so. */
    public function testAQuestionOverAWorkingTurnLeavesItsRowAndItsClockGoing(): void
    {
        $now = 1000.0;
        $inbox = new \ArrayObject();
        AgentLiveRegistry::of($inbox, static function () use (&$now): float {
            return $now;
        });
        [$chat] = $this->relayChat('a1b2c3d4e5f60718', 'touch the deploy file', null, $inbox);
        $chat = $chat->withSize(160, 60);
        self::assertTrue($chat->permissionRelayed(), 'fixture: the question is up');
        // The daemon's call has the id c1 as well.
        $inbox[] = [1, new ToolStarted('c1', 'Read', ['file_path' => '/a'])];
        for ($i = 0; $i < 10; ++$i) {
            $now += 1.0;
            [$chat] = $chat->update(new ToolEventPumpMsg());
        }

        $glyph = $chat->agentLive()->spinnerFrame();
        $rows = explode("\n", Ansi::strip(Renderer::render($chat)));
        $bar = (string) array_pop($rows);
        $transcript = implode("\n", $rows);
        self::assertStringContainsString(AgentLiveRegistry::spinnerGlyph($glyph) . ' ' . Lang::t('tui.chat.assistant_thinking') . ' · 0:10', $transcript);
        self::assertStringContainsString(AgentLiveRegistry::spinnerGlyph($glyph) . ' running: ', $transcript, 'the turn\'s own call is not the one asked about');
        self::assertStringNotContainsString(Lang::t('tui.status.waiting_for_answer'), $transcript);
        self::assertStringContainsString(Lang::t('tui.status.waiting_for_answer') . ' · ' . Lang::t('tui.status.esc_rejects'), $bar);

        $now += 90.0;
        [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertNull($chat->pendingPermission(), 'fixture: answered');
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertStringContainsString(Lang::t('tui.chat.assistant_thinking') . ' · 1:40', Ansi::strip(Renderer::render($chat)));
    }

    public function testADenialOfARelayedQuestionRidesTheAnswerFileAsReject(): void
    {
        [$chat, $supervisor] = $this->relayChat('a1b2c3d4e5f60712', 'delete the archive');
        [$answered] = $chat->update(new KeyMsg(KeyType::Escape, ""));

        $this->assertNull($answered->pendingPermission());
        $rows = $supervisor->permissionAnswers(self::RELAY_SESSION_ID);
        $this->assertCount(1, $rows);
        $this->assertSame('reject', $rows[0]['reply']);
        $this->assertTrue($rows[0]['byUser'] ?? null, 'the person at the terminal refused');
        $this->assertSame([], $answered->permissionGrants());
    }

    public function testAWithdrawnRelayQuestionComesDownWithoutWritingAnAnswer(): void
    {
        [$chat, $supervisor, $askFile] = $this->relayChat('a1b2c3d4e5f60713', 'hold the phone');

        file_put_contents($askFile, json_encode(['askId' => 'a1b2c3d4e5f60713', 'settled' => 'timeout']) . "\n", FILE_APPEND);
        [$after] = $chat->update(new BackgroundTickMsg());

        $this->assertNull($after->pendingPermission());
        $this->assertSame([], $supervisor->permissionAnswers(self::RELAY_SESSION_ID), 'nobody answered; nothing is claimed');
        $this->assertTrue($after->pendingPermission() === null);
    }

    public function testRejectAndStopOnARelayedQuestionStopsThatRunNotTheForegroundTurn(): void
    {
        $turn = \SugarCraft\Async\CancellationSource::new();
        [$chat, $supervisor] = $this->relayChat('a1b2c3d4e5f60714', 'wipe the cache', $turn);
        $this->assertTrue($chat->permissionRelayed(), 'fixture: the relayed question is up');

        $rows = [];
        foreach (\SugarCraft\Code\Tui\PermissionModal\PermissionAnswers::for(
            \SugarCraft\Code\Permissions\PermissionPromptStage::Armed,
            null,
            [],
            relayed: $chat->permissionRelayed(),
        ) as $answer) {
            $rows[$answer->keys] = $answer->label;
        }
        $this->assertSame('tui.permission.reject_and_stop_run', $rows['x'] ?? null, 'the row says WHICH thing `x` stops');

        [$after, $cmd] = $chat->update(new KeyMsg(KeyType::Char, 'x'));

        $this->assertFalse($turn->isSoftCancelled(), 'the foreground turn never asked this question and is not stopped');
        $this->assertNull($after->pendingPermission());
        $answers = $supervisor->permissionAnswers(self::RELAY_SESSION_ID);
        $this->assertCount(1, $answers);
        $this->assertSame('reject', $answers[0]['reply']);
        $this->assertStringContainsString('background run', (string) ($answers[0]['note'] ?? ''));
        // The stop itself is the returned command (driven by the loop, like
        // `/bg stop`); it is not run here — the planted daemon pid is ours —
        // so the test reads what the command closes over: the supervisor's
        // stop thunk, aimed at the run that asked.
        $this->assertInstanceOf(\Closure::class, $cmd, 'the background run is stopped');
        $thunk = (new \ReflectionFunction($cmd))->getStaticVariables()['factory'] ?? null;
        $this->assertInstanceOf(\Closure::class, $thunk, 'the command wraps a stop thunk');
        $target = (new \ReflectionFunction($thunk))->getStaticVariables();
        $this->assertSame(self::RELAY_SESSION_ID, $target['sessionId'] ?? null, 'the stop targets the run that asked');
        $this->assertSame($supervisor, $target['supervisor'] ?? null, 'through the supervisor that relayed it');
    }

    public function testRejectAndStopOnAForegroundQuestionStillStopsTheTurn(): void
    {
        $turn = \SugarCraft\Async\CancellationSource::new();
        $inbox = new \ArrayObject();
        $chat = (new Chat(
            history: [\SugarCraft\Code\Message::user('go')],
            backend: new \SugarCraft\Code\Backend\EchoBackend(),
            inFlight: true,
            generation: 3,
            liveToolEvents: $inbox,
            inFlightCancellation: $turn,
        ))->withSize(120, 40);
        $ask = new PendingAsk(PendingAsk::askId('c9', 'Bash', ['command' => 'ls']), 'c9', 'Bash', ['command' => 'ls'], 'r', 'gate', 'default', ['once', 'reject'], [], static function (): void {
        });
        $inbox[] = [3, new \SugarCraft\Code\Events\PermissionAsked($ask)];
        [$asking] = $chat->update(new \SugarCraft\Code\App\ToolEventPumpMsg());
        $this->assertFalse($asking->permissionRelayed());

        $asking->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertTrue($turn->isSoftCancelled());
    }

    public function testChatsOwnQuestionParksTheRelayedOneInsteadOfLosingIt(): void
    {
        [$chat] = $this->relayChat('a1b2c3d4e5f60715', 'rotate the logs');
        $relayed = $chat->pendingPermission()?->pendingAsk;
        $this->assertNotNull($relayed);

        // Chat's own tool path puts its question up without consulting the
        // relay; the relayed question must go back in line, not vanish.
        $hooks = new \SugarCraft\Code\Hooks\HookManager(new \SugarCraft\Code\Hooks\HookRegistry());
        $hooks->register(new \SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook());
        [$native] = $chat
            ->registerTool('Edit', static fn (array $args): string => 'written')
            ->withHooks($hooks)
            ->update(new \SugarCraft\Code\App\AssistantMsg(\SugarCraft\Code\Message::assistant('editing')->withToolCalls([
                new \SugarCraft\Code\ToolCall('Edit', ['file_path' => '.candy-code/skills/a.md'], 'n1'),
            ])));
        $this->assertSame('n1', $native->pendingPermission()?->toolCall->id, 'fixture: the native question is up');
        $this->assertNull($native->pendingPermission()?->pendingAsk, 'the native question has the seat');
        $this->assertFalse($relayed->isSettled(), 'the relayed question was neither answered nor cancelled');

        $bridge = (new ReflectionProperty(Chat::class, 'relayBridge'))->getValue();
        $this->assertNull($bridge->shownKey(), 'the bridge no longer holds a seat nothing shows');
        $this->assertSame([self::RELAY_SESSION_ID . ':a1b2c3d4e5f60715'], $bridge->queuedKeys());

        // Once the native question is answered, the next tick puts the
        // relayed question back up.
        [$cleared] = $native->update(new KeyMsg(KeyType::Char, 'n'));
        $this->assertNull($cleared->pendingPermission());
        [$back] = $cleared->update(new BackgroundTickMsg());
        $this->assertSame('a1b2c3d4e5f60715', $back->pendingPermission()?->pendingAsk?->askId);
    }

    /** The conversation that started the run is open in the tab behind: what is allowed there holds for its run, and the other way round. */
    public function testAlwaysToAQuestionOfAnotherTabsRunIsKeptByThatTab(): void
    {
        [$front, $supervisor, $askFile, $project] = $this->relayChat('a1b2c3d4e5f60771', 'run it', conversation: 'here', startedBy: 'there', arm: false);
        $behind = new Chat(backend: new \SugarCraft\Code\Backend\EchoBackend(), backgroundSupervisor: $supervisor, currentSessionId: 'there', projectRoot: $project);
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model')->withChat($behind)
            ->withTabFactory(static fn (?string $sessionId): Chat => $front);
        [$app] = $app->update(new WindowSizeMsg(100, 30));
        $tab = (string) $app->deck?->activeKey();
        [$app] = $app->update(new OpenTabMsg());
        [$app] = $app->update(new BackgroundTickMsg());
        self::assertSame('here', $app->chat?->currentSessionId(), 'fixture');
        self::assertNotNull($app->chat?->pendingPermission());
        self::assertStringContainsString('(this session)', self::modal($app->chat));

        [$app, $cmd] = $app->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertNotNull($cmd);
        self::assertSame([], $app->chat?->permissionGrants());
        $sent = $cmd();
        $all = $sent instanceof \SugarCraft\Core\BatchMsg ? array_map(static fn (\Closure $each): mixed => $each(), $sent->cmds) : [$sent];
        foreach ($all as $msg) {
            if ($msg instanceof \SugarCraft\Core\Msg) {
                [$app] = $app->update($msg);
            }
        }

        $kept = $app->deck?->model($tab);
        self::assertInstanceOf(Chat::class, $kept);
        self::assertNotSame([], $kept->permissionGrants());
        self::assertSame([], $app->chat?->permissionGrants(), 'the tab that answered allows nothing more itself');
        self::assertStringContainsString('make build', $kept->history[array_key_last($kept->history)]->content);

        $this->ask($askFile, 'a1b2c3d4e5f60772', 'make build');
        [$app] = $app->update(new BackgroundTickMsg());
        self::assertNull($app->chat?->pendingPermission(), 'answered by what the other tab allows');
        self::assertSame(['always', 'once'], array_column($supervisor->permissionAnswers(self::RELAY_SESSION_ID), 'reply'));
    }

    /** @return iterable<string, array{0: ?string, 1: ?string, 2: bool, 3?: bool}> */
    public static function runsNobodyHereStarted(): iterable
    {
        yield 'its own, in a worktree that is made in the daemon' => ['here', 'here', false, true];
        yield 'a conversation that is not open' => ['here', 'there', false];
        yield 'the same one, in another directory' => ['here', 'here', true];
        yield 'neither is stored' => [null, null, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('runsNobodyHereStarted')]
    public function testWhereOnlyTheRunRemembersTheChoiceSaysSo(?string $conversation, ?string $startedBy, bool $elsewhere, bool $isolated = false): void
    {
        [$chat] = $this->relayChat('a1b2c3d4e5f60781', 'run it', conversation: $conversation, startedBy: $startedBy, elsewhere: $elsewhere, offered: true, isolated: $isolated);

        self::assertStringContainsString('(this run)', self::modal($chat));
        self::assertStringNotContainsString('this session', self::modal($chat));
        self::assertSame(!$isolated, isset($chat->pendingPermission()?->pendingAsk?->alwaysScope['saves']), 'a rule to save would name the files of the project');
        self::assertSame(!$isolated, str_contains(self::modal($chat), '(save to config)'));
        if ($isolated) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'p'));
            self::assertNotNull($chat->pendingPermission(), '`p` answers nothing');
        }
        [$chat, $cmd] = $chat->update(new KeyMsg(KeyType::Char, 'a'));
        self::assertNull($cmd);
        self::assertSame([], $chat->permissionGrants());
    }

    private static function modal(Chat $chat): string
    {
        return Ansi::strip(implode("\n", \SugarCraft\Code\Tui\PermissionModal\PermissionModalLayout::view($chat, \SugarCraft\Code\Theme::dark())->rows));
    }

    /**
     * The question belongs to a background run, not to the tab it came up in:
     * it is asked in the tab in front, and a tab left behind keeps none.
     */
    public function testARelayedQuestionGoesWithTheUserToAnotherTab(): void
    {
        [$chat, $supervisor, $askFile] = $this->relayChat('a1b2c3d4e5f60718', 'rotate the logs');
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model')
            ->withChat($chat)
            ->withTabFactory(static fn (?string $sessionId): Chat => new Chat(backend: new \SugarCraft\Code\Backend\EchoBackend(), backgroundSupervisor: $supervisor));
        [$app] = $app->update(new WindowSizeMsg(100, 30));
        $first = (string) $app->deck?->activeKey();
        self::assertNotNull($app->chat?->pendingPermission(), 'fixture');

        [$app] = $app->update(new OpenTabMsg());
        self::assertNotSame($first, $app->deck?->activeKey());
        $left = $app->deck?->model($first);
        \assert($left instanceof Chat);
        self::assertNull($left->pendingPermission(), 'the tab left behind shows no question it cannot follow');
        self::assertSame([], $supervisor->permissionAnswers(self::RELAY_SESSION_ID), 'and it was not answered by leaving');

        [$app] = $app->update(new BackgroundTickMsg());
        self::assertSame('a1b2c3d4e5f60718', $app->chat?->pendingPermission()?->pendingAsk?->askId);

        [$back] = $app->update(new CycleTabMsg(1));
        self::assertSame($first, $back->deck?->activeKey());
        [$back] = $back->update(new BackgroundTickMsg());
        self::assertSame('a1b2c3d4e5f60718', $back->chat?->pendingPermission()?->pendingAsk?->askId, 'it comes along the way back too');

        file_put_contents($askFile, json_encode(['askId' => 'a1b2c3d4e5f60718', 'settled' => 'timeout']) . "\n", FILE_APPEND);
        [$after] = $back->update(new BackgroundTickMsg());
        self::assertNull($after->chat?->pendingPermission(), 'withdrawn by the run, it is gone from every tab');
        foreach ($after->deck?->keys() ?? [] as $key) {
            $model = $after->deck?->model($key);
            self::assertNull($model instanceof Chat ? $model->pendingPermission() : null);
        }
    }

    /** A letter typed into a draft as the question of a background run comes up answers nothing. */
    public function testARelayedQuestionThatComesUpOverADraftWaitsForEnter(): void
    {
        [$chat, $supervisor] = $this->relayChat('a1b2c3d4e5f60719', 'rotate the logs');
        $app = App::new($this->createMock(ProviderInterface::class), 'test-model')
            ->withChat(new Chat(backend: new \SugarCraft\Code\Backend\EchoBackend(), backgroundSupervisor: $supervisor));
        $this->resetRelayStatics();
        [$app] = $app->update(new WindowSizeMsg(100, 30));
        [$app] = $app->update(new KeyMsg(KeyType::Char, 'h'));
        [$app] = $app->update(new BackgroundTickMsg());
        self::assertNotNull($app->chat?->pendingPermission(), 'fixture');

        [$typed] = $app->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertNotNull($typed->chat?->pendingPermission());
        [$armed] = $typed->update(new KeyMsg(KeyType::Enter));
        [$answered] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertNull($answered->chat?->pendingPermission());
        self::assertSame('once', $supervisor->permissionAnswers(self::RELAY_SESSION_ID)[0]['reply'] ?? null);
        self::assertSame('h', $answered->chat?->inputBuf);
    }

    public function testATokenlessLateAnswerDoesNotSilenceTheNextAsking(): void
    {
        $bridge = new ForegroundAskRelayBridge();
        $bridge->tick(['bg1' => [$this->row('g1g1g1g1g1g1g1g1', 'T1', 1)]], [], [], true);
        $bridge->confirmTakenDown('bg1', 'g1g1g1g1g1g1g1g1');

        // A late answer written after the daemon settled carries no token;
        // it closes no asking but a tokenless one.
        $bridge->tick([], [], ['bg1' => [['askId' => 'g1g1g1g1g1g1g1g1', 'reply' => 'once']]], true);
        $plan = $bridge->tick(['bg1' => [$this->row('g1g1g1g1g1g1g1g1', 'T2', 1)]], [], ['bg1' => [['askId' => 'g1g1g1g1g1g1g1g1', 'reply' => 'once']]], true);
        $this->assertSame('T2', $plan['arm']['token'] ?? null, 'the replayed asking is shown');

        // A pre-token asking is still closed by its tokenless answer.
        $legacy = new ForegroundAskRelayBridge();
        $none = $legacy->tick(['bg1' => [$this->row('h1h1h1h1h1h1h1h1', '', 1)]], [], ['bg1' => [['askId' => 'h1h1h1h1h1h1h1h1', 'reply' => 'once']]], true);
        $this->assertNull($none['arm']);
    }

    public function testARelayedAnswerIsBoundToTheAskingTheHumanSaw(): void
    {
        [$chat, $supervisor, $askFile] = $this->relayChat('a1b2c3d4e5f60716', 'ship it');

        // The daemon re-issues the question (fresh token) after the modal
        // went up and before the human answered.
        $row = \json_decode((string) \strtok((string) \file_get_contents($askFile), "\n"), true);
        $row['askToken'] = 'uuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuu';
        \file_put_contents($askFile, \json_encode($row) . "\n", \FILE_APPEND);

        $chat->update(new KeyMsg(KeyType::Char, 'y'));
        $this->assertSame([], $supervisor->permissionAnswers(self::RELAY_SESSION_ID), 'the answer to the old asking is never stamped onto the new one');

        $this->assertFalse($supervisor->answerPermissionAsk(self::RELAY_SESSION_ID, 'a1b2c3d4e5f60716', 'once', '', 'tttttttttttttttttttttttttttttttt'));
        $this->assertTrue($supervisor->answerPermissionAsk(self::RELAY_SESSION_ID, 'a1b2c3d4e5f60716', 'once', '', 'uuuuuuuuuuuuuuuuuuuuuuuuuuuuuuuu'));
        $this->assertFalse($supervisor->answerPermissionAsk(self::RELAY_SESSION_ID, 'ffffffffffffffff', 'once', '', ''), 'no open asking, no row');
    }

    public function testOneSnapshotReadServesBothTheOpenRowsAndTheSettledIds(): void
    {
        [, $supervisor, $askFile] = $this->relayChat('a1b2c3d4e5f60717', 'one read');
        \file_put_contents($askFile, \json_encode(['askId' => 'b1b2c3d4e5f60717', 'settled' => 'timeout']) . "\n", \FILE_APPEND);

        [$asks, $settled] = $supervisor->permissionRelaySnapshot(self::RELAY_SESSION_ID);
        $this->assertSame($supervisor->permissionAsksForRelay(self::RELAY_SESSION_ID), $asks);
        $this->assertSame($supervisor->permissionSettledAskIds(self::RELAY_SESSION_ID), $settled);
        $this->assertSame(['b1b2c3d4e5f60717'], $settled);
        $this->assertSame('ask channel job', $asks[0]['run'] ?? null);
    }

    public function testAForegroundQuestionKeepsTheSeatUntilItIsAnswered(): void
    {
        // A live foreground ask is on screen; the tick must only queue behind it.
        $bridge = new ForegroundAskRelayBridge();
        $plan = $bridge->tick(['bg1' => [$this->row('m1m1m1m1m1m1m1m1', 'tm1', 1)]], [], [], false);
        $this->assertNull($plan['arm']);
        $this->assertSame(['bg1:m1m1m1m1m1m1m1m1'], $bridge->queuedKeys());
    }

    public function testBackgroundSpawnsArmTheRelayWindowAndHeartbeatsDoNot(): void
    {
        $src = \dirname(__DIR__, 2) . '/src/';
        foreach (['Workflows/WorkflowBackgroundLaunch.php', 'Tools/BuiltIn/TaskTool.php', 'Host/Commands/BackgroundCommand.php'] as $file) {
            $this->assertStringContainsString(
                'permissionAskTimeout',
                (string) file_get_contents($src . $file),
                $file . ' must hand the daemon an ask window',
            );
        }

        // A heartbeat has no foreground human bound to it: it keeps the
        // headless refusal contract, so it must NOT arm a relay nobody consumes.
        $this->assertStringNotContainsString('permissionAskTimeout', (string) file_get_contents($src . 'Background/ScheduleSpawner.php'));
    }

    /**
     * A process that has already exited: adoption wants a dead owner
     * and a live daemon, and a recycled pid must never be guessed at.
     */
    private function adoptionOwner(): array
    {
        $gone = proc_open([PHP_BINARY, '-r', 'exit(0);'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $nothing);
        $pid = (int) proc_get_status($gone)['pid'];
        proc_close($gone);

        return ['pid' => $pid, 'startTime' => 1];
    }

    /**
     * @return array{0: Chat, 1: BackgroundSupervisor, 2: string, 3: string}
     */
    private function relayChat(string $askId, string $reason, ?\SugarCraft\Async\CancellationSource $turn = null, ?\ArrayObject $workingTurn = null, ?string $conversation = null, ?string $startedBy = null, bool $elsewhere = false, array $grants = [], bool $offered = false, bool $arm = true, bool $isolated = false): array
    {
        $root = (string) realpath(\sys_get_temp_dir());
        $runDir = $root . '/relay-fold-' . bin2hex(\random_bytes(6));
        \mkdir($runDir, 0700);
        $project = $runDir . '/project';
        \mkdir($project);
        // Adoption reads the index through a strict id grammar; a hand-made
        // id that skips it silently adopts nothing, so the fixture names the
        // session exactly as a real spawn would.
        $id = self::RELAY_SESSION_ID;

        $dir = $runDir . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . \posix_getuid() . '_' . \bin2hex(\random_bytes(8));
        \mkdir($dir, 0700);
        $bufferPath = $dir . '/' . $id . '.buffer';
        \file_put_contents($bufferPath, "[session:heartbeat]\n");
        $files = [
            'dir' => $dir,
            'socket' => $dir . '/' . $id . '.sock',
            'buffer' => $bufferPath,
            'log' => $dir . '/' . $id . '.buffer.log',
            'token' => $dir . '/' . $id . '.token',
        ];
        \file_put_contents($files['socket'], '');
        \file_put_contents($files['log'], '');
        \file_put_contents($files['token'], 'token');

        $index = $runDir . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . \posix_getuid() . BackgroundSupervisor::INDEX_DIR_SUFFIX;
        \mkdir($index, 0700);
        \file_put_contents($index . '/' . $id . '.json', \json_encode([
            'id' => $id,
            'name' => 'ask channel job',
            'task' => 'hold a question',
            'workingDirectory' => $project,
            'timeoutSeconds' => 120,
            'tags' => [...($startedBy === null ? [] : ['parent:' . $startedBy]), ...($isolated ? [\SugarCraft\Code\Background\BackgroundSession::WORKTREE_TAG] : [])],
            'createdAt' => \time() - 60,
            'agent' => (new Agent(
                name: 'bg-agent',
                description: 'Background agent',
                prompt: '',
                model: '',
                provider: '',
                tools: [],
                skillNames: [],
                hooks: [],
                isActive: true,
            ))->toArray(),
            'socketPath' => $files['socket'],
            'bufferPath' => $files['buffer'],
            'tokenPath' => $files['token'],
            'pid' => \getmypid(),
            'startTime' => BackgroundSupervisor::procStartTime((int) \getmypid()),
            'owner' => $this->adoptionOwner(),
        ]), 0o600);
        \chmod($index . '/' . $id . '.json', 0600);

        $supervisor = new BackgroundSupervisor(tempRoot: $runDir);
        $this->assertCount(1, $supervisor->reconnect($project), 'the planted session is adopted');

        $askFile = $dir . '/' . $id . '.ask';
        $conversation !== null || $offered ? $this->ask($askFile, $askId, 'make build') : \file_put_contents($askFile, \json_encode([
            'askId' => $askId,
            'askToken' => 'tttttttttttttttttttttttttttttttt',
            'toolCallId' => 'c1',
            'tool' => 'Bash',
            'arguments' => ['command' => 'true'],
            'reason' => $reason,
            'source' => 'gate',
            'mode' => 'default',
            'options' => ['once', 'reject'],
            'requestedAt' => \date(\DATE_ATOM),
        ]) . "\n");

        $chat = new Chat(
            backgroundSupervisor: $supervisor,
            history: [\SugarCraft\Code\Message::user('go')],
            backend: new \SugarCraft\Code\Backend\EchoBackend(),
            inFlightCancellation: $turn,
            inFlight: $workingTurn !== null,
            generation: 1,
            liveToolEvents: $workingTurn,
            currentSessionId: $conversation,
            permissionGrants: $grants,
            projectRoot: $conversation === null && !$offered ? null : ($elsewhere ? $runDir : $project),
        );
        [$armed] = $arm ? $chat->update(new BackgroundTickMsg()) : [$chat];

        return [$armed, $supervisor, $askFile, $project];
    }

    /** Write the line a run writes for a question the gate alone asks. */
    private function ask(string $askFile, string $askId, string $command): void
    {
        $call = new \SugarCraft\Code\Tools\ToolCall('c-' . $askId, 'Bash', ['command' => $command]);
        $question = PendingAsk::describe($call, \SugarCraft\Code\Hooks\HookResult::ask('Run it?')->withAskedBy([\SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook::NAME]), 'default');
        \file_put_contents($askFile, \json_encode([
            'askId' => $askId,
            'askToken' => \str_repeat('t', 32),
            'toolCallId' => 'c-' . $askId,
            'tool' => 'Bash',
            'arguments' => ['command' => $command],
            'reason' => 'Run it?',
            'source' => $question['source'],
            'mode' => 'default',
            'options' => $question['suggestions'],
            'alwaysScope' => $question['alwaysScope'],
            'requestedAt' => \date(\DATE_ATOM),
        ]) . "\n", FILE_APPEND);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function row(string $askId, string $token, int $item): array
    {
        return [
            'askId' => $askId,
            'askToken' => $token,
            'toolCallId' => 'call-' . $askId,
            'tool' => 'Write',
            'arguments' => [],
            'reason' => 'write ' . $askId,
            'source' => 'gate',
            'mode' => 'default',
            'options' => ['once', 'reject'],
            'run' => 'job one',
            'item' => $item,
        ];
    }
}
