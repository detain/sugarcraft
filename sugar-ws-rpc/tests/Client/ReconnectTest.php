<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Client;

use PHPUnit\Framework\TestCase;
use Closure;
use ReflectionProperty;
use SugarCraft\Async\Backoff;
use SugarCraft\WsRpc\Client\ClientOptions;
use SugarCraft\WsRpc\Client\RpcClient;
use SugarCraft\WsRpc\ConnectionClosedException;
use SugarCraft\WsRpc\Protocol\JsonRpc;
use SugarCraft\WsRpc\ReconnectInProgressException;
use SugarCraft\WsRpc\Tests\Support\FailingTransport;
use SugarCraft\WsRpc\Tests\Support\FakeEventLoop;
use SugarCraft\WsRpc\Transport\InMemoryTransport;
use SugarCraft\WsRpc\Transport\TransportConfig;
use SugarCraft\WsRpc\Transport\TransportInterface;
use SugarCraft\WsRpc\WsUrl;
use Throwable;

/**
 * Reconnect mechanics on a scripted transport queue; time is the
 * FakeEventLoop so the Backoff schedule is asserted exactly.
 */
final class ReconnectTest extends TestCase
{
    public function testUncleanDropSchedulesBackoffFailsPendingAndReopens(): void
    {
        $loop = new FakeEventLoop();
        $log = [];
        $first = new InMemoryTransport();
        $second = new InMemoryTransport();
        $client = $this->clientWithQueue([$first, $second], $loop, $log, attempts: 3);

        $opens = 0;
        $client->onOpen(static function () use (&$opens): void {
            $opens++;
        });

        $client->open();
        $first->openConnection();
        self::assertSame(1, $opens);
        self::assertTrue($client->isOpen());

        $dropped = null;
        $client->request('in-flight')->then(null, static function (Throwable $e) use (&$dropped): void {
            $dropped = $e;
        });

        $first->injectClose(1006, '', false);

        self::assertFalse($client->isOpen());
        self::assertInstanceOf(ConnectionClosedException::class, $dropped);
        self::assertStringContainsString('code 1006', $dropped->getMessage());
        self::assertSame(1006, $dropped->closeCode);

        $refused = null;
        $client->request('during-reconnect')->then(null, static function (Throwable $e) use (&$refused): void {
            $refused = $e;
        });
        self::assertInstanceOf(ReconnectInProgressException::class, $refused);

        self::assertSame([0.1], $loop->pendingTimerIntervals());

        $loop->runDue(0.1);
        $second->openConnection();

        self::assertTrue($client->isOpen());
        self::assertSame(2, $opens);

        // Ids never restart across reconnects — this must be id 2.
        $call = null;
        $client->request('after')->then(static function ($result) use (&$call): void {
            $call = $result;
        });
        $second->pushText(JsonRpc::encodeResult(2, 'after'));

        self::assertNotNull($call);
        self::assertSame(2, $call->id());
        self::assertSame('after', $call->payload());
    }

    public function testASuccessfulReconnectResetsTheGrowthSequence(): void
    {
        $loop = new FakeEventLoop();
        $log = [];
        $transports = [new InMemoryTransport(), new InMemoryTransport(), new InMemoryTransport()];
        $client = $this->clientWithQueue($transports, $loop, $log, attempts: 5);

        $client->open();
        $transports[0]->openConnection();

        $transports[0]->injectClose(1006, '', false);
        self::assertSame([0.1], $loop->pendingTimerIntervals());
        $loop->runDue(0.1);
        $transports[1]->openConnection();

        // Drop again: growth must restart at the base interval, not 0.2s.
        $transports[1]->injectClose(1006, '', false);
        self::assertSame([0.1], $loop->pendingTimerIntervals());
    }

