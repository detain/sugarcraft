<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\Search;

/**
 * Reads the lines `rg` and `grep` print for the Grep tool.
 *
 * WHY `--null`. The tool must know which file every line belongs to, because
 * the ignore rules and the hidden-directory screen drop lines by their file.
 * With a printed `path:12:text` that is a guess once context lines exist:
 * those are `path-12-text`, and both a path and a text may hold `-` and `:`.
 * Asked for `--null`, both engines end the path with a NUL byte, which
 * neither a path nor a searched text line can hold. {@see shown()} puts the
 * usual separator back, one byte for one byte, so a cut measured on the raw
 * text falls in the same place on the shown one.
 */
final class GrepOutput
{
    /** The line both engines print between two groups of context lines. */
    private const GROUP_SEPARATOR = '--';

    private function __construct()
    {
    }

    /** The file $line belongs to, or null for a line that names none (`--`, a marker). */
    public static function pathOf(string $line, GrepMode $mode): ?string
    {
        if ($mode === GrepMode::Files) {
            return $line === '' ? null : $line;
        }
        $nul = strpos($line, "\0");
        if ($nul !== false) {
            return substr($line, 0, $nul);
        }

        // Neither engine ends the path with a NUL in its note about a binary
        // file: GNU grep's old and new spelling, and rg's.
        return preg_match('/^Binary file (.*) matches$/', $line, $m) === 1
            || preg_match('/^(?:grep: )?(.+): binary file matches(?: \(found .*\))?$/', $line, $m) === 1
            ? $m[1]
            : null;
    }

    /** Whether $line is a match, not a line shown around one. */
    public static function isMatch(string $line): bool
    {
        return preg_match('/\0\d+-/', $line) !== 1;
    }

    /** $text as the reader sees it: `path:12:text`, and `path-12-text` around a match. */
    public static function shown(string $text): string
    {
        return (string) preg_replace(['/^([^\0\n]*)\0(?=\d+-)/m', '/^([^\0\n]*)\0/m'], ['$1-', '$1:'], $text);
    }

    /**
     * $lines without what dropping some of them leaves behind: `grep -c`
     * reports a zero for every file it opened, and a group separator with no
     * group on one side separates nothing.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    public static function tidied(array $lines, GrepMode $mode): array
    {
        if ($mode === GrepMode::Count) {
            return array_values(array_filter($lines, static fn (string $line): bool => !str_ends_with($line, "\0" . '0')));
        }
        if ($mode === GrepMode::Files) {
            return $lines;
        }

        $kept = [];
        foreach ($lines as $line) {
            if ($line !== self::GROUP_SEPARATOR || ($kept !== [] && end($kept) !== self::GROUP_SEPARATOR)) {
                $kept[] = $line;
            }
        }
        while ($kept !== [] && end($kept) === self::GROUP_SEPARATOR) {
            array_pop($kept);
        }

        return $kept;
    }
}
