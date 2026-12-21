<?php

declare(strict_types=1);

namespace SugarCraft\Spring\Tests\Easing;

use SugarCraft\Spring\Easing\Easing;
use PHPUnit\Framework\TestCase;

final class EasingTest extends TestCase
{
    private const FLOAT_TOLERANCE = 0.0001;

    /**
     * @dataProvider allEasingCasesProvider
     */
    public function testBoundaryConditions(Easing $easing): void
    {
        $resultAt0 = $easing->ease(0.0);
        $resultAt1 = $easing->ease(1.0);

        // Use a wider tolerance for boundary conditions due to floating-point precision
        $this->assertEqualsWithDelta(
            0.0,
            $resultAt0,
            0.01,
            sprintf('%s at t=0 must be near 0', $easing->name)
        );

        $this->assertEqualsWithDelta(
            1.0,
            $resultAt1,
            0.01,
            sprintf('%s at t=1 must be near 1', $easing->name)
        );
    }

    public static function allEasingCasesProvider(): iterable
    {
        foreach (Easing::cases() as $case) {
            yield $case->name => [$case];
        }
    }

    public function testLinearReturnsInputUnchanged(): void
    {
        $linear = Easing::Linear;

        $this->assertSame(0.0, $linear->ease(0.0));
        $this->assertSame(0.25, $linear->ease(0.25));
        $this->assertSame(0.5, $linear->ease(0.5));
        $this->assertSame(0.75, $linear->ease(0.75));
        $this->assertSame(1.0, $linear->ease(1.0));
    }

    public function testQuadraticInBoundaryAndMidpoint(): void
    {
        $easing = Easing::QuadraticIn;

        $this->assertEqualsWithDelta(0.0, $easing->ease(0.0), self::FLOAT_TOLERANCE);
        $this->assertEqualsWithDelta(1.0, $easing->ease(1.0), self::FLOAT_TOLERANCE);
        // t=0.5 → 0.5 * 0.5 = 0.25
        $this->assertEqualsWithDelta(0.25, $easing->ease(0.5), self::FLOAT_TOLERANCE);
    }

    public function testQuadraticOutBoundaryAndMidpoint(): void
    {
        $easing = Easing::QuadraticOut;

        $this->assertEqualsWithDelta(0.0, $easing->ease(0.0), self::FLOAT_TOLERANCE);
        $this->assertEqualsWithDelta(1.0, $easing->ease(1.0), self::FLOAT_TOLERANCE);
        // t=0.5 → 0.5 * (2 - 0.5) = 0.5 * 1.5 = 0.75
        $this->assertEqualsWithDelta(0.75, $easing->ease(0.5), self::FLOAT_TOLERANCE);
    }

    /**
     * Note: QuadraticInOut, CubicInOut, BounceInOut, BackInOut are DESIGNED to equal
     * 0.5 at t=0.5 by definition (symmetric midpoint).
     */
    public function testQuadraticInOutAtMidpoint(): void
    {
        $easing = Easing::QuadraticInOut;
        $this->assertEqualsWithDelta(0.5, $easing->ease(0.5), self::FLOAT_TOLERANCE);
    }

    public function testCubicInOutAtMidpoint(): void
    {
        $easing = Easing::CubicInOut;
        $this->assertEqualsWithDelta(0.5, $easing->ease(0.5), self::FLOAT_TOLERANCE);
    }

    public function testBounceInOutAtMidpoint(): void
    {
        $easing = Easing::BounceInOut;
        $this->assertEqualsWithDelta(0.5, $easing->ease(0.5), self::FLOAT_TOLERANCE);
    }

    public function testBackInOutAtMidpoint(): void
    {
        $easing = Easing::BackInOut;
        $this->assertEqualsWithDelta(0.5, $easing->ease(0.5), self::FLOAT_TOLERANCE);
    }

