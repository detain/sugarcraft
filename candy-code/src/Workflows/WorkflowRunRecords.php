<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Which run record an identifier names, among all in a record directory.
 *
 * A saved workflow's record is named for the workflow, or for the run when that
 * name was taken as the run began: by a record that can still be resumed, or by
 * a run that has not written its own yet. So several runs of one workflow can
 * be on the disk at once, and a file name alone does not say whose it is.
 *
 * - A run ID means that run, whatever its file is called.
 * - A workflow's name means the newest of its records: the one written last,
 *   and of two written in the same second the one whose run began last.
 *
 * A plan run's record is found by its ID, and by a name only when the plan is a
 * workflow the user saved, as `/workflow run` hands it to the background.
 */
final class WorkflowRunRecords
{
    private function __construct()
    {
    }

    /**
     * The record $identifier (a run ID or a workflow name, without a path)
     * names, or null when there is none.
     *
     * @param string $recordDirectory {@see WorkflowEngine::runRecordDirectory()}
     */
    public static function find(string $recordDirectory, string $identifier): ?string
    {
        $named = rtrim($recordDirectory, '/') . '/' . $identifier . '.json';
        $newest = null;
        $age = [];
        // Sorted by glob(), so that equals are decided alike on every machine.
        foreach (glob(rtrim($recordDirectory, '/') . '/*.json') ?: [] as $file) {
            $facts = WorkflowRecordFacts::of($file);
            if ($facts === null) {
                continue;
            }
            if (($facts['workflowId'] ?? null) === $identifier) {
                return $file;
            }
            if ($file !== $named && ($facts[($facts['planRun'] ?? null) === true ? 'savedAs' : 'workflowPath'] ?? null) !== $identifier) {
                continue;
            }
            // Beside a record named for its run, the one named for the
            // workflow is the older: its name was taken already.
            $itsAge = [(int) @filemtime($file), self::time($facts['startedAt'] ?? null), $file === $named ? 0 : 1];
            if ($newest === null || $itsAge > $age) {
                [$newest, $age] = [$file, $itsAge];
            }
        }

        return $newest;
    }

    private static function time(mixed $value): int
    {
        return \is_string($value) ? (int) strtotime($value) : 0;
    }
}
