<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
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
