<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Agents\ProcessExecutor;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Workflows\StepLabel;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowProgressJournal;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Code\Workflows\WorkflowRunLease;
use SugarCraft\Code\Workflows\WorkflowStep;

/**
 * A workflow run as its files have it, without an engine: a journal, the
 * transcript of each step, and the lease this process holds on it.
 */
final class WorkflowRunOnDisk
{
    public readonly WorkflowProgressJournal $journal;

    /** @var array<string, SubAgentTranscriptLog> by step */
    public array $logs = [];

    public readonly string $runId;

    private readonly string $workflows;

    private readonly string $directory;

    /** @param list<string> $stages */
    public function __construct(string $name = 'release', array $stages = ['plan', 'build', 'check'], ?string $session = null)
    {
        // Transcripts and mailboxes go by the run's id, and tests run side by side.
        $this->runId = 'plan-' . bin2hex(random_bytes(4)) . '-1';
        $this->workflows = sys_get_temp_dir() . '/cc_wf_view_' . bin2hex(random_bytes(6));
        $this->directory = $this->workflows . '/.running';
        mkdir($this->directory, 0o700, true);
        WorkflowRunLease::acquire($this->directory, $this->runId);
        $this->journal = WorkflowProgressJournal::forRun($this->directory, $this->runId);
        $this->journal->runStarted($this->runId, $name, $stages, $session);
    }

    /** An engine that keeps its records where this run is. */
    public function engine(): WorkflowEngine
    {
        return new WorkflowEngine(new WorkflowRegistry($this->workflows), new AgentWorkerPool(executor: new ProcessExecutor(simulatedWorker: true)));
    }

    /** The process that ran it is gone, and it wrote no end. */
    public function cutOff(): void
    {
        $this->keepRecord();
        WorkflowRunLease::release($this->directory, $this->runId);
    }

    /** The record by which the run can be resumed; one that is cancelled in its turn has none. */
    public function keepRecord(): void
    {
        file_put_contents($this->directory . '/' . $this->runId . '.json', (string) json_encode(['workflowId' => $this->runId]));
    }

    /** The run is resumed under its id, by whichever process. */
    public function goOn(): void
    {
        WorkflowRunLease::acquire($this->directory, $this->runId);
        $this->journal->runStarted($this->runId, 'release', ['plan', 'build', 'check']);
    }

    /** Start step $id of $stage; with no $says it keeps no transcript. */
    public function start(string $id, string $stage, ?string $item = null, ?string $says = null, string $kind = WorkflowStep::KIND_AGENT, string $model = 'opus'): void
    {
        $this->logs[$id] = SubAgentTranscriptLog::forRun($this->runId, $id);
        if ($says !== null) {
            $this->logs[$id]->assistant($says);
        }
        $this->journal->agentStarted($id, 'coder', $says === null ? null : $this->logs[$id]->path(), new StepLabel($stage, $item), model: $model, kind: $kind);
    }

    public function settle(string $id, string $stage, string $status = 'completed', ?string $item = null, ?string $error = null): void
    {
        $this->journal->agentSettled($id, 'coder', $status, 12_000, 0.1, $error, $this->logs[$id]->path(), new StepLabel($stage, $item));
    }

    /** The row of the run in $live, as `/workflow run` opens it; its id is the run's. */
    public function openRow(AgentLiveRegistry $live): string
    {
        WorkflowRunProjection::of($live)->openLocal($live, $this->runId, 'release', $this->journal->path(), null);

        return $this->runId;
    }

    /** End the run and its row. */
    public function end(AgentLiveRegistry $live, string $status = 'completed'): void
    {
        $this->journal->runEnded($status, 0, 0.0);
        WorkflowRunLease::release($this->directory, $this->runId);
        WorkflowRunProjection::of($live)->closeLocal($live, $this->runId, $status === 'completed' ? SubAgentActivity::OUTCOME_COMPLETE : SubAgentActivity::OUTCOME_CANCELLED);
    }

    /** @return list<string> the messages step $id reads now, as `from:text` */
    public function read(string $id): array
    {
        return array_map(static fn (AgentMessage $m): string => $m->from . ':' . $m->text, AgentInbox::forSession($this->runId)?->drain($id) ?? []);
    }

    public function remove(): void
    {
        WorkflowRunLease::release($this->directory, $this->runId);
        foreach ($this->logs as $log) {
            @unlink($log->path());
            @rmdir(\dirname($log->path()));
        }
        foreach (scandir($this->directory) ?: [] as $file) {
            if ($file !== '.' && $file !== '..') {
                @unlink($this->directory . '/' . $file);
            }
        }
        @rmdir($this->directory);
        @rmdir($this->workflows);
    }
}
