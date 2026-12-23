<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\LateAnswer;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Backend\RemoteBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\ArgvParser;
use SugarCraft\Code\Cli\Attach;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\NonInteractive;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Events\StepStarted;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Host\RemoteSessionHost;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\StopAtRefusal;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Providers\ProviderFailureKind;
use SugarCraft\Code\Providers\WorkerFailureException;
use SugarCraft\Code\Server\Auth\AuthContext;
use SugarCraft\Code\Server\Auth\TokenStore;
use SugarCraft\Code\Server\DiscoveryFile;
use SugarCraft\Code\Server\Http\StaticFiles;
use SugarCraft\Code\Server\Server;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\StateDir;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\HostProc;
use SugarCraft\Code\Tools\ToolResult as EngineToolResult;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\ServeProtocol\Url\WebsocketUrl;

/**
 * Roadmap O-8a: the TUI as a client of a running `candy-code serve`.
 *
 * End to end over a real socket — {@see Attach::connect()}'s HTTP upgrade to
 * the server's `candy-code.v1` WebSocket, {@see RemoteSessionHost}'s
 * JSON-RPC, and a {@see RemoteBackend} turn projected back onto the callbacks
 * a Chat gets from a local engine turn: streamed text, tool rows, the step
 * frame, a permission question answered here or by another client first,
 * cancelling, and the one-shot completions an attachment refuses. Also the
 * CLI verb's refusals and the launch seams (`openSession`, the read-only
 * notice's attach offer).
 */
final class RemoteBackendTest extends TestCase
{
    private const ATTACH_TOKEN = 'abababababababababababababababababababababababababababababababab';

    private ProtocolFixture $fixture;

    private Server $server;

    /** @var list<RemoteSessionHost> */
    private array $hosts = [];

    /** The terminal of {@see terminalOn()}, as it stands. */
    private Chat $terminal;

    /** @var \ArrayObject<int, array{int, object}> what its turns report to it */
    private \ArrayObject $inbox;

    protected function setUp(): void
    {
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
        \putenv('CANDY_CODE_SERVER_DIR');
        \putenv('CANDY_CODE_SERVER_TOKEN');
    }

    public function testAttachConnectsSaysHelloAndOpensANewSession(): void
    {
        $host = $this->attached();

        self::assertTrue($host->isOpen());
        self::assertSame($this->fixture->root, $host->serverRoot());
        self::assertSame('bearer', $host->helloResult()['principal']['via'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $host->sessionId());
        self::assertSame([], $host->history());
        self::assertTrue($this->fixture->hub->isOpen((string) $host->sessionId()), 'subscribing opened the session on the server');
    }

    public function testAWrongTokenIsRefusedAtTheUpgrade(): void
    {
        $result = $this->await(Attach::connect($this->wsUrl(), \str_repeat('cd', 32)));

        self::assertInstanceOf(\RuntimeException::class, $result);
        self::assertStringContainsString('401', $result->getMessage());
    }

    public function testATurnRunsOnTheServerAndStreamsBackAsEngineEvents(): void
    {
        $host = $this->attached();
        $backend = RemoteBackend::new($host);
        $tokens = [];
        $events = [];
        $steps = [];

        $reply = $backend->completeInteractive(
            [Message::user('list the files')],
            static function (string $t) use (&$tokens): void {
                $tokens[] = $t;
            },
            null,
            static function (object $e) use (&$events): void {
                $events[] = $e;
            },
            null,
            static function (object $s) use (&$steps): void {
                $steps[] = $s;
            },
        );
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->sent !== []), 'the server never ran the prompt');
        self::assertSame(['list the files'], $this->fixture->backend->sent);

        $server = $this->fixture->backend;
        $session = $this->fixture->hub->get((string) $host->sessionId());
        self::assertNotNull($session);
        $server->token('Hel');
        $server->token('lo');
        $session->announce(SessionEvent::new(SessionEvent::TURN_STEP, (new StepStarted(1, 8))->toArray(), $session->sessionId(), $session->turnId()));
        $server->emit(new ToolStarted('c1', 'Bash', ['command' => 'ls']));
        $server->emit(new ToolFinished('c1', 'Bash', new EngineToolResult('c1', 'a.txt')));
        self::assertTrue($this->until(static function () use (&$events, &$tokens, &$steps): bool {
            return \count($events) === 2 && \count($tokens) === 2 && $steps !== [];
        }), 'the live events never arrived');
        $server->settle(Message::assistant('Hello'));

        $message = $this->await($reply);

