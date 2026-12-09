<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Transport;

use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Transport\Frame;
use SugarCraft\WsRpc\Transport\FrameDecoder;

/**
 * The server-to-client validity policy: every RFC 6455 violation must fire
 * exactly one loud protocol-error (or close) callback and terminate the
 * machine. Frames here are built UNMASKED, as servers send them.
 */
final class FrameDecoderTest extends TestCase
{
    /** @var list<string> */
    private array $texts = [];

    /** @var list<string> */
    private array $pings = [];

    /** @var list<string> */
    private array $pongs = [];

    /** @var list<array{int,string}> */
    private array $closes = [];

    /** @var list<array{string,int}> */
    private array $errors = [];

    private function decoder(int $maxMessageBytes = 4194304): FrameDecoder
    {
        $texts = &$this->texts;
        $pings = &$this->pings;
        $pongs = &$this->pongs;
        $closes = &$this->closes;
        $errors = &$this->errors;

        return new FrameDecoder(
            static function (string $text) use (&$texts): void {
                $texts[] = $text;
            },
            static function (string $payload) use (&$pings): void {
                $pings[] = $payload;
            },
            static function (string $payload) use (&$pongs): void {
                $pongs[] = $payload;
            },
            static function (int $code, string $reason) use (&$closes): void {
                $closes[] = [$code, $reason];
            },
            static function (string $why, int $closeCode) use (&$errors): void {
                $errors[] = [$why, $closeCode];
            },
            $maxMessageBytes,
        );
    }

    /**
     * Build one unmasked server frame (the law §5.1: servers never mask).
     */
    private static function unmasked(int $opcode, string $payload, bool $fin = true, int $rsv = 0): string
    {
        $byte0 = ($fin ? 0x80 : 0x00) | (($rsv & 0x07) << 4) | ($opcode & 0x0F);
        $length = strlen($payload);

        if ($length <= 125) {
            return chr($byte0) . chr($length) . $payload;
        }

        if ($length <= 0xFFFF) {
            return chr($byte0) . chr(126) . pack('n', $length) . $payload;
        }

        return chr($byte0) . chr(127) . pack('J', $length) . $payload;
    }

    public function testBufferingAcrossPushesEmitsExactlyOneMessage(): void
    {
        $decoder = $this->decoder();
        $frame = self::unmasked(Frame::OP_TEXT, 'hello world');

        $decoder->push(substr($frame, 0, 5));
        self::assertSame([], $this->texts);

        $decoder->push(substr($frame, 5));
        self::assertSame(['hello world'], $this->texts);
        self::assertFalse($decoder->isTerminated());
    }

