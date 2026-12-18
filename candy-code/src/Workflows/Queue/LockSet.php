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
     * Each side resolves its relative path locks against its OWN base: two
     * rows with different targets both writing `src/` do not contend, which a
     * single shared base would get wrong.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    public static function overlaps(array $a, array $b, ?string $aBase = null, ?string $bBase = null): bool
    {
        foreach ($a as $left) {
            $mine = self::normalize($left, $aBase);
            foreach ($b as $right) {
                $theirs = self::normalize($right, $bBase);
                if ($mine !== null && $theirs !== null && self::tokensOverlap($mine, $theirs, self::isPath($left), self::isPath($right))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * $locks with every relative path lock joined onto $base, so a batch can
     * collect locks from rows with different bases into one list.
     *
     * @param list<string> $locks
     * @return list<string>
     */
    public static function rooted(array $locks, ?string $base): array
    {
        if ($base === null || $base === '') {
            return $locks;
        }

        return array_map(static fn (string $token): string => self::isRelativePath(trim($token))
            ? rtrim($base, '/') . '/' . (string) preg_replace('#^(\./)+#', '', trim($token))
            : $token, $locks);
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

        if ($base !== null && $base !== '' && self::isRelativePath($token)) {
            return self::trimCovers(self::rooted([$token], $base)[0]);
        }

        return self::trimCovers($token);
    }

    private static function isRelativePath(string $token): bool
    {
        return self::isPath($token) && !str_starts_with($token, '/') && !preg_match('/^[A-Za-z]:/', $token);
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

    /**
     * Path-ness is decided on the token AS WRITTEN: `pkg-b/` is a directory
     * lock even though trimming its cover spelling leaves no slash, so it
     * must still contain `pkg-b/README.md`.
     */
    private static function tokensOverlap(string $a, string $b, bool $aIsPath, bool $bIsPath): bool
    {
        if (!$aIsPath || !$bIsPath) {
            return $a === $b;
        }

        if ($a === $b) {
            return true;
        }

        return str_starts_with($a, $b . '/') || str_starts_with($b, $a . '/');
    }
}
