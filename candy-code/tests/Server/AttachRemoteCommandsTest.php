<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\RemoteFeedPumpMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\AdoptableTurn;
use SugarCraft\Code\Backend\RemoteBackend;
use SugarCraft\Code\Cli\Attach;
use SugarCraft\Code\Host\RemoteSessionHost;
use SugarCraft\Code\Providers\EchoProvider;
use SugarCraft\Code\Tui\FirstRunWizard\OpenFirstRunWizardMsg;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Server\Auth\AuthContext;
use SugarCraft\Code\Server\Auth\TokenStore;
use SugarCraft\Code\Server\Http\StaticFiles;
use SugarCraft\Code\Server\Server;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * C-SES-7.f: an attached window runs the server's OWN slash commands on the
 * server.
 *
 * `command.list` arrives once after the hello and is cached
 * ({@see RemoteSessionHost::serverCommands()}); a name the roster says runs
 * `server` — `/compact`, `/status` — goes out as `command.exec` and its
 * reply rows land in the window the way a locally-run host command's do,
 * while a screen-only name (`/theme`) still runs right here. The whole band
 * runs over the ProtocolFixture's loopback server — the same real sockets
 * {@see \SugarCraft\Code\Tests\Backend\RemoteBackendTest} drives — so the
 * roster fetch, the exec round trip, and the busy refusal are all genuine
 * wire traffic, and the window's Chat is a real one typed into.
 */
final class AttachRemoteCommandsTest extends TestCase
{
    use HomeSandboxTrait;

    private const ATTACH_TOKEN = 'abababababababababababababababababababababababababababababababab';

    private ProtocolFixture $fixture;

    private Server $server;

    private string $sandbox = '';

    /** @var list<RemoteSessionHost> */
    private array $hosts = [];

    protected function setUp(): void
    {
        $this->sandbox = \sys_get_temp_dir() . '/ccmp-csess7f-' . \bin2hex(\random_bytes(6));
        $this->useHomeSandbox($this->sandbox . '/home');
        $this->fixture = ProtocolFixture::new();
        $this->server = Server::new(
            ServerConfig::new($this->fixture->dir)->withPort(0),
            AuthContext::new(TokenStore::new($this->fixture->dir)->withOverride(self::ATTACH_TOKEN)),
            StaticFiles::new(null),
            $this->fixture->dispatcher,
            Loop::get(),
        );
        $this->server->start();
    }

    protected function tearDown(): void
    {
        foreach ($this->hosts as $host) {
            $host->close();
        }
        RemoteSessionHost::useForLaunch(null);
        $this->server->stop();
        $this->fixture->tearDown();
        $this->restoreHomeSandbox();
        if (\is_dir($this->sandbox)) {
            \exec('rm -rf ' . \escapeshellarg($this->sandbox) . ' 2>&1');
        }
    }

    public function testTheServerCommandCacheArrivesWithTheHelloRoster(): void
    {
        $host = $this->attached();

        // The cache fills right after the subscribe chain; a window that
        // typed a command one loop later must already know its runsIn.
        self::assertTrue(
            $this->until(static fn (): bool => $host->serverCommands() !== []),
            'the post-hello command.list never filled the cache',
        );
        $roster = $host->serverCommands();
        self::assertSame('server', $roster['compact'] ?? null, 'compact ships a host body');
        self::assertSame('server', $roster['clear'] ?? null, 'clear ships a host body');
        self::assertSame('client', $roster['theme'] ?? null, 'theme opens a screen only this side can paint');
        // C-WEB-2.e: /help ships a host body now, so the roster admits it as
        // a server command; the attached window's local page still answers
        // when the host is not a serve session (runsIn gates dispatch, not
        // the TUI's own handler).
        self::assertSame('server', $roster['help'] ?? null, 'help ships a host body');
    }

