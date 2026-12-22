<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What resuming a run would carry and where it would go on, worked out by the
 * rules the resume itself follows ({@see WorkflowEngine::resumePreview()}) and
 * with nothing written or dispatched.
 */
final readonly class PlanResumePreview
{
    /**
     * @param int $carried how many leading stages are carried
     * @param int $stages how many the plan has
     * @param ?string $next the first stage that runs, null when every stage is carried
     * @param ?string $because why $next runs although the run had finished it
     * @param ?string $inside what of $next is kept: its items, its rounds
     * @param list<string> $changedKeys the context keys that differ from the run's
     * @param list<string> $lost what the run has finished and the changed context repeats
     * @param bool $keysKnown false for a run of a version that did not record which keys it had
     */
    public function __construct(
        public string $runId,
        public int $carried,
        public int $stages,
        public ?string $next,
        public ?string $because = null,
        public ?string $inside = null,
        public array $changedKeys = [],
        public array $lost = [],
        public bool $keysKnown = true,
    ) {}

    /** One line: "2 of 3 stages carried; `drive` resumes with 98 of 188 items settled; first live stage: `drive`". */
    public function line(): string
    {
        $parts = [sprintf('%d of %d stage%s carried', $this->carried, $this->stages, $this->stages === 1 ? '' : 's')];
        if ($this->next === null) {
            $parts[] = 'nothing is left to run';

            return implode('; ', $parts);
        }
        if ($this->inside !== null) {
            $parts[] = "`{$this->next}` {$this->inside}";
        }
        $parts[] = "first live stage: `{$this->next}`" . ($this->because === null ? '' : " ({$this->because})");

        return implode('; ', $parts);
    }

    /** Why a resume that would repeat finished work is not started, and what to write instead; null when it repeats none. */
    public function refusal(): ?string
    {
        if ($this->lost === []) {
            return null;
        }
        $keys = implode(', ', array_map(static fn (string $key): string => "\"{$key}\"", $this->changedKeys));

        return sprintf(
            'the context differs from the one run %s was started with%s, and finished work was done with the old value: %s would run again, side effects included. '
            . 'Leave "context" out to go on with the stored one%s, or pass restart: true to repeat that work.',
            $this->runId,
            $this->keysKnown ? " in {$keys}" : ' (it does not say in which keys)',
            implode(', ', $this->lost),
            $this->keysKnown ? ", hand {$keys} over unchanged" : '',
        );
    }
}
