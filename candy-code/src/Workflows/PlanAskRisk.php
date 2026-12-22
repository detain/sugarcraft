<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\AskFreeGrant;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\DelegatesToEngine;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\ToolCall;

/**
 * Could any stage of a plan put a permission question? Asked before a run is
 * handed to the session daemon, which has no turn to ask into.
 *
 * It answers from the whole plan, whatever its stages are: every task at any
 * depth, and the plans its `uses:` stages include. A task is judged as the
 * executor judges it before a fork ({@see AskFreeGrant}): by the tools that
 * will be on its wire, by its own `tools:` scopes, and under its preset's mode
 * when that is stricter.
 *
 * A COMMAND STAGE NEVER ASKS. A question about its command is a refusal, here
 * and in the daemon alike. What differs is the gate: the daemon's has no
 * "always" of this session and no skill's grant for this turn, and a launch
 * configured stricter keeps its own mode. A command that runs only under the
 * gate here stays here.
 */
final class PlanAskRisk
{
    /**
     * @param list<Tool> $tools the session's tools
     * @param ?PermissionGate $gate the session's gate
     * @param ?PermissionGate $daemon the gate the daemon would judge commands by ({@see \SugarCraft\Code\Background\DelegatedPermissionGate::foresee()})
     * @param \Closure(WorkflowTask): ?PermissionGate $gateOf the gate the task's agent carries
     * @param \Closure(string): Workflow $include an included plan, its presets merged
     */
    public function __construct(
        private readonly array $tools,
        private readonly ?PermissionGate $gate,
        private readonly \Closure $gateOf,
        private readonly \Closure $include,
        private readonly ?string $root = null,
        private readonly ?PermissionGate $daemon = null,
    ) {}

    /** Why $workflow (its presets merged) could ask, naming the stage; null when it cannot. */
    public function reason(Workflow $workflow): ?string
    {
        // Bypass answers every question before it is put.
        return $this->gate?->mode()->isBypass() === true ? null : $this->walkPlan($workflow, [$workflow->name]);
    }

    /** @param list<string> $chain the plans around this one */
    private function walkPlan(Workflow $workflow, array $chain): ?string
    {
        foreach ($workflow->stages as $stage) {
            if (!is_array($stage)) {
                return 'a stage that is not a declaration cannot be judged';
            }
            $label = (string) ($stage['name'] ?? '?');
            $why = $this->walk($stage);
            if ($why !== null) {
                return sprintf('stage "%s" %s', $label, $why);
            }
            $name = $stage['uses'] ?? null;
            // A cycle or a chain that is too deep is refused before it asks.
            if (!is_string($name) || in_array($name, $chain, true) || count($chain) >= WorkflowEngine::MAX_USES_DEPTH) {
                continue;
            }
            try {
                $inner = ($this->include)($name);
            } catch (\Throwable $e) {
                return sprintf('stage "%s" includes "%s", which cannot be judged: %s', $label, $name, $e->getMessage());
            }
            $why = $this->walkPlan($inner, [...$chain, $name]);
            if ($why !== null) {
                return sprintf('stage "%s" includes "%s", whose %s', $label, $name, $why);
            }
        }

        return null;
    }

    private function walk(mixed $node): ?string
    {
        if ($node instanceof WorkflowTask) {
            return $this->taskRisk($node);
        }
        if (!is_array($node)) {
            return null;
        }
        if (($node['type'] ?? null) === 'command') {
            return $this->commandRisk($node);
        }
        foreach ($node as $child) {
            $why = $this->walk($child);
            if ($why !== null) {
                return $why;
            }
        }

        return null;
    }

    private function taskRisk(WorkflowTask $task): ?string
    {
        if ($task->declaresNoTools()) {
            return null;
        }
        $names = [];
        foreach ($task->tools as $declaration) {
            if (!is_string($declaration) || !PermissionRule::isWellFormedPattern($declaration)) {
                return 'declares a tool that cannot be judged';
            }
            $names[] = WorkflowEngine::declaredToolName($declaration);
        }
        $tools = array_values(array_filter(
            $this->tools,
            static function (Tool $tool) use ($names): bool {
                // A stage agent is never given a tool that delegates.
                if ($tool instanceof DelegatesToEngine) {
                    return false;
                }
                foreach ($names as $name) {
                    if (PermissionRule::matchesToolName($name, $tool->name())) {
                        return true;
                    }
                }

                return $names === [];
            },
        ));

        return AskFreeGrant::askRisk($tools, [$this->gate, ($this->gateOf)($task)], $task->tools);
    }

    /** @param array<array-key, mixed> $command */
    private function commandRisk(array $command): ?string
    {
        $answers = $this->gate !== null && ($this->gate->sessionRules() !== [] || $this->gate->hasTurnGrants());
        $elsewhere = $this->daemon ?? $this->gate?->withSessionRules([])->withTurnGrants([], []);
        $stricter = $elsewhere !== null && $elsewhere->mode() !== $this->gate?->mode();
        if ($this->gate === null || $elsewhere === null || (!$answers && !$stricter)) {
            return null;
        }
        $only = $stricter
            ? "this session's {$this->gate->mode()->value} mode, not the background's {$elsewhere->mode()->value},"
            : 'an answer you gave in this session';
        $line = CommandStageRunner::literalLine($command);
        if ($line === null) {
            return "runs a command that is known only at run time, and {$only} may be what allows it";
        }
        $call = new ToolCall(Bash::NAME, ['command' => $line]);

        return $this->gate->foresee($call, $this->root) !== PermissionDecision::Deny
            && $this->gate->foresee($call, $this->root) !== PermissionDecision::Ask
            && $elsewhere->foresee($call, $this->root) !== PermissionDecision::Allow
                ? "runs `{$line}`, which only {$only} allows"
                : null;
    }
}
