<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Core\Util\AtomicJsonFile;

/**
 * A resume handed to the daemon WITH an edited plan or context: written by
 * the `Workflow` tool beside the run record before it spawns the daemon, and
 * taken (read and removed) by the daemon before it resumes the run.
 *
 * WHY A FILE. The daemon resumes by run id alone, because plan bytes must
 * never travel through the world-readable argv. Without this a background
 * `resumeFrom` that carried an edited plan ran the OLD stored plan: the edit
 * was linted, judged ask-free and then silently dropped. The request keeps
 * the edit apart from the stored plan until the daemon resumes, so the
 * resume still compares the new context against the one the run last used —
 * the rule that decides how much of the record it may carry.
 *
 * 0600, published by rename: it holds the plan and context verbatim.
 */
final class WorkflowResumeRequest
{
    public const SUFFIX = '.resume.json';

    private function __construct()
    {
    }

    public static function pathFor(string $recordDirectory, string $runId): string
    {
        return rtrim($recordDirectory, '/') . '/' . $runId . self::SUFFIX;
    }

    /**
     * Stage a resume of $runId with $planYaml (null keeps the stored plan)
     * and $context (null keeps the stored context).
     *
     * @param ?array<string, mixed> $context
     */
    public static function write(string $recordDirectory, string $runId, ?string $planYaml, ?array $context): void
    {
        $request = ['runId' => $runId];
        if ($planYaml !== null) {
            $request['plan'] = $planYaml;
        }
        if ($context !== null) {
            // An empty context is an object, not a list, when it is read back.
            $request['context'] = $context === [] ? new \stdClass() : $context;
        }

        AtomicJsonFile::new(self::pathFor($recordDirectory, $runId))
            ->withPermissions(0600)
            ->write($request);
    }

    /**
     * The staged resume of $runId, removed as it is read; null when none
     * was staged.
     *
     * @return ?array{plan: ?string, context: ?array<string, mixed>}
     */
    public static function take(string $recordDirectory, string $runId): ?array
    {
        $path = self::pathFor($recordDirectory, $runId);
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);
        @unlink($path);
        if (!is_array($data) || ($data['runId'] ?? null) !== $runId) {
            return null;
        }

        return [
            'plan' => is_string($data['plan'] ?? null) ? $data['plan'] : null,
            'context' => is_array($data['context'] ?? null) ? $data['context'] : null,
        ];
    }
}
