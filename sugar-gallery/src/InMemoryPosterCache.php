<?php

declare(strict_types=1);

namespace SugarCraft\Gallery;

/**
 * A bounded, insert-ordered {@see PosterCache} — the process-static law,
 * owned per instance (P3-13b).
 *
 * Eviction mirrors the house memo exactly: once the store is at capacity the
 * oldest half (by insertion order) is shed, keeping the hot tail. With the
 * default cap this is the same bytes RenderMemo::evictIfFull() produces for
 * the grid and card memos; the difference is LOCATION — an embedder holds
 * this object, can size it, count it, and clear it deliberately instead of
 * resetting an ambient static through a class door.
 *
 * PHP array insertion order is the recency clock: a set() on an EXISTING key
 * refreshes its VALUE but not its position (the same as the static memos),
 * so recency is first-write order, not last-touch order. That is the whole
 * family's documented law; this class does not silently invent a different
 * one.
 *
 * Immutable to its owner (no with* setters — the cap is an admission-time
 * decision, not session state); MUTABLE BY CONTRACT through set()/clear(),
 * which is what a cache is for.
 */
final class InMemoryPosterCache implements PosterCache
{
    /** @var array<string, string> */
    private array $entries = [];

    private function __construct(private readonly int $cap)
    {
    }

    /**
     * @param int $cap maximum held entries; 1..$cap clamps (never a 0-cap
     *                 silent no-op — a caller asking for "no room" gets
     *                 keep-the-newest-one eviction, not a broken store)
     */
    public static function new(int $cap = RenderMemo::CACHE_CAP): self
    {
        return new self(max(1, $cap));
    }

    public function get(string $key): ?string
    {
        return $this->entries[$key] ?? null;
    }

    public function set(string $key, string $value): void
    {
        if (!isset($this->entries[$key]) && count($this->entries) >= $this->cap) {
            // The RenderMemo law, per-cap: shed the oldest half by insertion
            // order. The slice floor is max(1, …) so a cap-1 store sheds the
            // one held entry instead of slicing zero items and growing past
            // its own bound (the default cap's half is always ≥ 1).
            $this->entries = array_slice($this->entries, max(1, $this->cap >> 1), null, true);
        }

        $this->entries[$key] = $value;
    }

    public function clear(): int
    {
        $held = count($this->entries);
        $this->entries = [];

        return $held;
    }

    /** Entries currently held — the owner's visibility door. */
    public function size(): int
    {
        return count($this->entries);
    }

    /** The configured bound (clamped at admission). */
    public function cap(): int
    {
        return $this->cap;
    }
}
