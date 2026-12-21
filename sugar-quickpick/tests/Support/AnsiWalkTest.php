<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\QuickPick\Support\AnsiWalk;

/**
 * Pins for the escape-aware walker that backs the highlighters.
 *
 * The defects these guard: (M1) rebuilding a row from escape-stripped runes
 * clobbered consumer SGR; (C1-adjacent) a truncated string sequence must
 * swallow its payload, not leak it as display text; stray bytes of invalid
 * UTF-8 must be one-piece units so a match index can never address half a
 * codepoint.
 */
final class AnsiWalkTest extends TestCase
{
    public function testPiecesSeparatesEscapesFromCodepoints(): void
    {
        $pieces = AnsiWalk::pieces("\x1b[1mab\x1b[0m");

        self::assertSame([
            ['escape' => true, 'text' => "\x1b[1m"],
            ['escape' => false, 'text' => 'a'],
            ['escape' => false, 'text' => 'b'],
            ['escape' => true, 'text' => "\x1b[0m"],
        ], $pieces);
    }

    public function testPlainStripsSgrOscAndCursorSequences(): void
    {
        self::assertSame('hello world', AnsiWalk::plain('hello world'));
        self::assertSame('Warning', AnsiWalk::plain("\x1b[33mWarning\x1b[0m"));
        self::assertSame('Alert', AnsiWalk::plain("\x1b[1;3;31;4mAlert\x1b[0m"));
        self::assertSame('text', AnsiWalk::plain("\x1b[10C\x1b[5Dtext\x1b[0m"));
        self::assertSame(
            'label',
            AnsiWalk::plain("\x1b]8;;https://example.invalid\x07label\x1b]8;;\x07"),
            'OSC-8 hyperlink URI must not become display text',
        );
    }

    public function testWideAndMultibyteCodepointsAreSinglePieces(): void
    {
        $chars = AnsiWalk::chars("aé日🎉b");
        self::assertSame(['a', 'é', '日', '🎉', 'b'], $chars);
    }

    public function testStrayContinuationBytesAreOneBytePieces(): void
    {
        // 0xA9 is a UTF-8 continuation byte with no lead — it can only ever be
        // a stray (render ingress repairs valid-UTF-8 damage beforehand).
        $chars = AnsiWalk::chars("a\xA9b");
        self::assertSame(['a', "\xA9", 'b'], $chars);
    }

    public function testInvalidContinuationDoesNotSwallowFollowingAscii(): void
    {
        // -042: the lead 0xC3 promises one continuation byte; when the next
        // byte is not 0x80..0xBF the lead stands alone and 'g' survives as
        // its own display piece (the old size-from-lead-only scan folded
        // "\xc3g" into one piece and silently ate the character).
        self::assertSame(['a', "\xC3", 'g'], AnsiWalk::chars("a\xC3g"));
        // With the bad lead folded into one piece, 'g' would not be its own
        // addressable cell — the display index of 'g' shifts by one and a
        // highlight at index 2 paints the wrong rune. Pin the addressing:
        $cells = AnsiWalk::chars("a\xC3<g>");
        self::assertSame(['a', "\xC3", '<', 'g', '>'], $cells);
        self::assertSame("\xC3", $cells[1]);
        self::assertSame('g', $cells[3]);
        // A 3-byte lead truncated after one valid continuation stops there —
        // the ASCII behind the bad byte is not collateral.
        self::assertSame(['x', "\xE4\xB8", 'y'], AnsiWalk::chars("x\xE4\xB8y"));
        // Truncation at end of input keeps the valid prefix as one piece.
        self::assertSame(['a', "\xE4\xB8"], AnsiWalk::chars("a\xE4\xB8"));
        // A genuinely valid 3-byte codepoint still walks as one piece.
        self::assertSame(['a', '中', 'b'], AnsiWalk::chars("a\xe4\xb8\xadb"));
    }

    public function testOscClosedByStringTerminatorMidString(): void
    {
        // -081: `sequenceEnd()` claims ESC-ST ("\x1b\\") closure but nothing
        // pinned it. An OSC/DCS/SOS/PM/APC sequence closed by ST mid-string
        // must consume the introducer, the payload, AND the terminator.
        self::assertSame('ab', AnsiWalk::plain("a\x1b]0;t\x1b\\b"));
        $pieces = AnsiWalk::pieces("\x1b_x\x1b\\y");
        self::assertSame(
            [
                ['escape' => true, 'text' => "\x1b_x\x1b\\"],
                ['escape' => false, 'text' => 'y'],
            ],
            $pieces,
        );
    }

