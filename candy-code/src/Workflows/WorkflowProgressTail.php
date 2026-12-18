<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The reading side of a {@see WorkflowProgressJournal}: remembers how far it
 * read, reads at most {@see POLL_BYTES} of whole lines per {@see poll()}, and
 * folds them into a {@see WorkflowProgress}.
 *
 * Polled from the host's background tick, never from paint: each poll is one
 * `stat` and, when the file grew, one bounded read — {@see reads()} counts
 * the reads so a test can pin that an idle run costs none. A journal that
 * shrank was rotated; the tail starts over on the fresh file and keeps what
 * it had folded.
 */
final class WorkflowProgressTail
{
    /** The most bytes one poll reads. */
    public const POLL_BYTES = 65_536;

    private int $offset = 0;

    private int $reads = 0;

    private string $name = '';

    /** @var list<string> */
    private array $stages = [];

    private string $stage = '';

    private int $stageIndex = 0;

    private int $stagesSeen = 0;

    /** @var array<string, true> agent ids started and not yet settled */
    private array $running = [];

    private int $ok = 0;

    private int $failed = 0;

    private int $tokens = 0;

    private float $cost = 0.0;

    private string $lastError = '';

    private string $ended = '';

    private function __construct(
        private readonly string $path,
    ) {
    }

    public static function at(string $path): self
    {
        return new self($path);
    }

    public function path(): string
    {
        return $this->path;
    }

    /** File reads this tail has made. */
    public function reads(): int
    {
        return $this->reads;
    }

    /** Read what the journal gained since the last poll; true when the progress changed. */
    public function poll(int $maxBytes = self::POLL_BYTES): bool
    {
        clearstatcache(true, $this->path);
        $size = @filesize($this->path);
        if ($size === false || is_link($this->path)) {
            return false;
        }
        if ($size < $this->offset) {
            $this->offset = 0;
        }
        if ($size === $this->offset) {
            return false;
        }

        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            return false;
        }
        $this->reads++;
        try {
            if (@fseek($handle, $this->offset) !== 0) {
                return false;
            }
            $chunk = (string) fread($handle, max(1, $maxBytes));
        } finally {
            fclose($handle);
        }

        $end = strrpos($chunk, "\n");
        if ($end === false) {
            // A line longer than the window, or one still being written:
            // skip a full window of it rather than stall on it forever.
            if (\strlen($chunk) >= $maxBytes) {
                $this->offset += \strlen($chunk);
            }

            return false;
        }
        $this->offset += $end + 1;

        $changed = false;
        foreach (explode("\n", substr($chunk, 0, $end)) as $line) {
            $event = json_decode($line, true);
            if (is_array($event) && $this->fold($event)) {
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * Read on until the journal is caught up or $budget bytes were read —
     * for a one-shot reader (a tool call) that starts from the top.
     */
    public function drain(int $budget = 4 * WorkflowProgressJournal::MAX_BYTES): WorkflowProgress
    {
        $start = $this->offset;
        do {
            $before = $this->offset;
            $this->poll();
        } while ($this->offset > $before && $this->offset - $start < $budget);

        return $this->snapshot();
    }

    public function snapshot(): WorkflowProgress
    {
        return new WorkflowProgress(
            name: $this->name,
            stages: $this->stages,
            stage: $this->stage,
            stageIndex: $this->stageIndex,
            stageCount: \count($this->stages),
            running: \count($this->running),
            ok: $this->ok,
            failed: $this->failed,
            tokens: $this->tokens,
            costUsd: $this->cost,
            lastError: $this->lastError,
            ended: $this->ended,
        );
    }

    /** @param array<string, mixed> $event */
    private function fold(array $event): bool
    {
        switch ($event['e'] ?? null) {
            case WorkflowProgressJournal::E_RUN:
                $this->name = is_string($event['name'] ?? null) ? $event['name'] : $this->name;
                $stages = is_array($event['stages'] ?? null) ? $event['stages'] : [];
                $this->stages = array_values(array_filter($stages, 'is_string'));
                $this->ended = '';

                return true;

            case WorkflowProgressJournal::E_STAGE:
                $stage = is_string($event['stage'] ?? null) ? $event['stage'] : '';
                if ($stage === '') {
                    return false;
                }
                $status = (string) ($event['status'] ?? '');
                if ($status === 'started') {
                    if ($stage !== $this->stage) {
                        $this->stagesSeen++;
                    }
                    $this->stage = $stage;
                    $position = array_search($stage, $this->stages, true);
                    $this->stageIndex = $position === false ? $this->stagesSeen : $position + 1;
                    // The counts are the stage in flight's: a new stage (or a
                    // new round of a loop) starts them over.
                    $this->ok = 0;
                    $this->failed = 0;
                } elseif (is_string($event['error'] ?? null) && $event['error'] !== '') {
                    $this->lastError = $stage . ': ' . $event['error'];
                }

                return true;

            case WorkflowProgressJournal::E_AGENT:
                $agent = is_string($event['agent'] ?? null) ? $event['agent'] : '';
                if ($agent === '') {
                    return false;
                }
                $status = (string) ($event['status'] ?? '');
                if ($status === 'running') {
                    $this->running[$agent] = true;

                    return true;
                }
                unset($this->running[$agent]);
                $status === 'completed' ? $this->ok++ : $this->failed++;
                $this->tokens += is_int($event['tokens'] ?? null) ? $event['tokens'] : 0;
                $this->cost += is_float($event['cost'] ?? null) || is_int($event['cost'] ?? null) ? (float) $event['cost'] : 0.0;
                if ($status !== 'completed' && is_string($event['error'] ?? null) && $event['error'] !== '') {
                    $this->lastError = $event['error'];
                }

                return true;

            case WorkflowProgressJournal::E_END:
                $this->ended = (string) ($event['status'] ?? '');
                $this->running = [];

                return true;
        }

        return false;
    }
}
