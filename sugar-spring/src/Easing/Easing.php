<?php

declare(strict_types=1);

namespace SugarCraft\Spring\Easing;

/**
 * Standard easing functions for animation.
 *
 * Each case applies an easing curve to a normalized time t (0.0 to 1.0).
 *
 * **Palette boundary.** This enum is the ANALYTIC half of the library's
 * easing palette: sixteen closed-form curves (`CubicIn` is literally t³).
 * The solver-backed half lives in {@see CubicBezier} — 26 named presets
 * from the pre-2022 easings.net table plus arbitrary custom `cubic-bezier()`
 * control points. Both kinds satisfy the same {@see EasingFunction} seam,
 * so choosing this enum over the Bezier family caps nothing downstream;
 * curves not named here (Sine, Quart, Quint, Expo, Circ) ship as
 * CubicBezier presets while analytic enum cases for them stay a gated
 * ruling. Same-named members of the two kinds are NOT value-twins: the
 * enum is exact math, the Bezier curve is a table fit.
 *
 * **Reduced motion.** Deliberately ignores REDUCE_MOTION: NOT spring-based,
 * pure functions of time with no target to snap *to* — the gate belongs in
 * the application (mirror of the note on {@see \SugarCraft\Spring\Spring}).
 *
 * @see https://easings.net/ for visual reference
 */
enum Easing implements EasingFunction
{
    case Linear;

    case QuadraticIn;
    case QuadraticOut;
    case QuadraticInOut;

    case CubicIn;
    case CubicOut;
    case CubicInOut;

    case ElasticIn;
    case ElasticOut;
    case ElasticInOut;

    case BounceIn;
    case BounceOut;
    case BounceInOut;

    case BackIn;
    case BackOut;
    case BackInOut;

    /**
     * Apply the easing function to a normalized time value.
     *
     * Designed for $t ∈ [0, 1] — and that is the ONLY promise: neither the
     * input nor the output is rejected or clamped.
     *
     * Why the numbers can leave the unit box: an out-of-range $t simply
     * extrapolates — ease(2.0) returns whatever the formula gives, so
     * callers feeding a progress ratio from host state should clamp
     * upstream. In the other direction, Elastic/Back curves overshoot past
     * 1.0 (and below 0.0 on their anticipation legs) by design — that
     * swing IS the effect.
     *
     * Two edges to respect. (1) Mapping an eased value onto discrete cells
     * (indices, widths) requires your own clamp or rounding gate:
     * `round(ease($t) * 40)` can be a negative cell. (2) Non-finite $t
     * flows through unguarded here: NAN returns NAN for every case, ±INF
     * survives the polynomial curves and flips to NAN inside the
     * Elastic/Back trig — clamp upstream. Contrast
     * {@see CubicBezier::ease()}, which refuses a non-finite t outright.
     *
     * @param float $t Normalized time, designed for [0.0, 1.0]
     * @return float Eased value (may exceed [0, 1] for Elastic/Back curves; intentional overshoot)
     */
    public function ease(float $t): float
    {
        $result = match ($this) {
            self::Linear => $t,

            self::QuadraticIn => $t * $t,
            self::QuadraticOut => $t * (2.0 - $t),
            self::QuadraticInOut => $t < 0.5
                ? 2.0 * $t * $t
                : -1.0 + (4.0 - 2.0 * $t) * $t,

            self::CubicIn => $t * $t * $t,
            self::CubicOut => 1.0 - self::cube(1.0 - $t),
            self::CubicInOut => $t < 0.5
                ? 4.0 * $t * $t * $t
                : 1.0 - self::cube(-2.0 * $t + 2.0) / 2.0,

            self::ElasticIn => $this->elasticIn($t),
            self::ElasticOut => $this->elasticOut($t),
            self::ElasticInOut => $this->elasticInOut($t),

            self::BounceIn => 1.0 - $this->bounceOut(1.0 - $t),
            self::BounceOut => $this->bounceOut($t),
            self::BounceInOut => $t < 0.5
                ? (1.0 - $this->bounceOut(1.0 - 2.0 * $t)) / 2.0
                : (1.0 + $this->bounceOut(2.0 * $t - 1.0)) / 2.0,

            // Back* here follow the sin-modulated family (t³ ∓ sin shaping),
            // NOT Penner's c1 = 1.70158 polynomial. Same overshoot idea,
            // different amplitude curve — documented variance, not a bug.
            // BackOut carries an exact-endpoint guard because sin(π) is
            // 1.2246e-16, not 0, in binary floating point.
            self::BackIn => self::cube($t) - $t * sin($t * M_PI),
            self::BackOut => $t === 0.0 ? 0.0 : 1.0 - self::cube(1.0 - $t) + (1.0 - $t) * sin((1.0 - $t) * M_PI),
            self::BackInOut => $t < 0.5
                ? (self::cube(2.0 * $t) - (2.0 * $t) * sin((2.0 * $t) * M_PI)) / 2.0
                : (1.0 - self::cube(-2.0 * $t + 2.0) + (1.0 - $t) * sin((-2.0 * $t + 2.0) * M_PI)) / 2.0 + 0.5,
        };

        return $result;
    }

