<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\WorkflowDaemonRun;
use SugarCraft\Code\Background\WorkflowDaemonRuns;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowEngineInterface;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowRunId;
use SugarCraft\Code\Workflows\WorkflowRunSidecars;
use SugarCraft\Code\Workflows\WorkflowStatus;

/**
 * How the workflow runs of one session stand now.
 *
 * A transcript says how a run was started, and for one that ran inside a turn
 * how it ended. A run handed to the session daemon goes on after its tool call
 * returned, and one that stopped can be resumed, so what the transcript says of
 * it is old: this asks the daemon that runs it, the record it keeps and the
 * report it leaves.
 *
 * READS ONLY, but for {@see WorkflowDaemonRuns::stop()}, which a caller asks for
 * by itself. Only runs of this session are looked at.
 */
final class SessionWorkflows
{
    /** Bytes of a report's first lines, enough for its headline. */
    private const HEADLINE_BYTES = 1024;

    /** @var array<string, WorkflowDaemonRun>|null by run id, the newest of each */
    private ?array $daemons = null;

    public function __construct(
        private readonly HostRuns $runs,
        private readonly string $sessionId,
        private readonly ?BackgroundSupervisor $supervisor,
        private readonly ?WorkflowEngineInterface $engine,
    ) {
    }

    /**
     * $rows, the runs the session's transcript holds, as they stand now, each
     * run once, and after them the ones that work and have no row there.
     *
     * @param list<array<string, mixed>> $rows oldest first; one with a `workflowId` is a run that can be asked about
     * @param int $reportBytes bytes of a report a row carries at most
     *
     * @return list<array<string, mixed>>
     */
    public function current(array $rows, int $reportBytes): array
    {
        $live = $this->live();
        $byRun = [];
        $current = [];
        foreach ($rows as $row) {
            $runId = $row['workflowId'] ?? null;
            if (!\is_string($runId)) {
                $current[] = $row;
                continue;
            }
            // A resumed run is written about again; what was said last holds.
            if (isset($byRun[$runId])) {
                unset($current[$byRun[$runId]]);
            }
            $current[] = $row;
            $byRun[$runId] = array_key_last($current);
        }
        foreach ($byRun as $runId => $at) {
            $runId = (string) $runId;
            if (!isset($live[$runId]) && !$this->isOwnRow($current[$at], $runId)) {
                // Told of in a transcript this session was forked from: not its run to open or stop.
                unset($current[$at]['workflowId']);
                $background = isset($current[$at]['bgId']);
                unset($current[$at]['bgId']);
                $current[$at] = $background ? $this->settled($current[$at], $runId, $reportBytes) : $current[$at];
                continue;
            }
            if (isset($live[$runId])) {
                $current[$at] = [...$current[$at], ...$live[$runId], 'source' => $current[$at]['source'], 'name' => $current[$at]['name'] !== '' ? $current[$at]['name'] : $live[$runId]['name']];
                unset($current[$at]['report']);
            } elseif (isset($current[$at]['bgId']) || isset($this->daemons()[$runId])) {
                $current[$at] = $this->settled($current[$at], $runId, $reportBytes);
            }
        }

        return array_values([...$current, ...array_values(array_diff_key($live, $byRun))]);
    }

    /** The daemon session working on run $runId of this session, or null when none does. */
    public function daemon(string $runId): ?WorkflowDaemonRun
    {
        $run = $this->daemons()[$runId] ?? null;

        return $run?->live === true ? $run : null;
    }

    /** How run $runId stands, or null when nothing here knows of it as one of this session. */
    public function status(string $runId): ?string
    {
        return $this->owns($runId) ? $this->recorded($runId) : null;
    }

    /** What the daemon, the engine or the report says of run $runId, whosever it is. */
    private function recorded(string $runId): ?string
    {
        if ($this->daemon($runId) !== null) {
            return WorkflowStatus::Running->value;
        }
        try {
            $recorded = $this->engine?->status($runId);
        } catch (\Throwable) {
            $recorded = null;
        }
        if ($recorded !== null) {
            return $recorded->value;
        }
        $headline = $this->report($runId, self::HEADLINE_BYTES) ?? '';

        return preg_match("/^Workflow '[^']*' ([a-z]+):/", $headline, $m) === 1 ? WorkflowStatus::tryFrom($m[1])?->value : null;
    }

