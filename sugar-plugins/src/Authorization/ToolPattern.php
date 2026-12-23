<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * Checks the spelling of a tool pattern: `Name` or `Name(argument)`, both halves
 * globs, the syntax of the host's `permissionRules`.
 *
 * The host does the matching. This only refuses what could never match a tool,
 * because in a `deny` list such an entry looks like a limit and is none. It is
 * stricter than the host about the name half, where a space or a comma is always
 * a typing mistake.
 */
final class ToolPattern
{
    /** Far below the 4096 bytes at which the host's matcher gives up. */
    public const MAX_BYTES = 1024;

    /** What is wrong with $pattern, in words that do not repeat it, or null. */
    public static function problem(string $pattern): ?string
    {
        if ($pattern === '') {
            return 'must be a non-empty string';
        }
        if (\strlen($pattern) > self::MAX_BYTES) {
            return 'must be at most ' . self::MAX_BYTES . ' bytes';
        }
        if (\preg_match('//u', $pattern) !== 1 || \preg_match('/\p{C}/u', $pattern) === 1) {
            return 'must not contain invisible characters';
        }

        $open = \strpos($pattern, '(');
        if ($open === false && \str_ends_with($pattern, ')')) {
            return 'closes a parenthesis it never opened';
        }
        if ($open !== false && !\str_ends_with($pattern, ')')) {
            return 'opens a parenthesis but does not end with one';
        }
        if (\preg_match('/^[A-Za-z0-9_.:*?\[\]!^-]+$/D', self::name($pattern)) !== 1) {
            return 'must start with a tool name';
        }

        return null;
    }

    /** The half before the parenthesis. */
    public static function name(string $pattern): string
    {
        $open = \strpos($pattern, '(');

        return $open === false ? $pattern : \substr($pattern, 0, $open);
    }

    /** The half inside the parentheses, or null for "any argument", which `Name()` also means. */
    public static function argument(string $pattern): ?string
    {
        $open = \strpos($pattern, '(');
        $argument = $open === false ? '' : \substr($pattern, $open + 1, -1);

        return \trim($argument) === '' ? null : $argument;
    }
}
