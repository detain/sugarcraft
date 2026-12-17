<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Toast;

use SugarCraft\Dashboard\Components\Toast\Tooltip;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;

final class TooltipTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testTooltipImplementsSizer(): void
    {
        $tooltip = Tooltip::new('Test');
        $this->assertInstanceOf(Sizer::class, $tooltip);
    }

    public function testTooltipImplementsItem(): void
    {
        $tooltip = Tooltip::new('Test');
        $this->assertInstanceOf(Item::class, $tooltip);
    }

    // ═══════════════════════════════════════════════════════════════
    // Basic rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderReturnsNonEmpty(): void
    {
        $tooltip = Tooltip::new('Test');
        $rendered = $tooltip->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderContainsText(): void
    {
        $tooltip = Tooltip::new('My Tooltip');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('My Tooltip', $rendered);
    }

    public function testRenderHasBoxDrawningCharacters(): void
    {
        $tooltip = Tooltip::new('Test');
        $rendered = $tooltip->render();

        // Should have box-drawing characters for border
        $this->assertStringContainsString('┌', $rendered);
        $this->assertStringContainsString('┐', $rendered);
        $this->assertStringContainsString('└', $rendered);
        $this->assertStringContainsString('┘', $rendered);
    }

    public function testRenderHasPositionArrow(): void
    {
        $tooltip = Tooltip::new('Test');
        $rendered = $tooltip->render();

        // Default position is top, should have up arrow
        $this->assertStringContainsString('▲', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Preset styles
    // ═══════════════════════════════════════════════════════════════

    public function testDarkFactory(): void
    {
        $tooltip = Tooltip::dark('Dark Tooltip');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('Dark Tooltip', $rendered);
        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testInfoFactory(): void
    {
        $tooltip = Tooltip::info('Info Tooltip');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('Info Tooltip', $rendered);
    }

    public function testWarningFactory(): void
    {
        $tooltip = Tooltip::warning('Warning Tooltip');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('Warning Tooltip', $rendered);
    }

    public function testDangerFactory(): void
    {
        $tooltip = Tooltip::danger('Danger Tooltip');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('Danger Tooltip', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Positions
    // ═══════════════════════════════════════════════════════════════

    public function testPositionTopHasUpArrow(): void
    {
        $tooltip = Tooltip::new('Test')->withPosition('top');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('▲', $rendered);
    }

    public function testPositionBottomHasDownArrow(): void
    {
        $tooltip = Tooltip::new('Test')->withPosition('bottom');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('▼', $rendered);
    }

    public function testPositionLeftHasLeftArrow(): void
    {
        $tooltip = Tooltip::new('Test')->withPosition('left');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('◀', $rendered);
    }

    public function testPositionRightHasRightArrow(): void
    {
        $tooltip = Tooltip::new('Test')->withPosition('right');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('▶', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Color handling
    // ═══════════════════════════════════════════════════════════════

    public function testBackgroundColorAddsAnsiCodes(): void
    {
        $tooltip = Tooltip::new('Test')
            ->withBackgroundColor(Color::ansi(9));
        $rendered = $tooltip->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testForegroundColorAddsAnsiCodes(): void
    {
        $tooltip = Tooltip::new('Test')
            ->withForegroundColor(Color::ansi(9));
        $rendered = $tooltip->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testColorResetAtEnd(): void
    {
        $tooltip = Tooltip::new('Test')
            ->withBackgroundColor(Color::ansi(9))
            ->withForegroundColor(Color::ansi(15));
        $rendered = $tooltip->render();

        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Width allocation
    // ═══════════════════════════════════════════════════════════════

    public function testWidthAllocation(): void
    {
        $tooltip = Tooltip::new('Hi')->setSize(30, 5);
        $rendered = $tooltip->render();

        // Should use the allocated width
        $lines = explode("\n", $rendered);
        $this->assertGreaterThanOrEqual(30, mb_strlen($lines[1] ?? '', 'UTF-8'));
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers / fluent API
    // ═══════════════════════════════════════════════════════════════

    public function testWithTextReturnsNewInstance(): void
    {
        $original = Tooltip::new('Original');
        $updated = $original->withText('Updated');

        $this->assertNotSame($original, $updated);
        $this->assertStringContainsString('Updated', $updated->render());
        $this->assertStringNotContainsString('Updated', $original->render());
    }

    public function testWithPositionReturnsNewInstance(): void
    {
        $original = Tooltip::new('Test');
        $updated = $original->withPosition('bottom');

        $this->assertNotSame($original, $updated);
    }

    public function testWithBackgroundColorReturnsNewInstance(): void
    {
        $original = Tooltip::new('Test');
        $updated = $original->withBackgroundColor(Color::ansi(9));

        $this->assertNotSame($original, $updated);
    }

    public function testWithForegroundColorReturnsNewInstance(): void
    {
        $original = Tooltip::new('Test');
        $updated = $original->withForegroundColor(Color::ansi(9));

        $this->assertNotSame($original, $updated);
    }

    public function testOriginalUnchangedAfterWithText(): void
    {
        $original = Tooltip::new('Original');
        $original->withText('Changed');

        $this->assertStringContainsString('Original', $original->render());
        $this->assertStringNotContainsString('Changed', $original->render());
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Tooltip::new('Test');
        $resized = $original->setSize(20, 5);

        $this->assertNotSame($original, $resized);
    }

    // ═══════════════════════════════════════════════════════════════
    // Inner size calculation
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsCorrectDimensions(): void
    {
        $tooltip = Tooltip::new('Test');
        [$w, $h] = $tooltip->innerSize();

        $this->assertGreaterThan(0, $w);
        // Height is 4: top border + text + bottom border + position arrow
        $this->assertSame(4, $h);
    }

    public function testGetInnerSizeWithWidthAllocation(): void
    {
        $tooltip = Tooltip::new('Hi')->setSize(50, 5);
        [$w, ] = $tooltip->innerSize();

        $this->assertGreaterThanOrEqual(50, $w);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testEmptyText(): void
    {
        $tooltip = Tooltip::new('');
        $rendered = $tooltip->render();

        $this->assertNotSame('', $rendered);
        // Should still have box characters
        $this->assertStringContainsString('┌', $rendered);
    }

    public function testUnicodeText(): void
    {
        $tooltip = Tooltip::new('日本語');
        $rendered = $tooltip->render();

        $this->assertStringContainsString('日本語', $rendered);
    }

    public function testVeryLongText(): void
    {
        $tooltip = Tooltip::new(str_repeat('x', 100));
        $rendered = $tooltip->render();

        $this->assertStringContainsString(str_repeat('x', 100), $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // STEP-05 leg 1: negative textPad clamp — a 1-cell window renders
    // ═══════════════════════════════════════════════════════════════

    public function testNarrowAllocationRendersOneCellWindow(): void
    {
        // width 3 on 'Hi' leaves a 1-cell interior: the old code computed
        // textPad = 1 - 2 = -2 and str_repeat() threw ValueError. The text
        // now truncates to the interior and every box line is 3 cells.
        $tooltip = Tooltip::new('Hi')->setSize(3, 4);
        $rendered = $tooltip->render();

        $lines = explode("\n", $rendered);
        $this->assertSame(3, Width::string($lines[0]), 'top border spans the box');
        $this->assertSame(3, Width::string($lines[1]), 'text line spans the box');
        $this->assertSame(3, Width::string($lines[2]), 'bottom border spans the box');
        $this->assertStringContainsString('H', $lines[1], 'the text head survives into the 1-cell interior');
    }

    // ═══════════════════════════════════════════════════════════════
    // STEP-05 leg 2: severity colors reach the text
    // ═══════════════════════════════════════════════════════════════

    public function testSeverityColorReachesText(): void
    {
        // The base render emitted the severity pair once at the head and
        // then Ansi::reset() after the left border, so the text line read
        // "│\x1b[0m Alert │" — every factory's color was wiped before the
        // first glyph. The codes must sit between the border and the text
        // with no reset in between.
        foreach (['dark', 'info', 'warning', 'danger'] as $factory) {
            $tooltip = Tooltip::$factory('Alert');
            $textLine = explode("\n", $tooltip->render())[1];
            $pos = mb_strpos($textLine, 'Alert');
            $this->assertNotFalse($pos, "$factory: text must render");
            $before = substr($textLine, 0, (int) $pos);
            $between = trim(substr($before, mb_strlen('│')));
            $this->assertStringNotContainsString(Ansi::reset(), $between, "$factory: no reset may sit between the left border and the text");
            $this->assertMatchesRegularExpression('/\x1b\[[34][0-9]/', $between, "$factory: a foreground or background SGR must open before the text");
        }
    }

    // ═══════════════════════════════════════════════════════════════
    // STEP-05 leg 3: truncate vs autogrow at budget
    // ═══════════════════════════════════════════════════════════════

    public function testAllocatedBudgetTruncatesInsteadOfAutogrowing(): void
    {
        // Base fell back to textWidth+4 whenever the text outgrew the
        // allocation, so setSize(20,5) on 100 chars rendered 104-cell lines
        // past the host cell. The allocation is now a hard budget.
        $tooltip = Tooltip::new(str_repeat('x', 100))->setSize(20, 5);
        $rendered = $tooltip->render();

        foreach (explode("\n", $rendered) as $i => $line) {
            $this->assertLessThanOrEqual(20, Width::string($line), "line $i must not exceed the host cell");
        }
        [$w] = $tooltip->innerSize();
        $this->assertSame(20, $w, 'innerSize reports the budget, not the autogrown box');
        // The interior is 18 cells; the text head fills it.
        $this->assertStringContainsString(str_repeat('x', 18), $rendered);
    }

    public function testUnallocatedTooltipStillAutogrowsToText(): void
    {
        // The other side of the leg: with no allocation there is no budget,
        // and the box grows to textWidth + 4 as before.
        $tooltip = Tooltip::new(str_repeat('y', 40));
        [$w] = $tooltip->innerSize();

        $this->assertSame(44, $w);
        $this->assertStringContainsString(str_repeat('y', 40), $tooltip->render());
    }

    // ═══════════════════════════════════════════════════════════════
    // STEP-05 leg 4: position-aware side arrow
    // ═══════════════════════════════════════════════════════════════

    public function testSideArrowStaysInsideBoxWidth(): void
    {
        // Base padded a full $width around the side arrows, so each arrow
        // line measured width+1 cells and the 'right' arrow sat one column
        // past the box. The arrow must hug the box's first/last column.
        $left = Ansi::strip(explode("\n", Tooltip::new('Test')->withPosition('left')->render())[3]);
        $right = Ansi::strip(explode("\n", Tooltip::new('Test')->withPosition('right')->render())[3]);

        $this->assertSame(8, mb_strlen($left, 'UTF-8'), 'left arrow line spans exactly the box width');
        $this->assertSame(8, mb_strlen($right, 'UTF-8'), 'right arrow line spans exactly the box width');
        $this->assertStringStartsWith('◀', $left, 'left arrow sits on the box first column');
        $this->assertStringEndsWith('▶', $right, 'right arrow sits on the box last column');
    }
}
