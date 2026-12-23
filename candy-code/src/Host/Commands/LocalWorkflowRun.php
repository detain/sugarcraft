<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\ForkedQuestions;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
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
 * show it as they show a run the model started. Its stages run on the backend
 * of the session that started it, and their permission questions are put there.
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
        private readonly ?EngineBackend $backend,
        private readonly ?ForkedQuestions $questions,
        private readonly ?PermissionGate $gate,
    ) {
    }

    /** @param CancellationSource $cancellation what cancels the run */
    public static function on(WorkflowEngineInterface $engine, ?CommandContext $context, CancellationSource $cancellation): self
    {
        $registry = $context?->workspace?->service(AgentLiveRegistry::class);

        $backend = $context?->runBackend instanceof EngineBackend ? $context->runBackend : null;
        $questions = $backend === null || $context?->onQuestion === null ? null : new ForkedQuestions(
            $context->onQuestion,
            ($backend->permissionGate()?->mode() ?? PermissionMode::Default)->value,
            $context->root,
            $cancellation,
        );

        return new self($engine, $registry instanceof AgentLiveRegistry ? $registry : null, $context?->sessionId, $backend, $questions, $context?->permissionGate);
    }

    /** @param \Closure(): WorkflowResult $run */
    public function execute(\Closure $run): WorkflowResult
    {
        // The engine is one for all sessions of a server and refuses a second
        // run: the one that is under way keeps its session, backend and feed.
        if (!$this->engine instanceof WorkflowEngine || $this->engine->isRunning()) {
            return $run();
        }
        $this->engine->setSession($this->sessionId);
        // Here and not when the command was typed: another session may have
        // handed its own gate over since, and nothing comes between this and
        // the start of the run, which then keeps it.
        if ($this->backend !== null) {
            $this->engine->bindEngineBackend($this->backend);
        } else {
            $this->engine->judgeBy($this->gate);
        }
        $this->engine->askThrough($this->questions);
        $result = null;
        $error = null;
        try {
            return $result = WorkflowFeedAttachment::around($this->engine, $run, $this->started(...));
        } catch (\Throwable $e) {
            $error = $e->getMessage();

            throw $e;
        } finally {
            $this->engine->askThrough(null);
            if ($this->registry !== null && $this->runId !== null) {
                WorkflowRunProjection::of($this->registry)->closeLocal($this->registry, $this->runId, match ($result?->status) {
                    WorkflowStatus::Completed => SubAgentActivity::OUTCOME_COMPLETE,
                    WorkflowStatus::Cancelled => SubAgentActivity::OUTCOME_CANCELLED,
                    WorkflowStatus::Paused => SubAgentActivity::OUTCOME_EMPTY,
                    default => SubAgentActivity::OUTCOME_FAILED,
                }, $error ?? $result?->remark());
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
