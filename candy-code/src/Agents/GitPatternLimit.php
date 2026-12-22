<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\ShellSubjectTools;
use SugarCraft\Code\Permissions\ShellWords;
use SugarCraft\Code\ToolCall;

/**
 * What the `*` of a preset's `Bash(git log*)` does not include: git options
 * that make a reading command write a file (`--output`) or run the program a
 * configuration names (`--ext-diff`). A preset's author who writes `git log*`
 * asks for the log, so the options count only where the pattern names them.
 *
 * Read by {@see AgentManager::grantRefusalFor()} and {@see ScopedBashGrant}
 * for an agent's own `tools` list; a user's allow rules are not changed by it.
 */
final class GitPatternLimit
{
    private const OPTIONS = ['--output', '--ext-diff'];

    /**
     * Subcommands that know neither option, so a word of theirs that only
     * looks like one (a commit message, a pattern of file names) is let be.
     */
    private const WITHOUT_THEM = [
        'add', 'blame', 'branch', 'checkout', 'cherry-pick', 'clean', 'clone', 'commit', 'fetch', 'grep', 'init',
        'ls-files', 'merge', 'mv', 'pull', 'push', 'rebase', 'remote', 'reset', 'restore', 'revert', 'rm', 'status',
        'switch', 'tag', 'worktree',
    ];

    /** Options of git itself that take the next word as their value. */
    private const VALUED_GLOBALS = ['-C', '-c', '--git-dir', '--work-tree', '--namespace', '--super-prefix', '--config-env'];

    /**
     * Options without a value, after which `--` really ends the options:
     * behind any other (`-S --`), git reads the `--` as the value.
     */
    private const FLAGS = [
        '--all', '--cached', '--follow', '--graph', '--name-only', '--name-status', '--no-merges', '--no-patch',
        '--numstat', '--oneline', '--patch', '--reverse', '--shortstat', '--staged', '--stat', '-p', '-s', '-w',
    ];

    /**
     * Whether $rule matches a line of $call only through its wildcard, for a
     * git command that has, or may expand to have, one of the options.
     */
    public static function exceeds(PermissionRule $rule, ToolCall $call): bool
    {
        $pattern = $rule->argumentPattern();
        $command = ShellSubjectTools::covers($call->name) ? ($call->arguments['command'] ?? null) : null;
        if ($pattern === null || strpbrk($pattern, '*?[') === false || !is_string($command)) {
            return false;
        }

        return array_filter(
            self::optionsIn($command),
            static fn (string $option): bool => !str_contains($pattern, $option),
        ) !== [];
    }

    /**
     * The options a line's git commands have or may have.
     *
     * @return list<string>
     */
    public static function optionsIn(string $command): array
    {
        $found = [];
        $parsed = ShellWords::parse($command);
        foreach ($parsed->commands as $index => $words) {
            $git = null;
            foreach ($words as $at => $word) {
                if (basename($word) === 'git') {
                    $git = $at;
                    break;
                }
            }
            if ($git === null || in_array(self::subcommand(array_slice($words, $git + 1)), self::WITHOUT_THEM, true)) {
                continue;
            }
            for ($at = $git + 1, $end = \count($words); $at < $end; $at++) {
                $word = $words[$at];
                if ($word === '--' && self::endsOptions($words[$at - 1])) {
                    break;
                }
                if (self::mayBecomeAnOption($word, $parsed->expandable[$index][$at] ?? true)) {
                    return self::OPTIONS;
                }
                $name = explode('=', $word, 2)[0];
                foreach (self::OPTIONS as $option) {
                    // git takes any unambiguous beginning of a long option.
                    if (strlen($name) > 2 && str_starts_with($option, $name)) {
                        $found[$option] = $option;
                    }
                }
            }
        }

        return array_values($found);
    }

    /** @param list<string> $words the words after `git` */
    private static function subcommand(array $words): ?string
    {
        while ($words !== []) {
            $word = array_shift($words);
            if (in_array($word, self::VALUED_GLOBALS, true)) {
                array_shift($words);
            } elseif (!str_starts_with($word, '-')) {
                return $word;
            }
        }

        return null;
    }

    private static function endsOptions(string $previous): bool
    {
        return !str_starts_with($previous, '-')
            || in_array($previous, self::FLAGS, true)
            || preg_match('/^-\d+$|^--[a-z-]+=/', $previous) === 1;
    }

    /** Whether the shell can turn $word into other words, one of which is an option. */
    private static function mayBecomeAnOption(string $word, bool $expandable): bool
    {
        // `HEAD@{1}` and `@{upstream}` are git's own and no expansion.
        $word = (string) preg_replace('/@\{[^{},$]*\}/', '', $word);

        // A variable's value is split into words, so what precedes it proves nothing.
        return $expandable && (str_contains($word, '$')
            || (str_contains($word, '{') && str_contains($word, '-'))
            || in_array($word[0] ?? '', ['-', '*', '?', '['], true) && strpbrk($word, '*?[') !== false);
    }
}