        self::assertInstanceOf(Message::class, $message, $message instanceof \Throwable ? $message->getMessage() : '');
        self::assertSame('Hello', $message->content);
        self::assertSame(['Hel', 'lo'], $tokens);
        self::assertInstanceOf(ToolStarted::class, $events[0]);
        self::assertSame(['command' => 'ls'], $events[0]->arguments);
        self::assertInstanceOf(ToolFinished::class, $events[1]);
        self::assertSame('a.txt', $events[1]->result->content());
        self::assertFalse($events[1]->result->isError());
        self::assertCount(1, $steps);
        self::assertInstanceOf(StepStarted::class, $steps[0]);
        self::assertSame(8, $steps[0]->maxSteps);
    }

    public function testAFailedTurnComesBackWithItsReasonAndWhatItAsks(): void
    {
        $host = $this->attached();
        $ends = [];
        $host->onEvent(static function (array $envelope) use (&$ends): void {
            if ($envelope['type'] === SessionEvent::TURN_COMPLETED) {
                $ends[] = $envelope['data'];
            }
        });

        $reply = RemoteBackend::new($host)->completeInteractive([Message::user('go')]);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->sent !== []), 'the server never ran the prompt');
        $this->fixture->backend->fail(new WorkerFailureException('HTTP 401: no such key', ProviderFailureKind::Access));

        $failure = $this->await($reply);
        self::assertInstanceOf(\RuntimeException::class, $failure);
        self::assertSame('HTTP 401: no such key', $failure->getMessage());
        self::assertSame(ProviderFailureKind::Access, ProviderFailureKind::of($failure));
        self::assertSame(['HTTP 401: no such key', 'access'], [$ends[0]['error'], $ends[0]['errorKind']]);
    }

    public function testATextTheHarnessWroteReachesTheServerAsANotice(): void
    {
        $host = $this->attached();

        RemoteBackend::new($host)->completeInteractive([Message::user('keep working on @README.md')->withOrigin(RowOrigin::Notice)]);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->sent !== []), 'the server never ran the prompt');

        self::assertSame(RowOrigin::Notice, $this->fixture->backend->userMessages[0]->origin);
        self::assertSame([], $this->fixture->backend->userMessages[0]->attachments);
    }

    public function testAQuestionAnsweredHereReachesTheServersTurn(): void
    {
        $host = $this->attached();
        $asked = [];
        $resolved = [];
        $reply = RemoteBackend::new($host)->completeInteractive([Message::user('clean up')], null, null, static function (object $e) use (&$asked, &$resolved): void {
            if ($e instanceof PermissionAsked) {
                $asked[] = $e;
            } elseif ($e instanceof PermissionResolved) {
                $resolved[] = $e;
            }
        });
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));

        $serverAsk = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'rm build.log']);
        self::assertTrue($this->until(static function () use (&$asked): bool {
            return $asked !== [];
        }), 'the question never came up here');

        self::assertCount(1, $asked);
        self::assertSame($serverAsk->askId, $asked[0]->ask->askId);
        self::assertSame(['command' => 'rm build.log'], $asked[0]->ask->arguments);
        self::assertTrue($asked[0]->ask->offers(PermissionReply::Always));

        $asked[0]->ask->reply(PermissionReply::Once);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->settled !== []), 'the answer never reached the server');
        $this->fixture->run(0.05);

        self::assertCount(1, $this->fixture->backend->settled, 'the server\'s turn heard exactly one answer');
        self::assertSame(PermissionReply::Once, $this->fixture->backend->settled[0]->reply);
        self::assertSame(PermissionReply::Once, $resolved[0]->reply ?? null, 'the modal is told its question is settled');

        $this->fixture->backend->settle(Message::assistant('done'));
        self::assertSame('done', $this->await($reply)->content ?? null);
    }

    /** The server refuses what the turn asks after it; this terminal only says that it is to. */
    public function testARefusalThatStopsTheTurnReachesTheServerAsOne(): void
    {
        $turn = CancellationSource::new();
        [$asked] = $this->turnOf($this->attached(), $turn);
        $this->fixture->backend->ask('c1', 'Bash', ['command' => 'rm -r build']);
        self::assertTrue($this->until(static fn (): bool => $asked->count() === 1), 'the question never came up here');

        StopAtRefusal::begin($turn);
        $asked[0]->ask->reply(PermissionReply::Reject, byUser: true);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->settled !== []));

        self::assertSame(PermissionReply::Reject, $this->fixture->backend->settled[0]->reply);
        self::assertTrue(StopAtRefusal::holds($this->fixture->backend->cancellation()));
        self::assertTrue($this->fixture->backend->cancellation()?->isSoftCancelled());
    }

    public function testAQuestionAnsweredByAnotherClientFirstComesDownHere(): void
    {
        $host = $this->attached();
        $sessionId = (string) $host->sessionId();
        $asked = [];
        $resolved = [];
        RemoteBackend::new($host)->completeInteractive([Message::user('clean up')], null, null, static function (object $e) use (&$asked, &$resolved): void {
            if ($e instanceof PermissionAsked) {
                $asked[] = $e;
            } elseif ($e instanceof PermissionResolved) {
                $resolved[] = $e;
            }
        })->then(null, static function (): void {
            // Still running when the test ends; the teardown's close rejects it.
        });
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));
        $serverAsk = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'rm -r build']);
        self::assertTrue($this->until(static function () use (&$asked): bool {
            return $asked !== [];
        }), 'the question never came up here');
        self::assertCount(1, $asked);

        $browser = $this->fixture->client('browser');
        $browser->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $serverAsk->askId, 'reply' => 'reject', 'note' => 'not now', 'byUser' => true]);
        self::assertTrue($this->until(static function () use (&$resolved): bool {
            return $resolved !== [];
        }), 'the other client\'s answer never came down here');
        $this->fixture->run(0.05);

        self::assertTrue($asked[0]->ask->isSettled(), 'the local question is settled by the other client\'s answer');
        self::assertCount(1, $resolved);
        self::assertSame(PermissionReply::Reject, $resolved[0]->reply);
        self::assertSame('not now', $resolved[0]->note);
        self::assertTrue($resolved[0]->byUser, 'who refused comes down with the answer');
        self::assertSame('Bash: already answered elsewhere — refused (not now)', $resolved[0]->notice);
        self::assertCount(1, $this->fixture->backend->settled, 'nothing was answered twice');
    }

    /**
     * The person here answers a question somebody else has answered already:
     * the prompt came down on their key, so nothing but this says that the
     * call they allowed was refused.
     */
    public function testTheRefusalOfALateAnswerIsWhatIsReported(): void
    {
        $terminal = $this->attached();
        [$asked, $resolved] = $this->turnOf($terminal);
        $this->fixture->backend->ask('c1', 'Bash', ['command' => 'rm -r build']);
        $this->fixture->backend->ask('c2', 'Bash', ['command' => 'rm -r dist']);
        self::assertTrue($this->until(static fn (): bool => $asked->count() === 2), 'the questions never came up here');

        // Answered in the server's own process, so no frame of it is here yet.
        $served = $this->fixture->hub->get((string) $terminal->sessionId());
        self::assertNotNull($served);
        $served->answer($asked[0]->ask->askId, PermissionReply::Always, byUser: true);
        $served->answer($asked[1]->ask->askId, PermissionReply::Reject, 'keep it', byUser: true);
        $asked[0]->ask->reply(PermissionReply::Reject, byUser: true);
        $asked[1]->ask->reply(PermissionReply::Always);
        self::assertTrue($this->until(static fn (): bool => $resolved->count() === 2), 'an answer was left without its outcome');
        $this->fixture->run(0.05);

        self::assertCount(2, $resolved, 'each is settled once');
        self::assertSame([PermissionReply::Always, PermissionReply::Reject], [$resolved[0]->reply, $resolved[1]->reply]);
        self::assertSame('Bash: already answered elsewhere — allowed for this session', $resolved[0]->notice);
        self::assertSame('Bash: already answered elsewhere — refused (keep it)', $resolved[1]->notice);
    }

    /** An answer the server has no question for did not count either, and an answer that did says nothing. */
    public function testAnAnswerThatDidNotCountSaysSo(): void
    {
        $terminal = $this->attached();
        [$asked, $resolved] = $this->turnOf($terminal);
        $this->fixture->backend->ask('c1', 'Bash', ['command' => 'rm -r build']);
        self::assertTrue($this->until(static fn (): bool => $asked->count() === 1), 'the question never came up here');
        $asked[0]->ask->reply(PermissionReply::Once);
        self::assertTrue($this->until(static fn (): bool => $resolved->count() === 1));
        self::assertSame(PermissionReply::Once, $resolved[0]->reply);
        self::assertSame('', $resolved[0]->notice);

        $gone = RpcError::notFound('no open question a1', 'ask_not_found');
        $late = LateAnswer::refused(PermissionResolved::replied('a1', PermissionReply::Once), 'Bash', $gone);
        self::assertTrue($late->cancelled, 'nobody answered it');
        self::assertSame('Your answer for Bash did not count: no open question a1', $late->notice);
        $abandoned = LateAnswer::refused(PermissionResolved::replied('a1', PermissionReply::Reject, 'abandoned'), 'Bash', $gone);
        self::assertSame('', $abandoned->notice, 'the program\'s own refusal is no news');
    }

    /**
     * A turn of $host, with what it asks and how that is settled.
     *
     * @return array{0: \ArrayObject<int, PermissionAsked>, 1: \ArrayObject<int, PermissionResolved>}
     */
    private function turnOf(RemoteSessionHost $host, ?CancellationSource $turn = null): array
    {
        $asked = new \ArrayObject();
        $resolved = new \ArrayObject();
        RemoteBackend::new($host)->completeInteractive([Message::user('clean up')], null, $turn, static function (object $e) use ($asked, $resolved): void {
            if ($e instanceof PermissionAsked) {
                $asked[] = $e;
            } elseif ($e instanceof PermissionResolved) {
                $resolved[] = $e;
            }
        })->then(null, static function (): void {
            // Still running when the test ends; the teardown's close rejects it.
        });
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));

        return [$asked, $resolved];
    }

    /**
     * The turn on the server tells its model who refused, so the attached
     * terminal has to say when it was the person at it.
     */
    public function testARefusalHereTellsTheServerWhetherAPersonMadeIt(): void
    {
        $host = $this->attached();
        $asked = [];
        RemoteBackend::new($host)->completeInteractive([Message::user('clean up')], null, null, static function (object $e) use (&$asked): void {
            if ($e instanceof PermissionAsked) {
                $asked[] = $e;
            }
        })->then(null, static function (): void {
            // Still running when the test ends; the teardown's close rejects it.
        });
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));
        $this->fixture->backend->ask('c1', 'Bash', ['command' => 'rm -r build']);
        $this->fixture->backend->ask('c2', 'Bash', ['command' => 'rm -r dist']);
        self::assertTrue($this->until(static function () use (&$asked): bool {
            return \count($asked) === 2;
        }), 'the questions never came up here');

        $asked[0]->ask->reply(PermissionReply::Reject, 'keep it', byUser: true);
        $asked[1]->ask->reply(PermissionReply::Reject, 'the turn this question belonged to was abandoned');
        self::assertTrue($this->until(fn (): bool => \count($this->fixture->backend->settled) === 2), 'the answers never reached the server');

        $byUser = [];
        foreach ($this->fixture->backend->settled as $resolution) {
            $byUser[$resolution->note] = $resolution->byUser;
        }
        self::assertSame(['keep it' => true, 'the turn this question belonged to was abandoned' => false], $byUser);
    }

    /** A policy question names what an `always` covers, and the scope chosen here is what the server grants. */
    public function testTheScopeChosenHereReachesTheServer(): void
    {
        $host = $this->attached();
        $asked = [];
        RemoteBackend::new($host)->completeInteractive([Message::user('edit the policy')], null, null, static function (object $e) use (&$asked): void {
            if ($e instanceof PermissionAsked) {
                $asked[] = $e;
            }
        })->then(null, static function (): void {
            // Still running when the test ends; the teardown's close rejects it.
        });
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));
        $scope = ['files' => ['/p/AGENTS.md'], 'dirs' => ['/p/.candy-code'], 'globs' => []];
        $this->fixture->backend->policyAsk('c1', 'Edit', ['file_path' => '/p/AGENTS.md'], $scope);
        self::assertTrue($this->until(static function () use (&$asked): bool {
            return $asked !== [];
        }), 'the question never came up here');
        self::assertSame($scope, $asked[0]->ask->policyScope);

        $asked[0]->ask->reply(PermissionReply::Always, scope: 'dir');
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->settled !== []), 'the answer never reached the server');

        self::assertSame('dir', $this->fixture->backend->settled[0]->scope);
    }

    /**
     * Two browser windows and this terminal answer in the same moment, none of
     * them knowing of the others: one answer counts, everybody else is told
     * which, and the tool hears it once.
     */
    public function testOneAnswerCountsWhenTwoBrowsersAndTheTerminalAnswerAtOnce(): void
    {
        $terminal = $this->attached();
        $sessionId = (string) $terminal->sessionId();
        $browsers = [$this->attached($sessionId), $this->attached($sessionId)];
        $asked = [];
        RemoteBackend::new($terminal)->completeInteractive([Message::user('clean up')], null, null, static function (object $e) use (&$asked): void {
            if ($e instanceof PermissionAsked) {
                $asked[] = $e;
            }
        })->then(null, static function (): void {
            // Still running when the test ends; the teardown's close rejects it.
        });
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));
        $serverAsk = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'rm -r build']);
        self::assertTrue($this->until(static function () use (&$asked): bool {
            return $asked !== [];
        }), 'the question never came up here');

        // No loop turn between the three: each is sent before any is heard.
        $asked[0]->ask->reply(PermissionReply::Once);
        $applied = [];
        $refused = [];
        foreach ([PermissionReply::Reject, PermissionReply::Always] as $i => $reply) {
            $browsers[$i]->answerPermission($serverAsk->askId, $reply, byUser: true)->then(
                static function (array $result) use (&$applied): void {
                    $applied[] = $result['reply'];
                },
                static function (\Throwable $error) use (&$refused): void {
                    self::assertInstanceOf(RpcError::class, $error);
                    $refused[] = ['kind' => $error->kind] + $error->data;
                },
            );
        }
        self::assertTrue($this->until(static function () use (&$applied, &$refused): bool {
            return \count($applied) + \count($refused) === 2;
        }), 'a browser was left without an answer');
        $this->fixture->run(0.05);

        self::assertCount(1, $this->fixture->backend->settled, 'the tool hears one answer');
        $counted = $this->fixture->backend->settled[0]->reply->value;
        self::assertLessThanOrEqual(1, \count($applied));
        self::assertSame($applied === [] ? PermissionReply::Once->value : $applied[0], $counted, 'the one that was told it won did');
        foreach ($refused as $data) {
            self::assertSame('already_resolved', $data['kind'] ?? null);
            self::assertSame($counted, $data['resolved']['reply'] ?? null, 'and the others are told what was answered');
        }
    }

    /**
     * The server took another client's refusal: the `always` pressed here
     * was never granted by anybody, so nothing may answer the next push.
     */
    public function testAnAlwaysThatLostLeavesNothingAtTheTerminal(): void
    {
        $served = $this->terminalOn($this->attached());
        foreach (['a', 'p'] as $key) {
            $ask = $this->fixture->backend->ask("lost-{$key}", 'Bash', ['command' => 'git push']);
            $this->untilAsked($ask);
            // Answered in the server's own process, so no frame of it is here yet.
            $served->answer($ask->askId, PermissionReply::Reject, 'not now', byUser: true);
            $this->press($key);
            $this->untilTold('Bash: already answered elsewhere — refused (not now)');

            self::assertStringNotContainsString('Allowed', \implode("\n", $this->told()), $key);
            self::assertSame([], $this->terminal->permissionGrants(), $key);
            self::assertFileDoesNotExist($this->fixture->dir . '/config.json', $key);
        }

        $next = $this->fixture->backend->ask('next', 'Bash', ['command' => 'git push']);
        $this->untilAsked($next);
        self::assertFalse($next->isSettled(), 'the next push is asked about');
    }

    /** The grant is the server's: it answers from it, and revoking it there is the end of it. */
    public function testAnAlwaysThatCountedIsTheServersToRememberAndToForget(): void
    {
        $terminal = $this->attached();
        $this->terminalOn($terminal);
        $this->untilAsked($this->fixture->backend->ask('c1', 'Bash', ['command' => 'git push']));
        $this->press('a');
        self::assertSame([], $this->told(), 'nothing is allowed before the server says so');
        $this->untilTold('Allowed Bash(git push *) for this session — /permissions report to review or revoke');
        self::assertSame([], $this->terminal->permissionGrants());

        $covered = $this->fixture->backend->ask('c2', 'Bash', ['command' => 'git push --tags']);
        self::assertTrue($this->until(static fn (): bool => $covered->isSettled()), 'the server answers it itself');
        self::assertSame(PermissionReply::Once, $covered->resolution()?->reply);
        self::assertTrue($this->until(fn (): bool => $this->pumped()->terminal->pendingPermission() === null), 'and nobody is left with a prompt for it');

        // The command waits for the end of the turn.
        $this->fixture->backend->settle(Message::assistant('done'));
        self::assertTrue($this->until(fn (): bool => !$this->fixture->backend->isRunning()));
        $this->fixture->run(0.05);
        $this->fixture->client('browser')->call('command.exec', ['sessionId' => $terminal->sessionId(), 'name' => 'permissions', 'args' => 'revoke all']);
        $this->turnAtTheTerminal($terminal);
        $next = $this->fixture->backend->ask('c3', 'Bash', ['command' => 'git push']);
        $this->untilAsked($next);
        self::assertFalse($next->isSettled(), 'and once revoked nobody answers for it');
    }

    /** The paths of a protect-files answer are the server's too. */
    public function testAPolicyPathIsGrantedByTheServerOrNotAtAll(): void
    {
        $served = $this->terminalOn($this->attached());
        $scope = ['files' => ['/p/AGENTS.md'], 'dirs' => [], 'globs' => []];
        $put = fn (string $id): PendingAsk => $this->fixture->backend->policyAsk($id, 'Edit', ['file_path' => '/p/AGENTS.md', 'id' => $id], $scope);

        $lost = $put('c1');
        $this->untilAsked($lost);
        $served->answer($lost->askId, PermissionReply::Once);
        $this->press('a');
        $this->untilTold('Edit: already answered elsewhere — allowed once');
        self::assertCount(1, $this->told());

        $counts = $put('c2');
        $this->untilAsked($counts);
        self::assertFalse($counts->isSettled(), 'the answer that lost granted no path');
        $this->press('a');
        $this->untilTold('Allowed changes to /p/AGENTS.md for this session (not saved) — /permissions report to review or revoke');
        $covered = $put('c3');
        self::assertTrue($this->until(static fn (): bool => $covered->isSettled()), 'the server answers it itself');
    }

    /** `p` is written where the rules are the server's, on the answer that counted. */
    public function testASavedAlwaysIsWrittenByTheServerThatTookIt(): void
    {
        $this->terminalOn($this->attached());
        $this->untilAsked($this->fixture->backend->ask('c1', 'Bash', ['command' => 'git push']));
        $this->press('p');
        self::assertFileDoesNotExist($this->fixture->dir . '/config.json', 'the key alone saves nothing');
        self::assertTrue($this->until(fn (): bool => $this->pumped()->told() !== []));

        self::assertStringContainsString('saved to', $this->told()[0]);
        self::assertStringContainsString('Bash(git push *)', (string) \file_get_contents($this->fixture->dir . '/config.json'));
        self::assertCount(1, $this->told(), 'one row says it all');
    }

    /** `e` narrows on the server what it granted, and the row says what that was. */
    public function testAScopeNarrowedHereIsWhatTheServerGrants(): void
    {
        $served = $this->terminalOn($this->attached());
        $this->untilAsked($this->fixture->backend->ask('c1', 'Bash', ['command' => 'git push origin main']));
        $this->press('e');
        self::assertSame('git push *', $this->terminal->inputBuf);
        $this->enterScope('git *');
        self::assertStringStartsWith('That allows more than was offered', (string) $this->terminal->permissionScopeError());

        $this->enterScope('git push origin main');
        $this->untilTold('Allowed Bash(git push origin main) for this session — /permissions report to review or revoke');
        self::assertSame(['Bash(git push origin main)'], $served->grants()->patterns());

        $forced = $this->fixture->backend->ask('c2', 'Bash', ['command' => 'git push --force origin main']);
        $this->untilAsked($forced);
        self::assertFalse($forced->isSettled(), 'a forced push is asked about');
    }

    /** Two questions wait and a browser answers the one that is up: the next one comes up without a key. */
    public function testAQuestionSettledElsewhereMakesRoomForTheNextOne(): void
    {
        $served = $this->terminalOn($this->attached());
        $first = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'rm -r build']);
        $this->untilAsked($first);
        $second = $this->fixture->backend->ask('c2', 'Bash', ['command' => 'rm -r dist']);
        self::assertTrue($this->until(fn (): bool => \count($this->pumped()->inbox) === 1), 'the second question never came');
        self::assertSame($first->askId, $this->terminal->pendingPermission()?->pendingAsk?->askId, 'one at a time');

        $served->answer($first->askId, PermissionReply::Reject, 'keep it', byUser: true);
        $this->untilAsked($second);
        self::assertSame(['Bash: already answered elsewhere — refused (keep it)'], $this->told());
        $this->press('y');
        self::assertTrue($this->until(static fn (): bool => $second->isSettled()));
        self::assertSame(PermissionReply::Once, $second->resolution()?->reply);
    }

    /** The server decides: what it refuses is told here, and its question is put again. */
    public function testAScopeTheServerRefusesLeavesItsQuestionUp(): void
    {
        $served = $this->terminalOn($this->attached());
        $ask = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'git push origin main']);
        $this->untilAsked($ask);
        $first = $this->terminal->pendingPermission()?->pendingAsk;
        $first?->reply(PermissionReply::Always, pattern: 'git *');
        self::assertTrue($this->until(fn (): bool => $this->pumped()->told() !== []));

        self::assertStringStartsWith('Your answer for Bash did not count: That allows more than was offered', $this->told()[0]);
        $this->untilAsked($ask);
        self::assertNotSame($first, $this->terminal->pendingPermission()?->pendingAsk, 'one that can still be answered');
        self::assertSame([], $served->grants()->patterns());
        $this->press('y');
        self::assertTrue($this->until(static fn (): bool => $ask->isSettled()));
    }

    /** A server from before the narrower scope would grant the whole offer in its place, so none is taken for it. */
    public function testAServerThatDoesNotOfferItIsSentNoScope(): void
    {
        foreach (['git push *' => ['edit' => 'git push *'], '' => []] as $box => $marker) {
            $ask = PendingAsk::fromFrame([
                'askId' => PendingAsk::askId('c1', 'Bash', []), 'toolCallId' => 'c1', 'tool' => 'Bash', 'arguments' => ['command' => 'git push origin main'], 'reason' => '', 'source' => 'gate',
                'suggestions' => ['once', 'always', 'reject'], 'alwaysScope' => ['tool' => 'Bash', 'pattern' => 'Bash(git push *)'] + $marker, 'askedAt' => \time(),
            ], static function (): void {
            })?->keepOnServer();
            self::assertNotNull($ask);
            $chat = new Chat(history: [Message::user('go')], inFlight: true, generation: 1, liveToolEvents: new \ArrayObject([[1, new PermissionAsked($ask)]]));
            [$chat] = $chat->update(new ToolEventPumpMsg());
            self::assertSame($ask, $chat->pendingPermission()?->pendingAsk);
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'e'));
            self::assertSame($box, $chat->inputBuf);
            self::assertFalse($ask->isSettled());
        }
    }

    public function testWhatAServerSaysItGrantedIsWhatIsReported(): void
    {
        $ask = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'git push']);
        $given = PermissionResolved::replied($ask->askId, PermissionReply::Always)->withNotice('coder asked');
        $notice = static fn (array $result, PermissionResolved $of): string => LateAnswer::counted($of, $ask, $result)->notice;

        self::assertStringStartsWith('Allowed Bash(git push origin main) for this session', $notice(['reply' => 'always', 'granted' => 'Bash(git push origin main)'], $given));
        self::assertStringEndsWith("\ncoder asked", $notice(['reply' => 'always', 'granted' => 'Bash(git push origin main)'], $given), 'what the prompt had to add follows');
        self::assertStringStartsWith('Allowed Bash(git push *) for this session', $notice(['reply' => 'always'], $given), 'a server that does not name it granted what it offered');
        $once = LateAnswer::counted($given->withSave(), $ask, ['reply' => 'once', 'saved' => 'not saved']);
        self::assertSame([PermissionReply::Once, 'not saved'], [$once->reply, $once->notice], 'allowed once is no grant');
    }

    /**
     * A Chat attached to $host with a turn running; the server's side of it.
     */
    private function terminalOn(RemoteSessionHost $host): \SugarCraft\Code\Host\SessionHost
    {
        $this->inbox = new \ArrayObject();
        $this->terminal = new Chat(history: [Message::user('clean up')], backend: RemoteBackend::new($host), inFlight: true, generation: 1, liveToolEvents: $this->inbox);
        $this->turnAtTheTerminal($host);
        $served = $this->fixture->hub->get((string) $host->sessionId());
        self::assertNotNull($served);

        return $served;
    }

    private function turnAtTheTerminal(RemoteSessionHost $host): void
    {
        RemoteBackend::new($host)->completeInteractive([Message::user('clean up')], null, null, function (object $e): void {
            $this->inbox[] = [1, $e];
        })->then(null, static function (): void {
            // Still running when the test ends; the teardown's close rejects it.
        });
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));
    }

    private function press(string $key): void
    {
        [$this->terminal] = $this->terminal->update(new KeyMsg(KeyType::Char, $key));
    }

    private function enterScope(string $scope): void
    {
        while ($this->terminal->inputBuf !== '') {
            [$this->terminal] = $this->terminal->update(new KeyMsg(KeyType::Backspace));
        }
        foreach (\str_split($scope) as $rune) {
            [$this->terminal] = $this->terminal->update($rune === ' ' ? new KeyMsg(KeyType::Space, ' ') : new KeyMsg(KeyType::Char, $rune));
        }
        [$this->terminal] = $this->terminal->update(new KeyMsg(KeyType::Enter, ''));
    }

    private function pumped(): self
    {
        [$this->terminal] = $this->terminal->update(new ToolEventPumpMsg());

        return $this;
    }

    private function untilAsked(PendingAsk $ask): void
    {
        self::assertTrue($this->until(fn (): bool => $this->pumped()->terminal->pendingPermission()?->pendingAsk?->askId === $ask->askId), 'the question never came up here');
    }

    private function untilTold(string $notice): void
    {
        self::assertTrue($this->until(fn (): bool => \in_array($notice, $this->pumped()->told(), true)), $notice . ' / ' . \implode("\n", $this->told()));
    }

    /** @return list<string> the rows this terminal added for the person at it */
    private function told(): array
    {
        return \array_values(\array_map(
            static fn (Message $row): string => $row->content,
            \array_filter($this->terminal->history, static fn (Message $row): bool => $row->uiOnly),
        ));
    }

    public function testEscapeEscapeCancelsTheServersTurn(): void
    {
        $host = $this->attached();
        $token = new CancellationSource();
        $reply = RemoteBackend::new($host)->completeInteractive([Message::user('long job')], null, $token);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));

        $token->cancel();
        $result = $this->await($reply);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->cancellation()?->isCancelled() === true), 'the server\'s turn was never cancelled');

        self::assertInstanceOf(\RuntimeException::class, $result);
        self::assertSame('cancelled', $result->getMessage());
        self::assertTrue($this->fixture->backend->cancellation()?->isCancelled(), 'the server\'s turn was cancelled');
        self::assertFalse($this->fixture->hub->get((string) $host->sessionId())?->isBusy());
    }

    public function testOneShotCompletionsAreRefusedOnAnAttachment(): void
    {
        $backend = RemoteBackend::new($this->attached());

        $result = $this->await($backend->completeAsync([Message::user('title this')]));

        self::assertInstanceOf(\RuntimeException::class, $result);
        self::assertSame(RemoteBackend::ONE_SHOT_REFUSAL, $result->getMessage());
        $this->expectExceptionMessage(RemoteBackend::ONE_SHOT_REFUSAL);
        $backend->complete([Message::user('summarise')]);
    }

    public function testAnExistingSessionOpensFromItsSnapshotByUniquePrefix(): void
    {
        $first = $this->attached();
        $id = (string) $first->sessionId();
        $reply = RemoteBackend::new($first)->completeInteractive([Message::user('remember the plan')]);
        self::assertTrue($this->until(fn (): bool => $this->fixture->backend->isRunning()));
        $this->fixture->backend->settle(Message::assistant('noted'));
        self::assertSame('noted', $this->await($reply)->content ?? null);
        $first->close();
        $this->fixture->run(0.05);

        $second = $this->attached(\substr($id, 0, 6));

        self::assertSame($id, $second->sessionId());
        $contents = \array_map(static fn (Message $m): string => $m->content, $second->history());
        self::assertContains('remember the plan', $contents);
        self::assertContains('noted', $contents);
    }

    public function testATargetIsAnIdANameOrOneUniquePrefix(): void
    {
        $rows = [['id' => 'abc123', 'name' => 'alpha'], ['id' => 'abd456', 'name' => 'beta'], ['id' => 'ffff', 'name' => 'abc123x']];

        self::assertSame('abd456', RemoteSessionHost::resolveTarget($rows, 'abd456')['id']);
        self::assertSame('abc123', RemoteSessionHost::resolveTarget($rows, 'alpha')['id']);
        self::assertSame('abd456', RemoteSessionHost::resolveTarget($rows, 'abd')['id']);

        try {
            RemoteSessionHost::resolveTarget($rows, 'ab');
            self::fail('an ambiguous prefix resolved');
        } catch (RpcError $e) {
            self::assertSame('ambiguous', $e->kind);
            self::assertStringContainsString('abc123, abd456', $e->getMessage());
        }

        $this->expectException(RpcError::class);
        RemoteSessionHost::resolveTarget($rows, 'zz');
    }

    public function testBootstrapOpensTheAttachedSessionWithoutTouchingTheLocalStore(): void
    {
        $host = $this->attached();
        RemoteSessionHost::useForLaunch($host);
        $before = \count($this->fixture->store->listSessions(100));

        $opened = Bootstrap::openSession($this->fixture->store);

        self::assertSame($host->sessionId(), $opened['id']);
        self::assertSame([], $opened['history']);
        self::assertFalse($opened['picker']);
        self::assertCount($before, $this->fixture->store->listSessions(100), 'no local row was created');
        self::assertTrue(RemoteSessionHost::isAttachedTo($host->sessionId()));
        self::assertFalse(RemoteSessionHost::isAttachedTo('someone-else'));
    }

    public function testTheReadOnlyNoticeOffersAttachWhenTheServerHoldsTheSession(): void
    {
        $state = StateDir::open($this->fixture->dir . '/state');
        DiscoveryFile::forThisProcess('test', 'http://127.0.0.1:7420', '127.0.0.1', 7420, $this->fixture->root, false, null)->write($state);
        \putenv('CANDY_CODE_SERVER_DIR=' . $state->path);

        $offer = Attach::lockHolderOffer('5e55', (int) \getmypid());

        self::assertSame('The candy-code server at http://127.0.0.1:7420 has it open: `candy-code attach 5e55` drives it from this terminal.', $offer);
        self::assertNull(Attach::lockHolderOffer('5e55', (int) \getmypid() + 1), 'another TUI holding the lock gets no offer');
        self::assertNull(Attach::lockHolderOffer('5e55', null));
    }

    public function testTheVerbRefusesUsageErrorsAndSaysWhenNoServerRuns(): void
    {
        self::assertSame(NonInteractive::EXIT_CONFIG, $this->runVerb(['attach', 'a', 'b']));
        self::assertSame(NonInteractive::EXIT_CONFIG, $this->runVerb(['attach', '--url', 'ftp://x']));
        self::assertSame(NonInteractive::EXIT_CONFIG, $this->runVerb(['--output-format', 'json', 'attach']));
        self::assertSame(['--url' => 'http://h:1'], ArgvParser::parse(['candy-code', 'attach', '--url', 'http://h:1'])->subcommandFlags);

        \putenv('CANDY_CODE_SERVER_DIR=' . $this->fixture->dir . '/no-server');
        self::assertSame(NonInteractive::EXIT_FAILURE, $this->runVerb(['attach']));
    }

    public function testAddressesBecomeTheWebSocketUrl(): void
    {
        self::assertSame('ws://127.0.0.1:7420/ws', Attach::websocketUrl('http://127.0.0.1:7420'));
        self::assertSame('ws://127.0.0.1:7420/ws', Attach::websocketUrl('http://127.0.0.1:7420/#code=abc'));
        self::assertSame('wss://agent.example.com/ws', Attach::websocketUrl('https://agent.example.com/'));
        self::assertSame('ws://[::1]:9/ws', Attach::websocketUrl('ws://[::1]:9/ws'));
        self::assertNull(Attach::websocketUrl('ftp://x'));
        self::assertNull(Attach::websocketUrl('not a url'));
    }

    /**
     * `Attach::websocketUrl` delegates to the library's `WebsocketUrl`, which
     * refuses a bracketed host that is not an IPv6 literal. The old body built
     * `ws://[abc]:8080/ws` for it, and that address was never dialable.
     */
    public function testAMalformedBracketedHostIsRefusedByTheLibraryAnswer(): void
    {
        self::assertNull(WebsocketUrl::from('http://[abc]:8080'));
        self::assertNull(Attach::websocketUrl('http://[abc]:8080'));
        self::assertSame(WebsocketUrl::from('ws://[::1]:9/ws'), Attach::websocketUrl('ws://[::1]:9/ws'));

        // The verb answers the same usage error it gives any bad address, and does not dial.
        // Its refusal goes to STDERR, which ob_start() cannot capture, so the verb runs as a child
        // process: the exact stderr proves the usage path ran and no connect error followed it.
        $child = $this->runBinary(['attach', '--url', 'http://[abc]:8080']);
        self::assertSame(NonInteractive::EXIT_CONFIG, $child['code']);
        self::assertSame('', $child['stdout']);
        [$badUrl, $usage] = Lang::inLocale('en', static fn (): array => [
            Lang::t('cli.attach.bad_url', ['url' => 'http://[abc]:8080']),
            Lang::t('cli.attach.usage'),
        ]);
        self::assertSame('candy-code: ' . $badUrl . "\n" . $usage . "\n", $child['stderr']);
    }

    /**
     * A live server whose discovery record names an address the library refuses. The
     * record branch used to cast that null to '' and dial `tcp://:80`, so the connect
     * error named neither the record nor the bad host. It now says what the record
     * names, and does not dial.
     */
    public function testADiscoveryRecordNamingAnUnusableAddressSaysSoAndDoesNotDial(): void
    {
        $state = StateDir::open($this->fixture->dir . '/state');
        DiscoveryFile::forThisProcess('test', 'http://[abc]:7420', '127.0.0.1', 7420, $this->fixture->root, false, null)->write($state);

        $child = $this->runBinary(['attach'], ['CANDY_CODE_SERVER_DIR' => $state->path]);
        self::assertSame(NonInteractive::EXIT_FAILURE, $child['code']);
        self::assertSame('', $child['stdout']);
        $reason = Lang::inLocale('en', static fn (): string => Lang::t('cli.attach.bad_record_url', ['url' => 'http://[abc]:7420']));
        self::assertSame('candy-code attach: ' . $reason . "\n", $child['stderr']);
        self::assertStringNotContainsString('tcp://', $child['stderr'], 'the verb must not dial an empty target');
    }

    // ── helpers ──────────────────────────────────────────────────────────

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
        // Let the subscription go live before the test acts on it.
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

    /** @param list<string> $argv */
    private function runVerb(array $argv): int
    {
        $args = ArgvParser::parse(['candy-code', ...$argv]);
        \ob_start();
        try {
            return Attach::run($args);
        } finally {
            \ob_end_clean();
        }
    }

    /**
     * Run `bin/candy-code` with $argv in a child process and read back its exit
     * code and both streams. The child gets a C locale (so the English catalogue
     * is the one it prints), stdin from /dev/null, and this test's temp directory
     * as HOME, so nothing it touches is the developer's real home.
     *
     * @param list<string> $argv
     * @param array<string, string> $extraEnv
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runBinary(array $argv, array $extraEnv = []): array
    {
        $bin = \dirname(__DIR__, 2) . '/bin/candy-code';
        $env = ['LC_ALL' => 'C.UTF-8', 'PATH' => (string) \getenv('PATH'), 'HOME' => $this->fixture->dir, ...$extraEnv];
        $process = \proc_open([\PHP_BINARY, $bin, ...$argv], [0 => ['file', HostProc::devNull(), 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($process);
        $stdout = (string) \stream_get_contents($pipes[1]);
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        return ['code' => \proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
