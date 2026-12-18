<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The small files a plan run keeps beside its record and stored plan: its
 * driver lease ({@see WorkflowRunLease}), its progress journal and the one
 * rotated generation of it ({@see WorkflowProgressJournal}), a background
 * run's full report ({@see REPORT_SUFFIX}) and a staged resume
 * ({@see WorkflowResumeRequest}). One list, so the retention prune removes
 * exactly what the run wrote and nothing else.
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

    /** Remove every sidecar of $runId under $recordDirectory. */
    public static function remove(string $recordDirectory, string $runId): void
    {
        $journal = WorkflowProgressJournal::pathFor($recordDirectory, $runId);
        foreach ([
            WorkflowRunLease::pathFor($recordDirectory, $runId),
            $journal,
            $journal . '.1',
            self::reportPath($recordDirectory, $runId),
            WorkflowResumeRequest::pathFor($recordDirectory, $runId),
        ] as $file) {
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }
    }
}
