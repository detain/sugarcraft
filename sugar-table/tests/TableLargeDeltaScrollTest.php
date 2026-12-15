<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Table\Column;
use SugarCraft\Table\Row;
use SugarCraft\Table\RowData;
use SugarCraft\Table\ScrollByMsg;
use SugarCraft\Table\ScrollColumnMsg;
use SugarCraft\Table\Table;

/**
 * sugar-table-067: ScrollByMsg/ScrollColumnMsg used to spin one immutable
 * clone per unit (delta=PHP_INT_MAX from an uncapped wheel intent was an
 * effective hang). stepColumns()/stepScrollBy() now take the whole delta in
 * one arithmetic transition — these pins hold the completion under a wall
 * budget AND hold the loop's endpoint: for many geometries (width-capped
 * panning with tight and loose budgets, frozen columns, hidden columns,
 * cursor-following viewports) the one-shot result must equal the fixpoint /
 * repeated-unit walk of the old per-press path.
 */
final class TableLargeDeltaScrollTest extends TestCase
{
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

    /** @param positive-int $times */
    private function panXBySteps(Table $table, int $times, int $unit): Table
    {
        for ($i = 0; $i < $times; ++$i) {
            // The pre-sugar-table-067 loop body, verbatim: one public
            // scrollRight()/scrollLeft() press per unit.
            $table = $unit < 0 ? $table->scrollLeft() : $table->scrollRight();
        }

        return $table;
    }

    private function scrollKeyPress(Table $table, string $key): Table
    {
        return (new \ReflectionMethod($table, 'handleScrollKey'))->invoke($table, $key);
    }

    /** @param positive-int $times */
    private function scrollBySteps(Table $table, int $times, int $unit): Table
    {
        // The pre-sugar-table-067 loop body, verbatim: handleScrollKey() with
        // the matching arrow key, once per unit.
        $key = $unit < 0 ? Table::KEY_ARROW_UP : Table::KEY_ARROW_DOWN;
        for ($i = 0; $i < $times; ++$i) {
            $table = $this->scrollKeyPress($table, $key);
        }

        return $table;
    }

    private function rightPanFixpoint(Table $table): Table
    {
        for ($i = 0; $i < 100; ++$i) {
            $next = $table->scrollRight();
            if ($next->scrollX() === $table->scrollX()) {
                return $table;
            }
            $table = $next;
        }

        $this->fail('right pan never reached a fixpoint');
    }

    private function downScrollFixpoint(Table $table): Table
    {
        for ($i = 0; $i < 500; ++$i) {
            $next = $this->scrollKeyPress($table, Table::KEY_ARROW_DOWN);
            if ($next->scrollY() === $table->scrollY()) {
                return $table;
            }
            $table = $next;
        }

        $this->fail('down scroll never reached a fixpoint');
    }

    public function testHugeDownScrollCompletesInOneTransitionWithinBudget(): void
    {
        $table = $this->grid(200, 2)->withViewportHeight(5)->withSelectedIndex(199);
        $max = $table->maxScrollY();
        $this->assertSame(195, $max);

        $start = \microtime(true);
        $step = $table->step(new ScrollByMsg(\PHP_INT_MAX));
        $elapsed = \microtime(true) - $start;

        $this->assertTrue($step->consumed());
        $this->assertLessThan(1.0, $elapsed, 'a maximal wheel intent must not spin per-row');
        // Cursor at the last row: the follow window may sit exactly at the
        // bottom, so the clamp lands on maxScrollY() itself.
        $this->assertSame($max, $step->table()->scrollY());
        $this->assertSame(
            $this->downScrollFixpoint($table)->scrollY(),
            $step->table()->scrollY(),
            'the one-shot transition must land on the per-press fixpoint'
        );
    }

    public function testHugeUpScrollClampsIntoTheCursorWindow(): void
    {
        $table = $this->grid(200, 2)->withViewportHeight(5)->withSelectedIndex(10);
        $table = $table->withScrollY(10);

        $start = \microtime(true);
        $next = $table->step(new ScrollByMsg(\PHP_INT_MIN))->table();
        $elapsed = \microtime(true) - $start;

        $this->assertLessThan(1.0, $elapsed);
        // Same bound the loop obeys: every per-unit UP step also re-follows
        // the cursor, so the window cannot leave slot 10 below 10 - 5 + 1.
        $this->assertSame(6, $next->scrollY());
    }

    public function testDownScrollFromOutsideTheCursorWindowFoldsTheTransientSteps(): void
    {
        // scrollY 0 sits below the band the cursor at slot 20 carves out; the
        // old loop projected onto the band on its very first unit and then
        // walked inside it, so three units land on 18 — NOT on a one-shot
        // jump of min(25, 0+3) projected once, which would answer 16.
        // Select first (viewport still 0, so the cursor-follow is inert and
        // scrollY stays 0), then open the viewport: withViewportHeight() does
        // not re-follow, so the window genuinely starts outside the cursor
        // band [16, 20] — a public-API-reachable transient state.
        $table = $this->grid(30, 2)->withSelectedIndex(20)->withViewportHeight(5);

        $this->assertSame(0, $table->scrollY());
        $oneShot = $table->step(new ScrollByMsg(3))->table()->scrollY();

        $this->assertSame(
            $this->scrollBySteps($table, 3, 1)->scrollY(),
            $oneShot,
            'the arithmetic step must reproduce the loop transient exactly'
        );
        $this->assertSame(18, $oneShot);
    }

