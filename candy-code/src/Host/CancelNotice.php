<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Workflows\ClosingStages;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowEngineInterface;

/**
 * What the user is told when a running workflow is cancelled: its agents are
 * stopped now, its closing stages still run for a while, and a second cancel
 * ends those as well.
 */
final class CancelNotice
{
    private function __construct() {}

    /** To be asked before the cancel; null when no closing stage is to come. */
    public static function closing(?WorkflowEngineInterface $engine): ?string
    {
        $stages = $engine instanceof WorkflowEngine ? $engine->closingStagesAfterCancel() : [];

        return $stages === [] ? null : Lang::t('chat.workflow.cancelled_closing', [
            'stages' => implode(', ', array_map(static fn (string $name): string => "`{$name}`", $stages)),
            'minutes' => (string) intdiv(ClosingStages::SECONDS_AFTER_CANCEL, 60),
        ]);
    }

    /**
     * End the closing stages of a run cancelled before; false when none are running.
     *
     * @param ?CancellationSource $of what that run was cancelled with, where the engine may be at another one's
     */
    public static function endClosing(?WorkflowEngineInterface $engine, ?CancellationSource $of = null): bool
    {
        return $engine instanceof WorkflowEngine && $engine->endClosingStages($of);
    }
}
