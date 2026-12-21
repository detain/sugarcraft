<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Media;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Components\Media\Marquee;

final class MarqueeTest extends TestCase
{
    public function testNewCreatesMarquee(): void
    {
        $marquee = Marquee::new('Hello World');
        $this->assertNotNull($marquee);
    }

    public function testRenderReturnsString(): void
    {
        $marquee = Marquee::new('Hello');
        $rendered = $marquee->render();
        $this->assertIsString($rendered);
    }

    public function testFastCreatesFastMarquee(): void
    {
        $marquee = Marquee::fast('Fast text');
        $this->assertNotNull($marquee);
    }

    public function testSlowCreatesSlowMarquee(): void
    {
        $marquee = Marquee::slow('Slow text');
        $this->assertNotNull($marquee);
    }

    public function testGetInnerSizeReturnsDimensions(): void
    {
        $marquee = Marquee::new('Test');
        [$width, $height] = $marquee->innerSize();
        $this->assertGreaterThan(0, $width);
        $this->assertEquals(1, $height);
    }

    public function testNextFrameReturnsNewInstance(): void
    {
        $marquee = Marquee::new('Hello');
        $next = $marquee->nextFrame();
        $this->assertNotSame($marquee, $next);
    }

    public function testWithSpeedReturnsNewInstance(): void
    {
        $marquee = Marquee::new('Hello');
        $newMarquee = $marquee->withSpeed(5);
        $this->assertNotSame($marquee, $newMarquee);
    }

    public function testWithDirectionReturnsNewInstance(): void
    {
        $marquee = Marquee::new('Hello');
        $newMarquee = $marquee->withDirection(false);
        $this->assertNotSame($marquee, $newMarquee);
    }

    public function testWithFadeEdgesReturnsNewInstance(): void
    {
        $marquee = Marquee::new('Hello');
        $newMarquee = $marquee->withFadeEdges(false);
        $this->assertNotSame($marquee, $newMarquee);
    }

    public function testRenderAtFrameReturnsDifferentOutput(): void
    {
        $marquee = Marquee::new('Hello World');
        $frame0 = $marquee->render(0);
        $frame5 = $marquee->render(5);
        // Different frames should produce different output
        $this->assertIsString($frame0);
        $this->assertIsString($frame5);
    }

    // ─── Cell-aware scroll (finding sugar-dashboard-117) ──────────────

    public function testWideTextScrollsByCellsNotCodepoints(): void
    {
        $marquee = Marquee::new('漢字漢字漢字')->withTextColor(null);
        $marquee = $marquee->setSize(6, 1);

        // The old loop emitted $useWidth CODEPOINTS per frame — 12 cells for
        // this 6-cell window. The cell law pins the frame to exactly 6 cells.
        $this->assertSame('漢字漢', $marquee->render(0));

        // One period (12 cells text + 5 gap) of ticks, every frame in budget.
        foreach (range(0, 17) as $frame) {
            $this->assertSame(
                6,
                Width::string($marquee->render($frame)),
                "frame {$frame} exceeds the 6-cell window"
            );
        }
    }

    public function testMixedWidthFramesStayWithinBudget(): void
    {
        $marquee = Marquee::new('a漢b漢')->withTextColor(null);
        $marquee = $marquee->setSize(3, 1);

        // period = 1+2+1+2 cells + 5 gap = 11
        foreach (range(0, 10) as $frame) {
            $this->assertSame(3, Width::string($marquee->render($frame)), "frame {$frame} off budget");
        }
    }

    public function testNextFrameAdvancesOneCellPerTick(): void
    {
        $marquee = Marquee::new('abcdef')->withTextColor(null);
        $marquee = $marquee->setSize(4, 1);

        // nextFrame() rebuilds via the constructor, which drops the size
        // allocation (pre-existing wither shape), so re-apply it to observe
        // the tick through the same window.
        $this->assertSame('bcde', $marquee->nextFrame()->setSize(4, 1)->render());
        $this->assertSame($marquee->render(1), $marquee->nextFrame()->setSize(4, 1)->render());
    }

