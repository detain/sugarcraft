<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Agents\Live\WorkflowRunProjection;

/**
 * The workflow runs handed to the session daemon, found from any process.
 *
 * A supervisor instance knows the sessions it spawned or adopted, and a tool
 * runs in a forked turn child whose copy of the launch's supervisor holds
 * only that turn's spawns — so a run the `Workflow` tool started in an
 * earlier turn was invisible to `Subagents`, which then answered "nothing to
 * wait for" while the run worked. This merges the supervisor's own table
 * with the per-user session index ({@see BackgroundSupervisor::indexRecords()}),
 * which every process shares, and judges an index-only run live by its
 * daemon's pid and start time, the proof the index itself uses.
 *
 * A run counts as live only while it is doing work: a session that settled —
 * timed out included — is not running, whatever the poll has done with it.
 */
final class WorkflowDaemonRuns
{
    public function __construct(
        private readonly BackgroundSupervisor $supervisor,
    ) {
    }

    /**
     * The workflow runs a conversation started (every run when $scope is
     * null), oldest first.
     *
     * @return list<WorkflowDaemonRun>
     */
    public function forScope(?string $scope): array
    {
        $found = [];
        $records = $this->supervisor->indexRecords();
        foreach ($records ?? [] as $record) {
            $id = (string) $record['id'];
            $tags = array_values(array_filter(is_array($record['tags'] ?? null) ? $record['tags'] : [], 'is_string'));
            $runId = self::tagValue($tags, WorkflowRunProjection::RUN_TAG_PREFIX);
            $parent = self::tagValue($tags, BackgroundSession::PARENT_TAG_PREFIX);
            if ($runId === null || ($scope !== null && $parent !== $scope)) {
                continue;
            }
            $settled = is_array($record[SettledRecord::KEY] ?? null) ? $record[SettledRecord::KEY] : null;
            $pid = is_int($record['pid'] ?? null) ? $record['pid'] : 0;
            $startTime = is_int($record['startTime'] ?? null) ? $record['startTime'] : null;
            $live = $settled === null && self::daemonAlive($pid, $startTime);
            $found[$id] = new WorkflowDaemonRun(
                sessionId: $id,
                runId: $runId,
                name: is_string($record['name'] ?? null) ? $record['name'] : $id,
                parentSessionId: $parent,
                createdAt: is_int($record['createdAt'] ?? null) ? $record['createdAt'] : 0,
                live: $live,
                status: $settled !== null && is_string($settled['status'] ?? null)
                    ? $settled['status']
                    : ($live ? BackgroundSessionStatus::Running->value : BackgroundSessionStatus::Failed->value),
                journal: WorkflowRunProjection::journalPath($tags),
                pid: $pid,
                startTime: $startTime,
                error: $settled !== null && is_string($settled['error'] ?? null) ? $settled['error'] : '',
            );
        }

        foreach ($this->supervisor->activeSessions() as $id => $session) {
            $id = (string) $id;
            if (isset($found[$id])) {
                // A host that ticks its supervisor learns of a settle before
                // the index says so.
                if ($session->isSettled() && $found[$id]->live) {
                    $found[$id] = $found[$id]->settledAs($session->status->value, (string) $session->error);
                }
                continue;
            }
            // Where an index exists, a session it no longer holds has settled
            // and been announced; a copy of the table in a forked turn child
            // never hears of that, so its "running" is not evidence.
            if ($records !== null) {
                continue;
            }
            $runId = WorkflowRunProjection::workflowRunId($session);
            if ($runId === null || ($scope !== null && $session->parentSessionId() !== $scope)) {
                continue;
            }
            $found[$id] = new WorkflowDaemonRun(
                sessionId: $id,
                runId: $runId,
                name: $session->name,
                parentSessionId: $session->parentSessionId(),
                createdAt: $session->createdAt->getTimestamp(),
                live: !$session->isSettled(),
                status: $session->status->value,
                journal: WorkflowRunProjection::journalPath($session->tags),
                error: (string) $session->error,
            );
        }

        $runs = array_values($found);
        usort($runs, static fn (WorkflowDaemonRun $a, WorkflowDaemonRun $b): int => [$a->createdAt, $a->sessionId] <=> [$b->createdAt, $b->sessionId]);

        return $runs;
    }

    /** The run whose session is $sessionId, among $scope's. */
    public function session(string $sessionId, ?string $scope): ?WorkflowDaemonRun
    {
        foreach ($this->forScope($scope) as $run) {
            if ($run->sessionId === $sessionId) {
                return $run;
            }
        }

        return null;
    }

    /** The live daemon run executing plan run $runId, from any conversation. */
    public function liveFor(string $runId): ?WorkflowDaemonRun
    {
        foreach ($this->forScope(null) as $run) {
            if ($run->live && $run->runId === $runId) {
                return $run;
            }
        }

        return null;
    }

    /**
     * Stop $run's daemon. A session this supervisor holds goes through its
     * own stop rungs; one known only from the index is sent SIGTERM, which
     * the daemon turns into the same orderly stop as an authenticated
     * `STOP` — the run then records a resumable pause.
     *
     * NO SIGNAL WITHOUT PROOF. The signal goes only to a pid whose start time
     * matches the one the index recorded for the daemon. Where either is
     * unknown (no /proc, a record without one) a daemon that died and whose
     * pid was reused would look alive to a bare existence check, and SIGTERM
     * would land on an unrelated process of the user — so that answers
     * CouldNotStop instead.
     */
    public function stop(WorkflowDaemonRun $run): BackgroundStopOutcome
    {
        if ($this->supervisor->session($run->sessionId) !== null) {
            return $this->supervisor->stopSession($run->sessionId);
        }
        if (!$run->live || !self::daemonAlive($run->pid, $run->startTime)) {
            return BackgroundStopOutcome::AlreadyFinished;
        }
        $observed = BackgroundSupervisor::procStartTime($run->pid);
        if ($run->startTime === null || $observed === null || $observed !== $run->startTime) {
            return BackgroundStopOutcome::CouldNotStop;
        }
        if (!\function_exists('posix_kill') || !@\posix_kill($run->pid, 15)) {
            return BackgroundStopOutcome::CouldNotStop;
        }

        return BackgroundStopOutcome::StoppedViaSignal;
    }

    /** @param list<string> $tags */
    private static function tagValue(array $tags, string $prefix): ?string
    {
        foreach ($tags as $tag) {
            if (str_starts_with($tag, $prefix) && \strlen($tag) > \strlen($prefix)) {
                return substr($tag, \strlen($prefix));
            }
        }

        return null;
    }

    private static function daemonAlive(int $pid, ?int $startTime): bool
    {
        if ($pid <= 0) {
            return false;
        }
        $observed = BackgroundSupervisor::procStartTime($pid);
        if ($startTime !== null && $observed !== null) {
            return $observed === $startTime;
        }

        return \function_exists('posix_kill') && (@\posix_kill($pid, 0) || \posix_get_last_error() === 1);
    }
}
