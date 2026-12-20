<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Modal;

use SugarCraft\Dashboard\Components\Modal\Popover;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;

final class PopoverTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testPopoverImplementsSizer(): void
    {
        $popover = Popover::new('Title', 'Content');
        $this->assertInstanceOf(Sizer::class, $popover);
    }

    public function testPopoverImplementsItem(): void
    {
        $popover = Popover::new('Title', 'Content');
        $this->assertInstanceOf(Item::class, $popover);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $popover = Popover::new('Title', 'Content');
        $rendered = $popover->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsTitle(): void
    {
        $popover = Popover::new('My Title', 'Some content');
        $rendered = $popover->render();

        $this->assertStringContainsString('My Title', $rendered);
    }

    public function testRenderContainsContent(): void
    {
        $popover = Popover::new('Title', 'My Content');
        $rendered = $popover->render();

        $this->assertStringContainsString('My Content', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Box-drawing characters
    // ═══════════════════════════════════════════════════════════════

    public function testRenderContainsBoxCharacters(): void
    {
        $popover = Popover::new('Test', 'Content');
        $rendered = $popover->render();

        $this->assertStringContainsString('┌', $rendered);
        $this->assertStringContainsString('┐', $rendered);
        $this->assertStringContainsString('│', $rendered);
        $this->assertStringContainsString('└', $rendered);
        $this->assertStringContainsString('─', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Arrow
    // ═══════════════════════════════════════════════════════════════

    public function testArrowVisibleByDefault(): void
    {
        $popover = Popover::new('Title', 'Content');
        $rendered = $popover->render();

        // Finding sugar-dashboard-255: the default placement is "bottom"
        // (popover below its anchor), so the arrow points UP at the anchor
        // from the box's top edge — never the old fixed '▼' aimed into the box.
        $this->assertStringContainsString('▲', $rendered);
        $this->assertStringNotContainsString('▼', $rendered);
    }

    public function testArrowCanBeHidden(): void
    {
        $popover = Popover::new('Title', 'Content')->withShowArrow(false);
        $rendered = $popover->render();

        $this->assertStringNotContainsString('▼', $rendered);
        $this->assertStringNotContainsString('▲', $rendered);
    }

    public function testArrowGlyphPerPlacement(): void
    {
        // Acceptance pin (sugar-dashboard-255): exactly one arrow glyph per
        // placement — the arrow points AWAY from its box, at the anchor.
        $below = Popover::new('T', 'C')->withPlacement('bottom')->render();
        $above = Popover::new('T', 'C')->withPlacement('top')->render();

        $this->assertStringContainsString('▲', $below);
        $this->assertStringNotContainsString('▼', $below);
        $this->assertStringContainsString('▼', $above);
        $this->assertStringNotContainsString('▲', $above);
    }

    public function testArrowSitsOnTheAnchorFacingEdge(): void
    {
        $below = explode("\n", Popover::new('T', 'C')->setSize(24, 6)->withPlacement('bottom')->render());
        $this->assertStringContainsString('▲', $below[0]);
        $this->assertStringContainsString('┌', $below[1]);

        $above = explode("\n", Popover::new('T', 'C')->setSize(24, 6)->withPlacement('top')->render());
        $last = end($above);
        $this->assertStringContainsString('▼', $last);
        $this->assertStringContainsString('└', $above[count($above) - 2]);
    }

    public function testInvalidPlacementThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Popover::new('T', 'C')->withPlacement('left');
    }

    // ═══════════════════════════════════════════════════════════════
    // Preset styles
    // ═══════════════════════════════════════════════════════════════

    public function testInfoFactory(): void
    {
        $popover = Popover::info('Info Title', 'Info content');
        $rendered = $popover->render();

        $this->assertStringContainsString('Info Title', $rendered);
        $this->assertStringContainsString('Info content', $rendered);
    }

    public function testWarningFactory(): void
    {
        $popover = Popover::warning('Warning Title', 'Warning content');
        $rendered = $popover->render();

        $this->assertStringContainsString('Warning Title', $rendered);
        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testDangerFactory(): void
    {
        $popover = Popover::danger('Error Title', 'Error content');
        $rendered = $popover->render();

        $this->assertStringContainsString('Error Title', $rendered);
        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testColorAddsAnsiCodes(): void
    {
        $popover = Popover::new('Title', 'Content')
            ->withBorderColor(Color::ansi(9));
        $rendered = $popover->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testBackgroundColorAddsAnsiCodes(): void
    {
        $popover = Popover::new('Title', 'Content')
            ->withBackgroundColor(Color::ansi(8));
        $rendered = $popover->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testColorResetAtEnd(): void
    {
        $popover = Popover::new('Title', 'Content')
            ->withBorderColor(Color::ansi(9))
            ->withBackgroundColor(Color::ansi(8));
        $rendered = $popover->render();

        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Popover::new('Title', 'Content');
        $resized = $original->setSize(40, 10);

        $this->assertNotSame($original, $resized);
    }

    public function testWidthAllocation(): void
    {
        $popover = Popover::new('Title', 'Content')->setSize(50, 10);
        [$w, ] = $popover->innerSize();

        $this->assertGreaterThanOrEqual(50, $w);
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithTitleReturnsNewInstance(): void
    {
        $original = Popover::new('Original', 'Content');
        $updated = $original->withTitle('Updated');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Updated', $updated->render());
    }

    public function testWithContentReturnsNewInstance(): void
    {
        $original = Popover::new('Title', 'Original');
        $updated = $original->withContent('Updated');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Updated', $updated->render());
    }

    public function testWithBorderColorReturnsNewInstance(): void
    {
        $original = Popover::new('Title', 'Content');
        $updated = $original->withBorderColor(Color::ansi(9));

        $this->assertNotSame($original, $updated);
    }

    public function testWithBackgroundColorReturnsNewInstance(): void
    {
        $original = Popover::new('Title', 'Content');
        $updated = $original->withBackgroundColor(Color::ansi(8));

        $this->assertNotSame($original, $updated);
    }

    public function testWithTitleColorReturnsNewInstance(): void
    {
        $original = Popover::new('Title', 'Content');
        $updated = $original->withTitleColor(Color::ansi(12));

        $this->assertNotSame($original, $updated);
    }

    public function testWithShowArrowReturnsNewInstance(): void
    {
        $original = Popover::new('Title', 'Content');
        $updated = $original->withShowArrow(false);

        $this->assertNotSame($original, $updated);
    }

    public function testWithPlacementReturnsNewInstanceAndLeavesOriginal(): void
    {
        $original = Popover::new('Title', 'Content');
        $updated = $original->withPlacement('top');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('▲', $original->render());
        $this->assertStringContainsString('▼', $updated->render());
    }

    public function testConstructorRejectsUnknownPlacement(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Popover('T', 'C', null, null, null, true, 'middle');
    }

    public function testWithersAndSetSizePreservePlacement(): void
    {
        // A wither must only change its own knob (sugar-dashboard-072 rule),
        // placement included — the arrow stays on the bottom edge through a
        // full chain.
        $chained = Popover::new('T', 'C')
            ->withPlacement('top')
            ->withTitle('T2')
            ->withContent('C2')
            ->withBorderColor(Color::ansi(9))
            ->withBackgroundColor(Color::ansi(8))
            ->withTitleColor(Color::ansi(12))
            ->withShowArrow(true)
            ->setSize(30, 8);

        $lines = explode("\n", $chained->render());
        $this->assertStringContainsString('▼', end($lines));
        $this->assertStringNotContainsString('▲', $chained->render());
    }

    public function testInnerSizeIsPlacementAgnostic(): void
    {
        // The arrow costs one row whichever edge it sits on.
        $below = Popover::new('T', 'C')->withPlacement('bottom')->innerSize();
        $above = Popover::new('T', 'C')->withPlacement('top')->innerSize();

        $this->assertSame($below, $above);
    }

    public function testHiddenArrowDropsTheRowForBothPlacements(): void
    {
        $plain = Popover::new('T', 'C')->setSize(24, 6)->withShowArrow(false)->render();
        $below = Popover::new('T', 'C')->setSize(24, 6)->withShowArrow(false)->withPlacement('bottom')->render();
        $above = Popover::new('T', 'C')->setSize(24, 6)->withShowArrow(false)->withPlacement('top')->render();

        $this->assertSame(explode("\n", $plain), explode("\n", $below));
        $this->assertSame(explode("\n", $plain), explode("\n", $above));
    }

    public function testOriginalUnchangedAfterWithTitle(): void
    {
        $original = Popover::new('Original', 'Content');
        $original->withTitle('Changed');
        $rendered = $original->render();

        $this->assertStringContainsString('Original', $rendered);
        $this->assertStringNotContainsString('Changed', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size calculation
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $popover = Popover::new('Title', 'Content');
        [$w, $h] = $popover->innerSize();

        $this->assertGreaterThan(0, $w);
        $this->assertGreaterThan(0, $h);
    }

    public function testGetInnerSizeWithTitleHasExtraLine(): void
    {
        $popoverNoTitle = Popover::new('', 'Content');
        $popoverWithTitle = Popover::new('Title', 'Content');

        [, $hNoTitle] = $popoverNoTitle->innerSize();
        [, $hWithTitle] = $popoverWithTitle->innerSize();

        $this->assertGreaterThan($hNoTitle, $hWithTitle);
    }

    public function testGetInnerSizeWithArrowHasExtraLine(): void
    {
        $popoverNoArrow = Popover::new('Title', 'Content')->withShowArrow(false);
        $popoverWithArrow = Popover::new('Title', 'Content')->withShowArrow(true);

        [, $hNoArrow] = $popoverNoArrow->innerSize();
        [, $hWithArrow] = $popoverWithArrow->innerSize();

        $this->assertGreaterThan($hNoArrow, $hWithArrow);
    }

    // ═══════════════════════════════════════════════════════════════
    // Word wrapping
    // ═══════════════════════════════════════════════════════════════

    public function testLongContentGetsWrapped(): void
    {
        $popover = Popover::new('Title', str_repeat('word ', 50));
        $rendered = $popover->render();

        // Should wrap to multiple lines
        $lines = explode("\n", $rendered);
        $this->assertGreaterThan(3, count($lines));
    }

    public function testEmptyTitleRendersWithoutTitleLine(): void
    {
        $popover = Popover::new('', 'Content');
        $rendered = $popover->render();

        // Should only have top, content, and bottom borders
        $this->assertStringNotContainsString('│ │', $rendered);
    }

    public function testEmptyContentRenders(): void
    {
        $popover = Popover::new('Title', '');
        $rendered = $popover->render();

        $this->assertNotSame('', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testUnicodeTitle(): void
    {
        $popover = Popover::new('タイトル', 'Content');
        $rendered = $popover->render();

        $this->assertStringContainsString('タイトル', $rendered);
    }

    public function testUnicodeContent(): void
    {
        $popover = Popover::new('Title', 'こんにちは');
        $rendered = $popover->render();

        $this->assertStringContainsString('こんにちは', $rendered);
    }

    public function testSpecialCharsInContent(): void
    {
        $popover = Popover::new('Title', 'Test & <Tag> "Quote"');
        $rendered = $popover->render();

        $this->assertStringContainsString('Test & <Tag> "Quote"', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Frame geometry (finding sugar-dashboard-072)
    // ═══════════════════════════════════════════════════════════════

    /**
     * Every painted frame row of an arrow-less popover, measured in cells.
     *
     * @return list<int>
     */
    private function frameRowWidths(Popover $popover): array
    {
        $widths = [];
        foreach (explode("\n", $popover->render()) as $row) {
            $widths[] = Width::string($row);
        }

        return $widths;
    }

    public function testEveryFrameRowIsExactlyTheAllocation(): void
    {
        $popover = Popover::new('Status', 'hello world')
            ->setSize(30, 8)
            ->withShowArrow(false);

        $widths = $this->frameRowWidths($popover);

        $this->assertNotEmpty($widths);
        foreach ($widths as $index => $width) {
            $this->assertSame(30, $width, 'row ' . $index . ' drifted from the allocation');
        }
    }

    public function testTitleWithinOneCellOfTheInteriorKeepsBoxIntact(): void
    {
        // Interior text column is useWidth - 4 = 26 at 30 wide.
        foreach ([25, 26, 27] as $titleLength) {
            $popover = Popover::new(str_repeat('x', $titleLength), 'body')
                ->setSize(30, 8)
                ->withShowArrow(false);

            foreach ($this->frameRowWidths($popover) as $index => $width) {
                $this->assertSame(30, $width, 'title length ' . $titleLength . ', row ' . $index);
            }
        }
    }

    public function testOverlongTitleIsCellTruncated(): void
    {
        $popover = Popover::new(str_repeat('x', 40), 'body')
            ->setSize(30, 8)
            ->withShowArrow(false);

        $titleRow = explode("\n", $popover->render())[1];
        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $titleRow);

        // The interior text column is exactly 26 cells, so the painted title
        // inside '│ ' ... ' │' cannot exceed the frame.
        $this->assertSame(30, Width::string($titleRow));
        $this->assertStringStartsWith('│ ', $plain);
        $this->assertStringEndsWith(' │', $plain);
    }

    public function testOverlongWordInContentIsClippedToInterior(): void
    {
        $popover = Popover::new('T', str_repeat('W', 60))
            ->setSize(20, 6)
            ->withShowArrow(false);

        foreach ($this->frameRowWidths($popover) as $index => $width) {
            $this->assertSame(20, $width, 'row ' . $index . ' overflowed the frame');
        }
    }
}