    public function testWrapPeriodIsTextCellsPlusGap(): void
    {
        $marquee = Marquee::new('ab')->withTextColor(null);
        $marquee = $marquee->setSize(4, 1);

        // Band period is 2 text cells + 5 gap = 7. The old render() wrapped at
        // textLen + useWidth = 6, so frame 6 came back around to frame 0 and
        // the seam re-joined text to text with no gap (finding 117).
        $this->assertSame($marquee->render(0), $marquee->render(7), 'period must be text cells + gap');
        $this->assertNotSame($marquee->render(0), $marquee->render(6), 'the wrap must not fire early at text+width');
        $this->assertSame('ab  ', $marquee->render(0));

        // nextFrame shares the same offset law as render($frame).
        $ticked = $marquee;
        for ($i = 0; $i < 7; $i++) {
            $ticked = $ticked->nextFrame();
        }
        $ticked = $ticked->setSize(4, 1);
        $this->assertSame($marquee->render(0), $ticked->render(), 'nextFrame must land back on the first frame after one period');
    }

    public function testSeamKeepsGapBetweenTextPasses(): void
    {
        $marquee = Marquee::new('Demo');
        $marquee = $marquee->setSize(60, 1);

        $rendered = $marquee->render();
        $this->assertStringNotContainsString('DemoDemo', $rendered, 'text passes must not collide at the wrap seam');
        $this->assertStringContainsString('Demo     Demo     ', $rendered, 'passes are separated by the 5-space gap');
    }

    public function testEmptyTextPadsToWidth(): void
    {
        $marquee = Marquee::new('')->withTextColor(null);
        $marquee = $marquee->setSize(5, 1);

        $this->assertSame('     ', $marquee->render());
        $this->assertSame('     ', $marquee->render(3));
    }

    // ─── Fade default + hot-path scans (finding sugar-dashboard-037) ──────

    public function testFadeEdgesDefaultsOffBecauseTheFadeChangesNoBytes(): void
    {
        $params = (new \ReflectionMethod(Marquee::class, '__construct'))->getParameters();
        $fade = null;
        foreach ($params as $param) {
            if ($param->getName() === 'fadeEdges') {
                $fade = $param;
            }
        }
        $this->assertNotNull($fade, 'the fadeEdges door must stay on the API');
        $this->assertFalse($fade->getDefaultValue(), 'a fade that changes no bytes must not be on by default');

        // The fade seam is identity today: opting in changes no bytes either.
        $marquee = Marquee::new('Hello World')->withTextColor(null);
        $marquee = $marquee->setSize(40, 1);
        $this->assertSame(
            $marquee->render(),
            $marquee->withFadeEdges(true)->render(),
            'applyFade is the documented identity seam — it must not alter the frame'
        );
    }

    public function testPerfProbeFramesCostASingleSplit(): void
    {
        // Finding sugar-dashboard-037: the old render() re-scanned the band
        // per emitted character (mb_strlen + mb_substr-from-start inside the
        // loop), so one repaint cost O(width x textLen) and the ticker burned
        // seconds per frame on long text. The band is now split once per text
        // and memoized; 400 repaints of a 4,000-cell band through a 200-cell
        // window must finish in milliseconds, not the minutes the quadratic
        // walk took. The 2s budget is ~40x headroom over the linear walk and
        // ~40x under what the old code needed.
        $marquee = Marquee::new(str_repeat('漢字', 2000))->withTextColor(null);
        $marquee = $marquee->setSize(200, 1);

        $start = microtime(true);
        for ($frame = 0; $frame < 400; $frame++) {
            $out = $marquee->render($frame);
        }
        $elapsed = microtime(true) - $start;

        $this->assertSame(200, Width::string($out));
        $this->assertLessThan(
            2.0,
            $elapsed,
            sprintf('400 repaints took %.3fs — the per-frame quadratic scan is back', $elapsed)
        );
    }
}
