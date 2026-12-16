<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Plot\Chart\Sparkline;

/**
 * STEP-64 dead-knob adjudication pins (findings sugar-dashboard-144/145).
 *
 * Every made-live knob gets a behavior pin that reddens if the backing
 * property goes writes-only again, plus the census pin that fails closed on
 * ANY writes-only property of the class. Rulings (disclosed in the class
 * docblock): $sizerHeight/withHeight live (render paints n rows),
 * $showDataPoints/withDataPoints REMOVED (no marker concept for the 8-block
 * inline shape), $fill/withFill live (area fill under the boundary row),
 * withMaxColor/withMinColor NEW and SGR-emitting, innerSize == render width.
 *
 * The byte-truth pins also catch the pre-STEP-64 bug where BLOCK_CHARS was
 * indexed as a UTF-8 STRING by bytes (each "cell" emitted one stray lead or
 * continuation byte, not a rune).
 */
final class SparklineKnobAdjudicationTest extends TestCase
{
    /**
     * @return list<float>
     */
    private static function samples(): array
    {
        return [10.0, 20.0, 30.0, 40.0, 50.0];
    }

    // ═══════════════════════════════════════════════════════════════
    // Census pin: no writes-only property may exist
    // ═══════════════════════════════════════════════════════════════

    public function testNoPropertyOfSparklineIsWritesOnly(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../../src/Plot/Chart/Sparkline.php');
        $properties = (new \ReflectionClass(Sparkline::class))->getProperties();

        // Discriminator: the census must actually see the shipped state.
        self::assertGreaterThanOrEqual(6, count($properties), 'Sparkline property census imploded');

        $writesOnly = [];
        foreach ($properties as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $name = $property->getName();
            // A read is any $this->$name occurrence not directly followed by
            // an assignment (writes are $clone->$name = ... or $this->$name = ...).
            $reads = preg_match_all('/\$this->' . preg_quote($name, '/') . '(?!\s*=[^=])/', $src);
            if ($reads === 0) {
                $writesOnly[] = $name;
            }
        }

        self::assertSame([], $writesOnly, 'writes-only properties on Sparkline: ' . implode(', ', $writesOnly));
    }

    public function testDataPointsKnobWasRemovedNotLeftDead(): void
    {
        $reflection = new \ReflectionClass(Sparkline::class);

        self::assertFalse($reflection->hasProperty('showDataPoints'), '$showDataPoints came back');
        self::assertFalse(method_exists(Sparkline::class, 'withDataPoints'), 'withDataPoints() came back');
    }

    // ═══════════════════════════════════════════════════════════════
    // Byte truth at height 1 (gradient by value visible; valid UTF-8)
    // ═══════════════════════════════════════════════════════════════

    public function testHeightOneRendersTheRealBlockRunesNotStrayUtf8Bytes(): void
    {
        $rendered = Sparkline::new(5)->pushAll(self::samples())->render();

        self::assertTrue(mb_check_encoding($rendered, 'UTF-8'), 'render emitted invalid UTF-8');
        // 5 block runes, 3 bytes each — the byte-indexing bug emitted 5 bytes.
        self::assertSame(15, strlen($rendered));
        self::assertSame('▁▂▃▃▄', $rendered);

        // Full 8-step gradient maps 0..100 onto ▁▂▃▄▅▆▇█.
        self::assertSame(
            '▁▂▃▄▅▆▇█',
            Sparkline::new(8)->pushAll([0.0, 15.0, 30.0, 45.0, 58.0, 72.0, 86.0, 100.0])->render()
        );
    }

    // ═══════════════════════════════════════════════════════════════
    // withHeight / sizerHeight: paints n rows
    // ═══════════════════════════════════════════════════════════════

    public function testWithHeightPaintsNRows(): void
    {
        $spark = Sparkline::new(5)->pushAll(self::samples());
        $tall = $spark->withHeight(3);

        self::assertSame(3, count(explode("\n", $tall->render())), 'withHeight does not move the row count');
        // Levels [0,1,2,2,3] over 3 rows: boundary runes on the bottom two
        // rows, top row uncovered; fill off leaves nothing under the boundary.
        self::assertSame("     \n  ▁▁▄\n▃▆   ", $tall->render());
        self::assertSame([5, 3], $tall->innerSize());
    }

    public function testSetSizeHeightIsHonoredToo(): void
    {
        $sized = Sparkline::new(4)->pushAll(self::samples())->setSize(4, 2);

        // Buffer capacity 4 evicts the 10.0 sample: levels [1,2,2,3] over
        // 2 rows → top row uncovered, bottom row ▄▆▆█.
        self::assertSame("    \n▄▆▆█", $sized->render());
        self::assertSame([4, 2], $sized->innerSize());
    }

    // ═══════════════════════════════════════════════════════════════
    // withFill: fills the rows under the boundary
    // ═══════════════════════════════════════════════════════════════

