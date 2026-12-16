<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Code\Context\ContextCategories;
use SugarCraft\Code\Context\ContextCategory;

/**
 * Everything the context sidebar box needs to draw itself (P-CTX.c) — a
 * snapshot of the attribution model ({@see ContextCategories}) beside the
 * live figures the status bar already shows.
 *
 * The split is deliberate: `categories` is the expensive measurement, taken
 * when a turn settles, while `liveTokens` is the session's one context
 * figure ({@see \SugarCraft\Code\Chat::contextOccupancy()}) — the status
 * bar's — which ticks with every step. The total is that figure, and the
 * Messages row is what it leaves after the snapshot's other rows, so the rows
 * sum to what the status bar shows (plan_comparison.md §6: the Messages row
 * and the total follow the live figure, the other rows keep the snapshot).
 * {@see self::$stale} only says a turn is mid-flight.
 *
 * Immutable and fluent per the house convention: every `with*()` returns a
 * new instance, and unmeasured legs stay NULL throughout — the pane renders
 * them as the "not measured" wording, never as a fabricated zero.
 */
final readonly class ContextPaneModel
{
    public function __construct(
        /** The attribution snapshot; null until the first measurement lands. */
        public ?ContextCategories $categories = null,
        /** The session's context figure — the status bar's; null = not supplied. */
        public ?int $liveTokens = null,
        /** Context window the percentages are taken against. */
        public int $window = 0,
        /** Collapsed draws the bar and the total; expanded lists the rows. */
        public bool $expanded = false,
        /** The category whose sub-rows are shown in place, if any. */
        public ?ContextCategory $drill = null,
        /** True while the snapshot predates the live turn in flight. */
        public bool $stale = false,
        /** Last-prompt cache hit rate, in whole percents; null = unknown. */
        public ?int $cachePercent = null,
        /** Tokens freed by output pruning (already out of the total); null = none. */
        public ?int $prunedTokens = null,
        /** True when the window is a guess the backend did not report. */
        public bool $windowAssumed = false,
    ) {
    }

    private function mutate(
        ?ContextCategories $categories,
        ?int $liveTokens,
        int $window,
        bool $expanded,
        ?ContextCategory $drill,
        bool $stale,
        ?int $cachePercent,
        ?int $prunedTokens,
        bool $windowAssumed,
    ): self {
        return new self($categories, $liveTokens, $window, $expanded, $drill, $stale, $cachePercent, $prunedTokens, $windowAssumed);
    }

    public function withCategories(?ContextCategories $categories): self
    {
        // A fresh snapshot retires the staleness flag by definition: it was
        // taken against the current history.
        return $this->mutate($categories, $this->liveTokens, $this->window, $this->expanded, $this->drill, false, $this->cachePercent, $this->prunedTokens, $this->windowAssumed);
    }

    public function withLiveTokens(?int $liveTokens): self
    {
        return $this->mutate($this->categories, $liveTokens, $this->window, $this->expanded, $this->drill, $this->stale, $this->cachePercent, $this->prunedTokens, $this->windowAssumed);
    }

    public function withWindow(int $window): self
    {
        return $this->mutate($this->categories, $this->liveTokens, $window, $this->expanded, $this->drill, $this->stale, $this->cachePercent, $this->prunedTokens, $this->windowAssumed);
    }

    public function withExpanded(bool $expanded): self
    {
        // Collapsing hides the rows, so a drill open on a row would be
        // invisible state — it clears with the collapse.
        return $this->mutate($this->categories, $this->liveTokens, $this->window, $expanded, $expanded ? $this->drill : null, $this->stale, $this->cachePercent, $this->prunedTokens, $this->windowAssumed);
    }

    public function withDrill(?ContextCategory $drill): self
    {
        return $this->mutate($this->categories, $this->liveTokens, $this->window, $this->expanded, $drill, $this->stale, $this->cachePercent, $this->prunedTokens, $this->windowAssumed);
    }

    public function withStale(bool $stale): self
    {
        return $this->mutate($this->categories, $this->liveTokens, $this->window, $this->expanded, $this->drill, $stale, $this->cachePercent, $this->prunedTokens, $this->windowAssumed);
    }

    public function withCachePercent(?int $cachePercent): self
    {
        return $this->mutate($this->categories, $this->liveTokens, $this->window, $this->expanded, $this->drill, $this->stale, $cachePercent, $this->prunedTokens, $this->windowAssumed);
    }

    public function withPrunedTokens(?int $prunedTokens): self
    {
        return $this->mutate($this->categories, $this->liveTokens, $this->window, $this->expanded, $this->drill, $this->stale, $this->cachePercent, $prunedTokens, $this->windowAssumed);
    }

    /**
     * The tokens to show on the Messages row: what the live figure leaves
     * after the snapshot's other rows, or the snapshot's own row when no live
     * figure was supplied. NULL while nothing has been measured at all.
     */
    public function messageTokens(): ?int
    {
        if ($this->categories === null) {
            return null;
        }
        if ($this->liveTokens === null) {
            return $this->categories->tokensOf(ContextCategory::Messages);
        }

        return max(0, $this->liveTokens - $this->categories->overheadTokens());
    }

    /**
     * The figure the total line shows — the snapshot's other rows plus
     * {@see messageTokens()}, which is the live figure itself whenever it
     * covers those rows. NULL only while there is no snapshot at all.
     */
    public function usedTokens(): ?int
    {
        if ($this->categories === null) {
            return null;
        }

        return $this->categories->overheadTokens() + ($this->messageTokens() ?? 0);
    }

    /** Whole-percent window usage, or NULL when either figure is unmeasured. */
    public function percentOfWindow(): ?int
    {
        $used = $this->usedTokens();
        if ($used === null || $this->window <= 0) {
            return null;
        }

        return (int) round($used * 100 / $this->window);
    }
}
