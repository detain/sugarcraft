<?php

declare(strict_types=1);

namespace SugarCraft\Overlay\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Veil;

/**
 * SO-32 (sugar-overlay-004): the placement-introspection door.
 *
 * The flagship consumer (candy-code/src/Renderer.php) re-implements this
 * library's OWN placement arithmetic in three private helpers —
 * padForOverlay / liftZonesUnderOverlay / restoreLiftedZones — because
 * composite() never told it WHERE it painted, and the overlay overwrites the
 * backdrop's zone markers under it. Any drift in sugar-overlay's
 * splitLines/centering rules silently breaks that consumer's hit-testing.
 *
 * These pins close the leak from the lib side:
 *   - lastCompositeRect() answers the painted rect after a composite(), and
 *   - zoneRects(afterMasking: true) answers the surviving spans of backdrop
 *     zones the overlay clipped.
 *
 * The scenario is the finding's: an overlay composited over a marked
 * backdrop, exercising every clip branch (an un-covered row survives whole; a
 * zone the overlay splits keeps its LEFT span; a zone wholly under it drops;
 * a zone straddling its right edge keeps the right span). The expected
 * geometry is NOT hand-typed here — it is re-derived by a fixture that
 * replicates the consumer's math (the consumer lives out of group, so its
 * helpers cannot be called), then asserted equal to the door. The whole point
 * of the pin is that the door and the consumer agree; if either re-derives
 * differently, the equality reddens.
 */
final class PlacementIntrospectionTest extends TestCase
{
    private const OPEN = "\xEE\x80\x80";
    private const CLOSE = "\xEE\x80\x81";

    /** candy-code Renderer::ZONE_MARKER_PATTERN, verbatim. */
    private const ZONE_MARKER_PATTERN = '/\xEE\x80\x80\/?[A-Za-z0-9._:-]*\xEE\x80\x81/';

    /** Backdrop: 20 columns wide. */
    private const COLS = 20;

    /** candy-code Renderer::stripZoneMarkers(): drop each FULL envelope pair. */
    private function stripMarkers(string $row): string
    {
        return (string) preg_replace(self::ZONE_MARKER_PATTERN, '', $row);
    }

    /**
     * The shared scenario: a 20x5 backdrop carrying four single-row zones,
     * each positioned to land in a different clip branch under a 4x3 overlay
     * centred on the canvas.
     *
     * @return array{0: Veil, 1: Veil, 2: string, 3: string}
     *         [scanned veil, the lineage veil, backdrop, overlay]
     */
    private function scenario(): array
    {
        $veil = Veil::new();

        // ASCII-only content keeps the consumer's Width::string() walk equal
        // to a byte count, so the fixture's arithmetic is transparent; the
        // door is exercised on the same bytes the consumer would see.
        $row0 = $veil->mark('a', 'AAAAAAA') . str_repeat('.', 13);                    // cols 0..6, a row the overlay never reaches
        $row1 = $veil->mark('b', str_repeat('B', 18)) . '..';                         // cols 0..17, the overlay splits it
        $row2 = str_repeat('.', 9) . $veil->mark('c', 'CC') . str_repeat('.', 9);     // cols 9..10, wholly under
        $row3 = str_repeat('.', 10) . $veil->mark('d', 'DDDD') . str_repeat('.', 6);  // cols 10..13, straddles the right edge
        $row4 = str_repeat('.', self::COLS);
        $bg = implode("\n", [$row0, $row1, $row2, $row3, $row4]);

        $overlay = "XXXX\nXXXX\nXXXX"; // 4 wide x 3 tall

        // Register zones from the CLEAN backdrop. Scanning the composited
        // frame would throw a duplicate-id error — the markers the compositor
        // re-stitches carry the same id twice once the overlay splits a zone —
        // which is exactly why the consumer lifts them out first. The door
        // lets a host skip the lift and read the survivors instead.
        $scanned = $veil->scan($bg);
        $scanned->composite($overlay, $bg, Position::CENTER, Position::CENTER);

        return [$scanned, $veil, $bg, $overlay];
    }

    // --- The consumer's math, replicated as the oracle ---------------------

