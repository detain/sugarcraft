<?php

declare(strict_types=1);

namespace SugarCraft\Overlay;

/**
 * What one keystroke did to the stack: the replacement stack, plus an
 * optional command for the host to run.
 *
 * The stack door carries no close state of its own — by the time
 * {@see ModalStack::handleKey()} answers, the top layer has already been
 * popped or replaced — so this is a single-state carrier. It exists as a
 * type distinct from {@see KeyStep} (sugar-overlay-047) so the two
 * `handleKey()` doors cannot be destructured into each other's shape.
 */
final readonly class StackStep
{
    private function __construct(
        public ModalStack $stack,
        public ?\Closure $cmd,
    ) {
    }

    public static function new(ModalStack $stack, ?\Closure $cmd = null): self
    {
        return new self($stack, $cmd);
    }
}
