<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Client;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Async\Backoff;
use SugarCraft\WsRpc\Client\ClientOptions;

final class ClientOptionsTest extends TestCase
{
    public function testDefaultsAreTheDocumentedOnes(): void
    {
        $options = ClientOptions::new();

        self::assertSame('$/cancelRequest', $options->cancelMethod());
        self::assertNull($options->requestTimeout());
        self::assertSame(1048576, $options->maxOutboxBytes());
        self::assertNull($options->backoff());
        self::assertTrue($options->replyToMalformed());
        self::assertInstanceOf(Closure::class, $options->logger());
    }

    public function testCancelMethodIsReplaceableAndClearableToNull(): void
    {
        $options = ClientOptions::new()->withCancelMethod('rpc/cancel');

        self::assertSame('rpc/cancel', $options->cancelMethod());
        self::assertNull($options->withCancelMethod(null)->cancelMethod());
    }

    public function testEmptyCancelMethodRefuses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-empty string or null');
        ClientOptions::new()->withCancelMethod('');
    }

    public function testRequestTimeoutIsOptInAndClearable(): void
    {
        $options = ClientOptions::new()->withRequestTimeout(1.5);

        self::assertSame(1.5, $options->requestTimeout());
        self::assertNull($options->withRequestTimeout(null)->requestTimeout());
    }

    public function testNonPositiveRequestTimeoutRefuses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('positive or null');
        ClientOptions::new()->withRequestTimeout(0.0);
    }

    public function testZeroOutboxCapRefuses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('at least 1 byte');
        ClientOptions::new()->withMaxOutboxBytes(0);
    }

    public function testBackoffRoundTripsThroughTheSentinelFreePath(): void
    {
        $backoff = Backoff::new(0.05);
        $options = ClientOptions::new()->withBackoff($backoff);

        self::assertSame($backoff, $options->backoff());
        self::assertNull($options->withBackoff(null)->backoff());
    }

    public function testReplyToMalformedFlagFlips(): void
    {
        self::assertFalse(ClientOptions::new()->withReplyToMalformed(false)->replyToMalformed());
    }

    public function testLoggerSinkReceivesLevelMessageAndContext(): void
    {
        $seen = [];
        $sink = static function (string $level, string $message, array $context = []) use (&$seen): void {
            $seen[] = [$level, $message, $context];
        };

        ClientOptions::new()->withLogger($sink)->logger()('warning', 'careful', ['id' => 7]);

        self::assertSame([['warning', 'careful', ['id' => 7]]], $seen);
    }

    public function testClearingTheLoggerLeavesASilentNoOpClosure(): void
    {
        $logger = ClientOptions::new()->withLogger(static function (): void {
        })->withLogger(null)->logger();

        self::assertInstanceOf(Closure::class, $logger);
        $logger('error', 'swallowed silently by the cleared sink');
        self::assertTrue(true);
    }

    public function testWithersAreImmutableDerivations(): void
    {
        $base = ClientOptions::new();
        $derived = $base->withMaxOutboxBytes(64);

        self::assertNotSame($base, $derived);
        self::assertSame(1048576, $base->maxOutboxBytes());
        self::assertSame(64, $derived->maxOutboxBytes());
    }
}