    /**
     * Note: QuadraticInOut, CubicInOut, BounceInOut, BackInOut are DESIGNED to equal
     * 0.5 at t=0.5 by definition (symmetric midpoint). This test verifies that
     * at least one non-symmetric easing differs from linear at t=0.5.
     */
    public function testSomeEasingTypesDifferFromLinearAtMidpoint(): void
    {
        $linearMidpoint = Easing::Linear->ease(0.5);

        $differingEasings = array_filter(
            Easing::cases(),
            fn(Easing $e) => abs($e->ease(0.5) - $linearMidpoint) > self::FLOAT_TOLERANCE
        );

        $this->assertNotEmpty(
            $differingEasings,
            'At least some easing types must differ from linear at t=0.5'
        );
    }

    public function testQuadraticInIsAccelerating(): void
    {
        $easing = Easing::QuadraticIn;

        // QuadraticIn should be below linear (slow start)
        $this->assertLessThan(
            0.25,
            $easing->ease(0.25),
            'QuadraticIn at t=0.25 should be below linear (0.25)'
        );
    }

    public function testQuadraticOutIsDecelerating(): void
    {
        $easing = Easing::QuadraticOut;

        // QuadraticOut should be above linear (fast start)
        $this->assertGreaterThan(
            0.25,
            $easing->ease(0.25),
            'QuadraticOut at t=0.25 should be above linear (0.25)'
        );
    }

    public function testElasticOutDiffersFromLinear(): void
    {
        $easing = Easing::ElasticOut;

        // ElasticOut should differ from linear at several points
        $this->assertNotEquals(
            0.3,
            $easing->ease(0.3),
            'ElasticOut must not be linear at t=0.3'
        );
        $this->assertNotEquals(
            0.4,
            $easing->ease(0.4),
            'ElasticOut must not be linear at t=0.4'
        );

        // ElasticOut typically exceeds linear in early-mid range
        $resultAt05 = $easing->ease(0.5);
        $this->assertGreaterThan(
            0.45,
            $resultAt05,
            'ElasticOut at t=0.5 should be significantly ahead of 0.45'
        );
    }

    public function testBounceOutCharacteristicBounce(): void
    {
        $easing = Easing::BounceOut;

        // BounceOut should have values > linear at some points (the bounce)
        $bounceAt025 = $easing->ease(0.25);
        $bounceAt05 = $easing->ease(0.5);

        // Verify non-linearity
        $this->assertNotEquals(0.25, $bounceAt025);
        $this->assertNotEquals(0.5, $bounceAt05);

        // BounceOut should progress non-linearly with visible bounce effect
        $this->assertGreaterThan(
            0.2,
            $bounceAt025,
            'BounceOut first bounce should be visible'
        );

        $this->assertGreaterThan(
            0.5,
            $bounceAt05,
            'BounceOut mid-bounce should exceed 0.5'
        );
    }

    public function testBackOutDiffersFromLinear(): void
    {
        $easing = Easing::BackOut;

        // BackOut should differ from linear
        $this->assertNotEquals(0.3, $easing->ease(0.3));
        $this->assertNotEquals(0.4, $easing->ease(0.4));

        // At t=0.3, BackOut should exceed linear value of 0.3
        $this->assertGreaterThan(0.3, $easing->ease(0.3));
    }

    public function testCubicInProducesExpectedValues(): void
    {
        $easing = Easing::CubicIn;

        $this->assertEqualsWithDelta(0.0, $easing->ease(0.0), self::FLOAT_TOLERANCE);
        $this->assertEqualsWithDelta(1.0, $easing->ease(1.0), self::FLOAT_TOLERANCE);
        // t=0.5 → 0.5^3 = 0.125
        $this->assertEqualsWithDelta(0.125, $easing->ease(0.5), self::FLOAT_TOLERANCE);
    }

