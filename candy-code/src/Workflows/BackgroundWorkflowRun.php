<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;

/**
 * The daemon's side of a backgrounded plan run: resume the claimed run by id,
 * keep its progress journal and per-agent transcripts while it works, write
 * its full report beside the record, and hand back the compact summary the
 * session buffer carries.
 *
 * THE PLAN THAT RUNS IS THE ONE THE CALLER SENT. A resume that carried an
 * edited plan or context staged it as a {@see WorkflowResumeRequest}; it is
 * taken here and handed to {@see WorkflowEngine::resumePlan()}, so the edit
 * the caller linted and judged ask-free is the edit that executes, and the
 * new context is still compared against the one the run last used.
 *
 * RESULT DELIVERY. The buffer gets a compact summary —
 * the headline, one line per stage with its agent counts and spend, the
 * failures, the report path and the resume hint — well under the
 * announcement cap, and the full report (the same JSON document a foreground
 * call returns, with every stage's output in its capture file) goes to
 * `<runId>.report.md` (0600) beside the record.
 *
 * A budget pause, a cancellation and a signal pause are STOPS, not failures:
 * the run is resumable and the session settles `stopped`.
 */
final class BackgroundWorkflowRun
{
    public const OUTCOME_COMPLETED = 'completed';
    public const OUTCOME_STOPPED = 'stopped';
    public const OUTCOME_FAILED = 'failed';

    /** The longest summary the session buffer is handed, in characters. */
    public const SUMMARY_MAX_CHARS = 15_900;

    /** The most announcements the summary lists; the newest say why a run stopped. */
    public const SUMMARY_ANNOUNCEMENTS = 10;

    /**
     * @param ?string $workflowsPath the user workflows directory the record lives under; null is the launch's
     * @param ?string $transcriptRoot where per-agent transcripts go; null is the default sub-agents root
     */
    public function __construct(
        private readonly EngineBackend $backend,
        private readonly string $workingDirectory = '',
        private readonly ?string $workflowsPath = null,
        private readonly ?string $transcriptRoot = null,
    ) {
    }

    /**
     * Run (resume) claimed plan run $runId.
     *
     * THE LEASE COMES FIRST. A second daemon for a run that is already being
     * driven (two quick resumes, a foreground resume that won the race) must
     * touch nothing of it: it is refused before it takes the staged edit or
     * writes a line into the live run's journal.
     *
     * @param (\Closure(WorkflowResult, ?string): int)|null $signalPause the engine's signal-pause observer
     * @param ?string $resumeToken the token of the {@see WorkflowResumeRequest} staged for this daemon, if any
     * @return array{outcome: string, summary: string, reason: string, result: ?WorkflowResult}
     */
    public function execute(string $runId, ?int $budget = null, ?\Closure $signalPause = null, ?string $resumeToken = null): array
    {
        if (!WorkflowRunId::isValid($runId)) {
            return self::failed($runId, 'not a Workflow-tool run ID (they read plan-<8 hex>-<n>); nothing was dispatched');
        }
        $root = $this->workingDirectory !== '' ? $this->workingDirectory : null;
        $registry = $this->registry($root);
        [$workflows] = WorkflowTool::backgroundEngineWith($this->backend, $this->workingDirectory, $registry);
        $recordDirectory = $workflows->runRecordDirectory();

        try {
            WorkflowRunLease::acquire($recordDirectory, $runId);
        } catch (\Throwable $e) {
            return self::failed($runId, $e->getMessage());
        }

        try {
            if ($signalPause !== null) {
                $workflows->setSignalPauseHandler($signalPause);
            }

            $workflow = null;
            try {
                $result = WorkflowFeedAttachment::around(
                    $workflows,
                    function () use ($workflows, $registry, $recordDirectory, $runId, $resumeToken, $budget, &$workflow): WorkflowResult {
                        [$workflow, $planYaml, $context, $saved] = $this->planToRun($registry, $recordDirectory, $runId, $resumeToken);

                        return $workflows->resumePlan($runId, $workflow, $planYaml, $context, null, $budget, $saved);
                    },
                    transcriptRoot: $this->transcriptRoot,
                    runId: $runId,
                );
            } catch (\Throwable $e) {
                return self::failed($runId, $e->getMessage());
            }
        } finally {
            WorkflowRunLease::release($recordDirectory, $runId);
        }

        $reportPath = WorkflowRunSidecars::reportPath($recordDirectory, $runId);
        $written = self::writePrivate($reportPath, WorkflowTool::fullReport($workflow, $result, $recordDirectory, $budget) . "\n");

        $outcome = match ($result->status) {
            WorkflowStatus::Completed => self::OUTCOME_COMPLETED,
            WorkflowStatus::Paused, WorkflowStatus::Cancelled => self::OUTCOME_STOPPED,
            default => self::OUTCOME_FAILED,
        };

        return [
            'outcome' => $outcome,
            'summary' => self::summary($workflow, $result, $written ? $reportPath : null, $recordDirectory),
            'reason' => $outcome === self::OUTCOME_COMPLETED
                ? ''
                : 'workflow run ' . $runId . ' ' . $result->status->value
                    . ($result->firstFailure()?->error === null ? '' : ': ' . $result->firstFailure()->error),
            'result' => $result,
        ];
    }