    public function testTwoFramesInOnePushAreEmittedInOrder(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_TEXT, 'one') . self::unmasked(Frame::OP_TEXT, 'two'));

        self::assertSame(['one', 'two'], $this->texts);
    }

    public function testAnEmptyPayloadStillEmitsAnEmptyMessage(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_TEXT, ''));

        self::assertSame([''], $this->texts);
    }

    public function testReservedBitsWithoutAnExtensionAreAProtocolError(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_TEXT, 'x', rsv: 1));

        self::assertCount(1, $this->errors);
        self::assertStringContainsString('RSV bits', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_PROTOCOL_ERROR, $this->errors[0][1]);
        self::assertTrue($decoder->isTerminated());
    }

    public function testMaskedServerFramesAreRefused(): void
    {
        $decoder = $this->decoder();
        $decoder->push(chr(0x81) . chr(0x80 | 2) . random_bytes(4) . 'xy');

        self::assertStringContainsString('must not be masked', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_PROTOCOL_ERROR, $this->errors[0][1]);
    }

    public function testUnknownOpcodesAreRefused(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(0x3, 'x'));

        self::assertStringContainsString('unknown opcode UNKNOWN(0x03)', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_PROTOCOL_ERROR, $this->errors[0][1]);
    }

    public function testFragmentedControlFramesAreRefused(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_PING, 'p', fin: false));

        self::assertStringContainsString('control frame must not be fragmented', $this->errors[0][0]);
    }

    public function testOversizedControlPayloadsAreRefused(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_PING, str_repeat('p', 200)));

        self::assertStringContainsString('control payload of 200 bytes exceeds the 125-byte limit', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_PROTOCOL_ERROR, $this->errors[0][1]);
    }

    public function testNonMinimalSixteenBitLengthsAreRefused(): void
    {
        $decoder = $this->decoder();
        $decoder->push(chr(0x81) . chr(126) . pack('n', 10) . str_repeat('x', 10));

        self::assertStringContainsString('non-minimal length encoding: 16-bit field carries 10', $this->errors[0][0]);
    }

    public function testNonMinimalSixtyFourBitLengthsAreRefused(): void
    {
        $decoder = $this->decoder();
        $decoder->push(chr(0x81) . chr(127) . pack('J', 100) . str_repeat('x', 100));

        self::assertStringContainsString('64-bit field carries 100', $this->errors[0][0]);
    }

    public function testTheHighBitOfASixtyFourBitLengthIsRefused(): void
    {
        $decoder = $this->decoder();
        $decoder->push(chr(0x81) . chr(127) . "\x80" . str_repeat("\x00", 7));

        self::assertStringContainsString('63-bit', $this->errors[0][0]);
    }

    public function testPartialLengthHeadersStayBuffered(): void
    {
        $decoder = $this->decoder();
        $decoder->push(chr(0x81) . chr(127) . str_repeat("\x00", 5));

        self::assertSame([], $this->errors);
        self::assertSame([], $this->texts);
        self::assertFalse($decoder->isTerminated());
    }

    public function testASingleFrameOverTheMessageLimitClosesTooLarge(): void
    {
        $decoder = $this->decoder(maxMessageBytes: 10);
        $decoder->push(self::unmasked(Frame::OP_TEXT, str_repeat('x', 20)));

        self::assertStringContainsString('frame payload of 20 bytes exceeds the 10-byte message limit', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_TOO_LARGE, $this->errors[0][1]);
    }

    public function testFragmentedMessagesAccumulateUnderTheSharedLimit(): void
    {
        $decoder = $this->decoder(maxMessageBytes: 10);
        $decoder->push(self::unmasked(Frame::OP_TEXT, '12345', fin: false));
        $decoder->push(self::unmasked(Frame::OP_CONTINUATION, '123456'));

        self::assertStringContainsString('a fragmented message exceeds the 10-byte limit', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_TOO_LARGE, $this->errors[0][1]);
    }

    public function testBinaryFramesTriggerTheUnsupportedDataPolicy(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_BINARY, 'bytes'));

        self::assertStringContainsString('text-only client', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_UNSUPPORTED_DATA, $this->errors[0][1]);
        self::assertTrue($decoder->isTerminated());
    }

    public function testTextPayloadsMustBeValidUtf8(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_TEXT, "\xFF\xFE"));

        self::assertStringContainsString('a TEXT payload must be valid UTF-8', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_INVALID_PAYLOAD, $this->errors[0][1]);
    }

    public function testFragmentReassemblyChecksTheWholeMessageForUtf8(): void
    {
        $decoder = $this->decoder();
        // A UTF-8 sequence may legally straddle fragment boundaries: the rule
        // applies to the REASSEMBLED message, never to a fragment in isolation.
        $decoder->push(self::unmasked(Frame::OP_TEXT, "caf\xC3", fin: false));
        $decoder->push(self::unmasked(Frame::OP_CONTINUATION, "\xA9"));

        self::assertSame([], $this->errors, 'the fragments do not need to be valid UTF-8 on their own');
        self::assertSame(['café'], $this->texts);

        $broken = $this->decoder();
        $broken->push(self::unmasked(Frame::OP_TEXT, 'x', fin: false));
        $broken->push(self::unmasked(Frame::OP_CONTINUATION, "\xFF\xFE"));

        self::assertStringContainsString('a TEXT payload must be valid UTF-8', $this->errors[0][0]);
    }

    public function testASecondDataFrameWhileFragmentingIsAProtocolError(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_TEXT, 'a', fin: false));
        $decoder->push(self::unmasked(Frame::OP_TEXT, 'b'));

        self::assertStringContainsString('a new TEXT frame arrived while a fragment is in flight', $this->errors[0][0]);
    }

    public function testAContinuationWithoutAFragmentIsAProtocolError(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_CONTINUATION, 'orphan'));

        self::assertStringContainsString('CONTINUATION frame arrived with no fragment in flight', $this->errors[0][0]);
    }

    public function testControlFramesInterleaveFreelyIntoFragmentedMessages(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_TEXT, 'ab', fin: false));
        $decoder->push(self::unmasked(Frame::OP_PING, 'p'));
        $decoder->push(self::unmasked(Frame::OP_CONTINUATION, 'cd', fin: true));

        self::assertSame(['p'], $this->pings);
        self::assertSame(['abcd'], $this->texts);
        self::assertSame([], $this->errors);
    }

    public function testPingAndPongPayloadsCarryTheUtf8RuleToo(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_PING, "\xFF\xFE"));

        self::assertStringContainsString('a PING payload must be valid UTF-8', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_INVALID_PAYLOAD, $this->errors[0][1]);
    }

    public function testEmptyPingAndPongPayloadsAreAccepted(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_PING, ''));
        $decoder->push(self::unmasked(Frame::OP_PONG, ''));

        self::assertSame([''], $this->pings);
        self::assertSame([''], $this->pongs);
        self::assertSame([], $this->errors);
    }

    public function testACloseFrameWithoutPayloadReportsStatusNoStatus(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_CLOSE, ''));

        self::assertSame([[Frame::CLOSE_NO_STATUS, '']], $this->closes);
        self::assertSame([], $this->errors);
        self::assertTrue($decoder->isTerminated());
    }

    public function testAOneByteClosePayloadIsMalformed(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_CLOSE, "\x03"));

        self::assertStringContainsString('CLOSE payload shorter than 2 bytes', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_PROTOCOL_ERROR, $this->errors[0][1]);
    }

    public function testStatusOnlyCloseCodesAreRefusedOnTheWire(): void
    {
        foreach ([1005, 1006, 1015] as $code) {
            $this->errors = [];
            $decoder = $this->decoder();
            $decoder->push(self::unmasked(Frame::OP_CLOSE, pack('n', $code)));

            self::assertStringContainsString("close code {$code} must never appear on the wire", $this->errors[0][0]);
            self::assertSame(Frame::CLOSE_PROTOCOL_ERROR, $this->errors[0][1]);
        }
    }

    public function testReceivableCloseCodesDeliverCodeAndReason(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_CLOSE, pack('n', 1001) . 'see ya'));

        self::assertSame([[1001, 'see ya']], $this->closes);
        self::assertTrue($decoder->isTerminated());
    }

    public function testCloseReasonsMustBeValidUtf8(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_CLOSE, pack('n', 1000) . "\xFF\xFE"));

        self::assertStringContainsString('a close reason must be valid UTF-8', $this->errors[0][0]);
        self::assertSame(Frame::CLOSE_INVALID_PAYLOAD, $this->errors[0][1]);
    }

    public function testTheDecoderIsInertAfterTerminating(): void
    {
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_CLOSE, pack('n', 1000)));
        $decoder->push(self::unmasked(Frame::OP_TEXT, 'late'));

        self::assertSame([], $this->texts, 'frames after a close must not be delivered');
        self::assertSame([], $this->errors);
    }

    public function testPushOfEmptyBytesIsANoOp(): void
    {
        $decoder = $this->decoder();
        $decoder->push('');

        self::assertFalse($decoder->isTerminated());
        self::assertSame([], $this->texts);
    }

    public function testALargeTextFrameRoundTripsThroughTheSixtyFourBitPath(): void
    {
        $payload = str_repeat('z', 70000);
        $decoder = $this->decoder();
        $decoder->push(self::unmasked(Frame::OP_TEXT, $payload));

        self::assertSame([$payload], $this->texts);
    }
}
