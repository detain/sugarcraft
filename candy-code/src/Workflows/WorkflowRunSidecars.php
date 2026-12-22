<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;

/**
 * The small files a plan run keeps beside its record and stored plan: its
 * driver lease ({@see WorkflowRunLease}), its progress journal and the one
 * rotated generation of it ({@see WorkflowProgressJournal}), a background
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

    private function __construct()
    {
    }

    public static function reportPath(string $recordDirectory, string $runId): string
    {
        return rtrim($recordDirectory, '/') . '/' . $runId . self::REPORT_SUFFIX;
    }

    /**
     * Remove every sidecar of $runId under $recordDirectory, its transcripts
     * under $transcriptRoot (null is the default sub-agents root) and its
     * mailboxes beside those.
     */
    public static function remove(string $recordDirectory, string $runId, ?string $transcriptRoot = null): void
    {
        // Built here, not through each owner's pathFor(): the prune passes
        // whatever `plan-*.plan` names it found, and must clear those too.
        $journal = rtrim($recordDirectory, '/') . '/' . $runId . WorkflowProgressJournal::SUFFIX;
        foreach ([
            WorkflowRunLease::pathFor($recordDirectory, $runId),
            $journal,
            $journal . '.1',
            $journal . WorkflowProgressJournal::LOCK_SUFFIX,
            self::reportPath($recordDirectory, $runId),
            rtrim($recordDirectory, '/') . '/' . $runId . WorkflowResumeRequest::SUFFIX,
        ] as $file) {
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }
        $root = $transcriptRoot ?? SubAgentTranscriptLog::defaultRoot();
        if ($root === null || $root === '' || !WorkflowRunId::isRun($runId)) {
            return;
        }
        self::removeDirectory(SubAgentTranscriptLog::directoryFor($runId, $root), 0);
        self::removeDirectory(AgentInbox::directoryFor($runId, \dirname(rtrim($root, '/')) . '/' . AgentInbox::DIR_NAME), 1);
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
