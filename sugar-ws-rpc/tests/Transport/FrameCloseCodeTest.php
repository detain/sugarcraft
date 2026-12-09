<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Transport;

use PHPUnit\Framework\TestCase;
use SugarCraft\WsRpc\Transport\Frame;

/**
 * Review finding F6 answered with an exhaustive table sweep: every close
 * code the library recognises is classified sendable/receivable, and the
 * echo mapping NEVER produces a code that would itself be an invalid close.
 */
final class FrameCloseCodeTest extends TestCase
{
    /**
     * @return iterable<string, array{int}>
     */
    public static function sendableCodes(): iterable
    {
        foreach ([1000, 1001, 1003, 1008, 1009, 1010, 1011, 1012, 1013, 4000, 4001, 4998, 4999] as $code) {
            yield (string) $code => [$code];
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function nonSendableCodes(): iterable
    {
        foreach ([0, 999, 1002, 1004, 1005, 1006, 1007, 1014, 1015, 1024, 2999, 3000, 3500, 5000, 10000, 65535] as $code) {
            yield (string) $code => [$code];
        }
    }

    /**
     * @dataProvider sendableCodes
     */
    public function testSendableCodesAreRecognisedAndEchoedUnchanged(int $code): void
    {
        self::assertTrue(Frame::isSendableCloseCode($code));
        self::assertSame($code, Frame::echoableCloseCode($code));
    }

    /**
     * @dataProvider nonSendableCodes
     */
    public function testNonSendableCodesFallBackToInternalErrorOnEcho(int $code): void
    {
        self::assertFalse(Frame::isSendableCloseCode($code));
        self::assertSame(Frame::CLOSE_INTERNAL_ERROR, Frame::echoableCloseCode($code));
        self::assertTrue(Frame::isSendableCloseCode(Frame::echoableCloseCode($code)));
    }

    public function testTheEchoMappingIsAlwaysSendableAcrossTheEntireUInt16Range(): void
    {
        for ($code = 0; $code <= 65535; ++$code) {
            self::assertTrue(
                Frame::isSendableCloseCode(Frame::echoableCloseCode($code)),
                "echoableCloseCode({$code}) must name a sendable code",
            );
        }
    }

    public function testTheReceivableSetFollowsRfc6455SectionSevenPointFour(): void
    {
        $receivable = [1000, 1001, 1002, 1003, 1007, 1008, 1009, 1010, 1011, 1012, 1013, 1024, 3000, 4000, 4999];
        $forbidden = [0, 999, 1004, 1005, 1006, 1014, 1015, 1025, 2999, 5000, 65535];

        foreach ($receivable as $code) {
            self::assertTrue(Frame::isReceivableCloseCode($code), "{$code} should be receivable");
        }

        foreach ($forbidden as $code) {
            self::assertFalse(Frame::isReceivableCloseCode($code), "{$code} should never appear on the wire");
        }
    }

    public function testTheCloseReasonWireCapMatchesTheStandard(): void
    {
        self::assertSame(123, Frame::MAX_CLOSE_REASON_BYTES);
    }
}
