<?php

declare(strict_types=1);

namespace SugarCraft\Toast;

/**
 * Immutable log of departed alerts.
 *
 * Not dismissal alone: the log records every alert that leaves the queue
 * through a filing door — the survivors dismiss() moves out, the victim a
 * DropOldest eviction shifts off the cap, the arrival a DropNewest refusal
 * discards (never displayed, so this row is its only trace), and each
 * expired alert pruned on the next write — so callers can inspect what was
 * shown (or refused) and then cleared. The explicit bulk-discard doors stay
 * unfiled: clear() records nothing, pruneExpired() discards silently. Kept
 * bounded via the $limit argument of {@see push()} (driven by
 * Toast::withHistoryLimit()).
 */
final class HistoryLog implements \Countable
{
    /**
     * @param list<Alert> $entries  Dismissed alerts in chronological order
     * @throws \InvalidArgumentException when $entries is not a list of Alerts:
     *         the documented shape was once enforced by nothing — a
     *         string-keyed or garbage payload rode through until a
     *         consumer loop warned/Error'd far from here
     */
    public function __construct(
        private readonly array $entries = [],
    ) {
        if (!\array_is_list($entries)) {
            throw new \InvalidArgumentException('HistoryLog entries must be a list (sequential, zero-based keys)');
        }
        foreach ($entries as $position => $entry) {
            if (!$entry instanceof Alert) {
                throw new \InvalidArgumentException(
                    "HistoryLog entry {$position} must be an Alert; got " . \get_debug_type($entry)
                );
            }
        }
    }

    /**
     * Factory mirroring Toast::new() / Alert::new() / Action::new() — the
     * house `::new()` law; every sibling exposes it and the bare
     * constructor previously stood alone. Delegates to the fail-fast ctor,
     * so a non-list or garbage payload throws here exactly as it would at
     * `new self(...)`.
     *
     * @param list<Alert> $entries
     */
    public static function new(array $entries = []): self
    {
        return new self($entries);
    }

    /**
     * Append an alert, returning a new log instance.
     *
     * When $limit is set and the log would exceed it, the OLDEST entries are
     * evicted first (Overflow::DropOldest semantics) so the newest $limit
     * survive. $limit = null keeps every entry — unbounded is an explicit,
     * supported choice, mirrored by Toast::withHistoryLimit(null).
     *
     * @param int|null $limit  Maximum entries to retain (null = unbounded)
     */
    public function push(Alert $alert, ?int $limit = null): self
    {
        $entries = [...$this->entries, $alert];
        if ($limit !== null && \count($entries) > $limit) {
            $entries = \array_slice($entries, \count($entries) - $limit);
        }
        return new self($entries);
    }

    /**
     * Append every alert in $alerts, returning a new log instance built with
     * ONE merge and ONE slice.
     *
     * Result-equivalent to folding the list through {@see push()} one alert at
     * a time with the same $limit — identical retained entries in identical
     * order, including the keep-everything $limit = null shape — but without
     * the loop's O(N) whole-list copies. The $limit check runs once on the
     * merged list instead of after each append; evicting to the newest $limit
     * is a suffix property, so trimming at the end keeps exactly what the
     * per-append trims would have kept. An empty $alerts is the loop's
     * zero-iteration case: the log is returned untouched (no trim applied),
     * matching what repeated push() calls leave behind.
     *
     * @param list<Alert> $alerts  Alerts to fold in, in chronological order
     * @param int|null    $limit   Maximum entries to retain (null = unbounded)
     */
    public function pushAll(array $alerts, ?int $limit = null): self
    {
        if ($alerts === []) {
            return $this;
        }

        // Spread renumbers integer keys exactly like push()'s append, so a
        // valid list merges into a valid list; a string-keyed payload keeps
        // its keys through the merge and the fail-fast ctor refuses it, and a
        // non-Alert element is refused there too — same ingress law as one
        // push() per alert.
        $entries = [...$this->entries, ...$alerts];
        if ($limit !== null && \count($entries) > $limit) {
            $entries = \array_slice($entries, \count($entries) - $limit);
        }
        return new self($entries);
    }

    /**
     * Return all recorded alerts.
     *
     * @return list<Alert>
     */
    public function all(): array
    {
        return $this->entries;
    }

    /**
     * Return the number of recorded entries.
     */
    public function count(): int
    {
        return \count($this->entries);
    }
}
