<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

use React\Promise\PromiseInterface;

/**
 * The cache in front of the two model-catalog
 * sources, and the merge order the palette and `models all` render.
 *
 * WHY IT EXISTS. The catalog tiers would otherwise mean a network GET and a
 * sweep of the LiteLLM table on every keystroke the palette takes — model
 * listing is read on the render path, and the render path never blocks. So
 * all fetching lives in {@see prime()}, which only update-side code may call
 * (a palette open, a `/model` command, `models all`), while the render
 * path reads the memo through {@see live()} and {@see litellm()} — cold
 * simply means "only the tiers you already have", never a stall and never a
 * wrong label.
 *
 * THE MERGE EMITS `current-three > live > LiteLLM` — {@see merge()} takes
 * the configured/current ids from {@see \SugarCraft\Code\Config\Settings\ModelChoice::paletteLabels()}
 * as the leading tier because they are what this session actually speaks,
 * then the endpoint's own answer, then the community database's names for
 * the hosted family: rows come out in that order, and a label already
 * emitted by an earlier tier is deduplicated away, so tier precedence and
 * row order are one and the same list. Capped at {@see MAX_ROWS} so a
 * hosted catalog with thousands of ids cannot turn the palette into an
 * ocean.
 *
 * Mutable by design and process-global, like {@see ModelMetadata}: this is
 * a cache, not identity. This is a SugarCraft architecture class, not a
 * port: no `Mirrors charmbracelet/...` citation attaches to it.
 */
final class ModelCatalog
{
    /** Rows the palette and `models all` offer per provider at most. */
    public const MAX_ROWS = 64;

    /**
     * Chat provider name -> the `litellm_provider` family LiteLLM uses for
     * it, where one exists. sglang and custom are deliberately absent: the
     * table attributes rows to HOSTED families, and guessing a family for a
     * self-hosted base is the "bill a local model at the hosted price" error
     * {@see ModelMetadata::entry()} refuses for pricing.
     */
    private const LITELLM_FAMILY = [
        'anthropic' => 'anthropic',
        'claude' => 'anthropic',
        'openai' => 'openai',
        'bedrock' => 'bedrock',
        'vertex' => 'vertex_ai',
    ];

    /**
     * How long an endpoint that did not answer is left alone. Long enough that
     * a dead host is not asked per keystroke, short enough that a server which
     * runs for days finds one that has come back.
     */
    public const RETRY_SECONDS = 60.0;

    /** @var array<string, list<string>|null> catalog key -> ids, null = asked, and no answer (yet) */
    private static array $live = [];

    /** @var array<string, float> catalog key -> when its last request failed */
    private static array $failedAt = [];

    /** @var array<string, PromiseInterface<list<string>|null>> catalog key -> the request under way */
    private static array $pending = [];

    /** @var (\Closure(): float)|null seconds on a monotonic clock; null reads the real one */
    private static ?\Closure $clock = null;

    /** @var array<string, list<string>> provider name -> LiteLLM candidates */
    private static array $litellm = [];

    /**
     * Ask the endpoint for this provider's catalog, unless it has answered in
     * this process. Null answers (unreachable host, refused route) are
     * memoised too, for {@see RETRY_SECONDS}. Safe on the update side; NEVER
     * call from a render path.
     *
     * The live listing is part of the model-discovery family, so it rides
     * the SAME opt-out as the cached table: with
     * {@see ModelMetadata::OPT_OUT_ENV} set (air-gapped hosts, and the whole
     * test suite via tests/bootstrap.php) no request is made at all and the
     * catalog answers from the table tiers only.
     */
    public static function prefetch(?HasModelCatalog $provider): void
    {
        $key = $provider?->catalogKey();
        if ($key === null || self::asked($key) || ModelMetadata::disabledFromEnvironment()) {
            return;
        }

        self::remember($key, $provider?->listModels());
    }

    /** Whether $key has answered, is being asked, or failed so lately that it is not asked again yet. */
    private static function asked(string $key): bool
    {
        return \array_key_exists($key, self::$live)
            && (!isset(self::$failedAt[$key]) || self::now() - self::$failedAt[$key] < self::RETRY_SECONDS);
    }

    /** @param list<string>|null $ids */
    private static function remember(string $key, ?array $ids): void
    {
        self::$live[$key] = $ids;
        unset(self::$failedAt[$key]);
        if ($ids === null) {
            self::$failedAt[$key] = self::now();
        }
    }

    private static function now(): float
    {
        return self::$clock === null ? hrtime(true) / 1e9 : (self::$clock)();
    }

    /**
     * The request {@see prefetchAsync()} started for this provider and that
     * has not been answered, for a caller who wants the rows it will bring.
     * Never rejects.
     *
     * @return PromiseInterface<list<string>|null>|null
     */
    public static function pending(?HasModelCatalog $provider): ?PromiseInterface
    {
        return self::$pending[$provider?->catalogKey() ?? ''] ?? null;
    }

