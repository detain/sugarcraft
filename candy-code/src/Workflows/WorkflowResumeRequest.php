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
 * ONE REQUEST, ONE DAEMON. Each request carries a random token that travels
 * in the delegation of the daemon spawned for it, and a daemon takes only the
 * request with its own token: a request whose daemon never took it (it failed
 * to boot, or was refused the run) is stale, and a later resume discards it
 * rather than running an edit nobody sent this time. A foreground resume
 * discards it too ({@see WorkflowEngine::resumePlan()}).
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
        return rtrim($recordDirectory, '/') . '/' . WorkflowRunId::assertValid($runId) . self::SUFFIX;
    }

    /**
     * Stage a resume of $runId with $planYaml (null keeps the stored plan)
     * and $context (null keeps the stored context). Returns the token the
     * daemon must present to take it.
     *
     * @param ?array<string, mixed> $context
     * @param ?string $saved the name $planYaml is saved under as a workflow of the user's
     * @throws \InvalidArgumentException when $runId is not a plan run id
     */
    public static function write(string $recordDirectory, string $runId, ?string $planYaml, ?array $context, ?string $saved = null): string
    {
        $token = bin2hex(random_bytes(16));
        $request = ['runId' => $runId, 'token' => $token];
        if ($planYaml !== null) {
            $request['plan'] = $planYaml;
            $request['saved'] = $saved;
        }
        if ($context !== null) {
            // An empty context is an object, not a list, when it is read back.
            $request['context'] = $context === [] ? new \stdClass() : $context;
        }

        AtomicJsonFile::new(self::pathFor($recordDirectory, $runId))
            ->withPermissions(0600)
            ->write($request);

        return $token;
    }

    /**
     * The staged resume of $runId that carries $token, removed as it is read;
     * null when none was staged for it. A request with another token (or
     * none, for a daemon spawned without one) is stale and is removed unrun.
     *
     * @return ?array{plan: ?string, saved: ?string, context: ?array<string, mixed>}
     */
    public static function take(string $recordDirectory, string $runId, ?string $token): ?array
    {
        if (!WorkflowRunId::isValid($runId)) {
            return null;
        }
        $path = self::pathFor($recordDirectory, $runId);
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($path), true);
        @unlink($path);
        if (!is_array($data) || ($data['runId'] ?? null) !== $runId) {
            return null;
        }
        if ($token === null || !is_string($data['token'] ?? null) || !hash_equals($data['token'], $token)) {
            return null;
        }

        return [
            'plan' => is_string($data['plan'] ?? null) ? $data['plan'] : null,
            'saved' => is_string($data['saved'] ?? null) ? $data['saved'] : null,
            'context' => is_array($data['context'] ?? null) ? $data['context'] : null,
        ];
    }

    /** Remove any resume staged for $runId, unrun. */
    public static function discard(string $recordDirectory, string $runId): void
    {
        if (!WorkflowRunId::isValid($runId)) {
            return;
        }
        $path = self::pathFor($recordDirectory, $runId);
        if (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }
}
