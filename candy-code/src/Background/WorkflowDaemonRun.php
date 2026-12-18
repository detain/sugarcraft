<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

/**
 * One workflow run the daemon executes, as {@see WorkflowDaemonRuns} found
 * it: the daemon session that runs it, the plan run id it executes, and
 * whether it is still working.
 */
final readonly class WorkflowDaemonRun
{
    public function __construct(
        public string $sessionId,
        public string $runId,
        public string $name,
        public ?string $parentSessionId,
        public int $createdAt,
        public bool $live,
        public string $status,
        public ?string $journal = null,
        public int $pid = 0,
        public ?int $startTime = null,
        public string $error = '',
    ) {
    }

    /** This run, ended with $status. */
    public function settledAs(string $status, string $error = ''): self
    {
        return new self(
            $this->sessionId,
            $this->runId,
            $this->name,
            $this->parentSessionId,
            $this->createdAt,
            false,
            $status,
            $this->journal,
            $this->pid,
            $this->startTime,
            $error !== '' ? $error : $this->error,
        );
    }
}
