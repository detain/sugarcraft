<?php

declare(strict_types=1);

namespace SugarCraft\Spring;

/**
 * One stage of a {@see SpringChain}: a spring plus the state it starts from.
 *
 * The chain door has always taken its stages as positional
 * `[Spring, position, velocity, target]` tuples, and position, velocity and
 * target are all `float` — so swapping two of them compiles, passes every
 * guard, and silently animates the wrong thing (finding 019). This value
 * object is the NAMED arm of that same door: `of()` takes each field by name
 * under `strict_types`, so a misplaced value is a TypeError that names the
 * parameter instead of a frame of wrong animation. The tuple arm stays
 * accepted — this is an addition alongside it, not a migration.
 *
 * Immutable by construction: all four fields are `readonly` promoted
 * properties, so a stage handed to a chain cannot be retargeted behind it.
 *
 * ```php
 * $stage = ChainStage::of(
 *     spring:   Spring::fromPreset(SpringPreset::Gentle),
 *     position: 0.0,
 *     velocity: 0.0,
 *     target:   100.0,
 * );
 * $chain = SpringChain::new([$stage]);
 * ```
 */
final class ChainStage
{
    public function __construct(
        public readonly Spring $spring,
        public readonly float $position,
        public readonly float $velocity,
        public readonly float $target,
    ) {
    }

    /**
     * Build one stage with every field named at the call site.
     *
     * The door a chain's stages should be written through: because each
     * argument is typed and named, the position/velocity/target trio cannot be
     * transposed the way three adjacent floats in a tuple literal can.
     */
    public static function of(Spring $spring, float $position, float $velocity, float $target): self
    {
        return new self($spring, $position, $velocity, $target);
    }

    /**
     * The stage's animatable state, keyed for reading (the spring is
     * {@see ChainStage::$spring}).
     *
     * @return array{position: float, velocity: float, target: float}
     */
    public function state(): array
    {
        return [
            'position' => $this->position,
            'velocity' => $this->velocity,
            'target' => $this->target,
        ];
    }
}