    /**
     * {@see EasingFunction::easeClamped()} — the two-sided clamp around
     * {@see ease()}: `t` into [0, 1], sample, result back into [0, 1].
     *
     * Six of the sixteen cases leave the unit interval somewhere inside the
     * domain (Elastic/Back, pinned in EasingTest), so the output cap is doing
     * real work here: `BackOut->ease(0.5)` is 1.375 and
     * `BackOut->easeClamped(0.5)` is 1.0. The input cap is the other half:
     * `CubicIn->ease(1.5)` is 3.375 where `easeClamped(1.5)` is 1.0.
     *
     * NAN is answered with NAN rather than clamped, keeping this case's
     * documented pass-through polarity ({@see EasingFunction::easeClamped()}
     * states why a bare clamp cannot be trusted with it); ±INF is an ordered
     * value beyond the domain and lands on the endpoint, so
     * `easeClamped(INF)` is exactly `ease(1.0)` for every case. The cap
     * flattens a swing, it does not re-anchor an endpoint:
     * `BackIn->easeClamped(1.0)` is the same 0.9999999999999999 `ease()`
     * returns there.
     */
    public function easeClamped(float $t): float
    {
        if (is_nan($t)) {
            return NAN;
        }

        return self::unit($this->ease(self::unit($t)));
    }

    /**
     * Clamp to [0, 1] for an ordered value. Written per implementor because
     * the seam cannot carry it: a PHP interface method has no body, and the
     * two halves of the palette need the same arithmetic behind different
     * non-finite policies.
     */
    private static function unit(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }

    /**
     * x³ by repeated multiplication. The fixed-exponent power calls this
     * replaces (pow(x, 3.0)) routed through the C libm exponentiation path —
     * log/exp work far more expensive than two multiplies, and no more
     * accurate here: the curve pins hold within float deltas either way.
     * The pow(2.0, variable-exponent) sites in the Elastic helpers stay put:
     * those exponents are not integers and have no multiplication form.
     */
    private static function cube(float $x): float
    {
        return $x * $x * $x;
    }

    /**
     * ElasticIn — canonical Penner/easings.net form `-(2^(10t-10)) ·
     * sin((10t - 10.75) · (2π/3))`. The raw formula returns -4.88e-4 at
     * t = 0 (sin of a huge negative phase, not zero), so the exact endpoints
     * are guarded.
     */
    private function elasticIn(float $t): float
    {
        if ($t === 0.0) {
            return 0.0;
        }
        if ($t === 1.0) {
            return 1.0;
        }
        return -pow(2.0, 10.0 * $t - 10.0) * sin((10.0 * $t - 10.75) * ((2.0 * M_PI) / 3.0));
    }

    /**
     * ElasticOut — canonical form `2^(-10t) · sin((10t - 0.75) · (2π/3)) + 1`.
     *
     * The previous spelling `sin(13πt/2) · 2^(-10t) + t` dropped the phase
     * shift and added t instead of 1: it collapsed the rubber-band overshoot
     * to a near-monotonic ramp that DIPPED NEGATIVE at t = 0.2 (-0.0023) —
     * an "ease-out" with an anticipation dip, contradicting the curve's own
     * overshoot contract. Endpoints agreed, which is why endpoint-only pins
     * stayed green over the wrong shape.
     */
    private function elasticOut(float $t): float
    {
        if ($t === 0.0) {
            return 0.0;
        }
        if ($t === 1.0) {
            return 1.0;
        }
        return pow(2.0, -10.0 * $t) * sin((10.0 * $t - 0.75) * ((2.0 * M_PI) / 3.0)) + 1.0;
    }

    /**
     * ElasticInOut — canonical two-half form with the (2π)/4.5 angular
     * constant continuity REQUIRES: at t = 0.5 both halves return exactly
     * 0.5. The previous M_PI * 2.5 constant left the two halves disagreeing
     * by 0.444 across the half-way frame — a renderer crossing that frame
     * visibly teleported the object.
     */
    private function elasticInOut(float $t): float
    {
        if ($t === 0.0) {
            return 0.0;
        }
        if ($t === 1.0) {
            return 1.0;
        }
        $omega = (2.0 * M_PI) / 4.5;
        return $t < 0.5
            ? -(pow(2.0, 20.0 * $t - 10.0) * sin((20.0 * $t - 11.125) * $omega)) / 2.0
            : (pow(2.0, -20.0 * $t + 10.0) * sin((20.0 * $t - 11.125) * $omega)) / 2.0 + 1.0;
    }

    /**
     * BounceOut helper used by BounceIn and BounceInOut.
     */
    private function bounceOut(float $t): float
    {
        if ($t < 1.0 / 2.75) {
            return 7.5625 * $t * $t;
        }
        if ($t < 2.0 / 2.75) {
            $t -= 1.5 / 2.75;
            return 7.5625 * $t * $t + 0.75;
        }
        if ($t < 2.5 / 2.75) {
            $t -= 2.25 / 2.75;
            return 7.5625 * $t * $t + 0.9375;
        }
        $t -= 2.625 / 2.75;
        return 7.5625 * $t * $t + 0.984375;
    }
}
