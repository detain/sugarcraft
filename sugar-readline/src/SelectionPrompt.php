<?php

declare(strict_types=1);

namespace SugarCraft\Readline;

use SugarCraft\Readline\Selection\SelectionEngine;

/**
 * Port-of-spirit (not literal) of erikgeiser/promptkit `selection`.
 *
 * Single-choice selection prompt with case-insensitive substring filtering,
 * cursor navigation, and pagination.
 *
 * Filter is applied as a stable view over the original choice list; cursor and
 * pagination are tracked in the *filtered* index space.
 *
 * Each input handler returns a new immutable instance.
 *
 * The list engine (filter, movement aliases, pagination, width/height
 * bounds) lives in {@see SelectionEngine}, shared with
 * {@see MultiSelectPrompt}; this class adds only the submit veto and the
 * single-mark rendering.
 */
final class SelectionPrompt implements PromptInterface, SizingInterface
{
    use SelectionEngine;

    /** @param list<string> $choices */
    public function __construct(private readonly string $label, array $choices)
    {
        $this->initChoices($choices);
    }

    /** @param list<string> $choices */
    public static function new(string $label, array $choices): self
    {
        return new self($label, $choices);
    }

    /** Chrome rows: label, filter bar, page footer. */
    protected function chromeRows(): int
    {
        return 3;
    }

    /** Space mirrors Enter on this surface: commit the highlighted choice. */
    protected function onSpace(): static
    {
        return $this->submit();
    }

    /** Choice rows begin after label and filter bar. */
    protected function firstChoiceFrameRow(): int
    {
        return 2;
    }

    /** A row click commits the highlighted choice — the mouse form of Space/Enter. */
    protected function onRowClick(): static
    {
        return $this->submit();
    }

    public function submit(): self
    {
        if ($this->submitted || $this->aborted) {
            return $this;
        }
        if ($this->filtered === []) {
            // finding 057: the README refuses Enter/Space on both list
            // surfaces while nothing matches; the refusal now announces here
            // on the transient row exactly as MultiSelectPrompt's does, so a
            // refused press is never a dead key.
            return $this->withNotice(Lang::t('selection.nothing_to_submit'));
        }
        $clone = clone $this;
        $clone->submitted = true;
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Queries
    // -------------------------------------------------------------------------

    /** Current choice under the cursor, or null when nothing matches the filter. */
    public function selectedValue(): ?string
    {
        if ($this->aborted) {
            return null;
        }
        $idx = $this->currentChoiceIndex();
        return $idx === null ? null : $this->choices[$idx];
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    public function view(): string
    {
        $bound = $this->displayWidth;
        $lines = [RowFit::row([[Ansi::sanitize($this->label), $this->labelStyle]], $bound)];

        $lines[] = $this->renderFilterBar();

        if ($this->filtered === []) {
            $lines[] = RowFit::row([[Lang::t('selection.no_matches'), null]], $bound);
            if (($notice = $this->noticeRowIfAny()) !== null) {
                $lines[] = $notice;
            }
            return implode("\n", $lines);
        }

        $offset = $this->page * $this->effectivePageSize();
        $end    = min($offset + $this->effectivePageSize(), count($this->filtered));
        for ($i = $offset; $i < $end; $i++) {
            $value  = Ansi::sanitize($this->choices[$this->filtered[$i]]);
            $marker = $i === $this->cursor ? '❯ ' : '  ';
            $style  = $i === $this->cursor ? $this->cursorStyle : null;
            $lines[] = RowFit::row([[$marker . $value, $style]], $bound);
        }

        if ($this->totalPages() > 1) {
            $lines[] = RowFit::row([[Lang::t('selection.page', ['page' => $this->page + 1, 'of' => $this->totalPages()]), null]], $bound);
        }

        if (($notice = $this->noticeRowIfAny()) !== null) {
            $lines[] = $notice;
        }

        return implode("\n", $lines);
    }
}
