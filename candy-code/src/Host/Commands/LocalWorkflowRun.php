<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Workflows\Workflow;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowEngineInterface;
use SugarCraft\Code\Workflows\WorkflowFeedAttachment;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * One `/workflow run` or `/workflow resume` as the screen sees it: the run gets
 * its journal and transcripts ({@see WorkflowFeedAttachment}) and a row in the
 * live registry, so the agent strip, the workflow chip and a view of its steps
 * show it as they show a run the model started.
 *
 * Mutable: it learns the run's id when the engine announces it, inside the
 * run's fiber, and {@see step()} is called between that fiber's resumes.
 */
final class LocalWorkflowRun
{
    /** Fiber resumes between two looks at the journal: half a second of them. */
    private const STEPS_PER_POLL = 10;

    private ?string $runId = null;

    private int $steps = 0;

    private function __construct(
        private readonly WorkflowEngineInterface $engine,
        private readonly ?AgentLiveRegistry $registry,
        private readonly ?string $sessionId,
    ) {
    }

    public static function on(WorkflowEngineInterface $engine, ?CommandContext $context): self
    {
        $registry = $context?->workspace?->service(AgentLiveRegistry::class);

        return new self($engine, $registry instanceof AgentLiveRegistry ? $registry : null, $context?->sessionId);
    }

    /** @param \Closure(): WorkflowResult $run */
    public function execute(\Closure $run): WorkflowResult
    {
        if (!$this->engine instanceof WorkflowEngine) {
            return $run();
        }
        $this->engine->setSession($this->sessionId);
        $result = null;
        $error = null;
        try {
            return $result = WorkflowFeedAttachment::around($this->engine, $run, $this->started(...));
        } catch (\Throwable $e) {
            $error = $e->getMessage();

            throw $e;
        } finally {
            if ($this->registry !== null && $this->runId !== null) {
                WorkflowRunProjection::of($this->registry)->closeLocal($this->registry, $this->runId, match ($result?->status) {
                    WorkflowStatus::Completed => SubAgentActivity::OUTCOME_COMPLETE,
                    WorkflowStatus::Cancelled => SubAgentActivity::OUTCOME_CANCELLED,
                    WorkflowStatus::Paused => SubAgentActivity::OUTCOME_EMPTY,
                    default => SubAgentActivity::OUTCOME_FAILED,
                }, $error ?? $result?->firstFailure()?->error);
            }
        }
    }

    /** The run's fiber was resumed once more. */
    public function step(): void
    {
        if ($this->registry !== null && $this->runId !== null && ++$this->steps % self::STEPS_PER_POLL === 0) {
            WorkflowRunProjection::of($this->registry)->pollLocal($this->registry, $this->runId);
        }
    }

    private function started(string $runId, Workflow $workflow, string $journal): void
    {
        $this->runId = $runId;
        if ($this->registry !== null) {
            WorkflowRunProjection::of($this->registry)->openLocal($this->registry, $runId, $workflow->name, $journal, $this->sessionId);
        }
    }
}
