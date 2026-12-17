<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Table\{Column, Row, RowData, Table};

/**
 * Pins for sugar-table-017: the `maxScrollX()` accessor and the clamped
 * `withScrollX()`.
 *
 * The decisive pin is the CROSS-PIN: maxScrollX() must equal the offset a
 * scrollRight() chain reaches and stops on, driven through the imperative
 * stop condition itself — an accessor that merely agrees with its own clamp
 * formula is vacuous if the stop condition disagrees. The width-budget
 * geometries are what keep that pin honest: there the stop condition (the
 * firstFullyShownScrollX() edge) sits strictly below the naive
 * columns-minus-frozen-minus-1 formula, so a maxScrollX() that ignored the
 * budget would miss the walked fixpoint while still satisfying the formula.
 *
 * Negative ingress mirrors withScrollY's coercion polarity (clamp to 0, not
 * throw — README "Numeric Setters: coercion vs throw"); PHP_INT_MAX ingress
 * lands exactly on maxScrollX().
 */
final class TableMaxScrollXTest extends TestCase
{
    /** @param list<int> $widths */
    private function widths(array $widths): Table
    {
        $columns = [];
        foreach ($widths as $i => $w) {
            $columns[] = Column::new("k$i", "L$i", $w);
        }

        return Table::fromColumns($columns)->withRows([
            Row::new(RowData::from(array_fill_keys(array_keys($columns), 'x'))),
        ]);
    }

    private function grid(int $rows, int $cols, int $width = 10): Table
    {
        $columns = [];
        for ($c = 0; $c < $cols; ++$c) {
            $columns[] = Column::new("c$c", "C$c", $width);
        }

        $data = [];
        for ($r = 0; $r < $rows; ++$r) {
            $values = [];
            for ($c = 0; $c < $cols; ++$c) {
                $values["c$c"] = "v$r$c";
            }
            $data[] = Row::new(RowData::from($values));
        }

        return Table::fromColumns($columns)->withRows($data);
    }

    /**
     * Drive the imperative scrollRight() chain to its stop: the offset where
     * a further press is a no-op. Deliberately built only from scrollRight()
     * — never from maxScrollX() — so the cross-pin below is not circular.
     */
    private function scrollRightFixpoint(Table $table): int
    {
        for ($i = 0; $i < 200; ++$i) {
            $next = $table->scrollRight();
            if ($next->scrollX() === $table->scrollX()) {
                return $table->scrollX();
            }
            $table = $next;
        }

        $this->fail('scrollRight() chain never reached a fixpoint');
    }

    /** @return array<string, array{Table, int}> name => [table, expected ceiling] */
    private function geometries(): array
    {
        return [
            'no budget, 5 columns' => [$this->grid(3, 5), 4],
            'no budget, 1 column' => [$this->grid(1, 1), 0],
            'all frozen' => [$this->grid(1, 3)->withFrozenCols([0, 1, 2]), 0],
            'frozen prefix, no budget' => [$this->widths([5, 8, 8, 8])->withFrozenCols([0]), 2],
            'width budget cuts the edge short' => [$this->widths([10, 10, 10, 10])->withMaxTotalWidth(25), 2],
            'tight budget' => [$this->widths([4, 10, 10])->withMaxTotalWidth(6), 2],
            'hidden tail under budget' => [$this->widths([8, 8, 8])->withHiddenCols([2])->withMaxTotalWidth(9), 1],
            'frozen prefix, loose budget' => [$this->widths([3, 9, 9, 9])->withFrozenCols([0])->withMaxTotalWidth(30), 1],
            'frozen prefix, tight budget' => [$this->widths([3, 9, 9, 9])->withFrozenCols([0])->withMaxTotalWidth(10), 2],
        ];
    }

    /**
     * THE CROSS-PIN (acceptance): maxScrollX() matches the right-most legal
     * offset a scrollRight() chain reaches — the stop condition is the
     * single source of truth, not the accessor's own formula.
     */
    public function testMaxScrollXEqualsTheScrollRightChainFixpoint(): void
    {
        foreach ($this->geometries() as $name => [$table, $expected]) {
            $this->assertSame(
                $expected,
                $this->scrollRightFixpoint($table),
                "walked fixpoint differs for $name"
            );
            $this->assertSame(
                $this->scrollRightFixpoint($table),
                $table->maxScrollX(),
                "maxScrollX() must equal the offset the scrollRight() chain stops on ($name)"
            );
        }
    }

