<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\TextArea;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Forms\TextArea\TextArea;

/**
 * sugar-forms-003 / sugar-forms-064: the caret, the selection and every edit
 * are quantized to GRAPHEME CLUSTERS, so no ANSI run ever opens inside a
 * glyph. `e` + U+0301 is one cell and two codepoints; the ZWJ family below is
 * one glyph, five codepoints and two cells. The pins that matter here are the
 * ones the old codepoint math could not pass — an orphan combining mark
 * reaching the buffer head, a reverse-video bar wrapping half a family — and
 * they sit beside the ASCII byte-shape pins that prove the quantizer is the
 * identity where there is nothing to quantize.
 */
final class TextAreaClusterTest extends TestCase
{
    private const REV    = "\x1b[7m";
    private const OFF    = "\x1b[0m";
    private const MAN    = "\u{1F468}";
    private const WOMAN  = "\u{1F469}";
    private const GIRL   = "\u{1F467}";
    private const ZWJ    = "\u{200D}";
    private const FAM    = self::MAN . self::ZWJ . self::WOMAN . self::ZWJ . self::GIRL; // 5 cp, 1 cluster
    private const MARK   = "\u{0301}";                                                   // combining acute
    private const EACUTE = 'e' . self::MARK;                                             // 2 cp, 1 cluster

    private function focused(string $initial = ''): TextArea
    {
        $t = TextArea::new();
        if ($initial !== '') {
            $t = $t->setValue($initial);
        }
        [$t, ] = $t->focus();
        return $t;
    }

    private function press(TextArea $t, KeyType $type, string $rune = '', bool $ctrl = false): TextArea
    {
        [$t, ] = $t->update(new KeyMsg($type, $rune, ctrl: $ctrl));
        return $t;
    }

    private function home(TextArea $t): TextArea
    {
        return $this->press($t, KeyType::Char, 'a', ctrl: true);
    }

    // ---- (c) navigation stops on cluster edges only --------------------

    public function testMoveLeftNeverStopsInsideAGlyph(): void
    {
        $t = $this->focused(self::FAM);
        $this->assertSame(5, $t->column());

        $t = $this->press($t, KeyType::Left);
        $this->assertSame(0, $t->column(), 'one Left press crosses the whole 5-codepoint family');
        $this->assertSame(0, $this->press($t, KeyType::Left)->column(), 'parked at the start');
    }

    public function testMoveRightNeverStopsInsideAGlyph(): void
    {
        $t = $this->home($this->focused(self::FAM));
        $this->assertSame(0, $t->column());

        $t = $this->press($t, KeyType::Right);
        $this->assertSame(5, $t->column());
        $this->assertSame(5, $this->press($t, KeyType::Right)->column(), 'parked at the end');
    }

    public function testMixedLineTraversalVisitsEveryClusterEdgeExactlyOnce(): void
    {
        // 'a' + family + 'b' is 7 codepoints but the caret only ever stands
        // at 7, 6, 1, 0 — never at 5, 4, 3 or 2 inside the family.
        $t = $this->focused('a' . self::FAM . 'b');
        $cols = [];
        for ($i = 0; $i < 4; $i++) {
            $cols[] = $t->column();
            $t = $this->press($t, KeyType::Left);
        }
        $this->assertSame([7, 6, 1, 0], $cols);
    }

    public function testSetCursorSnapsAMidClusterColumnDownToTheClusterStart(): void
    {
        $this->assertSame(0, $this->focused(self::FAM)->setCursor(0, 3)->column());
        $this->assertSame(5, $this->focused(self::FAM)->setCursor(0, 5)->column());
        $this->assertSame(2, $this->focused('hello')->setCursor(0, 2)->column());
    }

    public function testAsciiNavigationIsTheOldCodepointStep(): void
    {
        $t = $this->focused('hello');
        $cols = [];
        for ($i = 0; $i < 5; $i++) {
            $t = $this->press($t, KeyType::Left);
            $cols[] = $t->column();
        }
        $this->assertSame([4, 3, 2, 1, 0], $cols);
    }

