<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The shape of a Workflow-tool plan run id: `plan-<8 hex>-<n>`, exactly what
 * {@see WorkflowEngine::claimPlanRun()} mints.
 *
 * WHY STRICT. A run id becomes a file name beside the run record — the lease,
 * the progress journal, a staged resume, the report — and the directory a
 * run's agent transcripts are kept in. An id that arrives from outside the
 * process (a daemon's spawn config, a tool argument) is checked against this
 * pattern before any of those paths is built, so no id can climb out of the
 * record directory or name a file the run does not own.
 */
final class WorkflowRunId
{
    public const PATTERN = '/^plan-[0-9a-f]{8}-[1-9][0-9]{0,9}$/D';

    /**
     * A saved workflow's run id, `<workflow name>-<8 hex>` as the engine
     * mints it. The name is the user's own, so the pattern only refuses what
     * would not be one harmless file name.
     */
    private const SAVED_PATTERN = '/^(?!.*\.\.)[^\/\\\\\x00-\x1f\x7f.][^\/\\\\\x00-\x1f\x7f]{0,180}-[0-9a-f]{8}$/D';

    private function __construct()
    {
    }

    public static function isValid(string $runId): bool
    {
        return preg_match(self::PATTERN, $runId) === 1;
    }

    /** @throws \InvalidArgumentException when $runId is not a plan run id */
    public static function assertValid(string $runId): string
    {
        if (!self::isValid($runId)) {
            throw new \InvalidArgumentException(sprintf("'%s' is not a Workflow-tool run ID (they read plan-<8 hex>-<n>)", self::printable($runId)));
        }

        return $runId;
    }

    /**
     * Whether $runId names a run of either kind, a Workflow-tool plan's or a
     * saved workflow's: the check for the files both keep (the progress
     * journal, the transcripts). What only a plan run has — a lease, a staged
     * resume, a daemon — is still asked with {@see isValid()}.
     */
    public static function isRun(string $runId): bool
    {
        return self::isValid($runId) || preg_match(self::SAVED_PATTERN, $runId) === 1;
    }

    /** @throws \InvalidArgumentException when $runId is not a run id of either kind */
    public static function assertRun(string $runId): string
    {
        if (!self::isRun($runId)) {
            throw new \InvalidArgumentException(sprintf("'%s' is not a workflow run ID", self::printable($runId)));
        }

        return $runId;
    }

    /** $runId cut short and stripped of control bytes, for a message. */
    public static function printable(string $runId): string
    {
        return mb_strimwidth(preg_replace('/[\x00-\x1f\x7f]/', '?', $runId) ?? '', 0, 80, '…', 'UTF-8');
    }
}
