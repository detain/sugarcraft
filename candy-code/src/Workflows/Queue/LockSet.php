<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\Queue;

/**
 * Overlap math for queue locks. A token is path-shaped when it names a
 * slash-separated location: two path-shaped tokens overlap when one covers
 * the other's directory, so `src/a/` claims everything under `src/a` and
 * `src` claims the whole tree. Everything else is a tag — `goldens`,
 * `gen-docs`, an i18n locale — and tags overlap only by exact equality,
 * because a shared word is a convention, not a containment relation.
 */
final class LockSet
{
    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    public static function overlaps(array $a, array $b, ?string $lockRoot = null, ?string $defaultBase = null): bool
    {
        foreach ($a as $left) {
            $mine = self::normalize($left, $lockRoot ?? $defaultBase);
            foreach ($b as $right) {
                $theirs = self::normalize($right, $lockRoot ?? $defaultBase);
                if ($mine !== null && $theirs !== null && self::tokensOverlap($mine, $theirs)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A relative token is only meaningful against a base; with none given it
     * stays lexical (two rows naming the same relative path still contend).
     */
    private static function normalize(string $token, ?string $base): ?string
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        if (!self::isPath($token)) {
            return $token;
        }

        if ($base !== null && !str_starts_with($token, '/') && !preg_match('/^[A-Za-z]:/', $token)) {
            $joined = rtrim($base, '/') . '/' . ltrim($token, './');
            return self::trimCovers($joined);
        }

        return self::trimCovers($token);
    }

    private static function isPath(string $token): bool
    {
        return str_contains($token, '/');
    }

    private static function trimCovers(string $path): string
    {
        // A trailing '/' or '/.' is the "everything below this directory"
        // spelling; the containment check works on the base either way.
        while (str_ends_with($path, '/.') || str_ends_with($path, '//')) {
            $path = rtrim($path, '/.');
        }

        return rtrim($path, '/');
    }

    private static function tokensOverlap(string $a, string $b): bool
    {
        if (!self::isPath($a) || !self::isPath($b)) {
            return $a === $b;
        }

        if ($a === $b) {
            return true;
        }

        return str_starts_with($a, $b . '/') || str_starts_with($b, $a . '/');
    }
}
