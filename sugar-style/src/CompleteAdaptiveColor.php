<?php

declare(strict_types=1);

namespace SugarCraft\Style;

use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;

/**
 * Combines {@see AdaptiveColor} (light vs dark background) with
 * {@see CompleteColor} (per-tier override) — a designer-supplied
 * matrix of (background × profile) → Color. Mirrors
 * charmbracelet/lipgloss.CompleteAdaptiveColor (v2).
 *
 * Use when you want both axes of control: pick the dark-background
 * triple if the terminal background is dark, then pick the right
 * tier within that triple based on the active color profile.
 */
final class CompleteAdaptiveColor
{
    public function __construct(
        public readonly CompleteColor $light,
        public readonly CompleteColor $dark,
    ) {}

    public function pick(bool $isDark, ColorProfile $profile): Color
    {
        return ($isDark === true ? $this->dark : $this->light)->pick($profile);
    }
}
