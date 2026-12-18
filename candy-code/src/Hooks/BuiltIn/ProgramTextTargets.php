<?php

declare(strict_types=1);

namespace SugarCraft\Code\Hooks\BuiltIn;

/**
 * The files a sed script or an awk program opens by itself, read out of the
 * program text so {@see BashEscapeDenyHook} can judge them like any other
 * path operand.
 *
 * Program text is not a path, but it can NAME one: sed's `w`, `W`, `r` and
 * `R` commands and the `w` flag of `s///` open a file, and awk's `print >`
 * and `getline <` do too. Each parser answers the literal file names it
 * found, or an ESCAPE reason when the program runs a command (sed `e`, awk
 * `system()`, a pipe), loads more program text (awk `@include`), opens a
 * file whose name is computed at run time, or cannot be read with
 * confidence. An escape is a denial: a
 * parser that guessed would turn every gap in it into a way out of the jail.
 *
 * @phpstan-type Verdict array{paths: list<string>, escape: ?string}
 */
final class ProgramTextTargets
{
    /** awk identifiers that open, run or re-point input on their own. */
    private const AWK_ESCAPES = [
        'system' => 'awk system() runs a shell command',
        'ARGV' => 'awk ARGV can name files to read at run time',
        'ARGC' => 'awk ARGC can name files to read at run time',
    ];

    /** awk keywords after which a `/` starts a regex rather than a division. */
    private const AWK_REGEX_AFTER = ['print', 'printf', 'return', 'in', 'case', 'do', 'else', 'getline', 'exit'];

    /** awk keywords whose parenthesized header ends where a statement, so a regex, may start. */
    private const AWK_HEADERS = ['if', 'while', 'for', 'switch'];

    /** awk tokens after which a newline continues the statement instead of ending it. */
    private const AWK_CONTINUES = [',', '&&', '||', '?', ':'];

    /**
     * The files a sed script reads or writes, or why it cannot be allowed.
     *
     * @return array{paths: list<string>, escape: ?string}
     */
    public static function sed(string $script): array
    {
        $paths = [];
        $length = strlen($script);
        $pos = 0;
        while ($pos < $length) {
            // A block's closing brace only separates commands here: nothing
            // this judge reads depends on nesting.
            $pos = self::skip($script, $pos, " \t\n;}");
            if ($pos >= $length) {
                break;
            }
            $char = $script[$pos];
            if ($char === '#') {
                $pos = self::lineEnd($script, $pos);

                continue;
            }

            $pos = self::sedAddress($script, $pos, true);
            if ($pos === null) {
                return self::escape('sed address it cannot read');
            }
            if ($pos < $length && $script[$pos] === ',') {
                $pos = self::sedAddress($script, self::skip($script, $pos + 1, " \t"), false);
                if ($pos === null) {
                    return self::escape('sed address it cannot read');
                }
            }
            $pos = self::skip($script, $pos, " \t");
            while ($pos < $length && $script[$pos] === '!') {
                $pos = self::skip($script, $pos + 1, " \t");
            }
            if ($pos >= $length) {
                return self::escape('sed address with no command');
            }

            $command = $script[$pos++];
            switch (true) {
                case str_contains('{=dDgGhHnNpPxzF', $command):
                    break;
                case str_contains('lqQL', $command):
                    $pos = self::skip($script, self::skip($script, $pos, " \t"), '0123456789');
                    break;
                case str_contains(':btTv', $command):
                    $pos = self::label($script, $pos);
                    break;
                case str_contains('aic', $command):
                    $pos = self::sedText($script, $pos);
                    break;
                case str_contains('rRwW', $command):
                    [$file, $pos] = self::restOfLine($script, self::skip($script, $pos, " \t"));
                    if ($file === '') {
                        return self::escape("sed {$command} with no file name");
                    }
                    $paths[] = $file;
                    break;
                case $command === 'e':
                    return self::escape('sed e runs a shell command');
                case $command === 's':
                    $verdict = self::sedSubstitute($script, $pos);
                    if (is_string($verdict)) {
                        return self::escape($verdict);
                    }
                    [$pos, $file] = $verdict;
                    if ($file !== null) {
                        $paths[] = $file;
                    }
                    break;
                case $command === 'y':
                    $pos = self::delimited($script, $pos, 2);
                    if ($pos === null) {
                        return self::escape('sed y it cannot read');
                    }
                    break;
                default:
                    return self::escape("sed command {$command} it cannot read");
            }
        }

        return ['paths' => $paths, 'escape' => null];
    }