    public function testHugeRightPanStopsAtTheWidthBoundaryInOneTransition(): void
    {
        // 4 x 10 columns under a 25-cell budget: the window fully shows
        // columns from scrollX 2 onward (walk: 3 items overflow at 0 and 1),
        // so the old loop stopped at 2 well before the last column at 3.
        $table = $this->widths([10, 10, 10, 10])->withMaxTotalWidth(25);

        $start = \microtime(true);
        $next = $table->step(new ScrollColumnMsg(\PHP_INT_MAX))->table();
        $elapsed = \microtime(true) - $start;

        $this->assertLessThan(1.0, $elapsed, 'a maximal column pan must not spin per-column');
        $this->assertSame(2, $next->scrollX());
        $this->assertSame(
            $this->rightPanFixpoint($table)->scrollX(),
            $next->scrollX(),
            'the one-shot pan must land on the per-press fixpoint'
        );
    }

    public function testHugeRightPanWithoutWidthBudgetReachesTheLastScrollableColumn(): void
    {
        $table = $this->grid(3, 5);

        $next = $table->step(new ScrollColumnMsg(\PHP_INT_MAX))->table();

        $this->assertSame(4, $next->scrollX());
    }

    public function testHugeLeftPanClampsToZero(): void
    {
        $table = $this->grid(3, 5)->withScrollX(3);

        $next = $table->step(new ScrollColumnMsg(\PHP_INT_MIN))->table();

        // Improvement over the old loop (disclosed): abs(PHP_INT_MIN) is
        // negative, so the previous spin silently no-opped at this exact
        // value. The arithmetic clamp treats it as "pan all the way left".
        $this->assertSame(0, $next->scrollX());
    }

    public function testColumnPanMatchesRepeatedUnitPansAcrossGeometries(): void
    {
        $geometries = [
            'tight budget (pin world)' => [$this->widths([4, 10, 10])->withMaxTotalWidth(6), 2],
            'medium budget' => [$this->widths([10, 10, 10, 10])->withMaxTotalWidth(25), 2],
            'no budget' => [$this->widths([5, 5, 5, 5, 5]), 4],
            'hidden tail' => [$this->widths([8, 8, 8])->withHiddenCols([2])->withMaxTotalWidth(9), 1],
            'frozen prefix, loose' => [$this->widths([3, 9, 9, 9])->withFrozenCols([0])->withMaxTotalWidth(30), 1],
            'frozen prefix, tight' => [$this->widths([3, 9, 9, 9])->withFrozenCols([0])->withMaxTotalWidth(10), 2],
        ];

        foreach ($geometries as $name => [$table, $expectedFixpoint]) {
            $this->assertSame(
                $expectedFixpoint,
                $this->rightPanFixpoint($table)->scrollX(),
                "fixpoint walk differs for $name"
            );

            for ($d = 1; $d <= 24; ++$d) {
                foreach ([0, 1, 3] as $startX) {
                    $base = $table->withScrollX($startX);

                    $oneShot = $base->step(new ScrollColumnMsg($d))->table()->scrollX();
                    $walked = $this->panXBySteps($base, $d, 1)->scrollX();
                    $this->assertSame(
                        $walked,
                        $oneShot,
                        "right pan d=$d startX=$startX differs for $name"
                    );

                    $oneShotLeft = $base->step(new ScrollColumnMsg(-$d))->table()->scrollX();
                    $walkedLeft = $this->panXBySteps($base, $d, -1)->scrollX();
                    $this->assertSame(
                        $walkedLeft,
                        $oneShotLeft,
                        "left pan d=$d startX=$startX differs for $name"
                    );
                }
            }
        }
    }

    public function testScrollByMatchesRepeatedUnitScrollsAcrossGeometries(): void
    {
        $geometries = [
            'cursor below window' => $this->grid(30, 2)->withViewportHeight(5)->withSelectedIndex(20),
            'cursor at top' => $this->grid(30, 2)->withViewportHeight(5)->withSelectedIndex(0),
            'cursor at bottom' => $this->grid(30, 2)->withViewportHeight(5)->withSelectedIndex(29),
            'no viewport' => $this->grid(30, 2),
            'viewport taller than rows' => $this->grid(4, 2)->withViewportHeight(9)->withSelectedIndex(2),
        ];

        foreach ($geometries as $name => $table) {
            for ($d = 1; $d <= 16; ++$d) {
                foreach ([0, 5, 12] as $startY) {
                    $base = $table->withScrollY($startY);

                    $oneShot = $base->step(new ScrollByMsg($d))->table()->scrollY();
                    $walked = $this->scrollBySteps($base, $d, 1)->scrollY();
                    $this->assertSame(
                        $walked,
                        $oneShot,
                        "down scroll d=$d startY=$startY differs for $name"
                    );

                    $oneShotUp = $base->step(new ScrollByMsg(-$d))->table()->scrollY();
                    $walkedUp = $this->scrollBySteps($base, $d, -1)->scrollY();
                    $this->assertSame(
                        $walkedUp,
                        $oneShotUp,
                        "up scroll d=$d startY=$startY differs for $name"
                    );
                }
            }

            // Extreme deltas equal the per-press fixpoint from any start.
            foreach ([0, 5, 12] as $startY) {
                $base = $table->withScrollY($startY);
                $this->assertSame(
                    $this->downScrollFixpoint($base)->scrollY(),
                    $base->step(new ScrollByMsg(\PHP_INT_MAX))->table()->scrollY(),
                    "maximal down scroll differs for $name from startY $startY"
                );
            }
        }
    }

    public function testZeroAndOneDeltasKeepTheirDocumentedShapes(): void
    {
        $table = $this->widths([4, 10, 10])->withMaxTotalWidth(6);

        $zero = $table->step(new ScrollColumnMsg(0));
        $this->assertTrue($zero->consumed());
        $this->assertSame(0, $zero->table()->scrollX());

        $oneDown = $table->step(new ScrollByMsg(1));
        $this->assertTrue($oneDown->consumed());
        $this->assertSame(0, $oneDown->table()->scrollY());
    }
}
