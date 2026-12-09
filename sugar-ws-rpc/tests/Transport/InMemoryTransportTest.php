<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Transport;

use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\ConnectionClosedException;
use SugarCraft\WsRpc\Transport\InMemoryTransport;

/** Locks the scripted transport's own contract: the congestion refusal law and exactly-one-close. */
final class InMemoryTransportTest extends TestCase
{
    public function testConnectResolvesAndFiresOpenOnce(): void
    {
        $transport = new InMemoryTransport();
        $opens = 0;
        $transport->onData(static function (string $text): void {
        });
        $transport->onOpen(function () use (&$opens): void {
            $opens++;
        });

        $resolved = false;
        $transport->connect()->then(static function () use (&$resolved): void {
            $resolved = true;
        });
        $this->assertFalse($resolved, 'connect() alone stays pending until the opening is scripted');
        $this->assertSame(0, $opens);

        $transport->openConnection();
        $this->assertTrue($resolved);
        $this->assertSame(1, $opens);

        $transport->connect();
        $this->assertTrue($resolved);
        $this->assertSame(1, $opens, 're-connect must not re-fire onOpen');
    }

    public function testPushTextBeforeOpenIsProgrammingError(): void
    {
        $transport = new InMemoryTransport();

        $this->expectException(\LogicException::class);

        $transport->pushText('early');
    }

    public function testPushTextDeliversToDataListeners(): void
    {
        $transport = new InMemoryTransport();
        $transport->connect();
        $transport->openConnection();

        $seen = [];
        $transport->onData(static function (string $text) use (&$seen): void {
            $seen[] = $text;
        });
        $transport->pushText('{"jsonrpc":"2.0"}');

        $this->assertSame(['{"jsonrpc":"2.0"}'], $seen);
    }

    public function testSendRefusesWhileCongestedAndRecordsNothing(): void
    {
        $transport = new InMemoryTransport();
        $transport->connect();
        $transport->openConnection();
        $transport->setCongested(true);

        $this->assertFalse($transport->send('dropped-by-congestion'));
        $this->assertSame([], $transport->sentTexts());
        $this->assertSame(0, $transport->sentCount());
    }

    public function testAcceptedSendsRecordBeforeCongestionStateChanges(): void
    {
        $transport = new InMemoryTransport();
        $transport->connect();
        $transport->openConnection();

        $this->assertTrue($transport->send('first'));
        $transport->setCongested(true);
        $this->assertFalse($transport->send('second'));

        $this->assertSame(['first'], $transport->sentTexts());
    }

    public function testReleaseCongestionFiresDrainOncePerTransition(): void
    {
        $transport = new InMemoryTransport();
        $transport->connect();
        $drains = 0;
        $transport->onDrain(function () use (&$drains): void {
            $drains++;
        });

        $transport->releaseCongestion();
        $this->assertSame(0, $drains, 'releasing when not congested is a no-op');

        $transport->setCongested(true);
        $transport->releaseCongestion();
        $this->assertSame(1, $drains);
    }

    public function testLocalCloseReportsCleanShutdownExactlyOnce(): void
    {
        $transport = new InMemoryTransport();
        $transport->connect();

        $closes = [];
        $transport->onClose(static function (int $code, string $reason, bool $wasClean) use (&$closes): void {
            $closes[] = [$code, $reason, $wasClean];
        });

        $transport->close(1000, 'bye');
        $transport->close(1001, 'again');
        $transport->injectClose(1006, 'too late', false);

        $this->assertSame([[1000, 'bye', true]], $closes);
        $this->assertFalse($transport->isOpen());
    }

    public function testSendAfterCloseThrows(): void
    {
        $transport = new InMemoryTransport();
        $transport->connect();
        $transport->close();

        $this->expectException(ConnectionClosedException::class);

        $transport->send('never');
    }

    public function testConnectAfterCloseThrows(): void
    {
        $transport = new InMemoryTransport();
        $transport->close();

        $this->expectException(\LogicException::class);

        $transport->connect();
    }

    public function testInjectCloseCarriesThroughWasCleanFlag(): void
    {
        $transport = new InMemoryTransport();
        $transport->connect();

        $seen = null;
        $transport->onClose(static function (int $code, string $reason, bool $wasClean) use (&$seen): void {
            $seen = [$code, $reason, $wasClean];
        });

        $transport->injectClose(1001, 'peer is leaving', false);

        $this->assertSame([1001, 'peer is leaving', false], $seen);
    }

    public function testBinaryInjectionTripsTheTextOnlyPolicy(): void
    {
        $transport = new InMemoryTransport();
        $transport->connect();
        $transport->openConnection();

        $seen = null;
        $transport->onClose(static function (int $code, string $reason, bool $wasClean) use (&$seen): void {
            $seen = [$code, $reason, $wasClean];
        });

        $transport->pushBinary();

        $this->assertSame([1003, 'BINARY frames are not supported by this text-only client', false], $seen);
    }

    public function testNegotiatedSubprotocolIsReported(): void
    {
        $this->assertNull((new InMemoryTransport())->localSubprotocol());
        $this->assertSame('chat.v2', (new InMemoryTransport('chat.v2'))->localSubprotocol());
    }
}
