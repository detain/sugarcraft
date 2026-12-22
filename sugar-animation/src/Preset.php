<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

/**
 * The renderer's paint preset — a closed set of two, minted once at the
 * door so a typo can never reach the paint path (sugar-animation-001).
 *
 * Before this VO the preset rode a free-form string from {@see Player} to
 * {@see Renderer::renderFrame()}, where anything that was not exactly
 * `density` silently painted solid: `preset: 'densiy'` rendered the wrong
 * preset with zero signal. The house fail-fast now fires at construction
 * on every entry path (Player, Renderer, withPreset), so an unknown token
 * is a wiring error, not a look.
 *
 * {@see Renderer::PRESET_SOLID} / {@see Renderer::PRESET_DENSITY} stay the
 * string spelling of the two values and are accepted anywhere a Preset is:
 * {@see self::normalize()} is the coercion seam at every public boundary.
 *
 * Original SugarCraft work (2026-12-21) — no charmbracelet antecedent; the two-value
 * vocabulary is this package's own (chafa speaks `--anim-fps`/format flags,
 * not preset names).
 */
final class Preset
{
    /** Every cell is a plain space painted with the cell's RGB as background. */
    public const SOLID = Renderer::PRESET_SOLID;

    /** A luminance-ramp glyph per cell, colored as a 24-bit foreground. */
    public const DENSITY = Renderer::PRESET_DENSITY;

    public readonly string $value;

    private function __construct(string $value)
    {
        $this->value = $value;
    }

    /**
     * Mint a preset from its documented spelling.
     *
     * @throws \InvalidArgumentException for any other token — the message
     *         names what was rejected and what was expected, the house
     *         fail-fast voice, so the caller sees their typo instead of a
     *         silently-solid render.
     */
    public static function new(string $value): self
    {
        if ($value !== self::SOLID && $value !== self::DENSITY) {
            throw new \InvalidArgumentException(
                'sugar-animation: unknown preset "' . $value . '" (expected solid or density)',
            );
        }

        return new self($value);
    }

    /**
     * Boundary coercion: an instance passes through, a string mints through
     * {@see self::new()}'s door. Every public surface that accepts
     * `Preset|string` funnels through here, so the refusal lives once.
     */
    public static function normalize(Preset|string $preset): self
    {
        return $preset instanceof self ? $preset : self::new($preset);
    }

    public function isDensity(): bool
    {
        return $this->value === self::DENSITY;
    }

    public function isSolid(): bool
    {
        return $this->value === self::SOLID;
    }

    public function equals(Preset|string $other): bool
    {
        return $this->value === self::normalize($other)->value;
    }
}