    public function testCubicOutProducesExpectedValues(): void
    {
        $easing = Easing::CubicOut;

        $this->assertEqualsWithDelta(0.0, $easing->ease(0.0), self::FLOAT_TOLERANCE);
        $this->assertEqualsWithDelta(1.0, $easing->ease(1.0), self::FLOAT_TOLERANCE);
        // t=0.5 → 1 - (1-0.5)^3 = 1 - 0.125 = 0.875
        $this->assertEqualsWithDelta(0.875, $easing->ease(0.5), self::FLOAT_TOLERANCE);
    }

    public function testElasticInProducesExpectedShape(): void
    {
        $easing = Easing::ElasticIn;

        // Canonical formula gives ~-0.0005 at t=0, not exactly 0
        $this->assertLessThan(
            0.001,
            abs($easing->ease(0.0)),
            'ElasticIn at t=0 should be near 0'
        );
        $this->assertEqualsWithDelta(1.0, $easing->ease(1.0), self::FLOAT_TOLERANCE);

        // ElasticIn starts slow and accelerates
        $earlyResult = $easing->ease(0.1);
        $this->assertLessThan(
            0.1,
            $earlyResult,
            'ElasticIn at t=0.1 should be below linear'
        );
    }

    public function testElasticInOutDiffersFromLinear(): void
    {
        $easing = Easing::ElasticInOut;

        $this->assertNotEquals(
            0.25,
            $easing->ease(0.25),
            'ElasticInOut must not be linear at t=0.25'
        );
        $this->assertNotEquals(
            0.75,
            $easing->ease(0.75),
            'ElasticInOut must not be linear at t=0.75'
        );
    }

    public function testBounceInProducesExpectedShape(): void
    {
        $easing = Easing::BounceIn;

        $this->assertEqualsWithDelta(0.0, $easing->ease(0.0), self::FLOAT_TOLERANCE);
        $this->assertEqualsWithDelta(1.0, $easing->ease(1.0), self::FLOAT_TOLERANCE);

        // BounceIn should start slow (entering the bounce)
        $earlyResult = $easing->ease(0.1);
        $this->assertLessThan(
            0.1,
            $earlyResult,
            'BounceIn at t=0.1 should be below linear'
        );
    }

    public function testBackInProducesExpectedShape(): void
    {
        $easing = Easing::BackIn;

        $this->assertEqualsWithDelta(0.0, $easing->ease(0.0), self::FLOAT_TOLERANCE);
        $this->assertEqualsWithDelta(1.0, $easing->ease(1.0), self::FLOAT_TOLERANCE);

        // BackIn shows characteristic overshoot behavior - negative values at start
        $this->assertLessThan(
            0.0,
            $easing->ease(0.3),
            'BackIn at t=0.3 should be negative (overshoot)'
        );
    }

    public function testResultIsAlwaysInValidRange(): void
    {
        // Non-overshooting cases must stay within [0, 1]
        $nonOvershootingEasings = [
            Easing::Linear,
            Easing::QuadraticIn,
            Easing::QuadraticOut,
            Easing::QuadraticInOut,
            Easing::CubicIn,
            Easing::CubicOut,
            Easing::CubicInOut,
            Easing::BounceIn,
            Easing::BounceOut,
            Easing::BounceInOut,
        ];

        foreach ($nonOvershootingEasings as $easing) {
            for ($t = 0.0; $t <= 1.0; $t += 0.1) {
                $result = $easing->ease($t);
                $this->assertGreaterThanOrEqual(
                    0.0,
                    $result,
                    sprintf('%s at t=%s must not be negative', $easing->name, $t)
                );
                $this->assertLessThanOrEqual(
                    1.0,
                    $result,
                    sprintf('%s at t=%s must not exceed 1', $easing->name, $t)
                );
            }
        }
    }