    /** @return array{outcome: string, summary: string, reason: string, result: null} */
    private static function failed(string $runId, string $why): array
    {
        return [
            'outcome' => self::OUTCOME_FAILED,
            'summary' => '',
            'reason' => 'workflow run ' . WorkflowRunId::printable($runId) . ': ' . $why,
            'result' => null,
        ];
    }

    /**
     * The compact summary: headline, the run's result, a line per stage, the failures, what the
     * run announced, the report path and how to resume.
     */
    public static function summary(Workflow $workflow, WorkflowResult $result, ?string $reportPath, string $recordDirectory): string
    {
        $stageCount = \count($workflow->stages);
        $lines = [sprintf(
            "Workflow '%s' %s: %s, %d tokens, $%.4f. Run ID %s.",
            $workflow->name,
            $result->verdict(),
            $result->tally($stageCount),
            $result->totalTokens,
            $result->totalCost,
            $result->workflowId,
        )];
        if ($result->result !== null) {
            $file = WorkflowAnswer::store($result->result, $recordDirectory, $result->workflowId);
            $lines[] = 'Result:';
            $lines[] = $result->result->shown(WorkflowAnswer::MESSAGE, $file ?? $reportPath ?? '');
            $lines[] = 'Stages:';
        }
        foreach ($result->stageResults as $stage) {
            $ok = 0;
            $tokens = 0;
            foreach ($stage->agents as $agent) {
                $ok += $agent->isSuccess() ? 1 : 0;
                $tokens += $agent->tokensUsed;
            }
            $lines[] = sprintf(
                '  %s: %s · %d/%d agents ok · %d tokens%s',
                $stage->stageName,
                $stage->status->value . ($stage->tolerated ? ' (optional)' : ($stage->optionalFailed > 0 ? ', with ' . $stage->optionalFailed . ' optional failed inside' : '')),
                $ok,
                \count($stage->agents),
                $tokens,
                $stage->error === null || $stage->error === '' ? '' : ' — ' . mb_strimwidth(self::oneLine($stage->error), 0, 200, '…', 'UTF-8'),
            );
        }
        $notRun = $stageCount - \count($result->stageResults);
        if ($notRun > 0 && !$result->isSuccess()) {
            $lines[] = sprintf('  %d later stage%s did not run.', $notRun, $notRun === 1 ? '' : 's');
        }
        $announced = \count($result->announcements);
        if ($announced > 0) {
            $lines[] = 'Announcements:';
            if ($announced > self::SUMMARY_ANNOUNCEMENTS) {
                $lines[] = sprintf('  - (%d earlier ones are in the full report)', $announced - self::SUMMARY_ANNOUNCEMENTS);
            }
            foreach (\array_slice($result->announcements, -self::SUMMARY_ANNOUNCEMENTS) as $line) {
                $lines[] = '  - ' . mb_strimwidth(self::oneLine($line), 0, 300, '…', 'UTF-8');
            }
        }
        $lines[] = $reportPath === null
            ? 'Full report: not written; the stage captures are under ' . $recordDirectory
            : 'Full report (every stage row; each stage\'s whole output is in its capture file): ' . $reportPath;
        if ($result->isSuccess() && $result->optionalFailed() > 0) {
            $lines[] = 'What failed was optional and is not tried again by itself. To have it done after all, edit that stage and resume the run: '
                . 'resumeFrom ' . $result->workflowId . ' in the Workflow tool, or /workflow resume ' . $result->workflowId . ' for a saved workflow.';
        }
        if (!$result->isSuccess()) {
            $lines[] = 'Resume it with the Workflow tool: resumeFrom ' . $result->workflowId
                . ($result->status === WorkflowStatus::Paused ? ' (with a larger budget when a budget stopped it).' : '.');
        }

        return mb_substr(implode("\n", $lines), 0, self::SUMMARY_MAX_CHARS, 'UTF-8');
    }

