<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\AnimationSchedule;
use SugarCraft\Animation\Frame;

/**
 * sa-S09 (sugar-animation-018): the public AnimationSchedule value object.
 * The schedule maths Player used to own privately — the delay-0 floor, the
 * prefix-sum table, the cycle length, the position-to-frame lookup — is now
 * a public, immutable VO a clock-driven host can mint and read directly.
 * These pins spell each semantic from the GIF delay roster, so the ONE
 * place they live stays the place; PlayerScheduleTest pins the same table
 * against Player's historic outputs frame for frame.
 */
final class AnimationScheduleTest extends TestCase
{
    /** @param list<int> $delaysCs centiseconds, one synthetic frame per entry */
    private function scheduleFrom(array $delaysCs, ?float $fixedFps = null): AnimationSchedule
    {
        $frames = [];
        foreach ($delaysCs as $delay) {
            $frames[] = Frame::new([[0, 0, 0]], $delay);
        }

        return AnimationSchedule::fromFrames($frames, $fixedFps);
    }

    public function testTheTableIsThePrefixSumOfTheFramePeriods(): void
    {
        $schedule = $this->scheduleFrom([25, 50, 25, 100]);

        $this->assertSame([0.0, 0.25, 0.75, 1.0, 2.0], $schedule->cumulative());
        $this->assertSame(2.0, $schedule->cycleSeconds());
        $this->assertSame(4, $schedule->frameCount());
        $this->assertSame(0.5, $schedule->periodAt(1));
    }

    /**
     * The lib's ONE delay-0 policy: Frame documents delay 0 as "no delay
     * specified", and the schedule reads that as the DEFAULT_DELAY_CS
     * floor — every frame keeps a real slot, nothing gets a 0-second hold.
     */
    public function testZeroDelayFramesInheritTheDefaultDelayFloor(): void
    {
        $schedule = $this->scheduleFrom([0, 30, 0]);

        $this->assertSame(AnimationSchedule::DEFAULT_DELAY_CS, 1);
        $this->assertSame(0.01, $schedule->periodAt(0));
        $this->assertSame(0.3, $schedule->periodAt(1));
        $this->assertSame([0.0, 0.01, 0.31, 0.32], $schedule->cumulative());
        $this->assertSame(0.32, $schedule->cycleSeconds(), 'the floored zero-delay frames count in the cycle');
    }

    /**
     * A negative delay is the same "no real slot" hazard as zero; the floor
     * is a max, so it clamps too — the table stays strictly increasing and
     * frameAt()'s binary search stays sound.
     */
    public function testNegativeDelaysClampToTheSameFloor(): void
    {
        $schedule = $this->scheduleFrom([-5, 20]);

        $this->assertSame([0.0, 0.01, 0.21000000000000002], $schedule->cumulative());
    }

    public function testFixedFpsReplacesEveryGifDelayWithOneUniformPeriod(): void
    {
        $schedule = $this->scheduleFrom([25, 50, 25, 100], 10.0);

        $this->assertSame([0.0, 0.1, 0.2, 0.30000000000000004, 0.4], $schedule->cumulative());
        $this->assertSame(0.4, $schedule->cycleSeconds());
        $this->assertSame(0.1, $schedule->periodAt(3), 'the cadence overrides the 100 cs delay');
    }

    public function testFrameAtResolvesEachFrameWindowInclusivelyAtItsStart(): void
    {
        $schedule = $this->scheduleFrom([25, 50, 25, 100]);

        $this->assertSame(0, $schedule->frameAt(0.0));
        $this->assertSame(0, $schedule->frameAt(0.24999));
        $this->assertSame(1, $schedule->frameAt(0.25), 'a position on the boundary belongs to the frame starting there');
        $this->assertSame(1, $schedule->frameAt(0.74));
        $this->assertSame(2, $schedule->frameAt(0.75));
        $this->assertSame(3, $schedule->frameAt(1.5));
    }

    public function testFrameAtWrapsForeverPastTheCycleEnd(): void
    {
        $schedule = $this->scheduleFrom([25, 50, 25, 100]);

        $this->assertSame(0, $schedule->frameAt(2.0), 'the exact cycle end is the next lap at position 0');
        $this->assertSame(1, $schedule->frameAt(2.25));
        $this->assertSame(3, $schedule->frameAt(13.5), 'fmod(13.5, 2.0) = 1.5 lands in the last frame');
    }

    public function testFrameAtRefusesANegativePosition(): void
    {
        $schedule = $this->scheduleFrom([25, 50]);

        $this->expectException(InvalidArgumentException::class);

        $schedule->frameAt(-0.00001);
    }

    public function testFrameAtOnAnEmptyScheduleRefusesLoudly(): void
    {
        $schedule = AnimationSchedule::fromFrames([]);

        $this->assertSame(0, $schedule->frameCount());
        $this->assertSame(0.0, $schedule->cycleSeconds());

        $this->expectException(InvalidArgumentException::class);

        $schedule->frameAt(0.0);
    }

    /**
     * sa-S19's rebuild law, read from the schedule side: the counter moves
     * exactly once per mint — the table is built in the constructor and no
     * read ever rebuilds it.
     */
    public function testEachMintBuildsTheTableOnceAndNoReadRebuildsIt(): void
    {
        $before = AnimationSchedule::buildCount();
        $schedule = $this->scheduleFrom([25, 50, 25, 100]);

        $this->assertSame($before + 1, AnimationSchedule::buildCount());

        $schedule->cumulative();
        $schedule->frameAt(1.0);
        $schedule->cycleSeconds();

        $this->assertSame($before + 1, AnimationSchedule::buildCount(), 'reads never rebuild');
    }
}