    /**
     * M-E (review 1102): the old spelling `sin(13πt/2)·2^(-10t) + t` dropped
     * the phase shift and added t instead of 1 — an "ease-out" that DIPPED
     * NEGATIVE at t=0.2 (-0.0023) while endpoint pins stayed green. The
     * canonical curve returns 1.125 at t=0.2 and never leaves (0, 1.26]
     * after the start. The previous version of this test asserted the BROKEN
     * dip ("must be negative"); flipping it is the point.
     */
    public function testElasticOutOvershootsAboveOne(): void
    {
        $easing = Easing::ElasticOut;

        $this->assertEqualsWithDelta(
            1.125,
            $easing->ease(0.2),
            1e-9,
            'ElasticOut at t=0.2 must return the canonical 2^(-2)·sin(1.25·2π/3)+1 = 1.125'
        );

        // A rubber-band ease-out rings AROUND 1 — it must never dip back
        // below the start anywhere on the sampled curve (the broken form did).
        for ($t = 0.01; $t <= 1.0; $t += 0.01) {
            $this->assertGreaterThan(
                0.0,
                $easing->ease($t),
                sprintf('ElasticOut must stay positive past t=%s', number_format($t, 2))
            );
        }
    }

    public function testElasticCurveEndpointsAreExact(): void
    {
        // Guards removed the faithful-but-imprecise endpoint residues
        // (ElasticIn(0) = -4.88e-4, BackOut(0) = 1.22e-16).
        $this->assertSame(0.0, Easing::ElasticIn->ease(0.0));
        $this->assertSame(1.0, Easing::ElasticIn->ease(1.0));
        $this->assertSame(0.0, Easing::ElasticOut->ease(0.0));
        $this->assertSame(1.0, Easing::ElasticOut->ease(1.0));
        $this->assertSame(0.0, Easing::ElasticInOut->ease(0.0));
        $this->assertSame(1.0, Easing::ElasticInOut->ease(1.0));
        $this->assertSame(0.0, Easing::BackOut->ease(0.0));
        $this->assertSame(1.0, Easing::BackOut->ease(1.0));
    }

    /**
     * M-F (review 1102): the old angular constant M_PI*2.5 left the two
     * halves of ElasticInOut disagreeing by 0.444 across the t=0.5 frame
     * (left limit 0.2778 vs value 0.7222 — a renderer visibly teleported
     * the object). Continuity requires (2π)/4.5: both halves return 0.5.
     */
    public function testElasticInOutIsContinuousAtMidpoint(): void
    {
        $easing = Easing::ElasticInOut;

        $this->assertEqualsWithDelta(0.5, $easing->ease(0.5), 1e-9);

        $left  = $easing->ease(0.5 - 1e-9);
        $right = $easing->ease(0.5 + 1e-9);
        $this->assertLessThan(
            1e-6,
            abs($left - $right),
            'ElasticInOut must not jump across the half-way frame'
        );
    }

    public function testElasticOutPeaksNearCanonicalAmplitude(): void
    {
        // The reference first peak is ~1.0058 at t≈0.18; the broken form's
        // max was 1.0010 with the oscillation smothered — sampling the band
        // pins the real rubber band, not just the endpoints.
        $peak = 0.0;
        for ($t = 0.15; $t <= 0.25; $t += 0.001) {
            $peak = max($peak, Easing::ElasticOut->ease($t));
        }
        $this->assertGreaterThan(1.12, $peak, 'ElasticOut must overshoot past 1.12');
    }

    public function testBackOvershootsOutsideUnitInterval(): void
    {
        $easing = Easing::BackIn;

        // BackIn produces negative values at t=0.3 (overshoot below 0)
        $this->assertLessThan(
            0.0,
            $easing->ease(0.3),
            'BackIn at t=0.3 must be negative (backward overshoot)'
        );
    }

    public function testAllEasingTypesExist(): void
    {
        $expectedCases = [
            'Linear',
            'QuadraticIn', 'QuadraticOut', 'QuadraticInOut',
            'CubicIn', 'CubicOut', 'CubicInOut',
            'ElasticIn', 'ElasticOut', 'ElasticInOut',
            'BounceIn', 'BounceOut', 'BounceInOut',
            'BackIn', 'BackOut', 'BackInOut',
        ];

        $actualCases = array_map(fn(Easing $e) => $e->name, Easing::cases());

        foreach ($expectedCases as $name) {
            $this->assertContains(
                $name,
                $actualCases,
                sprintf('Easing case %s must exist', $name),
            );
        }
    }

