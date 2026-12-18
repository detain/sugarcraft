<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Modal;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Components\Modal\ProgressModal;
use SugarCraft\Dashboard\Foundation\SizedItem;

/**
 * D-70 (finding sugar-dashboard-182 design leg): the progress dialog answers
 * the SizedItem channel and clips its painted row to the allocation.
 *
 * D-71 (finding sugar-dashboard-254): the allocation now DRIVES the bar —
 * wide hosts get a wide bar, narrow hosts keep their percentage instead of
 * losing the tail — `total <= 0` paints an indeterminate readout that cannot
 * be mistaken for 0%, and the allocated height is actually painted.
 */
final class ProgressModalTest extends TestCase
{
    public function testImplementsTheSizedItemContract(): void
    {
        $modal = ProgressModal::new(7, 5);
        $this->assertInstanceOf(SizedItem::class, $modal);
        $natural = $modal->innerSize();
        $this->assertSame(Width::string($modal->render()), $natural[0]);
        $this->assertSame(1, $natural[1], 'a single painted row');
    }

    public function testSetSizeIsHonoredByInnerSize(): void
    {
        $modal = ProgressModal::new(7, 5)->setSize(24, 4);
        $this->assertSame([24, 4], $modal->innerSize());
    }

    public function testRowFitsTheWidthAllocation(): void
    {
        $modal = ProgressModal::new(7, 5, 'label that goes on and on')->setSize(24, 0);
        foreach (explode("\n", $modal->render()) as $line) {
            $this->assertLessThanOrEqual(24, Width::string($line));
        }
    }

    public function testUnallocatedBarPaintsItsNaturalLength(): void
    {
        // The 30-cell bar is now the FIT-MODE default, not the only bar this
        // class can paint: with no allocation it grows to nothing and shrinks
        // to nothing, it simply reports its own size.
        $this->assertSame(
            '[' . str_repeat('█', 15) . str_repeat('░', 15) . '] 50%',
            ProgressModal::new(1, 2)->render(),
        );
        $this->assertSame(36, ProgressModal::new(1, 2)->innerSize()[0]);
    }

    public function testBarGrowsIntoAWideAllocation(): void
    {
        $modal = ProgressModal::new(10, 40)->setSize(60, 1);
        $row = $modal->render();

        $this->assertSame(
            '[' . str_repeat('█', 13) . str_repeat('░', 41) . '] 25%',
            $row,
            'the bar takes every cell the chrome leaves, not a 30-cell stub',
        );
        $this->assertSame(60, Width::string($row), 'the wide allocation is fully used');
        $this->assertSame(54, substr_count($row, '█') + substr_count($row, '░'));
    }

    public function testBarShrinksIntoANarrowAllocationAndKeepsItsReadout(): void
    {
        $modal = ProgressModal::new(10, 40, 'uploading data')->setSize(20, 1);
        $row = $modal->render();

        $this->assertSame('[███░░░░░░░░░░░] 25%', $row);
        $this->assertSame(20, Width::string($row));
        $this->assertStringNotContainsString('uploading', $row, 'the label is dropped before the percentage');
    }

    /**
     * Every allocation the family can be handed paints, fits, and — from the
     * width where the readout can exist at all — still shows the percentage.
     */
    public function testAllocationSweepFitsAndAnnouncesTheRatio(): void
    {
        for ($w = 1; $w <= 60; $w++) {
            $rendered = ProgressModal::new(10, 40, 'mid')->setSize($w, 1)->render();
            foreach (explode("\n", $rendered) as $line) {
                $this->assertLessThanOrEqual($w, Width::string($line), "row overruns the {$w}-cell allocation");
            }
            if ($w >= 7) {
                $this->assertStringContainsString('25%', $rendered, "allocation {$w} lost the readout");
            }
        }
    }

    public function testZeroProgressIsDeterminate(): void
    {
        $row = ProgressModal::new(0, 5)->render();

        $this->assertSame('[' . str_repeat('░', 30) . '] 0%', $row);
        $this->assertStringNotContainsString('--%', $row, 'a real 0% is not the unknown state');
        $this->assertStringNotContainsString('▒', $row);
    }

    public function testNoTotalRendersIndeterminate(): void
    {
        $row = ProgressModal::new(0, 0)->render();

        $this->assertSame('[' . str_repeat('▒', 30) . '] --%', $row);
        $this->assertNotSame(ProgressModal::new(0, 5)->render(), $row, 'unknown is distinguishable from 0%');
    }

    public function testNegativeTotalRendersIndeterminate(): void
    {
        // The old fall-through painted a FULL bar beside a "0%" readout here.
        $row = ProgressModal::new(3, -1)->render();

        $this->assertSame('[' . str_repeat('▒', 30) . '] --%', $row);
        $this->assertStringNotContainsString('█', $row);
    }

    public function testIndeterminateBarTracksItsAllocationToo(): void
    {
        $row = ProgressModal::new(4, 0, 'working')->setSize(24, 1)->render();

        $this->assertSame('[' . str_repeat('▒', 10) . '] --% working', $row);
        $this->assertSame(24, Width::string($row));
    }

    public function testOverTotalStillReportsTheRawRatio(): void
    {
        // D-66 crash leg stays fixed: the bar clamps to its width, the
        // percentage keeps telling the truth about the ratio.
        $row = ProgressModal::new(7, 5)->render();

        $this->assertSame('[' . str_repeat('█', 30) . '] 140%', $row);
        $this->assertSame('[' . str_repeat('░', 30) . '] -60%', ProgressModal::new(-3, 5)->render());
    }

    public function testAllocatedHeightIsPainted(): void
    {
        $modal = ProgressModal::new(10, 40)->setSize(34, 4);
        $lines = explode("\n", $modal->render());

        $this->assertCount(4, $lines, 'the host reserved four rows and gets four');
        $this->assertSame(4, $modal->innerSize()[1]);
        $this->assertStringContainsString('25%', $lines[0], 'the readout keeps the top row');
        $this->assertSame(['', '', ''], array_slice($lines, 1), 'filler hangs below the bar');
    }

    public function testHeightBelowOneIsIgnoredAndPaintsOneRow(): void
    {
        $modal = ProgressModal::new(1, 4)->setSize(34, 0);

        $this->assertSame([34, 1], $modal->innerSize());
        $this->assertCount(1, explode("\n", $modal->render()));
    }
}
