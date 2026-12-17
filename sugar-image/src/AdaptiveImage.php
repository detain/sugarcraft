<?php

declare(strict_types=1);

namespace SugarCraft\Image;

use React\Promise\Deferred;
use React\Promise\PromiseInterface;

/**
 * Memoizing image renderer.
 *
 * Holds a reference to a source image and the Mosaic renderer, then
 * re-encodes on demand, caching the result keyed by [cellWidth, cellHeight].
 *
 * Use this when you need to render the same image at the same size
 * repeatedly (e.g. a TTY that redraws the same viewport each frame).
 *
 * Mirrors no upstream — SugarCraft addition. The memoizing async facade
 * has no class counterpart in chafa or charmbracelet/x/mosaic; the
 * async-rendering idea it wraps rides AsyncRenderer (x/mosaic concept,
 * concept-level).
 */
final class AdaptiveImage
{
    /**
     * Per-blob byte ceiling for the memo: an encode whose result exceeds
     * it is delivered to its callers but never stored, so the slot cap
     * (maxCache) can never be multiplied by an arbitrarily large blob.
     *
     * No number was named in the finding (sugar-image-082), so this is a
     * documented choice dated 2026-12-17: 8 MiB per entry, sized so the
     * default 4-slot cache tops out at 32 MiB — the lib's recurring
     * byte-budget figure (DecodedImageCache::BYTE_BUDGET and
     * ChafaRenderer::MAX_STDOUT_BYTES are both 32 MiB).
     */
    public const MAX_CACHE_BYTES = 8 * 1024 * 1024;

    /** @var array<string, string>  key: "wxh", value: encoded bytes */
    private array $cache = [];

    /** @var list<string>  LRU ordering (front = most recent) */
    private array $lru = [];

    /**
     * @var array<string, PromiseInterface>  key: "wxh", in-flight encodes
     *      handed verbatim to every caller that arrives before the settle.
     */
    private array $pending = [];

    /** Effective cache capacity, normalised at the boundary (>= 1). */
    private readonly int $maxCache;

    public function __construct(
        private readonly ImageSource $image,
        private readonly Mosaic $mosaic,
        int $maxCache = 4,
        private readonly ?AsyncRenderer $asyncRenderer = null,
    ) {
        // A capacity below 1 evicts every entry the moment render() stores
        // it — the memo silently re-encodes forever. Clamp
        // rather than throw: 1 is the smallest honest cache and the
        // degenerate values (0, negative) carry no intent it would violate.
        $this->maxCache = max(1, $maxCache);
    }

    /**
     * Return an async-rendering twin of this AdaptiveImage.
     *
     * The twin is a fresh instance: entries cached by render() on THIS one
     * do not carry over — the twin's first render at each size re-encodes
     * (truth-flip: the old wording implied continuity).
     *
     * The async renderer is used only for renderAsync(); the normal render()
     * method is always synchronous. The default (finding 006) is a
     * {@see PacedAsyncRenderer} pumping this mosaic's row-lazy seam: the
     * encode advances in budgeted slices and yields the loop between them,
     * so a minute-long poster encode cannot monopolise a TUI's loop the way
     * a whole-encode-on-one-tick backend does. Pass a renderer explicitly
     * to opt into a different strategy — {@see SyncAsyncRenderer} remains
     * for tests and single-shot scripts, where "schedule, then block the
     * loop once" is exactly what you want. Passing null (or omitting the
     * argument) means "no explicit strategy: take the default", never
     * "disable async" — there is no async-less state to enter.
     */
    public function withAsync(?AsyncRenderer $renderer = null): self
    {
        $asyncRenderer = $renderer ?? new PacedAsyncRenderer($this->mosaic);

        return new self(
            image:      $this->image,
            mosaic:     $this->mosaic,
            maxCache:   $this->maxCache,
            asyncRenderer: $asyncRenderer,
        );
    }

    /**
     * Render at the given cell dimensions, using the cache if available.
     *
     * Uses Mosaic::render() internally so scale, dither, and tmux wrapping
     * are all applied consistently.
     */
    public function render(int $cellWidth, int $cellHeight): string
    {
        $key = "{$cellWidth}x{$cellHeight}";

        if (isset($this->cache[$key])) {
            $this->touchLru($key);
            return $this->cache[$key];
        }

        $bytes = $this->mosaic->render($this->image, $cellWidth, $cellHeight);
        $this->cache[$key] = $bytes;
        $this->touchLru($key);

        return $bytes;
    }

