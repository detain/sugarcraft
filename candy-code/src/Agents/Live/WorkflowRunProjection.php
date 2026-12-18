<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Events\SubAgentActivity;

/**
 * Folds workflow runs the daemon executes into the same live registry the
 * background Task runs ride, so the strip, the status chips and the Agent
 * View learn a workflow is in progress and how it ended.
 *
 * A workflow session is one the `Workflow` tool started through the daemon:
 * it carries the `workflow` tag plus a `workflow-run:<id>` tag naming the
 * plan run it executes (the same tag the `Subagents` tool folds its card
 * under), and — unlike a background Task — no `agent:<name>` tag, because no
 * roster agent runs it. `BackgroundRunProjection::agentOf()` therefore
 * returns null for it and the Task projection skips it; this projection
 * folds it instead, one row per session, while it is active.
 *
 * Where the Task projection tails transcript files and cards, this one reads
 * nothing: the supervisor's session records live in memory and carry the
 * name, task, cost and outcome of the run, so `sync()` performs zero file
 * operations — the paint-time discipline the Task projection shares, here by
 * construction. It emits exactly two frames per run: `OP_STARTED` on first
 * sighting (which makes the registry state RUNNING, so the chip counts it)
 * and `OP_FINISHED` when the session settles or goes, with the outcome read
 * from the session status the way the Task projection reads it.
 *
 * Row lifetime is the registry's and the linger's, the same as every other
 * background row: `AgentLinger` tracks every session the supervisor lists
 * regardless of tagging, so a finished workflow row stays visible for the
 * linger window after its run ends and then drops like a Task row does.
 */
final class WorkflowRunProjection
{
    /** The tag naming the plan run a workflow session executes. */
    public const RUN_TAG_PREFIX = 'workflow-run:';

    /** The tag marking a session as a workflow run at all. */
    public const WORKFLOW_TAG = 'workflow';

    private static ?\WeakMap $byRegistry = null;

    /**
     * Rows being followed, keyed by session id. Each carries the fields a
     * frame needs plus the sequence number the registry demands.
     *
     * @var array<string, array{name: string, description: string, task: string, startedAt: float, runId: string, seq: int}>
     */
    private array $runs = [];

    private function __construct()
    {
    }

    /**
     * The projection following the workflow rows of one live registry.
     */
    public static function of(AgentLiveRegistry $registry): self
    {
        self::$byRegistry ??= new \WeakMap();

        return self::$byRegistry[$registry] ??= new self();
    }

    /**
     * Fold every workflow run $supervisor knows about into $registry, opening
     * rows for newly sighted runs and finishing rows whose session settled or
     * vanished. Returns whether any frame was applied.
     */
    public function sync(AgentLiveRegistry $registry, ?\SugarCraft\Code\Background\BackgroundSupervisor $supervisor): bool
    {
        if ($supervisor === null || ($this->runs === [] && $supervisor->activeSessions() === [])) {
            return false;
        }

        $registry->advance();

        foreach ($supervisor->activeSessions() as $id => $session) {
            if (isset($this->runs[$id]) || $session->isSettled()) {
                continue;
            }
            $runId = self::workflowRunId($session);
            if ($runId === null) {
                continue;
            }
            $this->runs[$id] = [
                'name' => self::WORKFLOW_TAG,
                'description' => self::descriptionOf($session->name, $runId),
                'task' => $session->task,
                'startedAt' => (float) $session->createdAt->getTimestamp(),
                'runId' => $runId,
                'seq' => 0,
            ];
        }

        $folded = false;
        foreach (array_keys($this->runs) as $id) {
            $session = $supervisor->session($id);
            $settled = $session === null || !$session->isActive() || $session->isSettled();
            if ($this->runs[$id]['seq'] === 0) {
                $registry->apply($this->frame($id, SubAgentActivity::OP_STARTED, $session));
                $folded = true;
            }
            if ($settled) {
                $registry->apply($this->finish($id, $session));
                unset($this->runs[$id]);
                $folded = true;
            }
        }

        return $folded;
    }

    /** Whether $runId names a workflow run this projection is following. */
    public function follows(string $runId): bool
    {
        foreach ($this->runs as $run) {
            if ($run['runId'] === $runId) {
                return true;
            }
        }

        return false;
    }

    /** File operations this projection has made: always zero — it reads memory. */
    public function reads(): int
    {
        return 0;
    }

    /**
     * The plan run id a session's `workflow-run:<id>` tag names, or null when
     * the session is not a workflow run (a background Task, `/bg`, `/fork`).
     */
    public static function workflowRunId(BackgroundSession $session): ?string
    {
        foreach ($session->tags as $tag) {
            if (str_starts_with($tag, self::RUN_TAG_PREFIX)) {
                $runId = substr($tag, \strlen(self::RUN_TAG_PREFIX));

                return $runId === '' ? null : $runId;
            }
        }

        return null;
    }

    /**
     * The row's one-line description: the session's own name, which the
     * `Workflow` tool already spells `workflow: <plan or run id>`; a session
     * recorded without one falls back to the tail of its run id, so the row
     * still says what it is.
     */
    private static function descriptionOf(string $name, string $runId): string
    {
        if (trim($name) !== '') {
            return $name;
        }

        $tail = \strlen($runId) > 8 ? substr($runId, -8) : $runId;

        return 'workflow run ' . $tail;
    }

    /**
     * Build the frame for run $id. `$session` may be null only on the frame
     * that ends a row whose session has already left the supervisor's list,
     * where the row's own record carries the opening fields.
     */
    private function frame(string $id, string $op, ?BackgroundSession $session, string $outcome = '', ?string $error = null): SubAgentActivity
    {
        $run = $this->runs[$id];
        $seq = $run['seq'] + 1;
        $this->runs[$id]['seq'] = $seq;
        $parent = $session?->parentSessionId();

        return new SubAgentActivity(
            $op,
            $id,
            $run['name'],
            $run['task'],
            $seq,
            // The tail is the wire's v1 field; workflow runs have no transcript.
            '',
            $session?->tokensUsed ?? 0,
            $session?->costUsd ?? 0.0,
            description: $run['description'],
            items: [],
            stats: ['tools' => 0, 'startedAt' => $run['startedAt']],
            outcome: $outcome,
            error: $error,
            transcriptLog: '',
            parentSessionId: $parent,
        );
    }

    /** The frame that ends run $id, its session having settled (or gone). */
    private function finish(string $id, ?BackgroundSession $session): SubAgentActivity
    {
        $outcome = match ($session?->status) {
            BackgroundSessionStatus::Completed => SubAgentActivity::OUTCOME_COMPLETE,
            BackgroundSessionStatus::Failed, BackgroundSessionStatus::TimedOut => SubAgentActivity::OUTCOME_FAILED,
            default => SubAgentActivity::OUTCOME_CANCELLED,
        };
        $error = $outcome === SubAgentActivity::OUTCOME_COMPLETE ? null : $session?->error;

        return $this->frame($id, SubAgentActivity::OP_FINISHED, $session, $outcome, $error);
    }
}
