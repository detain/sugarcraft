<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Media;

use SugarCraft\Animation\AnimationSchedule;
use SugarCraft\Animation\GifEncoder;
use SugarCraft\Animation\GifFrame;
use InvalidArgumentException;
use SugarCraft\Dashboard\Tests\Support\MemoProbe;
use SugarCraft\Animation\Frame;
use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Components\Media\AnimationPresenter;
use SugarCraft\Dashboard\Components\Media\GraphicsPresenter;

/**
 * @covers \SugarCraft\Dashboard\Components\Media\AnimationPresenter
 */
final class AnimationPresenterTest extends TestCase
{
    /** A two-cell PNG stub: the decoder's input is GIF, PNG is only a type gate. */
    private const PNG = "\x89PNG\r\n\x1a\n" . 'p';

    public function testNonGifInputIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AnimationPresenter::fromBytes(self::PNG, 2, 2);
    }

    public function testDecodedFramesCycleAndLoopCountAreReported(): void
    {
        $this->requireGd();

        $presenter = AnimationPresenter::fromBytes($this->gifBytes(2, null), 2, 2);

        self::assertSame(2, $presenter->frameCount());
        self::assertNull($presenter->loopPlays(), 'an encoder default loops forever');
        self::assertSame(0.5, $presenter->cycleSeconds());
    }

    public function testFrameAtWalksAccruedDelaysAndWrapsEndlessCycles(): void
    {
        $this->requireGd();

        $presenter = AnimationPresenter::fromBytes($this->gifBytes(2, null), 2, 2);
        $frames = $presenter->frames();

        self::assertSame($frames[0], $presenter->frameAt(0.0));
        self::assertSame($frames[0], $presenter->frameAt(0.19));
        self::assertSame($frames[1], $presenter->frameAt(0.21));
        self::assertSame($frames[1], $presenter->frameAt(0.49));
        self::assertSame($frames[0], $presenter->frameAt(0.5), 'an endless cycle wraps at the boundary');
        self::assertSame($frames[1], $presenter->frameAt(1.3), 'fmod(1.3, 0.5) = 0.3 lands in frame two');
    }

    public function testFrameAtRefusesNegativePlaybackTime(): void
    {
        $this->requireGd();

        $presenter = AnimationPresenter::fromBytes($this->gifBytes(2, null), 2, 2);

        $this->expectException(InvalidArgumentException::class);

        $presenter->frameAt(-0.1);
    }

    public function testFiniteLoopsReportPlaysAndTurnNullPastTheEnd(): void
    {
        $this->requireGd();

        $presenter = AnimationPresenter::fromBytes($this->gifBytes(2, 2), 2, 2);

        self::assertSame(3, $presenter->loopPlays(), 'the measured decoder counts the first play too');
        self::assertNotNull($presenter->frameAt(1.4));
        self::assertNull($presenter->frameAt(1.5), 'a finished animation stops offering frames');
        self::assertNull($presenter->frameAt(10.0));
    }

    public function testRenderAtTransmitsOnePositionThroughTheGraphicsLadder(): void
    {
        $this->requireGd();

        $presenter = AnimationPresenter::fromBytes($this->gifBytes(2, null), 2, 2);

        $output = $presenter->renderAt(0.05, new GraphicsPresenter(GraphicsPresenter::KITTY), 7, 2, 3, 5, 2);

        self::assertStringContainsString("\x1b_Ga=t,f=100,i=7,m=1;\x1b\\", $output);
        self::assertStringContainsString("\x1b_Ga=p,i=7,x=2,y=3,c=5,r=2\x1b\\", $output);

        $payload = '';
        foreach (explode("\x1b_G", $output) as $frameBytes) {
            if (!str_starts_with($frameBytes, 'm=')) {
                continue;
            }

            $payload .= substr($frameBytes, strpos($frameBytes, ';') + 1, -strlen("\x1b\\"));
        }

        self::assertNotSame('', $payload, 'the transmit must carry at least one chunk');
        self::assertSame('image/gif', GraphicsPresenter::sniffMime((string) base64_decode($payload, true)), 'the chunk must carry a re-encoded single-frame GIF');
    }

    public function testRenderAtOnTheSilentProtocolStaysEmpty(): void
    {
        $this->requireGd();

        $presenter = AnimationPresenter::fromBytes($this->gifBytes(2, null), 2, 2);

        self::assertSame('', $presenter->renderAt(0.05, new GraphicsPresenter()));
    }

    // ── Present memoization sweep (findings sugar-dashboard-134, -263) ──────

    public function testRepeatedRenderAtEncodesTheFrameOnce(): void
    {
        $this->requireGd();

        $presenter = AnimationPresenter::fromBytes($this->gifBytes(2, null), 2, 2);
        $graphics = new GraphicsPresenter(GraphicsPresenter::KITTY);

        $encodes = MemoProbe::delta(AnimationPresenter::class, 'frameEncodes', function () use ($presenter, $graphics): void {
            $presenter->renderAt(0.05, $graphics, 7, 2, 3, 5, 2);
            $presenter->renderAt(0.05, $graphics, 7, 2, 3, 5, 2);
            // A different image id is still the same frame payload.
            $presenter->renderAt(0.05, $graphics, 9, 0, 0, 2, 2);
        });

        $this->assertSame(1, $encodes, 'a repaint at one position reuses that frame\'s encoded GIF');

        $next = MemoProbe::delta(AnimationPresenter::class, 'frameEncodes', function () use ($presenter, $graphics): void {
            $presenter->renderAt(0.25, $graphics, 7, 2, 3, 5, 2);
        });
        $this->assertSame(1, $next, 'the second frame is encoded for itself, not served from frame zero');
    }

    public function testEncodedFrameCacheNeverAliasesAcrossFrames(): void
    {
        $this->requireGd();

        // Distinct pixels per frame: gifBytes() paints every frame the same
        // colour, so that roster cannot tell an index-keyed cache from one
        // keyed on the wrong thing. Four solid frames at 0.2 s each.
        $built = [];
        $palette = [0xFF0000, 0x00FF00, 0x0000FF, 0xFFFFFF];
        for ($index = 0; $index < 4; $index++) {
            $color = $palette[$index];
            $built[] = GifFrame::new(2, 2, [$color, $color, $color, $color], 200);
        }
        $presenter = AnimationPresenter::fromBytes(
            GifEncoder::new()->withDifferencing(false)->encode($built),
            2,
            2,
        );
        $graphics = new GraphicsPresenter(GraphicsPresenter::KITTY);

        $positions = [0.0, 0.25, 0.5, 0.75];
        $painted = [];
        foreach ($positions as $at) {
            $painted[] = $presenter->renderAt($at, $graphics, 7, 0, 0, 2, 2);
        }

        $this->assertCount(4, array_unique($painted), 'four distinct frames paint four distinct payloads');

        $this->assertSame(
            $painted[1],
            $presenter->renderAt(0.25, $graphics, 7, 0, 0, 2, 2),
            'a repaint at a position round-trips to that frame\'s own bytes',
        );

        $encodes = MemoProbe::delta(AnimationPresenter::class, 'frameEncodes', function () use ($presenter, $graphics, $positions): void {
            foreach ($positions as $at) {
                $presenter->renderAt($at, $graphics, 7, 0, 0, 2, 2);
            }
        });
        $this->assertSame(0, $encodes, 'a second pass over all four frames encodes nothing new');
    }

    public function testPrefixSumAgreesWithTheDelayWalkItReplaced(): void
    {
        $this->requireGd();

        $presenter = AnimationPresenter::fromBytes($this->gifBytes(3, null), 2, 2);
        $frames = $presenter->frames();

        // The per-lookup walk the sweep removed, spelled out here so the
        // prefix-sum list is pinned against the algorithm it replaced rather
        // than against hand-computed floats. Frame::delay is in centiseconds;
        // since sa-S09 (sugar-animation-018) the delay-0 fallback is the
        // lib's ONE policy — AnimationSchedule::DEFAULT_DELAY_CS — not a
        // presenter-local number.
        $accrued = 0.0;
        $bounds = [];
        foreach ($frames as $frame) {
            $accrued += max($frame->delay, AnimationSchedule::DEFAULT_DELAY_CS) / 100.0;
            $bounds[] = $accrued;
        }
        $cycle = array_sum(array_map(
            static fn (Frame $f): float => max($f->delay, AnimationSchedule::DEFAULT_DELAY_CS) / 100.0,
            $frames,
        ));

        foreach ([0.0, 0.05, 0.19, 0.2, 0.35, 0.5, 0.51, 0.69, 0.7, 0.79, 0.8, 1.3, 2.75, 13.37] as $at) {
            $position = $cycle > 0.0 ? fmod($at, $cycle) : 0.0;
            $expected = count($frames) - 1;
            foreach ($bounds as $index => $end) {
                if ($position < $end) {
                    $expected = $index;
                    break;
                }
            }

            $frame = $presenter->frameAt($at);
            $this->assertNotNull($frame);
            $this->assertSame(
                $expected,
                array_search($frame, $frames, true),
                sprintf('t=%.2fs must land on the frame the delay walk picks', $at),
            );
        }
    }
    private function gifBytes(int $frames, ?int $loops): string
    {
        $built = [];

        for ($index = 0; $index < $frames; $index++) {
            $built[] = GifFrame::new(2, 2, [0xFF0000, 0x00FF00, 0x0000FF, 0xFFFFFF], $index === 0 ? 200 : 300);
        }

        $encoder = GifEncoder::new()->withDifferencing(false);

        if ($loops !== null) {
            $encoder = $encoder->withLoops($loops);
        }

        return $encoder->encode($built);
    }

    private function requireGd(): void
    {
        if (!extension_loaded('gd') || !GifEncoder::isAvailable()) {
            $this->markTestSkipped('GIF encode/decode needs ext-gd for this pin.');
        }
    }
}
