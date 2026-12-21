<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests\Codec;

use PHPUnit\Framework\TestCase;
use SugarCraft\AnsiParser\Codec\Dcs;

/**
 * Dcs codec classification + labels.
 */
final class DcsTest extends TestCase
{
    public function testTruncatedSequenceIsReportedAsSuchInsteadOfGuessed(): void
    {
        $dcs = Dcs::parse(0, [1, 2]);

        self::assertTrue($dcs->isTruncated());
        self::assertSame(Dcs::KIND_TRUNCATED, $dcs->kind());
        self::assertFalse($dcs->isSixel());
        self::assertSame('DCS truncated (no final byte; 2 param slot(s), 0 data bytes)', $dcs->describe());
    }

    public function testSixelIsClassifiedByItsFinalByte(): void
    {
        $dcs = Dcs::parse(\ord('q'), [0, 1, 0], 0, 0, '"1;1;2;2###');

        self::assertFalse($dcs->isTruncated());
        self::assertTrue($dcs->isSixel());
        self::assertSame(Dcs::KIND_SIXEL, $dcs->kind());
        self::assertSame('sixel image (11 bytes)', $dcs->describe());
    }

    public function testDecrqssRequestSharesTheFinalByteButNotTheIntermediate(): void
    {
        $dcs = Dcs::parse(\ord('q'), [], 0, \ord('$'), '"p');

        self::assertSame(Dcs::KIND_DECRQSS, $dcs->kind());
        self::assertFalse($dcs->isSixel());
        self::assertSame('DECRQSS request "p', $dcs->describe());
    }

    public function testDecrpssReplyIsClassifiedByFinalAndIntermediate(): void
    {
        $dcs = Dcs::parse(\ord('r'), [1], 0, \ord('$'), '0$p');

        self::assertSame(Dcs::KIND_DECRPSS, $dcs->kind());
        self::assertSame('DECRPSS reply 1$r0$p', $dcs->describe());
    }

    public function testXtversionReplyIsClassifiedByPrefixAndFinal(): void
    {
        $dcs = Dcs::parse(\ord('|'), [], \ord('>'), 0, '1.20.0');

        self::assertSame(Dcs::KIND_XTVERSION, $dcs->kind());
        self::assertSame('terminal version (XTVERSION reply): 1.20.0', $dcs->describe());
    }

    public function testTmuxPassthroughEnvelopeIsRecognized(): void
    {
        $dcs = Dcs::parse(\ord('t'), [], 0, 0, 'mux;abc');

        self::assertSame(Dcs::KIND_TMUX, $dcs->kind());
        self::assertSame('tmux passthrough (7 bytes)', $dcs->describe());
    }

    public function testGenericDcsKeepsItsFinalByteInTheLabel(): void
    {
        $dcs = Dcs::parse(\ord('p'), [], 0, 0, 'data');

        self::assertSame(Dcs::KIND_DCS, $dcs->kind());
        self::assertSame('DCS pdata', $dcs->describe());
    }

    public function testPayloadControlBytesAreEscapedNotCopied(): void
    {
        $dcs = Dcs::parse(\ord('p'), [], 0, 0, "\x1b[31m");

        self::assertStringContainsString('\x1B[31m', $dcs->describe());
        self::assertStringNotContainsString("\x1b", $dcs->describe());
    }

    public function testLongPayloadsAreClippedInTheLabel(): void
    {
        $dcs = Dcs::parse(\ord('p'), [], 0, 0, str_repeat('A', 200));

        $label = $dcs->describe();
        self::assertStringEndsWith('…', $label);
        // 'DCS p' prefix + 80 clipped bytes + the 3-byte ellipsis.
        self::assertSame(\strlen('DCS p') + 80 + 3, \strlen($label));
    }

    public function testTypedAccessorsRoundTripEachFieldOfADistinctFixture(): void
    {
        // Finding sugar-ansi-parser-008: describe() folds the five dispatch
        // fields into one label (params to a count, data to an excerpt), so
        // every value was pinned only in composition — a mutation swapping
        // prefix with intermediate, or reordering params, stayed green while
        // typed-API consumers (DECRIQSS/DECRPSS/tmux/sixel routing) observed
        // wrong bytes. Pin each accessor individually on a fixture whose five
        // fields are pairwise distinct.
        $dcs = Dcs::parse(\ord('r'), [1, 0, 2], \ord('"'), \ord('$'), '0$p');

        self::assertSame(\ord('r'), $dcs->final());
        self::assertSame([1, 0, 2], $dcs->params());
        self::assertSame(\ord('"'), $dcs->prefix());
        self::assertSame(\ord('$'), $dcs->intermediate());
        self::assertSame('0$p', $dcs->data());
        // kind() consumes the fields individually (final 'r' + intermediate
        // '$'), so it is a second pin on the same wiring: a prefix/intermediate
        // swap anywhere in parse() turns DECRPSS into a generic DCS here.
        self::assertSame(Dcs::KIND_DECRPSS, $dcs->kind());

        // The default-argument shape, pinned through the same accessors.
        $bare = Dcs::parse(\ord('q'));

        self::assertSame(\ord('q'), $bare->final());
        self::assertSame([], $bare->params());
        self::assertSame(0, $bare->prefix());
        self::assertSame(0, $bare->intermediate());
        self::assertSame('', $bare->data());
    }

    public function testDecrpssReplyWithoutParamsSaysSoInsteadOfLeakingTheSentinel(): void
    {
        $dcs = Dcs::parse(\ord('r'), [], 0, \ord('$'), '0p1;2$r');

        self::assertSame(Dcs::KIND_DECRPSS, $dcs->kind());
        self::assertSame('DECRPSS reply (no parameter)$r0p1;2$r', $dcs->describe());

        // A present param still prints its number, and 0 is a real register,
        // not a missing marker.
        self::assertSame(
            'DECRPSS reply 1$r0$p',
            Dcs::parse(\ord('r'), [1], 0, \ord('$'), '0$p')->describe(),
        );
        self::assertSame(
            'DECRPSS reply 0$r',
            Dcs::parse(\ord('r'), [0], 0, \ord('$'), '')->describe(),
        );
        // -1 is the parser's missing-parameter marker, reachable straight from
        // the stream (`ESC P ;$r ESC \` dispatches [-1, -1] — verified through
        // Parser at landing); it must print as "(no parameter)", never as a
        // fabricated register number (finding sugar-ansi-parser-016).
        self::assertSame(
            'DECRPSS reply (no parameter)$r',
            Dcs::parse(\ord('r'), [-1], 0, \ord('$'), '')->describe(),
        );
        self::assertSame(
            'DECRPSS reply (no parameter)$r',
            Dcs::parse(\ord('r'), [-1, 123], 0, \ord('$'), '')->describe(),
        );
    }

    public function testForgedFinalByteCannotInjectRawControlBytesIntoTheLabel(): void
    {
        // parse() is public and takes an arbitrary int; a final outside the
        // legal 0x40-0x7E band must be escaped, never copied verbatim.
        $dcs = Dcs::parse(0x1B, [], 0, 0, 'x');

        self::assertSame('DCS \x1Bx', $dcs->describe());
        self::assertStringNotContainsString("\x1b", $dcs->describe());

        $high = Dcs::parse(0x80, [], 0, 0, '');
        self::assertSame('DCS \x80', $high->describe());
    }
}
