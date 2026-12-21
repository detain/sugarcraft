<?php

declare(strict_types=1);

namespace SugarCraft\Panels\Tests;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Panels\{Node, SugarPanels};
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\{Align, Border, Style, VAlign};
use SugarCraft\Core\Util\Color;
use PHPUnit\Framework\TestCase;
use SugarCraft\Panels\Tests\Support\ReadsFrames;

/**
 * Edge-case and boundary-coverage tests targeting the specific lines that
 * the existing suite does not exercise.
 */
final class EdgeCaseTest extends TestCase
{
    use ReadsFrames;
    private SugarPanels $panels;

    protected function setUp(): void
    {
        $this->panels = SugarPanels::new();
    }

    // -------------------------------------------------------------------------
    // Node edge cases
    // -------------------------------------------------------------------------

    public function testHorizontalNodeWithNoChildren(): void
    {
        // An empty horizontal node should render without error.
        $n = Node::horizontal();
        $result = self::body($this->panels->render($n, 10, 3));
        $this->assertIsString($result);
        $this->assertSame(3, \count(\explode("\n", $result)));
    }

    public function testVerticalNodeWithNoChildren(): void
    {
        $n = Node::vertical();
        $result = self::body($this->panels->render($n, 10, 3));
        $this->assertIsString($result);
        $this->assertSame(3, \count(\explode("\n", $result)));
    }

    public function testLeafNodeWithEmptyString(): void
    {
        $n = Node::leaf('');
        $this->assertSame('', $n->content);
        $result = self::body($this->panels->render($n, 10, 3));
        $this->assertIsString($result);
    }

    public function testNoBorderNodeWithEmptyChildren(): void
    {
        // renderNoBorder checks children === [] and returns early.
        // A noBorder with no children (created via private constructor) is not
        // directly creatable, but the noBorder() factory wraps one child.
        $n = Node::noBorder(Node::leaf('x'));
        $result = self::body($this->panels->render($n, 10, 3));
        $this->assertStringContainsString('x', $result);
    }

    public function testTotalWidthLeafNoBorderNoPadding(): void
    {
        // A leaf with no border/padding and no margin: width = minWidth only.
        $n = Node::leaf('x')->withBorder(false)->withMinWidth(7);
        $this->assertSame(7, $n->totalWidth());
    }

    public function testTotalHeightLeafNoBorderNoPadding(): void
    {
        $n = Node::leaf('x')->withBorder(false)->withMinHeight(5);
        $this->assertSame(5, $n->totalHeight());
    }

    public function testTotalWidthHorizontalNoBorderNoSpacingNoPadding(): void
    {
        // Two leaves side-by-side, no borders/spacing/padding: sum of minWidths.
        $h = Node::horizontal(
            Node::leaf('a')->withBorder(false)->withMinWidth(3),
            Node::leaf('b')->withBorder(false)->withMinWidth(4),
        )->withBorder(false);
        $this->assertSame(7, $h->totalWidth());
    }

    public function testTotalWidthHorizontalWithBorder(): void
    {
        // Border adds 2 cells (left+right) to the sum of child widths.
        $h = Node::horizontal(
            Node::leaf('a')->withBorder(false)->withMinWidth(3),
            Node::leaf('b')->withBorder(false)->withMinWidth(4),
        )->withBorder(true);
        $this->assertSame(9, $h->totalWidth()); // 3+4 + 2 border
    }

    public function testTotalWidthVerticalNoBorder(): void
    {
        // VERTICAL node: width = max child width (stacked layout).
        $v = Node::vertical(
            Node::leaf('a')->withBorder(false)->withMinWidth(3),
            Node::leaf('bb')->withBorder(false)->withMinWidth(5),
        )->withBorder(false);
        $this->assertSame(5, $v->totalWidth()); // max of 3 and 5
    }

    public function testTotalHeightVerticalWithSpacing(): void
    {
        // VERTICAL with spacing: sum of child heights + (n-1)*spacing.
        $v = Node::vertical(
            Node::leaf('a')->withBorder(false)->withMinHeight(2),
            Node::leaf('b')->withBorder(false)->withMinHeight(3),
        )->withBorder(false)->withSpacing(1);
        $this->assertSame(6, $v->totalHeight()); // 2+3 + 1 gap
    }

    public function testTotalHeightHorizontalNoBorder(): void
    {
        // HORIZONTAL node: height = max child height.
        $h = Node::horizontal(
            Node::leaf('a')->withBorder(false)->withMinHeight(2),
            Node::leaf('b')->withBorder(false)->withMinHeight(5),
        )->withBorder(false);
        $this->assertSame(5, $h->totalHeight());
    }

    // -------------------------------------------------------------------------
    // Node with() XSet-sentinel clears (audit #4) — explicit null/''/zeros
    // clear; omitted arguments keep.
    // -------------------------------------------------------------------------

    public function testWithBorderStylePreservesOtherProperties(): void
    {
        // withBorderStyle passes preserve() sentinel for style/alignH/alignV.
        $node = Node::leaf('x')
            ->withBorder(true)
            ->withPadding(2)
            ->withMinWidth(5)
            ->withStyle(Style::new()->fg(Color::ansi(1)))
            ->withBorderStyle(Border::rounded());

        $this->assertSame(2, $node->padding);
        $this->assertSame(5, $node->minWidth);
        $this->assertInstanceOf(Style::class, $node->style);
    }

    public function testWithStylePreservesOtherProperties(): void
    {
        $node = Node::leaf('x')
            ->withBorder(true)
            ->withPadding(3)
            ->withMargin(1, 2, 3, 4)
            ->withStyle(Style::new()->fg(Color::ansi(2)));

        $this->assertSame(3, $node->padding);
        $this->assertSame([1, 2, 3, 4], $node->margin);
    }

    public function testWithTitlePreservesOtherProperties(): void
    {
        $node = Node::leaf('x')
            ->withBorder(true)
            ->withPadding(4)
            ->withMargin(1, 1, 1, 1)
            ->withTitle('My Title');

        $this->assertSame('My Title', $node->title);
        $this->assertSame(4, $node->padding);
    }

    public function testWithMarginPreservesOtherProperties(): void
    {
        $node = Node::leaf('x')
            ->withBorder(true)
            ->withPadding(2)
            ->withTitle('T')
            ->withMargin(1, 2, 3, 4);

        $this->assertSame([1, 2, 3, 4], $node->margin);
        $this->assertSame('T', $node->title);
        $this->assertSame(2, $node->padding);
    }

    public function testWithAlignHPreservesOtherProperties(): void
    {
        $node = Node::leaf('x')
            ->withBorder(true)
            ->withPadding(1)
            ->withAlignH(Align::Center);

        $this->assertSame(Align::Center, $node->alignH);
        $this->assertSame(1, $node->padding);
    }

