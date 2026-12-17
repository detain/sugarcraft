<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Plot\Chart\Sparkline;

/**
 * Render-math pins for the Dashboard Sparkline (findings sugar-dashboard-007
 * + sugar-dashboard-043, sugar-dashboard-STEP-07, dated 2026-12-17).
 *
 * Two legs, both byte-exact:
 *
 *  (a) 007 — the BLOCK_CHARS table is indexed BY GLYPH. A UTF-8 string
 *      offset is a BYTE offset, and the eight block elements are 3 bytes
 *      each, so the pre-STEP-64 render emitted lone lead/continuation
 *      bytes ("valid" only to an assertNotSame('') pin — the vacuous
 *      RematerializationTest shape this file replaces at the render-truth
 *      level). Every pin here asserts the exact hex of the row, which no
 *      byte-sliced variant can satisfy.
 *
 *  (b) 043 — render() walks a TRAILING window: the NEWEST $displayWidth
 *      samples of the oldest-first RingBuffer. A buffer longer than the
 *      display width (capacity overflow, or a withWidth()/setSize()
 *      shrink) used to paint the OLDEST samples, so a live view froze on
 *      stale pushes and the "right edge anchored on latest" claim held
 *      only under dim-edge padding. The width=10/5-sample probe pins the
 *      row at 5 DATA cells + 5 blanks — never 10 placeholders.
 *
 * The canonical twin sugar-charts/src/Plot/Chart/Sparkline.php still
 * carries the pre-STEP-64 shape (byte-indexed string const, oldest-first
 * renderToBlocks, dead $count in renderWithDimEdge); its dual-fix row
 * rides the sugar-charts plan (disclosed at the seat, Outside list).
 */
final class SparklineRenderTest extends TestCase
{
    /** UTF-8 lead-byte prefix of every U+2581..U+2588 block element. */
    private const BLOCK_PREFIX = 'e296';

    /**
     * @return list<float>
     */
    private static function ramp(int $n): array
    {
        $values = [];
        for ($i = 1; $i <= $n; $i++) {
            $values[] = (float) ($i * (100 / $n));
        }

        return $values;
    }

    // ═══════════════════════════════════════════════════════════════
    // (a) 007 — glyph-indexed BLOCK_CHARS: byte-exact UTF-8 block runes
    // ═══════════════════════════════════════════════════════════════

    public function testFullGradientRendersTheEightBlockRunesByteExactly(): void
    {
        $rendered = Sparkline::new(8)
            ->pushAll([0.0, 15.0, 30.0, 45.0, 58.0, 72.0, 86.0, 100.0])
            ->render();

        // ▁▂▃▄▅▆▇█ — each cell is the full 3-byte U+258x sequence. A
        // byte-indexed table would emit eight lone bytes (e2/96/8x
        // fragments), which fails both the hex pin and mb_check_encoding.
        self::assertSame(
            self::BLOCK_PREFIX . '81' . self::BLOCK_PREFIX . '82' . self::BLOCK_PREFIX . '83' . self::BLOCK_PREFIX . '84'
            . self::BLOCK_PREFIX . '85' . self::BLOCK_PREFIX . '86' . self::BLOCK_PREFIX . '87' . self::BLOCK_PREFIX . '88',
            bin2hex($rendered)
        );
        self::assertSame('▁▂▃▄▅▆▇█', $rendered);
        self::assertTrue(mb_check_encoding($rendered, 'UTF-8'), 'render emitted invalid UTF-8');
        self::assertSame(24, strlen($rendered), '8 glyphs are 24 bytes, not 8');
    }

    // ═══════════════════════════════════════════════════════════════
    // (b) 043 — trailing window: the NEWEST $width samples, not the oldest
    // ═══════════════════════════════════════════════════════════════

