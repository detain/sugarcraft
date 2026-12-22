<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Skills\SkillPromptLine;
use SugarCraft\Code\Skills\SkillSource;
use SugarCraft\Code\Support\HomeDirectory;

/**
 * How a roster agent will run, stated for the model that dispatches it: its
 * isolation, whether it can write, its step cap and its model.
 *
 * The dispatching model used to learn these only by failing. A reviewer
 * preset with `isolation: worktree`, `permissionMode: plan` and no
 * Write/Edit was briefed to "write your verdict to /tmp/x" and to read files
 * in the main checkout; every such call was refused inside the run, and the
 * verdicts were lost. Stating the profile on the Task roster and in the
 * background "running" result lets the dispatcher brief to the jail.
 */
final class AgentRunProfile
{
    /** The tools that write files; a grant holding none of them is read-only. */
    private const WRITE_TOOLS = ['Write', 'Edit', 'ApplyPatch', 'NotebookEdit'];

    private function __construct()
    {
    }

    /**
     * $agents in the order a dispatcher should read them: written for this
     * project, written by the user for every project, shipped with the
     * program, imported from another program's files; by name inside each.
     *
     * @param list<Agent> $agents
     *
     * @return list<Agent>
     */
    public static function ownFirst(array $agents): array
    {
        $home = HomeDirectory::resolved();
        $rank = static fn (Agent $agent): int => match (true) {
            $agent->source !== SkillSource::Native => 3,
            $agent->sourcePath === null => 2,
            $home !== null && str_starts_with($agent->sourcePath, $home . '/.candy-code/') => 1,
            default => 0,
        };
        usort($agents, static fn (Agent $a, Agent $b): int => $rank($a) <=> $rank($b) ?: strcmp($a->name, $b->name));

        return $agents;
    }

    /**
     * The traits, in a fixed order: isolation, write access, step cap, model.
     *
     * @return list<string>
     */
    public static function traits(Agent $agent): array
    {
        $traits = [];
        if ($agent->isolation === Isolation::Worktree) {
            $traits[] = 'worktree-isolated';
        }
        if ($agent->permissionMode === PermissionMode::Plan) {
            $traits[] = 'read-only: plan mode';
        } elseif (!self::grantsAWriteTool($agent)) {
            // Bash writes files too, so an agent holding it is not read-only
            // for want of Write and Edit: say what it can do.
            $traits[] = self::grants($agent, 'Bash') ? 'no Write or Edit, but Bash can write' : 'read-only: no Write or Edit';
        } else {
            $traits[] = 'can write';
        }
        if ($agent->maxTurns !== null) {
            $traits[] = $agent->maxTurns . ' step' . ($agent->maxTurns === 1 ? '' : 's');
        }
        $traits[] = $agent->inheritsModel || in_array($agent->model, ['', 'inherit'], true)
            ? 'session model'
            : 'model ' . SkillPromptLine::field($agent->model);

        return $traits;
    }

    /**
     * The sentence a dispatcher reads when an isolated run starts in the
     * background, before its worktree exists; null for a run that is not
     * isolated. $parentRoot is the checkout the run is delegated from.
     */
    public static function jailNote(Agent $agent, ?string $parentRoot): ?string
    {
        if ($agent->isolation !== Isolation::Worktree) {
            return null;
        }

        $bash = self::grants($agent, 'Bash');

        return sprintf(
            'Sub-agent "%s" runs isolated in a git worktree of its own: its Read, Grep, Glob and Ls also reach %s'
            . ' read-only (other runs\' worktrees excepted), and it writes only in the worktree and a private scratch'
            . ' directory%s that outlives the worktree for a while%s%s. Brief it with paths it can reach, and ask for its'
            . ' findings in its final report, or in a file in its scratch directory when you read it in this session'
            . ' (the report names that directory, which is temporary).',
            SkillPromptLine::field($agent->name),
            $parentRoot === null ? 'this checkout' : 'this checkout ' . $parentRoot,
            $bash ? ' ($TMPDIR)' : '',
            $agent->permissionMode === PermissionMode::Plan || !self::grantsAWriteTool($agent)
                ? ' (it has no Write or Edit tool)'
                : '',
            $bash ? '; a Bash command of its that names a path outside those is refused' : '',
        );
    }

    /**
     * Whether the agent's grant can reach a file-writing tool: no declared
     * `tools` means it inherits them all; a declaration must name one, and an
     * unscoped denial removes it.
     */
    private static function grantsAWriteTool(Agent $agent): bool
    {
        foreach (self::WRITE_TOOLS as $tool) {
            if (self::grants($agent, $tool)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the agent's grant reaches $tool: no declared `tools` means it
     * inherits them all; a declaration must name it, and an unscoped denial
     * removes it.
     */
    private static function grants(Agent $agent, string $tool): bool
    {
        $granted = $agent->tools === [];
        foreach ($agent->tools as $declaration) {
            $rule = self::rule($declaration, PermissionAction::Allow);
            if ($rule !== null && PermissionRule::matchesToolName($rule->toolNamePattern(), $tool)) {
                $granted = true;

                break;
            }
        }
        foreach ($agent->disallowedTools as $denial) {
            $rule = self::rule($denial, PermissionAction::Deny);
            if ($rule !== null && $rule->argumentPattern() === null && PermissionRule::matchesToolName($rule->toolNamePattern(), $tool)) {
                return false;
            }
        }

        return $granted;
    }

    /**
     * A declaration as a rule, or null for one that does not parse: the
     * grant itself refuses a malformed entry when the agent runs, and a
     * description must never be what throws first.
     */
    private static function rule(mixed $declaration, PermissionAction $action): ?PermissionRule
    {
        try {
            return new PermissionRule((string) $declaration, $action);
        } catch (\Throwable) {
            return null;
        }
    }
}
