<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Output;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Output\Truncate;
use SugarCraft\Charts\Tests\Support\WellFormedSgr;
use SugarCraft\Core\Util\Width;

/**
 * `Truncate::fit()` is the truncate + padRight pair the label slots need:
 * the slot comes back exactly $width CELLS whatever script the label is
 * written in. `sprintf('%-Ns', mb_substr(...))` — the call it replaces —
 * padded bytes and cut codepoints, which is how one CJK label could widen
 * a whole grid row (seat sugar-charts-STEP-101).
 */
final class TruncateFitTest extends TestCase
{
    public static function provideSlots(): iterable
    {
        yield 'ascii shorter than the slot' => ['US', 2, 'US'];
        yield 'ascii exactly the slot' => ['AB', 2, 'AB'];
        yield 'ascii longer than the slot' => ['ABCD', 3, 'ABC'];
        yield 'cjk cut to whole cells' => ['日本', 2, '日'];
        yield 'cjk cut leaves a pad cell' => ['系列一', 3, '系 '];
        yield 'cjk already the slot' => ['日本', 4, '日本'];
        yield 'empty label is all pad' => ['', 3, '   '];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideSlots')]
    public function testFitReturnsExactlyTheBudgetedCells(string $label, int $slot, string $expected): void
    {
        $fitted = Truncate::fit($label, $slot);

        $this->assertSame($expected, $fitted);
        $this->assertSame($slot, Width::of($fitted), 'a slot is $slot cells wide for every script');
    }

    public function testFitIsPlainCutByDefault(): void
    {
        // A 2-cell slot cannot carry an ellipsis AND a cell of label, so the
        // default marker is none: the label keeps as much of itself as fits.
        $this->assertSame('日', Truncate::fit('日本', 2));
        $this->assertSame('A…', Truncate::fit('ABCD', 2, '…'));
    }

    public function testFitCollapsesWhenThereIsNoRoom(): void
    {
        $this->assertSame('', Truncate::fit('日本', 0));
        $this->assertSame('', Truncate::fit('日本', -3));
    }

    public function testFitHonoursACustomFill(): void
    {
        $this->assertSame('US.', Truncate::fit('US', 3, '', '.'));
    }

    public function testFitNeverDestroysStyleThatAlreadyFits(): void
    {
        $styled = "\x1b[1mAB\x1b[0m";
        $this->assertSame($styled . ' ', Truncate::fit($styled, 3));
    }

    public function testTruncateRightKeepsTheTailStyledAndWhole(): void
    {
        // sugar-charts-004: the old codepoint binary search could start the
        // kept tail inside an escape sequence — orphaned parameter bytes
        // painted as visible text — and Ansi::strip destroyed the style the
        // tail carried. dropAnsi walks cells, so the suffix arrives whole
        // and still colored.
        $styled = "\x1b[38;2;255;100;100mABCDEFGH\x1b[0m";
        $cut = Truncate::truncateRight($styled, 5);

        WellFormedSgr::assert('truncateRight', $cut);
        $this->assertStringStartsWith('…', $cut);
        $this->assertStringContainsString("\x1b[38;2;255;100;100m", $cut, 'the kept tail retains its style');
        $this->assertSame(5, Width::of($cut), 'the slot is exact in cells');
    }

    public function testTruncateRightNeverSplitsASequenceAtAnyBudget(): void
    {
        $text = str_repeat('x', 30) . "\x1b[38;2;1;2;3mtail\x1b[0m";

        foreach ([10, 12, 15, 20, 25, 29, 31, 33, 35] as $budget) {
            WellFormedSgr::assert("truncateRight({$budget})", Truncate::truncateRight($text, $budget));
        }
    }
}
