<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/** A kind of tool that makes other limits of a policy pointless. */
enum PolicyWarning : string
{
    case Shell = 'shell';
    case Write = 'write';
    case Read = 'read';
    case Sessions = 'sessions';

    /** @return list<string> the host's tools of this kind */
    private function tools(): array
    {
        return match ($this) {
            self::Shell => ['Bash', 'PtyRun', 'ShellSend', 'Script'],
            self::Write => ['Write', 'Edit', 'NotebookEdit', 'ApplyPatch'],
            self::Read => ['Read', 'Grep', 'Glob', 'Ls'],
            self::Sessions => ['Recall', 'SendMessage', 'Memory', 'Team', 'BoardPost', 'SkillWorkshop'],
        };
    }

    /**
     * The tools of each kind that a policy lets through.
     *
     * A file tool counts when its pattern has no path, or one that covers $ownFile,
     * a file of the bot's own configuration. A shell counts whatever its pattern
     * says, because most programs can start another one.
     *
     * @return array<string, list<string>> kind => tools, only kinds that apply
     */
    public static function in(AccessPolicy $policy, string $ownFile): array
    {
        $found = [];
        foreach (self::cases() as $kind) {
            $isFile = $kind === self::Write || $kind === self::Read;
            $tools = \array_values(\array_filter(
                $kind->tools(),
                static fn (string $tool): bool => self::names($policy->tools, $tool, $isFile ? $ownFile : null)
                    && !self::deniesAll($policy->deny, $tool),
            ));
            if ($tools !== []) {
                $found[$kind->value] = $tools;
            }
        }

        return $found;
    }

    /** @param list<string> $patterns */
    private static function names(array $patterns, string $tool, ?string $file): bool
    {
        foreach ($patterns as $pattern) {
            $argument = ToolPattern::argument($pattern);
            if (\fnmatch(ToolPattern::name($pattern), $tool)
                && ($file === null || $argument === null || \fnmatch($argument, $file))) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $patterns */
    private static function deniesAll(array $patterns, string $tool): bool
    {
        foreach ($patterns as $pattern) {
            if (ToolPattern::argument($pattern) === null && \fnmatch(ToolPattern::name($pattern), $tool)) {
                return true;
            }
        }

        return false;
    }
}
