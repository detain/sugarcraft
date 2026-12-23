<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\LateAnswer;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Backend\RemoteBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\Attach;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Host\RemoteSessionHost;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Server\Auth\AuthContext;
use SugarCraft\Code\Server\Auth\TokenStore;
use SugarCraft\Code\Server\Http\StaticFiles;
use SugarCraft\Code\Server\Server;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\TcpRelay;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * An attached terminal whose connection is cut around a question: it says what
 * it knows, asks the server once it is back, and no answer counts twice.
 */
final class RemoteBackendReconnectTest extends TestCase
{
    private const ATTACH_TOKEN = 'abababababababababababababababababababababababababababababababab';

    private const UNKNOWN = 'The connection was cut while your answer for Bash was on its way: it is not known whether it arrived.';

    private ProtocolFixture $fixture;

    private Server $server;

    private TcpRelay $line;

    private RemoteSessionHost $host;

    private SessionHost $served;

    private Chat $terminal;

    /** @var \ArrayObject<int, array{int, object}> */
    private \ArrayObject $inbox;

    /** @var \ArrayObject<int, PermissionResolved> */
    private \ArrayObject $resolved;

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
        $this->line = new TcpRelay((int) $this->server->port());

        $host = $this->fixture->await(Attach::connect('ws://127.0.0.1:' . $this->line->port() . '/ws', self::ATTACH_TOKEN)->then(
            static fn (RemoteSessionHost $host): PromiseInterface => $host->hello()->then(static fn (): PromiseInterface => $host->open()),
        ));
        self::assertInstanceOf(RemoteSessionHost::class, $host, $host instanceof \Throwable ? $host->getMessage() : 'no answer');
        $this->host = $host;
        $this->fixture->run(0.05);

