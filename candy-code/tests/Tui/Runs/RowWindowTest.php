<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Runs;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tui\Runs\RowWindow;

final class RowWindowTest extends TestCase
{
    public function testTheSelectedRowIsAlwaysShownAndEveryRowIsCountedOnce(): void
    {
        for ($count = 1; $count <= 14; $count++) {
            for ($lines = 1; $lines <= 10; $lines++) {
                for ($selected = 0; $selected < $count; $selected++) {
                    $window = RowWindow::around($selected, $count, $lines);
                    $case = "row {$selected} of {$count} in {$lines} lines";
                    $this->assertGreaterThanOrEqual($window->from, $selected, $case);
                    $this->assertLessThan($window->from + $window->shown, $selected, $case);
                    $this->assertLessThanOrEqual($count, $window->from + $window->shown, $case);
                    $markers = ($window->above > 0 ? 1 : 0) + ($window->below > 0 ? 1 : 0);
                    $this->assertSame(min($count, $lines), $window->shown + $markers, "{$case}: no line is left empty");
                    if ($lines >= 3) {
                        $this->assertSame($window->from, $window->above, $case);
                        $this->assertSame($count, $window->above + $window->shown + $window->below, $case);
                        $this->assertNotSame(1, $window->above, "{$case}: a line that hides one row could show it");
                    }
                }
            }
        }
    }

    public function testNoRowsAreNone(): void
    {
        $this->assertSame(0, RowWindow::around(0, 0, 5)->shown);
    }
}