    /**
     * Acceptance: withScrollX(PHP_INT_MAX) lands EXACTLY on maxScrollX() —
     * in every geometry, so the clamp is the accessor's ceiling and not a
     * constant.
     */
    public function testMaximalIngressLandsExactlyOnMaxScrollX(): void
    {
        foreach ($this->geometries() as $name => [$table, $expected]) {
            $this->assertSame(
                $table->maxScrollX(),
                $table->withScrollX(\PHP_INT_MAX)->scrollX(),
                "PHP_INT_MAX ingress must land on maxScrollX() ($name)"
            );
            $this->assertSame($expected, $table->withScrollX(\PHP_INT_MAX)->scrollX(), "ceiling figure for $name");
        }
    }

    /** Offsets inside the range pass through untouched — the clamp only bites past the edge. */
    public function testInRangeOffsetsPassThroughUnclamped(): void
    {
        $t = $this->grid(3, 5);
        foreach ([0, 1, 2, 3, 4] as $offset) {
            $this->assertSame($offset, $t->withScrollX($offset)->scrollX(), "in-range offset $offset survives");
        }
        // The ceiling itself round-trips; the first offset past it is the one clamped.
        $this->assertSame(4, $t->withScrollX(5)->scrollX(), 'one past the ceiling clamps onto it');
    }

    /**
     * Negative ingress mirrors withScrollY's polarity: coerce to 0, never
     * throw (README "Numeric Setters: coercion vs throw").
     */
    public function testNegativeIngressMirrorsWithScrollYCoercionPolarity(): void
    {
        $t = $this->grid(3, 5);
        $this->assertSame(0, $t->withScrollX(-5)->scrollX());
        $this->assertSame(0, $t->withScrollX(\PHP_INT_MIN)->scrollX());

        // Same shapes through the vertical setter: 0, not a throw.
        $v = $this->grid(30, 2)->withViewportHeight(5);
        $this->assertSame(0, $v->withScrollY(-5)->scrollY());
        $this->assertSame(0, $v->withScrollY(\PHP_INT_MIN)->scrollY());
    }

    /**
     * The blanking end-state sugar-table-017 cured is unreachable: at the
     * clamped ceiling the LAST scrollable column is the window's first, and
     * the table never renders empty for an out-of-range offset.
     */
    public function testClampedCeilingKeepsTheLastColumnInTheWindow(): void
    {
        $t = $this->widths([5, 8, 8])->withFrozenCols([0]);
        $scrolled = $t->withScrollX(999);
        $this->assertSame($t->maxScrollX(), $scrolled->scrollX());

        $view = (string) \preg_replace('/\e\[[0-9;]*m/', '', $scrolled->view());
        $this->assertStringContainsString('L0', $view, 'frozen column always visible');
        $this->assertStringContainsString('L2', $view, 'the last scrollable column must stay in the window at the ceiling');
        $this->assertNotSame('', $view, 'a clamped offset can never blank the table');
    }

    /** Immutability law: the clamped setter still returns a NEW instance. */
    public function testClampedSetterStillReturnsANewInstance(): void
    {
        $t = $this->grid(3, 5);
        $scrolled = $t->withScrollX(\PHP_INT_MAX);
        $this->assertNotSame($t, $scrolled);
        $this->assertSame(0, $t->scrollX(), 'the receiver is untouched');
        $this->assertSame(4, $scrolled->scrollX());
    }

    /** maxScrollX() reads the geometry of the receiver, not of a scrolled clone. */
    public function testMaxScrollXIsStableAcrossScrolling(): void
    {
        // Five 10-cell columns under a 25-cell budget: from scrollX 3 the
        // window shows columns 3+4 (10+1+10=21 fits), while scrollX 2 still
        // cuts column 4 (32 > 25) — so the walked stop sits at 3.
        $t = $this->grid(3, 5)->withMaxTotalWidth(25);
        $this->assertSame(3, $t->maxScrollX());
        $this->assertSame($this->scrollRightFixpoint($t), $t->maxScrollX(), 'cross-pin on this geometry too');
        $this->assertSame(3, $t->withScrollX(1)->maxScrollX(), 'the ceiling does not move as the window pans');
    }

    /** Empty-column edge: the accessor floors at 0 rather than going negative. */
    public function testEmptyColumnSetReportsZero(): void
    {
        $this->assertSame(0, Table::fromColumns([])->maxScrollX());
        $this->assertSame(0, Table::fromColumns([])->withMaxTotalWidth(10)->maxScrollX());
    }
}