        $this->inbox = new \ArrayObject();
        $this->resolved = new \ArrayObject();
        $this->terminal = new Chat(history: [Message::user('clean up')], backend: RemoteBackend::new($host), inFlight: true, generation: 1, liveToolEvents: $this->inbox);
        RemoteBackend::new($host)->completeInteractive([Message::user('clean up')], null, null, function (object $e): void {
            $this->inbox[] = [1, $e];
            if ($e instanceof PermissionResolved) {
                $this->resolved[] = $e;
            }
        })->then(null, static function (): void {
            // Still running when the test ends; the teardown's close rejects it.
        });
        $this->until(fn (): bool => $this->fixture->backend->isRunning(), 'the turn never started');
        $served = $this->fixture->hub->get((string) $host->sessionId());
        self::assertNotNull($served);
        $this->served = $served;
    }

    protected function tearDown(): void
    {
        $this->host->close();
        $this->line->close();
        $this->server->stop();
        $this->fixture->tearDown();
    }

    public function testAnAlwaysTheServerTookIsReportedOnceTheConnectionIsBack(): void
    {
        $ask = $this->asked('c1', 'git push origin main');
        $this->line->swallowsAnswers = true;
        $this->press('a');
        $this->until(static fn (): bool => $ask->isSettled(), 'the answer never reached the server');
        $this->line->cut();
        $this->untilTold(self::UNKNOWN);
        self::assertNull($this->terminal->pendingPermission());

        $this->line->restore();
        $this->untilTold('Allowed Bash(git push *) for this session — /permissions report to review or revoke');
        self::assertCount(2, $this->told());
        self::assertSame(['Bash(git push)', 'Bash(git push *)'], $this->served->grants()->patterns(), 'granted once');
        self::assertNull($this->terminal->pendingPermission());
        self::assertSame(PermissionReply::Always, $this->resolved[1]->reply);
    }

    public function testAnAllowOnceTheServerTookIsSaidToHaveArrived(): void
    {
        $ask = $this->asked('c1', 'rm -r build');
        $this->line->swallowsAnswers = true;
        $this->press('y');
        $this->until(static fn (): bool => $ask->isSettled(), 'the answer never reached the server');
        $this->line->cut();
        $this->untilTold(self::UNKNOWN);
        $this->line->restore();
        $this->untilTold('Bash: your answer had arrived — allowed once');
    }

    public function testAnAnswerThatNeverArrivedPutsItsQuestionAgainAndGrantsNothing(): void
    {
        $ask = $this->asked('c1', 'git push origin main');
        $this->line->swallowsRequests = true;
        $this->line->sent = 0;
        $this->press('a');
        $this->until(fn (): bool => $this->line->sent > 0, 'no answer was sent');
        $this->line->cut();
        $this->untilTold(self::UNKNOWN);

        $this->line->restore();
        $this->untilTold('Your answer for Bash did not arrive: the question is still open.');
        $this->untilAsked($ask);
        self::assertFalse($ask->isSettled());
        self::assertSame([], $this->served->grants()->patterns());

        $this->press('y');
        $this->until(static fn (): bool => $ask->isSettled(), 'the second answer never reached the server');
        self::assertSame(PermissionReply::Once, $ask->resolution()?->reply, 'the answer given now is the one that counts');
        self::assertSame([], $this->served->grants()->patterns());
    }

    public function testAKeyPressedWhileTheConnectionIsDownSaysThatNothingWasSent(): void
    {
        $ask = $this->asked('c1', 'git push origin main');
        $this->line->cut();
        $this->until(fn (): bool => $this->host->isReconnecting(), 'the cut was never noticed');
        $this->press('a');
        $this->untilTold('Not connected to the server, so your answer for Bash was not sent. If the question is still open once the connection is back, it is asked again.');

        $this->line->restore();
        $this->untilAsked($ask);
        self::assertSame([], $this->served->grants()->patterns());
    }

    public function testAnAnswerThatCameTooLateHearsWhichOneCounted(): void
    {
        $ask = $this->asked('c1', 'rm -r build');
        $this->line->cut();
        $this->until(fn (): bool => $this->host->isReconnecting(), 'the cut was never noticed');
        $this->press('y');
        $this->served->answer($ask->askId, PermissionReply::Reject, 'keep it', byUser: true);

        $this->line->restore();
        $this->untilTold('Bash: already answered elsewhere — refused (keep it)');
        self::assertNull($this->terminal->pendingPermission());
    }

    public function testAQuestionLeftAloneIsStillUpAfterACutAndAnswersOnce(): void
    {
        $ask = $this->asked('c1', 'rm -r build');
        $this->line->cut();
        $this->until(fn (): bool => $this->host->isReconnecting(), 'the cut was never noticed');
        $this->line->restore();
        $this->until(fn (): bool => $this->host->isOpen() && !$this->host->isReconnecting(), 'the connection never came back');
        $this->untilAsked($ask);
        $this->press('y');
        $this->until(static fn (): bool => $ask->isSettled(), 'the answer never reached the server');
        self::assertSame([], $this->told());
    }

    /** The server's log no longer reaches back to the cut, so nothing of what was missed is replayed. */
    public function testWithoutAReplayTheOpenQuestionsAreTheOnesTheServerCounts(): void
    {
        $closed = $this->asked('c1', 'rm -r build');
        $this->line->cut();
        $this->until(fn (): bool => $this->host->isReconnecting(), 'the cut was never noticed');
        $this->served->answer($closed->askId, PermissionReply::Once);
        $open = $this->fixture->backend->ask('c2', 'Bash', ['command' => 'rm -r dist']);
        $this->fixture->run(0.05);
        $this->fixture->store->pdo()->exec('DELETE FROM session_events WHERE seq < (SELECT MAX(seq) FROM session_events)');

        $this->line->restore();
        $this->untilAsked($open);
        self::assertSame(['Bash: the question was closed while the connection was down, and the server does not say which answer counted'], $this->told());
        $this->press('y');
        $this->until(static fn (): bool => $open->isSettled(), 'the answer never reached the server');
    }

    public function testAClosedQuestionTheServerHasForgottenIsToldAsFarAsItIsKnown(): void
    {
        $given = PermissionResolved::replied('a1', PermissionReply::Once);
        $gone = RpcError::notFound('no open question a1', 'ask_not_found');
        self::assertSame('Bash: the question was closed while the connection was down — refused (no)', LateAnswer::closed($given, 'Bash', $gone, ['reply' => 'reject', 'note' => 'no'])->notice);
        self::assertStringEndsWith('the server does not say which answer counted', LateAnswer::closed($given, 'Bash', $gone, null)->notice);
        self::assertStringEndsWith('the server does not say which answer counted', LateAnswer::closed($given, 'Bash', $gone, ['cancelled' => true])->notice);

        $own = PermissionResolved::replied('a1', PermissionReply::Reject, 'the turn was abandoned');
        foreach ([LateAnswer::refused($own, 'Bash', new \RuntimeException('cut')), LateAnswer::unsent($own, 'Bash'), LateAnswer::lost($own, 'Bash'), LateAnswer::arrived($own, 'Bash'), LateAnswer::closed($own, 'Bash', $gone, null)] as $settled) {
            self::assertSame('', $settled->notice, 'the program\'s own refusal is no news');
        }
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function asked(string $callId, string $command): PendingAsk
    {
        $ask = $this->fixture->backend->ask($callId, 'Bash', ['command' => $command]);
        $this->untilAsked($ask);

        return $ask;
    }

    private function untilAsked(PendingAsk $ask): void
    {
        $this->until(fn (): bool => $this->pump()->terminal->pendingPermission()?->pendingAsk?->askId === $ask->askId, 'the question never came up here');
    }

    private function untilTold(string $notice): void
    {
        $this->until(fn (): bool => \in_array($notice, $this->pump()->told(), true), $notice);
    }

    private function press(string $key): void
    {
        [$this->terminal] = $this->terminal->update(new KeyMsg(KeyType::Char, $key));
    }

    private function pump(): self
    {
        [$this->terminal] = $this->terminal->update(new ToolEventPumpMsg());

        return $this;
    }

    /** @return list<string> the rows this terminal added for the person at it */
    private function told(): array
    {
        return \array_values(\array_map(
            static fn (Message $row): string => $row->content,
            \array_filter($this->terminal->history, static fn (Message $row): bool => $row->uiOnly),
        ));
    }

    /** Run the loop until $condition holds; ten seconds are only the end of a test that fails. */
    private function until(\Closure $condition, string $failure): void
    {
        $deadline = \microtime(true) + 10.0;
        while (!$condition()) {
            if (\microtime(true) >= $deadline) {
                self::fail($failure . "\ntold: " . \implode("\n", $this->told()));
            }
            $this->fixture->run(0.01);
        }
    }
}
