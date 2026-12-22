<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\ScopedBashGrant;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\ShellWords;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * The narrowest `Bash(...)` pattern that lets a command run, for a message
 * that tells its reader what to add.
 *
 * Whoever adds it grants it to every agent of the session, so a pattern that
 * would let any program or any code run is not one: `Bash(bash -c *)` is
 * `Bash(*)`. None is offered either when the pattern would not match the line
 * after all.
 */
final class CommandRule
{
    /** Programs that run what their arguments say, by the start of their names. */
    private const RUNS_ANYTHING = '#(?:^|/)(?:(?:ba|da|z|k|c|fi)?sh|php|python|node|nodejs|ruby|perl|deno|bun|lua|awk|gawk|env|sudo|doas|nohup|timeout|xargs|nice|ionice|time|setsid|stdbuf|command|exec|eval|ssh)[\d.]*$#';

    /** Programs whose second word is the command. */
    private const HAS_SUBCOMMANDS = ['git', 'composer', 'npm', 'docker', 'gh'];

    /** Those of them that only start another program, which their arguments name. */
    private const STARTS_ANOTHER = '#(?:^|/)(?:env|sudo|doas|nohup|timeout|xargs|nice|ionice|time|setsid|stdbuf|command|exec)$#';

    /** Those whose every argument may be code. */
    private const ALL_CODE = '#(?:^|/)(?:eval|ssh)$#';

    /** Options of theirs that take the next word: `bash -o pipefail -c ...`, `awk -v a=1 ...`. */
    private const OPTIONS_WITH_VALUE = ['-o', '-O', '-d', '-v', '-F', '-W', '-X', '-I', '-S', '-u', '-n', '-k', '-s'];

    private const TOKEN = '/\{\{[^{}]*\}\}/';

    private function __construct() {}

    /** The pattern for one known line; null when no pattern can match it. */
    public static function line(string $line): ?string
    {
        return self::matches($line, $line) ? "Bash({$line})" : null;
    }

    /**
     * The pattern for a command some of whose words are filled in at run time:
     * every word up to the first of those, then `*`.
     *
     * @param list<string> $argv
     */
    public static function template(array $argv, ?string $cwd = null, ?string $root = null): ?string
    {
        $literal = [];
        foreach ($argv as $word) {
            if (preg_match(self::TOKEN, $word) === 1) {
                break;
            }
            $literal[] = $word;
        }
        if ($literal === [] || self::leavesTheProgramOpen($literal)) {
            return null;
        }
        $filled = \count($literal) < \count($argv);
        $fill = static fn (?string $text): ?string => $text === null ? null : preg_replace(self::TOKEN, 'x', $text);
        $directory = '';
        if ($cwd !== null) {
            // The guards read `cd ./dir && command`; see literalLine().
            $line = (string) CommandStageRunner::literalLine(['command' => ['x'], 'cwd' => $fill($cwd)], $root);
            $directory = substr($line, 0, -1);
            if (preg_match(self::TOKEN, $cwd) === 1) {
                $directory = 'cd ./' . preg_replace(self::TOKEN, '*', (string) preg_replace('#^(\./+)+|/+$#', '', $cwd)) . ' && ';
            }
        }
        $pattern = $directory . CommandStageRunner::commandLine($literal) . ($filled ? ' *' : '');
        $line = CommandStageRunner::literalLine(['command' => array_map($fill, $argv), 'cwd' => $fill($cwd)], $root);

        return $line !== null && self::matches($pattern, $line) ? "Bash({$pattern})" : null;
    }

