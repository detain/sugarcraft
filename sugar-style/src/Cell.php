<?php

declare(strict_types=1);

namespace SugarCraft\Style;

/**
 * A single character cell with associated style.
 *
 * Produced by {@see StyleParser} when parsing inline `[text](fg:red)` syntax.
 *
 * Original — no upstream counterpart: lipgloss renders whole strings and has
 * no per-cell value object; this type exists only for the inline parsers.
 */
final readonly class Cell
{
    public function __construct(
        public string $rune,
        public Style $style,
    ) {}
}