    // ---- (d) backspace / delete remove whole clusters ------------------

    public function testDeleteForwardNeverOrphansACombiningMark(): void
    {
        // The red→green pin: at column 0 the codepoint editor cut the base 'e'
        // out and left U+0301 at the head of the buffer, where it fused onto
        // whatever was typed next.
        $t = $this->press($this->home($this->focused(self::EACUTE . 'x')), KeyType::Delete);

        $this->assertSame('x', $t->value());
        $this->assertFalse(
            str_starts_with($t->value(), self::MARK),
            'a lone combining mark must never survive at the buffer head',
        );
    }

    public function testBackspaceNeverSplitsACombiningCluster(): void
    {
        // Column 2 sits INSIDE the é cluster; the caret door snaps it to the
        // cluster start (1), so the backspace dooms 'a'. The old math stayed at
        // 2 and cut the base 'e' out instead, producing "a" + U+0301.
        $t = $this->focused('a' . self::EACUTE . 'x')->setCursor(0, 2);
        $this->assertSame(1, $t->column());

        $t = $this->press($t, KeyType::Backspace);
        $this->assertSame(self::EACUTE . 'x', $t->value());
        $this->assertSame(0, $t->column());
    }

    public function testBackspaceRemovesTheWholeCombiningClusterFromItsEnd(): void
    {
        $t = $this->focused(self::EACUTE . 'x');
        $t = $this->press($t, KeyType::Left);       // 3 -> 2, the é/x cluster edge
        $t = $this->press($t, KeyType::Backspace);

        $this->assertSame('x', $t->value());
        $this->assertSame(0, $t->column());
    }

    public function testBackspaceRemovesTheWholeZwjFamily(): void
    {
        $t = $this->press($this->focused('a' . self::FAM), KeyType::Backspace);
        $this->assertSame('a', $t->value());
        $this->assertSame(1, $t->column());
    }

    public function testDeleteForwardRemovesTheWholeZwjFamily(): void
    {
        $t = $this->press($this->home($this->focused(self::FAM . 'b')), KeyType::Delete);
        $this->assertSame('b', $t->value());
    }

    public function testAsciiEditsKeepTheOldSingleCodepointShape(): void
    {
        $t = $this->focused('hello');
        $this->assertSame('hell', $this->press($t, KeyType::Backspace)->value());
        $this->assertSame(4, $this->press($t, KeyType::Backspace)->column());
        $this->assertSame('ello', $this->press($t->setCursor(0, 0), KeyType::Delete)->value());
    }

    // ---- (e) insert advances by visual clusters ------------------------

    public function testInsertOfAWholeFamilyAdvancesByItsCodepoints(): void
    {
        $t = $this->focused('')->insertRune(self::FAM);
        $this->assertSame(self::FAM, $t->value());
        $this->assertSame(5, $t->column());
    }

    public function testTypedBaseCharClearsTheClusterItFusesWith(): void
    {
        // A buffer that already carries an orphan mark — precisely what the old
        // editor produced. Typing 'e' in front of it composes é, and the caret
        // must land past BOTH codepoints rather than inside the new glyph.
        $t = $this->home($this->focused(self::MARK . 'b'))->insertRune('e');

        $this->assertSame(self::EACUTE . 'b', $t->value());
        $this->assertSame(2, $t->column());
    }

