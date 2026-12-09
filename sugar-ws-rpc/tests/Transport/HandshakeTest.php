<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\HandshakeException;
use SugarCraft\WsRpc\Transport\Handshake;
use SugarCraft\WsRpc\WsUrl;

/** Locks RFC 6455 §4.2.1 client handshake construction and §4.2.2 response validation. */
final class HandshakeTest extends TestCase
{
    /** The canonical key from RFC 6455 §1.3. */
    private const CANONICAL_KEY = 'dGhlIHNhbXBsZSBub25jZQ==';

    private const CANONICAL_ACCEPT = 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=';

    public function testAcceptValueMatchesTheRfc6455Vector(): void
    {
        $this->assertSame(self::CANONICAL_ACCEPT, Handshake::acceptValue(self::CANONICAL_KEY));
    }

    public function testGeneratedKeysAreUniqueValidBase64(): void
    {
        $first = Handshake::clientKey();
        $second = Handshake::clientKey();

        $this->assertNotSame($first, $second);
        $this->assertSame(24, strlen($first));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9+\/]{22}==$/', $first);
        $this->assertStringContainsString('=', base64_encode((string) base64_decode($first, true)));
    }

    public function testRequestCarriesTheCanonicalLineOrder(): void
    {
        $bytes = Handshake::request(self::CANONICAL_KEY, WsUrl::parse('ws://example.com/chat'));

        $lines = explode("\r\n", $bytes);

        $this->assertSame('GET /chat HTTP/1.1', $lines[0]);
        $this->assertSame('Host: example.com', $lines[1]);
        $this->assertSame('Upgrade: websocket', $lines[2]);
        $this->assertSame('Connection: Upgrade', $lines[3]);
        $this->assertSame('Sec-WebSocket-Key: ' . self::CANONICAL_KEY, $lines[4]);
        $this->assertSame('Sec-WebSocket-Version: 13', $lines[5]);
        $this->assertSame('', $lines[6]);
        $this->assertSame('', $lines[7]);
        $this->assertStringNotContainsString('Sec-WebSocket-Protocol', $bytes);
    }

    public function testRequestKeepsExplicitPortsAndResourceQuery(): void
    {
        $bytes = Handshake::request(self::CANONICAL_KEY, WsUrl::parse('wss://example.com:9000/x?q=1'));

        $this->assertStringStartsWith("GET /x?q=1 HTTP/1.1\r\n", $bytes);
        $this->assertStringContainsString("Host: example.com:9000\r\n", $bytes);
    }

    public function testRequestAdvertisesOfferedSubprotocolsInOrder(): void
    {
        $bytes = Handshake::request(
            self::CANONICAL_KEY,
            WsUrl::parse('ws://example.com/ws'),
            ['candy-code.v1', 'chat.v2'],
        );

        $this->assertStringContainsString("Sec-WebSocket-Protocol: candy-code.v1, chat.v2\r\n", $bytes);
    }

    public function testRequestAppendsExtraHeadersAfterTheWellKnownBlock(): void
    {
        $bytes = Handshake::request(
            self::CANONICAL_KEY,
            WsUrl::parse('ws://example.com/ws'),
            [],
            ['Authorization' => 'Bearer t0ken'],
        );

        $keyLine = strpos($bytes, 'Sec-WebSocket-Key:');
        $authLine = strpos($bytes, 'Authorization: Bearer t0ken');
        $this->assertIsInt($keyLine);
        $this->assertIsInt($authLine);
        $this->assertGreaterThan($keyLine, $authLine);
        $this->assertStringEndsWith("\r\n\r\n", $bytes);
    }

    public function testSuccessfulResponseWithoutSubprotocolEcho(): void
    {
        $outcome = Handshake::parseResponse(
            $this->response(['Upgrade: websocket', 'Connection: Upgrade', 'Sec-WebSocket-Accept: ' . self::CANONICAL_ACCEPT]),
            self::CANONICAL_KEY,
        );

        $this->assertNull($outcome->chosenSubprotocol);
        $this->assertSame('websocket', $outcome->headers['upgrade']);
    }

    public function testChosenSubprotocolMustBeOneWeOffered(): void
    {
        $outcome = Handshake::parseResponse(
            $this->response([
                'Upgrade: websocket',
                'Connection: Upgrade',
                'Sec-WebSocket-Accept: ' . self::CANONICAL_ACCEPT,
                'Sec-WebSocket-Protocol: chat.v2',
            ]),
            self::CANONICAL_KEY,
            ['candy-code.v1', 'chat.v2'],
        );

        $this->assertSame('chat.v2', $outcome->chosenSubprotocol);
    }

    public function testSelectingAnUnofferedSubprotocolIsRefused(): void
    {
        $this->expectException(HandshakeException::class);
        $this->expectExceptionMessage('never offered');

        Handshake::parseResponse(
            $this->response([
                'Upgrade: websocket',
                'Connection: Upgrade',
                'Sec-WebSocket-Accept: ' . self::CANONICAL_ACCEPT,
                'Sec-WebSocket-Protocol: evil.v9',
            ]),
            self::CANONICAL_KEY,
            ['chat.v2'],
        );
    }

    public function testSubprotocolEchoWithoutAnyOfferIsRefused(): void
    {
        $this->expectException(HandshakeException::class);

        Handshake::parseResponse(
            $this->response([
                'Upgrade: websocket',
                'Connection: Upgrade',
                'Sec-WebSocket-Accept: ' . self::CANONICAL_ACCEPT,
                'Sec-WebSocket-Protocol: chat.v2',
            ]),
            self::CANONICAL_KEY,
        );
    }

    public function testEmptySubprotocolHeaderCountsAsNoSelection(): void
    {
        $outcome = Handshake::parseResponse(
            $this->response([
                'Upgrade: websocket',
                'Connection: Upgrade',
                'Sec-WebSocket-Accept: ' . self::CANONICAL_ACCEPT,
                'Sec-WebSocket-Protocol: ',
            ]),
            self::CANONICAL_KEY,
        );

        $this->assertNull($outcome->chosenSubprotocol);
    }

    #[DataProvider('refusedResponsesProvider')]
    public function testRefusals(string $status, array $headers, string $messageNeedle): void
    {
        $this->expectException(HandshakeException::class);
        $this->expectExceptionMessage($messageNeedle);

        Handshake::parseResponse($this->response($headers, $status), self::CANONICAL_KEY, ['chat.v2']);
    }

    /**
     * @return array<string, array{string, array<int, string>, string}>
     */
    public static function refusedResponsesProvider(): array
    {
        $accept = 'Sec-WebSocket-Accept: ' . self::CANONICAL_ACCEPT;

        return [
            'plain HTTP answer' => ['200 OK', [$accept], 'HTTP status 200'],
            'redirect' => ['301 Moved Permanently', [$accept], 'HTTP status 301'],
            'forbidden' => ['403 Forbidden', [$accept], 'HTTP status 403'],
            'missing upgrade header' => ['101 Switching Protocols', [
                'Connection: Upgrade',
                $accept,
            ], 'missing or wrong "Upgrade: websocket" header'],
            'wrong upgrade value' => ['101 Switching Protocols', [
                'Upgrade: HTTP/2.0',
                'Connection: Upgrade',
                $accept,
            ], 'missing or wrong "Upgrade: websocket" header'],
            'missing connection header' => ['101 Switching Protocols', [
                'Upgrade: websocket',
                $accept,
            ], 'missing or wrong "Connection: Upgrade" header'],
            'connection without upgrade token' => ['101 Switching Protocols', [
                'Upgrade: websocket',
                'Connection: keep-alive',
                $accept,
            ], 'missing or wrong "Connection: Upgrade" header'],
            'accept mismatch' => ['101 Switching Protocols', [
                'Upgrade: websocket',
                'Connection: Upgrade',
                'Sec-WebSocket-Accept: wrongValue00000000000000000=',
            ], 'Sec-WebSocket-Accept mismatch'],
        ];
    }

    public function testMultiStatusLineIsRefused(): void
    {
        $this->expectException(HandshakeException::class);
        $this->expectExceptionMessage('malformed status line');

        Handshake::parseResponse("HTTP/1.1\r\n\r\n", self::CANONICAL_KEY);
    }

    public function testUpgradeHeaderWithRepeatedLinesTakesTheFirst(): void
    {
        $block = $this->response([
            'Upgrade: http',
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Accept: ' . self::CANONICAL_ACCEPT,
        ]);

        $this->expectException(HandshakeException::class);
        $this->expectExceptionMessage('missing or wrong "Upgrade: websocket" header');

        Handshake::parseResponse($block, self::CANONICAL_KEY);
    }

    public function testConnectionTokensAreCaseInsensitiveCommaLists(): void
    {
        $outcome = Handshake::parseResponse(
            $this->response([
                'Upgrade: WebSocket',
                'Connection: keep-alive, UPGRADE',
                'Sec-WebSocket-Accept: ' . self::CANONICAL_ACCEPT,
            ]),
            self::CANONICAL_KEY,
        );

        $this->assertNull($outcome->chosenSubprotocol);
    }

    public function testOversizedHeaderBlockIsRefused(): void
    {
        $padding = [];
        $padding[] = 'Upgrade: websocket';
        $padding[] = 'Connection: Upgrade';
        $padding[] = 'Sec-WebSocket-Accept: ' . self::CANONICAL_ACCEPT;
        $junk = str_repeat('X-垃圾: ' . str_repeat('y', 70) . "\r\n", 260);

        $block = "HTTP/1.1 101 Switching Protocols\r\n" . implode("\r\n", $padding) . "\r\n" . $junk . "\r\n";

        $this->expectException(HandshakeException::class);
        $this->expectExceptionMessage('exceeds the 16384-byte limit');

        Handshake::parseResponse($block, self::CANONICAL_KEY);
    }

    /**
     * @param array<int, string> $headers
     */
    private function response(array $headers, string $status = '101 Switching Protocols'): string
    {
        return "HTTP/1.1 {$status}\r\n" . implode("\r\n", $headers) . "\r\n\r\n";
    }
}
