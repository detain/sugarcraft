<?php

declare(strict_types=1);

namespace SugarCraft\Gallery;

/**
 * The injectable box-memo door for {@see PosterGrid} (P3-13b).
 *
 * The grid's fit boxes — a poster cell's bytes joined to its geometry —
 * are by construction content-free once a card's content key is fixed:
 * the same key always answers the same boxed bytes. That makes the memo a
 * pure caching seam, and a caching seam should be OWNABLE: a long-lived
 * embedder (phlix hosting many rails and grids over one process) wants one
 * bounded store with a deliberate lifetime, not an ambient per-class static
 * it cannot see or reset. This contract is that door.
 *
 * Keys are the grid's full box keys (the content key joined to card width
 * and cell height by {@see PosterGrid::boxKey()}), so a single cache can
 * safely serve several grids of different geometry — the geometry is baked
 * into the key, and values never depend on anything outside it.
 *
 * A grid with NO injected cache keeps the historical process-wide memo
 * byte-for-byte (sugar-gallery-013); injection is opt-in per instance.
 */
interface PosterCache
{
    /**
     * The boxed bytes stored under $key, or null when the key is absent.
     *
     * Null is the miss answer by design: box payloads are non-empty strings
     * (a fitted cell always carries at least its padding), so null unambig-
     * uously means "not cached" without a second has() round.
     */
    public function get(string $key): ?string;

    /**
     * Store $value under $key, evicting per the implementation's own bound.
     *
     * Implementations decide WHEN to shed entries (and may coalesce); the
     * law they must keep is insertion-order eviction of the oldest half or
     * worse, never arbitrary-item dropping, mirroring {@see RenderMemo}.
     */
    public function set(string $key, string $value): void;

    /**
     * Drop every entry and report how many were held.
     *
     * Returns the cleared count so callers can assert the store was actually
     * warm — the same shape as PosterGrid::clearBoxCache().
     */
    public function clear(): int;
}
