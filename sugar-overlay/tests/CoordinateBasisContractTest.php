<?php

declare(strict_types=1);

namespace SugarCraft\Overlay\Tests;

use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Veil;
use PHPUnit\Framework\TestCase;

/**
 * SO-26 (sugar-overlay-003/-053): the coordinate-basis contract, measured
 * at the boundary cells rather than read off the docblocks.
 *
 * coveredCells() answers in 0-based PAINT cells (the space composite()'s
 * loop indexes); hit()/isClickOutside()/lastZoneRect()/zoneRects() answer
 * in 1-based sugar-mouse cells. Each family is internally self-consistent
 * — the defect was only that the contract was stated nowhere. These pins
 * hold the two bases AND the +1 bridge between them: a future normalization
 * of either side reddens this file, which is the point.
 */
final class CoordinateBasisContractTest extends TestCase
{
    /** 10 columns × 4 rows of dots. */
    private const BG = "..........\n..........\n..........\n..........";

    /**
     * The shared fixture: a 4-cell marked zone placed at 0-based (1,1), so
     * it paints 0-based columns 1..4 of 0-based row 1 — equivalently 1-based
     * columns 2..5 of 1-based row 2.
     *
     * @return array{0: Veil, 1: array{x: int, y: int, w: int, h: int}, 2: Veil}
     */
    private function placed(): array
    {
        $veil = Veil::new()->withClickOutsideDismiss(true);
        $fg   = $veil->mark('z', 'abcd');
        $rect = $veil->coveredCells($fg, self::BG, Position::TOP, Position::LEFT, 1, 1);
        $frame   = $veil->composite($fg, self::BG, Position::TOP, Position::LEFT, 1, 1);
        $scanned = $veil->scan($frame);

        return [$veil, $rect, $scanned];
    }

    public function testCoveredCellsEmitsZeroBasedPaintCells(): void
    {
        [, $rect,] = $this->placed();

        // 0-based x=1, y=1 — the FIRST paint cell of the placement, not the
        // 1-based (2,2) the zone family reports for the same cells.
        $this->assertSame(['x' => 1, 'y' => 1, 'w' => 4, 'h' => 1], $rect);
    }

    public function testZoneFamilyEmitsOneBasedCellsForTheSamePainting(): void
    {
        [,, $scanned] = $this->placed();

        // Same overlay, +1 on each axis: the zone rect is the 1-based space.
        $this->assertSame(
            [['id' => 'z', 'x' => 2, 'y' => 2, 'w' => 4, 'h' => 1]],
            $scanned->zoneRects(),
        );
        $this->assertSame(['x' => 2, 'y' => 2, 'w' => 4, 'h' => 1], $scanned->lastZoneRect('z'));
    }

    public function testHitBoundariesOfTheCoveredSpan(): void
    {
        [,, $scanned] = $this->placed();

        // 1-based: first cell of the span hits, last cell hits, one-past-last
        // and one-before-first miss — the boundary legs the basis contract
        // must not blur.
        $this->assertSame('z', $scanned->hit(2, 2)?->id, 'first covered cell (0-based col 1)');
        $this->assertSame('z', $scanned->hit(5, 2)?->id, 'last covered cell (0-based col 4)');
        $this->assertNull($scanned->hit(1, 2), 'one before the first covered cell');
        $this->assertNull($scanned->hit(6, 2), 'one past the last covered cell');
        // Row seam: the span is one row tall, so the rows above and below miss.
        $this->assertNull($scanned->hit(2, 1), 'row above the span');
        $this->assertNull($scanned->hit(2, 3), 'row below the span');
    }

