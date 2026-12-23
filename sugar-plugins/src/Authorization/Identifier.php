<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * The rule for a string that identifies something: a platform, a person, an
 * account, a grant. It is compared exactly and written to logs, so characters
 * nobody can see (controls, zero-width and direction marks) are refused, and so
 * is space at either end.
 */
final class Identifier
{
    public const MAX_BYTES = 255;

    /** What is wrong with $value, in words that do not repeat it, or null. */
    public static function problem(string $value): ?string
    {
        return match (true) {
            $value === '' => 'must be a non-empty string',
            \strlen($value) > self::MAX_BYTES => 'must be at most ' . self::MAX_BYTES . ' bytes',
            \preg_match('//u', $value) !== 1 => 'must be valid UTF-8',
            \preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $value) === 1 => 'must not contain invisible characters',
            \preg_match('/^\p{Z}|\p{Z}$/uD', $value) === 1 => 'must not start or end with a space',
            default => null,
        };
    }

    /**
     * The one spelling of an id in which people are compared and remembered. A GUID, as
     * Microsoft uses for people and tenants, is the same id in capital letters; every other
     * id is what it is, letter by letter.
     */
    public static function spelling(string $id): string
    {
        return \preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id) === 1 ? \strtolower($id) : $id;
    }

    /** @throws InvalidShapeException */
    public static function check(#[\SensitiveParameter] string $value, string $path): string
    {
        $problem = self::problem($value);
        if ($problem !== null) {
            throw new InvalidShapeException($path, $problem);
        }

        return $value;
    }
}
