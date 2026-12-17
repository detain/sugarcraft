<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tui\PermissionModal\PermissionModalGeometry;

/**
 * The permission modal's size policy: content-driven width between a floor of
 * 60 cells and a ceiling of 140 cells or 80% of the pane, never wider than the
 * pane, and the OD-4 height budget.
 */
final class PermissionModalGeometryTest extends TestCase
{
    /**
     * @return iterable<string, array{0: int, 1: int, 2: int}>
     */
    public static function widths(): iterable
    {
        // cols, natural, expected inner
        yield 'tiny pane keeps its whole width less chrome' => [20, 200, 14];
        yield 'narrow pane is still the old ceiling' => [40, 30, 34];
        yield 'the old 66-column edge' => [66, 200, 60];
        yield 'a short question stays at the floor' => [80, 30, 60];
        yield 'long options widen to the pane share at 80' => [80, 200, 64];
        yield 'a natural width inside the range is honored' => [120, 75, 75];
        yield 'long content at 120' => [120, 200, 96];
        yield 'long content at 160' => [160, 200, 128];
        yield 'the ceiling at 250' => [250, 200, 140];
        yield 'prose measure at 250' => [250, 100, 100];
        yield 'a yes/no question at 250 stays compact' => [250, 30, 60];
    }

    #[DataProvider('widths')]
    public function testTheInnerWidthFollowsTheContentBetweenFloorAndCeiling(int $cols, int $natural, int $expected): void
    {
        self::assertSame($expected, PermissionModalGeometry::for($cols, 40, $natural)->inner());
    }

    public function testTheBoxNeverOutgrowsThePaneAndNeverShrinksBelowTheFloorWhereItFits(): void
    {
        foreach ([7, 20, 40, 66, 70, 80, 120, 160, 250] as $cols) {
            foreach ([0, 30, 60, 100, 200, 500] as $natural) {
                $inner = PermissionModalGeometry::for($cols, 40, $natural)->inner();
                self::assertLessThanOrEqual($cols, $inner + PermissionModalGeometry::CHROME_COLS, "cols {$cols}, natural {$natural}");
                self::assertGreaterThanOrEqual(min(PermissionModalGeometry::MIN_INNER, $cols - PermissionModalGeometry::CHROME_COLS), $inner);
                self::assertLessThanOrEqual(PermissionModalGeometry::MAX_INNER, $inner);
            }
        }
    }

    public function testTheRowBudgetLeavesTwoViewportRowsAndTheBoxChrome(): void
    {
        self::assertSame(18, PermissionModalGeometry::for(80, 24, 60)->rowBudget());
        self::assertSame(1, PermissionModalGeometry::for(80, 3, 60)->rowBudget(), 'never below one row');
    }
}
