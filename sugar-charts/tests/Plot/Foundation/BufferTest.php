<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Foundation;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Buffer\BufferHelper;
use SugarCraft\Charts\Plot\Foundation\Buffer;
use SugarCraft\Charts\Plot\Foundation\Style;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;

/**
 * The Foundation Buffer string door (finding sugar-charts-003,
 * sugar-charts-STEP-103): cell-correct cluster placement and the
 * clone-write contract the `withString` rename names honestly.
 */
final class BufferTest extends TestCase
{
    // ─── Cell-correct placement ───────────────────────────────────────

    public function testWideRunesOccupyTheirDisplayCells(): void
    {
        // The acceptance pin, spelled through the deprecated door too:
        // '日本' in a 6-cell row is 4 cells + 2 blanks — 6 terminal
        // columns, not the 8 the codepoint split used to paint.
        foreach ([Buffer::new(6, 1)->withString(0, 0, '日本'), Buffer::new(6, 1)->setString(0, 0, '日本')] as $buffer) {
            $this->assertSame('日本  ', $buffer->render());
            $this->assertSame(6, Width::string($buffer->render()));
            $this->assertSame('日', $buffer->cell(0, 0)->rune);
            $this->assertSame('', $buffer->cell(1, 0)->rune, 'the consumed column holds the continuation marker');
            $this->assertSame('本', $buffer->cell(2, 0)->rune);
            $this->assertSame('', $buffer->cell(3, 0)->rune);
            $this->assertSame(' ', $buffer->cell(4, 0)->rune);
            $this->assertSame(' ', $buffer->cell(5, 0)->rune);
        }
    }

    public function testWideGlyphStraddlingTheRightEdgeIsDropped(): void
    {
        $buffer = Buffer::new(3, 1)->withString(0, 0, '日本');

        $this->assertSame('日 ', $buffer->render());
        $this->assertSame(3, Width::string($buffer->render()));
    }

    public function testCombiningMarkMergesIntoItsBaseCell(): void
    {
        $buffer = Buffer::new(4, 1)->withString(0, 0, "e\u{0301}x");

        $this->assertSame("e\u{0301}", $buffer->cell(0, 0)->rune);
        $this->assertSame('x', $buffer->cell(1, 0)->rune);
        $this->assertSame("e\u{0301}x  ", $buffer->render());
    }

    public function testLeadingZeroWidthMarkWithoutABaseIsDropped(): void
    {
        // Canvas::setRunes law: a mark annotates the base cell just
        // written; arriving before any base it never takes a cell.
        $buffer = Buffer::new(3, 1)->withString(0, 0, "\u{0301}ab");

        $this->assertSame('a', $buffer->cell(0, 0)->rune);
        $this->assertSame('b', $buffer->cell(1, 0)->rune);
        $this->assertSame('ab ', $buffer->render());
    }

    public function testZwjSequenceRidesOneCluster(): void
    {
        if (BufferHelper::clusterMode() !== 'grapheme') {
            $this->markTestSkipped('ZWJ cluster canon requires the grapheme splitter (ext-intl)');
        }

        $family = "\u{1F468}\u{200D}\u{1F469}"; // 👨‍👩
        $buffer = Buffer::new(4, 1)->withString(0, 0, $family);

        $this->assertSame($family, $buffer->cell(0, 0)->rune);
        $this->assertSame('', $buffer->cell(1, 0)->rune);
        $this->assertSame($family . '  ', $buffer->render());
        $this->assertSame(4, Width::string($buffer->render()));
    }

    public function testAsciiPlacementIsUnchanged(): void
    {
        $buffer = Buffer::new(10, 1)->withString(0, 0, 'hello');

        $this->assertSame('hello     ', $buffer->render());
    }

    public function testStyledWideRunesCarryTheStyleAcrossConsumedColumns(): void
    {
        $style = (new Style())->withForeground(Color::hex('#FF0000'));
        $buffer = Buffer::new(4, 1)->withString(0, 0, '日本', $style);

        // The two wide glyphs render contiguously inside one SGR run —
        // the continuation markers emit nothing without breaking the style.
        $this->assertMatchesRegularExpression(
            '/\x1b\[[0-9;]*m日本\x1b\[0m/',
            $buffer->render(),
        );
        $this->assertSame($style, $buffer->cell(1, 0)->style);
    }

    // ─── The clone-write contract ─────────────────────────────────────

    public function testIgnoringTheReturnWritesNothing(): void
    {
        // The source pin for the chosen contract: this door is a wither.
        // A `set*`-spelled call whose result is dropped used to look like
        // an in-place write; it never was one, and the rename says so.
        $buffer = Buffer::new(6, 1);
        $buffer->withString(0, 0, '日本');
        $this->assertSame('      ', $buffer->render());

        $legacy = Buffer::new(6, 1);
        $legacy->setString(0, 0, '日本');
        $this->assertSame('      ', $legacy->render());
    }

    public function testWithStringLeavesTheOriginalBufferUnchanged(): void
    {
        $original = Buffer::new(6, 1);
        $modified = $original->withString(0, 0, '日本');

        $this->assertNotSame($original, $modified);
        $this->assertSame('      ', $original->render());
        $this->assertSame('日本  ', $modified->render());
    }

    public function testSetStringIsADeprecatedForwarderToWithString(): void
    {
        $this->assertTrue(method_exists(Buffer::class, 'withString'));

        $this->assertSame(
            Buffer::new(6, 1)->withString(0, 0, '日本')->render(),
            Buffer::new(6, 1)->setString(0, 0, '日本')->render(),
        );

        // CH-43 window: the marker is the legal retirement date, so the
        // docblock carries it and silent re-promotion reddens here.
        $doc = (new \ReflectionMethod(Buffer::class, 'setString'))->getDocComment();
        $this->assertIsString($doc);
        $this->assertStringContainsString('@deprecated', (string) $doc);
        $this->assertStringContainsString('withString', (string) $doc);
    }

    public function testOutOfBoundsStartReturnsTheSameInstance(): void
    {
        $buffer = Buffer::new(3, 3);

        $this->assertSame($buffer, $buffer->withString(5, 0, 'test'));
        $this->assertSame($buffer, $buffer->withString(-1, 0, 'test'));
        $this->assertSame($buffer, $buffer->withString(0, 10, 'test'));
    }
}