    public function testWithAlignVPreservesOtherProperties(): void
    {
        $node = Node::leaf('x')
            ->withBorder(true)
            ->withAlignV(VAlign::Bottom);

        $this->assertSame(VAlign::Bottom, $node->alignV);
    }

    // -------------------------------------------------------------------------
    // Explicit clears are observable (state + rendered)
    // -------------------------------------------------------------------------

    public function testBorderStyleNullClearsTheStyle(): void
    {
        $double = Border::double();
        $node = Node::leaf('hi')->withBorder(true)->withBorderStyle($double);
        $this->assertSame($double, $node->borderStyle);

        $cleared = $node->withBorderStyle(null);
        $this->assertNull($cleared->borderStyle);
        // Border stays visible; the frame falls back to rounded at draw time.
        $this->assertTrue($cleared->border);
        $framed = self::body(SugarPanels::new()->render($node, 10, 3));
        $plain  = self::body(SugarPanels::new()->render($cleared, 10, 3));
        $this->assertStringContainsString('╔', $framed);
        $this->assertStringContainsString('╭', $plain);
        $this->assertStringNotContainsString('╔', $plain);
    }

    public function testStyleNullClearsTheStyle(): void
    {
        $node = Node::leaf('hi')->withBorder(false)
            ->withStyle(Style::new()->fg(Color::ansi(4)));
        $this->assertNotNull($node->style);

        $cleared = $node->withStyle(null);
        $this->assertNull($cleared->style);
        $this->assertStringContainsString("\x1b[", self::body(SugarPanels::new()->render($node, 6, 1)));
        $this->assertStringNotContainsString("\x1b[", self::body(SugarPanels::new()->render($cleared, 6, 1)));
    }

    public function testTitleEmptyStringClearsTheTitle(): void
    {
        $node = Node::leaf('hi')->withBorder(true)->withTitle('T');
        $this->assertSame('T', $node->title);

        $cleared = $node->withTitle('');
        $this->assertSame('', $cleared->title);
        $titled = self::body(SugarPanels::new()->render($node, 10, 3));
        $plain  = self::body(SugarPanels::new()->render($cleared, 10, 3));
        $this->assertStringContainsString('T', $titled);
        // Unbroken top edge: 8 ─ between the corners.
        $this->assertStringStartsWith("╭────────╮", $plain);
    }

    public function testMarginZerosClearTheMargin(): void
    {
        $node = Node::leaf('hi')->withBorder(true)->withMargin(3);
        $this->assertSame([3, 3, 3, 3], $node->margin);

        $cleared = $node->withMargin(0, 0, 0, 0);
        $this->assertSame([0, 0, 0, 0], $cleared->margin);
        // Margined frame is inset (3 blank rows, then 3-space left pad);
        // cleared frame hugs the viewport corner.
        $rows = \explode("\n", self::body(SugarPanels::new()->render($node, 12, 8)));
        $this->assertStringStartsWith('   ╭', $rows[3]);
        $this->assertStringStartsWith('╭', self::body(SugarPanels::new()->render($cleared, 12, 8)));
    }

    public function testAlignNullClearsTheAlignments(): void
    {
        $node = Node::leaf('hi')->withAlignH(Align::Right)->withAlignV(VAlign::Bottom);
        $this->assertSame(Align::Right, $node->alignH);
        $this->assertSame(VAlign::Bottom, $node->alignV);

        $cleared = $node->withAlignH(null)->withAlignV(null);
        $this->assertNull($cleared->alignH);
        $this->assertNull($cleared->alignV);
    }

    // -------------------------------------------------------------------------
    // Negative / zero clamping on with* builders
    // -------------------------------------------------------------------------

    public function testWithFlexNegativeClampsToZero(): void
    {
        $n = Node::leaf('x')->withFlex(-10);
        $this->assertSame(0, $n->flex);
    }

    public function testWithGrowThenResetToZero(): void
    {
        $n = Node::leaf('x')->withGrow()->withFlex(0);
        $this->assertSame(0, $n->flex);
    }

    // -------------------------------------------------------------------------
    // SugarPanels: render edge cases
    // -------------------------------------------------------------------------

    public function testRenderZeroWidthViewport(): void
    {
        $layout = Node::leaf('content')->withBorder(false);
        // width=0 → array_fill(0, 0, ...) creates empty arrays → result is 5 empty rows.
        $result = self::body($this->panels->render($layout, 0, 5));
        $this->assertIsString($result);
        $lines = \explode("\n", $result);
        $this->assertCount(5, $lines);
    }

    public function testRenderZeroHeightViewport(): void
    {
        $layout = Node::leaf('content')->withBorder(false);
        // height=0 → array_fill(0, 0, ...) creates empty outer array → result is empty.
        $result = self::body($this->panels->render($layout, 10, 0));
        $this->assertIsString($result);
        // With height 0, there are no rows to fill.
        $this->assertSame('', $result);
    }

    public function testRepeatedZeroWidthFramesDoNotThrow(): void
    {
        // A zero-area frame cannot be represented as a diff buffer, so it must
        // never be retained as diff state: the second frame used to crash with
        // "Buffer dimensions must be positive" from inside sugar-cellbuffer.
        $layout = Node::leaf('content')->withBorder(false);

        $this->assertSame(self::body($this->panels->render($layout, 0, 5)), self::body($this->panels->render($layout, 0, 5)));
    }

    public function testRepeatedZeroHeightFramesDoNotThrow(): void
    {
        $layout = Node::leaf('content')->withBorder(false);

        $this->assertSame('', self::body($this->panels->render($layout, 10, 0)));
        $this->assertSame('', self::body($this->panels->render($layout, 10, 0)));
    }

    public function testAZeroAreaFrameLeavesNoDiffStateBehind(): void
    {
        // Same-size renders normally take the diff path (a byte-small delta).
        // Sandwiching a zero-area frame between two same-size frames must drop
        // the state, so the third frame repaints in full rather than diffing
        // against a grid the zero frame could not record.
        $layout = Node::leaf('content')->withBorder(false);
        $full = self::body($this->panels->render($layout, 10, 1));
        self::body($this->panels->render($layout, 0, 1));

        $this->assertSame($full, self::body($this->panels->render($layout, 10, 1)), 'the frame after a zero-area render is a full frame');
    }

    /** A childless group with spacing must not claim negative space. */
    public function testAnEmptyGroupNeverClaimsANegativeFootprint(): void
    {
        self::assertSame(0, Node::horizontal()->withBorder(false)->withSpacing(3)->totalWidth());
        self::assertSame(0, Node::vertical()->withBorder(false)->withSpacing(3)->totalHeight());
        self::assertGreaterThanOrEqual(0, Node::horizontal()->withSpacing(3)->totalWidth());
        self::assertGreaterThanOrEqual(0, Node::vertical()->withSpacing(3)->totalHeight());
    }

