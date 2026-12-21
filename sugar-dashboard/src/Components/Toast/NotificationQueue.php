<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Toast;

/**
 * Dual-ring notification queue per Homedash pattern.
 *
 * - items[max 20]  — active, dismissable ring.
 * - history[max 50] — append-only ring.
 *
 * Uses two-slice semantics (not a true ring buffer) — appropriate for
 * the small max sizes. New items push onto items; dismissing moves the
 * head to history. Both rings evict oldest entries when full.
 *
 * The capacity invariant (`count(items) <= maxItems`,
 * `count(history) <= maxHistory`) holds for every reachable instance:
 * caps are clamped to >= 1 at the constructor boundary and the
 * `with*()` setters trim the rings into any newly lowered cap.
 *
 * ## Totality, rebinding, identity (finding 137)
 *
 * **Total.** Every operation is defined for every input on every
 * reachable instance: none throws, none partially applies, and the empty
 * edges (`current()`, `recent()`, `history()`, `dismiss()` against a queue
 * holding nothing) answer with a well-formed queue or an empty list rather
 * than failing. Caps are the one input a caller can get wrong, and they are
 * clamped to >= 1 instead of rejected.
 *
 * **Rebind the result.** The queue is immutable: `push()`, `dismiss()`,
 * `withMaxItems()` and `withMaxHistory()` return a NEW instance and leave
 * the receiver untouched. There is deliberately no in-place route, so the
 * result must be bound — `$q = $q->push($n)`. Written bare, `$q->push($n)`
 * is a no-op: the notification lands nowhere and nothing says so. That is
 * the ONLY way a notification is ever lost here, and it is why the returned
 * queue, never the receiver, is the queue.
 *
 * **Identity means nothing.** Every one of those operations hands back a
 * fresh instance, including the no-op edge (`dismiss()` on an empty ring),
 * so return-value identity carries no information about content and must
 * not be used as such a test. Compare rings (`all()`, `history()`) or
 * counts; never `===`.
 *
 * Nothing else is dropped silently: a push at capacity MOVES the oldest
 * active item into history rather than discarding it, and the one lossy
 * edge is history overflow, where the oldest history entry falls off the
 * end — the sole notification that can vanish from both rings, and pinned
 * as such by `testHistoryOverflowDropsOnlyTheOldestHistoryEntry`.
 */
final class NotificationQueue
{
    /**
     * Maximum active notifications kept in the items ring (>= 1).
     */
    private readonly int $maxItems;

    /**
     * Maximum historical notifications kept in the history ring (>= 1).
     */
    private readonly int $maxHistory;

    /**
     * @var list<Notification>
     */
    private array $items;

    /**
     * @var list<Notification>
     */
    private array $history;

    public function __construct(int $maxItems = 20, int $maxHistory = 50)
    {
        $this->maxItems = max(1, $maxItems);
        $this->maxHistory = max(1, $maxHistory);
        $this->items = [];
        $this->history = [];
    }

    public static function new(): self
    {
        return new self();
    }

    /**
     * Push a notification onto the items ring and return the new queue.
     *
     * The receiver is never mutated: bind the result (`$q = $q->push($n)`)
     * or the notification is discarded with no error to say so — the
     * rebinding contract in the class docblock, pinned by
     * `testPushWithoutRebindingDiscardsTheNotification`.
     *
     * At capacity the oldest active item is not dropped but MOVED into
     * history as the new one joins, so an item only ever leaves `all()` by
     * becoming part of `history()`.
     */
    public function push(Notification $notification): self
    {
        $clone = $this->mutate();
        $clone->items[] = $notification;
        $clone->trimItemsToCap();

        return $clone;
    }

    /**
     * Dismiss the head of the items ring, moving it to history.
     *
     * Returns a new instance — always a fresh one, including against an
     * empty ring, where the result is a queue equal to this one but not the
     * same object. That uniformity is the identity contract: a caller cannot
     * read content off instance identity, so `dismiss()` must not start a
     * habit of relying on it.
     */
    public function dismiss(): self
    {
        $clone = $this->mutate();

        $dismissed = $this->current();
        if ($dismissed === null) {
            return $clone;
        }

        array_shift($clone->items);
        $clone->history[] = $dismissed;
        $clone->trimHistoryToCap();

        return $clone;
    }

    /**
     * Return the head of the items ring, or null if empty.
     */
    public function current(): ?Notification
    {
        return $this->items[0] ?? null;
    }

    /**
     * Return the last $n notifications from history, newest-first.
     *
     * Total in $n: anything at or below zero, and any $n larger than the
     * ring, answer with the entries that exist rather than over- or
     * under-reporting.
     *
     * @return list<Notification>
     */
    public function recent(int $n): array
    {
        if ($n <= 0 || $this->history === []) {
            return [];
        }

        $count = min($n, count($this->history));
        return array_slice(array_reverse($this->history), 0, $count);
    }

    /**
     * Return all active items.
     *
     * @return list<Notification>
     */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * Return all history items, oldest-first.
     *
     * @return list<Notification>
     */
    public function history(): array
    {
        return $this->history;
    }

    /**
     * Return the number of active items.
     */
    public function count(): int
    {
        return count($this->items);
    }

    /**
     * Return the number of history items.
     */
    public function historyCount(): int
    {
        return count($this->history);
    }

    /**
     * Check if the items ring is empty.
     */
    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * Check if history has any entries.
     */
    public function hasHistory(): bool
    {
        return $this->history !== [];
    }

    /**
     * New instance carrying both rings under a different items cap.
     *
     * Lowering the cap below the live count evicts the oldest active
     * items into history — the same overflow route push() takes — so
     * the capacity invariant survives the resize.
     */
    public function withMaxItems(int $maxItems): self
    {
        $clone = $this->mutate(maxItems: $maxItems);
        $clone->trimItemsToCap();

        return $clone;
    }

    /**
     * New instance carrying both rings under a different history cap.
     *
     * Lowering the cap drops the oldest history entries (there is no
     * third ring to demote them into).
     */
    public function withMaxHistory(int $maxHistory): self
    {
        $clone = $this->mutate(maxHistory: $maxHistory);
        $clone->trimHistoryToCap();

        return $clone;
    }

    private function mutate(?int $maxItems = null, ?int $maxHistory = null): self
    {
        $clone = new self(
            maxItems: $maxItems ?? $this->maxItems,
            maxHistory: $maxHistory ?? $this->maxHistory,
        );
        $clone->items = $this->items;
        $clone->history = $this->history;

        return $clone;
    }

    /**
     * Move oldest active items into history until the items cap holds.
     */
    private function trimItemsToCap(): void
    {
        while (count($this->items) > $this->maxItems) {
            $this->history[] = array_shift($this->items);
        }

        $this->trimHistoryToCap();
    }

    /**
     * Drop oldest history entries until the history cap holds.
     *
     * The only lossy route in the class; see the class docblock. Every
     * entry it removes is the oldest one in the ring, so a caller that
     * saturates history loses the stalest notifications first, never the
     * newest.
     */
    private function trimHistoryToCap(): void
    {
        while (count($this->history) > $this->maxHistory) {
            array_shift($this->history);
        }
    }
}
