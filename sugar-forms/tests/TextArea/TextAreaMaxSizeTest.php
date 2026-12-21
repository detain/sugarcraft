<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\TextArea;

use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\TextArea\TextArea;

/**
 * sugar-forms-019 (sf-S14) — the max-size API is load-bearing yet was unpinned.
 *
 * `withMaxWidth`/`withMaxHeight` (and their bare aliases) coerce negatives to
 * 0, and 0 is the unlimited sentinel that feeds `resolveHeight()`'s
 * `min($maxHeight, $contentRows)` cap. Before this file neither the coercion
 * nor the capped branch had a pin: dropping the `min()` shipped green. The
 * paint pins count VISUAL rows per the S13 windowing semantics
 * (sugar-forms-021) — a wrapped line spends the budget the way the terminal
 * spends screen rows.
 */
final class TextAreaMaxSizeTest extends TestCase
{
    /** One buffer line that wraps to exactly three visual rows at width 20. */
    private const LINE_3X = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** Two buffer lines, three visual rows each: six painted rows in all. */
    private const TWO_LINES_3X = self::LINE_3X . "\n" . 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /**
     * @return list<string>
     */
    private function rows(TextArea $t): array
    {
        return explode("\n", $t->view());
    }

    public function testWithMaxHeightCoercesNegativeToZero(): void
    {
        $this->assertSame(0, TextArea::new()->withMaxHeight(-5)->maxHeight, 'a negative budget collapses to the unlimited sentinel, never a negative height');
    }

    public function testWithMaxWidthCoercesNegativeToZero(): void
    {
        $this->assertSame(0, TextArea::new()->withMaxWidth(-5)->maxWidth);
    }

    public function testLegacyAliasesCoerceNegativesToZero(): void
    {
        // The bare aliases (maxWidth()/maxHeight()) funnel through the same
        // setters — the coercion must not live in only one of the two doors.
        $t = TextArea::new()->maxHeight(-5)->maxWidth(-7);
        $this->assertSame(0, $t->maxHeight);
        $this->assertSame(0, $t->maxWidth);
    }

    public function testZeroMaxHeightMeansUnlimited(): void
    {
        // maxHeight 0 is the sentinel, not a zero-height window: every visual
        // row of the content ships. width 0 disables wrapping, so the five
        // buffer lines are five visual rows.
        $t = TextArea::new()->withDynamic()->withMaxHeight(0)->setValue("1\n2\n3\n4\n5");
        $this->assertSame(0, $t->maxHeight);
        $this->assertSame(5, $t->effectiveHeight(), '0 = unlimited: the budget tracks the content, not the sentinel');
        $this->assertCount(5, $this->rows($t));
    }

    public function testCappedDynamicPaintsExactlyMaxHeightVisualRows(): void
    {
        // THE mutation-disclose pin: remove the `min()` in resolveHeight()
        // and this reddens — six wrapped visual rows would ship into a
        // four-row budget.
        $t = TextArea::new()->withWidth(20)->withDynamic()->withMaxHeight(4)->setValue(self::TWO_LINES_3X);
        $this->assertSame(4, $t->effectiveHeight());
        $this->assertCount(4, $this->rows($t), 'contentRows > maxHeight paints exactly maxHeight rows');
    }

    public function testCapCountsVisualRowsNotBufferLines(): void
    {
        // S13 semantics: two BUFFER lines are six VISUAL rows at width 20, so
        // a three-row cap clips mid-line — the budget is spent on painted
        // rows, never on the line count.
        $t = TextArea::new()->withWidth(20)->withDynamic()->withMaxHeight(3)->setValue(self::TWO_LINES_3X);
        $this->assertSame(3, $t->effectiveHeight());
        $this->assertCount(3, $this->rows($t));
    }

    public function testCapDoesNotInflateShortContent(): void
    {
        // The other half of the min(): a budget taller than the content
        // tracks the content — dynamic mode pads nothing and caps nothing.
        $t = TextArea::new()->withWidth(20)->withDynamic()->withMaxHeight(5)->setValue("1\n2");
        $this->assertSame(2, $t->effectiveHeight());
        $this->assertCount(2, $this->rows($t));
    }

    public function testMaxSizeSurvivesMutateRebuilds(): void
    {
        // mutate() rebuilds the whole snapshot; maxWidth/maxHeight thread
        // through every later edit — content, width, placeholder and a
        // re-coercion of the cap itself.
        $t = TextArea::new()->withMaxHeight(3)->withMaxWidth(40);
        $t = $t->setValue('hello')->withWidth(20)->withPlaceholder('p');
        $this->assertSame(3, $t->maxHeight, 'the cap survives unrelated mutate() rebuilds');
        $this->assertSame(40, $t->maxWidth);
        $this->assertSame(0, $t->withMaxHeight(-1)->maxHeight, 'the setter coercion is not a one-shot at construction');
    }
}