    public function testAHostOwnedCommandTypedInAnAttachedWindowExecutesOnTheServer(): void
    {
        $host = $this->attached();
        self::assertTrue(
            $this->until(static fn (): bool => ($host->serverCommands()['status'] ?? null) === 'server'),
            'status should be a server command',
        );
        [$chat, $backend] = $this->window($host, '/status');

        [$afterEnter, $msg] = $this->submitAndSettle($chat);
        self::assertInstanceOf(RemoteFeedPumpMsg::class, $msg);
        [$folded, $foldCmd] = $afterEnter->update($msg);
        self::assertNull($foldCmd, 'a plain row fold carries no follow-up command');

        // The server's status page names the SESSION IT SERVES — the window's
        // own copy of the command could not print this id, so a matching row
        // proves the page crossed the wire and folded as a host result does.
        $contents = \array_map(static fn (Message $m): string => $m->content, $folded->history);
        self::assertSame('/status', $contents[2] ?? '', 'the typed command echoes first, like a local host run');
        self::assertStringContainsString((string) $host->sessionId(), $contents[3] ?? '');
        self::assertSame(Role::Assistant, $folded->history[3]->role);
        self::assertTrue($folded->history[2]->uiOnly, 'the echo row never re-crosses the wire');

        self::assertSame('', $folded->inputBuf, 'the draft is spent');
        self::assertFalse($folded->inFlight, 'a command is not a turn');
        self::assertSame([], $this->fixture->backend->sent, 'the server ran the command, not a prompt');
    }

    public function testCompactRoutesToTheServerAndStartsNoWindowLocalFold(): void
    {
        $host = $this->attached();
        self::assertTrue(
            $this->until(static fn (): bool => ($host->serverCommands()['compact'] ?? null) === 'server'),
            'compact should be a server command',
        );
        [$chat, $backend] = $this->window($host, '/compact');

        [$afterEnter, $msg] = $this->submitAndSettle($chat);
        self::assertInstanceOf(RemoteFeedPumpMsg::class, $msg);
        [$folded] = $afterEnter->update($msg);

        // /compact answers with a compact-transcript EFFECT and no rows: the
        // fold happens on the server's copy and the effect kind carries no
        // payload across the wire (docs/SERVER.md says so). So the window
        // must neither fold locally (the pre-step behaviour: its own
        // summariser burning a turn) nor pretend it compacted.
        self::assertCount(2, $folded->history, 'the window kept its rows and folded nothing itself');
        self::assertSame([], $this->fixture->backend->sent, 'no local summariser turn was started');
        self::assertFalse($folded->inFlight);
        self::assertSame('', $folded->inputBuf);
    }

    public function testAScreenOnlyCommandStillRunsInThisWindow(): void
    {
        $host = $this->attached();
        self::assertTrue(
            $this->until(static fn (): bool => ($host->serverCommands()['theme'] ?? null) === 'client'),
            'theme should be a client command',
        );
        [$chat, $backend] = $this->window($host, '/theme');

        // Drive Enter and let the reply land: on the honest path the local
        // theme handler answers with [model, null]; were the remote arm to
        // misfire on a client name, the same drive would collect the
        // server's ui_only refusal into the inbox — and the pump below would
        // land it as rows, reddening this test.
        [$afterEnter, $cmd] = $chat->update(new KeyMsg(KeyType::Enter));
        $resolved = null;
        if ($cmd !== null) {
            $async = $cmd();
            if ($async instanceof AsyncCmd) {
                $async->promise->then(static function (mixed $m) use (&$resolved): void {
                    $resolved = $m;
                });
                self::assertTrue(
                    $this->until(function () use (&$resolved): bool {
                        return $resolved !== null;
                    }),
                    'a misfired exec reply never reported back',
                );
            }
        }
        [$pumped] = $afterEnter->update($resolved ?? new RemoteFeedPumpMsg());

        self::assertSame(
            [],
            $backend->takeRemoteResults(),
            'a screen-only command must never queue an exec reply',
        );
        foreach ($pumped->history as $row) {
            self::assertStringNotContainsString(
                'was not run on the server',
                $row->content,
                'a screen-only command must never take the exec round trip',
            );
        }
        self::assertFalse($backend->remoteFeedPending());
        self::assertSame([], $this->fixture->backend->sent, 'no command.exec turn, no local turn');
        self::assertFalse($pumped->inFlight);
    }


