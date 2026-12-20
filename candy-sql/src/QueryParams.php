<?php

declare(strict_types=1);

namespace SugarCraft\Sql;

/**
 * SQL-O23 (once-030): placeholder detection for the run-path bind prompt.
 *
 * Pure syntax scan over the raw editor text: every `?` and every `:name`
 * OUTSIDE quoted strings, quoted identifiers and comments is a binding the
 * user meant (the library's prepare() surface already exists — until this
 * row nothing on the run path used it, so users interpolated literals by
 * hand and fed the destructive-arm matcher concatenated SQL). Positional
 * placeholders yield null; named ones yield the bare name. Mixed forms
 * yield both kinds in one list — PDO rejects the mix, so the caller refuses
 * with a status instead of shipping a guaranteed prepare error.
 *
 * String-literal rules follow the MySQL shape the drivers run in: doubled
 * quotes escape inside '...' and "...", backslash escapes both, backtick
 * identifiers are opaque, `--`/`#` start line comments and `/* *\/` a block.
 * PostgreSQL dollar-quoted bodies are opaque too: an opening `$tag$` (or
 * untagged `$$`) outside those regions hides everything up to the matching
 * close tag, so a `?`, a `:name` or the semicolons of a function body are
 * data, not structure. A dollar-quote whose close never arrives consumes
 * the remainder of the text as one opaque body — the defined unbalanced
 * behavior; the server rejects that statement anyway, so no live path
 * executes a half-hidden body.
 */
final class QueryParams
{
    private function __construct()
    {
    }

    /**
     * Ordered placeholder kinds: null = positional, string = name.
     *
     * @return list<string|null>
     */
    public static function detect(string $sql): array
    {
        $out = [];
        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $i = self::skipQuoted($sql, $i, $ch);
                continue;
            }
            if ($ch === '-' && ($sql[$i + 1] ?? '') === '-') {
                $i = self::skipLine($sql, $i);
                continue;
            }
            if ($ch === '#') {
                $i = self::skipLine($sql, $i);
                continue;
            }
            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 2;
                continue;
            }
            if ($ch === '$') {
                $i = self::skipDollarQuote($sql, $i);
                continue;
            }
            if ($ch === '?') {
                $out[] = null;
                $i++;
                continue;
            }
            if ($ch === ':') {
                if (($sql[$i + 1] ?? '') === ':') {
                    // PostgreSQL ::cast — not a placeholder.
                    $i += 2;
                    continue;
                }
                $first = $sql[$i + 1] ?? '';
                if (!(ctype_alpha($first) || $first === '_')) {
                    // ':30' in a time literal is not a name either.
                    $i++;
                    continue;
                }
                $name = $first;
                $j = $i + 2;
                while ($j < $len && (ctype_alpha($sql[$j]) || $sql[$j] === '_' || ctype_digit($sql[$j]))) {
                    $name .= $sql[$j];
                    $j++;
                }
                $out[] = $name;
                $i = $j;
                continue;
            }
            if ($ch === '\\') {
                // A bare backslash outside strings is noise; step over so a
                // following quote is not mistaken for an opener.
                $i += 2;
                continue;
            }
            $i++;
        }

        return $out;
    }

    /**
     * True when the list mixes positional and named placeholders.
     *
     * @param list<string|null> $detected
     */
    public static function isMixed(array $detected): bool
    {
        $hasPos = in_array(null, $detected, true);
        foreach ($detected as $d) {
            if ($d !== null) {
                return $hasPos;
            }
        }

        return false;
    }

    private static function skipQuoted(string $sql, int $i, string $quote): int
    {
        $len = strlen($sql);
        $i++;
        while ($i < $len) {
            $ch = $sql[$i];
            if ($ch === '\\' && $quote !== '`') {
                $i += 2;
                continue;
            }
            if ($ch === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i += 2;
                    continue;
                }

                return $i + 1;
            }
            $i++;
        }

        return $len;
    }

    /**
     * Skip a PostgreSQL dollar-quoted body from the `$` at $i.
     *
     * The opening delimiter is `$` + tag + `$`; the tag is ASCII letters,
     * digits and underscores and may not start with a digit (PG's rule),
     * the empty tag being the untagged `$$` form. Everything up to the next
     * occurrence of the same delimiter is opaque. A `$` that opens no
     * well-formed delimiter is stepped over as noise; an opener whose close
     * never arrives swallows the remainder of the text (see class docblock).
     */
    private static function skipDollarQuote(string $sql, int $i): int
    {
        $len = strlen($sql);
        $tag = '';
        $j = $i + 1;
        while ($j < $len && $sql[$j] !== '$') {
            $ch = $sql[$j];
            if (!(ctype_alpha($ch) || $ch === '_' || ctype_digit($ch))
                || ($tag === '' && ctype_digit($ch))) {
                return $i + 1;
            }
            $tag .= $ch;
            $j++;
        }
        if ($j >= $len) {
            // Ran off the end with no closing `$`: not an opening delimiter.
            return $i + 1;
        }
        $delim = '$' . $tag . '$';
        $end = strpos($sql, $delim, $j + 1);

        return $end === false ? $len : $end + strlen($delim);
    }

    private static function skipLine(string $sql, int $i): int
    {
        $end = strpos($sql, "\n", $i);

        return $end === false ? strlen($sql) : $end + 1;
    }
}
