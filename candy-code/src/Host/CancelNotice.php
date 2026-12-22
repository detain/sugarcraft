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
 *
 * All sessions and tabs share one engine, so both ask with the token of the turn
 * that is meant: another one's run is left alone.
 */
final class CancelNotice
{
    private function __construct() {}

    /** To be asked before the cancel; null when no closing stage is to come. */
    public static function closing(?WorkflowEngineInterface $engine, ?CancellationSource $of): ?string
    {
        $stages = $engine instanceof WorkflowEngine && $of !== null ? $engine->closingStagesAfterCancel($of) : [];

        return $stages === [] ? null : Lang::t('chat.workflow.cancelled_closing', [
            'stages' => implode(', ', array_map(static fn (string $name): string => "`{$name}`", $stages)),
            'minutes' => (string) intdiv(ClosingStages::SECONDS_AFTER_CANCEL, 60),
        ]);
    }

    /** End the closing stages of the run cancelled with $of; false when none are running. */
    public static function endClosing(?WorkflowEngineInterface $engine, ?CancellationSource $of): bool
    {
        return $engine instanceof WorkflowEngine && $of !== null && $engine->endClosingStages($of);
    }
}
