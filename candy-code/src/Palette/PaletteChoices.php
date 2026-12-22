<?php

declare(strict_types=1);

namespace SugarCraft\Code\Palette;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\ProcessContainment;

/**
 * The rows of the palette's second-level pickers: the values one setting can
 * take, with the one in use marked.
 *
 * Mirrors no upstream file: charmbracelet has no settings pickers.
 */
final class PaletteChoices
{
    /** Provider types that cannot answer without an API key. */
    private const KEYED = ['openai', 'azure', 'anthropic', 'gemini', 'openrouter'];

    /** Provider types that are a program of the vendor's: the config key naming it. */
    private const PROGRAMS = ['claude-code' => 'claudePath', 'codex' => 'codexPath'];

    /** What the cloud SDKs read, for the types that have no setting of their own for it. */
    private const CLOUD = [
        'bedrock' => ['AWS_ACCESS_KEY_ID', 'AWS_PROFILE'],
        'vertex' => ['GCP_PROJECT_ID', 'GOOGLE_APPLICATION_CREDENTIALS'],
    ];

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
        if (\in_array($type, self::KEYED, true)) {
            return ($config['apiKey'] ?? '') !== '';
        }
        if (isset(self::PROGRAMS[$type])) {
            $program = $config[self::PROGRAMS[$type]] ?? '';

            return \is_string($program) && $program !== ''
                && (is_executable($program) || ProcessContainment::locateOnPath($program) !== '');
        }
        foreach (self::CLOUD[$type] ?? [] as $variable) {
            if (trim((string) getenv($variable)) !== '') {
                return true;
            }
        }
        if ($declared) {
            return true;
        }
        if (isset(self::CLOUD[$type])) {
            return false;
        }

        // A server the user names. A built-in type without an address of the
        // user's points at a localhost port nobody chose.
        return $name !== $type || trim((string) getenv('OPENAI_BASE_URL')) !== '';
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
