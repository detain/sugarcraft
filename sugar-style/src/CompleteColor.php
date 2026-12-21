<?php

declare(strict_types=1);

namespace SugarCraft\Style;

use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;

/**
 * Profile-aware color triple. Lets the designer pick the *exact*
 * color to use at each capability tier, rather than relying on
 * runtime quantization from a single TrueColor value. Mirrors
 * charmbracelet/lipgloss.CompleteColor (v2).
 *
 * Use with {@see Style::foregroundComplete()} /
 * {@see Style::backgroundComplete()}, or build once and assign through
 * {@see Style::withCompleteForeground()} /
 * {@see Style::withCompleteBackground()}: the style's own {@see ColorProfile}
 * picks one of the three colors — automatically at render, or up front
 * through {@see Style::resolveProfile()}.
 *
 * For terminals reporting `Ascii` / `NoTty`, the ANSI fallback is
 * picked but emission is skipped by the profile anyway since SGR
 * isn't supported.
 */
final class CompleteColor
{
    public function __construct(
        public readonly Color $trueColor,
        public readonly Color $ansi256,
        public readonly Color $ansi,
    ) {}

    public function pick(ColorProfile $profile): Color
    {
        return match (true) {
            $profile->supportsTrueColor() => $this->trueColor,
            $profile->supports256()       => $this->ansi256,
            default                       => $this->ansi,
        };
    }
}
