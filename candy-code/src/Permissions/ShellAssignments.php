<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

/**
 * Everything in bash that sets a variable, and what a line that uses it may
 * do unasked.
 *
 * A variable can steer the rest of the line: after `PATH=10` a plain `ls` is
 * the project's own `10/ls`. So a construct that sets one either sets a name
 * nothing obeys ({@see LoopNames::isPlain()} is the one judge of names), or
 * its line is not made of read-only commands. The bash manual has these:
 *
 * - `for NAME in`, `while read NAME`: by name, in {@see ShellCompound};
 * - `{NAME}<file` and every other redirection operator but `&>`: by name, in
 *   {@see ShellWords::isInertRedirection()};
 * - `printf FORMAT NAME` with a `%n` in the format: by name, in
 *   {@see formatReaches()};
 * - arithmetic, which assigns (`x=1`, `x++`), also inside a subscript, and also by
 *   evaluating the VALUE of a variable: `((…))`, `$((…))`, `$[…]`,
 *   `for ((…))` and `${…}` beyond a plain `${NAME}` (with it `${x:=y}` and
 *   `${x=y}`) are openers {@see ShellWords} reports and every grant refuses
 *   unless it spells them; so are `$(…)`, `<(…)` and a here-document;
 * - `select`, `coproc`, `[[ … ]]` (`-v`, `-eq`, `BASH_REMATCH`), `case`,
 *   a function: outside the grammar of {@see ShellCompound} and on no list;
 * - `NAME=value` and the builtins: on no list of read-only commands. Under a
 *   grant of the user (`Bash(printf *)`) such a command runs, and
 *   {@see reachesLaterCommands()} says whether the reads after it still do.
 *   `eval` and `source` run any code: who grants them has granted that.
 */
final class ShellAssignments
{
    /** Builtins whose operands are `NAME` or `NAME=value`, with the options that change nothing about that. */
    private const DECLARING = ['export', 'readonly', 'declare', 'typeset', 'local', 'unset'];

    /** `read` and `mapfile`: the options that take a value, and the one naming an array. */
    private const READING = ['read' => 'dinNptu', 'mapfile' => 'dnOsu', 'readarray' => 'dnOsu'];

    private function __construct()
    {
    }

    /**
     * Can this simple command, run in the shell the rest of the line runs in,
     * set a name that is not plain? Yes when its words do not show it. A `cd`
     * is not judged here: its callers follow where it leads.
     *
     * @param list<string>                          $words
     * @param list<bool>                            $flags   {@see ShellWords::$expandable}
     * @param list<list<array{0: int, 1: bool}>>    $dollars {@see ShellWords::$dollars}
     * @param string                                $source  {@see ShellWords::$sources}
     */
    public static function reachesLaterCommands(array $words, array $flags, array $dollars, string $source = ''): bool
    {
        // `NAME=value` in front of a command is that command's alone; standing
        // by itself it is the shell's.
        $names = [];
        while (preg_match('/^(\w+(?:\[.*?\])?)\+?=/s', $words[0] ?? '', $match) === 1) {
            $names[] = $match[1];
            [$words, $flags, $dollars] = [array_slice($words, 1), array_slice($flags, 1), array_slice($dollars, 1)];
        }
        if ($words === []) {
            return !self::arePlain($names);
        }
        $program = $words[0];
        if (\in_array($program, ['command', 'builtin'], true) && \count($words) > 1) {
            return self::reachesLaterCommands(array_slice($words, 1), array_slice($flags, 1), array_slice($dollars, 1));
        }
        if (($flags[0] ?? true) && $program !== '[') {
            return true; // `$x` can be any of them
        }
        $args = array_slice($words, 1);
        $argFlags = array_slice($flags, 1);

        return match (true) {
            $program === 'pushd', $program === 'popd' => true,
            \in_array($program, self::DECLARING, true) => self::declarationReaches($args, $argFlags, array_slice($dollars, 1), strpbrk($source ?: '"', '\'"\\') === false),
            isset(self::READING[$program]) => self::readingReaches($program, $args, $argFlags),
            $program === 'printf' => self::printfReaches($args, $argFlags),
            $program === 'wait' => self::namedByReaches('p', $args, $argFlags, false),
            $program === 'getopts' => ($argFlags[1] ?? true) || !LoopNames::isPlain($args[1] ?? ''),
            // Arithmetic, which also evaluates what the variables in it hold.
            $program === 'let' => $args === [] || preg_grep('/^[A-Za-z_]\w*=\d+$/D', $args, PREG_GREP_INVERT) !== []
                || !self::arePlain(array_map(static fn (string $arg): string => strstr($arg, '=', true) ?: '', $args)),
            $program === 'test', $program === '[' => self::testReaches($args, $argFlags, array_slice($dollars, 1)),
            default => false,
        };
    }