    /**
     * The plan, its YAML, the context this resume runs with and the name the
     * plan is saved under as a workflow of the user's: the staged
     * request's when one was left for this daemon, else the stored plan with
     * the stored context (null). A request staged for another daemon is
     * stale and is discarded by the take.
     *
     * @return array{0: Workflow, 1: string, 2: ?array<string, mixed>, 3: ?string}
     */
    private function planToRun(WorkflowRegistry $registry, string $recordDirectory, string $runId, ?string $resumeToken): array
    {
        $staged = WorkflowResumeRequest::take($recordDirectory, $runId, $resumeToken);
        $planYaml = $staged['plan'] ?? null;
        $saved = $staged['saved'] ?? null;
        if ($planYaml === null) {
            $stored = json_decode((string) @file_get_contents(rtrim($recordDirectory, '/') . '/' . $runId . '.plan'), true);
            if (!is_array($stored) || !is_string($stored['plan'] ?? null)) {
                throw new WorkflowNotRunningException("No Workflow-tool run found with ID '{$runId}' (no stored plan under {$recordDirectory}); nothing was dispatched");
            }
            $planYaml = $stored['plan'];
            $saved = ($stored['saved'] ?? null) === true ? ($stored['savedAs'] ?? '') : null;
        }

        $workflow = $registry->fromYamlString($planYaml, '(Workflow tool plan)');

        // A plan stored before the name was: its own name is the file's as a rule.
        return [$workflow, $planYaml, $staged['context'] ?? null, $saved === '' ? $workflow->name : $saved];
    }

    /**
     * The registry the claim was made through: the user tier the caller
     * named (or the launch's), and the project tier, so a `uses:` of a
     * project workflow resolves in the daemon as it did in the turn.
     */
    private function registry(?string $root): WorkflowRegistry
    {
        try {
            return Bootstrap::workflowRegistry($root, $this->workflowsPath);
        } catch (\Throwable) {
            return $this->workflowsPath === null ? new WorkflowRegistry() : new WorkflowRegistry($this->workflowsPath);
        }
    }

    private static function writePrivate(string $path, string $bytes): bool
    {
        $partial = $path . '.partial';
        $previous = umask(0o077);
        try {
            if (@file_put_contents($partial, $bytes) === false) {
                return false;
            }
        } finally {
            umask($previous);
        }
        @chmod($partial, 0600);
        if (!@rename($partial, $path)) {
            @unlink($partial);

            return false;
        }

        return true;
    }

    private static function oneLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