    public function testShrinkBelowBufferCapacityPaintsTheNewestSamples(): void
    {
        $spark = Sparkline::new(10)->pushAll(self::ramp(10));

        // Capacity 10 holds the full ramp; the display width shrank to 4.
        // The window is the newest 4 samples (levels 4,5,6,7): a walk from
        // index 0 would paint '▁▂▃▃' — the frozen-live-view defect.
        $rendered = $spark->withWidth(4)->render();

        self::assertSame(
            self::BLOCK_PREFIX . '85' . self::BLOCK_PREFIX . '86' . self::BLOCK_PREFIX . '87' . self::BLOCK_PREFIX . '88',
            bin2hex($rendered),
            'withWidth shrink must walk the newest $width samples'
        );
        self::assertSame('▅▆▇█', $rendered);
    }

    public function testCapacityOverflowEvictsOldestAndKeepsRightEdgeAnchored(): void
    {
        // Push 12 into a capacity-10 buffer: the two oldest samples are
        // gone at the RingBuffer level; the width-4 window then shows the
        // newest four of what remains.
        $rendered = Sparkline::new(10)->pushAll([5.0, 8.0, ...self::ramp(10)])->withWidth(4)->render();

        self::assertSame('▅▆▇█', $rendered);
        self::assertSame("\xe2\x96\x88", substr($rendered, -3), 'last cell is the latest push');
    }

    public function testWidthTenOverFiveSamplesPaintsFiveDataCellsNotTenPlaceholders(): void
    {
        $rendered = Sparkline::new(10)->pushAll([10.0, 20.0, 30.0, 40.0, 50.0])->render();

        // 5 data runes (levels 0,1,2,2,3) + 5 blanks. The pre-fix
        // strlen-guarded loop painted ZERO data cells here (5 × 3 bytes of
        // DIM_CHAR padding already blew the byte-budget guard) — the
        // seat's probe: "width=10, 5 samples → 5 ░ cells, zero data".
        self::assertSame(
            self::BLOCK_PREFIX . '81' . self::BLOCK_PREFIX . '82' . self::BLOCK_PREFIX . '83' . self::BLOCK_PREFIX . '83' . self::BLOCK_PREFIX . '84'
            . '2020202020',
            bin2hex($rendered)
        );
        self::assertSame('▁▂▃▃▄     ', $rendered);
        self::assertTrue(mb_check_encoding($rendered, 'UTF-8'));

        $dataCells = substr_count(bin2hex(str_replace(' ', '', $rendered)), self::BLOCK_PREFIX);
        self::assertSame(5, $dataCells, 'the 5 pushed samples must all paint');
    }

    public function testRowCellCountEqualsWidthWhenDataFillsIt(): void
    {
        $spark = Sparkline::new(10)->pushAll(self::ramp(10));

        foreach (explode("\n", $spark->render()) as $line) {
            self::assertSame(
                10,
                mb_strlen($line, 'UTF-8'),
                'a full-width render must paint exactly $width cells'
            );
        }

        self::assertSame([10, 1], $spark->innerSize(), 'innerSize agrees with the cell count');
    }

    // ═══════════════════════════════════════════════════════════════
    // Cell-aware dim edge
    // ═══════════════════════════════════════════════════════════════

    public function testDimEdgePadsInCellsToExactlyTheWidth(): void
    {
        $rendered = Sparkline::new(10)
            ->withDimEdge(true)
            ->pushAll([10.0, 20.0, 30.0, 40.0, 50.0])
            ->render();

        // 5 dim cells + 5 data cells = 10 CELLS (15 + 15 = 30 bytes). The
        // old guard compared BYTES to the cell budget, so this row painted
        // zero data.
        self::assertSame('░░░░░▁▂▃▃▄', $rendered);
        self::assertTrue(mb_check_encoding($rendered, 'UTF-8'));
        self::assertSame(10, mb_strlen($rendered, 'UTF-8'));
        self::assertSame(30, strlen($rendered));
    }

    public function testDimEdgeOverAShrunkWindowPadsNothingAndAnchorsLatest(): void
    {
        $rendered = Sparkline::new(10)
            ->pushAll(self::ramp(10))
            ->withWidth(4)
            ->withDimEdge(true)
            ->render();

        // The window already fills the width: padding collapses to zero
        // and the right edge still lands on the newest push.
        self::assertSame('▅▆▇█', $rendered);
        self::assertSame(4, mb_strlen($rendered, 'UTF-8'));
    }
}
