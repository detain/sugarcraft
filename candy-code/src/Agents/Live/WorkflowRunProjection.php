<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Workflows\WorkflowProgress;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowProgressTail;
use SugarCraft\Code\Workflows\WorkflowResult;

/**
 * Folds workflow runs the daemon executes into the same live registry the
 * background Task runs ride, so the strip, the status chips and the Agent
 * View learn a workflow is in progress, where it stands, and how it ended.
 *
 * A workflow session is one the `Workflow` tool started through the daemon:
 * it carries the `workflow` tag plus a `workflow-run:<id>` tag naming the
 * plan run it executes (the same tag the `Subagents` tool folds its card
 * under), and — unlike a background Task — no `agent:<name>` tag, because no
 * roster agent runs it. `BackgroundRunProjection` skips it; this projection
 * folds it instead, one row per session, while it is active.
 *
 * STAGE PROGRESS. The session's `workflow-journal:<path>` tag names the run's
 * {@see WorkflowProgressJournal}; each sync tails it with a bounded read
 * ({@see WorkflowProgressTail}) and, when it moved, emits an `OP_PROGRESS`
 * frame whose description reads `workflow: <plan> · build 2/5 · 3 running ·
 * 4 ok · 12.4k tokens`. Sync runs on the background tick, never during
 * paint, and a journal that did not grow costs one `stat`; {@see reads()}
 * counts the reads. {@see progress()} hands the folded state to the status
 * chip ({@see \SugarCraft\Code\Tui\WorkflowChip}) and the `/tasks`
 * workflows group without another read.
 *
 * RUNS IN THIS PROCESS. A saved workflow's run (`/workflow run`) has no
 * session: whoever drives it opens its row with {@see openLocal()}, asks for
 * its progress with {@see pollLocal()} and ends it with {@see closeLocal()}.
 * The row, the chip and {@see progress()} are the same as a daemon run's.
 *
 * Opening and closing: `OP_STARTED` on first sighting (which makes the
 * registry state RUNNING, so the chip counts it) and `OP_FINISHED` when the
 * session settles or goes, with the outcome read from the session status the
 * way the Task projection reads it.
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

    /** The tag naming the run's progress journal file. */
    public const JOURNAL_TAG_PREFIX = 'workflow-journal:';

    private static ?\WeakMap $byRegistry = null;

    /**
     * Rows being followed, keyed by session id. Each carries the fields a
     * frame needs plus the sequence number the registry demands.
     *
     * @var array<string, array{name: string, description: string, task: string, startedAt: float, runId: string, seq: int, home: ?string}>
     */
    private array $runs = [];

    /** @var array<string, WorkflowProgressTail> the journal tails of the followed runs, by session id */
    private array $tails = [];

    /** @var array<string, ?string> the starting session of each run in {@see $runs} that this process executes, by row id */
    private array $local = [];

    /** Reads made by tails of runs no longer followed. */
    private int $retiredReads = 0;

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
     *
     * @param list<string> $open    the conversations this launch has open
     * @param ?string      $current the one that shows a run of none of them ({@see RunHome}); null leaves each with the one it names
     */
    public function sync(AgentLiveRegistry $registry, ?\SugarCraft\Code\Background\BackgroundSupervisor $supervisor, array $open = [], ?string $current = null): bool
    {
        if ($supervisor === null || (\count($this->runs) === \count($this->local) && $supervisor->activeSessions() === [])) {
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
                'home' => null,
            ];
            $journal = self::journalPath($session->tags);
            if ($journal !== null) {
                $this->tails[$id] = WorkflowProgressTail::at($journal);
            }
        }

        $folded = false;
        foreach (array_keys(array_diff_key($this->runs, $this->local)) as $id) {
            $session = $supervisor->session($id);
            $settled = $session === null || !$session->isActive() || $session->isSettled();
            $registry->noteStalled($id, $session?->status === BackgroundSessionStatus::Stalled);
            $was = $this->runs[$id]['home'];
            $this->runs[$id]['home'] = $session === null ? $was : RunHome::of($session->parentSessionId(), $was, $open, $current);
            if ($this->runs[$id]['seq'] === 0) {
                $registry->apply($this->frame($id, SubAgentActivity::OP_STARTED, $session));
                $folded = true;
                $was = $this->runs[$id]['home'];
            }
            if (!$settled && ((isset($this->tails[$id]) && $this->tails[$id]->poll()) || $was !== $this->runs[$id]['home'])) {
                $registry->apply($this->frame($id, SubAgentActivity::OP_PROGRESS, $session));
                $folded = true;
            }
            if ($settled) {
                $registry->apply($this->finish($id, $session));
                $this->forget($id);
                $folded = true;
            }
        }

        return $folded;
    }

    private function forget(string $id): void
    {
        unset($this->runs[$id], $this->local[$id]);
        if (isset($this->tails[$id])) {
            $this->retiredReads += $this->tails[$id]->reads();
            unset($this->tails[$id]);
        }
    }

    /**
     * Open the row of run $runId, which this process executes. The row's id
     * is the run id.
     *
     * @param ?string $sessionId the session it was started from
     */
    public function openLocal(AgentLiveRegistry $registry, string $runId, string $workflowName, string $journal, ?string $sessionId): void
    {
        // A run resumed under its old id is a new row: the finished one stays finished.
        $id = $runId;
        for ($n = 2; isset($this->runs[$id]) || $registry->get($id) !== null; $n++) {
            $id = $runId . '#' . $n;
        }
        $registry->advance();
        $this->runs[$id] = [
            'name' => self::WORKFLOW_TAG,
            'description' => self::WORKFLOW_TAG . ': ' . $workflowName,
            'task' => $workflowName,
            'startedAt' => $registry->now(),
            'runId' => $runId,
            'seq' => 0,
            'home' => $sessionId,
        ];
        $this->local[$id] = $sessionId;
        $this->tails[$id] = WorkflowProgressTail::at($journal);
        $registry->apply($this->frame($id, SubAgentActivity::OP_STARTED, null));
    }

    /** Fold what run $runId's journal gained into its row; one `stat` when it gained nothing. */
    public function pollLocal(AgentLiveRegistry $registry, string $runId): bool
    {
        $id = $this->localRow($runId);
        if ($id === null || !$this->tails[$id]->poll()) {
            return false;
        }
        $registry->advance();
        $registry->apply($this->frame($id, SubAgentActivity::OP_PROGRESS, null));

        return true;
    }

    /** End run $runId's row with $outcome, one of the `SubAgentActivity::OUTCOME_*`. */
    public function closeLocal(AgentLiveRegistry $registry, string $runId, string $outcome, ?string $error = null): void
    {
        $id = $this->localRow($runId);
        if ($id === null) {
            return;
        }
        $registry->advance();
        $registry->apply($this->frame($id, SubAgentActivity::OP_FINISHED, null, $outcome, $error));
        $this->forget($id);
    }

    private function localRow(string $runId): ?string
    {
        foreach (array_keys($this->local) as $id) {
            if ($this->runs[$id]['runId'] === $runId) {
                return (string) $id;
            }
        }

        return null;
    }

    /**
     * Where each followed run stands, from what the journals said at the last
     * sync — no read here, so a paint may ask.
     *
     * @return array<string, array{runId: string, name: string, progress: WorkflowProgress}> by session id
     */
    public function progress(): array
    {
        $out = [];
        foreach ($this->runs as $id => $run) {
            $out[$id] = [
                'runId' => $run['runId'],
                'name' => $run['description'],
                'progress' => isset($this->tails[$id]) ? $this->tails[$id]->snapshot() : new WorkflowProgress(),
            ];
        }

        return $out;
    }

    /**
     * The journal path a session's `workflow-journal:` tag names, or null.
     * Only a path shaped like a journal is taken, so a tag cannot point the
     * tail at an arbitrary file.
     *
     * @param list<mixed> $tags
     */
    public static function journalPath(array $tags): ?string
    {
        foreach ($tags as $tag) {
            if (!is_string($tag) || !str_starts_with($tag, self::JOURNAL_TAG_PREFIX)) {
                continue;
            }
            $path = substr($tag, \strlen(self::JOURNAL_TAG_PREFIX));

            return str_starts_with($path, '/') && str_ends_with($path, WorkflowProgressJournal::SUFFIX) && !str_contains($path, '/../')
                ? $path
                : null;
        }

        return null;
    }

    /** Whether any run is followed: one whose end only a further {@see sync()} brings. */
    public function followsAny(): bool
    {
        return $this->runs !== [];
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

    /** Journal reads this projection has made; a run with no journal costs none. */
    public function reads(): int
    {
        $reads = $this->retiredReads;
        foreach ($this->tails as $tail) {
            $reads += $tail->reads();
        }

        return $reads;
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
        $tail = $this->tails[$id] ?? null;
        // The last frame is the row's last word: all the journal says, however
        // much that is, and nobody of a run that is over still running.
        $progress = $op === SubAgentActivity::OP_FINISHED ? $tail?->drain()->withoutRunning() : $tail?->snapshot();
        $summary = $progress === null ? '' : \SugarCraft\Code\Tui\WorkflowChip::progressText($progress);

        return new SubAgentActivity(
            $op,
            $id,
            $run['name'],
            $run['task'],
            $seq,
            // The tail is the wire's v1 field; a workflow row's live line is
            // its stage progress.
            $summary,
            max($session->tokensUsed ?? 0, $progress->tokens ?? 0),
            max($session->costUsd ?? 0.0, $progress->costUsd ?? 0.0),
            description: $summary === '' ? $run['description'] : $run['description'] . ' · ' . $summary,
            items: [],
            stats: ['tools' => 0, 'startedAt' => $run['startedAt']],
            outcome: $outcome,
            error: $error,
            transcriptLog: '',
            parentSessionId: $run['home'],
            workflowRunId: $run['runId'],
            workflowJournal: isset($this->tails[$id]) ? $this->tails[$id]->path() : null,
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
        $error = $outcome === SubAgentActivity::OUTCOME_COMPLETE
            ? WorkflowResult::without(isset($this->tails[$id]) ? $this->tails[$id]->drain()->optionalFailed : 0)
            : $session?->error;

        return $this->frame($id, SubAgentActivity::OP_FINISHED, $session, $outcome, $error);
    }
}
