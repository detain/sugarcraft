<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Where a plan run stands, folded from its {@see WorkflowProgressJournal}:
 * the stage in flight and its place in the plan, how many of that stage's
 * agents are working, finished and failed, and the run's spend so far.
 *
 * A plain value; {@see WorkflowProgressTail} builds it, the live projection
 * and the status chip read it. Nothing here touches a file.
 */
final readonly class WorkflowProgress
{
    /**
     * @param list<string> $stages the plan's stages in order, when the journal named them
     */
    public function __construct(
        public string $name = '',
        public array $stages = [],
        public string $stage = '',
        public int $stageIndex = 0,
        public int $stageCount = 0,
        public int $running = 0,
        public int $ok = 0,
        public int $failed = 0,
        public int $tokens = 0,
        public float $costUsd = 0.0,
        public string $lastError = '',
        public string $ended = '',
        public int $optionalFailed = 0,
    ) {
    }

    /** This progress with nobody working: the run's process is known to be gone. */
    public function withoutRunning(): self
    {
        return new self(...array_merge(get_object_vars($this), ['running' => 0]));
    }

    /** Whether the journal said anything yet. */
    public function isEmpty(): bool
    {
        return $this->stage === '' && $this->name === '' && $this->tokens === 0;
    }

    /**
     * One line for a row or a chip: `build 2/5 · 3 running · 4 ok · 1 failed · 12.4k tokens`,
     * each part only when it says something. English
     * by default — what the model reads; a screen passes $label to word the
     * counts in the person's language ({@see \SugarCraft\Code\Tui\WorkflowChip::progressText()}).
     *
     * @param (\Closure(string, string): string)|null $label part name (optional failed, running, ok, failed, tokens) and its count
     */
    public function summary(?\Closure $label = null): string
    {
        return $this->compose($label ?? static fn (string $part, string $count): string => $count . ' ' . $part);
    }

    /** @param \Closure(string, string): string $label part name and its count */
    private function compose(\Closure $label): string
    {
        return implode(' · ', $this->parts($label));
    }

    /**
     * The parts of {@see summary()}, the one that says most first.
     *
     * @param \Closure(string, string): string $label part name and its count
     * @return list<string>
     */
    public function parts(\Closure $label): array
    {
        $parts = [];
        if ($this->stage !== '') {
            $parts[] = $this->stageCount > 0 && $this->stageIndex > 0
                ? sprintf('%s %d/%d', $this->stage, $this->stageIndex, $this->stageCount)
                : $this->stage;
        }
        if ($this->optionalFailed > 0) {
            $parts[] = $label('optional failed', (string) $this->optionalFailed);
        }
        if ($this->running > 0) {
            $parts[] = $label('running', (string) $this->running);
        }
        if ($this->ok > 0) {
            $parts[] = $label('ok', (string) $this->ok);
        }
        if ($this->failed > 0) {
            $parts[] = $label('failed', (string) $this->failed);
        }
        if ($this->tokens > 0) {
            $parts[] = $label('tokens', self::tokens($this->tokens));
        }

        return $parts;
    }

    private static function tokens(int $tokens): string
    {
        return match (true) {
            $tokens >= 1_000_000 => sprintf('%.1fM', $tokens / 1_000_000),
            $tokens >= 1_000 => sprintf('%.1fk', $tokens / 1_000),
            default => (string) $tokens,
        };
    }
}
