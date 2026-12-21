<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Progress;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Widgets\Progress\AnimatedProgress;
use SugarCraft\Widgets\Progress\Progress;
use SugarCraft\Widgets\Progress\SpringTickMsg;

/**
 * Pins for the 2026-11 review findings on Progress/AnimatedProgress:
 * C2 (site sold Progress::new(ratio) while the factory took no argument —
 * the extra positional was silently ignored, rendering 0%),
 * m1 (NaN percent rendered the FULL bar), C3/M20 (bar runes accepted
 * forged zone sentinels), m2 (the spring cache docblock promised
 * reuse while every copy() silently dropped it), and the 2026-12 review
 * findings 010/011 (private ctor closes the collision-id door; spring
 * knobs validated at ingress instead of at tick time).
 */
final class ProgressReviewPinsTest extends TestCase
{
    public function testFactoryAcceptsTheDocumentedRatio(): void
    {
        $bar = Progress::new(0.42);
        self::assertSame(0.42, $bar->percent);
        self::assertStringContainsString('42%', $bar->view());
    }

    public function testNaNPercentRendersEmptyNotFull(): void
    {
        // The raw min/max ladder left NAN untouched by min(), and the fill
        // comparison then rounded NaN up to the full bar (m1).
        $bar = Progress::new(NAN);
        self::assertSame(0.0, $bar->percent);
        $viaSetter = Progress::new()->withPercent(NAN);
        self::assertSame(0.0, $viaSetter->percent);
    }

    public function testForgedSentinelRuneIsStrippedAtIngress(): void
    {
        // U+E000/U+E001 are the candy-mouse zone sentinels; a rune forged
        // from them would splice fake zones into host frames (C3 family).
        $bar = Progress::new()->withRunes("\u{E000}x\u{E001}", "\u{009B}o");
        self::assertStringNotContainsString("\u{E000}", $bar->fullChar);
        self::assertStringNotContainsString("\u{E001}", $bar->fullChar);
        self::assertStringNotContainsString("\u{E000}", $bar->emptyChar);
        self::assertStringNotContainsString("\u{009B}", $bar->emptyChar);
        self::assertStringContainsString('x', $bar->fullChar);
        self::assertStringContainsString('o', $bar->emptyChar);
    }

    public function testSpringCacheSurvivesAnimationCopies(): void
    {
        $bar = AnimatedProgress::new(40)->withWidth(40);
        [$moving, $cmd] = $bar->setPercentWithCmd(0.5);
        self::assertNotNull($cmd);

        $prop = new \ReflectionProperty(AnimatedProgress::class, 'spring');

        [$tick1, $cmd1] = $moving->update(new SpringTickMsg($moving->id, $moving->epoch));
        $spring1 = $prop->getValue($tick1);
        self::assertIsObject($spring1, 'first tick must have materialised the spring');

        [$tick2] = $tick1->update(new SpringTickMsg($tick1->id, $tick1->epoch));
        self::assertSame($spring1, $prop->getValue($tick2), 'm2: cache rides ordinary copies');

        // A tuning change must drop the cache so getSpring() re-tunes.
        $retuned = $tick2->withFps(30.0);
        self::assertNull($prop->getValue($retuned));
    }

    // ─── sugar-widgets-STEP-06 (2026-12): 010/011 ingress pins ────────

    /**
     * 010: the old public ctor took `?int $id` straight into the same
     * process-global space as ++self::$nextId, so a forged id collided
     * with an auto instance's SpringTickMsg stream. The door is closed:
     * instantiation from outside now throws.
     */
    public function testCtorIsPrivateSoForgedCollisionIdsAreRejected(): void
    {
        $auto = AnimatedProgress::new();
        self::assertTrue(
            (new \ReflectionMethod(AnimatedProgress::class, '__construct'))->isPrivate(),
            'creation must flow only through new()/copy()',
        );
        $this->expectException(\Error::class);
        $this->expectExceptionMessageMatches('/Call to private .*__construct\(\)/');
        new AnimatedProgress(
            progress: $auto->progress, current: 0.0, velocity: 0.0, target: 1.0,
            angularFrequency: 6.0, dampingRatio: 1.0, fps: 60.0, animating: true,
            id: $auto->id,
        );
    }

    /** @return array<string, array{0: float, 1: float}> */
    public static function invalidSpringKnobs(): array
    {
        return [
            'omega NaN'         => [NAN, 1.0],
            'omega INF'         => [INF, 1.0],
            'omega -INF'        => [-INF, 1.0],
            'omega zero'        => [0.0, 1.0],
            'omega negative'    => [-6.0, 1.0],
            'omega below floor' => [1e-12, 1.0],
            'zeta NaN'          => [6.0, NAN],
            'zeta INF'          => [6.0, INF],
            'zeta zero'         => [6.0, 0.0],
            'zeta negative'     => [6.0, -1.0],
            'zeta degenerate'   => [6.0, 1e20],
        ];
    }

    /**
     * 011: NaN/INF (and every value the canonical Spring refuses) must
     * throw at the factory door, not be accepted there and surface later
     * from update() inside the event loop.
     */
    #[DataProvider('invalidSpringKnobs')]
    public function testInvalidSpringKnobsThrowAtFactoryIngress(float $w, float $z): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AnimatedProgress::new(angularFrequency: $w, dampingRatio: $z);
    }

    #[DataProvider('invalidSpringKnobs')]
    public function testInvalidSpringKnobsThrowAtSetterNotAtTickTime(float $w, float $z): void
    {
        // No tick is ever dispatched in this test: the throw happens on
        // the setter's own line, far from the old tick-time failure site.
        $this->expectException(\InvalidArgumentException::class);
        AnimatedProgress::new()->withSpringOptions($w, $z);
    }

    public function testValidUnderdampedKnobsStillPassIngress(): void
    {
        $bar = AnimatedProgress::new(angularFrequency: 10.0, dampingRatio: 0.5)
            ->withSpringOptions(8.0, 0.25);
        self::assertSame(8.0, $bar->angularFrequency);
        self::assertSame(0.25, $bar->dampingRatio);
    }
}