    public function testACommandRefusedByABusyServerLandsAsAnErrorRow(): void
    {
        $host = $this->attached();
        [$chat, $backend] = $this->window($host, '/clear');

        // A real turn on the server first — the window's own attachment is
        // the one running it, so the server is busy when the command lands
        // and refuses it exactly as it refuses a second client's command.
        $own = $backend->completeInteractive([Message::user('holding the turn')], null, null, null, null, null);
        self::assertTrue(
            $this->until(fn (): bool => $this->fixture->backend->isRunning()),
            'the holding turn never started',
        );

        [$afterEnter, $msg] = $this->submitAndSettle($chat);
        self::assertInstanceOf(RemoteFeedPumpMsg::class, $msg);
        [$folded] = $afterEnter->update($msg);

        $contents = \array_map(static fn (Message $m): string => $m->content, $folded->history);
        self::assertSame('/clear', $contents[2] ?? '', 'the refusal still echoes what was typed');
        self::assertStringContainsString('was not run on the server', $contents[3] ?? '');
        self::assertStringContainsString('clear', $contents[3] ?? '', 'the row names the command');

        $this->fixture->backend->settle(Message::assistant('released'));
        $this->await($own);
    }

    public function testABranchMovesTheWindowOntoTheCopy(): void
    {
        $host = $this->attached();
        $first = (string) $host->sessionId();
        [$chat] = $this->window($host, '/branch');
        [$chat, $msg] = $this->submitAndSettle($chat);
        [$chat] = $chat->update($msg);

        $branch = (string) $host->sessionId();
        self::assertNotSame($first, $branch);
        self::assertSame($branch, $chat->currentSessionId());
        self::assertStringContainsString($branch, $chat->history[\count($chat->history) - 1]->content);

        // What the window sends now goes to the copy, and it hears its events.
        $reply = RemoteBackend::new($host)->completeInteractive([Message::user('on the copy')]);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()), 'the turn never started');
        self::assertTrue($this->fixture->hub->get($branch)?->isBusy());
        self::assertFalse($this->fixture->hub->get($first)?->isBusy());
        $this->fixture->backend->settle(Message::assistant('answered there'));
        self::assertSame('answered there', $this->await($reply)->content);
    }

    public function testACopyTheServerWillNotOpenLeavesTheWindowWhereItIs(): void
    {
        $host = $this->attached();
        $first = $host->sessionId();
        [$chat, $backend] = $this->window($host);

        $this->await($backend->landRemoteExec(['rows' => [], 'effects' => ['switch-session'], 'effectData' => ['sessionId' => 'ses_gone']], '/branch'));
        [$chat] = $chat->update(new RemoteFeedPumpMsg());

        self::assertSame($first, $host->sessionId());
        self::assertNull($chat->currentSessionId());
        self::assertStringContainsString('ses_gone', $chat->history[\count($chat->history) - 1]->content);
    }

    /** @return iterable<string, array{0: string}> */
    public static function commandsThatStartATurn(): iterable
    {
        yield 'init' => ['/init'];
        yield 'review' => ['/review'];
        yield 'pr' => ['/pr'];
        yield 'compress' => ['/compress'];
        yield 'new rule' => ['/newrule never use tabs'];
    }

    #[DataProvider('commandsThatStartATurn')]
    public function testTheWindowFollowsTheTurnItsOwnCommandStarted(string $command): void
    {
        $host = $this->attached();
        [$chat] = $this->window($host, $command);
        [$chat, $msg] = $this->submitAndSettle($chat);
        self::assertTrue($this->fixture->backend->isRunning(), 'the server runs the turn');
        // The question may be on the wire before the window follows the turn.
        $asked = $this->fixture->backend->ask('call-1', 'Bash', ['command' => 'make']);
        $this->fixture->run(0.05);

        [$chat, $cmd] = $chat->update($msg);
        self::assertTrue($chat->inFlight, 'the window shows the turn as its own');
        $landed = $this->start($cmd);
        $this->fixture->backend->token('half ');
        $this->fixture->run(0.05);
        [$chat] = $chat->update(new ToolEventPumpMsg());

        self::assertSame('Bash', $chat->pendingPermission()?->toolCall->name);
        self::assertCount(1, $this->fixture->backend->sent, 'the prompt went to the model once');
        [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertTrue($this->until(static fn (): bool => $asked->isSettled()), 'the answer never reached the server');

        $this->fixture->backend->settle(Message::assistant('all done'));
        self::assertTrue($this->until(static function () use ($landed): bool {
            return $landed->getArrayCopy() !== [];
        }), 'the turn never settled in the window');
        foreach ($landed as $settled) {
            [$chat] = $chat->update($settled);
        }
        self::assertFalse($chat->inFlight);
        $contents = \array_map(static fn (Message $m): string => $m->content, $chat->history);
        self::assertContains('all done', $contents);
        [$chat] = $chat->update(new RemoteFeedPumpMsg());
        self::assertCount(\count($contents), $chat->history, 'the turn is not drawn a second time as another client\'s');
    }

    /** @return iterable<string, array{0: ?string, 1: list<string>, 2: string, 3: string}> the scope typed after `e` (null: `a`), the grants, a call it covers and one it does not */
    public static function scopesOfAnAlways(): iterable
    {
        yield 'whole' => [null, ['Bash(git push)', 'Bash(git push *)'], 'git push --tags', 'git pull'];
        yield 'narrowed' => ['git push origin main', ['Bash(git push origin main)'], 'git push origin main', 'git push --force origin main'];
    }

    /** @param list<string> $granted */
    #[DataProvider('scopesOfAnAlways')]
    public function testAnAlwaysInTheTurnOfACommandIsGrantedByTheServerAlone(?string $scope, array $granted, string $covered, string $uncovered): void
    {
        $host = $this->attached();
        [$chat] = $this->window($host, '/newrule never use tabs');
        [$chat, $msg] = $this->submitAndSettle($chat);
        // On the wire before the window follows the turn, so the question is one it had to keep.
        $this->fixture->backend->ask('call-1', 'Bash', ['command' => 'git push origin main']);
        $this->fixture->run(0.05);
        [$chat, $cmd] = $chat->update($msg);
        $this->start($cmd);
        $this->fixture->run(0.05);
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertSame('git push origin main', $chat->pendingPermission()?->toolCall->arguments['command'] ?? null);

        if ($scope === null) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'a'));
        } else {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'e'));
            while ($chat->inputBuf !== '') {
                [$chat] = $chat->update(new KeyMsg(KeyType::Backspace));
            }
            [$chat] = self::typeInto($chat, $scope)->update(new KeyMsg(KeyType::Enter));
        }
        $told = "Allowed {$granted[\count($granted) - 1]} for this session — /permissions report to review or revoke";
        self::assertTrue($this->until(static function () use (&$chat, $told): bool {
            [$chat] = $chat->update(new ToolEventPumpMsg());

            return \in_array($told, \array_map(static fn (Message $row): string => $row->content, $chat->history), true);
        }), 'the server never said what it granted');
        self::assertSame($granted, $this->fixture->hub->get((string) $host->sessionId())?->grants()->patterns());
        self::assertSame([], $chat->permissionGrants(), 'the window keeps no grant of its own');

        $shown = static function (?string $askId) use (&$chat): bool {
            [$chat] = $chat->update(new ToolEventPumpMsg());

            return $chat->pendingPermission()?->pendingAsk?->askId === $askId;
        };
        $again = $this->fixture->backend->ask('call-2', 'Bash', ['command' => $covered]);
        self::assertTrue($this->until(static fn (): bool => $again->isSettled()), 'the server answers what it covers');
        $this->fixture->run(0.05);
        self::assertTrue($this->until(static fn (): bool => $shown(null)), 'and nobody is left with a prompt for it');
        $other = $this->fixture->backend->ask('call-3', 'Bash', ['command' => $uncovered]);
        self::assertTrue($this->until(static fn (): bool => $shown($other->askId)), 'what the grant does not cover is asked about');
        self::assertFalse($other->isSettled());
        self::assertCount(1, $this->fixture->backend->sent, 'the prompt went to the model once');
        $this->fixture->backend->settle(Message::assistant('done'));
    }

    public function testEscapeStopsTheTurnACommandStarted(): void
    {
        $host = $this->attached();
        [$chat] = $this->window($host, '/init');
        [$chat, $msg] = $this->submitAndSettle($chat);
        [$chat, $cmd] = $chat->update($msg);
        $this->start($cmd);
        $this->fixture->run(0.05);

        [$chat] = $chat->update(new KeyMsg(KeyType::Escape));
        [$chat] = $chat->update(new KeyMsg(KeyType::Escape));

        self::assertFalse($chat->inFlight);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->cancellation()?->isCancelled() === true), 'the turn still runs on the server');
    }

    public function testACommandStoppedBeforeItsAnswerLeavesNoTurnBehind(): void
    {
        $host = $this->attached();
        [$chat] = $this->window($host, '/init');
        [$chat, $cmd] = $chat->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($chat->inFlight);
        $landed = $this->start($cmd);
        [$chat] = $chat->update(new KeyMsg(KeyType::Escape));
        [$chat] = $chat->update(new KeyMsg(KeyType::Escape));
        self::assertTrue($this->until(static fn (): bool => $landed->getArrayCopy() !== []));
        [$chat] = $chat->update($landed[0]);

        self::assertFalse($chat->inFlight);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->cancellation()?->isCancelled() === true), 'the turn still runs on the server');
    }

    public function testAPromptTypedRightAfterABranchGoesToTheCopy(): void
    {
        $host = $this->attached();
        $first = (string) $host->sessionId();
        [$chat] = $this->window($host, '/branch');
        [$chat, $cmd] = $chat->update(new KeyMsg(KeyType::Enter));
        $landed = $this->start($cmd);

        // Sent and half typed before the server has said anything.
        $chat = self::typeInto($chat, 'on the copy');
        [$chat] = $chat->update(new KeyMsg(KeyType::Enter));
        $chat = self::typeInto($chat, 'and then');
        self::assertTrue($this->until(static fn (): bool => $landed->getArrayCopy() !== []));
        [$chat, $cmd] = $chat->update($landed[0]);
        $this->start($cmd);

        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()), 'the prompt was lost');
        self::assertNotSame($first, $host->sessionId());
        self::assertTrue($this->fixture->hub->get((string) $host->sessionId())?->isBusy());
        self::assertFalse($this->fixture->hub->get($first)?->isBusy());
        self::assertSame('and then', $chat->inputBuf);
        self::assertTrue($chat->inFlight);
        self::assertSame([], $chat->queuedPrompts());
        $this->fixture->backend->settle(Message::assistant('answered there'));
    }

    public function testAPromptSentWhileTheWindowMovesWaitsForTheMove(): void
    {
        $host = $this->attached();
        $first = (string) $host->sessionId();
        [, $backend] = $this->window($host);
        $copy = $host->call('session.fork', ['sessionId' => $first])->then(static function (array $answer) use ($backend): PromiseInterface {
            $backend->landRemoteExec(['rows' => [], 'effects' => ['switch-session'], 'effectData' => ['sessionId' => $answer['id']]], '/branch');

            return $backend->completeInteractive([Message::user('on the copy')]);
        });

        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()), 'the turn never started');
        self::assertFalse($this->fixture->hub->get($first)?->isBusy());
        $this->fixture->backend->settle(Message::assistant('answered there'));
        self::assertSame('answered there', $this->await($copy)->content);
    }

    public function testAStartedTurnNobodyFollowedIsDrawnWhenItIsOver(): void
    {
        $host = $this->attached();
        [$chat, $backend] = $this->window($host);
        $turn = AdoptableTurn::listen($host);
        self::assertNull($turn->turnId());
        self::assertSame([], $turn->take());

        $this->await($backend->execute('init', '', '/init', CancellationSource::new(), 7));
        self::assertSame([7], $backend->takeLandedCommands());
        self::assertSame([], $backend->takeLandedCommands());
        $backend->takeRemoteResults();
        $other = $backend->completeInteractive([Message::user('something else')]);
        $this->fixture->run(0.05);
        $this->fixture->backend->settle(Message::assistant('init is done'));
        self::assertTrue($this->until(static fn (): bool => $backend->remoteFeedPending()), 'the turn was never drawn');

        $contents = \array_map(static fn (Message $m): string => $m->content, $backend->drainRemoteFeed());
        self::assertContains('init is done', $contents);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()), 'the other prompt never ran');
        $this->fixture->backend->settle(Message::assistant('done too'));
        self::assertSame('done too', $this->await($other)->content);
    }

    public function testAProviderChosenInAnAttachedWindowIsTheServersToSwitch(): void
    {
        $host = $this->attached();
        [$chat, $backend] = $this->window($host, 'a draft');

        [$chat, $cmd] = $chat->switchProvider('no-such-provider');
        self::assertSame($backend, $chat->backend(), 'the window stays on the server');
        self::assertSame('a draft', $chat->inputBuf);
        $landed = $this->start($cmd);
        self::assertTrue($this->until(static fn (): bool => $landed->getArrayCopy() !== []));
        [$chat] = $chat->update($landed[0]);
        self::assertSame($backend, $chat->backend());
        self::assertStringContainsString('no-such-provider', $chat->history[\count($chat->history) - 1]->content, 'and says what the server answered');

        $own = $backend->completeInteractive([Message::user('still there')]);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()), 'the prompt did not reach the server');
        $this->fixture->backend->settle(Message::assistant('yes'));
        self::assertSame('yes', $this->await($own)->content);
    }

    public function testAnAttachedTerminalIsNotOfferedAProviderOfItsOwn(): void
    {
        [$chat, $backend] = $this->window($this->attached());
        $app = App::new(new EchoProvider(), 'test-model');
        $stamp = $this->sandbox . '/no-stamp';
        self::assertNotNull($app->firstRunWizardOfferCmd(true, $stamp), 'a local launch on this machine is offered the form');

        $attached = $app->withChat($chat);
        self::assertNull($attached->firstRunWizardOfferCmd(true, $stamp));

        // Nor does the palette row put it up.
        [$asked] = $attached->update(new OpenFirstRunWizardMsg());
        self::assertNull($asked->firstRunWizard);
        self::assertSame($backend, $asked->chat?->backend());
        self::assertStringContainsString('attached to a server', $asked->status);
    }

    public function testACommandBesideATurnLeavesItRunningAndTheDraftAlone(): void
    {
        $host = $this->attached();
        [$chat] = $this->window($host, 'work');
        [$chat, $cmd] = $chat->update(new KeyMsg(KeyType::Enter));
        $this->start($cmd);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));

        $chat = self::typeInto($chat, '/status');
        [$chat, $cmd] = $chat->update(new KeyMsg(KeyType::Enter));
        $landed = $this->start($cmd);
        $chat = self::typeInto($chat, 'half a thought');
        self::assertTrue($this->until(static fn (): bool => $landed->getArrayCopy() !== []));
        [$chat] = $chat->update($landed[0]);

        self::assertTrue($chat->inFlight, 'the turn is still running');
        self::assertSame('half a thought', $chat->inputBuf);
        $this->fixture->backend->settle(Message::assistant('done'));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private static function typeInto(Chat $chat, string $text): Chat
    {
        foreach (\mb_str_split($text) as $rune) {
            [$chat] = $chat->update(new KeyMsg($rune === ' ' ? KeyType::Space : KeyType::Char, $rune));
        }

        return $chat;
    }

    /**
     * Run $cmd as the program would; the messages its promises settle to
     * arrive in the answer.
     *
     * @return \ArrayObject<int, object>
     */
    private function start(?\Closure $cmd): \ArrayObject
    {
        /** @var \ArrayObject<int, object> $settled */
        $settled = new \ArrayObject();
        $run = static function (?\Closure $cmd) use (&$run, $settled): void {
            $msg = $cmd === null ? null : $cmd();
            if ($msg instanceof BatchMsg) {
                \array_map($run, $msg->cmds);
            } elseif ($msg instanceof AsyncCmd) {
                $msg->promise->then(static function (mixed $resolved) use ($settled): void {
                    if (\is_object($resolved)) {
                        $settled->append($resolved);
                    }
                });
            }
        };
        $run($cmd);

        return $settled;
    }

    /** @return array{0: Chat, 1: RemoteBackend} */
    private function window(RemoteSessionHost $host, string $draft = ''): array
    {
        $backend = RemoteBackend::new($host);
        $chat = (new Chat(
            history: [Message::user('hello'), Message::assistant('hi')],
            inputBuf: $draft,
            backend: $backend,
        ))->withSize(100, 30);

        return [$chat, $backend];
    }

    /**
     * Enter on a typed command, then wait for the exec round trip: the
     * remote arm answers with a promise command whose AsyncCmd resolves to
     * the pump message that applies the server's rows.
     *
     * @return array{0: Chat, 1: mixed}
     */
    private function submitAndSettle(Chat $chat): array
    {
        [$afterEnter, $cmd] = $chat->update(new KeyMsg(KeyType::Enter));
        self::assertInstanceOf(\Closure::class, $cmd, 'the remote arm returns a promise command');
        $async = $cmd();
        self::assertInstanceOf(AsyncCmd::class, $async);
        $msg = null;
        $async->promise->then(static function (mixed $resolved) use (&$msg): void {
            $msg = $resolved;
        });
        self::assertTrue(
            $this->until(function () use (&$msg): bool {
                return $msg !== null;
            }),
            'the command.exec reply never landed',
        );

        return [$afterEnter, $msg];
    }

    private function wsUrl(): string
    {
        return 'ws://127.0.0.1:' . $this->server->port() . '/ws';
    }

    private function attached(?string $target = null): RemoteSessionHost
    {
        $host = $this->await(Attach::connect($this->wsUrl(), self::ATTACH_TOKEN)->then(
            static fn (RemoteSessionHost $host): PromiseInterface => $host->hello()->then(static fn (): PromiseInterface => $host->open($target)),
        ));
        self::assertInstanceOf(RemoteSessionHost::class, $host, $host instanceof \Throwable ? $host->getMessage() : 'no answer');
        $this->hosts[] = $host;
        $this->fixture->run(0.05);

        return $host;
    }

    /** Run the loop until $condition holds (or five seconds pass); whether it did. */
    private function until(\Closure $condition, float $timeout = 5.0): bool
    {
        $deadline = \microtime(true) + $timeout;
        while (!$condition()) {
            if (\microtime(true) >= $deadline) {
                return false;
            }
            $this->fixture->run(0.01);
        }

        return true;
    }

    private function await(PromiseInterface $promise): mixed
    {
        return $this->fixture->await($promise);
    }
}