    /**
     * SPR-07 (finding 063): the documented non-finite passthrough contract —
     * Easing.php class docblock and README — says NAN returns NAN for EVERY
     * case, ±INF survives the polynomial curves with the sign their leading
     * terms dictate, and flips to NAN inside the sin-modulated Elastic and
     * Back trig. Until now that prose had zero test coverage (the sibling
     * CubicBezier refusal was pinned; this half of the asymmetry was not).
     * Signs are the measured table, pinned exactly so a formula rewrite that
     * changes a sign is a disclosed contract change, not a silent one.
     *
     * @dataProvider nonFinitePassthroughProvider
     */
    public function testDocumentedNonFinitePassthroughContract(
        Easing $case,
        float $expectedAtPlusInf,
        float $expectedAtMinusInf,
    ): void {
        $this->assertNan($case->ease(NAN), "{$case->name} must return NAN for NAN");

        foreach (['+INF' => $expectedAtPlusInf, '-INF' => $expectedAtMinusInf] as $label => $expected) {
            $actual = $case->ease($label === '+INF' ? INF : -INF);
            if (is_nan($expected)) {
                $this->assertNan($actual, "{$case->name} must flip {$label} to NAN inside its trig");
            } else {
                $this->assertSame($expected, $actual, "{$case->name} must carry {$label} through");
            }
        }
    }

    /** @return array<string, array{Easing, float, float}> */
    public static function nonFinitePassthroughProvider(): array
    {
        return [
            //     case                +INF        -INF
            'Linear'           => [Easing::Linear,           INF,  -INF],
            'QuadraticIn'      => [Easing::QuadraticIn,      INF,   INF],
            'QuadraticOut'     => [Easing::QuadraticOut,    -INF,  -INF],
            'QuadraticInOut'   => [Easing::QuadraticInOut,  -INF,   INF],
            'CubicIn'          => [Easing::CubicIn,          INF,  -INF],
            'CubicOut'         => [Easing::CubicOut,         INF,  -INF],
            'CubicInOut'       => [Easing::CubicInOut,       INF,  -INF],
            'ElasticIn'        => [Easing::ElasticIn,       NAN,   NAN],
            'ElasticOut'       => [Easing::ElasticOut,      NAN,   NAN],
            'ElasticInOut'     => [Easing::ElasticInOut,    NAN,   NAN],
            'BounceIn'         => [Easing::BounceIn,        -INF,  -INF],
            'BounceOut'        => [Easing::BounceOut,        INF,   INF],
            'BounceInOut'      => [Easing::BounceInOut,      INF,  -INF],
            'BackIn'           => [Easing::BackIn,          NAN,   NAN],
            'BackOut'          => [Easing::BackOut,         NAN,   NAN],
            'BackInOut'        => [Easing::BackInOut,       NAN,   NAN],
        ];
    }

    /**
     * The two-side contract lives in one class — pin the CONTRAST directly:
     * the enum flows, the bezier refuses.
     */
    public function testNonFinitePolicyIsTheOppositeOfTheBezierRefusal(): void
    {
        $this->assertNan(Easing::CubicIn->ease(NAN), 'enum must flow NAN through');

        try {
            \SugarCraft\Spring\Easing\CubicBezier::cssEase()->ease(NAN);
            $this->fail('CubicBezier must refuse a non-finite t outright');
        } catch (\InvalidArgumentException $error) {
            $this->assertStringContainsString('t must be finite', $error->getMessage());
        }
    }

    // ─── easeClamped() (SP-10, finding 017) ───────────────────────────────

