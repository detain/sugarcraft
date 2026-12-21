<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\TextArea;

use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\TextArea\TextArea;

/**
 * sugar-forms-021 (sf-S13) — the height window is measured in VISUAL rows.
 *
 * `wrapSegments()` is flattened into the window computation: the buffer is
 * expanded to its painted rows first, and `height`, `rowOffset()` and
 * `effectiveHeight()` all count on THAT sequence. Before this the window sliced
 * `$lines` by height and wrapped afterwards, so a soft-wrapped line spilled
 * past the pane — 3x-wrapped content inside a height-5 frame painted 7 rows —
 * and the pan could keep a caret's BUFFER line on screen while the visual row
 * it actually rides was cut off.
 */
final class TextAreaVisualWindowTest extends TestCase
{
    private const REV = "\x1b[7m";
    private const OFF = "\x1b[0m";

    /** One buffer line that wraps to exactly three visual rows at width 20. */
    private const LINE_3X = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** Two buffer lines, three visual rows each: six painted rows in all. */
    private const TWO_LINES_3X = self::LINE_3X . "\n" . 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** A short buffer whose three lines wrap to two visual rows each. */
    private const THREE_LINES_2X = "aaaa\nbbbbbb\ncccc";

    private function area(int $height, int $width, string $value): TextArea
    {
        $t = TextArea::new()->setValue($value)->withWidth($width)->withHeight($height);
        [$t] = $t->focus();
        return $t;
    }

    /**
     * @return list<string>
     */
    private function rows(TextArea $t): array
    {
        return explode("\n", $t->view());
    }

    public function testWrappedFrameAtHeightFivePaintsAtMostFiveRows(): void
    {
        // The seat's named pin: 3x-wrapped content in a height-5 pane paints
        // five rows at most, and the caret is among them.
        $t    = $this->area(5, 20, self::LINE_3X)->setCursor(0, 55);
        $rows = $this->rows($t);
        $this->assertLessThanOrEqual(5, count($rows), 'a wrapped line may not spill past the height window');
        $this->assertCount(5, $rows, 'the three painted rows pad to the budget with two `~` rows');
        $this->assertStringContainsString(self::REV, $t->view(), 'the caret stays painted inside the window');
    }

    public function testSixPaintedRowsNeverOverflowAHeightFiveWindow(): void
    {
        $t    = $this->area(5, 20, self::TWO_LINES_3X);
        $rows = $this->rows($t);
        $this->assertCount(5, $rows, 'two 3x-wrapped lines paint five rows, not the six they are');
        $this->assertSame(1, substr_count(implode('', $rows), self::REV), 'exactly the caret is reverse-video');
    }

    public function testOffsetCountsVisualRowsRatherThanBufferLines(): void
    {
        // Buffer: "aaaa" (2 rows) + "bbbbbb" (2 rows) + "cccc" (2 rows) = 6 rows.
        $t = $this->area(2, 3, self::THREE_LINES_2X);
        $this->assertSame(4, $t->rowOffset(), 'the window sits on visual rows 4..5, not buffer lines 1..2');
        $this->assertCount(2, $this->rows($t));
    }

    public function testEveryCaretPositionStaysInsideThePaintedWindow(): void
    {
        foreach (explode("\n", self::THREE_LINES_2X) as $row => $line) {
            for ($col = 0; $col <= mb_strlen($line, 'UTF-8'); $col++) {
                $t    = $this->area(3, 3, self::THREE_LINES_2X)->setCursor($row, $col);
                $view = $t->view();
                $this->assertLessThanOrEqual(3, count(explode("\n", $view)), "height budget at ($row,$col)");
                $this->assertSame(1, substr_count($view, self::REV), "caret painted at ($row,$col)");
            }
        }
    }

    public function testWindowCutMidLineKeepsTheGutterIndent(): void
    {
        // The window opens on the SECOND piece of a wrapped row: the leading
        // piece is off-screen, yet the continuation row still indents by the
        // prompt width so wrapped columns stay under the text they belong to.
        $t    = $this->area(3, 3, self::THREE_LINES_2X)->withPrompt('> ')->setCursor(2, 4);
        $rows = $this->rows($t);
        $this->assertSame('  bbb', $rows[0], 'continuation row carries the gutter-width indent');
        $this->assertSame('> ccc', $rows[1], 'the next buffer row gets the prompt itself');
        $this->assertSame('  c' . self::REV . ' ' . self::OFF, $rows[2]);
    }

    public function testDynamicHeightBudgetCountsVisualRows(): void
    {
        $t = TextArea::new()->setValue(self::TWO_LINES_3X)->withWidth(20)->withDynamic()->withMaxHeight(4);
        $this->assertSame(4, $t->effectiveHeight(), 'the dynamic budget caps the WRAPPED content height');
        $this->assertLessThanOrEqual(4, count($this->rows($t)));
    }

    public function testUnboundedWindowStillPaintsEveryVisualRow(): void
    {
        // height 0 is no window at all: every painted row ships, offset parked.
        $t = $this->area(0, 20, self::TWO_LINES_3X);
        $this->assertSame(0, $t->rowOffset());
        $this->assertCount(6, $this->rows($t));
    }

    public function testFillerRowsPadTheBudgetInVisualRows(): void
    {
        $t    = $this->area(5, 20, self::LINE_3X)->setCursor(0, 0);
        $rows = $this->rows($t);
        $this->assertCount(5, $rows);
        $this->assertSame(['~', '~'], array_slice($rows, 3), 'a 3-row line leaves 2 filler rows, not 4');
    }

    public function testSelectionSpanSurvivesAWindowCut(): void
    {
        $t = $this->area(2, 3, self::THREE_LINES_2X)->withSelect(1, 2)->setCursor(2, 4);
        $this->assertSame(
            self::REV . 'ccc' . self::OFF . "\n" . self::REV . 'c' . self::OFF . self::REV . ' ' . self::OFF,
            $t->view(),
            'the span tail paints on the row the window cuts in on',
        );
    }
}