    public function testApcAndPmIntroducersConsumePayload(): void
    {
        // -081 dataset rows: APC (0x5F) and PM (0x5E) — each closed by BEL
        // and by ST — plus DCS/SOS for the same claim in the docblock.
        self::assertSame('ok', AnsiWalk::plain("\x1b_gencat\x07ok"));
        self::assertSame('ok', AnsiWalk::plain("\x1b_gencat\x1b\\ok"));
        self::assertSame('ok', AnsiWalk::plain("\x1b^priv\x07ok"));
        self::assertSame('ok', AnsiWalk::plain("\x1b^priv\x1b\\ok"));
        self::assertSame('ok', AnsiWalk::plain("\x1bPq#0payload\x07ok"));
        self::assertSame('ok', AnsiWalk::plain("\x1bXsos-payload\x07ok"));
    }

    public function testPiecesMemoizationAnswersByteIdentically(): void
    {
        // -070: the split is cached per string; a cache hit must answer with
        // exactly the same bytes (arrays are value types, so callers cannot
        // alias or corrupt the stored list).
        $text = "\x1b[1mbanana\x1b[0m";
        self::assertSame(AnsiWalk::pieces($text), AnsiWalk::pieces($text));
        // Different strings never share a slot.
        self::assertNotSame(
            \count(AnsiWalk::pieces($text)),
            \count(AnsiWalk::pieces($text . 'x')),
        );
    }

    /** @return array<string, list<array{escape: bool, text: string}>> the live memo table */
    private static function pieceCache(): array
    {
        $property = new \ReflectionProperty(AnsiWalk::class, 'pieceCache');
        $property->setAccessible(true);
        /** @var array<string, list<array{escape: bool, text: string}>> $value */
        $value = $property->getValue();
        return $value;
    }

    public function testOversizedInputIsNeverWrittenToThePieceMemo(): void
    {
        // -021: PIECE_CACHE_LIMIT bounds ENTRIES, not bytes, and a piece list
        // grows with its key — one megabyte item value caches ~10^6 arrays — so
        // the write-through itself must be refused past the byte gate. A styled
        // row (the shape the memo exists for) still lands in it.
        $row = "\x1b[1m" . \str_repeat('a', 400) . "\x1b[0m";
        AnsiWalk::pieces($row);
        self::assertArrayHasKey($row, self::pieceCache(), 'an ordinary row is written through');

        // Past the gate at 8 KiB: the megabyte-scale hostile shape first (an
        // OSC payload the walker must swallow whole), then a long plain run,
        // whose value would be one piece per byte.
        $before = \count(self::pieceCache());
        foreach ([16 * 1024, 1024 * 1024] as $bytes) {
            $huge = "\x1b]0;" . \str_repeat('x', $bytes) . "\x07";
            $first = AnsiWalk::pieces($huge);
            self::assertSame($before, \count(self::pieceCache()), "{$bytes}-byte input does not grow the memo");
            self::assertArrayNotHasKey($huge, self::pieceCache(), 'the oversized key is refused, not evicted later');
            self::assertSame($first, AnsiWalk::pieces($huge), 'the answer is byte-identical without a hit');
        }

        $plain = \str_repeat('a', 16 * 1024);
        AnsiWalk::pieces($plain);
        self::assertArrayNotHasKey($plain, self::pieceCache(), 'a long plain run is refused too');
    }

    public function testTruncatedStringSequenceSwallowsPayload(): void
    {
        // Unterminated OSC at end of input: everything after the introducer is
        // still sequence bytes — leaking it would print the URI as text.
        self::assertSame('x', AnsiWalk::plain("x\x1b]8;;https://leak.example.invalid"));
        // Same for DCS.
        self::assertSame('y', AnsiWalk::plain("y\x1bPq#0leak"));
    }

