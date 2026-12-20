<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\LineChart;

use SugarCraft\Charts\Canvas\Graph;
use SugarCraft\Charts\LineChart\TimeSeries;
use PHPUnit\Framework\TestCase;

final class TimeSeriesTest extends TestCase
{
    public function testEmptyRendersEmptyCanvas(): void
    {
        $out = TimeSeries::new([], 10, 4)->view();
        $this->assertSame(4, substr_count($out, "\n") + 1);
    }

    public function testRendersAxesAndTimeLabels(): void
    {
        $base = new \DateTimeImmutable('2026-01-01 12:00:00');
        $points = [];
        for ($i = 0; $i < 5; $i++) {
            $points[] = [$base->modify("+$i hours"), (float) ($i % 3)];
        }
        $out = TimeSeries::new($points, 30, 8)
            ->withXLabelCount(3)
            ->withTimeFormat('H:i')
            ->view();
        // Axis emitted (so '└' should appear).
        $this->assertStringContainsString('└', $out);
        // First and last labels appear.
        $this->assertStringContainsString('12:00', $out);
        $this->assertStringContainsString('16:00', $out);
    }

    public function testPushAppendsSample(): void
    {
        $base = new \DateTimeImmutable('2026-01-01 00:00:00');
        $ts = TimeSeries::new([])
            ->push($base, 1.0)
            ->push($base->modify('+1 minute'), 2.0);
        $this->assertCount(2, $ts->points);
        $this->assertSame(2.0, (float) $ts->points[1][1]);
    }

    public function testWithTimeRangeStoresEndpoints(): void
    {
        $start = new \DateTimeImmutable('2026-01-01 09:00:00');
        $end   = new \DateTimeImmutable('2026-01-01 17:00:00');
        $ts = TimeSeries::new([])->withTimeRange($start, $end);
        [$rs, $re] = $ts->timeRange();
        $this->assertEquals($start, $rs);
        $this->assertEquals($end, $re);
    }

    public function testWithTimeRangeNullClears(): void
    {
        $ts = TimeSeries::new([])
            ->withTimeRange(new \DateTimeImmutable('2026-01-01 09:00:00'), null)
            ->withTimeRange(null, null);
        $this->assertSame([null, null], $ts->timeRange());
    }

    public function testWithTimeRangeFiltersOutOfRangePoints(): void
    {
        $a = new \DateTimeImmutable('2026-01-01 09:00:00');
        $b1 = new \DateTimeImmutable('2026-01-01 11:30:00');
        $b2 = new \DateTimeImmutable('2026-01-01 12:00:00');
        $b3 = new \DateTimeImmutable('2026-01-01 12:30:00');
        $c = new \DateTimeImmutable('2026-01-01 18:00:00');
        $ts = TimeSeries::new([[$a, 1], [$b1, 2], [$b2, 3], [$b3, 4], [$c, 5]], 30, 6)
            ->withTimeFormat('H:i')
            ->withTimeRange(
                new \DateTimeImmutable('2026-01-01 11:00:00'),
                new \DateTimeImmutable('2026-01-01 13:00:00'),
            );
        $out = $ts->view();
        // Range labels span the explicit endpoints, not the data extent.
        $this->assertStringContainsString('11:00', $out);
        $this->assertStringContainsString('13:00', $out);
        // The 09:00 / 18:00 points are filtered out so their labels
        // never appear.
        $this->assertStringNotContainsString('09:00', $out);
        $this->assertStringNotContainsString('18:00', $out);
    }

    // ─── sugar-charts-113 (SC-MM06a): withLineStyle door ───────────────────

    public function testLineStyleDoorRejectsListShape(): void
    {
        // The `list<string>` shape the method once documented died as an
        // undefined-key TypeError inside Graph::drawXYAxis() at render;
        // the door must refuse it at ingestion instead.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Graph::LINE_\* runeset/');
        TimeSeries::new($this->samplePoints(), 30, 6)
            ->withLineStyle(['─', '│', '┌', '┐', '└', '┘']);
    }

    public function testLineStyleAcceptsGraphRoundedPreset(): void
    {
        $out = TimeSeries::new($this->samplePoints(), 30, 6)
            ->withLineStyle(Graph::LINE_ROUNDED)
            ->view();
        // drawXYAxis anchors the frame with the 'bl' corner glyph.
        $this->assertStringContainsString('╰', $out);
        $this->assertStringNotContainsString('└', $out);
    }