    /**
     * The files an awk program reads or writes by name, or why it cannot be
     * allowed: a command it runs, a file named at run time, or text it cannot
     * tokenize.
     *
     * @return array{paths: list<string>, escape: ?string}
     */
    public static function awk(string $program): array
    {
        $paths = [];
        $length = strlen($program);
        $pos = 0;
        // What the previous significant token was: 'operand' makes a `/` a
        // division, anything else makes it a regex.
        $previous = 'start';
        $depth = 0;
        $printDepth = null;
        // Per open paren, whether it opened an `if`/`while`/`for` header: a
        // `/` after that `)` starts the statement's regex (`if (x) /#/`),
        // where after any other `)` it divides.
        $headers = [];
        $headerNext = false;
        // The last significant token, so a newline after `,`, `&&`, `||`,
        // `?` or `:` keeps a print statement (and its `>`) going.
        $last = '';
        while ($pos < $length) {
            $char = $program[$pos];
            if ($char === ' ' || $char === "\t" || $char === "\r") {
                $pos++;

                continue;
            }
            if ($char === "\\" && ($program[$pos + 1] ?? '') === "\n") {
                $pos += 2;

                continue;
            }
            if ($char === '#') {
                $pos = self::lineEnd($program, $pos);

                continue;
            }
            if ($char === "\n" && in_array($last, self::AWK_CONTINUES, true)) {
                $pos++;

                continue;
            }
            if ($char === "\n" && $printDepth !== null && $depth > $printDepth) {
                // Inside a print's parentheses a newline is no statement end
                // this reader can place; the redirect may follow it.
                return self::escape('awk print statement spanning a line it cannot read');
            }
            $last = in_array($char, ["\n", ';', '{', '}'], true) ? '' : $last;
            if (str_contains("\n;{}", $char)) {
                $printDepth = null;
                $previous = 'start';
                $pos++;

                continue;
            }
            if ($char === '"') {
                $end = self::awkStringEnd($program, $pos);
                if ($end === null) {
                    return self::escape('awk string it cannot read');
                }
                $pos = $end;
                $previous = 'operand';
                $last = '"';

                continue;
            }
            if ($char === '/' && $previous !== 'operand') {
                $end = self::awkRegexEnd($program, $pos);
                if ($end === null) {
                    return self::escape('awk regex it cannot read');
                }
                $pos = $end;
                $previous = 'operand';
                $last = '/';

                continue;
            }
            if ($char === '@') {
                // `@include "lib.awk"` runs a program this judge never reads,
                // and `@load`/`@f()` load or call code by name: an escape all
                // the same, since naming the file is not judging what it does.
                $name = self::identifierAt($program, $pos + 1);

                return self::escape('awk @' . $name . ' loads or calls code this judge cannot read');
            }
            if ($char === '|') {
                if (($program[$pos + 1] ?? '') === '|') {
                    $pos += 2;
                    $previous = 'start';
                    $last = '||';

                    continue;
                }

                return self::escape('awk pipe runs a shell command');
            }
            if ($char === '(' || $char === '[') {
                $headers[] = $char === '(' && $headerNext;
                $headerNext = false;
                $depth++;
                $pos++;
                $previous = 'start';
                $last = $char;

                continue;
            }
            if ($char === ')' || $char === ']') {
                $depth--;
                $pos++;
                $previous = array_pop($headers) === true ? 'start' : 'operand';
                $last = $char;

                continue;
            }
            if ($char === '>' && ($program[$pos + 1] ?? '') !== '=' && $printDepth !== null && $depth === $printDepth) {
                $pos += ($program[$pos + 1] ?? '') === '>' ? 2 : 1;
                [$file, $pos] = self::awkLiteralAfter($program, $pos);
                if ($file === null) {
                    return self::escape('awk output redirection to a name computed at run time');
                }
                $paths[] = $file;
                $previous = 'operand';
                $last = '"';

                continue;
            }
            $name = self::identifierAt($program, $pos);
            if ($name !== '') {
                $pos += strlen($name);
                $headerNext = in_array($name, self::AWK_HEADERS, true);
                $last = $name;
                if (isset(self::AWK_ESCAPES[$name])) {
                    return self::escape(self::AWK_ESCAPES[$name]);
                }
                if ($name === 'print' || $name === 'printf') {
                    $printDepth = $depth;
                }
                if ($name === 'getline') {
                    $verdict = self::awkGetline($program, $pos);
                    if (is_string($verdict)) {
                        return self::escape($verdict);
                    }
                    [$pos, $file] = $verdict;
                    if ($file !== null) {
                        $paths[] = $file;
                    }
                    $previous = 'operand';

                    continue;
                }
                $previous = in_array($name, self::AWK_REGEX_AFTER, true) ? 'start' : 'operand';

                continue;
            }
            if (ctype_digit($char) || $char === '.') {
                $pos = self::skip($program, $pos, '0123456789.eExX');
                $previous = 'operand';
                $last = '0';

                continue;
            }
            if (($char === '+' || $char === '-') && ($program[$pos + 1] ?? '') === $char) {
                // `i++ / 2` divides; `++i` is followed by its operand anyway.
                $pos += 2;
                $previous = $previous === 'operand' ? 'operand' : 'start';
                $last = $char . $char;

                continue;
            }
            if ($char === '$') {
                $pos++;
                $previous = 'start';
                $last = '$';

                continue;
            }
            $last = $char === '&' && ($program[$pos + 1] ?? '') === '&' ? '&&' : $char;
            $pos += strlen($last);
            $previous = 'start';
        }

        return ['paths' => $paths, 'escape' => null];
    }

