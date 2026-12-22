<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\StagePreset;
use SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Support\PosixShellQuote;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;

/**
 * Which stages of a plan written in the call stay under the lists of the agent
 * that wrote it.
 *
 * A stage may name its own `tools:`, and in a workflow the user saved those are
 * the user's word. In a plan the model writes they are the model's, so an agent
 * limited to `Bash(git log*)` could write `tools: [Bash]` and have any command
 * run. Such a stage is held to its own lists AND to its author's.
 *
 * A preset is a file the user wrote, so a stage that takes its tools from one
 * keeps them, like an agent started with `Task`. The exceptions are an agent the
 * author's `Task(...)` rules refuse, and a preset that ships with the program
 * when the author may not start it.
 */
final readonly class CallPlanLimits
{
    public function __construct(
        private SubAgentGrantHook $author,
    ) {}

    /** Whether $task, with the preset merged into it, is also held to the author's lists. */
    public function hold(WorkflowTask $task, ?StagePreset $preset): bool
    {
        if ($preset === null || $task->toolsSet) {
            return true;
        }
        if ($this->author->refusalOf(new ToolCall(TaskTool::NAME, ['agent' => $preset->name])) === null) {
            return false;
        }

        return $preset->agent->sourcePath === null || $this->authorNamesTask();
    }

    /**
     * Why the author may not have the program $argv run in $cwd, or null.
     *
     * @param list<string> $argv
     */
    public function refusalOfCommand(array $argv, ?string $root, ?string $cwd = null): ?string
    {
        // Quoted as a shell would need it: `a b` as one argument is not `a` with `b`.
        $line = static fn (array $words): string => implode(' ', array_map(
            static fn (string $word): string => preg_match('#^[\w@%+=:,./-]+$#D', $word) === 1 ? $word : PosixShellQuote::quote($word),
            $words,
        ));
        // The same words touch other files in another directory.
        $command = ($cwd === null ? '' : $line(['cd', $cwd]) . ' && ') . $line($argv);

        return $this->author->refusalOf(new ToolCall('Bash', ['command' => $command]), $root);
    }

    /** Whether the author's lists say anything about starting agents. */
    private function authorNamesTask(): bool
    {
        $agent = $this->author->agent();
        foreach ([...$agent->tools, ...$agent->disallowedTools] as $entry) {
            $rule = new PermissionRule((string) $entry, PermissionAction::Allow);
            if (PermissionRule::matchesToolName($rule->toolNamePattern(), TaskTool::NAME)) {
                return true;
            }
        }

        return false;
    }
}
