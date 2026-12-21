<?php

declare(strict_types=1);

namespace SugarCraft\Overlay;

/**
 * Typed return of {@see RenderSession::diff()}: what to emit, and how.
 *
 * {@see DiffOutcome::$outcome} names the kind; {@see self::$bytes} carries
 * the emission. For {@see DiffOutcome::Full} and {@see DiffOutcome::Delta}
 * the bytes are always safe to paint blind; {@see DiffOutcome::ColdPrime}
 * is the case the bare-string contract hid — empty bytes that meant "no
 * baseline exists", not "nothing changed" (sugar-overlay-018).
 */
final class DiffResult
{
    public function __construct(
        public readonly DiffOutcome $outcome,
        public readonly string $bytes,
    ) {
    }

    public static function full(string $frame): self
    {
        return new self(DiffOutcome::Full, $frame);
    }

    public static function delta(string $bytes): self
    {
        return new self(DiffOutcome::Delta, $bytes);
    }

    public static function coldPrime(): self
    {
        return new self(DiffOutcome::ColdPrime, '');
    }
}
