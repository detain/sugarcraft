<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\DiffOptions;

/**
 * Coercion + immutability pins for the options value object: every `with*()`
 * returns a new instance, negatives clamp at their safe floor, and the
 * defaults reproduce the ported engine exactly.
 */
final class DiffOptionsTest extends TestCase
{
    public function testDefaultsReproduceThePortedEngine(): void
    {
        $options = DiffOptions::new();

        $this->assertSame(3, $options->contextLines);
        $this->assertSame(DiffOptions::DEFAULT_CONTEXT_LINES, $options->contextLines);
        $this->assertSame(250_000, $options->maxLcsCells);
        $this->assertSame(DiffOptions::DEFAULT_MAX_LCS_CELLS, $options->maxLcsCells);
        $this->assertSame(10_000_000, $options->maxMyersCells);
        $this->assertSame(DiffOptions::DEFAULT_MAX_MYERS_CELLS, $options->maxMyersCells);
        $this->assertFalse($options->ignoreWhitespace);
        $this->assertFalse($options->ignoreCase);
        $this->assertFalse($options->noNewlineAnnotation);
        $this->assertFalse($options->devNullOnEmptySide);
        $this->assertSame(0, $options->oldOffset);
        $this->assertSame(0, $options->newOffset);
    }

    public function testOffsetsClampAtZero(): void
    {
        $this->assertSame(0, DiffOptions::new()->withOldOffset(-9)->oldOffset);
        $this->assertSame(0, DiffOptions::new()->withNewOffset(-9)->newOffset);
        $this->assertSame(2, DiffOptions::new()->withOldOffset(2)->oldOffset);
        $this->assertSame(3, DiffOptions::new()->withNewOffset(3)->newOffset);
    }

    public function testContextLinesClampAtZero(): void
    {
        $this->assertSame(0, DiffOptions::new()->withContextLines(-5)->contextLines);
        $this->assertSame(7, DiffOptions::new()->withContextLines(7)->contextLines);
    }

    /**
     * sugar-diff-005 Phase-5 sweep point: a disjoint n-vs-n middle retains
     * (2n+1)(2n+2)/2 frontier cells; the default must keep the measured
     * 2000-vs-2000 probe (8,006,001 cells, 440 MiB) on the exact Myers path
     * and stop the measured 3000-vs-3000 fatal point (18,007,001 cells,
     * 1 GiB exhausted) inside the budget.
     */
    public function testDefaultMyersBudgetSitsBetweenTheMeasuredSweepPoints(): void
    {
        $retained = static fn (int $n): int => ((2 * $n + 1) * (2 * $n + 2)) / 2;

        $this->assertGreaterThanOrEqual(
            $retained(2000),
            DiffOptions::DEFAULT_MAX_MYERS_CELLS,
            'the 2000-vs-2000 sweep point must stay correct-path',
        );
        $this->assertLessThan(
            $retained(3000),
            DiffOptions::DEFAULT_MAX_MYERS_CELLS,
            'the 3000-vs-3000 fatal point must stop and degrade instead',
        );
    }

    public function testMaxMyersCellsClampAtZero(): void
    {
        $this->assertSame(0, DiffOptions::new()->withMaxMyersCells(-1)->maxMyersCells);
        $this->assertSame(0, DiffOptions::new()->withMaxMyersCells(0)->maxMyersCells);
    }

    public function testMaxLcsCellsClampAtZero(): void
    {
        $this->assertSame(0, DiffOptions::new()->withMaxLcsCells(-1)->maxLcsCells);
        // Zero is meaningful, not refused: it forces the fallback block always.
        $this->assertSame(0, DiffOptions::new()->withMaxLcsCells(0)->maxLcsCells);
    }

    public function testFluentSettersReturnNewInstancesAndLeaveReceiverAlone(): void
    {
        $base = DiffOptions::new();
        $wider = $base->withContextLines(9);

        $this->assertNotSame($base, $wider);
        $this->assertSame(3, $base->contextLines, 'receiver unchanged');
        $this->assertSame(9, $wider->contextLines);
        // Untouched fields carry over.
        $this->assertSame(DiffOptions::DEFAULT_MAX_LCS_CELLS, $wider->maxLcsCells);
        $this->assertFalse($wider->ignoreCase);
    }

    public function testEachSetterChangesOnlyItsOwnField(): void
    {
        $base = DiffOptions::new();

        $cases = [
            'withIgnoreWhitespace' => $base->withIgnoreWhitespace(),
            'withIgnoreCase' => $base->withIgnoreCase(),
            'withNoNewlineAnnotation' => $base->withNoNewlineAnnotation(),
            'withDevNullOnEmptySide' => $base->withDevNullOnEmptySide(),
            'withOldOffset' => $base->withOldOffset(2),
            'withNewOffset' => $base->withNewOffset(3),
            'withMaxMyersCells' => $base->withMaxMyersCells(99),
        ];

        foreach ($cases as $name => $option) {
            $this->assertSame(3, $option->contextLines, $name);
            $this->assertSame(250_000, $option->maxLcsCells, $name);
            $this->assertSame($name === 'withMaxMyersCells' ? 99 : 10_000_000, $option->maxMyersCells, $name);
            $this->assertSame($name === 'withIgnoreWhitespace', $option->ignoreWhitespace);
            $this->assertSame($name === 'withIgnoreCase', $option->ignoreCase);
            $this->assertSame($name === 'withNoNewlineAnnotation', $option->noNewlineAnnotation);
            $this->assertSame($name === 'withDevNullOnEmptySide', $option->devNullOnEmptySide);
            $this->assertSame($name === 'withOldOffset' ? 2 : 0, $option->oldOffset);
            $this->assertSame($name === 'withNewOffset' ? 3 : 0, $option->newOffset);
        }
    }

    public function testBoolSettersAcceptExplicitFalseToUndo(): void
    {
        $on = DiffOptions::new()->withIgnoreCase();
        $off = $on->withIgnoreCase(false);

        $this->assertTrue($on->ignoreCase);
        $this->assertFalse($off->ignoreCase);
    }
}