    /**
     * The runs of this session that work now, by run id: those of the daemon,
     * and a `/workflow` run of the turn that holds the session.
     *
     * @return array<string, array<string, mixed>>
     */
    private function live(): array
    {
        $rows = [];
        foreach ($this->runs->rows($this->sessionId) as $row) {
            $runId = $row['workflowRunId'] ?? null;
            // The row of a run of this process is called after it, with a number when it was resumed here.
            if (\is_string($runId) && $row['op'] !== SubAgentActivity::OP_FINISHED && explode('#', (string) $row['id'])[0] === $runId) {
                $rows[$runId] = $this->working('command', $runId);
            }
        }
        foreach ($this->daemons() as $runId => $run) {
            if ($run->live) {
                $rows[(string) $runId] = [...$this->working('tool', (string) $runId), 'bgId' => $run->sessionId];
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function working(string $source, string $runId): array
    {
        return [
            'source' => $source,
            'name' => $this->name($runId),
            'status' => WorkflowStatus::Running->value,
            'running' => true,
            'workflowId' => $runId,
            'pausable' => true,
        ];
    }

    /**
     * $row, a run a daemon had, which is not known to work on it now.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function settled(array $row, string $runId, int $reportBytes): array
    {
        $directory = $this->directory();
        $daemon = $this->daemons()[$runId] ?? null;
        unset($row['report']);
        if ($directory !== null && WorkflowEngine::isDriven($directory, $runId)) {
            return [...$row, 'status' => WorkflowStatus::Running->value, 'running' => true];
        }
        $status = $this->recorded($runId);
        if ($status === null || \in_array($status, [WorkflowStatus::Running->value, WorkflowStatus::Resuming->value], true)) {
            // Its record says it works, and nobody works on it.
            $status = match ($daemon?->status) {
                BackgroundSessionStatus::Completed->value => WorkflowStatus::Completed->value,
                BackgroundSessionStatus::Stopped->value => WorkflowStatus::Paused->value,
                BackgroundSessionStatus::Failed->value => WorkflowStatus::Failed->value,
                default => WorkflowStatus::Orphaned->value,
            };
        }
        $report = $this->report($runId, $reportBytes + 1);
        $why = $daemon === null ? '' : TranscriptPage::scrub($daemon->error);

        return [
            ...$row,
            'name' => $row['name'] !== '' ? $row['name'] : $this->name($runId),
            'status' => $status,
            'running' => false,
            ...(match (true) {
                $report !== null => ['report' => $report],
                $why !== '' => ['report' => $why],
                default => [],
            }),
        ];
    }

    /**
     * Whether run $runId, which $row of the transcript tells of, is this
     * session's: a call that still runs inside the turn is, whatever its run
     * has written yet, and where no run records are kept there is no other's.
     *
     * @param array<string, mixed> $row
     */
    private function isOwnRow(array $row, string $runId): bool
    {
        return ($row['running'] === true && !isset($row['bgId'])) || $this->directory() === null || $this->owns($runId);
    }

    /** Whether this session started run $runId. */
    public function owns(string $runId): bool
    {
        return isset($this->daemons()[$runId]) || $this->runs->owns($this->sessionId, $runId);
    }

    /** The start of the report run $runId left when it last stopped; null when it left none. */
    private function report(string $runId, int $bytes): ?string
    {
        $directory = $this->directory();
        $path = $directory === null || !WorkflowRunId::isRun($runId) ? '' : WorkflowRunSidecars::reportPath($directory, $runId);
        $text = $path !== '' && is_file($path) ? @file_get_contents($path, false, null, 0, $bytes) : false;

        return \is_string($text) && $text !== '' ? TranscriptPage::scrub($text) : null;
    }

    private function name(string $runId): string
    {
        $directory = $this->directory();

        return $directory === null || !WorkflowRunId::isRun($runId) ? '' : TranscriptPage::scrub(WorkflowRunCatalog::in($directory)->run($runId)->name);
    }

    private function directory(): ?string
    {
        return $this->engine instanceof WorkflowEngine ? $this->engine->runRecordDirectory() : null;
    }

    /** @return array<string, WorkflowDaemonRun> */
    private function daemons(): array
    {
        if ($this->daemons === null) {
            $this->daemons = [];
            foreach ($this->supervisor === null ? [] : (new WorkflowDaemonRuns($this->supervisor))->forScope($this->sessionId) as $run) {
                $this->daemons[$run->runId] = $run;
            }
        }

        return $this->daemons;
    }
}
