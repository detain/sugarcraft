<?php

declare(strict_types=1);

namespace SugarCraft\Code\Palette;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Providers\ProviderCredentials;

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
            static fn(string $value): PaletteEntry => self::row($value, $value === $current),
            $values,
        );
    }

    /**
     * The provider list: what can be switched to now first, in the given
     * order, then the rest muted. The rest stay selectable, because "not set
     * up" is a reading of the settings, not a test of the provider
     * ({@see ProviderCredentials::detected()}).
     *
     * @param array<string, array<string, mixed>> $providers name => its config
     * @param array<string, array<string, mixed>> $stored the blocks of the user's config that a launch reads
     * @return list<PaletteEntry>
     */
    public static function providers(array $providers, array $stored, ?string $current): array
    {
        // A name that is no provider type and not the user's is one the
        // project declares: its config is its block.
        $stored += array_filter($providers, static fn(array $config, int|string $name): bool => ($config['type'] ?? $name) !== $name, ARRAY_FILTER_USE_BOTH);
        $ready = [];
        $rest = [];
        foreach (array_keys($providers) as $name) {
            $name = (string) $name;
            if ($name === $current || ProviderCredentials::detected($name, $stored) !== null) {
                $ready[] = self::row($name, $name === $current);
            } else {
                $rest[] = new PaletteEntry(
                    PaletteEntryKind::Choice,
                    $name,
                    '',
                    note: Lang::t('palette.choice.not_set_up'),
                    muted: true,
                );
            }
        }

        return [...$ready, ...$rest];
    }

    private static function row(string $value, bool $current): PaletteEntry
    {
        return new PaletteEntry(
            PaletteEntryKind::Choice,
            $value,
            '',
            note: $current ? Lang::t('palette.choice.current') : null,
            current: $current,
        );
    }
}
