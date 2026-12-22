<?php

declare(strict_types=1);

namespace SugarCraft\Code\Palette;

/**
 * The rows of the palette's second-level pickers: the values one setting can
 * take, with the one in use marked.
 *
 * Mirrors no upstream file: charmbracelet has no settings pickers.
 */
final class PaletteChoices
{
    private function __construct()
    {
    }

    /**
     * @param list<string> $values
     * @return list<PaletteEntry> one row per value, $current marked
     */
    public static function of(array $values, ?string $current = null): array
    {
        return array_map(
            static fn(string $value): PaletteEntry => new PaletteEntry(
                PaletteEntryKind::Choice,
                $value,
                '',
                current: $value === $current,
            ),
            $values,
        );
    }
}
