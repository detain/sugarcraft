<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * One step of a run as its journal tells it: one stage agent across all its
 * attempts, or one command. What {@see WorkflowStepFeed::steps()} returns.
 *
 *  - `id`         the step's id: the base name of its transcript file, and the
 *                 agent id its inbox is addressed by. Safe as a file name.
 *  - `agentId`    the engine's own id for the agent, as results and hooks have it.
 *  - `label`      where it stands in the plan ({@see StepLabel}); empty for a
 *                 run journaled before lines were labelled.
 *  - `name`       the declared task name, else the step's or stage's own.
 *  - `kind`       {@see KIND_AGENT} or {@see KIND_COMMAND}.
 *  - `status`     {@see RUNNING}, an {@see \SugarCraft\Code\Agents\AgentStatus}
 *                 end state (`completed`, `failed`, `timed_out`, `stopped`), or
 *                 {@see INTERRUPTED}: it was running when its process ended.
 *  - `attempt`    the try the status is about, from 1.
 *  - `model`      the model it runs on; '' when the journal does not say.
 *  - `tokens`, `costUsd` everything it spent so far, all attempts together.
 *  - `error`      why the last attempt failed.
 *  - `transcript` the path of its transcript; null when none is kept.
 *  - `startedAt`, `settledAt` Unix times of the first start and of the end;
 *                 null when unknown or not yet.
 *  - `leg`        which start or resume of the run it belongs to, counted in
 *                 what the journal still holds.
 *  - `topStage`, `topRound` the stage of the run's own list it counts to, which
 *                 for a step of an included workflow is the one that includes
 *                 it, and the round that stage was in: a label's round is that
 *                 of the innermost loop.
 *  - `optional`   it did not complete and the run went on without it, since a
 *                 stage it is part of is `optional: true`.
 */
final readonly class WorkflowStep
{
    public const KIND_AGENT = 'agent';
    public const KIND_COMMAND = 'command';

    public const RUNNING = 'running';
    public const COMPLETED = 'completed';
    public const INTERRUPTED = 'interrupted';

    public function __construct(
        public string $id,
        public string $agentId,
        public StepLabel $label,
        public string $name = '',
        public string $kind = self::KIND_AGENT,
        public string $status = self::RUNNING,
        public int $attempt = 1,
        public string $model = '',
        public int $tokens = 0,
        public float $costUsd = 0.0,
        public ?string $error = null,
        public ?string $transcript = null,
        public ?float $startedAt = null,
        public ?float $settledAt = null,
        public int $leg = 0,
        public string $topStage = '',
        public int $topRound = 1,
        public bool $optional = false,
    ) {
    }

    public function isRunning(): bool
    {
        return $this->status === self::RUNNING;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::COMPLETED;
    }
}