    /**
     * The patterns $line needs, one for each command it joins that $grant does
     * not cover yet, each tried against that command; null when no pattern can
     * allow it, for a `$(...)`, a file written with `>` and the like.
     *
     * @return ?list<string>
     */
    public static function patterns(string $line, ?ScopedBashGrant $grant = null, ?string $root = null): ?array
    {
        $parsed = ShellWords::parse($line);
        if (!$parsed->complete || $parsed->substitutions !== [] || \in_array('&', $parsed->operators, true)) {
            return null;
        }
        $patterns = [];
        foreach ($parsed->sources as $part) {
            $part = trim($part);
            if ($part === '' || $grant?->covers($part, $root) === true) {
                continue;
            }
            $words = preg_split('/\s+/', $part) ?: [];
            // `git *` would grant push with status, and `git -C dir *` the same.
            $length = \in_array($words[0] ?? '', self::HAS_SUBCOMMANDS, true) ? 2 : 1;
            while ($length > 1 && (str_starts_with($words[$length - 1] ?? '', '-') || \in_array($words[$length - 2] ?? '', ['-C', '-c'], true))) {
                $length++;
            }
            $pattern = null;
            for (; $pattern === null && $length < \count($words); $length++) {
                $pattern = self::template([...\array_slice($words, 0, $length), '{{more}}']);
                $pattern = $pattern !== null && self::covers($pattern, $part) ? $pattern : null;
            }
            $pattern ??= self::line($part);
            if ($pattern === null || !self::covers($pattern, $part)) {
                return null;
            }
            $patterns[$pattern] = true;
        }

        return array_map('strval', array_keys($patterns));
    }

    /**
     * The words of $argv that say what runs: the program, whatever a wrapper
     * such as `env` starts, and the script or the code of an interpreter with
     * the options before it. `sh -c 'x "$1"' sh VALUE` takes VALUE as data.
     *
     * @param list<string> $argv
     * @return list<string>
     */
    public static function codeWords(array $argv): array
    {
        $code = [];
        $program = true;
        $valueNext = false;
        foreach ($argv as $i => $word) {
            $code[] = $word;
            if ($valueNext) {
                $valueNext = false;
            } elseif ($program) {
                if (preg_match(self::ALL_CODE, $word) === 1) {
                    return $argv;
                }
                if (preg_match(self::STARTS_ANOTHER, $word) === 1 || preg_match('/^(?:-.*|[\d.]+[smhd]?|\w+=.*)$/s', $word) === 1) {
                    $valueNext = \in_array($word, self::OPTIONS_WITH_VALUE, true);
                    continue;
                }
                $program = false;
                if (preg_match(self::RUNS_ANYTHING, $word) !== 1) {
                    break;
                }
            } elseif (str_starts_with($word, '-')) {
                $valueNext = \in_array($word, self::OPTIONS_WITH_VALUE, true);
            } else {
                break;
            }
        }
        // `find . -exec PROGRAM`.
        foreach ($argv as $i => $word) {
            if (\in_array($word, ['-exec', '-execdir', '-ok', '-okdir'], true)) {
                array_push($code, ...self::codeWords(\array_slice($argv, $i + 1)));
            }
        }

        return $code;
    }

    private static function covers(string $pattern, string $command): bool
    {
        return ScopedBashGrant::from([$pattern], [])?->covers($command, null) === true;
    }

    /**
     * Whether these words, with anything after them, could run anything: they
     * end before the script or the program that an interpreter or a wrapper
     * such as `env` is given.
     *
     * @param list<string> $words
     */
    private static function leavesTheProgramOpen(array $words): bool
    {
        $open = false;
        $valueNext = false;
        foreach ($words as $word) {
            if ($valueNext) {
                $valueNext = false;
            } elseif (preg_match(self::RUNS_ANYTHING, $word) === 1) {
                $open = true;
            } elseif ($open && str_starts_with($word, '-')) {
                $valueNext = $word === '-d';
            } elseif ($open && preg_match('/^(?:[\d.]+[smhd]?|\w+=.*)$/', $word) !== 1) {
                $open = false;
            }
        }

        return $open;
    }

    private static function matches(string $pattern, string $line): bool
    {
        return (new PermissionRule("Bash({$pattern})", PermissionAction::Allow))->matches(new ToolCall(Bash::NAME, ['command' => $line]));
    }
}