    public function testIsClickOutsideAgreesWithHitAtEveryBoundary(): void
    {
        [,, $scanned] = $this->placed();

        $outside = static fn (int $x, int $y): bool => $scanned->isClickOutside(
            new MouseMsg($x, $y, MouseButton::Left, MouseAction::Press),
        );

        // isClickOutside forwards MouseMsg x/y verbatim into hit(), so its
        // verdicts must flip on exactly the cells hit() answers for.
        $this->assertTrue($outside(1, 2), 'one before the span is outside');
        $this->assertFalse($outside(2, 2), 'first covered cell is inside');
        $this->assertFalse($outside(5, 2), 'last covered cell is inside');
        $this->assertTrue($outside(6, 2), 'one past the span is outside');
        $this->assertTrue($outside(1, 1), '0-based (0,0) pasted as-is self-dismisses — the -002 hazard, 1-based (1,1) is outside');
    }

    public function testNaiveSameSpaceComparisonMissesTheZone(): void
    {
        [, $rect, $scanned] = $this->placed();

        // The defect class the contract prevents: feeding coveredCells'
        // 0-based origin to 1-based hit() reads one cell up-left of the
        // true first covered cell — NULL where the zone actually starts.
        $this->assertNull(
            $scanned->hit($rect['x'], $rect['y']),
            'as-returned coveredCells origin must NOT hit the zone',
        );
        // Bridged with +1 on each axis, the same call lands on the zone.
        $this->assertSame(
            'z',
            $scanned->hit($rect['x'] + 1, $rect['y'] + 1)?->id,
            'coveredCells origin + 1 hits the zone',
        );
    }

    public function testBridgedIntersectionLandsOnTheBoundaryZone(): void
    {
        // Seam case: a 2-wide overlay at 0-based column 1 (covers 1..2) and
        // a zone starting at 0-based column 2 (1-based column 3) share
        // exactly one cell. The naive comparison sees no overlap; the +1
        // bridge finds the boundary zone and hit() confirms it.
        $veil = Veil::new();
        $rect = $veil->coveredCells('ab', self::BG, Position::TOP, Position::LEFT, 1, 0);
        $this->assertSame(['x' => 1, 'y' => 0, 'w' => 2, 'h' => 1], $rect);

        $scanned = $veil->scan($veil->composite($veil->mark('z', 'bc'), self::BG, Position::TOP, Position::LEFT, 2, 0));
        $zone    = $scanned->zoneRects()[0];
        $this->assertSame(['id' => 'z', 'x' => 3, 'y' => 1, 'w' => 2, 'h' => 1], $zone);

        // 1-based span of the coverage: [x+1, x+w].
        $covLo = $rect['x'] + 1;
        $covHi = $rect['x'] + $rect['w'];
        $zoneLo = $zone['x'];
        $zoneHi = $zone['x'] + $zone['w'] - 1;
        $this->assertTrue($covLo <= $zoneHi && $zoneLo <= $covHi, 'bridged rects overlap');
        $this->assertLessThan($covHi + 1, $zoneLo, 'overlap is exactly the boundary cell');

        // And the geometry agrees with the hit-test: the shared boundary
        // cell (the coverage's last column = the zone's first) hits, one
        // before the coverage start and one past the zone end miss. The
        // cell just past the coverage seam still hits — the zone overhangs
        // the coverage there — which is exactly why the bridge, not a
        // same-space comparison, is the law.
        $this->assertSame($covHi, $zoneLo, 'the rects meet at exactly one cell');
        $this->assertSame('z', $scanned->hit($zoneLo, 1)?->id);
        $this->assertNull($scanned->hit($covLo - 1, 1), 'one before the coverage start');
        $this->assertNull($scanned->hit($zoneHi + 1, 1), 'one past the zone end');
    }

    public function testCanvasEmptyBranchStaysZeroBased(): void
    {
        // No backdrop: the overlay IS the frame, and the rect reports the
        // 0-based origin — the same value 1-based zone space would call
        // (1,1). Pinned so the basis of this branch cannot drift silently.
        $veil = Veil::new();
        $fg   = $veil->mark('z', 'abcd');

        $this->assertSame(['x' => 0, 'y' => 0, 'w' => 4, 'h' => 1], $veil->coveredCells($fg, '', Position::TOP, Position::LEFT, 0, 0));
    }
}