    public function testAViewportBeyondTheCellBudgetIsRefused(): void
    {
        // 4096 per side is legal, but 4000x3000 is 12 million cells: the grid
        // alone was ~225 MiB before a glyph was painted. Refused, and refused
        // before the allocation.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds the supported maximum');

        $this->panels->render(Node::leaf('x')->withBorder(false), 4000, 3000);
    }

    public function testAViewportBeyondOneSideIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->panels->render(Node::leaf('x')->withBorder(false), SugarPanels::MAX_VIEWPORT_DIMENSION + 1, 1);
    }

    public function testOneCellOverTheAreaBudgetIsRefusedEvenWithinEachSide(): void
    {
        // The per-side ceiling is generous enough that no real terminal hits
        // it, so the area budget is the load-bearing leg: 1001x1001 is two
        // perfectly legal sides and an illegal frame.
        $legal = $this->panels->render(Node::leaf('x')->withBorder(false), 1, SugarPanels::MAX_VIEWPORT_DIMENSION);
        $this->assertStringContainsString('x', self::body($legal));

        $this->expectException(\InvalidArgumentException::class);
        $this->panels->render(Node::leaf('x')->withBorder(false), 1001, 1001);
    }

    public function testPhpIntMaxDimensionsFailLoudNotLeaky(): void
    {
        // PHP_INT_MAX used to sail past the negative guard and leak
        // array_fill()'s ValueError out of library internals.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds the supported maximum');

        $this->panels->render(Node::leaf('x')->withBorder(false), \PHP_INT_MAX, \PHP_INT_MAX);
    }

    public function testTheCeilingsArePublicSoTheDocsCanPinThem(): void
    {
        $this->assertSame(4096, SugarPanels::MAX_VIEWPORT_DIMENSION);
        $this->assertSame(1_000_000, SugarPanels::MAX_VIEWPORT_CELLS);
    }

    public function testRenderNegativeWidthViewport(): void
    {
        $layout = Node::leaf('content')->withBorder(false);
        // The named-domain guard replaces array_fill()'s raw ValueError.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Viewport dimensions must not be negative, got -5x5');
        self::body($this->panels->render($layout, -5, 5));
    }

    public function testRenderNegativeHeightViewport(): void
    {
        $layout = Node::leaf('content')->withBorder(false);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Viewport dimensions must not be negative, got 10x-5');
        self::body($this->panels->render($layout, 10, -5));
    }

    public function testRenderLeafWidthExceedsViewportWithBorder(): void
    {
        // Border + content wider than viewport.
        $layout = Node::leaf('TOOLONGWORD')->withBorder(true)->withMinWidth(20);
        $result = self::body($this->panels->render($layout, 8, 5));
        $rows = \explode("\n", $result);
        $this->assertCount(5, $rows);
        // Frame survives the overflow and every row is exactly viewport width.
        $this->assertStringStartsWith('╭', $rows[0]);
        $this->assertStringEndsWith('╮', $rows[0]);
        $this->assertStringEndsWith('╯', $rows[4]);
        foreach ($rows as $r) {
            $this->assertSame(8, Width::of($r));
        }
    }

    public function testRenderLeafHeightExceedsViewportWithBorder(): void
    {
        $multiline = "L1\nL2\nL3\nL4\nL5\nL6\nL7";
        $layout = Node::leaf($multiline)->withBorder(true)->withMinHeight(10);
        $result = self::body($this->panels->render($layout, 20, 3));
        $rows = \explode("\n", $result);
        $this->assertCount(3, $rows);
        $this->assertStringStartsWith('╭', $rows[0]);
        $this->assertStringStartsWith('╰', $rows[2]);
        // Only the lines that fit inside the 1-row content area survive.
        $this->assertStringContainsString('L1', $rows[1]);
        $this->assertStringNotContainsString('L7', $result);
    }

    public function testBorderedLeafOneCellWideMeasuresButPaintsNothing(): void
    {
        // A bordered box needs two frame lines on each axis. A leaf capped to one
        // column still MEASURES that one column (so its parent reserves the slot),
        // but drawBorder declines to draw when the region is < 2 wide, and the
        // content interior (width - 2) is negative — so the box paints nothing at
        // all. The layout spends a column on an invisible box; nothing warns. This
        // pins both halves of that asymmetry (README *Small viewports*).
        $n = Node::leaf('x')->withBorder(true)->withMaxWidth(1);

        // (1) The reserved footprint the parent lays out against.
        $this->assertSame(1, $n->totalWidth());

        // (2) The painted field is one column of blanks — no frame, no content.
        $body = self::body($this->panels->render($n, 1, 3));
        $rows = \explode("\n", $body);
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertSame(' ', $row);
        }
        $this->assertStringNotContainsString('x', $body);
        $this->assertStringNotContainsString('╭', $body);
    }

    public function testRenderHorizontalWithZeroSpacingAndNoFlex(): void
    {
        // Verifies the no-flex path in renderHorizontal: spacing=0 with no flex
        // children should not draw vertical separators.
        $layout = Node::horizontal(
            Node::leaf('A')->withBorder(false)->withMinWidth(5),
            Node::leaf('B')->withBorder(false)->withMinWidth(5),
        )->withBorder(true)->withSpacing(0);

        $result = self::body($this->panels->render($layout, 15, 3));
        $this->assertStringContainsString('A', $result);
        $this->assertStringContainsString('B', $result);
    }

    public function testRenderVerticalWithZeroSpacingAndNoFlex(): void
    {
        $layout = Node::vertical(
            Node::leaf('TOP')->withBorder(false)->withMinHeight(2),
            Node::leaf('BOT')->withBorder(false)->withMinHeight(2),
        )->withBorder(true)->withSpacing(0);

        $result = self::body($this->panels->render($layout, 15, 8));
        $this->assertStringContainsString('TOP', $result);
        $this->assertStringContainsString('BOT', $result);
    }

    // -------------------------------------------------------------------------
    // wordWrap edge cases
    // -------------------------------------------------------------------------

    public function testWordWrapZeroWidthReturnsEmptyString(): void
    {
        // width <= 0 returns [''] immediately.
        $layout = Node::leaf('hello')->withBorder(false);
        $result = self::body($this->panels->render($layout, 0, 3));
        // [''] wrapping at width 0 => three empty rows.
        $this->assertSame("\n\n", $result);
    }

    public function testWordWrapNegativeWidthThrows(): void
    {
        // Reached via render()'s boundary guard (audit #11) before any wrapping.
        $layout = Node::leaf('hello')->withBorder(false);
        $this->expectException(\InvalidArgumentException::class);
        self::body($this->panels->render($layout, -1, 3));
    }

    public function testWordWrapSingleOversizedWordSplits(): void
    {
        // A single word wider than the region must split.
        $layout = Node::leaf('ABCDEFGHIJ')->withBorder(false);
        $result = self::body($this->panels->render($layout, 4, 4));
        $this->assertStringContainsString('ABCD', $result);
        $this->assertStringContainsString('EFGH', $result);
        $this->assertStringContainsString('IJ', $result);
    }

    public function testWordWrapPreservesLeadingWhitespace(): void
    {
        // Leading spaces on a fitting line should not be stripped.
        $layout = Node::leaf('  hello')->withBorder(false);
        $result = self::body($this->panels->render($layout, 10, 2));
        $this->assertStringContainsString('  hello', $result);
    }

    public function testWordWrapPreservesMultipleSpacesBetweenWords(): void
    {
        // Multiple spaces between words (not just single spaces) should be
        // preserved when lines fit.
        $layout = Node::leaf('a    b')->withBorder(false);
        $result = self::body($this->panels->render($layout, 10, 2));
        $this->assertStringContainsString('a    b', $result);
    }

    public function testWordWrapSpacingAgreesAcrossFitBoundary(): void
    {
        // Pair pin (sugar-panels-051): 'foo  bar baz' is 12 columns wide, so
        // width 11 re-wraps it and width 12 preserves it verbatim. The wrap
        // path re-joins on the whitespace runs PREG_SPLIT_DELIM_CAPTURE
        // re-emits, so the interior double space survives at BOTH widths —
        // a line that fits and a line re-joined keep the same spacing,
        // none collapsed. Dropping the re-emission reddens this pin.
        $layout = Node::leaf('foo  bar baz')->withBorder(false);

        $wrapped = self::rowsOf($this->panels->render($layout, 11, 2), rtrim: true);
        $this->assertSame(['foo  bar', 'baz'], $wrapped);

        $fitted = self::rowsOf($this->panels->render($layout, 12, 2), rtrim: true);
        $this->assertSame(['foo  bar baz', ''], $fitted);
    }

    public function testWordWrapMultipleParagraphs(): void
    {
        $text = "para1 line\n\npara2 line";
        $layout = Node::leaf($text)->withBorder(false);
        $result = self::body($this->panels->render($layout, 20, 5));
        $this->assertStringContainsString('para1', $result);
        $this->assertStringContainsString('para2', $result);
    }

    // -------------------------------------------------------------------------
    // visualCells edge cases
    // -------------------------------------------------------------------------

    public function testVisualCellsHandlesPureEscapeSequence(): void
    {
        // A string that is ONLY an escape sequence (no grapheme).
        $layout = Node::leaf("\x1b[0m")->withBorder(false);
        $result = self::body($this->panels->render($layout, 5, 1));
        // Pure escape (zero visible cells) renders as five blanks.
        $this->assertSame('     ', $result);
    }

    // -------------------------------------------------------------------------
    // placeLine carry/max-carry edge cases
    // -------------------------------------------------------------------------

    public function testPlaceLineManyZeroWidthGraphemesAccumulatesCarry(): void
    {
        // The carry budgets are observable at their exact values, not just at
        // "something bounded":
        //  - base-cell payload cap = MAX_CARRY + 64 = 164 bytes → an A + n marks
        //    cluster keeps floor((164 - 1) / 2) = 81 of the 2-byte marks;
        //  - pre-base carry cap = MAX_CARRY = 100 bytes → 50 marks ride onto the
        //    following base.
        // A fresh renderer per leg: one instance diffing two near-identical
        // frames would emit an empty delta and mask the assertions below.
        $mark     = "\u{0300}"; // combining grave accent (zero width)
        $trailing = static fn (int $n): string => Ansi::strip(
            self::body(SugarPanels::new()->render(Node::leaf('A' . \str_repeat($mark, $n) . 'B')->withBorder(false), 10, 1)),
        );
        $leading = static fn (int $n): string => Ansi::strip(
            self::body(SugarPanels::new()->render(Node::leaf(\str_repeat($mark, $n) . 'y')->withBorder(false), 10, 1)),
        );

        foreach ([99, 100, 101] as $n) {
            $this->assertSame(
                'A' . \str_repeat($mark, 81) . 'B' . \str_repeat(' ', 8),
                $trailing($n),
                "trailing-mark run of {$n} must clip at the 164-byte cell budget (81 marks)",
            );
        }

        $this->assertSame(\str_repeat($mark, 49) . 'y' . \str_repeat(' ', 9), $leading(49));
        foreach ([50, 51] as $n) {
            $this->assertSame(
                \str_repeat($mark, 50) . 'y' . \str_repeat(' ', 9),
                $leading($n),
                "leading-mark run of {$n} must clip at the MAX_CARRY budget (50 marks)",
            );
        }
    }

    public function testPlaceLineTrailingStyleResetIsApplied(): void
    {
        // When line fits and has trailing SGR, it should be attached to last cell.
        $layout = Node::leaf("\x1b[1mbold\x1b[0m")->withBorder(false);
        $result = self::body($this->panels->render($layout, 10, 1));
        // Should contain the reset somewhere.
        $this->assertStringContainsString("\x1b[0m", $result);
    }

    public function testPlaceLineTruncatedLineDropsTrailingStyle(): void
    {
        // When a line is truncated mid-way, trailing escapes are dropped
        // (they belonged to the clipped cells), but the safety reset still
        // gets appended to the last real cell.
        $layout = Node::leaf("\x1b[1mVERYLONGTEXT\x1b[0m")->withBorder(false);
        $result = self::body($this->panels->render($layout, 4, 1));
        // The truncation safety reset must be present.
        $this->assertNoDanglingStyle($result);
    }

    private function assertNoDanglingStyle(string $out): void
    {
        if (\preg_match_all('/\e\[[0-9;]*m/', $out, $m) > 0) {
            $last = end($m[0]);
            $this->assertTrue(
                $last === "\e[0m" || $last === "\e[m",
                'expected the final SGR to be a reset, got: ' . \bin2hex($last),
            );
        }
    }

    // -------------------------------------------------------------------------
    // sgrLeavesStyleOpen edge cases
    // -------------------------------------------------------------------------

    public function testSgrLeavesStyleOpenWithEmptyParamsResets(): void
    {
        // ESC[m (empty params) is a reset.
        $layout = Node::leaf("\x1b[1m\x1b[mTEXT")->withBorder(false);
        $result = self::body($this->panels->render($layout, 10, 1));
        $this->assertStringContainsString('TEXT', $result);
    }

    public function testSgrLeavesStyleOpen256ColorStaysOpen(): void
    {
        // 38;5;N sets a color, stays open.
        $layout = Node::leaf("\x1b[38;5;196mRED")->withBorder(false);
        $result = self::body($this->panels->render($layout, 10, 1));
        // Reset must be appended by safety.
        $this->assertStringContainsString("\x1b[0m", $result);
    }

    public function testSgrLeavesStyleOpenTruecolorStaysOpen(): void
    {
        // 38;2;R;G;B sets a color, stays open.
        $layout = Node::leaf("\x1b[38;2;255;0;0mRGB")->withBorder(false);
        $result = self::body($this->panels->render($layout, 10, 1));
        $this->assertStringContainsString("\x1b[0m", $result);
    }

    public function testSgrLeavesStyleOpenMultipleAttributes(): void
    {
        // Multiple non-zero codes (1, 4, 94) all open style.
        $layout = Node::leaf("\x1b[1;4;94mSTRIKE")->withBorder(false);
        $result = self::body($this->panels->render($layout, 10, 1));
        $this->assertStringContainsString("\x1b[0m", $result);
    }

    public function testSgrLeavesStyleOpenBgColorStaysOpen(): void
    {
        // 48;5;N (background) also stays open.
        $layout = Node::leaf("\x1b[48;5;21mBG")->withBorder(false);
        $result = self::body($this->panels->render($layout, 10, 1));
        $this->assertStringContainsString("\x1b[0m", $result);
    }

    // -------------------------------------------------------------------------
    // drawBorder edge cases
    // -------------------------------------------------------------------------

    public function testDrawBorderTooNarrowSkips(): void
    {
        // drawBorder returns early when w < 2 or h < 2.
        $layout = Node::leaf('x')->withBorder(true)->withMinWidth(1)->withMinHeight(1);
        $result = self::body($this->panels->render($layout, 1, 1));
        // No border drawn (w<2), content clipped: a single blank cell.
        $this->assertSame(' ', $result);
    }

    public function testDrawBorderTooThinForTitle(): void
    {
        // Title only renders when w >= 4 (needs corners + 1 title cell).
        $layout = Node::leaf('content')->withBorder(true)->withTitle('X')->withMinWidth(2);
        $result = self::body($this->panels->render($layout, 3, 5));
        // Title should not appear (w < 4 means no space for title).
        $this->assertStringNotContainsString('X', $result);
    }

    public function testDrawBorderTitleWideGlyphIsClipped(): void
    {
        // Title with wide glyphs clips at interior width.
        $layout = Node::leaf('content')->withBorder(true)->withTitle('世World')->withMinWidth(12);
        $result = self::body($this->panels->render($layout, 12, 5));
        $this->assertStringContainsString('World', $result);
        // '世' is 2 columns; in a 10-wide interior, '世World' (7 cols) should fit.
    }

    public function testDrawVLineWithNullBorderFallsBackToRounded(): void
    {
        // drawVLine uses Border::rounded() when border is null.
        $layout = Node::horizontal(
            Node::leaf('A')->withBorder(false)->withMinWidth(5),
            Node::leaf('B')->withBorder(false)->withMinWidth(5),
        )->withBorder(false)->withSpacing(0);
        $result = self::body($this->panels->render($layout, 12, 3));
        // Vertical separator (rounded fallback) runs the full height at col 5.
        // The cell is read with the styling runs stripped: a separator now opens
        // with ESC [ 0 m so it cannot inherit the neighbor's span (M9).
        $rows = \explode("\n", Ansi::strip($result));
        $this->assertCount(3, $rows);
        foreach ($rows as $r) {
            $this->assertSame('│', \mb_substr($r, 5, 1));
        }
        $this->assertStringStartsWith('A', $rows[0]);
        $this->assertStringContainsString('B', $rows[0]);
    }

    public function testDrawHLineWithNullBorderFallsBackToRounded(): void
    {
        $layout = Node::vertical(
            Node::leaf('TOP')->withBorder(false)->withMinHeight(2),
            Node::leaf('BOT')->withBorder(false)->withMinHeight(2),
        )->withBorder(false)->withSpacing(0);
        $result = self::body($this->panels->render($layout, 12, 8));
        $rows = \explode("\n", $result);
        $this->assertCount(8, $rows);
        // Horizontal separator (rounded fallback) after TOP's 2+2 block. Read
        // through the stripper: each divider cell carries a leading reset (M9).
        $stripped = \explode("\n", Ansi::strip($result));
        $this->assertSame('────────────', $stripped[3]);
        $this->assertStringStartsWith('TOP', $rows[0]);
        $this->assertStringStartsWith('BOT', $rows[4]);
    }

    // -------------------------------------------------------------------------
    // setChar boundary checks
    // -------------------------------------------------------------------------

    public function testSetCharIgnoresOutOfBoundsCoordinates(): void
    {
        // setChar returns early when y < 0, y >= count(cells), x < 0, x >= width.
        // This is indirectly tested by zero/negative viewport renders above.
        // Explicit test: a leaf with margin that pushes content out of bounds.
        $leaf = Node::leaf('x')->withBorder(false)->withMargin(100, 0, 0, 100);
        $result = self::body($this->panels->render($leaf, 10, 5));
        // Offset lands past the grid; nothing leaks in.
        $this->assertSame(\str_repeat("          \n", 4) . '          ', $result);
    }

    // -------------------------------------------------------------------------
    // renderContent alignment edge cases
    // -------------------------------------------------------------------------

    public function testAlignCenterWithOddWidthDropsNoCell(): void
    {
        // (w - lw) / 2 with w=5, lw=2 → intdiv(3,2) = 1 (not 1.5).
        // leftPad=1, rightPad=5-2-1=2 → " AB  ".
        $layout = Node::leaf('AB')->withBorder(false)->withAlignH(Align::Center);
        $result = self::body($this->panels->render($layout, 5, 1));
        $stripped = \preg_replace('/\x1b\[[0-9;]*m/', '', $result);
        $this->assertSame(' AB  ', $stripped);
    }

    public function testAlignRightExactWidthFits(): void
    {
        // When text width == region width, leftPad = 0.
        $layout = Node::leaf('ABC')->withBorder(false)->withAlignH(Align::Right);
        $result = self::body($this->panels->render($layout, 3, 1));
        $stripped = \preg_replace('/\x1b\[[0-9;]*m/', '', $result);
        $this->assertStringContainsString('ABC', $stripped);
    }

    public function testAlignBottomExactlyFits(): void
    {
        $layout = Node::leaf("L1\nL2\nL3")->withBorder(false)->withAlignV(VAlign::Bottom);
        $result = self::body($this->panels->render($layout, 10, 3));
        $lines = \explode("\n", $result);
        // VAlign::Bottom: topPad = h - numLines = 3 - 3 = 0.
        // So L1 at row 0, L2 at row 1, L3 at row 2.
        $this->assertSame('L3', \trim($lines[2] ?? ''));
    }

    public function testAlignMiddleExactlyFits(): void
    {
        $layout = Node::leaf("L1\nL2\nL3")->withBorder(false)->withAlignV(VAlign::Middle);
        $result = self::body($this->panels->render($layout, 10, 3));
        $lines = \explode("\n", $result);
        // In height=3 with 3 lines, topPad = (3-3)/2 = 0.
        $this->assertSame('L1', \trim($lines[0] ?? ''));
    }

    public function testAlignVMiddleWithMoreSpaceThanNeeded(): void
    {
        // More vertical space than content: topPad centers the content.
        $layout = Node::leaf("L1\nL2")->withBorder(false)->withAlignV(VAlign::Middle);
        $result = self::body($this->panels->render($layout, 10, 6));
        $lines = \explode("\n", $result);
        // topPad = (6-2)/2 = 2. L1 should be at row 2.
        $this->assertSame('L1', \trim($lines[2] ?? ''));
        $this->assertSame('', \trim($lines[0] ?? ''));
    }

    // -------------------------------------------------------------------------
    // renderLeaf clamping edge cases
    // -------------------------------------------------------------------------

    public function testRenderLeafMaxWidthLessThanPadding(): void
    {
        // When 2*padding >= cw, padH is recalculated to max(0, intdiv(cw-1, 2)).
        $layout = Node::leaf('content')->withBorder(false)->withPadding(100)->withMinWidth(3);
        $result = self::body($this->panels->render($layout, 5, 5));
        // padH collapses to intdiv(cw-1,2): the word hard-splits, 'c' centers.
        $this->assertSame("     \n     \n  c  \n     \n     ", $result);
    }

    public function testRenderLeafMaxHeightLessThanPadding(): void
    {
        $layout = Node::leaf("L1\nL2\nL3")->withBorder(false)->withPadding(100)->withMinHeight(3);
        $result = self::body($this->panels->render($layout, 10, 5));
        // padV collapses to one surviving row.
        $this->assertSame("          \n          \n    L1    \n          \n          ", $result);
    }

    public function testRenderLeafMaxWidthExceedsContentWidth(): void
    {
        // When maxWidth > pcw, no clamping happens.
        $layout = Node::leaf('AB')->withBorder(false)->withMaxWidth(100);
        $result = self::body($this->panels->render($layout, 10, 3));
        $this->assertStringContainsString('AB', $result);
    }

    public function testRenderLeafMaxHeightExceedsContentHeight(): void
    {
        $layout = Node::leaf("L1\nL2")->withBorder(false)->withMaxHeight(100);
        $result = self::body($this->panels->render($layout, 10, 5));
        $this->assertStringContainsString('L1', $result);
        $this->assertStringContainsString('L2', $result);
    }

    // -------------------------------------------------------------------------
    // distribute() all-zero weights
    // -------------------------------------------------------------------------

    public function testDistributeAllZeroWeightsGivesEqualSplit(): void
    {
        // When all minWidths are 0 (or unset), distribute() falls back to
        // array_fill(0, n, 1) for equal split.
        $layout = Node::horizontal(
            Node::leaf('A')->withBorder(false),
            Node::leaf('B')->withBorder(false),
            Node::leaf('C')->withBorder(false),
        )->withBorder(false)->withSpacing(0);

        $result = self::body($this->panels->render($layout, 12, 1));
        // All three should appear.
        $this->assertStringContainsString('A', $result);
        $this->assertStringContainsString('B', $result);
        $this->assertStringContainsString('C', $result);
    }

    // -------------------------------------------------------------------------
    // hasFlex edge case: empty children
    // -------------------------------------------------------------------------

    public function testHasFlexEmptyChildrenReturnsFalse(): void
    {
        // hasFlex() iterates over an empty array and returns false. A childless
        // container is NOT blank when it is framed: it owns a frame, and the
        // empty case used to bail out before the border was drawn — the 'still
        // shows its frame' promise only held for children that collapse, never
        // for an empty list. Since the sp-S02 default flip the frame is asked
        // for, not inherited from the factory.
        $framed = self::body($this->panels->render(Node::horizontal()->withBorder(true), 10, 3));
        $rows = \explode("\n", $framed);
        $this->assertCount(3, $rows);
        $this->assertSame('╭────────╮', Ansi::strip($rows[0]));
        $this->assertSame('│        │', Ansi::strip($rows[1]));
        $this->assertSame('╰────────╯', Ansi::strip($rows[2]));

        // The factory default ships the same container frameless: no frame and
        // no rule anywhere (the sp-S02 polarity). Fresh renderer on purpose —
        // on the $this->panels instance above this render would be a delta
        // against the framed frame, and the removal paints blanks that pass
        // the scan even when the default carries a frame.
        $flat = self::body(SugarPanels::new()->render(Node::horizontal(), 10, 3));
        $this->assertStringNotContainsString('╭', Ansi::strip($flat));
        $this->assertStringNotContainsString('│', Ansi::strip($flat));
    }

    // -------------------------------------------------------------------------
    // Horizontal flex with maxWidth constraint
    // -------------------------------------------------------------------------

    public function testRenderHorizontalChildMaxWidthClampsWidth(): void
    {
        // SHORT gets minWidth=5 so it gets allocated space; maxWidth=3 then
        // clamps what actually renders inside that space to 3 columns ("SHO").
        $layout = Node::horizontal(
            Node::leaf('SHORT')->withBorder(false)->withMinWidth(5)->withMaxWidth(3),
            Node::leaf('LONGER')->withBorder(false)->withMinWidth(10)->withGrow(),
        )->withBorder(false)->withSpacing(1);

        $result = self::body($this->panels->render($layout, 25, 1));
        // SHORT's content is clamped to "SHO" (3 cols) by maxWidth.
        $this->assertStringContainsString('SHO', $result);
        $this->assertStringContainsString('LONGER', $result);
    }

    // -------------------------------------------------------------------------
    // Vertical flex with maxHeight constraint
    // -------------------------------------------------------------------------

    public function testRenderVerticalChildMaxHeightClampsHeight(): void
    {
        // TOP gets minHeight=3 so it gets allocated space; maxHeight=2 then
        // clamps content to 2 lines. Content is T1/T2/T3 → only T1 and T2 show.
        $layout = Node::vertical(
            Node::leaf("T1\nT2\nT3")->withBorder(false)->withMinHeight(3)->withMaxHeight(2),
            Node::leaf("B1\nB2\nB3\nB4\nB5")->withBorder(false)->withMinHeight(5)->withGrow(),
        )->withBorder(false)->withSpacing(1);

        $result = self::body($this->panels->render($layout, 20, 12));
        // T1 and T2 should appear (clamped by maxHeight=2), T3 is cut off.
        $this->assertStringContainsString('T1', $result);
        $this->assertStringContainsString('T2', $result);
        $this->assertStringNotContainsString('T3', $result);
        $this->assertStringContainsString('B1', $result);
    }

    // -------------------------------------------------------------------------
    // ASCII baseline placement through the render path
    // -------------------------------------------------------------------------

    public function testAsciiBaselinePlacementRenders(): void
    {
        // A plain-ASCII leaf lands on the grid byte-honest — the baseline the
        // combining-mark and wide-char cases below measure themselves against.
        $layout = Node::leaf('HELLO')->withBorder(false);
        $result = self::body($this->panels->render($layout, 10, 1));
        $this->assertStringContainsString('HELLO', $result);
    }

    public function testStrWidthWithCombiningMarks(): void
    {
        // A base char + combining mark should still measure as width 1.
        $layout = Node::leaf("A\u{0300}")->withBorder(false);
        $w = Width::string("A\u{0300}");
        $this->assertSame(1, $w);
    }

    // -------------------------------------------------------------------------
    // renderLeaf when cw/ch becomes <= 0 after border padding
    // -------------------------------------------------------------------------

    public function testRenderLeafContentAreaZeroAfterPadding(): void
    {
        // Content area collapses to 0 after border + padding.
        // The early return at line 228 (pcw <= 0 || pch <= 0) must fire.
        $layout = Node::leaf('x')->withBorder(true)->withPadding(100)->withMinWidth(1)->withMinHeight(1);
        $result = self::body($this->panels->render($layout, 10, 10));
        $rows = \explode("\n", $result);
        // Frame survives; only the recollapsed pad area centers the glyph.
        $this->assertSame('╭────────╮', $rows[0]);
        $this->assertSame('│   x    │', $rows[4]);
        $this->assertSame('╰────────╯', $rows[9]);
    }

    // -------------------------------------------------------------------------
    // splitWord edge cases
    // -------------------------------------------------------------------------

    public function testSplitWordWithAnsiStyledGraphemes(): void
    {
        // A styled word wider than the region splits with escapes attached.
        $layout = Node::leaf("\x1b[31mREDWOR D\x1b[0m")->withBorder(false);
        $result = self::body($this->panels->render($layout, 5, 3));
        $this->assertStringContainsString('RED', $result);
    }

    public function testSplitWordPlain(): void
    {
        $layout = Node::leaf('VERYLONGTEXT')->withBorder(false);
        $result = self::body($this->panels->render($layout, 4, 3));
        // Hard-split at exactly 4 columns.
        $this->assertSame("VERY\nLONG\nTEXT", $result);
    }

    // -------------------------------------------------------------------------
    // bufferFromGrid edge cases (cells asserted, not just dimensions — audit #17)
    // -------------------------------------------------------------------------

    public function testBufferFromGridFewerRowsThanHeight(): void
    {
        // When the grid has fewer rows than height, missing rows fall back to ' '.
        $panels = SugarPanels::new();
        $ref = new \ReflectionMethod($panels, 'bufferFromGrid');
        $ref->setAccessible(true);
        $buf = $ref->invoke($panels, [['a', 'b']], 3, 2);
        $this->assertSame(3, $buf->width());
        $this->assertSame(2, $buf->height());
        $this->assertSame('a', $buf->cellAt(0, 0)->rune());
        $this->assertSame('b', $buf->cellAt(1, 0)->rune());
        $this->assertSame(' ', $buf->cellAt(2, 0)->rune());
        $this->assertSame(' ', $buf->cellAt(0, 1)->rune());
    }

    public function testBufferFromGridWideAndContinuationCells(): void
    {
        // A wide glyph carries its real display width; the empty continuation
        // slot next to it maps to a zero-width cell (the pairing Buffer::diff
        // relies on). Flattened-string re-splitting used to give every cell
        // width 1 and shift wide content left (audit #5).
        $panels = SugarPanels::new();
        $ref = new \ReflectionMethod($panels, 'bufferFromGrid');
        $ref->setAccessible(true);
        $buf = $ref->invoke($panels, [['日', '', '本', '', 'x']], 5, 1);
        $this->assertSame('日', $buf->cellAt(0, 0)->rune());
        $this->assertSame(2, $buf->cellAt(0, 0)->width());
        $this->assertSame('', $buf->cellAt(1, 0)->rune());
        $this->assertSame(0, $buf->cellAt(1, 0)->width());
        $this->assertSame(2, $buf->cellAt(2, 0)->width());
        $this->assertSame('x', $buf->cellAt(4, 0)->rune());
        $this->assertSame(1, $buf->cellAt(4, 0)->width());
    }

    public function testBufferFromGridEscapePrefixedCellKeepsOneColumn(): void
    {
        // placeLine writes "\x1b[31ma" into a single cell; the buffer must read
        // its VISIBLE width (1), never one column per escape byte.
        $panels = SugarPanels::new();
        $ref = new \ReflectionMethod($panels, 'bufferFromGrid');
        $ref->setAccessible(true);
        $buf = $ref->invoke($panels, [["\x1b[31ma", "b\x1b[0m", ' ']], 3, 1);
        $this->assertSame(1, $buf->cellAt(0, 0)->width());
        $this->assertSame(1, $buf->cellAt(1, 0)->width());
        $this->assertSame(1, $buf->cellAt(2, 0)->width());
    }

    // -------------------------------------------------------------------------
    // renderNode margin inset edge cases
    // -------------------------------------------------------------------------

    public function testRenderNodeMarginInsetMakesWOrHZero(): void
    {
        // When margin consumes the entire region, renderNode returns early.
        // margin [10,10,10,10] on a 10x10 viewport → w=10-20=-10 → early return.
        $leaf = Node::leaf('x')->withBorder(false)->withMargin(10, 10, 10, 10);
        $result = self::body($this->panels->render($leaf, 10, 10));
        $this->assertSame(10, \count(\explode("\n", $result)));
        $this->assertSame('', \trim($result, " x\n"));
    }

    public function testRenderNodeMarginOnlyRightConsumesWidth(): void
    {
        $leaf = Node::leaf('x')->withBorder(false)->withMinWidth(10)->withMargin(0, 15, 0, 0);
        $result = self::body($this->panels->render($leaf, 10, 10));
        $this->assertIsString($result);
    }

    // -------------------------------------------------------------------------
    // renderHorizontal/Vertical empty available space
    // -------------------------------------------------------------------------

    public function testRenderHorizontalAvailableWidthZero(): void
    {
        $layout = Node::horizontal(
            Node::leaf('A')->withBorder(true)->withMinWidth(5),
            Node::leaf('B')->withBorder(true)->withMinWidth(5),
        );
        // Border=true adds 2 to each child's minWidth; 5+2 + 5+2 = 14 > viewport 10.
        $result = self::body($this->panels->render($layout, 1, 10));
        // Parent border self-skips at w<2; every row is the single blank column.
        $rows = \explode("\n", $result);
        $this->assertCount(10, $rows);
        foreach ($rows as $r) {
            $this->assertSame(' ', $r);
        }
    }

    public function testRenderVerticalAvailableHeightZero(): void
    {
        $layout = Node::vertical(
            Node::leaf('A')->withBorder(true)->withMinHeight(5),
            Node::leaf('B')->withBorder(true)->withMinHeight(5),
        );
        $result = self::body($this->panels->render($layout, 10, 1));
        // Parent border self-skips at h<2; children collapse. Single blank row.
        $this->assertSame('          ', $result);
    }

    // -------------------------------------------------------------------------
    // Footprint math: inter-child spacing belongs to the STACKING axis only
    // -------------------------------------------------------------------------

    public function testTotalWidthVerticalExcludesChildSpacing(): void
    {
        // VERTICAL gaps consume ROWS, never columns. Counting them in
        // totalWidth() reserved phantom columns for a stacked layout and let
        // an inflated flex basis starve horizontal siblings.
        $v = Node::vertical(
            Node::leaf('a')->withBorder(false)->withMinWidth(4)->withMinHeight(2),
            Node::leaf('b')->withBorder(false)->withMinWidth(4)->withMinHeight(2),
        )->withBorder(false)->withSpacing(3);
        $this->assertSame(4, $v->totalWidth(), 'vertical width = widest child, spacing excluded');
        $this->assertSame(7, $v->totalHeight(), 'vertical height = 2+2 plus one 3-cell gap');
    }

    public function testTotalHeightHorizontalExcludesChildSpacing(): void
    {
        // The mirror half of the law: side-by-side children take their widths
        // from the sum+gaps branch, so height must NOT count the gaps either.
        $h = Node::horizontal(
            Node::leaf('a')->withBorder(false)->withMinWidth(4)->withMinHeight(2),
            Node::leaf('b')->withBorder(false)->withMinWidth(4)->withMinHeight(2),
        )->withBorder(false)->withSpacing(3);
        $this->assertSame(11, $h->totalWidth(), 'horizontal width = 4+4 plus one 3-cell gap');
        $this->assertSame(2, $h->totalHeight(), 'horizontal height = tallest child, spacing excluded');
    }

    // -------------------------------------------------------------------------
    // Hostile-input caps (fail-soft: styling may drop, size never runs away)
    // -------------------------------------------------------------------------

    public function testTenThousandMarksOnOneCellStayBounded(): void
    {
        // UAX#29 fuses a mark run into its base's cluster, so the payload
        // arrives as ONE oversized segment — the per-cell clip is load-bearing.
        $content = 'x' . \str_repeat("\u{0301}", 10_000);
        $out = $this->panels->render(
            Node::leaf($content)->withBorder(false),
            10,
            1,
        );
        $this->assertStringContainsString('x', $out);
        $this->assertLessThanOrEqual(1024, \strlen($out), 'fused mark flood must stay bounded');
    }

    public function testTenThousandLeadingMarksStayBounded(): void
    {
        // Marks before any base grapheme ride the pre-base carry buffer.
        $content = \str_repeat("\u{0301}", 10_000) . 'y';
        $out = $this->panels->render(
            Node::leaf($content)->withBorder(false),
            10,
            1,
        );
        $this->assertStringContainsString('y', $out);
        $this->assertLessThanOrEqual(1024, \strlen($out));
    }

    public function testEscapeFloodStaysBounded(): void
    {
        // Pending escapes have their own budget (sized for legitimate OSC-8
        // links); a 300 KB escape flood must not reach the frame verbatim.
        $content = 'a' . \str_repeat("\x1b[0m", 100_000);
        $out = $this->panels->render(
            Node::leaf($content)->withBorder(false),
            10,
            1,
        );
        $this->assertStringContainsString('a', $out);
        $this->assertLessThan(20_000, \strlen($out), 'escape flood must be capped');
    }

    // -------------------------------------------------------------------------
    // SGR open/closed tracking: colon sub-parameter form (n13)
    // -------------------------------------------------------------------------

    public function testSgrTrackingHandlesColonForm(): void
    {
        $m = new \ReflectionMethod($this->panels, 'sgrLeavesStyleOpen');

        // Colon truecolor opener: old [0-9;]* regex never even matched it.
        $this->assertTrue($m->invoke($this->panels, "\x1b[38:2:1:255:0:0m", false));
        // Colon opener followed by reset closes again.
        $this->assertFalse($m->invoke($this->panels, "\x1b[38:2:1:255:0:0m\x1b[0m", false));
        // Colon extended color with index 0 must NOT read as a reset.
        $this->assertTrue($m->invoke($this->panels, "\x1b[38:5:0m", false));
        // Semicolon canonical form keeps working (skip lands past the params).
        $this->assertTrue($m->invoke($this->panels, "\x1b[38;2;255;0;0m", false));
        $this->assertFalse($m->invoke($this->panels, "\x1b[0m", true));
        // Documented pre-existing quirk (unchanged by the colon fix): the
        // non-canonical 6-part semicolon form 38;2;cs;r;g;b reads its CS slot
        // as color-type and lands one short, so a 0 component scores reset.
        // No terminal emits it; the colon form above is the one that matters.
        $this->assertFalse($m->invoke($this->panels, "\x1b[38;2;1;255;0;0m", false));
    }

    public function testAOneChildStackHasAWidth(): void
    {
        // A single-child container is what noBorder() builds, and the stacking
        // basis used to spread the child measures into max(): with one child that
        // passes a bare int, which PHP rejects ('max(): Argument #1 ($value) must
        // be of type array'). The basis therefore crashed for exactly the wrappers
        // the docs show, while every multi-child case passed.
        $stack = $this->panels->vertical($this->panels->leaf('solo-content'));
        $row = $this->panels->horizontal($this->panels->leaf('only'));

        // sp-S02: containers ship frameless, so a wrapper contributes no frame
        // of its own — the footprint is exactly the bordered child's.
        $this->assertSame(14, $stack->totalWidth());
        $this->assertSame(3, $stack->totalHeight());
        $this->assertSame(6, $row->totalWidth());
        $this->assertSame(3, $row->totalHeight());

        $this->assertStringContainsString('solo-content', self::body($this->panels->render($stack, 20, 5)));
    }
}
