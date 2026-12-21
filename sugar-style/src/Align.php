<?php

declare(strict_types=1);

namespace SugarCraft\Style;

/**
 * Horizontal alignment of content within a fixed-width Style box.
 *
 * Mirrors charmbracelet/lipgloss.Style.AlignHorizontal — the `Left` /
 * `Center` / `Right` positions upstream passes as a value become cases
 * here, the type-safe spelling of the same three-way choice.
 */
enum Align: string
{
    case Left   = 'left';
    case Center = 'center';
    case Right  = 'right';
}
