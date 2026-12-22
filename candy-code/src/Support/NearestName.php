<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * The known name a misspelled one most plausibly meant, for a "did you mean".
 */
final class NearestName
{
    /** Edits a spelling may be off by, counted without case and separators. */
    private const DISTANCE = 2;

    /** @param iterable<array-key, mixed> $known entries that are not strings are passed over */
    public static function of(string $name, iterable $known): ?string
    {
        $flat = self::flatten($name);
        $best = null;
        $least = PHP_INT_MAX;
        foreach ($known as $candidate) {
            if (!is_string($candidate) || $candidate === $name) {
                continue;
            }
            $target = self::flatten($candidate);
            $distance = levenshtein($flat, $target);
            // Two edits turn any short word into any other.
            if ($distance > min(self::DISTANCE, intdiv(max(strlen($flat), strlen($target)), 2))) {
                $longer = max(strlen($flat), strlen($target));
                if (min(strlen($flat), strlen($target)) < 3 || (!str_ends_with($target, $flat) && !str_ends_with($flat, $target))) {
                    continue;
                }
                // A name that only ends like another is the weaker match.
                $distance = $longer;
            }
            if ($distance < $least) {
                [$best, $least] = [$candidate, $distance];
            }
        }

        return $best;
    }

    private static function flatten(string $name): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $name));
    }
}