    public function testLineStylePartialPresetIsMergedAtTheDoor(): void
    {
        // A partial rune map would leave Graph::drawXYAxis() indexing a
        // missing key; merging against LINE_THIN keeps the corners thin.
        $out = TimeSeries::new($this->samplePoints(), 30, 6)
            ->withLineStyle(['h' => '·'])
            ->view();
        $this->assertStringContainsString('└', $out);
        $this->assertStringContainsString('·', $out);
    }

    public function testLineStyleNullRestoresThinDefault(): void
    {
        $points = $this->samplePoints();
        $this->assertSame(
            TimeSeries::new($points, 30, 6)->view(),
            TimeSeries::new($points, 30, 6)->withLineStyle(Graph::LINE_THICK)->withLineStyle(null)->view(),
        );
    }

    public function testLineStyleAliasSharesTheDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TimeSeries::new($this->samplePoints(), 30, 6)->lineStyle(['─', '│']);
    }

    // ─── sugar-charts-113 (SC-MM06b): sampleAt carried cursor ───────────────

    public function testSampleAtCursorMatchesNaiveLinearScan(): void
    {
        $points = [
            [$a = new \DateTimeImmutable('2026-01-01 00:00:00'), 1],
            [$a->modify('+30 seconds'), 2.5],
            [$a->modify('+30 seconds'), 3],
            [$a->modify('+120 seconds'), -4],
            [$a->modify('+600 seconds'), 7.25],
            [$a->modify('+601 seconds'), 7],
            [$a->modify('+1800 seconds'), 0],
        ];
        $method = new \ReflectionMethod(TimeSeries::class, 'sampleAt');
        $cursor = 1;
        // Monotone column stamps, including instants outside the extent.
        for ($t = $a->getTimestamp() - 10; $t <= $a->getTimestamp() + 1810; $t += 7) {
            $args = [$points, $t, &$cursor];
            $this->assertSame(
                self::naiveSampleAt($points, $t),
                $method->invokeArgs(null, $args),
                "sampleAt diverged from the linear scan at t={$t}",
            );
        }
    }

    public function testUnsortedArrivalRendersLikeItsSortedCopy(): void
    {
        // The O(n) sortedness fast-path must not change output: shuffled
        // arrival renders byte-identically to the sorted list.
        $points = $this->samplePoints();
        $shuffled = [$points[3], $points[0], $points[5], $points[1], $points[6], $points[4], $points[2]];
        $this->assertSame(
            TimeSeries::new($points, 40, 8)->view(),
            TimeSeries::new($shuffled, 40, 8)->view(),
        );
    }

    /**
     * Reference copy of the pre-cursor linear scan (tip of sugar-charts
     * 112 and earlier) for the byte-identity sweep above.
     *
     * @param list<array{0:\DateTimeImmutable,1:int|float}> $points
     */
    private static function naiveSampleAt(array $points, int $t): float
    {
        $first = $points[0];
        if ($t <= $first[0]->getTimestamp()) {
            return (float) $first[1];
        }
        $last = $points[count($points) - 1];
        if ($t >= $last[0]->getTimestamp()) {
            return (float) $last[1];
        }
        $prev = $first;
        for ($i = 1, $n = count($points); $i < $n; $i++) {
            $curTs = $points[$i][0]->getTimestamp();
            if ($curTs >= $t) {
                $prevTs = $prev[0]->getTimestamp();
                if ($curTs === $prevTs) {
                    return (float) $points[$i][1];
                }
                $frac = ($t - $prevTs) / ($curTs - $prevTs);
                return (float) $prev[1] + $frac * ((float) $points[$i][1] - (float) $prev[1]);
            }
            $prev = $points[$i];
        }
        return (float) $last[1];
    }

    /** @return list<array{0:\DateTimeImmutable,1:float}> */
    private function samplePoints(): array
    {
        $base = new \DateTimeImmutable('2026-01-01 12:00:00');
        $points = [];
        for ($i = 0; $i < 7; $i++) {
            $points[] = [$base->modify("+$i hours"), (float) ($i * $i % 5)];
        }
        return $points;
    }
}