    /**
     * Removing what stood between a base and a mark fuses the two. The caret
     * clears the fused glyph, as it does when typing causes the fusion, so the
     * next typed character lands beside it and not inside it.
     */
    public function testARemovalThatFusesAGlyphLeavesTheCaretBehindIt(): void
    {
        $joinedByBackspace = $this->press($this->focused("e\n" . self::MARK . 'x')->setCursor(1, 0), KeyType::Backspace);
        $joinedByDelete    = $this->press($this->focused("e\n" . self::MARK . 'x')->setCursor(0, 1), KeyType::Delete);
        $cutByBackspace    = $this->press($this->focused("e\x07" . self::MARK . 'x')->setCursor(0, 2), KeyType::Backspace);
        $cutByDelete       = $this->press($this->focused("e\x07" . self::MARK . 'x')->setCursor(0, 1), KeyType::Delete);
        $cutBySelection    = $this->press(
            $this->focused("e\x07" . self::MARK . 'x')->withSelect(0, 1)->setCursor(0, 2),
            KeyType::Char,
            'x',
            ctrl: true,
        );

        foreach ([$joinedByBackspace, $joinedByDelete, $cutByBackspace, $cutByDelete, $cutBySelection] as $i => $t) {
            self::assertSame(self::EACUTE . 'x', $t->value(), "case {$i}: the text fused");
            self::assertSame(2, $t->column(), "case {$i}: the caret is behind the fused glyph");
            self::assertSame(self::EACUTE . 'zx', $this->press($t, KeyType::Char, 'z')->value(), "case {$i}: typing cannot split it");
        }
    }

    public function testVimDeleteRestsOnTheGlyphItFuses(): void
    {
        $t = $this->focused("e\x07" . self::MARK . 'x')->withVimMode()->setCursor(0, 1);
        $t = $this->press($t, KeyType::Char, 'x');

        self::assertSame(self::EACUTE . 'x', $t->value());
        self::assertSame(0, $t->column());
    }

    public function testAsciiInsertAdvancesByOne(): void
    {
        $t = $this->home($this->focused('bc'))->insertRune('a');
        $this->assertSame('abc', $t->value());
        $this->assertSame(1, $t->column());
    }

    // ---- (a) caret render paints WHOLE clusters ------------------------

    public function testCaretReverseVideoWrapsTheWholeZwjFamily(): void
    {
        $t = $this->focused('a' . self::FAM . 'b')->setCursor(0, 1);
        $this->assertSame('a' . self::REV . self::FAM . self::OFF . 'b', $t->view());
    }

    public function testCaretReverseVideoWrapsTheWholeCombiningCluster(): void
    {
        $t = $this->home($this->focused(self::EACUTE . 'x'));
        $this->assertSame(self::REV . self::EACUTE . self::OFF . 'x', $t->view());
    }

    public function testCaretAtEveryReachableColumnLeavesTheFamilyWhole(): void
    {
        // The family is 5 codepoints; the caret can only stand at 0, 5 or 6,
        // and each render keeps all five bytes contiguous inside ONE reverse
        // run (or outside any run) — never bisected.
        $t = $this->focused(self::FAM . 'b');
        $this->assertSame(self::REV . self::FAM . self::OFF . 'b', $t->setCursor(0, 0)->view());
        $this->assertSame(self::FAM . self::REV . 'b' . self::OFF, $t->setCursor(0, 5)->view());
        $this->assertSame(self::FAM . 'b' . self::REV . ' ' . self::OFF, $t->setCursor(0, 6)->view());
    }

    public function testCaretRenderIsByteIdenticalForAscii(): void
    {
        // The refactor must not disturb the shape every existing snapshot pin
        // already relies on: text, one reverse cell, tail.
        $two = $this->focused('hello')->setCursor(0, 2);
        $this->assertSame('he' . self::REV . 'l' . self::OFF . 'lo', $two->view());
        $this->assertSame('hello' . self::REV . ' ' . self::OFF, $this->focused('hello')->view());
    }

    // ---- (b) selection endpoints quantize to cluster boundaries --------

