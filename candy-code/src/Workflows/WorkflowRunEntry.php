<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/** One run {@see WorkflowRunCatalog} found in the record directory. */
final readonly class WorkflowRunEntry
{
    /**
     * @param string $id the run id, `plan-<8 hex>-<n>` or `<workflow>-<8 hex>`
     * @param string $name the workflow's name; '' when no journal says
     * @param ?string $session the session that started it; null when the run does not say, as runs from before it was
     *        written down do not
     * @param string $journal its progress journal, for {@see WorkflowStepFeed::at()}; the file may not exist yet
     * @param int $activeAt when the run last wrote anything, in Unix seconds
     * @param bool $sessionKnown false when the file that would name the session cannot be read; $session is null then
     * @param float $startedAt when the run was started, in Unix seconds, or a later leg of it whose journal was rotated
     *        since; 0.0 when no journal says
     * @param ?string $directory where it was started; null when no journal says, as those of older versions do not
     * @param int $stages how many stages its workflow had; 0 when no journal says
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $session,
        public string $journal,
        public int $activeAt,
        public bool $sessionKnown = true,
        public float $startedAt = 0.0,
        public ?string $directory = null,
        public int $stages = 0,
    ) {
    }

    /** A Workflow-tool run, which has a stored plan and can be resumed by its id. */
    public function isPlanRun(): bool
    {
        return WorkflowRunId::isValid($this->id);
    }
}