    public function testConsecutiveFailuresGrowAlongTheCappedSchedule(): void
    {
        $loop = new FakeEventLoop();
        $log = [];
        $first = new InMemoryTransport();
        $final = new InMemoryTransport();
        $client = $this->clientWithQueue([$first, new FailingTransport(), $final], $loop, $log, attempts: 5);

        $client->open();
        $first->openConnection();

        $first->injectClose(1006, '', false);
        self::assertSame([0.1], $loop->pendingTimerIntervals());

        // Attempt 2 dials the failing transport and rejects synchronously.
        $loop->runDue(0.1);
        self::assertSame([0.2], $loop->pendingTimerIntervals());

        // Attempt 3 dials the final healthy transport.
        $loop->runDue(0.2);
        $final->openConnection();
        self::assertTrue($client->isOpen());
    }

    public function testExhaustedAttemptsCloseTheClientAndLoudlyGiveUp(): void
    {
        $loop = new FakeEventLoop();
        $log = [];
        // Backoff::allows(n) is the strict sibling law (n < attempts): an
        // attempts budget of 2 tolerates exactly one scheduled retry.
        $client = $this->clientWithAlwaysFailing($loop, $log, attempts: 2);

        $openError = null;
        $client->open()->then(null, static function (Throwable $e) use (&$openError): void {
            $openError = $e;
        });

        self::assertSame([0.1], $loop->pendingTimerIntervals());
        $loop->runDue(0.1);

        self::assertInstanceOf(Throwable::class, $openError);
        self::assertStringContainsString('synthetic dial failure', $openError->getMessage());
        self::assertFalse($client->isOpen());
        self::assertSame([], $loop->pendingTimerIntervals());
        self::assertNotEmpty($this->firstMessageContaining($log, 'Reconnect gave up after 1 attempt'));
    }

    public function testCloseCancelsAPendingReconnectTimer(): void
    {
        $loop = new FakeEventLoop();
        $log = [];
        $first = new InMemoryTransport();
        $client = $this->clientWithQueue([$first], $loop, $log, attempts: 3);

        $client->open();
        $first->openConnection();

        $first->injectClose(1006, '', false);
        self::assertSame([0.1], $loop->pendingTimerIntervals());

        $client->close(1000, 'stop');

        self::assertFalse($client->isOpen());
        self::assertSame([], $loop->pendingTimerIntervals());
    }

    /**
     * @param list<TransportInterface> $queue
     */
    private function clientWithQueue(array $queue, FakeEventLoop $loop, array &$log, int $attempts): RpcClient
    {
        $options = ClientOptions::new()
            ->withBackoff(Backoff::new(100)->withAttempts($attempts))
            ->withLogger($this->sink($log));

        $client = RpcClient::reconnecting(WsUrl::parse('ws://127.0.0.1:9/rpc'), TransportConfig::new(), $options, $loop);

        $factory = static function () use (&$queue): TransportInterface {
            $next = array_shift($queue);

            if ($next === null) {
                throw new \LogicException('The scripted transport queue ran dry.');
            }

            return $next;
        };

        (new ReflectionProperty(RpcClient::class, 'transportFactory'))->setValue($client, $factory);

        return $client;
    }

    private function clientWithAlwaysFailing(FakeEventLoop $loop, array &$log, int $attempts): RpcClient
    {
        $options = ClientOptions::new()
            ->withBackoff(Backoff::new(100)->withAttempts($attempts))
            ->withLogger($this->sink($log));

        $client = RpcClient::reconnecting(WsUrl::parse('ws://127.0.0.1:9/rpc'), TransportConfig::new(), $options, $loop);

        (new ReflectionProperty(RpcClient::class, 'transportFactory'))
            ->setValue($client, static fn (): TransportInterface => new FailingTransport());

        return $client;
    }

    /**
     * @return Closure(string,string,array<array-key,mixed>):void
     */
    private function sink(array &$log): Closure
    {
        return static function (string $level, string $message, array $context = []) use (&$log): void {
            $log[] = [$level, $message];
        };
    }

    /**
     * @param list<array{0:string,1:string}> $log
     */
    private function firstMessageContaining(array $log, string $needle): ?string
    {
        foreach ($log as [$level, $message]) {
            if (str_contains($message, $needle)) {
                return $message;
            }
        }

        return null;
    }
}
