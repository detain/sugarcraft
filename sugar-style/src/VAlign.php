<?php

declare(strict_types=1);

namespace SugarCraft\Style;

/**
 * Vertical alignment of content within a fixed-height Style box.
 * Used by {@see Style::verticalAlign()} together with {@see Style::height()}.
 *
 * Mirrors charmbracelet/lipgloss.Style.AlignVertical — the `Top` /
 * `Center` / `Bottom` positions upstream passes as a value become cases
 * here (`Middle` is upstream's `Center` on the vertical axis).
 */
enum VAlign: string
{
    case Top    = 'top';
    case Middle = 'middle';
    case Bottom = 'bottom';
}
