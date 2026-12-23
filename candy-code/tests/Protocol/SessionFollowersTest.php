<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * Following a session outlives the host it is open in. The hub closes an idle session to
 * make room and opens it again for the next message, and a client that follows it is not
 * told of either.
 */
final class SessionFollowersTest extends TestCase
{
    private ProtocolFixture $fixture;

    private WireClient $client;

    private string $session;

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
        $this->client = $this->fixture->client();
        $this->session = $this->fixture->session($this->client);
    }

    protected function tearDown(): void
    {
        $this->fixture->tearDown();
    }

    /** @param \Closure(self): void $close */
    #[DataProvider('ways')]
    public function testEveryEventAfterItIsOpenedAgainArrivesOnce(\Closure $close, bool $noticed): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->fixture->run();
        $this->announce('before');
        $close($this);
        if ($noticed) {
            $this->fixture->context->pump();
        }
        self::assertFalse($this->fixture->hub->isOpen($this->session));
        self::assertSame([$this->session], $this->fixture->context->sessionsFollowedBy($this->client()));

        $this->open();
        $this->announce('at once');
        $this->fixture->run();
        $this->announce('later');

        self::assertSame(['before', 'at once', 'later'], $this->heard($this->client));
        self::assertSame([$this->session], $this->fixture->context->sessionsFollowedBy($this->client()));
    }

    /** @return iterable<string, array{\Closure(self): void, bool}> */
    public static function ways(): iterable
    {
        yield 'closed for room' => [static fn (self $test) => $test->fixture->hub->close($test->session), true];
        yield 'and opened again before the server noticed' => [static fn (self $test) => $test->fixture->hub->close($test->session), false];
        yield 'closed by another client' => [static fn (self $test) => $test->fixture->client('c2')->call('session.close', ['sessionId' => $test->session]), true];
    }

    public function testTheHubMakesRoomByItself(): void
    {
        $this->fixture->tearDown();
        $this->fixture = ProtocolFixture::new(ServerConfig::new(sys_get_temp_dir())->withMaxOpenSessions(1));
        $this->client = $this->fixture->client();
        $this->session = $this->fixture->session($this->client);
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->fixture->run();
        $this->fixture->session($this->client);
        $this->fixture->context->pump();
        self::assertFalse($this->fixture->hub->isOpen($this->session));

        $this->open();
        $this->announce('later');
        $this->fixture->run();

        self::assertSame(['later'], $this->heard($this->client));
    }

    /** @param \Closure(self): void $leave */
    #[DataProvider('partings')]
    public function testWhoeverLeftHearsNothingMore(\Closure $leave): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->fixture->run();
        $client = $this->client();
        $leave($this);
        self::assertSame([], $this->fixture->context->sessionsFollowedBy($client));

        $this->open();
        $this->announce('later');
        $this->fixture->run();

        self::assertSame([], $this->heard($this->client));
    }

    /** @return iterable<string, array{\Closure(self): void}> */
    public static function partings(): iterable
    {
        $close = static function (self $test): void {
            $test->fixture->hub->close($test->session);
            $test->fixture->context->pump();
        };
        yield 'unsubscribed while it was closed' => [static function (self $test) use ($close): void {
            $close($test);
            self::assertSame(['unsubscribed' => true], $test->client->call('session.unsubscribe', ['sessionId' => $test->session]));
            self::assertSame(['unsubscribed' => false], $test->client->call('session.unsubscribe', ['sessionId' => $test->session]));
        }];
        yield 'disconnected while it was closed' => [static function (self $test) use ($close): void {
            $close($test);
            $test->fixture->context->removeClient($test->client());
        }];
        yield 'unsubscribed before the server noticed that it was closed' => [static function (self $test): void {
            $test->fixture->hub->close($test->session);
            self::assertSame(['unsubscribed' => true], $test->client->call('session.unsubscribe', ['sessionId' => $test->session]));
            $test->fixture->context->pump();
        }];
        yield 'closed it' => [static fn (self $test) => $test->client->call('session.close', ['sessionId' => $test->session])];
        yield 'closed it when it was already closed' => [static function (self $test) use ($close): void {
            $close($test);
            self::assertSame(['closed' => false], $test->client->call('session.close', ['sessionId' => $test->session]));
        }];
        yield 'the server stopped' => [static function (self $test) use ($close): void {
            $close($test);
            $test->fixture->context->dropFeeds();
        }];
    }

    /** The turn that is cancelled with it may end when nobody hears the closed host any more. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testWhoeverFollowsHearsOnceThatNothingRunsInASessionClosedByForce(bool $endsAtOnce): void
    {
        $this->fixture->backend->endsWhenCancelled = $endsAtOnce;
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->client->call('session.send', ['sessionId' => $this->session, 'text' => 'hello']);
        $this->fixture->run();
        self::assertSame(['busy'], $this->statuses());

        self::assertSame(['closed' => true], $this->fixture->client('c2')->call('session.close', ['sessionId' => $this->session, 'force' => true]));

        self::assertSame(['busy', 'idle'], $this->statuses());
    }

    public function testADeletedSessionHasNoFollowers(): void
    {
        $this->client->call('session.subscribe', ['sessionId' => $this->session]);
        $this->fixture->run();
        $this->fixture->hub->close($this->session);
        $this->fixture->context->pump();
        $this->client->call('session.delete', ['sessionId' => $this->session]);

        self::assertSame([], $this->fixture->context->sessionsFollowedBy($this->client()));
    }

    public function testAnIncognitoSessionIsOverWhenItIsClosed(): void
    {
        $session = $this->fixture->session($this->client, ['ephemeral' => true]);
        $this->client->call('session.subscribe', ['sessionId' => $session]);
        $this->fixture->run();
        $this->fixture->hub->close($session);
        $this->fixture->context->pump();

        self::assertSame([], $this->fixture->context->sessionsFollowedBy($this->client()));
    }

    private function client(): \SugarCraft\Code\Protocol\Client
    {
        return $this->fixture->context->clients()[0];
    }

    private function open(): void
    {
        $this->fixture->context->feedFor($this->fixture->context->host($this->session));
    }

    private function announce(string $callId): void
    {
        $this->fixture->hub->get($this->session)?->announce(SessionEvent::new(SessionEvent::MESSAGE_CREATED, ['text' => $callId], $this->session, null, 1_700_000_000_000));
    }

    /** @return list<string> */
    private function statuses(): array
    {
        return array_map(static fn (array $event): string => $event['data']['status'], $this->client->events(SessionEvent::SESSION_STATUS));
    }

    /** @return list<string> */
    private function heard(WireClient $client): array
    {
        return array_values(array_filter(array_map(static fn (array $event): ?string => $event['data']['text'] ?? null, $client->events(SessionEvent::MESSAGE_CREATED))));
    }
}
