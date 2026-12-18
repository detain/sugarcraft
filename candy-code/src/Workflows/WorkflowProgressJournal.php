<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Support\LineAppends;

/**
 * A plan run's progress feed: one small JSON line per event, appended to
 * `<runId>.progress.jsonl` beside the run record while the run executes.
 *
 * WHY A JOURNAL. A background run executes in a daemon, so the host cannot
 * see the engine's state; and the run record is written only when a stage
 * settles and is megabytes once a fan-out is in it. The journal is the cheap
 * middle: the host tails a few hundred bytes per poll
 * ({@see WorkflowProgressTail}) and learns which stage runs, how many of its
 * agents are working, finished or failed, and what they spent — the stage
 * progress a workflow row shows instead of only its start and its end.
 *
 * WHO WRITES. The engine's stage lifecycle (started, completed, failed) via
 * {@see sink()}, and every stage agent's start and settle via
 * {@see WorkflowAgentObserver}, from whichever process runs the agent —
 * forked members of a parallel stage included. Each line is one write under
 * `flock(LOCK_EX)` ({@see LineAppends}), well under a pipe buffer, so writers
 * never interleave inside a line.
 *
 * BOUNDED. Past {@see MAX_BYTES} the file rotates to `.1` (one generation
 * kept) and a fresh one starts, so a long run's feed stays a few megabytes at
 * most. The size check, the rename and the append all happen under one
 * `flock` on a `.lock` file beside the journal: two writers can never both
 * rotate (which would throw a whole generation away), and no line lands in
 * a file after it was renamed. A tail that was part-way through the old file
 * finishes it from `.1` before it starts on the fresh one
 * ({@see WorkflowProgressTail}). Best effort throughout: a line that cannot be
 * written is lost, never an error in the run.
 */
final class WorkflowProgressJournal
{
    public const SUFFIX = '.progress.jsonl';

    /** The rotation lock beside the journal. */
    public const LOCK_SUFFIX = '.lock';

    /** The size past which the journal rotates. */
    public const MAX_BYTES = 2_097_152;

    /** An error head is clipped to this many characters. */
    public const ERROR_MAX = 240;

    public const E_RUN = 'run';
    public const E_STAGE = 'stage';
    public const E_AGENT = 'agent';
    public const E_END = 'end';

    private function __construct(
        private readonly string $path,
    ) {
    }

    /**
     * The journal of run $runId, kept in the run-record directory $recordDirectory.
     *
     * @throws \InvalidArgumentException when $runId is not a plan run id
     */
    public static function forRun(string $recordDirectory, string $runId): self
    {
        return new self(self::pathFor($recordDirectory, $runId));
    }

    public static function at(string $path): self
    {
        return new self($path);
    }

    /** @throws \InvalidArgumentException when $runId is not a plan run id */
    public static function pathFor(string $recordDirectory, string $runId): string
    {
        return rtrim($recordDirectory, '/') . '/' . WorkflowRunId::assertValid($runId) . self::SUFFIX;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * The run began (or resumed): its name and its stages in order, so the
     * reader can say "stage 2 of 5".
     *
     * @param list<string> $stages
     */
    public function runStarted(string $runId, string $name, array $stages): bool
    {
        return $this->append(self::E_RUN, ['run' => $runId, 'name' => $name, 'stages' => array_values($stages)]);
    }

    public function stage(string $stage, string $status, int $round = 0, ?string $error = null): bool
    {
        return $this->append(self::E_STAGE, [
            'stage' => $stage,
            'status' => $status,
            'round' => $round,
            'error' => $error === null ? null : self::clip($error),
        ]);
    }

    public function agentStarted(string $agentId, string $name, ?string $transcript = null): bool
    {
        return $this->append(self::E_AGENT, ['agent' => $agentId, 'name' => $name, 'status' => 'running', 'transcript' => $transcript]);
    }

    public function agentSettled(string $agentId, string $name, string $status, int $tokens, float $cost, ?string $error = null, ?string $transcript = null): bool
    {
        return $this->append(self::E_AGENT, [
            'agent' => $agentId,
            'name' => $name,
            'status' => $status,
            'tokens' => $tokens,
            'cost' => $cost,
            'error' => $error === null ? null : self::clip($error),
            'transcript' => $transcript,
        ]);
    }

    public function runEnded(string $status, int $tokens, float $cost): bool
    {
        return $this->append(self::E_END, ['status' => $status, 'tokens' => $tokens, 'cost' => $cost]);
    }

    /**
     * The engine's stage-lifecycle sink, for {@see WorkflowEngine::setProgressSink()}.
     *
     * @return \Closure(string, string, int, ?string): void
     */
    public function sink(): \Closure
    {
        return function (string $stage, string $status, int $round, ?string $error): void {
            $this->stage($stage, $status, $round, $error);
        };
    }

    /** @param array<string, mixed> $fields */
    private function append(string $event, array $fields): bool
    {
        $line = json_encode(
            ['e' => $event, 't' => round(microtime(true), 3)] + $fields,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION,
        );
        if ($line === false) {
            return false;
        }

        $lock = $this->lock();
        try {
            clearstatcache(true, $this->path);
            $size = @filesize($this->path);
            if ($lock !== null && $size !== false && $size > self::MAX_BYTES && !is_link($this->path)) {
                @rename($this->path, $this->path . '.1');
            }

            return LineAppends::append($this->path, $line . "\n");
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * The rotation lock, held; null when it cannot be had — the line is then
     * still appended, but the journal is never rotated without it.
     *
     * @return resource|null
     */
    private function lock()
    {
        $path = $this->path . self::LOCK_SUFFIX;
        $dir = \dirname($path);
        if (is_link($path) || (!is_dir($dir) && !@mkdir($dir, 0o700, true) && !is_dir($dir))) {
            return null;
        }
        $previous = umask(0o077);
        try {
            $handle = @fopen($path, 'c');
        } finally {
            umask($previous);
        }
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    private static function clip(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strimwidth($text, 0, self::ERROR_MAX, '…', 'UTF-8');
    }
}