    /** @return array{paths: list<string>, escape: string} */
    private static function escape(string $reason): array
    {
        return ['paths' => [], 'escape' => $reason];
    }

    private static function skip(string $text, int $pos, string $characters): int
    {
        $length = strlen($text);
        while ($pos < $length && str_contains($characters, $text[$pos])) {
            $pos++;
        }

        return $pos;
    }

    private static function lineEnd(string $text, int $pos): int
    {
        $newline = strpos($text, "\n", $pos);

        return $newline === false ? strlen($text) : $newline;
    }

    /** @return array{0: string, 1: int} the rest of the line, trimmed at its right, and where it ends */
    private static function restOfLine(string $text, int $pos): array
    {
        $end = self::lineEnd($text, $pos);

        return [rtrim(substr($text, $pos, $end - $pos)), $end];
    }

    /**
     * Past one sed address at $pos (none is fine when $optional), or null
     * when what is there is not one.
     */
    private static function sedAddress(string $script, int $pos, bool $optional): ?int
    {
        $length = strlen($script);
        if ($pos >= $length) {
            return $optional ? $pos : null;
        }
        $char = $script[$pos];
        if (ctype_digit($char)) {
            $pos = self::skip($script, $pos, '0123456789');
            if ($pos < $length && $script[$pos] === '~') {
                $pos = self::skip($script, $pos + 1, '0123456789');
            }

            return $pos;
        }
        if ($char === '$') {
            return $pos + 1;
        }
        if (!$optional && ($char === '+' || $char === '~')) {
            return self::skip($script, $pos + 1, '0123456789');
        }
        if ($char === '/' || $char === '\\') {
            if ($char === '\\') {
                $pos++;
                if ($pos >= $length || $script[$pos] === "\n" || $script[$pos] === '\\') {
                    return null;
                }
            }
            $end = self::delimited($script, $pos, 1);
            if ($end === null) {
                return null;
            }

            return self::skip($script, $end, 'IM');
        }

        return $optional ? $pos : null;
    }

    /**
     * Past $parts delimiter-separated fields that start at the delimiter at
     * $pos (`/re/` is one part, `s/re/x/` two after the `s`), or null when
     * the script ends first. A backslash escapes the next character,
     * including the delimiter and a newline.
     */
    private static function delimited(string $script, int $pos, int $parts): ?int
    {
        $length = strlen($script);
        if ($pos >= $length) {
            return null;
        }
        $delimiter = $script[$pos];
        if ($delimiter === "\n" || $delimiter === '\\') {
            return null;
        }
        $pos++;
        while ($parts > 0) {
            if ($pos >= $length) {
                return null;
            }
            $char = $script[$pos];
            if ($char === '\\') {
                $pos += 2;

                continue;
            }
            if ($char === $delimiter) {
                $parts--;
            }
            $pos++;
        }

        return $pos;
    }

    /**
     * The flags of an `s` command whose delimiter is at $pos: where the
     * command ends and the file a `w` flag names, or why it is refused.
     *
     * @return array{0: int, 1: ?string}|string
     */
    private static function sedSubstitute(string $script, int $pos): array|string
    {
        $end = self::delimited($script, $pos, 2);
        if ($end === null) {
            return 'sed s it cannot read';
        }
        $length = strlen($script);
        $pos = $end;
        while ($pos < $length) {
            $flag = $script[$pos];
            if (str_contains('gpiImM0123456789', $flag)) {
                $pos++;

                continue;
            }
            if ($flag === 'e') {
                return 'sed s///e runs the pattern space as a shell command';
            }
            if ($flag === 'w') {
                [$file, $pos] = self::restOfLine($script, self::skip($script, $pos + 1, " \t"));

                return $file === '' ? 'sed s///w with no file name' : [$pos, $file];
            }
            if (str_contains(" \t\n;}#", $flag)) {
                break;
            }

            return "sed s flag {$flag} it cannot read";
        }

        return [$pos, null];
    }