    /**
     * @param list<string>                       $args
     * @param list<bool>                         $flags
     * @param list<list<array{0: int, 1: bool}>> $dollars
     * @param bool                               $unquoted nothing is quoted: bash takes `NAME=…` for an
     *        assignment, and leaves what its value expands to in one piece
     */
    private static function declarationReaches(array $args, array $flags, array $dollars, bool $unquoted): bool
    {
        foreach ($args as $index => $arg) {
            // `-i` makes values arithmetic, `-n` makes the name another one.
            if (preg_match('/^-(?:[xgrpfv]+|-)$/D', $arg) === 1) {
                continue;
            }
            if (($flags[$index] ?? true) && !($unquoted && preg_match('/^\w+\+?=/', $arg) === 1)
                && self::canBecomeOtherWords($arg, $dollars[$index] ?? [])) {
                return true;
            }
            if (preg_match('/^(\w+)(?:\+?=.*)?$/Ds', $arg, $match) !== 1 || !LoopNames::isPlain($match[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $args
     * @param list<bool>   $flags
     */
    private static function readingReaches(string $program, array $args, array $flags): bool
    {
        if (\in_array(true, $flags, true)) {
            return true;
        }
        $names = [];
        $valued = self::READING[$program];
        while (preg_match('/^-./', $args[0] ?? '') === 1) {
            $option = array_shift($args);
            if ($option === '--') {
                break;
            }
            if (preg_match('/^-[ersE' . ($program === 'read' ? '' : 't') . ']*(?:([a' . $valued . '])(.*))?$/Ds', $option, $match) !== 1) {
                return true; // `mapfile -C` runs a command, the rest nobody has looked at
            }
            if (($match[1] ?? '') !== '') {
                $value = ($match[2] ?? '') !== '' ? $match[2] : (string) array_shift($args);
                if ($match[1] === 'a') {
                    $names[] = $value;
                }
            }
        }

        // With no name it is REPLY or MAPFILE, which nothing obeys.
        return !self::arePlain([...$names, ...$args]);
    }

    /**
     * Does the option $letter of `printf` or `wait` name a variable that is not
     * plain? $settled: the first argument shows that no option is given.
     *
     * @param list<string> $args
     * @param list<bool>   $flags
     */
    private static function namedByReaches(string $letter, array $args, array $flags, bool $settled): bool
    {
        if ($settled) {
            return false;
        }
        foreach ($args as $index => $arg) {
            if ($flags[$index] ?? true) {
                return true;
            }
            if ($arg === '--' || !str_starts_with($arg, '-')) {
                return false;
            }
            $at = strpos($arg, $letter);
            if ($at !== false) {
                $rest = substr($arg, $at + 1);

                return $rest !== ''
                    ? !LoopNames::isPlain($rest)
                    : ($flags[$index + 1] ?? true) || !LoopNames::isPlain($args[$index + 1] ?? '');
            }
        }

        return false;
    }

    /**
     * @param list<string> $args
     * @param list<bool>   $flags
     */
    private static function printfReaches(array $args, array $flags): bool
    {
        if (self::namedByReaches('v', $args, $flags, !str_contains(($flags[0] ?? false) ? '-$`*?[{' : '-', $args[0][0] ?? '-'))) {
            return true;
        }
        while (str_starts_with($args[0] ?? '', '-')) {
            $option = $args[0];
            $taken = preg_match('/^-[^v-]*v$/D', $option) === 1 ? 2 : 1;
            [$args, $flags] = [array_slice($args, $taken), array_slice($flags, $taken)];
            if ($option === '--') {
                break;
            }
        }

        return self::formatReaches($args, $flags);
    }

    /**
     * Can `printf FORMAT ARG…` set a name that is not plain? A `%n` in the
     * format stores how much is written so far in the variable its argument
     * names. Bash uses a format again while arguments are left, so any of them
     * can be the one. Yes when the format cannot be read.
     *
     * @param list<string> $words the format and what follows it
     * @param list<bool>   $flags whether bash can still change the word
     */
    public static function formatReaches(array $words, array $flags): bool
    {
        if ($words === []) {
            return false;
        }
        if ($flags[0] ?? true) {
            return true;
        }
        // `%%` is a percent sign. Between the `%` and the letter stand flags,
        // width, precision and size; an escape there ends the conversion.
        preg_match_all('/%(?:%|[^A-Za-z%\\\\]*[hjlLtz]*(n)?)/', $words[0], $found);
        if (!\in_array('n', $found[1], true)) {
            return false;
        }

        // A number, for a `*` or a `%d`, names nothing.
        return \in_array(true, array_slice($flags, 1), true)
            || !self::arePlain(preg_grep('/^\d+$/D', array_slice($words, 1), PREG_GREP_INVERT) ?: []);
    }

    /**
     * `[ -v 'a[PATH=1]' ]` evaluates the subscript.
     *
     * @param list<string>                       $args
     * @param list<bool>                         $flags
     * @param list<list<array{0: int, 1: bool}>> $dollars
     */
    private static function testReaches(array $args, array $flags, array $dollars): bool
    {
        foreach ($args as $index => $arg) {
            $next = $flags[$index + 1] ?? false;
            if ($flags[$index] ? $next || self::canBecomeOtherWords($arg, $dollars[$index] ?? [])
                : $arg === '-v' && ($next || str_contains($args[$index + 1] ?? '', '['))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Can bash make several words, or a file's name, of this one? Not when all
     * that is replaced in it are variables in double quotes.
     *
     * @param list<array{0: int, 1: bool}> $dollars
     */
    private static function canBecomeOtherWords(string $word, array $dollars): bool
    {
        return $dollars === [] || strpbrk($word, '*?[{') !== false || \in_array(false, array_column($dollars, 1), true);
    }

    /** @param list<string> $names */
    private static function arePlain(array $names): bool
    {
        return array_filter($names, static fn (string $name): bool => !LoopNames::isPlain($name)) === [];
    }
}
