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
 * THE LINES. Every line has `e` (its kind) and `t` (Unix time, milliseconds).
 * A reader ignores what it does not know, and every field added later is
 * optional, so journals of older versions still read.
 *
 *  - `run`    a leg of the run began: `run` (its id), `name` (the workflow's),
 *             `stages` (their names in order), `session` (the session that
 *             started the run; absent when none is known), `dir` (the project
 *             directory of the leg; absent in older journals). A resume writes
 *             another one. `carried: true` marks the copy a rotation puts at
 *             the top of the fresh file, which is not a new leg.
 *  - `stage`  a stage started or settled: `stage`, `status` (`started` or its
 *             end), `round` (its `loop:` round), `error`; `optional: true` on a
 *             failure the run went on without, and for a stage of an included
 *             workflow `within`, the `uses:` stages around it ({@see StepLabel}).
 *  - `agent`  a stage agent, or a command, started an attempt or ended one:
 *             `agent` (its id), `name` (the task's name, else its step's),
 *             `status` (`running`, or `completed`, `failed`, `timed_out`,
 *             `stopped`), `transcript` (path, or null), `attempt` (from 1),
 *             `model`, `kind` (`command`; absent for an agent), and which piece
 *             of the run it is: `within`, `stage`, `item`, `index`, `step`,
 *             `role`, `round`, `stageRound` ({@see StepLabel}). An end adds
 *             `tokens`, `cost` and `error`. `by: engine` marks an end the engine wrote
 *             for an agent whose process may have been killed before it could;
 *             its `tokens` and `cost` cover every attempt.
 *  - `announce` a line the run announced: `line`, `kind` (`announce` for the
 *             plan's own, else what the engine reports: `truncation`,
 *             `casualties`, `budget`, …) and, when it is about one, `stage`.
 *  - `refused` an agent's Bash call was refused by its own `tools:`: `agent`,
 *             `stage` and `patterns`, those that would have allowed it
 *             ({@see RefusedCommands}).
 *  - `end`    the leg ended: `status`, `tokens`, `cost`, and `optionalFailed`,
 *             how many optional stages failed, when any did.
 *
 * {@see WorkflowStepFeed} reads them back as steps and {@see
 * WorkflowProgressTail} as counts; neither needs a caller to know the lines.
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

    /** An announcement is clipped to this many characters; the run's report has it whole. */
    public const ANNOUNCE_MAX = 1_000;

    /** The `by` of an agent's end the engine wrote, not the process that ran the agent. */
    public const BY_ENGINE = 'engine';

    public const E_RUN = 'run';
    public const E_STAGE = 'stage';
    public const E_AGENT = 'agent';
    public const E_ANNOUNCE = 'announce';
    public const E_REFUSED = 'refused';
    public const E_END = 'end';

    private function __construct(
        private readonly string $path,
    ) {
    }

    /**
     * The journal of run $runId (a plan run's or a saved workflow's), kept in the run-record directory $recordDirectory.
     *
     * @throws \InvalidArgumentException when $runId is not a run id
     */
    public static function forRun(string $recordDirectory, string $runId): self
    {
        return new self(self::pathFor($recordDirectory, $runId));
    }

    public static function at(string $path): self
    {
        return new self($path);
    }

    /** @throws \InvalidArgumentException when $runId is not a run id */
    public static function pathFor(string $recordDirectory, string $runId): string
    {
        return rtrim($recordDirectory, '/') . '/' . WorkflowRunId::assertRun($runId) . self::SUFFIX;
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
     * @param ?string $session the session that started the run, not the one that resumed it; null when it is not known
     * @param ?string $directory the project directory this leg runs in; null when it is not known
     */
    public function runStarted(string $runId, string $name, array $stages, ?string $session = null, ?string $directory = null): bool
    {
        return $this->append(self::E_RUN, ['run' => $runId, 'name' => $name, 'stages' => array_values($stages)] + ($session === null ? [] : ['session' => $session]) + ($directory === null ? [] : ['dir' => $directory]));
    }

    /** @param list<array{stage: string, round: int}> $within the `uses:` stages around it */
    public function stage(string $stage, string $status, int $round = 0, ?string $error = null, bool $optional = false, array $within = []): bool
    {
        return $this->append(self::E_STAGE, [
            'stage' => $stage,
            'status' => $status,
            'round' => $round,
            'error' => $error === null ? null : self::clip($error),
        ] + ($optional ? ['optional' => true] : []) + ($within === [] ? [] : ['within' => $within]));
    }

    public function announced(string $line, string $kind, ?string $stage = null): bool
    {
        return $this->append(self::E_ANNOUNCE, ['line' => self::clip($line, self::ANNOUNCE_MAX), 'kind' => $kind] + ($stage === null ? [] : ['stage' => $stage]));
    }

    /** @param list<string> $patterns {@see RefusedCommands::patterns()} */
    public function commandRefused(string $agentId, string $stage, array $patterns): bool
    {
        return $this->append(self::E_REFUSED, ['agent' => $agentId, 'stage' => $stage, 'patterns' => array_map(self::clip(...), \array_slice($patterns, 0, 8))]);
    }

    /** The agent $agentId began attempt $attempt. */
    public function agentStarted(string $agentId, string $name, ?string $transcript = null, ?StepLabel $label = null, int $attempt = 1, string $model = '', string $kind = WorkflowStep::KIND_AGENT): bool
    {
        return $this->append(self::E_AGENT, [
            'agent' => $agentId,
            'name' => $name,
            'status' => WorkflowStep::RUNNING,
            'transcript' => $transcript,
        ] + self::identity($label, $attempt, $model, $kind));
    }

    /**
     * Attempt $attempt of agent $agentId ended.
     *
     * @param bool $byEngine the engine writes for an agent whose own process
     *        may not have: a second line for the same attempt is expected, and
     *        its spend is every attempt's together
     */
    public function agentSettled(string $agentId, string $name, string $status, int $tokens, float $cost, ?string $error = null, ?string $transcript = null, ?StepLabel $label = null, int $attempt = 1, string $model = '', string $kind = WorkflowStep::KIND_AGENT, bool $byEngine = false): bool
    {
        return $this->append(self::E_AGENT, [
            'agent' => $agentId,
            'name' => $name,
            'status' => $status,
            'tokens' => $tokens,
            'cost' => $cost,
            'error' => $error === null ? null : self::clip($error),
            'transcript' => $transcript,
        ] + self::identity($label, $attempt, $model, $kind) + ($byEngine ? ['by' => self::BY_ENGINE] : []));
    }

    /**
     * The part of an agent line that says which piece of the run it is. Every
     * line repeats it, so an end still names its step after the rotation took
     * the start away. Only what says something is written.
     *
     * @return array<string, mixed>
     */
    private static function identity(?StepLabel $label, int $attempt, string $model, string $kind): array
    {
        return ($label?->toArray() ?? [])
            + ['attempt' => max(1, $attempt)]
            + ($model === '' ? [] : ['model' => $model])
            + ($kind === WorkflowStep::KIND_AGENT ? [] : ['kind' => $kind]);
    }

    public function runEnded(string $status, int $tokens, float $cost, int $optionalFailed = 0): bool
    {
        return $this->append(self::E_END, ['status' => $status, 'tokens' => $tokens, 'cost' => $cost] + ($optionalFailed > 0 ? ['optionalFailed' => $optionalFailed] : []));
    }

    /**
     * The engine's stage-lifecycle sink, for {@see WorkflowEngine::setProgressSink()}.
     *
     * @return \Closure(string, string, int, ?string, bool, list<array{stage: string, round: int}>): void
     */
    public function sink(): \Closure
    {
        return function (string $stage, string $status, int $round, ?string $error, bool $optional = false, array $within = []): void {
            $this->stage($stage, $status, $round, $error, $optional, $within);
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
                $header = $this->header();
                if (@rename($this->path, $this->path . '.1') && $header !== null) {
                    LineAppends::append($this->path, $header . "\n");
                }
            }

            // A writer killed in the middle of its line left no newline, and
            // would take this line with it.
            $torn = $lock !== null && self::endsMidLine($this->path);

            return LineAppends::append($this->path, ($torn ? "\n" : '') . $line . "\n");
        } finally {
            if ($lock !== null) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private static function endsMidLine(string $path): bool
    {
        $handle = is_file($path) && !is_link($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            return false;
        }
        $last = @fseek($handle, -1, SEEK_END) === 0 ? fgetc($handle) : false;
        fclose($handle);

        return $last !== false && $last !== "\n";
    }

    /**
     * The journal's newest `run` line, marked as a copy, for the top of the
     * fresh file: two rotations on, the run would otherwise have lost its
     * name, its stages and its session. Null when there is none.
     */
    private function header(): ?string
    {
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            return null;
        }
        $header = null;
        try {
            while (($line = fgets($handle)) !== false) {
                if (str_starts_with($line, '{"e":"' . self::E_RUN . '"')) {
                    $header = $line;
                }
            }
        } finally {
            fclose($handle);
        }
        $event = $header === null ? null : json_decode($header, true);
        if (!is_array($event)) {
            return null;
        }
        $line = json_encode($event + ['carried' => true], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);

        return $line === false ? null : $line;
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

    private static function clip(string $text, int $max = self::ERROR_MAX): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strimwidth($text, 0, $max, '…', 'UTF-8');
    }
}
