<?php

declare(strict_types=1);

namespace SugarCraft\Gallery;

/**
 * The injectable box-memo door for {@see PosterGrid} (P3-13b): the grid's
 * boxed cells, and only those — the card's fitted-body memo stays ambient.
 *
 * The grid's fit boxes — a poster cell's bytes joined to its geometry —
 * are by construction content-free once a card's content key is fixed:
 * the same key always answers the same boxed bytes. That makes the memo a
 * pure caching seam, and a caching seam should be OWNABLE: a long-lived
 * embedder (phlix hosting many rails and grids over one process) wants one
 * bounded store with a deliberate lifetime, not an ambient per-class static
 * it cannot see or reset. This contract is that door.
 *
 * CAVEAT (sugar-gallery-023 / sg-S15, dated 2026-12-20): the card's own
 * fitted-body memo is NOT behind this door. It lives in the by-reference
 * method-static under `PosterCard::render()` and answers every card render in
 * the process, grid or not, so `withCache()` governs the box memo and never
 * those rows; {@see PosterCard::clearFitCache()} is their only lever. Routing
 * them here is not a wording fix but an API widening: this contract carries
 * `string` values while a fitted body is a `list<string>`, `PosterCard` is a
 * `final readonly` value object with no field that could hold a cache, and its
 * `render()` is reached by `Rail::render()` — which has no cache door at all —
 * and by direct caller code as well as by the grid, so no grid-side injection
 * could govern the whole memo even given the parameter. **Phase-5 decision
 * row**: the owner may order that widening (an optional `?PosterCache` leg on
 * `PosterCard::render()` plus a door on `Rail`, or the finding's
 * `withCardCache()`); until it lands, this paragraph is the coverage claim.
 *
 * What the caveat does not imply is staleness: a body key names content plus
 * geometry, so a cache swap can only ever re-serve the bytes that same content
 * renders. Pinned in `tests/PosterGridCacheInjectionTest.php`.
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
