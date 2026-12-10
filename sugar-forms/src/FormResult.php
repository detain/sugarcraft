<?php

declare(strict_types=1);

namespace SugarCraft\Forms;

/**
 * The completion of a form as data: the collected values plus the verdict
 * of how the run ended.
 *
 * P2-6 feature leg (sugarcraft concurrency plan) — the answer object that
 * {@see Form::result()} folds out of the three reads the model already
 * exposes: {@see Form::values()}, {@see Form::isSubmitted()} and
 * {@see Form::isAborted()}. It mirrors the {@see SpinnerResult} precedent
 * (SF-46, sugar-forms-067): a final value object built through a single
 * {@see self::new()} factory with public readonly promoted properties as
 * the read surface — no get* accessors.
 *
 * Honest upstream note: charmbracelet/huh's `Run()` returns
 * `(Model, error)` and leaves "did the user abort?" to sentinel errors
 * (`ErrUserAborted`). SugarCraft already carries the outcome as model
 * state (submitted/aborted flags driven by the key map), so this VO is the
 * native aggregation of that state, not a port of the error channel.
 */
final class FormResult
{
    /**
     * @param array<string, mixed> $values Snapshot of the form's answers,
     *                                     keyed by {@see Field::key()},
     *                                     hidden and skippable fields
     *                                     excluded (the {@see Form::values()}
     *                                     contract).
     */
    private function __construct(
        public readonly array $values,
        public readonly bool $submitted,
        public readonly bool $aborted,
    ) {}

    /** @param array<string, mixed> $values */
    public static function new(array $values = [], bool $submitted = false, bool $aborted = false): self
    {
        return new self($values, $submitted, $aborted);
    }

    /** True only when the run ended in a submit and was never aborted. */
    public function ok(): bool
    {
        return $this->submitted && ! $this->aborted;
    }

    /** True while neither verdict has arrived — the form is still in play. */
    public function pending(): bool
    {
        return ! $this->submitted && ! $this->aborted;
    }

    /** One answer by field key; null when the key was never collected. */
    public function value(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }
}
