<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Transport;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Transport\Frame;

/**
 * The client-side frame encoders: RFC 6455 §5.2 layout with the §5.3 mask
 * always applied, plus the §5.5.1 close-reason truncation law.
 */
final class FrameTest extends TestCase
{
    public function testATextFrameCarriesFinTextOpcodeAndTheMaskBit(): void
    {
        $frame = Frame::text('hi');

        self::assertSame(0x81, \ord($frame[0]));
        self::assertSame(0x80 | 2, \ord($frame[1]));
        self::assertSame(6 + 2, strlen($frame));
    }

    public function testTheMaskedPayloadRoundTripsThroughTheKey(): void
    {
        $payload = 'JSON-RPC over WebSocket';
        $decoded = self::unmask(Frame::text($payload));

        self::assertSame(Frame::OP_TEXT, $decoded['opcode']);
        self::assertTrue($decoded['fin']);
        self::assertSame($payload, $decoded['payload']);
    }

    public function testMaskingActuallyScramblesThePayload(): void
    {
        $frame = Frame::text('AAAA');
        $maskedBody = substr($frame, 6);

        self::assertNotSame('AAAA', $maskedBody);
    }

    public function testTheMediumLengthPathUsesTheSixteenBitField(): void
    {
        $payload = str_repeat('x', 300);
        $frame = Frame::text($payload);

        self::assertSame(0x80 | 126, \ord($frame[1]));
        self::assertSame(300, unpack('n', substr($frame, 2, 2))[1]);
        self::assertSame($payload, self::unmask($frame)['payload']);
    }

    public function testTheLargeLengthPathUsesTheSixtyFourBitField(): void
    {
        $payload = str_repeat('y', 70000);
        $frame = Frame::text($payload);

        self::assertSame(0x80 | 127, \ord($frame[1]));
        self::assertSame(70000, unpack('J', substr($frame, 2, 8))[1]);
        self::assertSame($payload, self::unmask($frame)['payload']);
    }

    public function testControlFramesRefusePayloadsOverThe125ByteLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PING payload of 126 bytes exceeds the 125-byte control limit');

        Frame::ping(str_repeat('p', 126));
    }

    public function testPingAndPongCarryTheirOpcodes(): void
    {
        $ping = Frame::ping('tick');
        $pong = Frame::pong('tick');

        self::assertSame(Frame::OP_PING, \ord($ping[0]) & 0x0F);
        self::assertSame(Frame::OP_PONG, \ord($pong[0]) & 0x0F);
        self::assertSame('tick', self::unmask($ping)['payload']);
        self::assertSame('tick', self::unmask($pong)['payload']);
    }

    public function testACloseFramePrefixesTheNetworkByteOrderCode(): void
    {
        $decoded = self::unmask(Frame::close(1001, 'bye'));

        self::assertSame(Frame::OP_CLOSE, $decoded['opcode']);
        self::assertSame(pack('n', 1001) . 'bye', $decoded['payload']);
    }

    public function testACloseFrameCarriesNoReasonWhenNoneIsGiven(): void
    {
        self::assertSame(pack('n', 1000), self::unmask(Frame::close(1000))['payload']);
    }

    public function testTheCloseReasonIsTruncatedOnAUtf8Boundary(): void
    {
        $wide = str_repeat('é', 100); // 200 bytes UTF-8.
        $payload = self::unmask(Frame::close(1000, $wide))['payload'];
        $reason = substr($payload, 2);

        self::assertLessThanOrEqual(Frame::MAX_CLOSE_REASON_BYTES, strlen($reason));
        self::assertTrue(mb_check_encoding($reason, 'UTF-8'));
        self::assertSame(str_repeat('é', 61), $reason, 'the cap must land whole, never mid-codepoint');
    }

    public function testOpcodeNamesCoverEveryOpcodeAndFlagTheUnknownOnes(): void
    {
        self::assertSame('CONTINUATION', Frame::opcodeName(Frame::OP_CONTINUATION));
        self::assertSame('TEXT', Frame::opcodeName(Frame::OP_TEXT));
        self::assertSame('BINARY', Frame::opcodeName(Frame::OP_BINARY));
        self::assertSame('CLOSE', Frame::opcodeName(Frame::OP_CLOSE));
        self::assertSame('PING', Frame::opcodeName(Frame::OP_PING));
        self::assertSame('PONG', Frame::opcodeName(Frame::OP_PONG));
        self::assertSame('UNKNOWN(0x03)', Frame::opcodeName(0x3));
    }

    /**
     * Decode one masked client frame written by Frame::encode back into
     * its parts. Test-only; production never reads its own masks twice.
     *
     * @return  array{fin:bool,opcode:int,payload:string}
     */
    private static function unmask(string $frame): array
    {
        $byte0 = \ord($frame[0]);
        $opcode = $byte0 & 0x0F;
        $lengthField = \ord($frame[1]) & 0x7F;
        $offset = 2;

        if ($lengthField === 126) {
            $length = unpack('n', substr($frame, 2, 2))[1];
            $offset = 4;
        } elseif ($lengthField === 127) {
            $length = unpack('J', substr($frame, 2, 8))[1];
            $offset = 10;
        } else {
            $length = $lengthField;
        }

        $mask = substr($frame, $offset, 4);
        $masked = substr($frame, $offset + 4, $length);
        $payload = '';

        for ($index = 0; $index < strlen($masked); ++$index) {
            $payload .= $masked[$index] ^ $mask[$index % 4];
        }

        return ['fin' => ($byte0 & 0x80) !== 0, 'opcode' => $opcode, 'payload' => $payload];
    }
}
