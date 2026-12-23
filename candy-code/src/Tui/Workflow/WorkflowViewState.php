<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Workflow;

use SugarCraft\Code\Agents\Live\RunTranscript;
use SugarCraft\Code\Host\Runs\HostRuns;
use SugarCraft\Code\Host\Runs\RunMessenger;
use SugarCraft\Code\Host\Runs\RunOutlook;
use SugarCraft\Code\Tui\DisplayPath;
use SugarCraft\Code\Tui\WorkflowChip;
use SugarCraft\Code\Workflows\ResumableRuns;
use SugarCraft\Code\Workflows\WorkflowStep;
use SugarCraft\Code\Workflows\WorkflowStepFeed;

/**
 * What an open workflow run's view is on: the run's steps, which of them is
 * selected, and that step's transcript.
 *
 * It FOLLOWS the run until the user selects a step: the newest one running is
 * selected, and with none running the last one. Selecting that step again
 * goes on following.
 *
 * The feed is the view's own, so the steps stay on screen after the run is
 * over and nobody else follows it. Files are read only by {@see open()},
 * {@see refreshed()} and the selecting methods, all of them called in
 * update(); what a frame asks for is worked out before.
 *
 * A value, but for the feed all its successors share: only the newest one is
 * to be refreshed.
 */
final readonly class WorkflowViewState
{
    /** Transcripts kept, so that going back to a step reads nothing again. */
    public const KEPT = 3;

    /**
     * @param list<WorkflowStep>           $steps
     * @param int                          $at          the selected one in $steps, -1 while there is none
     * @param array<string, RunTranscript> $transcripts by step id, the one shown last at the end
     */
    private function __construct(
        private WorkflowStepFeed $feed,
        private DisplayPath $paths,
        public array $steps = [],
        public int $at = -1,
        public bool $follows = true,
        /** The run's name. */
        public string $name = '',
        /** @var list<string> its stage and how its agents do, for the header */
        public array $progress = [],
        /** Whether the run has ended, so that there is nothing to follow. */
        public bool $over = false,
        /** Whether it is over and `/workflow resume` can go on with it. */
        public bool $resumable = false,
        /** Whether it is over and left something to go on from, which somebody still holds, if only until its process is done. */
        private bool $held = false,
        private array $transcripts = [],
        private int $revision = -1,
    ) {
    }

    /** The view of the run whose journal is $journal, read to its end. */
    public static function open(string $journal, DisplayPath $paths): self
    {
        return (new self(WorkflowStepFeed::at($journal)->drain(), $paths))->read(true)->shown();
    }

    /**
     * With what the journal and the selected step's transcript gained, or this
     * instance when that is nothing.
     *
     * @param bool $mayMove whether following may select another step now
     */
    public function refreshed(bool $mayMove): self
    {
        $this->feed->poll();
        $free = $this->held && $this->canResume();
        $next = !$free && $this->feed->revision() === $this->revision && (!$mayMove || !$this->follows || $this->at === $this->newest()) ? $this : $this->read($mayMove);
        if ($next->step()?->id !== $this->step()?->id) {
            return $next->shown();
        }
        $transcript = $next->transcript();
        $read = $transcript?->refresh();
        if ($read !== null && $read !== $transcript) {
            return $next->with(['transcripts' => [...$next->transcripts, (string) $next->step()?->id => $read]]);
        }

        // The step may have named its transcript only now.
        return $transcript === null && $next !== $this ? $next->shown() : $next;
    }

    /** With the step $by places on selected. */
    public function moved(int $by, bool $wraps = true): self
    {
        $count = \count($this->steps);
        if ($count === 0) {
            return $this;
        }
        $to = $this->at + $by;

        return $this->selected($wraps ? (($to % $count) + $count) % $count : max(0, min($count - 1, $to)));
    }

    /** With the step of id $id selected; this instance when the run has none. */
    public function withStep(string $id): self
    {
        foreach ($this->steps as $at => $step) {
            if ($step->id === $id) {
                return $this->selected($at);
            }
        }

        return $this;
    }

    public function step(): ?WorkflowStep
    {
        return $this->steps[$this->at] ?? null;
    }

    public function transcript(): ?RunTranscript
    {
        return $this->transcripts[(string) $this->step()?->id] ?? null;
    }

    public function feed(): WorkflowStepFeed
    {
        return $this->feed;
    }

    /** What a message to the selected step would come to; null while there is no step. */
    public function outlook(RunMessenger $messenger): ?RunOutlook
    {
        $step = $this->step();

        return $step === null ? null : $messenger->outlookOfStep(\dirname($this->feed->path()), HostRuns::runIdOf($this->feed), $step);
    }

    /** @return list<WorkflowStep> those that read a message now */
    public function reachable(): array
    {
        return array_values(array_filter($this->steps, static fn (WorkflowStep $step): bool => RunMessenger::stepRefusal($step) === null));
    }

    private function selected(int $at): self
    {
        $follows = $at === $this->newest();

        return $at === $this->at
            ? ($follows === $this->follows ? $this : $this->with(['follows' => $follows]))
            : $this->with(['at' => $at, 'follows' => $follows])->shown();
    }

    /** The step to follow: the last one started of those running, else the last of all. */
    private function newest(): int
    {
        for ($at = \count($this->steps) - 1; $at >= 0; $at--) {
            if ($this->steps[$at]->isRunning()) {
                return $at;
            }
        }

        return \count($this->steps) - 1;
    }

    /** With the feed's steps as they are now. */
    private function read(bool $mayMove): self
    {
        $id = $this->step()?->id;
        $resumable = $this->feed->isOver() && $this->canResume();
        $next = $this->with([
            'steps' => $this->feed->steps(),
            'name' => $this->feed->name(),
            // The header says the tokens itself.
            'progress' => array_values(array_filter(
                $this->feed->progress()->parts(static fn (string $part, string $count): string => $part === 'tokens' ? '' : WorkflowChip::word($part, $count)),
                static fn (string $part): bool => $part !== '',
            )),
            'over' => $this->feed->isOver(),
            'resumable' => $resumable,
            'held' => $this->feed->isOver() && !$resumable && ResumableRuns::isUnfinished(\dirname($this->feed->path()), HostRuns::runIdOf($this->feed)),
            'revision' => $this->feed->revision(),
        ]);
        if ($id === null || ($this->follows && $mayMove)) {
            return $next->with(['at' => $next->newest()]);
        }
        foreach ($next->steps as $at => $step) {
            if ($step->id === $id) {
                return $next->with(['at' => $at]);
            }
        }

        return $next->with(['at' => $next->newest(), 'follows' => true]);
    }

    /** Whether `/workflow resume` would go on with the run now. */
    private function canResume(): bool
    {
        return ResumableRuns::canResume(\dirname($this->feed->path()), HostRuns::runIdOf($this->feed), $this->feed->name());
    }

    /** With the selected step's transcript open, and only the last few others. */
    private function shown(): self
    {
        $step = $this->step();
        $log = $step === null ? null : HostRuns::transcriptOf($step);
        if ($step === null || $log === null) {
            return $this;
        }
        $kept = $this->transcripts;
        $open = $kept[$step->id] ?? null;
        unset($kept[$step->id]);
        $kept[$step->id] = $open === null ? RunTranscript::open($log, $this->paths->short($log)) : $open->refresh();

        return $this->with(['transcripts' => \array_slice($kept, -self::KEPT, null, true)]);
    }

    /** @param array<string, mixed> $changes */
    private function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
