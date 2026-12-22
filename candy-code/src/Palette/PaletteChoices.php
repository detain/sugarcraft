<?php

declare(strict_types=1);

namespace SugarCraft\Code\Palette;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Providers\ProviderCredentialKind;
use SugarCraft\Code\Providers\ProviderCredentials;
use SugarCraft\Code\Support\ProcessContainment;

/**
 * The rows of the palette's second-level pickers: the values one setting can
 * take, with the one in use marked.
 *
 * Mirrors no upstream file: charmbracelet has no settings pickers.
 */
final class PaletteChoices
{
    /** The setting that names the program, for the provider types that are one. */
    private const PROGRAMS = ['claude-code' => 'claudePath', 'codex' => 'codexPath'];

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
     * up" is a reading of the settings, not a test of the provider.
     *
     * @param array<string, array<string, mixed>> $providers name => its config
     * @param list<string> $declared names the user's own settings declare
     * @return list<PaletteEntry>
     */
    public static function providers(array $providers, array $declared, ?string $current): array
    {
        $ready = [];
        $rest = [];
        foreach ($providers as $name => $config) {
            $name = (string) $name;
            if ($name === $current || self::isSetUp($name, $config, \in_array($name, $declared, true))) {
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

    /**
     * Whether $config holds what its type needs before it can answer.
     *
     * @param array<string, mixed> $config
     */
    private static function isSetUp(string $name, array $config, bool $declared): bool
    {
        $type = \is_string($config['type'] ?? null) ? $config['type'] : $name;
        $program = $config[self::PROGRAMS[$type] ?? ''] ?? '';

        return match (ProviderCredentials::kind($type)) {
            ProviderCredentialKind::ApiKey => ($config['apiKey'] ?? '') !== '',
            ProviderCredentialKind::VendorLogin => \is_string($program) && $program !== ''
                && (is_executable($program) || ProcessContainment::locateOnPath($program) !== ''),
            ProviderCredentialKind::Ambient => $declared || self::environmentHasOneOf($type),
            // A server the user names. A built-in type without an address of
            // the user's points at a localhost port nobody chose.
            ProviderCredentialKind::Endpoint => $declared || $name !== $type || self::environmentHasOneOf($type),
        };
    }

    private static function environmentHasOneOf(string $type): bool
    {
        foreach (ProviderCredentials::environment($type) as $variable) {
            if (trim((string) getenv($variable)) !== '') {
                return true;
            }
        }

        return false;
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