    /**
     * Async render — resolves with ANSI bytes, using the cache.
     *
     * Requires withAsync() to have been called first; throws otherwise.
     *
     * Concurrent calls at the same cell size share ONE in-flight encode:
     * the first caller starts it and every later call until the settle
     * receives the same pending promise (in-flight dedupe, finding
     * sugar-image-082). Results over {@see self::MAX_CACHE_BYTES} are
     * delivered but not memoized; the slot cap (maxCache) is unchanged.
     * An entry evicted mid-encode is still resurrected by the resolve
     * handler (re-trimmed, bounds hold — churn only; the DATA
     * verified-sound semantics, pinned unchanged).
     *
     * @throws \BadMethodCallException if no async renderer is configured.
     */
    public function renderAsync(int $cellWidth, int $cellHeight): PromiseInterface
    {
        if ($this->asyncRenderer === null) {
            throw new \BadMethodCallException(
                'renderAsync() requires withAsync() to be called first.',
            );
        }

        $key = "{$cellWidth}x{$cellHeight}";

        // Serve from cache if available — resolve immediately without an
        // unnecessary event-loop iteration. This is the hot path for redraws
        // of the same viewport size (e.g., terminal resize or animation frame
        // at the same cell dimensions).
        if (isset($this->cache[$key])) {
            $this->touchLru($key);

            return \React\Promise\resolve($this->cache[$key]);
        }

        // In-flight dedupe (sugar-image-082): without this, N concurrent
        // same-WxH calls each kicked a full encode — an unbounded fan-out
        // on the async path (the sync path never overlaps). Handing every
        // caller the SAME pending promise collapses the cohort to one
        // encode and one shared result.
        if (isset($this->pending[$key])) {
            return $this->pending[$key];
        }

        // The shared promise is a Deferred registered in $pending BEFORE
        // the encode's handlers attach: a backend that resolves
        // synchronously would run the settle handler inside this call,
        // and the unset below must already see the slot it is releasing —
        // otherwise the settled promise would leak into $pending forever.
        $deferred = new Deferred();
        $this->pending[$key] = $deferred->promise();

        try {
            $this->asyncRenderer->renderAsync($this->image, $cellWidth, $cellHeight)
                ->then(function (string $bytes) use ($key, $deferred): void {
                    // The memo slot is released before the store so a cache
                    // write that resurrects an evicted key (the verified-sound
                    // mid-encode eviction semantics) still runs through the
                    // same touchLru re-trim as before.
                    unset($this->pending[$key]);

                    // Byte ceiling: the slot cap bounds HOW MANY entries
                    // survive, not how big each is; refuse the cache for an
                    // over-budget blob while still delivering it to callers.
                    if (strlen($bytes) <= self::MAX_CACHE_BYTES) {
                        $this->cache[$key] = $bytes;
                        $this->touchLru($key);
                    }

                    $deferred->resolve($bytes);
                }, function (\Throwable $e) use ($key, $deferred): void {
                    // A failed encode must not pin the key to the stale
                    // rejection: drop the slot so the next call re-encodes.
                    unset($this->pending[$key]);

                    $deferred->reject($e);
                });
        } catch (\Throwable $e) {
            // A backend that throws synchronously never produced an
            // encode to share: release the slot and let the throw reach
            // this caller exactly as it did before the memo existed.
            unset($this->pending[$key]);

            throw $e;
        }

        return $deferred->promise();
    }

    /**
     * Render once and return a PrecomputedImage that holds the result.
     */
    public function precompute(int $cellWidth, int $cellHeight): PrecomputedImage
    {
        return new PrecomputedImage(
            bytes:      $this->render($cellWidth, $cellHeight),
            cellWidth:  $cellWidth,
            cellHeight: $cellHeight,
        );
    }

    /**
     * Invalidate all cached entries.
     */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->lru   = [];
    }

    /**
     * Number of currently cached entries.
     */
    public function cacheSize(): int
    {
        return count($this->cache);
    }

    /**
     * Move a recently-used key to the front of the LRU list.
     */
    private function touchLru(string $key): void
    {
        $this->lru = array_values(array_filter($this->lru, static fn($k) => $k !== $key));
        array_unshift($this->lru, $key);

        $lruCount = count($this->lru);
        while ($lruCount > $this->maxCache) {
            $evicted = array_pop($this->lru);
            unset($this->cache[$evicted]);
            $lruCount--;
        }
    }
}