    /** candy-code Renderer::visibleWidestOf() over the marker-stripped rows. */
    private function consumerWidest(array $rows): int
    {
        $widest = 0;
        foreach ($rows as $row) {
            $widest = max($widest, Width::string($this->stripMarkers($row)));
        }

        return $widest;
    }

    /**
     * Replicate the geometry padForOverlay + liftZonesUnderOverlay +
     * restoreLiftedZones hand-compute: the overlay's covered column/row
     * window and each backdrop zone's surviving span.
     *
     * padForOverlay is a no-op here because the scenario's COLS equal the
     * backdrop's widest line, so the shift the consumer would add is zero —
     * exactly the condition under which its helpers and the lib's canvas
     * agree, and the one the finding's scenario pins.
     *
     * @return array{rect: array{x:int,y:int,w:int,h:int}, spans: array<string, ?array{x:int,w:int}>}
     *         spans keyed by id; a null span means the consumer drops the zone.
     */
    private function consumerGeometry(string $backdrop, string $overlay): array
    {
        // liftZonesUnderOverlay: the covered ROW window.
        $rows = explode("\n", $backdrop);
        $count = count($rows);
        if ($count > 0 && $rows[$count - 1] === '') {
            --$count; // Veil::splitLines() drops a trailing empty line
        }
        $height = count(explode("\n", rtrim($overlay, "\n")));
        $top = max(0, Position::CENTER->yOffset($height, $count));
        $rowLo = $top;
        $rowHi = min($count, $top + $height);

        // restoreLiftedZones: the covered COLUMN window.
        $overlayWidth = $this->consumerWidest(explode("\n", $overlay));
        $left = Position::CENTER->xOffset($overlayWidth, $this->consumerWidest($rows));
        $right = $left + $overlayWidth;

        $rect = ['x' => $left, 'y' => $top, 'w' => $overlayWidth, 'h' => $rowHi - $rowLo];

        // Walk each zone's open/close envelope pair (single-row, unnested —
        // the consumer's stated model) and clip its [start, end) span.
        $spans = [];
        foreach ($rows as $rowIndex => $line) {
            if (!str_contains($line, self::OPEN)) {
                continue;
            }
            if (preg_match_all(self::ZONE_MARKER_PATTERN, $line, $found, PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }
            $covered = $rowIndex >= $rowLo && $rowIndex < $rowHi;
            $open = null;
            foreach ($found[0] as [$marker, $offset]) {
                $col = Width::string($this->stripMarkers(substr($line, 0, $offset)));
                if (!str_starts_with($marker, self::OPEN . '/')) {
                    $open = [
                        'id'    => substr($marker, strlen(self::OPEN), strlen($marker) - strlen(self::CLOSE) - strlen(self::OPEN)),
                        'start' => $col,
                    ];
                    continue;
                }
                if ($open === null) {
                    continue;
                }
                $start = $open['start'];
                $end = $col;
                if (!$covered) {
                    $span = ['x' => $start + 1, 'w' => $end - $start]; // an untouched row rides whole
                } elseif ($start < $left) {
                    $end = min($end, $left);
                    $span = $start < $end ? ['x' => $start + 1, 'w' => $end - $start] : null;
                } elseif ($end > $right) {
                    $start = max($start, $right);
                    $span = $start < $end ? ['x' => $start + 1, 'w' => $end - $start] : null;
                } else {
                    $span = null; // wholly under the overlay
                }
                $spans[$open['id']] = $span;
                $open = null;
            }
        }

        return ['rect' => $rect, 'spans' => $spans];
    }

    // --- The pins ----------------------------------------------------------

    public function testLastCompositeRectMatchesTheConsumerPlacement(): void
    {
        [$scanned, , $bg, $overlay] = $this->scenario();
        $expected = $this->consumerGeometry($bg, $overlay);

        $this->assertSame(
            $expected['rect'],
            $scanned->lastCompositeRect(),
            'lastCompositeRect() must equal the rect candy-code hand-derives from CENTER->xOffset/yOffset',
        );
        // And it agrees with the before-the-fact probe on the same inputs.
        $this->assertSame(
            $scanned->coveredCells($overlay, $bg, Position::CENTER, Position::CENTER),
            $scanned->lastCompositeRect(),
            'the after-the-fact door must fold the same rect coveredCells() predicts',
        );
    }

    public function testZoneRectsAfterMaskingMatchesTheConsumerSurvivingSpans(): void
    {
        [$scanned, , $bg, $overlay] = $this->scenario();
        $expected = $this->consumerGeometry($bg, $overlay);

        $masked = [];
        foreach ($scanned->zoneRects(afterMasking: true) as $r) {
            $masked[$r['id']] = ['x' => $r['x'], 'w' => $r['w']];
        }

        // The consumer's surviving spans (dropped zones omitted) == the door.
        $survivors = [];
        foreach ($expected['spans'] as $id => $span) {
            if ($span !== null) {
                $survivors[$id] = $span;
            }
        }
        $this->assertSame($survivors, $masked);
    }

    public function testMaskingExercisesEveryClipBranch(): void
    {
        [$scanned, , $bg, $overlay] = $this->scenario();

        $raw = [];
        foreach ($scanned->zoneRects() as $r) {
            $raw[$r['id']] = $r;
        }
        $masked = [];
        foreach ($scanned->zoneRects(afterMasking: true) as $r) {
            $masked[$r['id']] = $r;
        }

        // a: a row the overlay never reaches — survives byte-identical.
        $this->assertSame($raw['a'], $masked['a'], 'an un-covered row survives whole');
        // b: split by the overlay — keeps its LEFT span (the consumer's rule).
        $this->assertArrayHasKey('b', $masked);
        $this->assertSame(1, $masked['b']['x']);
        $this->assertLessThan($raw['b']['w'], $masked['b']['w'], 'the left span is shorter than the whole zone');
        // c: wholly under the overlay — dropped from the list.
        $this->assertArrayHasKey('c', $raw);
        $this->assertArrayNotHasKey('c', $masked, 'a zone the overlay swallows drops out');
        // d: straddles the overlay's right edge — keeps its RIGHT span.
        $this->assertArrayHasKey('d', $masked);
        $this->assertGreaterThan($raw['d']['x'], $masked['d']['x'], 'the right span starts past the overlay');
        $this->assertSame($raw['d']['x'] + $raw['d']['w'], $masked['d']['x'] + $masked['d']['w'], 'the right span ends where the zone did');
    }

    public function testAfterMaskingDefaultsToTheRawList(): void
    {
        [$scanned,] = $this->scenario();

        $this->assertSame(
            $scanned->zoneRects(),
            $scanned->zoneRects(afterMasking: false),
            'the default arm is byte-for-byte the pre-004 raw list',
        );
    }

    public function testAfterMaskingOnAPristineSessionAnswersTheRawList(): void
    {
        // No composite has painted yet, so there is nothing to clip against:
        // the masked list must fall back to the raw geometry, never null out
        // every zone.
        $veil = Veil::new();
        $scanned = $veil->scan($veil->mark('z', 'ZZZ'));

        $this->assertNull($veil->lastCompositeRect(), 'no rect before the first composite');
        $this->assertSame($scanned->zoneRects(), $scanned->zoneRects(afterMasking: true));
    }

    public function testLastCompositeRectIsClearedByResetPreviousFrame(): void
    {
        [$scanned, $veil] = $this->scenario();
        $this->assertNotNull($scanned->lastCompositeRect());

        $veil->resetPreviousFrame();
        $this->assertNull(
            $scanned->lastCompositeRect(),
            'the session reset clears the remembered rect — lastCompositeRect rides the same session as lastFullFrame()',
        );
    }

    public function testOffCanvasOverlayRemembersANullRect(): void
    {
        // An overlay shoved entirely off the right edge paints no cell, so
        // the door answers null.
        $veil = Veil::new();
        $bg = str_repeat('AAAAA', 4) . "\n" . str_repeat('BBBBB', 4);
        $veil->composite('WWWW', $bg, Position::TOP, Position::RIGHT, 100, 0);

        $this->assertNull($veil->lastCompositeRect(), 'a fully off-canvas overlay paints nothing');
    }
}
