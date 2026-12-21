<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Foundation;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Foundation\Buffer;
use SugarCraft\Dashboard\Foundation\Cell;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Foundation\Style;
use SugarCraft\Dashboard\Foundation\Rect;
use SugarCraft\Dashboard\Foundation\Drawable;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Core\Util\ColorProfile;

final class BufferTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Snapshot tests
    // ═══════════════════════════════════════════════════════════════

    public function testRenderEmptyBuffer(): void
    {
        $buffer = Buffer::new(5, 3);

        // Empty 5x3 buffer renders as 3 lines of 5 spaces
        $expected = "     \n     \n     ";
        $this->assertSame($expected, $buffer->render());
    }

    public function testRenderWithCells(): void
    {
        $buffer = Buffer::new(5, 3)
            ->setCell(0, 0, new Cell('H', new Style()))
            ->setCell(1, 0, new Cell('i', new Style()));

        // 5x3 buffer: Hi at (0,0) and (1,0), rest spaces
        $expected = "Hi   \n     \n     ";
        $this->assertSame($expected, $buffer->render());
    }

    public function testRenderWithMixedStyles(): void
    {
        $redStyle = (new Style())->withForeground(Color::hex('#FF0000'));
        $blueStyle = (new Style())->withForeground(Color::hex('#0000FF'));

        $buffer = Buffer::new(5, 1)
            ->setCell(0, 0, new Cell('A', $redStyle))
            ->setCell(1, 0, new Cell('B', $blueStyle));

        $rendered = $buffer->render();

        // Should contain ANSI sequences for color changes
        $this->assertStringContainsString('A', $rendered);
        $this->assertStringContainsString('B', $rendered);
        // Should contain ANSI color codes
        $this->assertMatchesRegularExpression('/\x1b\[3[0-9;]*m/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Behavior tests - withers return new instances
    // ═══════════════════════════════════════════════════════════════

    public function testSetCellReturnsNewInstance(): void
    {
        $original = Buffer::new(3, 3);
        $modified = $original->setCell(0, 0, new Cell('X', new Style()));

        $this->assertNotSame($original, $modified);
        // Original should be unchanged (empty cell renders as space)
        $this->assertSame(' ', $original->cell(0, 0)->rune);
        // Modified should have the new cell
        $this->assertSame('X', $modified->cell(0, 0)->rune);
    }

    public function testFillReturnsNewInstance(): void
    {
        $original = Buffer::new(3, 3);
        $modified = $original->fill(new Rect(0, 0, 2, 2), new Cell('#', new Style()));

        $this->assertNotSame($original, $modified);
        // Original should be unchanged (empty cells render as space)
        $this->assertSame(' ', $original->cell(0, 0)->rune);
        // Modified should have the filled cells
        $this->assertSame('#', $modified->cell(0, 0)->rune);
        $this->assertSame('#', $modified->cell(2, 2)->rune);
    }

    public function testSetStringReturnsNewInstance(): void
    {
        $original = Buffer::new(5, 3);
        $modified = $original->setString(0, 0, 'hello');

        $this->assertNotSame($original, $modified);
        // Original should be unchanged
        $this->assertSame(' ', $original->cell(0, 0)->rune);
        // Modified should have the string
        $this->assertSame('h', $modified->cell(0, 0)->rune);
        $this->assertSame('e', $modified->cell(1, 0)->rune);
    }

    public function testClearReturnsNewInstance(): void
    {
        $original = Buffer::new(3, 3)
            ->setString(0, 0, 'abc');
        $cleared = $original->clear();

        $this->assertNotSame($original, $cleared);
        // Original should still have the string
        $this->assertSame('a', $original->cell(0, 0)->rune);
        // Cleared should have empty cells
        $this->assertSame(' ', $cleared->cell(0, 0)->rune);
    }

    // ═══════════════════════════════════════════════════════════════
    // Coercion tests - edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testGetCellOutOfBoundsThrowsException(): void
    {
        $buffer = Buffer::new(3, 3);

        $this->expectException(\OutOfBoundsException::class);
        $this->expectExceptionMessageMatches('/out of bounds/');
        $buffer->cell(10, 0);
    }

    public function testGetCellNegativeCoordinatesThrowsException(): void
    {
        $buffer = Buffer::new(3, 3);

        $this->expectException(\OutOfBoundsException::class);
        $buffer->cell(-1, 0);
    }

    public function testSetCellOutOfBoundsThrowsException(): void
    {
        $buffer = Buffer::new(3, 3);

        $this->expectException(\OutOfBoundsException::class);
        $this->expectExceptionMessageMatches('/out of bounds/');
        $buffer->setCell(10, 0, new Cell('X', new Style()));
    }

    public function testSetStringTruncatesAtEdge(): void
    {
        // Width 3 buffer, string "hello" (5 chars) starting at x=0
        $buffer = Buffer::new(3, 3)->setString(0, 0, 'hello');

        // Only first 3 characters fit
        $this->assertSame('h', $buffer->cell(0, 0)->rune);
        $this->assertSame('e', $buffer->cell(1, 0)->rune);
        $this->assertSame('l', $buffer->cell(2, 0)->rune);
        // Position beyond width throws OutOfBoundsException
        $this->expectException(\OutOfBoundsException::class);
        $buffer->cell(3, 0);
    }

    public function testFillRectExceedingBoundsClipsCorrectly(): void
    {
        // 3x3 buffer, fill rect that exceeds bounds (0,0 to 5,5)
        $buffer = Buffer::new(3, 3)
            ->fill(new Rect(0, 0, 5, 5), new Cell('#', new Style()));

        // Should fill all cells within bounds (0,0 through 2,2)
        $this->assertSame('#', $buffer->cell(0, 0)->rune);
        $this->assertSame('#', $buffer->cell(2, 2)->rune);
        // Position outside height throws
        $this->expectException(\OutOfBoundsException::class);
        $buffer->cell(0, 3);
    }

    public function testClearOnEmptyBuffer(): void
    {
        $buffer = Buffer::new(3, 3);
        $cleared = $buffer->clear();

        // Should return a new instance with all empty cells
        $this->assertNotSame($buffer, $cleared);
        $this->assertSame(' ', $cleared->cell(0, 0)->rune);
        $this->assertSame(' ', $cleared->cell(2, 2)->rune);
    }

    public function testSetStringOutOfBoundsReturnsSameInstance(): void
    {
        // setString with x out of bounds returns $this (no-op)
        $buffer = Buffer::new(3, 3);
        $result = $buffer->setString(5, 0, 'test');

        // Returns same instance (not cloned since it's a no-op)
        $this->assertSame($buffer, $result);
    }

    public function testSetStringNegativeCoordinatesReturnsSameInstance(): void
    {
        $buffer = Buffer::new(3, 3);
        $result = $buffer->setString(-1, 0, 'test');

        // Returns same instance (no-op)
        $this->assertSame($buffer, $result);
    }

    // ═══════════════════════════════════════════════════════════════
    // Cell-level mutations
    // ═══════════════════════════════════════════════════════════════

    public function testSetCellAndGetCell(): void
    {
        $buffer = Buffer::new(3, 3)
            ->setCell(1, 1, new Cell('X', new Style()));

        $cell = $buffer->cell(1, 1);
        $this->assertSame('X', $cell->rune);
    }

    public function testFillWritesAllCellsInRect(): void
    {
        $buffer = Buffer::new(5, 5)
            ->fill(new Rect(1, 1, 3, 3), new Cell('#', new Style()));

        // Verify all 9 cells in the 3x3 region (1,1 to 3,3)
        $this->assertSame('#', $buffer->cell(1, 1)->rune);
        $this->assertSame('#', $buffer->cell(2, 1)->rune);
        $this->assertSame('#', $buffer->cell(3, 1)->rune);
        $this->assertSame('#', $buffer->cell(1, 2)->rune);
        $this->assertSame('#', $buffer->cell(2, 2)->rune);
        $this->assertSame('#', $buffer->cell(3, 2)->rune);
        $this->assertSame('#', $buffer->cell(1, 3)->rune);
        $this->assertSame('#', $buffer->cell(2, 3)->rune);
        $this->assertSame('#', $buffer->cell(3, 3)->rune);

        // Cells outside should be empty
        $this->assertSame(' ', $buffer->cell(0, 0)->rune);
        $this->assertSame(' ', $buffer->cell(4, 4)->rune);
    }

    public function testSetStringWritesCellsHorizontally(): void
    {
        $buffer = Buffer::new(10, 3)->setString(0, 0, 'hello');

        // Each character should be in its own cell
        $this->assertSame('h', $buffer->cell(0, 0)->rune);
        $this->assertSame('e', $buffer->cell(1, 0)->rune);
        $this->assertSame('l', $buffer->cell(2, 0)->rune);
        $this->assertSame('l', $buffer->cell(3, 0)->rune);
        $this->assertSame('o', $buffer->cell(4, 0)->rune);
        // Rest should be empty
        $this->assertSame(' ', $buffer->cell(5, 0)->rune);
    }

    public function testFillWithStyleIsPreserved(): void
    {
        $redStyle = (new Style())->withForeground(Color::hex('#FF0000'));
        $buffer = Buffer::new(3, 3)
            ->fill(new Rect(0, 0, 2, 2), new Cell('#', $redStyle));

        $cell = $buffer->cell(0, 0);
        $this->assertSame('#', $cell->rune);
        $this->assertNotNull($cell->style->foreground);
    }

    // ═══════════════════════════════════════════════════════════════
    // Drawable interface
    // ═══════════════════════════════════════════════════════════════

    public function testImplementsDrawable(): void
    {
        $buffer = Buffer::new(3, 3);
        $this->assertInstanceOf(Drawable::class, $buffer);
    }

    public function testImplementsSizer(): void
    {
        $buffer = Buffer::new(3, 3);
        $this->assertInstanceOf(Sizer::class, $buffer);
    }

    public function testImplementsItem(): void
    {
        $buffer = Buffer::new(3, 3);
        $this->assertInstanceOf(Item::class, $buffer);
    }

    public function testSetRectUpdatesInternalRect(): void
    {
        $buffer = Buffer::new(3, 3);
        $modified = $buffer->setRect(new Rect(0, 0, 4, 4));

        // Should return new instance
        $this->assertNotSame($buffer, $modified);
        // Original should be unchanged
        $this->assertSame([3, 3], $buffer->innerSize());
        // Modified should have new size
        $this->assertSame([5, 5], $modified->innerSize());
    }

    public function testGetRectReturnsCurrentRect(): void
    {
        $buffer = Buffer::new(5, 4);
        $rect = $buffer->rect();

        $this->assertInstanceOf(Rect::class, $rect);
        $this->assertSame(0, $rect->minX);
        $this->assertSame(0, $rect->minY);
        $this->assertSame(4, $rect->maxX);  // width - 1
        $this->assertSame(3, $rect->maxY);  // height - 1
        $this->assertSame(5, $rect->dx());
        $this->assertSame(4, $rect->dy());
    }

    public function testDrawRendersIntoTargetBuffer(): void
    {
        // Create source buffer with content
        $source = Buffer::new(3, 2)
            ->setCell(0, 0, new Cell('A', new Style()))
            ->setCell(1, 0, new Cell('B', new Style()))
            ->setCell(2, 1, new Cell('C', new Style()));

        // Create target buffer
        $target = Buffer::new(5, 4);

        // Draw source into target
        $source->draw($target);

        // Verify target now has source's content
        $this->assertSame('A', $target->cell(0, 0)->rune);
        $this->assertSame('B', $target->cell(1, 0)->rune);
        $this->assertSame('C', $target->cell(2, 1)->rune);
    }

    public function testDrawRespectsTargetBounds(): void
    {
        // Source buffer larger than target
        $source = Buffer::new(10, 10)
            ->setCell(0, 0, new Cell('X', new Style()));

        $target = Buffer::new(3, 3);

        // Draw should not throw, but clip at bounds
        $source->draw($target);

        // Only content within target bounds should be drawn
        $this->assertSame('X', $target->cell(0, 0)->rune);
    }

    // ═══════════════════════════════════════════════════════════════
    // innerSize
    // ═══════════════════════════════════════════════════════════════

    public function testGetInnerSizeReturnsDimensions(): void
    {
        $buffer = Buffer::new(7, 4);

        [$width, $height] = $buffer->innerSize();

        $this->assertSame(7, $width);
        $this->assertSame(4, $height);
    }

    // ═══════════════════════════════════════════════════════════════
    // setSize (Sizer interface)
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $original = Buffer::new(3, 3);
        $resized = $original->setSize(5, 5);

        $this->assertNotSame($original, $resized);
        // Original should be unchanged
        $this->assertSame([3, 3], $original->innerSize());
        // New buffer should have new size
        $this->assertSame([5, 5], $resized->innerSize());
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testNewWithZeroDimensions(): void
    {
        $buffer = Buffer::new(0, 0);

        $this->assertSame('', $buffer->render());
    }

    public function testEmptyStringSetStringDoesNothing(): void
    {
        // Empty string setString does nothing - 3x3 buffer renders as 3 rows of 3 spaces
        $buffer = Buffer::new(3, 3)->setString(0, 0, '');
        $this->assertSame("   \n   \n   ", $buffer->render());
    }

    public function testSetStringWithStyle(): void
    {
        $redStyle = (new Style())->withForeground(Color::hex('#FF0000'));
        $buffer = Buffer::new(5, 1)->setString(0, 0, 'Hi', $redStyle);

        $cell = $buffer->cell(0, 0);
        $this->assertSame('H', $cell->rune);
        $this->assertNotNull($cell->style->foreground);
    }

    public function testFillWithNullStyleCellRendersCorrectly(): void
    {
        // A cell with null style (default) should render without ANSI codes
        $buffer = Buffer::new(3, 1)
            ->setCell(0, 0, new Cell('A', new Style()))
            ->setCell(1, 0, new Cell('B', new Style()));

        $rendered = $buffer->render();
        // Should contain the characters
        $this->assertStringContainsString('A', $rendered);
        $this->assertStringContainsString('B', $rendered);
    }

    public function testRenderWithBoldStyle(): void
    {
        $boldStyle = (new Style())->withBold(true);
        $buffer = Buffer::new(1, 1)
            ->setCell(0, 0, new Cell('X', $boldStyle));

        $rendered = $buffer->render();

        // Should contain ANSI bold code
        $this->assertStringContainsString("\x1b[1m", $rendered);
        $this->assertStringContainsString('X', $rendered);
    }

    public function testMultipleFillCallsAreImmutable(): void
    {
        $buffer = Buffer::new(5, 5)
            ->fill(new Rect(0, 0, 1, 1), new Cell('A', new Style()))
            ->fill(new Rect(2, 2, 3, 3), new Cell('B', new Style()));

        // First fill with Rect(0,0,1,1) covers 2x2 area: (0,0), (1,0), (0,1), (1,1)
        $this->assertSame('A', $buffer->cell(0, 0)->rune);
        $this->assertSame('A', $buffer->cell(1, 1)->rune);
        // Second fill with Rect(2,2,3,3) covers (2,2), (3,2), (2,3), (3,3)
        $this->assertSame('B', $buffer->cell(2, 2)->rune);
        // Cells between fills should be empty
        $this->assertSame(' ', $buffer->cell(1, 2)->rune);
    }

    public function testChainedWithersCreateCorrectFinalState(): void
    {
        $buffer = Buffer::new(5, 5)
            ->setString(0, 0, 'AB')
            ->setCell(4, 4, new Cell('Z', new Style()))
            ->clear();

        // After clear, all cells should be empty
        $this->assertSame(' ', $buffer->cell(0, 0)->rune);
        $this->assertSame(' ', $buffer->cell(4, 4)->rune);
    }
    // ═══════════════════════════════════════════════════════════════
    // Moved from tests/Layout/BufferTest.php (D-159 suite consolidation:
    // Buffer is a Foundation class; one suite per class).
    // Dropped-duplicate disclosures: testNewWithZeroDimensions and
    // testRenderEmptyBuffer were byte-twins of the legs above, and the
    // old testSetSizeReturnsNewInstance was a strict subset of it.
    // ═══════════════════════════════════════════════════════════════

    public function testBufferImplementsSizer(): void
    {
        $buffer = Buffer::new(10, 10);
        $this->assertInstanceOf(Sizer::class, $buffer);
    }

    public function testBufferImplementsItem(): void
    {
        $buffer = Buffer::new(10, 10);
        $this->assertInstanceOf(Item::class, $buffer);
    }

    public function testRenderWithContent(): void
    {
        $buffer = Buffer::new(5, 3)->setString(0, 0, 'hello');
        $this->assertSame("hello\n     \n     ", $buffer->render());
    }

    public function testSetStringBasic(): void
    {
        $buffer = Buffer::new(10, 5)->setString(0, 0, 'test');
        $this->assertSame('t', $buffer->cell(0, 0)->rune);
        $this->assertSame('e', $buffer->cell(1, 0)->rune);
        $this->assertSame('s', $buffer->cell(2, 0)->rune);
        $this->assertSame('t', $buffer->cell(3, 0)->rune);
    }

    public function testSetStringTruncatesAtRightEdge(): void
    {
        $buffer = Buffer::new(3, 3)->setString(0, 0, 'hello');
        $this->assertSame('h', $buffer->cell(0, 0)->rune);
        $this->assertSame('e', $buffer->cell(1, 0)->rune);
        $this->assertSame('l', $buffer->cell(2, 0)->rune);
    }

    public function testSetStringAtPosition(): void
    {
        $buffer = Buffer::new(5, 3)->setString(2, 1, 'ab');
        $this->assertSame('ab', $buffer->cell(2, 1)->rune . $buffer->cell(3, 1)->rune);
    }

    public function testSetStringOutOfBoundsReturnsSameBuffer(): void
    {
        $buffer = Buffer::new(3, 3)->setString(5, 0, 'test');
        $this->assertSame(' ', $buffer->cell(0, 0)->rune);
    }

    public function testSetStringNegativeCoordinatesReturnsSameBuffer(): void
    {
        $buffer = Buffer::new(3, 3)->setString(-1, 0, 'test');
        $this->assertSame(' ', $buffer->cell(0, 0)->rune);
    }

    public function testSetStringYOutOfBoundsReturnsSameBuffer(): void
    {
        $buffer = Buffer::new(3, 3)->setString(0, 10, 'test');
        $this->assertSame(' ', $buffer->cell(0, 0)->rune);
    }

    public function testSetStringUnicodeCharacters(): void
    {
        // sugar-charts-STEP-103 canon through the fused Foundation alias:
        // a wide glyph consumes its display cells, the consumed column
        // holds an empty-rune continuation marker, and the row stays one
        // slot per grid column.
        $buffer = Buffer::new(6, 3)->setString(0, 0, '日本語');
        $this->assertSame('日', $buffer->cell(0, 0)->rune);
        $this->assertSame('', $buffer->cell(1, 0)->rune);
        $this->assertSame('本', $buffer->cell(2, 0)->rune);
        $this->assertSame('', $buffer->cell(3, 0)->rune);
        $this->assertSame('語', $buffer->cell(4, 0)->rune);
        $this->assertSame('', $buffer->cell(5, 0)->rune);
    }

    public function testFillBasic(): void
    {
        $cell = new Cell('#', new Style());
        $buffer = Buffer::new(3, 3)->fill(new Rect(0, 0, 1, 1), $cell);

        $this->assertSame('#', $buffer->cell(0, 0)->rune);
        $this->assertSame('#', $buffer->cell(1, 0)->rune);
        $this->assertSame('#', $buffer->cell(0, 1)->rune);
        $this->assertSame('#', $buffer->cell(1, 1)->rune);
        $this->assertSame(' ', $buffer->cell(2, 0)->rune);
        $this->assertSame(' ', $buffer->cell(2, 2)->rune);
    }

    public function testGetCellNegativeCoordinatesThrowOutOfBounds(): void
    {
        // Moved-leg pin (D-159): negative coordinates are refused too
        $buffer = Buffer::new(3, 3);
        $this->expectException(\OutOfBoundsException::class);
        $buffer->cell(-1, 0);
    }

    public function testGetCellEmptyReturnsDefaultCell(): void
    {
        $buffer = Buffer::new(3, 3);
        $cell = $buffer->cell(0, 0);
        $this->assertSame(' ', $cell->rune);
    }

    public function testClearResetsBuffer(): void
    {
        $buffer = Buffer::new(3, 3)
            ->setString(0, 0, 'abc')
            ->setString(0, 1, 'def')
            ->clear();

        $this->assertSame(' ', $buffer->cell(0, 0)->rune);
        $this->assertSame(' ', $buffer->cell(0, 1)->rune);
        $this->assertSame(' ', $buffer->cell(0, 2)->rune);
    }

    public function testInnerSizeRoundTripsLandscapeDimensions(): void
    {
        // Moved-leg pin (D-159): a different aspect ratio round-trips
        $buffer = Buffer::new(10, 20);

        [$w, $h] = $buffer->innerSize();

        $this->assertSame(10, $w);
        $this->assertSame(20, $h);
    }

    public function testMultipleOperationsAreImmutable(): void
    {
        $buffer = Buffer::new(5, 5)
            ->setString(0, 0, 'a')
            ->setString(1, 0, 'b')
            ->setString(2, 0, 'c');

        $this->assertSame('a', $buffer->cell(0, 0)->rune);
        $this->assertSame('b', $buffer->cell(1, 0)->rune);
        $this->assertSame('c', $buffer->cell(2, 0)->rune);
    }

    public function testChainedOperations(): void
    {
        $cell = new Cell('-', new Style());
        $buffer = Buffer::new(5, 5)
            ->setString(0, 0, 'hello')
            ->fill(new Rect(0, 1, 4, 1), $cell)
            ->setString(0, 2, 'world');

        $this->assertSame('h', $buffer->cell(0, 0)->rune);
        $this->assertSame('-', $buffer->cell(0, 1)->rune);
        $this->assertSame('w', $buffer->cell(0, 2)->rune);
    }

    public function testDrawBox(): void
    {
        $buffer = Buffer::new(5, 3);
        $cell = new Cell('#', new Style());

        $buffer = $buffer
            ->setString(0, 0, '┌───┐', new Style())
            ->setString(0, 1, '│   │', new Style())
            ->setString(0, 2, '└───┘', new Style());

        $this->assertSame('┌', $buffer->cell(0, 0)->rune);
    }

    public function testEmptyStringDoesNotCrash(): void
    {
        $buffer = Buffer::new(5, 5)->setString(0, 0, '');
        $this->assertSame(' ', $buffer->cell(0, 0)->rune);
    }

    public function testSingleCharacterString(): void
    {
        $buffer = Buffer::new(5, 5)->setString(2, 2, 'X');
        $this->assertSame('X', $buffer->cell(2, 2)->rune);
    }

    public function testLargeBuffer(): void
    {
        $buffer = Buffer::new(100, 50)->setString(0, 0, 'test');
        $this->assertSame('t', $buffer->cell(0, 0)->rune);
        $this->assertSame(100, $buffer->innerSize()[0]);
        $this->assertSame(50, $buffer->innerSize()[1]);
    }

    public function testRenderProducesCorrectLineCount(): void
    {
        $buffer = Buffer::new(10, 5);
        $lines = explode("\n", $buffer->render());
        $this->assertCount(5, $lines);
    }

    public function testRenderLineWidthMatchesBufferWidth(): void
    {
        $buffer = Buffer::new(7, 3)->setString(0, 0, 'ab');
        $lines = explode("\n", $buffer->render());
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(7, mb_strlen($line));
        }
    }
}