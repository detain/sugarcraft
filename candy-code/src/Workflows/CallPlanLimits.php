<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\StagePreset;
use SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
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

    /** Why the author may not have $line run, the shell line the session's guards read too, or null. */
    public function refusalOfCommand(string $line, ?string $root): ?string
    {
        return $this->author->refusalOf(new ToolCall('Bash', ['command' => $line]), $root);
    }

    /** @return list<string> what the author's `tools:` allows, as it is written there */
    public function patterns(): array
    {
        return array_values(array_map('strval', $this->author->agent()->tools));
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