    public function testWithFillFillsUnderTheBoundaryRow(): void
    {
        $spark = Sparkline::new(5)->pushAll(self::samples())->withHeight(3);

        self::assertSame("     \n  ▁▁▄\n▃▆███", $spark->withFill(true)->render());

        // At height 1 there is no row under the boundary: byte-identical.
        $flat = Sparkline::new(5)->pushAll(self::samples());
        self::assertSame($flat->render(), $flat->withFill(true)->render());
    }

    // ═══════════════════════════════════════════════════════════════
    // Max/min colors: emit SGR or die; stripped bytes are color-invariant
    // ═══════════════════════════════════════════════════════════════

    public function testMaxAndMinColorsEmitSgrAndKeepTheStrippedBytes(): void
    {
        $spark = Sparkline::new(5)->pushAll(self::samples());
        $colored = $spark->withMaxColor(Color::hex('#FF0000'))->withMinColor(Color::hex('#0000FF'));

        $rendered = $colored->render();
        self::assertMatchesRegularExpression('/\x1b\[/', $rendered, 'max/min colors emitted no SGR');

        // One open/reset pair around the min column and one around the max
        // column: 4 escapes, the S63 per-run shape, not per-cell.
        self::assertSame(4, substr_count($rendered, "\x1b["));
        self::assertSame('▁▂▃▃▄', preg_replace('/\x1b\[[0-9;]*m/', '', $rendered));

        // The colorless render stays color-free.
        self::assertStringNotContainsString("\x1b[", $spark->render());
    }

    public function testColorsStillEmitOnEveryPaintedRowWhenFilled(): void
    {
        $colored = Sparkline::new(5)
            ->pushAll(self::samples())
            ->withHeight(3)
            ->withFill(true)
            ->withMaxColor(Color::hex('#FF0000'))
            ->withMinColor(Color::hex('#0000FF'));

        $rendered = $colored->render();

        // The exact escape form is profile-dependent (ColorMode), so the pin
        // is structural: both colors emit, and every colored column keeps
        // its rune — the stripped bytes are the colorless render's.
        self::assertSame(
            "     \n  ▁▁▄\n▃▆███",
            preg_replace('/\x1b\[[0-9;]*m/', '', $rendered)
        );
        $lines = explode("\n", $rendered);
        // Row 1 boundary '▄' is the max column; row 2 carries the min
        // boundary '▃' and the max fill '█': two open/reset pairs on the
        // bottom row, one on the middle row.
        self::assertSame(2, substr_count($lines[1], "\x1b["));
        self::assertSame(4, substr_count($lines[2], "\x1b["));
    }

    // ═══════════════════════════════════════════════════════════════
    // innerSize == render width truth
    // ═══════════════════════════════════════════════════════════════

    public function testInnerSizeMatchesTheStrippedRenderOnEveryShape(): void
    {
        $shapes = [
            'default' => Sparkline::new(5)->pushAll(self::samples()),
            'tall-filled' => Sparkline::new(5)->pushAll(self::samples())->withHeight(3)->withFill(true),
            'dim-edge' => Sparkline::new(5)->pushAll([10.0, 20.0, 30.0])->withDimEdge(true),
            'sized' => Sparkline::new(5)->pushAll(self::samples())->setSize(3, 2),
            'colored' => Sparkline::new(5)->pushAll(self::samples())->withMaxColor(Color::hex('#FF0000')),
        ];

        foreach ($shapes as $name => $spark) {
            [$w, $h] = $spark->innerSize();
            $lines = explode("\n", $spark->render());
            self::assertCount($h, $lines, "{$name}: innerSize height != render rows");
            foreach ($lines as $line) {
                self::assertSame(
                    $w,
                    mb_strlen(preg_replace('/\x1b\[[0-9;]*m/', '', $line), 'UTF-8'),
                    "{$name}: innerSize width != stripped row"
                );
            }
        }
    }

    public function testDimEdgePadsToExactlyTheWidthInRunes(): void
    {
        $rendered = Sparkline::new(5)->pushAll([10.0, 20.0, 30.0])->withDimEdge(true)->render();

        // 2 dim cells + 3 data cells, right-anchored on the newest sample.
        self::assertSame('░░▁▂▃', $rendered);
        self::assertSame([5, 1], Sparkline::new(5)->pushAll([10.0, 20.0, 30.0])->withDimEdge(true)->innerSize());
    }

    public function testEmptyAndZeroWidthStillRenderEmpty(): void
    {
        self::assertSame('', Sparkline::new(5)->render());
        self::assertSame([0, 1], Sparkline::new(5)->innerSize());
        self::assertSame('', Sparkline::new(0)->push(10.0)->render());
        self::assertSame([0, 2], Sparkline::new(0)->push(10.0)->withHeight(2)->innerSize());
    }
}