    /**
     * The seam's two-sided clamp, pinned at both ends of the domain and in
     * the middle for the curves whose behaviour differs on each side:
     * `ease=%s` is what the unclamped sampler answers, `clamped=%s` what
     * easeClamped() must answer. In-clamp legs (out-of-domain t) and
     * out-clamp legs (in-domain t on an overshooting curve) are both here, so
     * either half of the dance going missing reddens named rows.
     *
     * @dataProvider easeClampedPinProvider
     */
    public function testEaseClampedPinsBothSidesOfTheDance(
        Easing $case,
        float $t,
        float $unclamped,
        float $clamped,
    ): void {
        $this->assertSame($unclamped, $case->ease($t), "{$case->name} ease() leg moved");
        $this->assertSame(
            $clamped,
            $case->easeClamped($t),
            sprintf('%s at t=%s must clamp as documented', $case->name, var_export($t, true)),
        );
        $this->assertGreaterThanOrEqual(0.0, $case->easeClamped($t));
        $this->assertLessThanOrEqual(1.0, $case->easeClamped($t));
    }

    /** @return array<string, array{Easing, float, float, float}> */
    public static function easeClampedPinProvider(): array
    {
        //     leg                        case            t      ease()               easeClamped()
        return [
            'CubicIn below domain'    => [Easing::CubicIn,    -0.5, -0.125,                    0.0],
            'CubicIn at zero'         => [Easing::CubicIn,     0.0,  0.0,                     0.0],
            'CubicIn midpoint'        => [Easing::CubicIn,     0.5,  0.125,                   0.125],
            'CubicIn at one'          => [Easing::CubicIn,     1.0,  1.0,                     1.0],
            'CubicIn above domain'    => [Easing::CubicIn,     1.5,  3.375,                   1.0],
            'Linear above domain'     => [Easing::Linear,      1.5,  1.5,                     1.0],
            'Linear below domain'     => [Easing::Linear,     -0.5, -0.5,                    0.0],
            // Overshoot INSIDE the domain: the input clamp alone would leave
            // these values untouched, so they pin the output cap by itself.
            'BackIn dips mid-curve'   => [Easing::BackIn,      0.5,  -0.375,                  0.0],
            'BackOut peaks mid-curve' => [Easing::BackOut,     0.5,  1.375,                   1.0],
            'ElasticIn dips'          => [Easing::ElasticIn,   0.5,  -0.015625000000000045,   0.0],
            'ElasticOut peaks'        => [Easing::ElasticOut,  0.5,  1.015625,                1.0],
            'BackOut below domain'    => [Easing::BackOut,    -0.5, -3.875,                   0.0],
            'ElasticOut below domain' => [Easing::ElasticOut, -0.5,  17.000000000000046,      0.0],
            'BounceIn below domain'   => [Easing::BounceIn,   -0.5, -2.234375,                0.0],
            'BounceOut above domain'  => [Easing::BounceOut,   1.5,  3.234375,                1.0],
            // The cap flattens a swing, it does not re-anchor an endpoint:
            // BackIn's own t=1 float is 0.9999999999999999 and survives.
            'BackIn at one'           => [Easing::BackIn,      1.0,  0.9999999999999999,      0.9999999999999999],
            'BackIn above domain'     => [Easing::BackIn,      1.5,  4.875,                   0.9999999999999999],
        ];
    }

    /**
     * The property the two-sided clamp exists to guarantee: for EVERY case,
     * over a dense grid, easeClamped() never leaves [0, 1]. Mutation-proven
     * shape: dropping the output cap reddens the Elastic and Back legs (the
     * six cases the README counts as leaving the box), dropping the input cap
     * reddens nothing here — which is why the out-of-domain rows above exist.
     */
    public function testEaseClampedKeepsEveryCaseInsideTheUnitInterval(): void
    {
        foreach (Easing::cases() as $case) {
            for ($i = 0; $i <= 1000; $i++) {
                $value = $case->easeClamped($i / 1000.0);
                $this->assertGreaterThanOrEqual(
                    0.0,
                    $value,
                    sprintf('%s at t=%d/1000 must not go below 0', $case->name, $i),
                );
                $this->assertLessThanOrEqual(
                    1.0,
                    $value,
                    sprintf('%s at t=%d/1000 must not go above 1', $case->name, $i),
                );
            }
        }
    }

