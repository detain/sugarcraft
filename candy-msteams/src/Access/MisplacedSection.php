<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Access;

use SugarCraft\Plugins\Support\ErrorLine;

/**
 * Finds access control settings that are written where nothing reads them. Every other
 * unknown setting is only named in the log, but an operator who wrote these believes that
 * the bot asks who somebody is, and it would not.
 */
final class MisplacedSection
{
    private const KEY = 'authorization';

    /** Keys that only the section itself has. */
    private const INSIDE = ['authorizer', 'profiles', 'assign'];

    /**
     * @param array<mixed> $settings the `channels.msteams` section
     *
     * @return null|string the dotted name of the first one, fit for a log line
     */
    public static function in(#[\SensitiveParameter] array $settings): ?string
    {
        foreach ($settings as $key => $value) {
            if ($key !== self::KEY && (self::isMeantSo((string) $key) || ($key !== 'accounts' && self::looksLikeOne($value)))) {
                return ErrorLine::flatten((string) $key);
            }
        }
        $places = ['access' => $settings['access'] ?? null];
        foreach (\is_array($settings['accounts'] ?? null) ? $settings['accounts'] : [] as $name => $row) {
            $places["accounts.{$name}"] = $row;
        }
        foreach ($places as $place => $keys) {
            foreach (\is_array($keys) ? $keys : [] as $key => $value) {
                if (self::isMeantSo((string) $key) || self::looksLikeOne($value)) {
                    return ErrorLine::flatten("{$place}.{$key}");
                }
            }
        }

        return null;
    }

    /** Whether $key is the section's name, or one slip of the hand away from it. Two swapped letters are two edits. */
    private static function isMeantSo(string $key): bool
    {
        return \strlen($key) < 64 && \levenshtein(\strtolower($key), self::KEY) <= 2;
    }

    private static function looksLikeOne(mixed $value): bool
    {
        return \is_array($value) && \array_intersect_key($value, \array_flip(self::INSIDE)) !== [];
    }
}
