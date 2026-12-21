<?php

declare(strict_types=1);

namespace SugarCraft\Spring\Easing;

/**
 * Interface for custom easing functions.
 *
 * Implement this interface to create custom animation curves that can be
 * used wherever an easing function is expected (e.g., animation libraries,
 * physics simulations, or UI transitions).
 *
 * PHP 8.1+ enums implementing this interface (such as {@see Easing}) are
 * already suitable for this role — Easing is a UNIT enum, and unit-ness is
 * what matters here: what makes a case an easing function is the
 * interface, not a backing value. The library's curve class
 * {@see CubicBezier} implements it through its solver-backed sampler
 * {@see CubicBezier::ease()}; an enum case and a same-named preset are
 * value families, not drop-in twins (analytic vs Bezier fit, and the enum
 * passes non-finite `t` through where CubicBezier refuses it).
 */
interface EasingFunction
{
    /**
     * Apply the easing function to a normalized time value.
     *
     * @param float $t Time value in range [0.0, 1.0]
     * @return float Eased value (may exceed [0, 1] for curves with intentional overshoot)
     */
    public function ease(float $t): float;

    /**
     * Apply the easing function to a normalized time value, clamped at BOTH
     * ends of the sample: `t` is pulled into [0.0, 1.0] before it is
     * evaluated, and the result is capped back into [0.0, 1.0] after.
     *
     * This is the door for a consumer whose number cannot survive leaving the
     * unit interval — a progress ratio built from host state, a cell index, a
     * width in columns. Before it existed, every such caller re-derived the
     * same two-sided dance around {@see ease()} in its own place, and the
     * copies disagreed about which side to clamp.
     *
     * Capping the output is a real behaviour change, not {@see ease()} with a
     * friendlier name: the Elastic/Back overshoot that IS the effect there is
     * flattened here on purpose. Ask for it when the value indexes something;
     * keep {@see ease()} when the swing is the animation.
     *
     * The non-finite policy stays implementor-owned, exactly as on
     * {@see ease()}: this library ships both polarities — {@see Easing}
     * answers NAN with NAN and lands ±INF on the near endpoint,
     * {@see CubicBezier} refuses a non-finite `t` outright. Neither lets a
     * bare clamp decide what NAN is: PHP's `min()`/`max()` treat every NAN
     * comparison as false and answer with the OTHER operand (measured:
     * `max(0.0, min(1.0, NAN))` is 1.0), so clamping NAN silently invents a
     * finished animation. Callers who need one policy across implementations
     * test `is_finite()` before the call.
     *
     * Adding a method to the seam is a source break for any implementation
     * written outside this library: one that cannot supply it must write the
     * two-sided clamp itself or stop implementing this interface. Both
     * in-library implementors do.
     *
     * @param float $t Time value, clamped into [0.0, 1.0] before sampling
     * @return float Eased value capped into [0.0, 1.0] (NAN passes through on
     *               the implementation that passes it through on ease())
     */
    public function easeClamped(float $t): float;
}
