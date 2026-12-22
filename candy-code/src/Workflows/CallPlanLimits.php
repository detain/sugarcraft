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
 *
 * A workflow the user saved keeps its lists. Only where the caller's own words
 * could say what a command runs, or are all an agent is told, does the caller's
 * list bind there too ({@see CallerWords}): else `{cmd: "make publish"}` in the
 * context would be a way around it.
 */
final readonly class CallPlanLimits
{
    public function __construct(
        private SubAgentGrantHook $author,
        /** The caller's words in a workflow the user saved; null for a plan the caller wrote. */
        private ?CallerWords $words = null,
    ) {}

    /**
     * Whether the command $argv of $stage is held to the author's lists.
     *
     * @param list<string> $argv as the plan has it, `{{tokens}}` and all
     * @param ?string $cwd as the plan has it
     * @param ?string $root the project's directory
     * @param ?list<string> $filled $argv as it is run, once that is known
     * @param ?string $step the step of the map $stage it is, or null
     */
    public function bind(array $argv, string $stage, ?string $cwd = null, ?string $root = null, ?array $filled = null, ?string $step = null): bool
    {
        return $this->words === null || $this->words->command($argv, $stage, $cwd, $root, $filled, $step);
    }

    /**
     * What of these holds inside $inner, the workflow that $stage includes and
     * hands $with: a file the user saved, in which only the caller's words are
     * the caller's.
     *
     * @param array<array-key, mixed> $with
     */
    public function inside(Workflow $inner, array $with, string $stage): self
    {
        return new self($this->author, CallerWords::in($inner, $this->words === null ? array_map('strval', array_keys($with)) : $this->words->handedOn($with, $stage)));
    }

    /** Whether the plan is a workflow the user saved. */
    public function saved(): bool
    {
        return $this->words !== null;
    }

    /** Whether $task, with the preset merged into it, is also held to the author's lists. */
    public function hold(WorkflowTask $task, ?StagePreset $preset, string $stage = ''): bool
    {
        if ($this->words !== null && !$this->words->areAll($task->prompt, $stage, $task->input['from'] ?? [])) {
            return false;
        }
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
        $why = $this->author->refusalOf(new ToolCall('Bash', ['command' => $line]), $root);

        return $why === null || $this->words === null ? $why : $why . '. The context, or an output made from it, fills in this command where it may say what runs, so it is held to the lists of the agent that starts the workflow';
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