    /**
     * Past a label (`:a`, `b end`) or a `v` version. GNU sed ends one at a
     * `;`, a newline, a `}` AND at blank space, and runs whatever follows the
     * blank: `:x w /etc/x` and `t x w /etc/x` both write. Reading to the end
     * of the line instead swallowed that `w` as part of the label. Stopping
     * at the first blank is also the conservative reading for a sed whose
     * labels may hold spaces: the rest is judged as commands, never skipped.
     */
    private static function label(string $script, int $pos): int
    {
        $length = strlen($script);
        $pos = self::skip($script, $pos, " \t");
        while ($pos < $length && !str_contains(" \t\n;}", $script[$pos])) {
            $pos++;
        }

        return $pos;
    }

    /** Past `a`/`i`/`c` text: to the end of the line, through `\`-newline continuations. */
    private static function sedText(string $script, int $pos): int
    {
        $length = strlen($script);
        while ($pos < $length && $script[$pos] !== "\n") {
            if ($script[$pos] === '\\') {
                $pos += 2;

                continue;
            }
            $pos++;
        }

        return $pos;
    }

    private static function identifierAt(string $text, int $pos): string
    {
        return preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $text, $m, 0, $pos) === 1 ? $m[0] : '';
    }

    /** Past the awk string literal opening at $pos, or null when it never closes. */
    private static function awkStringEnd(string $program, int $pos): ?int
    {
        $length = strlen($program);
        for ($i = $pos + 1; $i < $length; $i++) {
            if ($program[$i] === '\\') {
                $i++;

                continue;
            }
            if ($program[$i] === '"') {
                return $i + 1;
            }
            if ($program[$i] === "\n") {
                return null;
            }
        }

        return null;
    }

    /** Past the awk regex literal opening at $pos (a `/` inside brackets does not close it), or null. */
    private static function awkRegexEnd(string $program, int $pos): ?int
    {
        $length = strlen($program);
        $bracket = false;
        for ($i = $pos + 1; $i < $length; $i++) {
            $char = $program[$i];
            if ($char === '\\') {
                $i++;

                continue;
            }
            if ($char === "\n") {
                return null;
            }
            if ($bracket) {
                if ($char === ']' && $program[$i - 1] !== '[' && !($program[$i - 1] === '^' && $program[$i - 2] === '[')) {
                    $bracket = false;
                }

                continue;
            }
            if ($char === '[') {
                $bracket = true;

                continue;
            }
            if ($char === '/') {
                return $i + 1;
            }
        }

        return null;
    }

    /**
     * The string literal that is the whole next operand after $pos — the
     * target of `>` or `<` — and where it ends; null when the
     * target is anything else (a variable, a concatenation, a call).
     *
     * @return array{0: ?string, 1: int}
     */
    private static function awkLiteralAfter(string $program, int $pos): array
    {
        $pos = self::skip($program, $pos, " \t");
        if (($program[$pos] ?? '') !== '"') {
            return [null, $pos];
        }
        $end = self::awkStringEnd($program, $pos);
        if ($end === null) {
            return [null, $pos];
        }
        $literal = substr($program, $pos + 1, $end - $pos - 2);
        $after = self::skip($program, $end, " \t");
        $next = $program[$after] ?? '';
        if ($next !== '' && !str_contains(";}\n)#", $next)) {
            // `"/tmp/" name`: concatenated at run time.
            return [null, $end];
        }
        if (str_contains($literal, '\\')) {
            return [null, $end];
        }

        return [$literal, $end];
    }

    /**
     * After `getline`: an optional variable, then `< target`. Answers where
     * the call ends and the literal file it reads, or why it is refused.
     *
     * @return array{0: int, 1: ?string}|string
     */
    private static function awkGetline(string $program, int $pos): array|string
    {
        $at = self::skip($program, $pos, " \t");
        if (($program[$at] ?? '') === '$') {
            $at++;
        }
        $variable = self::identifierAt($program, $at);
        if ($variable !== '') {
            $at = self::skip($program, $at + strlen($variable), " \t");
            if (($program[$at] ?? '') === '[') {
                return 'awk getline into an element it cannot read';
            }
        }
        if (($program[$at] ?? '') !== '<') {
            return [$pos, null];
        }
        [$file, $end] = self::awkLiteralAfter($program, $at + 1);

        return $file === null ? 'awk getline from a name computed at run time' : [$end, $file];
    }
}