    /**
     * The async sibling of {@see prefetch()}: starts the same
     * catalog read on the event loop and hands back the
     * promise that will settle the memo, so a palette open answers at once
     * on the tiers already in hand. Null means NOTHING WAS STARTED — every
     * shape the sync guards refuse (no key, memo already settled or in
     * flight, environment opt-out), plus the providers whose transport has
     * no async path: the dispatch is typed to the concrete endpoints
     * that speak one, so any other implementer answers null
     * and its callers keep the sync prime byte-identical.
     *
     * The memo placeholder is written BEFORE the dial starts, deliberately:
     * null is this file's existing stamp for "asked, answered nothing", and
     * an in-flight entry under the same stamp is what keeps it to one
     * request across the async window — a second open, or the CLI
     * `models all` reading the same base mid-flight, sees a settled key and
     * skips, instead of starting a parallel second dial. The answer (ids or
     * null) overwrites the placeholder when the fetch resolves, leaving the
     * memo in the state the sync prime would have left it in.
     *
     * The returned promise never rejects — the endpoint's own async read
     * resolves null on every failure — and its `then` performs the memo
     * write BEFORE the value continues, so by the time any listener (the
     * palette's ModelCatalogReadyMsg wake) sees the answer, the row
     * derivation already reads it from the memo.
     *
     * @param (callable(string, array<string, string>): PromiseInterface)|null $sender the endpoint test seam, threaded to the transports that answer async; ignored by every caller that starts nothing
     *
     * @return PromiseInterface<list<string>|null>|null
     */
    public static function prefetchAsync(?HasModelCatalog $provider, ?callable $sender = null): ?PromiseInterface
    {
        $key = $provider?->catalogKey();
        if ($key === null || self::asked($key) || ModelMetadata::disabledFromEnvironment()) {
            return null;
        }

        // Typed dispatch, not method_exists: the async answer is a property
        // of these concrete transports (see the HasModelCatalog contract
        // note), and a fake staying on the sync path IS the documented null
        // answer here.
        if (!$provider instanceof OpenAIProvider && !$provider instanceof SglangProvider && !$provider instanceof CustomProvider) {
            return null;
        }

        self::$live[$key] = null;
        unset(self::$failedAt[$key]);

        $answered = false;
        $request = $provider->listModelsAsync($sender)->then(
            static function (?array $ids) use ($key, &$answered): ?array {
                $answered = true;
                unset(self::$pending[$key]);
                self::remember($key, $ids);

                return $ids;
            },
        );
        // Answered at once (no address to ask), it is not under way.
        if (!$answered) {
            self::$pending[$key] = $request;
        }

        return $request;
    }

    /**
     * The live tier for a provider instance, from the memo only — null when
     * nothing was prefetched yet or the fetch failed. Render-path safe.
     *
     * @return list<string>|null
     */
    public static function live(?HasModelCatalog $provider): ?array
    {
        $key = $provider?->catalogKey();

        return $key === null ? null : (self::$live[$key] ?? null);
    }

    /**
     * The community-database tier for a chat provider name, memoised. The
     * one read of the LiteLLM table happens here (its own first read stays
     * non-blocking: cache as-is, refresh forked). Render-path safe once
     * primed; cold, it takes the bounded cache read the same accessor
     * providers already use for windows and rates.
     *
     * @return list<string>
     */
    public static function litellm(string $providerName, ?ModelMetadata $metadata = null): array
    {
        $name = strtolower($providerName);
        if (isset(self::$litellm[$name])) {
            return self::$litellm[$name];
        }

        $family = self::family($name);

        return self::$litellm[$name] = $family === null
            ? []
            : ($metadata ?? ModelMetadata::new())->candidates($family, self::MAX_ROWS);
    }

    /**
     * The provider's LiteLLM attribution family, or null for none — the one
     * name→family rule shared by the palette and `models all`.
     */
    public static function family(string $providerName): ?string
    {
        return self::LITELLM_FAMILY[strtolower($providerName)] ?? null;
    }

    /**
     * The three tiers merged into the list a picker shows: configured/current
     * first (the ids this session speaks), then the endpoint's live answer,
     * then the community database — deduplicated, capped, in that order.
     * Pure over its arguments.
     *
     * @param list<string> $base
     * @param list<string>|null $live
     * @param list<string> $litellm
     * @return list<string>
     */
    public static function merge(array $base, ?array $live, array $litellm, int $limit = self::MAX_ROWS): array
    {
        $out = [];
        foreach ([...$base, ...($live ?? []), ...$litellm] as $label) {
            if ($label === '' || isset($out[$label])) {
                continue;
            }

            $out[$label] = true;
            if (\count($out) >= $limit) {
                break;
            }
        }

        return array_keys($out);
    }

    /** @param (\Closure(): float)|null $clock seconds, only ever forward; null restores the real clock */
    public static function useClockForTesting(?\Closure $clock): void
    {
        self::$clock = $clock;
    }

    /** Test seam: forget every memoised tier. */
    public static function resetForTesting(): void
    {
        self::$live = [];
        self::$failedAt = [];
        self::$pending = [];
        self::$clock = null;
        self::$litellm = [];
    }
}
