<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Transport\TransportConfig;

#[CoversClass(TransportConfig::class)]
final class TransportConfigTest extends TestCase
{
    public function testDefaults(): void
    {
        $config = TransportConfig::new();

        $this->assertSame([], $config->subprotocols());
        $this->assertSame([], $config->headers());
        $this->assertNull($config->connectTimeout());
        $this->assertTrue($config->tlsVerify());
        $this->assertSame(4194304, $config->maxMessageBytes());
        $this->assertNull($config->pingInterval());
        $this->assertSame(10.0, $config->pongTimeout());
    }

    public function testSubprotocolsAreSettled(): void
    {
        $config = TransportConfig::new()->withSubprotocols(['chat', 'jsonrpc']);

        $this->assertSame(['chat', 'jsonrpc'], $config->subprotocols());
    }

    public function testDuplicateSubprotocolOffersAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unique');

        TransportConfig::new()->withSubprotocols(['chat', 'chat']);
    }

    public function testSubprotocolOffersMustBeTokens(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('token');

        TransportConfig::new()->withSubprotocols(['bad token']);
    }

    public function testHeaderValuesMayNotCarryNewlines(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('CR or LF');

        TransportConfig::new()->withHeaders(['X-Evil' => "a\r\nb"]);
    }

    public function testEmptySubprotocolIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TransportConfig::new()->withSubprotocols(['']);
    }

    public function testEmptyHeaderNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TransportConfig::new()->withHeaders(['' => 'x']);
    }

    public function testHeadersAreSettled(): void
    {
        $config = TransportConfig::new()->withHeaders(['Authorization' => 'Bearer x']);

        $this->assertSame(['Authorization' => 'Bearer x'], $config->headers());
    }

    public function testConnectTimeoutMustBePositiveOrNull(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('positive');

        TransportConfig::new()->withConnectTimeout(0.0);
    }

    public function testConnectTimeoutClearsToNull(): void
    {
        $config = TransportConfig::new()->withConnectTimeout(1.0)->withConnectTimeout(null);

        $this->assertNull($config->connectTimeout());
    }

    public function testMessageBytesAreCapped(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('between');

        TransportConfig::new()->withMaxMessageBytes(TransportConfig::HARD_CAP_MESSAGE_BYTES + 1);
    }

    public function testZeroMessageBytesIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TransportConfig::new()->withMaxMessageBytes(0);
    }

    public function testTlsVerifyIsSettled(): void
    {
        $config = TransportConfig::new()->withTlsVerify(false);

        $this->assertFalse($config->tlsVerify());
    }

    public function testPingIntervalClearsToNull(): void
    {
        $config = TransportConfig::new()->withPingInterval(5.0)->withPingInterval(null);

        $this->assertNull($config->pingInterval());
    }

    public function testPongTimeoutMustBePositive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('positive');

        TransportConfig::new()->withPongTimeout(0.0);
    }
}
