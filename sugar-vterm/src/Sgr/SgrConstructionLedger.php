<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Sgr;

/**
 * Process-wide Sgr construction census.
 *
 * @internal Test-only structural pin for the SGR repaint-churn guard
 * ({@see \SugarCraft\Vterm\Tests\AllocationTest}). A single CSI SGR sequence
 * must build exactly one pen, and the only way to assert "exactly one"
 * rather than "bounded" is to count constructions instead of measuring the
 * heap. {@see Sgr} is a `final readonly` value object and PHP forbids a
 * mutable static property on a readonly class, so the counter lives here and
 * is bumped from Sgr's constructor. Not part of the public API: nothing
 * outside the allocation tests reads or resets it.
 */
final class SgrConstructionLedger
{
    public static int $count = 0;
}
