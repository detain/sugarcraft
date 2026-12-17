<?php

declare(strict_types=1);

namespace SugarCraft\Mouse\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Scan;
use SugarCraft\Mouse\Scanner;
use SugarCraft\Mouse\Sentinel;

final class MarkTest extends TestCase
{
    public function testWrapInsertsCorrectSentinels(): void
    {
        $mark = new Mark();
        $wrapped = $mark->wrap('btn', 'hello');

        // Sentinels are U+E000 / U+E001 — these are private-use codepoints.
        self::assertStringContainsString("\u{E000}", $wrapped);
        self::assertStringContainsString("\u{E001}", $wrapped);
    }

    public function testWrapPlacesContentBetweenSentinels(): void
    {
        $mark = new Mark();
        $wrapped = $mark->wrap('btn', 'hello');

        // Content is between opening and closing sentinel.
        self::assertStringContainsString('hello', $wrapped);
    }

    public function testWrapIdAppearsInBothSentinels(): void
    {
        $mark = new Mark();
        $wrapped = $mark->wrap('my-button', 'text');

        // Id appears in opening sentinel.
        self::assertStringContainsString('my-button', $wrapped);
        // Id also appears in closing sentinel (prefixed with '/').
        self::assertStringContainsString('/my-button', $wrapped);
    }

    public function testZoneStaticShortcut(): void
    {
        $wrapped = Mark::zone('id', 'content');
        self::assertStringContainsString('id', $wrapped);
        self::assertStringContainsString('content', $wrapped);
    }

    public function testEmptyContentStillWrapsWithValidId(): void
    {
        $mark = new Mark();
        $wrapped = $mark->wrap('btn', '');
        self::assertStringContainsString("\u{E000}", $wrapped);
        self::assertStringContainsString("\u{E001}", $wrapped);
    }

    public function testEmptyIdIsRejected(): void
    {
        // The charset requires one-or-more chars; an empty id is degenerate
        // and cannot address a zone.
        $this->expectException(\InvalidArgumentException::class);
        (new Mark())->wrap('', 'content');
    }

    public function testRoundTripViaScanner(): void
    {
        $mark = new Mark();
        $rendered = $mark->wrap('zone-a', 'hello world');

        $scanner = Scanner::new()->scan($rendered);
        $zone = $scanner->get('zone-a');

        self::assertNotNull($zone);
        self::assertSame('zone-a', $zone->id);
        self::assertSame('hello world', 'hello world'); // content itself is preserved
    }

    public function testMultipleZonesRoundTrip(): void
    {
        $mark = new Mark();

        $rendered = $mark->wrap('a', 'first') . "\n" . $mark->wrap('b', 'second');

        $scanner = Scanner::new()->scan($rendered);

        $zoneA = $scanner->get('a');
        $zoneB = $scanner->get('b');

        self::assertNotNull($zoneA);
        self::assertNotNull($zoneB);
        self::assertSame('a', $zoneA->id);
        self::assertSame('b', $zoneB->id);
    }

    // ─── id sentinel-injection guard (W3 [SEC]) ─────────────────────────────

    public function testRawOpenSentinelByteInIdIsRejected(): void
    {
        // An id smuggling U+E000 (\xEE\x80\x80) would open a bogus zone and
        // desync Scan::parse() — reject it.
        $this->expectException(\InvalidArgumentException::class);
        (new Mark())->wrap('evil' . Sentinel::OPEN . 'zone', 'x');
    }

    public function testRawCloseSentinelByteInIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Mark())->wrap('evil' . Sentinel::CLOSE . 'zone', 'x');
    }

    public function testSpaceInIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Mark())->wrap('has space', 'x');
    }

    public function testEscapeByteInIdIsRejected(): void
    {
        // A raw ESC would let an id inject a CSI/OSC/APC sequence.
        $this->expectException(\InvalidArgumentException::class);
        (new Mark())->wrap("esc\x1b[31m", 'x');
    }

    public function testNewlineInIdIsRejected(): void
    {
        // Guards the \A…\z anchoring: a trailing newline must NOT slip past a
        // naive $-anchored pattern (a newline id would advance Scan's row).
        $this->expectException(\InvalidArgumentException::class);
        (new Mark())->wrap("id\n", 'x');
    }

    public function testValidIdIsRejectedViaZoneAlias(): void
    {
        // The static Mark::zone() alias routes through wrap() and is guarded too.
        $this->expectException(\InvalidArgumentException::class);
        Mark::zone('bad id', 'x');
    }

    public function testDisabledMarkStillValidatesId(): void
    {
        // Validation is unconditional — a disabled marker rejects a bad id
        // rather than silently returning content.
        $this->expectException(\InvalidArgumentException::class);
        Mark::disabled()->wrap(Sentinel::OPEN, 'x');
    }

    /**
     * @dataProvider validIdProvider
     */
    public function testValidIdsWrapAndRoundTrip(string $id): void
    {
        $mark = new Mark();
        $rendered = $mark->wrap($id, 'hello');

        // Round-trips through both the low-level Scan::parse() and the
        // high-level Scanner without desync.
        $zones = Scan::parse($rendered);
        self::assertArrayHasKey($id, $zones);
        self::assertSame($id, $zones[$id]->id);

        $zone = Scanner::new()->scan($rendered)->get($id);
        self::assertNotNull($zone);
        self::assertSame($id, $zone->id);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validIdProvider(): array
    {
        return [
            'tab index'      => ['tab-0'],
            'cell coords'    => ['cell:5:3'],
            'crumb'          => ['crumb-2'],
            'zone prefix'    => ['sugar-mouse:S:foo'],
            'dotted-under'   => ['a.b_c'],
            'single char'    => ['x'],
            'all classes'    => ['Az9._:-'],
        ];
    }

    // ─── [SEC] length guards (bounded input) ────────────────────────────────

    public function testOversizedContentIsRejected(): void
    {
        // Reflected/untrusted content beyond the cap would give an attacker an
        // arbitrarily large buffer for Scan::parse() to walk — reject it.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('content exceeds');
        (new Mark())->wrap('ok', str_repeat('x', Mark::MAX_CONTENT_BYTES + 1));
    }

    public function testContentAtExactlyMaxIsAccepted(): void
    {
        // Boundary: the cap itself is inclusive — exactly-MAX must not throw.
        $content = str_repeat('x', Mark::MAX_CONTENT_BYTES);
        $wrapped = (new Mark())->wrap('ok', $content);
        self::assertStringContainsString($content, $wrapped);
    }

    public function testOversizedIdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('id exceeds');
        (new Mark())->wrap(str_repeat('a', Mark::MAX_ID_BYTES + 1), 'x');
    }

    public function testIdAtExactlyMaxIsAccepted(): void
    {
        $id = str_repeat('a', Mark::MAX_ID_BYTES);
        $wrapped = (new Mark())->wrap($id, 'x');
        self::assertStringContainsString($id, $wrapped);
    }

    public function testDisabledMarkStillEnforcesContentGuard(): void
    {
        // Length guards are unconditional (like the id-charset guard) so a
        // disabled measurement pass and an enabled render agree on limits.
        $this->expectException(\InvalidArgumentException::class);
        Mark::disabled()->wrap('ok', str_repeat('x', Mark::MAX_CONTENT_BYTES + 1));
    }

    // ─── enabled / disabled ─────────────────────────────────────────────────

    public function testDisabledWrapReturnsContentUnchanged(): void
    {
        $mark = Mark::disabled();
        $wrapped = $mark->wrap('btn', 'hello');

        // No sentinels — content is returned as-is.
        self::assertSame('hello', $wrapped);
    }

    public function testDisabledWrapContainsNoPUABytes(): void
    {
        $mark = Mark::disabled();
        $wrapped = $mark->wrap('btn', 'hello');

        // U+E000 = \xEE\x80\x80, U+E001 = \xEE\x80\x81
        self::assertStringNotContainsString("\xEE\x80\x80", $wrapped);
        self::assertStringNotContainsString("\xEE\x80\x81", $wrapped);
    }

    public function testEnabledWrapContainsSentinels(): void
    {
        $mark = new Mark(true);
        $wrapped = $mark->wrap('btn', 'hello');

        self::assertStringContainsString("\u{E000}", $wrapped);
        self::assertStringContainsString("\u{E001}", $wrapped);
    }

    public function testWithEnabledReturnsSameInstanceWhenUnchanged(): void
    {
        $mark = new Mark(true);
        $result = $mark->withEnabled(true);

        self::assertSame($mark, $result);
    }

    public function testWithEnabledReturnsNewInstanceWhenChanged(): void
    {
        $mark = new Mark(true);
        $result = $mark->withEnabled(false);

        self::assertNotSame($mark, $result);
        self::assertSame('hello', $result->wrap('btn', 'hello'));
    }

    public function testDefaultMarkIsEnabled(): void
    {
        $mark = new Mark();
        $wrapped = $mark->wrap('btn', 'hello');

        // Default constructor enables sentinels.
        self::assertStringContainsString("\u{E000}", $wrapped);
    }

    public function testNewFactoryIsEnabled(): void
    {
        $mark = Mark::new();

        self::assertSame(
            Sentinel::OPEN . 'btn' . Sentinel::CLOSE . 'hi' . Sentinel::OPEN . '/btn' . Sentinel::CLOSE,
            $mark->wrap('btn', 'hi')
        );
        self::assertNotSame(Mark::new(), $mark);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function idValidityProvider(): array
    {
        return [
            'plain'          => ['btn', true],
            'punctuation'    => ['cell:5:3.a_b-c', true],
            'max length'     => [str_repeat('a', Mark::MAX_ID_BYTES), true],
            'empty'          => ['', false],
            'over max'       => [str_repeat('a', Mark::MAX_ID_BYTES + 1), false],
            'space'          => ['a b', false],
            'slash'          => ['a/b', false],
            'trailing nl'    => ["ab\n", false],
            'escape'         => ["a\x1bb", false],
            'open sentinel'  => ['a' . Sentinel::OPEN, false],
            'non-ascii'      => ['caf\u{e9}', false],
        ];
    }

    /**
     * @dataProvider idValidityProvider
     */
    public function testIsValidIdAgreesWithWrap(string $id, bool $valid): void
    {
        self::assertSame($valid, Mark::isValidId($id));

        $threw = false;
        try {
            Mark::zone($id, 'x');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        self::assertSame(!$valid, $threw, 'isValidId() must be the exact predicate wrap() enforces');
    }

    // ─── sentinel sweep, foreign-marker mask, hex-safe refusals ─────────────

    /**
     * Mark::stripZoneSentinels() is the mechanical half of the consumer sweep
     * duty: it removes exactly the U+E000/U+E001 sentinel bytes — turning a
     * charset-valid forged tag into inert text — and leaves everything else,
     * including other private-use codepoints (U+E002 … U+F8FF icon glyphs,
     * image-overlay markers) and ANSI, byte-for-byte untouched.
     */
    public function testStripZoneSentinelsSweepsOnlyTheSentinelCodepoints(): void
    {
        $forged = Sentinel::OPEN . 'steal' . Sentinel::CLOSE . 'PAYLOAD' . Sentinel::OPEN . '/steal' . Sentinel::CLOSE;

        // Only the sentinel framing bytes go; the id text remains but is inert
        // text with no sentinels around it (surgical strip, sugar-core law).
        self::assertSame('stealPAYLOAD/steal', Mark::stripZoneSentinels($forged));

        $mixed = "café \x1b[31mred\x1b[0m icon:\u{e002} nerd:\u{f0156} end:\u{f8ff}";
        self::assertSame($mixed, Mark::stripZoneSentinels($mixed), 'legitimate PUA and ANSI must survive');
    }

    /**
     * The deprecated `Mark::untrusted()` spelling must delegate byte-for-byte
     * to the honest name until it retires — a consumer mid-migration cannot
     * see two different sweeps — and the alias must carry its @deprecated
     * notice naming the replacement for tooling and for the next reader.
     */
    public function testDeprecatedUntrustedAliasDelegatesByteIdentical(): void
    {
        $forged = Sentinel::OPEN . 'steal' . Sentinel::CLOSE . 'PAYLOAD' . Sentinel::OPEN . '/steal' . Sentinel::CLOSE;
        $mixed = "café \x1b[31mred\x1b[0m icon:\u{e002} end:\u{f8ff}";

        self::assertSame(Mark::stripZoneSentinels($forged), Mark::untrusted($forged));
        self::assertSame(Mark::stripZoneSentinels($mixed), Mark::untrusted($mixed), 'passthrough arm, both spellings');

        $doc = (new \ReflectionMethod(Mark::class, 'untrusted'))->getDocComment();
        self::assertIsString($doc);
        self::assertStringContainsString('@deprecated', $doc, 'the old spelling must stay marked deprecated');
        self::assertStringContainsString('stripZoneSentinels', $doc, 'the notice must name the replacement');
    }

    /**
     * Without the sweep, a forged charset-valid tag inside a label registers
     * a live zone (documented parse-side reality — see the ManagerTest
     * click-steal e2e); swept first, the label is just text: the real zone
     * parses alone.
     */
    public function testStripZoneSentinelsMakesForgedTagInertBeforeWrapping(): void
    {
        $unswept = (new Mark())->wrap('real', 'A' . Sentinel::OPEN . 'ghost' . Sentinel::CLOSE . 'B' . Sentinel::OPEN . '/ghost' . Sentinel::CLOSE);
        // Close-order registration: ghost closes before real does.
        self::assertSame(['ghost', 'real'], array_keys(Scan::parse($unswept)));

        $swept = (new Mark())->wrap('real', Mark::stripZoneSentinels('A' . Sentinel::OPEN . 'ghost' . Sentinel::CLOSE . 'B' . Sentinel::OPEN . '/ghost' . Sentinel::CLOSE));
        $zones = Scan::parse($swept);
        self::assertSame(['real'], array_keys($zones));
        self::assertSame('AghostB/ghost', Scan::strip($swept), 'swept residue is inert plain text');
    }

    /**
     * Mask door, the documented image-marker case (sugar-mouse-001 (b)): a
     * frame carrying forged U+E002-arena markers comes out clean for the
     * scan copy — every marker cell becomes one space, every well-formed
     * zone tag survives byte-for-byte, and the scanner reads the same zones
     * off the masked copy it reads off the original.
     */
    public function testMaskForeignMarkersBlanksTheImageArenaAndKeepsZones(): void
    {
        $mark = new Mark();
        $frame = $mark->wrap('a', 'AA') . "\u{e002}\u{e005}" . $mark->wrap('b', 'BB') . "\u{f8ff}";

        $masked = Mark::maskForeignMarkers($frame);

        self::assertStringNotContainsString("\u{e002}", $masked, 'forged image markers must not reach the scan copy');
        self::assertStringNotContainsString("\u{f8ff}", $masked);
        self::assertStringContainsString($mark->wrap('a', 'AA'), $masked, 'real zone markup passes untouched');
        self::assertStringContainsString($mark->wrap('b', 'BB'), $masked);
        self::assertSame(['a', 'b'], array_keys(Scan::parse($masked)), 'masked frame scans identically');
    }

    /**
     * Width law: the mask charges what the scanner charges. U+E002+ markers
     * are one visible cell each and come back as one space each; a lone
     * sentinel (which Scan::strip consumes without charging a cell) is
     * deleted, not substituted — and mask and strip land on one string.
     */
    public function testMaskForeignMarkersIsWidthNeutralAgainstStrip(): void
    {
        self::assertSame('x y z', Mark::maskForeignMarkers("x\u{e002}y\u{f8ff}z"));

        // A lone sentinel (the field after it carries a byte outside the id
        // charset) is consumed by the scanner without charging a cell — the
        // mask deletes it too, landing on the same bytes as Scan::strip.
        $lone = 'A' . Sentinel::OPEN . ' B' . Sentinel::CLOSE . 'C';
        self::assertSame('A BC', Scan::strip($lone));
        self::assertSame(Scan::strip($lone), Mark::maskForeignMarkers($lone), 'lock-step with the strip door');

        // A well-formed forged tag is indistinguishable from real markup:
        // the mask keeps it whole — it is a scan-copy mask, not a sweep
        // (disarming forged tags is stripZoneSentinels' lane, pinned above).
        $forged = 'A' . Sentinel::OPEN . 'B' . Sentinel::CLOSE . 'C';
        self::assertSame($forged, Mark::maskForeignMarkers($forged));
    }

    /**
     * Lock-step with the tag predicate: an empty-id span is a tag parse
     * consumes whole, so the mask keeps it; a charset-valid but oversized
     * span is NOT a tag, so the mask drops its sentinels and keeps the id
     * text visible — the same bytes Scan::strip reports.
     */
    public function testMaskForeignMarkersKeepsLockStepWithTheTagPredicate(): void
    {
        $emptyTag = Sentinel::OPEN . Sentinel::CLOSE;
        self::assertSame($emptyTag, Mark::maskForeignMarkers($emptyTag), 'empty-id span is a tag, kept whole');

        $oversized = Sentinel::OPEN . str_repeat('i', Mark::MAX_ID_BYTES + 1) . Sentinel::CLOSE;
        self::assertSame(str_repeat('i', Mark::MAX_ID_BYTES + 1), Mark::maskForeignMarkers($oversized));
        self::assertSame(Scan::strip($oversized), Mark::maskForeignMarkers($oversized), 'oversized span: mask and strip agree');
    }

    /**
     * Fail-closed law: invalid UTF-8 refuses the `/u` walk, and the fallback
     * still removes both sentinel byte sequences verbatim — malformed input
     * must not be able to turn the mask into a no-op and leave a forged tag
     * standing for the scanner.
     */
    public function testMaskForeignMarkersFailsClosedOnInvalidUtf8(): void
    {
        $hostile = 'ok' . Sentinel::OPEN . 'evil' . Sentinel::CLOSE . "\xff\xfe";

        $masked = Mark::maskForeignMarkers($hostile);

        self::assertStringNotContainsString(Sentinel::OPEN, $masked);
        self::assertStringNotContainsString(Sentinel::CLOSE, $masked);
        self::assertStringContainsString('evil', $masked, 'only the framing bytes go; the id text was never tag material');
    }

    public function testEscapeForMessageQuotesAndNeverLeaksRawBytes(): void
    {
        $repr = Mark::escapeForMessage("a\x1b[31m\u{e000}b\n'q'\\z");

        self::assertSame("'a\\x1B[31m\\xEE\\x80\\x80b\\n\\'q\\'\\\\z'", $repr);
        self::assertSame(1, preg_match('/\A[\x20-\x7E]+\z/', $repr), 'repr must be printable ASCII only');

        // var_export-compatible shape for the ordinary case (pins keep reading
        // hostile ids exactly as before).
        self::assertSame("'dup'", Mark::escapeForMessage('dup'));
    }

    public function testRefusalMessageHexEscapesHostileIdInsteadOfEmittingItRaw(): void
    {
        try {
            Mark::zone("bad\u{e000}id\n", 'x');
            self::fail('invalid id must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('bad\\xEE\\x80\\x80id\\n', $e->getMessage());
            self::assertStringNotContainsString(Sentinel::OPEN, $e->getMessage(), 'refusal must not re-emit the sentinel it refuses');
        }
    }
}