    public function testSelectionEndSnapsUpToCoverTheWholeCluster(): void
    {
        // The caret always stands on an edge, so the END that needs snapping
        // is a host-anchored one: an anchor parked at cp 3 (inside the family)
        // with the caret behind it at cp 1 quantizes UP to 6, and the reverse
        // bar still wraps the whole glyph.
        $t = $this->focused('a' . self::FAM . 'b')->withSelect(0, 3)->setCursor(0, 1);

        $this->assertTrue($t->hasSelection());
        $this->assertSame(self::FAM, $t->selectedText());
        $this->assertSame('a' . self::REV . self::FAM . self::OFF . 'b', $t->view());
    }

    public function testSelectionStartSnapsDownToCoverTheWholeCluster(): void
    {
        $t = $this->focused('a' . self::FAM . 'b')->withSelect(0, 3)->setCursor(0, 6);

        $this->assertSame(self::FAM, $t->selectedText());
        $this->assertSame(
            'a' . self::REV . self::FAM . self::OFF . self::REV . 'b' . self::OFF,
            $t->view(),
        );
    }

    public function testBackwardsSelectionQuantizesToWholeClustersToo(): void
    {
        // Anchor and caret both land mid-cluster; the ordered pair still
        // covers the family exactly.
        $t = $this->focused('a' . self::FAM . 'b')->withSelect(0, 2)->setCursor(0, 4);

        $this->assertSame(self::FAM, $t->selectedText());
    }

    public function testQuantizationNeverManufacturesASelection(): void
    {
        // Anchor and caret on the SAME edge is an empty span, and snapping the
        // pair out to the enclosing glyph must not grow it: the emptiness test
        // reads the raw pair before either end moves.
        $t = $this->focused('a' . self::FAM . 'b')->withSelect(0, 1)->setCursor(0, 1);
        $this->assertFalse($t->hasSelection());
        $this->assertSame('', $t->selectedText());

        // Re-anchoring at the caret collapses an existing span the same way.
        $spanned = $this->focused('a' . self::FAM . 'b')->withSelect(0, 3)->setCursor(0, 1);
        $this->assertTrue($spanned->hasSelection());
        $this->assertFalse($spanned->withSelect($spanned->line(), $spanned->column())->hasSelection());
    }

    public function testDeletingASelectionRemovesWholeClustersOnly(): void
    {
        // Both raw endpoints (2 and 4) are mid-cluster; the span they delimit
        // after quantizing is the family and nothing else.
        $t = $this->focused('a' . self::FAM . 'b')->withSelect(0, 2)->setCursor(0, 4);
        $this->assertSame(self::FAM, $t->selectedText());

        [$t, ] = $t->update(new KeyMsg(KeyType::Char, 'x', ctrl: true));

        $this->assertSame('ab', $t->value());
        $this->assertSame(1, $t->column());
        $this->assertFalse($t->hasSelection());
    }

    public function testAsciiSelectionPaintIsUnchanged(): void
    {
        $t = $this->focused('hello')->withSelect(0, 1)->setCursor(0, 3);
        $this->assertSame('el', $t->selectedText());
        $this->assertSame(
            'h' . self::REV . 'el' . self::OFF . self::REV . 'l' . self::OFF . 'o',
            $t->view(),
        );
    }

    // ---- wrapped pieces never cut a cluster ----------------------------

    public function testAnOverWideClusterGetsItsOwnPieceInsteadOfBeingSplit(): void
    {
        $t = TextArea::new()->setValue(self::FAM)->withWidth(1);
        $this->assertSame([self::FAM], explode("\n", $t->view()));
    }

    // ---- (f) the "renders exactly ONE cell" claim is retired -----------

    public function testRenderCursorLineDocblockStatesTheClusterContract(): void
    {
        $doc = (string) (new ReflectionMethod(TextArea::class, 'renderCursorLine'))->getDocComment();

        $this->assertNotSame('', $doc, 'renderCursorLine() must stay documented');
        $this->assertStringNotContainsString(
            'exactly ONE cell',
            $doc,
            'the one-cell claim was false for wide and multi-codepoint glyphs (sugar-forms-064)',
        );
        $this->assertMatchesRegularExpression('/cluster/i', $doc);
    }
}