    /**
     * The cap must cost nothing where there is nothing to cap: for the ten
     * cases that stay inside [0, 1] across the domain, easeClamped() is
     * bit-identical to ease(). A rewrite that rescales instead of clamps
     * (a 0.5·(x+1) shape, say) reddens these legs on the very first frame.
     */
    public function testEaseClampedIsTheIdentityForCasesThatNeverLeaveTheBox(): void
    {
        $inBox = [
            Easing::Linear,
            Easing::QuadraticIn, Easing::QuadraticOut, Easing::QuadraticInOut,
            Easing::CubicIn,     Easing::CubicOut,     Easing::CubicInOut,
            Easing::BounceIn,    Easing::BounceOut,    Easing::BounceInOut,
        ];

        foreach ($inBox as $case) {
            for ($i = 0; $i <= 200; $i++) {
                $t = $i / 200.0;
                $this->assertSame(
                    $case->ease($t),
                    $case->easeClamped($t),
                    sprintf('%s at t=%d/200 must be unchanged by the clamp', $case->name, $i),
                );
            }
        }
    }

    /**
     * Non-finite legs of the clamped door, pinned to the enum's own
     * pass-through polarity (finding 016): NAN answers NAN rather than being
     * clamped to an endpoint — `max(0.0, min(1.0, NAN))` is 1.0 in PHP, so a
     * naive clamp would silently report a finished animation — while ±INF are
     * ordered values beyond the domain and land exactly on ease(1.0) /
     * ease(0.0).
     */
    public function testEaseClampedNonFiniteLegs(): void
    {
        foreach (Easing::cases() as $case) {
            $this->assertNan($case->easeClamped(NAN), "{$case->name} must answer NAN with NAN");
            $this->assertSame($case->ease(1.0), $case->easeClamped(INF), "{$case->name} +INF must land on the far endpoint");
            $this->assertSame($case->ease(0.0), $case->easeClamped(-INF), "{$case->name} -INF must land on the near endpoint");
        }
    }

    /**
     * The seam itself: easeClamped() is declared on the interface (not added
     * to one implementor only), with the same float→float shape as ease(),
     * and both shipped implementors answer through an interface-typed
     * variable — which is the whole point of putting it there.
     */
    public function testEaseClampedIsDeclaredOnTheSeam(): void
    {
        $methods = (new \ReflectionClass(\SugarCraft\Spring\Easing\EasingFunction::class))->getMethods();
        $names   = array_map(static fn (\ReflectionMethod $m): string => $m->getName(), $methods);
        $this->assertContains('easeClamped', $names);

        $clamped = (new \ReflectionClass(\SugarCraft\Spring\Easing\EasingFunction::class))->getMethod('easeClamped');
        $params  = $clamped->getParameters();
        $this->assertCount(1, $params);
        $this->assertSame('t', $params[0]->getName());
        $this->assertSame('float', $params[0]->getType()->getName());
        $this->assertSame('float', $clamped->getReturnType()->getName());

        $curve = Easing::BackOut;
        $this->assertInstanceOf(\SugarCraft\Spring\Easing\EasingFunction::class, $curve);
        $this->assertSame(1.0, $curve->easeClamped(0.5));

        $bezier = new \SugarCraft\Spring\Easing\CubicBezier(0.34, 1.56, 0.64, 1.00);
        $this->assertInstanceOf(\SugarCraft\Spring\Easing\EasingFunction::class, $bezier);
        $this->assertGreaterThan(1.0, $bezier->ease(0.5), 'the raw curve must still overshoot for the cap to mean anything');
        $this->assertSame(1.0, $bezier->easeClamped(0.5));
    }
}
