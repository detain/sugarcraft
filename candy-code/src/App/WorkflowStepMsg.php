<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

/**
 * The mouse was used on the step list of the open workflow run: a click on the
 * row of step $stepId, or the wheel, which moves the selection by $rows.
 */
final readonly class WorkflowStepMsg implements Msg
{
    public function __construct(public ?string $stepId = null, public int $rows = 0)
    {
    }
}