    public function testLoneEscapeAtEndIsASequencePiece(): void
    {
        self::assertSame('ab', AnsiWalk::plain("ab\x1b"));
        self::assertSame("\x1b", AnsiWalk::pieces("ab\x1b")[2]['text']);
    }

    public function testPaintWrapsMatchedRunsAndKeepsHostSgr(): void
    {
        // Match 'an' at codepoints 1-2 of 'banana' inside a bold row.
        $painted = AnsiWalk::paint("\x1b[1mbanana\x1b[0m", [1 => true, 2 => true], "\x1b[33m");

        self::assertSame("\x1b[1mb\x1b[33man\x1b[0mana\x1b[0m", $painted);
    }

    public function testPaintClosesStyleAcrossEmbeddedEscape(): void
    {
        // A run broken by a mid-word escape must close before and re-open
        // after it — otherwise the highlight's reset would cancel the
        // consumer sequence that follows.
        $painted = AnsiWalk::paint("ab\x1b[7mcd", [1 => true, 2 => true], "\x1b[33m");

        self::assertSame("a\x1b[33mb\x1b[0m\x1b[7m\x1b[33mc\x1b[0md", $painted);
    }

    public function testPaintMergesAdjacentMatchesIntoOneRun(): void
    {
        $painted = AnsiWalk::paint('banana', [1 => true, 2 => true, 3 => true, 4 => true], "\x1b[33m");
        self::assertSame("b\x1b[33manan\x1b[0ma", $painted);
    }

    public function testPaintWithEmptySetIsIdentity(): void
    {
        $text = "\x1b[1mbold\x1b[0m plain";
        self::assertSame($text, AnsiWalk::paint($text, [], "\x1b[33m"));
    }

    public function testPaintNeverLeavesStyleOpen(): void
    {
        $painted = AnsiWalk::paint('tail', [2 => true, 3 => true], "\x1b[33m");
        self::assertSame("ta\x1b[33mil\x1b[0m", $painted);
        self::assertStringEndsWith("\x1b[0m", $painted);
        self::assertSame('tail', AnsiWalk::plain($painted));
    }

    public function testPiecesGroupGraphemeClustersIntoSinglePieces(): void
    {
        // 006: the text walk is cluster-atomic — a ZWJ family, a regional-
        // indicator flag pair and a base+combining-mark sequence each emit
        // as ONE piece, so a painter never sees a boundary inside them.
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
        self::assertSame(
            [['escape' => false, 'text' => $family]],
            AnsiWalk::pieces($family),
        );
        self::assertSame(
            [['escape' => false, 'text' => "\u{1F1FA}\u{1F1F8}"]],
            AnsiWalk::pieces("\u{1F1FA}\u{1F1F8}"),
        );
        self::assertSame(
            [['escape' => false, 'text' => "e\u{0301}"], ['escape' => false, 'text' => 'x']],
            AnsiWalk::pieces("e\u{0301}x"),
        );
    }

    public function testPaintSnapsPartialClusterMatchesToTheWholeCluster(): void
    {
        // 006: the matched set stays codepoint-keyed, but a cluster styles
        // as one unit — a hit on the SECOND codepoint (the combining mark,
        // the trailing regional indicator) opens the style before the base
        // and resets after the last member, so no escape byte lands inside.
        $comb = "e\u{0301}";
        self::assertSame("\x1b[33m" . $comb . "\x1b[0m", AnsiWalk::paint($comb, [1 => true], "\x1b[33m"));
        $flag = "\u{1F1FA}\u{1F1F8}";
        self::assertSame("\x1b[33m" . $flag . "\x1b[0m", AnsiWalk::paint($flag, [1 => true], "\x1b[33m"));
    }

    public function testPaintZwjFamilyIsOneUniformRun(): void
    {
        // 006 mutation pin: neuter the cluster snap (style exactly the
        // matched codepoint) and this reddens — the family must carry one
        // open/reset pair around all five of its codepoints.
        $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";
        $painted = AnsiWalk::paint($family, [2 => true], "\x1b[33m");

        self::assertSame("\x1b[33m" . $family . "\x1b[0m", $painted);
        $body = \substr($painted, 5, -4);
        self::assertSame($family, $body, 'the cluster body must be untouched bytes');
        self::assertStringNotContainsString("\x1b", $body, 'no escape byte may sit inside a cluster');
    }
}
