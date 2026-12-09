<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Osc52;
use SugarCraft\Clipboard\Selection;
use SugarCraft\Clipboard\Terminator;

/**
 * Byte pins for the OSC 52 emitter and parser. The set shape is pinned
 * byte-identical to sugar-core's Ansi::setClipboard output so the planned
 * delegate flip (sugar-core Util/Clipboard -> sugar-clipboard) moves zero
 * bytes: that equivalence is the migration contract.
 */
final class Osc52Test extends TestCase
{
    public function testSetProducesTheShippedByteShape(): void
    {
        self::assertSame(
            "\x1b]52;c;" . base64_encode('hello') . "\x07",
            Osc52::set('hello'),
        );
    }

    public function testSetHonoursSelectionAndTerminator(): void
    {
        self::assertSame(
            "\x1b]52;p;" . base64_encode('hi') . "\x1b\\",
            Osc52::set('hi', Selection::PRIMARY, Terminator::St),
        );
        self::assertSame(
            "\x1b]52;3;" . base64_encode('hi') . "\x07",
            Osc52::set('hi', '3'),
        );
        self::assertSame(
            "\x1b]52;c,p;" . base64_encode('hi') . "\x07",
            Osc52::set('hi', 'c,p'),
        );
    }

    public function testSetCarriesMultibyteVerbatimWhenUnderTheCeilings(): void
    {
        self::assertSame(
            "\x1b]52;c;" . base64_encode('héllo wörld') . "\x07",
            Osc52::set('héllo wörld'),
        );
    }

    public function testSetOfEmptyTextCarriesEmptyPayload(): void
    {
        self::assertSame("\x1b]52;c;\x07", Osc52::set(''));
    }

    public function testSetRefusesAForgedSelectionBeforeEmittingAnything(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Osc52::set('payload', "c;?\x07");
    }

    public function testQueryIsTheReadLeg(): void
    {
        self::assertSame("\x1b]52;c;?\x07", Osc52::query());
        self::assertSame("\x1b]52;s;?\x1b\\", Osc52::query(Selection::SECONDARY, Terminator::St));
    }

    public function testClipPassesShortTextThrough(): void
    {
        [$kept, $clipped] = Osc52::clip('hello', 100, 100);
        self::assertSame('hello', $kept);
        self::assertFalse($clipped);
    }

    public function testCharClipCountsCodepointsNotBytes(): void
    {
        [$kept, $clipped] = Osc52::clip('héllo wörld', 5, 10_000);
        self::assertSame('héllo', $kept);
        self::assertTrue($clipped);
    }

    public function testByteClipNeverLeavesAPartialCodepoint(): void
    {
        // 'é' is two bytes; a five-byte ceiling must land on a codepoint
        // boundary (two é's = four bytes) and never a dangling lead byte.
        [$kept, $clipped] = Osc52::clip(str_repeat('é', 10), 10_000, 5);
        self::assertSame('éé', $kept);
        self::assertSame(4, strlen($kept));
        self::assertTrue($clipped);
        self::assertSame(1, preg_match('//u', $kept), 'kept slice must be valid UTF-8');
    }

    public function testClipIsANoopAtExactlyTheByteCeiling(): void
    {
        [$kept, $clipped] = Osc52::clip('abc', 10, 3);
        self::assertSame('abc', $kept);
        self::assertFalse($clipped);
    }

    public function testClipRefusesNegativeCeilings(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Osc52::clip('x', -1, 100);
    }

    public function testClipRefusesNegativeByteCeiling(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Osc52::clip('x', 100, -1);
    }

    public function testSetAppliesTheCeilingsToThePayload(): void
    {
        $sequence = Osc52::set('abcdefgh', 'c', Terminator::Bel, 4, 1_048_576);
        self::assertSame("\x1b]52;c;" . base64_encode('abcd') . "\x07", $sequence);
    }

    public function testDefaultsMatchTheDocumentedCeilings(): void
    {
        self::assertSame(65_536, Osc52::MAX_CHARS);
        self::assertSame(1_048_576, Osc52::MAX_BYTES);

        $huge = str_repeat('x', 70_000);
        $decoded = Osc52::decode(Osc52::parse(Osc52::set($huge))['data']);
        self::assertIsString($decoded);
        self::assertSame(65_536, strlen($decoded), 'the char ceiling rode through the wire');
    }

    public function testParseRecognisesAWriteFrame(): void
    {
        $frame = "\x1b]52;p;" . base64_encode('secret') . "\x07";
        self::assertSame(
            ['kind' => 'write', 'selection' => 'p', 'data' => base64_encode('secret')],
            Osc52::parse($frame),
        );
        self::assertSame('secret', Osc52::decode(Osc52::parse($frame)['data']));
    }

    public function testParseRecognisesAQueryFrameWithEitherTerminator(): void
    {
        self::assertSame(
            ['kind' => 'read', 'selection' => 'c', 'data' => null],
            Osc52::parse("\x1b]52;c;?\x07"),
        );
        self::assertSame(
            ['kind' => 'read', 'selection' => 's', 'data' => null],
            Osc52::parse("\x1b]52;s;?\x1b\\"),
        );
    }

    public function testParseAcceptsTheBareUnframedPayloadForServerBridges(): void
    {
        self::assertSame(
            ['kind' => 'write', 'selection' => 's', 'data' => base64_encode('x')],
            Osc52::parse('52;s;' . base64_encode('x')),
        );
    }

    public function testParseRefusesForeignAndGarbageFrames(): void
    {
        self::assertNull(Osc52::parse("\x1b]53;c;abc\x07"));
        self::assertNull(Osc52::parse(''));
        self::assertNull(Osc52::parse('not an osc'));
        self::assertNull(Osc52::parse("\x1b]52;z;" . base64_encode('x') . "\x07"));
        self::assertNull(Osc52::parse("\x1b]52;\x07"));
    }

    public function testDecodeIsStrictBase64(): void
    {
        self::assertNull(Osc52::decode('!!!not base64!!!'));
        self::assertSame('', Osc52::decode(''));
        self::assertSame('hi', Osc52::decode(base64_encode('hi')));
    }

    public function testBuildReadResponseIsUnframedForTheServerBridge(): void
    {
        // Parity with candy-git-server's Osc52::buildReadResponse: the
        // emitter frames, the bridge answers with the bare payload.
        self::assertSame(
            '52;p;' . base64_encode('answer'),
            Osc52::buildReadResponse('p', 'answer'),
        );
    }

    public function testBuildReadResponseValidatesItsSelection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Osc52::buildReadResponse(";\x07", 'x');
    }
}
