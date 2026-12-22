<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Gives one engine run its feed: the progress journal, a transcript per stage
 * agent, and the journal's closing line.
 *
 * WHY ONE PLACE. Each way to start a run wired this itself or not at all. The
 * `Workflow` tool wrote no closing line when a run threw, and `/workflow run`
 * and `candy-code workflow run` had no journal, so nothing could show their
 * steps. {@see around()} is now what the tool, the daemon, the slash command
 * and the command-line verb all call.
 *
 * It arms the engine's run-started sink, because only the engine knows the id
 * a run gets, and takes every seat back when the run is over: the `/workflow`
 * engine lives as long as the session, and an observer left on it would write
 * the next run's agents into this one's journal.
 */
final class WorkflowFeedAttachment
{
    private ?WorkflowProgressJournal $journal = null;

    /** The saved workflow's run whose lease this attachment took; a plan run's is the engine's. */
    private ?string $leased = null;

    /**
     * @param ?\Closure(string, Workflow, string): void $onStarted told the run's id, workflow and journal path once
     *        the run has them
     */
    private function __construct(
        private readonly WorkflowEngine $engine,
        private readonly ?\Closure $onStarted,
        private readonly ?string $transcriptRoot,
    ) {
    }

    /**
     * Run $run, which starts or resumes one run on $engine, with its feed
     * attached.
     *
     * @param \Closure(): WorkflowResult $run
     * @param ?\Closure(string, Workflow, string): void $onStarted see the constructor
     * @param ?string $transcriptRoot where per-agent transcripts go; null is the default sub-agents root
     * @param ?string $runId the run's id when the caller already holds the run, so that a start that fails
     *        before the engine announces it is still closed in the journal
     * @throws \Throwable what $run throws, after the journal was closed as failed
     */
    public static function around(WorkflowEngine $engine, \Closure $run, ?\Closure $onStarted = null, ?string $transcriptRoot = null, ?string $runId = null): WorkflowResult
    {
        $feed = new self($engine, $onStarted, $transcriptRoot);
        if ($runId !== null) {
            $feed->journal = WorkflowProgressJournal::forRun($engine->runRecordDirectory(), $runId);
        }
        $engine->setRunStartedSink($feed->started(...));
        $result = null;
        try {
            return $result = $feed->advised($run());
        } finally {
            $engine->setRunStartedSink(null);
            $engine->setProgressSink(null);
            $engine->setAgentObserver(null);
            $feed->journal?->runEnded(
                $result === null ? WorkflowStatus::Failed->value : $result->status->value,
                $result->totalTokens ?? 0,
                $result->totalCost ?? 0.0,
                $result?->optionalFailed() ?? 0,
            );
            // After the end line, so a reader that finds it free has the whole journal.
            if ($feed->leased !== null) {
                WorkflowRunLease::release($engine->runRecordDirectory(), $feed->leased);
            }
        }
    }

    /** $result with what its agents were refused, said in the journal too. */
    private function advised(WorkflowResult $result): WorkflowResult
    {
        $advice = $this->journal === null ? [] : RefusedCommands::advice($this->journal->path());
        foreach ($advice as ['stage' => $stage, 'line' => $line]) {
            $this->journal?->announced($line, 'refusals', $stage);
        }

        return $result->withAnnouncements(array_column($advice, 'line'));
    }

    private function started(string $runId, Workflow $workflow, ?string $session): void
    {
        if (!WorkflowRunId::isRun($runId)) {
            // A workflow whose name would not make a safe file name runs
            // without a feed, as every saved workflow used to.
            return;
        }
        $journal = $this->journal = WorkflowProgressJournal::forRun($this->engine->runRecordDirectory(), $runId);
        $unfinished = UnfinishedSteps::of($journal->path());
        $journal->runStarted($runId, $workflow->name, self::stageNames($workflow), $session, ResumableRuns::place($this->engine->surroundings()->root));
        if (!WorkflowRunId::isValid($runId)) {
            // After the first line, which makes the directory on the first run.
            // Its record is first written as its first stage starts; until then
            // the lease is what says this run has a process.
            try {
                WorkflowRunLease::acquire($this->engine->runRecordDirectory(), $runId);
                $this->leased = $runId;
            } catch (WorkflowNotRunningException) {
                // Whether the run may start is the engine's to say, not the feed's.
            }
        }
        $this->engine->setProgressSink($journal->sink());
        $this->engine->setAgentObserver(new WorkflowAgentObserver($journal, $runId, $this->transcriptRoot, $unfinished, $this->engine->surroundings()->root));
        if ($this->onStarted !== null) {
            ($this->onStarted)($runId, $workflow, $journal->path());
        }
    }

    /**
     * The workflow's stage names in order, for "stage 2 of 5".
     *
     * @return list<string>
     */
    private static function stageNames(Workflow $workflow): array
    {
        $names = [];
        foreach ($workflow->stages as $stage) {
            if (is_array($stage) && is_string($stage['name'] ?? null)) {
                $names[] = $stage['name'];
            }
        }

        return $names;
    }
}
