<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Discord;

use CandyCode\Bundles\Discord\Discord\Gateway;
use CandyCode\Bundles\Discord\Support\Log;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeGateway;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeLoop;
use CandyCode\Bundles\Discord\Tests\Support\Settle;
use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;

/**
 * candy-discord-002: the reconnect and invalid-session addTimer() handles
 * used to be discarded, and their fire guards only test stopping||gaveUp —
 * flags start() resets. A stop()→start() inside the ≤30 s backoff window
 * therefore let the stale timer fire a SECOND connect into the fresh
 * session, and after dispose the loop kept a non-empty timer for up to
 * 30 s. The Gateway now holds both handles and cancels them in stop()
 * (the dispose path DiscordChannel walks through face->stop()).
 *
 * FakeLoop captures every one-shot timer the Gateway arms and fires them
 * only when the test says so, which turns "the stale timer must not
 * double-connect" from wall-clock luck into a deterministic assertion.
 */
final class GatewayTimerTest extends TestCase
{
    private LoopInterface $inner;
    private FakeLoop $loop;
    private FakeGateway $fake;
    private Gateway $gateway;

    protected function setUp(): void
    {
        $this->inner = new StreamSelectLoop();
        $this->loop = new FakeLoop($this->inner);
        // The fake itself speaks on the REAL loop: its 0.2 s close-frame
        // grace and its sockets must run while the Gateway's backoff sits
        // frozen inside the FakeLoop capture.
        $this->fake = new FakeGateway($this->inner);
    }

    protected function tearDown(): void
    {
        $this->gateway?->stop();
        $this->fake->stop();
    }

    public function testStopCancelsTheArmedReconnectAndARestartCannotDoubleConnect(): void
    {
        $this->connect();
        // Steady session: the only captured timer is the heartbeat.
        self::assertSame(1, $this->loop->pending(), 'a live session holds exactly the heartbeat timer');

        // Drop the connection: the close handler cancels the heartbeat and
        // arms the 0.5 s backoff — the handle that used to be discarded.
        $this->fake->dropConnection();
        self::assertTrue(
            Settle::await($this->inner, 1500, fn(): bool => $this->loop->pending() === 1),
            'the drop must leave exactly one captured timer (the armed reconnect)',
        );

        // stop() now cancels it: the loop comes back empty immediately
        // (dispose law), instead of keeping a ≤30 s timer alive.
        $this->gateway->stop();
        self::assertSame(0, $this->loop->pending(), 'stop() must cancel the armed reconnect timer');

        // Restart inside the backoff window: only the fresh dial may land.
        $this->gateway->start();
        self::assertTrue(
            Settle::await($this->inner, 1500, fn(): bool => $this->fake->identifyCount >= 2),
            'the restart must land its own identify',
        );
        // Fire everything still captured: post-fix that is only the fresh
        // heartbeat, so no second connect can mint itself.
        $this->loop->firePending();
        Settle::window($this->inner, 900);
        self::assertSame(2, $this->fake->identifyCount, 'the stale reconnect must not double-connect after stop→start');
        self::assertSame(2, $this->fake->connectionCount, 'exactly one dial per start');
        self::assertTrue($this->gateway->connected());
    }

    public function testStopCancelsTheArmedInvalidSessionTimer(): void
    {
        $this->connect();
        // An unresumable op 9 arms the invalid-session backoff next to the
        // heartbeat: two captured timers while the slot is pending.
        $this->fake->sendInvalidSession(false);
        self::assertTrue(
            Settle::await($this->inner, 1500, fn(): bool => $this->loop->pending() === 2),
            'op 9 must leave the heartbeat plus one armed backoff captured',
        );

        $this->gateway->stop();
        self::assertSame(0, $this->loop->pending(), 'stop() must cancel the armed invalid-session timer');

        // Restart: the stale op-9 callback must not fire a second connect.
        $this->gateway->start();
        self::assertTrue(
            Settle::await($this->inner, 1500, fn(): bool => $this->fake->identifyCount >= 2),
            'the restart must land its own identify',
        );
        $this->loop->firePending();
        Settle::window($this->inner, 900);
        self::assertSame(2, $this->fake->identifyCount, 'the stale invalid-session timer must not double-connect after stop→start');
    }

    public function testASecondInvalidSessionReplacesTheArmedTimerInsteadOfOrphaningIt(): void
    {
        $this->connect();
        $this->fake->sendInvalidSession(false);
        self::assertTrue(
            Settle::await($this->inner, 1500, fn(): bool => $this->loop->pending() === 2),
            'first op 9 arms one backoff beside the heartbeat',
        );
        // A second op 9 on the same socket must REPLACE the held handle:
        // the old one is cancelled, so the captured-live count stays at
        // heartbeat + one backoff rather than growing an orphan.
        $this->fake->sendInvalidSession(false);
        Settle::window($this->inner, 300);
        self::assertSame(1, $this->fake->connectionCount, 'the second op 9 is a frame on the live socket, not a new dial');
        self::assertSame(2, $this->loop->pending(), 'the second op 9 replaces the armed backoff, it does not orphan a timer');
    }

    public function testAFiredBackoffClearsItsHeldHandle(): void
    {
        $lines = [];
        $port = $this->fake->listen();
        $this->gateway = new Gateway('tok', new Log(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }), $this->loop, $this->fake->wsUrl(), true);
        $this->gateway->start();
        self::assertTrue(
            Settle::await($this->inner, 1500, fn(): bool => $this->fake->identifyCount >= 1),
            'the initial dial must reach the fake before the timer census',
        );
        $this->fake->dropConnection();
        // pending()===1 cannot gate this: the heartbeat alone already holds
        // that count, so the await must watch the close handler's OWN
        // evidence — the discord_reconnect line it logs while arming.
        self::assertTrue(
            Settle::await($this->inner, 1500, static function () use (&$lines): bool {
                foreach ($lines as $line) {
                    if (str_contains($line, 'discord_reconnect')) {
                        return true;
                    }
                }

                return false;
            }),
            'the drop must run the close handler and arm the reconnect',
        );
        self::assertSame(1, $this->loop->pending(), 'heartbeat cancelled, exactly the armed reconnect captured');
        // Fire it: the callback nulls the held handle before connecting, so
        // a later stop() has nothing stale left to cancel. The drop left a
        // live session id, so this leg is a RESUME — await the connection,
        // not a fresh identify (identifyCount stays 1 by design here).
        $this->loop->firePending();
        self::assertTrue(
            Settle::await($this->inner, 1500, fn(): bool => $this->fake->connectionCount >= 2),
            'the fired backoff must land its connect (resume leg)',
        );
        $this->gateway->stop();
        // Post-stop only the fresh heartbeat could remain, and stop()
        // cancels it: the loop must be empty.
        self::assertSame(0, $this->loop->pending(), 'a fired backoff leaves no phantom handle behind');
    }

    private function connect(): void
    {
        $port = $this->fake->listen();
        $this->gateway = new Gateway('tok', Log::silent(), $this->loop, $this->fake->wsUrl(), true);
        $this->gateway->start();
        self::assertTrue(
            Settle::await($this->inner, 1500, fn(): bool => $this->fake->identifyCount >= 1),
            'the initial dial must reach the fake before the timer census',
        );
    }
}
