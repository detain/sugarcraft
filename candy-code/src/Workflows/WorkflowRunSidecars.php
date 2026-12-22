<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;

/**
 * What a run keeps on disk. Beside its record and a plan run's stored plan
 * and captures (the plan as YAML among them, {@see editablePlanPath()}): its driver lease ({@see WorkflowRunLease}), its progress journal and the one
 * rotated generation of it ({@see WorkflowProgressJournal}), the items of the
 * stage in flight ({@see ItemJournal}), a background
 * run's full report ({@see REPORT_SUFFIX}) and a staged resume
 * ({@see WorkflowResumeRequest}) — and its stage agents' transcripts and
 * mailboxes, each kept in a directory named for the run. One list, so
 * the retention prune removes exactly what the run wrote and nothing else,
 * and the transcripts last exactly as long as the record they explain.
 */
final class WorkflowRunSidecars
{
    /** A background run's full report, written by the daemon beside the record. */
    public const REPORT_SUFFIX = '.report.md';

    private const EDITABLE_PLAN = 'plan.yaml';

    private function __construct()
    {
    }

    public static function reportPath(string $recordDirectory, string $runId): string
    {
        return rtrim($recordDirectory, '/') . '/' . $runId . self::REPORT_SUFFIX;
    }

    /**
     * The plan of a Workflow-tool run as YAML, to edit and resume the run with.
     * It is among the captures because that is the one place under the records
     * the session's file tools may read.
     */
    public static function editablePlanPath(string $recordDirectory, string $runId): string
    {
        return rtrim($recordDirectory, '/') . '/' . $runId . '.stages/' . self::EDITABLE_PLAN;
    }

    /** $path when it is the editable plan of a run of $recordDirectory, else null. */
    public static function asEditablePlan(string $recordDirectory, string $path): ?string
    {
        $real = realpath($path);
        $records = realpath($recordDirectory);
        $runId = $real === false ? '' : basename(\dirname($real), '.stages');

        return $real !== false && $records !== false && WorkflowRunId::isValid($runId) && $real === self::editablePlanPath($records, $runId) ? $real : null;
    }

    /**
     * Every file and directory $runId owns, present or not: those under
     * $recordDirectory, its transcripts under $transcriptRoot (null is the
     * default sub-agents root) and its mailboxes beside those.
     *
     * @return list<string>
     */
    public static function pathsOf(string $recordDirectory, string $runId, ?string $transcriptRoot = null): array
    {
        if (!WorkflowRunId::isRun($runId)) {
            return [];
        }
        $base = rtrim($recordDirectory, '/') . '/' . $runId;
        $journal = $base . WorkflowProgressJournal::SUFFIX;
        $paths = [
            $base . '.json',
            $base . '.plan',
            $base . '.stages',
            $base . '.items',
            $journal,
            $journal . '.1',
            $journal . WorkflowProgressJournal::LOCK_SUFFIX,
            self::reportPath($recordDirectory, $runId),
            $base . WorkflowResumeRequest::SUFFIX,
            $base . ItemJournal::SUFFIX,
        ];
        $root = $transcriptRoot ?? SubAgentTranscriptLog::defaultRoot();
        if ($root !== null && $root !== '') {
            $paths[] = SubAgentTranscriptLog::directoryFor($runId, $root);
            $paths[] = AgentInbox::directoryFor($runId, \dirname(rtrim($root, '/')) . '/' . AgentInbox::DIR_NAME);
        }
        // Last: held while the rest is deleted, it refuses a resume of half a run.
        $paths[] = WorkflowRunLease::pathFor($recordDirectory, $runId);

        return $paths;
    }

    /** Remove everything {@see pathsOf()} names. */
    public static function remove(string $recordDirectory, string $runId, ?string $transcriptRoot = null): void
    {
        foreach (self::pathsOf($recordDirectory, $runId, $transcriptRoot) as $path) {
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } else {
                // Two levels: a run's mailboxes are a directory per agent.
                self::removeDirectory($path, 1);
            }
        }
    }

    /** Remove $dir, its files and $depth levels of directories. A link is unlinked, never followed. */
    private static function removeDirectory(string $dir, int $depth): void
    {
        if (is_link($dir)) {
            @unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            $path = $dir . '/' . $entry;
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            } elseif ($depth > 0) {
                self::removeDirectory($path, $depth - 1);
            }
        }
        @rmdir($dir);
    }
}
