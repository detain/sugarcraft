<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Hooks\HookDispatcher;
use SugarCraft\Code\Permissions\PermissionGate;

/**
 * What a plan will meet when it runs here: the data it is handed, the
 * directory it reads and the guards on its commands. A linter that is told
 * nothing of it judges the plan's own text alone.
 */
final readonly class PlanSurroundings
{
    /**
     * @param ?array<array-key, mixed> $context what the run is handed; null when nobody has said
     * @param bool $contextIsFinal false while a caller only looks at the plan and may still add to $context
     * @param ?string $root the session's project root
     * @param ?PermissionGate $gate what decides on the plan's commands
     * @param int $carried how many leading stages a resume takes over from its run: they do not run again
     * @param ?CallPlanLimits $limits the lists of the agent that wrote the plan, null when nothing limits it
     * @param ?int $budget the tokens the call allows the run, null when it names no number
     * @param list<int> $carriedInside the same of the workflow that the stage after them includes, then of the one inside that
     * @param ?\Closure(string): ?string $fileOf the file a workflow's name stands for, null for one that is no file
     */
    public function __construct(
        public ?array $context = null,
        public bool $contextIsFinal = true,
        public ?string $root = null,
        public ?PermissionGate $gate = null,
        public ?HookDispatcher $hooks = null,
        public int $carried = 0,
        public ?CallPlanLimits $limits = null,
        public ?int $budget = null,
        public array $carriedInside = [],
        public ?\Closure $fileOf = null,
    ) {}
}
