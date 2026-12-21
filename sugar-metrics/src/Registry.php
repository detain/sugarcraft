<?php

declare(strict_types=1);

namespace SugarCraft\Metrics;

use SugarCraft\Metrics\Instrument\AsyncCounter;
use SugarCraft\Metrics\Instrument\AsyncGauge;
use SugarCraft\Metrics\Instrument\UpDownCounter;
use SugarCraft\Metrics\Backend\InMemoryBackend;
use SugarCraft\Metrics\Backend\JsonStreamBackend;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\Backend\StatsdBackend;

/**
 * Mirrors charmbracelet/promwish Registry (NewRegistry / MustRegister
 * family) — descriptor registration and emit forwarding.
 *
 * Application-facing facade. Hand a {@see Backend} in, then call
 * {@see counter()} / {@see gauge()} / {@see histogram()} from
 * application code; the registry forwards each call to the
 * backend.
 *
 * The split is intentional — backend swap is a config concern,
 * call sites stay backend-agnostic. This is the standard
 * Prometheus-client / StatsD-client shape.
 *
 * The registry also offers a {@see time()} helper that returns a
 * closure to call when the timed operation finishes, recording
 * the elapsed seconds as a histogram.
 *
 * `withTags()` returns a new registry whose every emit is
 * pre-tagged — useful for SSH session middleware that wants to
 * stamp every metric with `user`/`client_addr` without threading
 * those tags through every call site. A child carries its OWN
 * cardinality budget but inherits a snapshot of the parent's descriptor
 * ledger (sugar-metrics-003): the per-instance map governs only
 * register()-conflict detection, while TYPE/HELP is backend-global —
 * a descriptor registered on ANY instance takes effect for every
 * instance sharing the backend, so re-registering through a child is
 * unnecessary, and a clashing re-registration there now throws
 * instead of silently overwriting the shared family metadata.
 * Inheritance is one-way and snapshot-at-creation: registrations made
 * on either instance after the split do not surface on the other.
 *
 * When a metric accumulates too many unique label-value
 * combinations (cardinality explosion), the oldest combination
 * is evicted to stay within the configured limit — and the evicted
 * series is also removed from the backend, so the bounded cache
 * keeps the (otherwise unbounded) backend from growing without
 * limit under a tag flood.
 *
 * What the limit does NOT bound: the SET OF METRIC NAMES (every
 * distinct name is unbounded memory in the cache and the backend —
 * never interpolate raw user input into a metric name), and a
 * `withTags()` child gets its own full per-name budget rather than
 * sharing the parent's. The backend may additionally bound series
 * per family (PrometheusFileBackend::maxSeriesPerFamily) and
 * samples per series (InMemoryBackend::maxSamplesPerKey); StatsD
 * holds no local state at all.
 */
final class Registry
{
    /** @var array<string,string> */
    private readonly array $defaultTags;

    /**
     * Precomputed cardinality key for {@see $defaultTags}, so the common
     * `$tags === []` emit path skips re-sorting/joining the default tags
     * on every call.
     */
    private readonly string $defaultTagsKey;

    /** @var array<string, Descriptor> */
    private array $descriptors = [];

    /**
     * Per-metric cardinality cache: metric name → (tag-key → merged tags).
     * The value holds the merged tag set so an evicted series can be removed
     * from the backend by rebuilding its storage key.
     *
     * @var array<string, array<string, array<string,string>>>
     */
    private array $labelValueCache = [];

    /**
     * Maximum unique label-value combinations allowed per metric.
     * When exceeded, {@see trackCardinality()} evicts the oldest entry
     * and reclaims that series from the backend.
     */
    private int $cardinalityLimit;

    /**
     * House-idiom factory (sugar-metrics-014): `Registry::new($backend)`.
     * The constructor stays public and unchanged — this is the additive
     * front door every other SugarCraft class ships.
     */
    public static function new(Backend $backend, array $defaultTags = [], int $cardinalityLimit = 10000): self
    {
        return new self($backend, $defaultTags, $cardinalityLimit);
    }

    /**
     * One-line default-backend construction (sugar-metrics-045): the
     * test/boot pattern "a registry that just accumulates" used to cost
     * two constructors — `Registry::new(InMemoryBackend::new())`. Pure
     * sugar over the same front door; every argument forwards unchanged.
     */
    public static function inMemory(array $defaultTags = [], int $cardinalityLimit = 10000): self
    {
        return new self(InMemoryBackend::new(), $defaultTags, $cardinalityLimit);
    }

    /**
     * One-line JSON-stream construction (sugar-metrics-045): "a registry
     * writing to stderr/a file" was `Registry::new(new JsonStreamBackend(
     * $target))`. The target accepts a path string, a stream resource, or
     * null for php://stderr — exactly the JsonStreamBackend front door
     * (`resource` is not expressible in a signature union, hence the
     * untyped parameter mirroring that class); every argument forwards
     * unchanged.
     *
     * @param string|resource|null $target
     */
    public static function to($target = null, bool $throwOnError = true, array $defaultTags = [], int $cardinalityLimit = 10000): self
    {
        return new self(JsonStreamBackend::new($target, $throwOnError), $defaultTags, $cardinalityLimit);
    }

    /**
     * @param array<string,string> $defaultTags
     * @param array<string,Descriptor> $descriptors @internal the {@see self::withTags()}
     *        ledger seam (dated 2026-12-21, sugar-metrics-021) — not application API.
     *        A fresh registry starts with an empty one (every blessed factory above
     *        forwards three arguments), and each entry handed here is re-checked by
     *        {@see self::refuseInvalidLedger()}, so the seam cannot be walked past
     *        register()'s idempotency and conflict guards.
     */
    public function __construct(
        private readonly Backend $backend,
        array $defaultTags = [],
        int $cardinalityLimit = 10000,
        array $descriptors = [],
    ) {
        if ($cardinalityLimit < 1) {
            // A limit of 0 or less would evict every series the moment it
            // is created: trackCardinality() inserts, sees count > limit,
            // and drops the entry (plus its backend reclaim) on each emit —
            // the registry would silently record nothing. Refuse at the door.
            throw new \InvalidArgumentException(Lang::t('registry.cardinality_limit', ['limit' => (string) $cardinalityLimit]));
        }
        // Default tags ride EVERY emit, so the label-key door runs once
        // here instead of per call (sugar-metrics-003).
        self::refuseInvalidLabelKeys($defaultTags);
        $this->defaultTags = $defaultTags;
        $this->defaultTagsKey = Util::tagKey($defaultTags);
        $this->cardinalityLimit = $cardinalityLimit;
        // Snapshot of the parent's ledger (sugar-metrics-003): children do
        // not write through — the value-copy semantics of PHP arrays make
        // that structural here. The seam is internal and entry-validated
        // (sugar-metrics-021), so it carries only what register() itself
        // would have written.
        $this->descriptors = self::refuseInvalidLedger($descriptors);
    }

    /** The per-metric label-combination budget (constructor argument). */
    public function cardinalityLimit(): int
    {
        return $this->cardinalityLimit;
    }

    /**
     * Publish the backend's current state (no-op for stream/socket
     * backends that emit as you record). Long-lived servers driving a
     * textfile backend MUST call this on a schedule — the file is only
     * rewritten inside flush(), and nothing in the library arms a timer
     * on the host's event loop.
     */
    public function flush(): void
    {
        $this->backend->flush();
    }

    /**
     * Register a metric descriptor for early TYPE/HELP emission.
     * Re-registering the identical (name, type, help, labelKeys) is a
     * no-op; a SECOND, DIFFERENT descriptor for the same name throws —
     * silently keeping the first would let a copy-pasted registration
     * pin stale TYPE/HELP onto an evolving metric. labelKeys are compared
     * in order (the DTO stores the list as given): a reordering is a
     * different declaration and conflicts like any other change.
     */
    public function register(Descriptor $descriptor): void
    {
        // The instrument verbs never construct a Descriptor, so this door
        // is the only place a DTO-carried name can be re-checked: refuse
        // invalid names (unserialized or otherwise forged past the
        // constructor) so folding aliases cannot be minted here at all.
        // Sanitize-fold aliases are refused downstream by the backend
        // fold-collision map, not by this check. The grammar itself is
        // the Descriptor::isValidName() single source of truth.
        if (Descriptor::isValidName($descriptor->name) === false) {
            throw new \InvalidArgumentException(Lang::t('descriptor.name_invalid', ['name' => Util::displaySafe($descriptor->name)]));
        }
        // Keyed by the RAW name: two distinct raw names folding to the same
        // sanitized key pass this map (and every per-Registry ledger); the
        // Prometheus backend's descriptor fold map is what refuses them.
        $existing = $this->descriptors[$descriptor->name] ?? null;
        if ($existing !== null) {
            if ($existing->type === $descriptor->type && $existing->help === $descriptor->help
                && $existing->labelKeys === $descriptor->labelKeys) {
                return;
            }
            throw new \RuntimeException(Lang::t('registry.register_conflict', [
                'name'     => Util::displaySafe($descriptor->name),
                'existing' => Util::displaySafe($existing->type . ': ' . $existing->help),
                'incoming' => Util::displaySafe($descriptor->type . ': ' . $descriptor->help),
            ]));
        }
        $this->descriptors[$descriptor->name] = $descriptor;
        $this->backend->describe($descriptor);
    }

    /**
     * Increment a monotonic counter.
     *
     * sugar-metrics-017 value-vocabulary law: every direct emit on this
     * door names its numeric parameter `$value`. `counter()` is the one
     * kind whose value is defaulted to 1.0 — the deliberate KEEP decision:
     * a bare `counter('hits')` is a +1 increment, mirroring the instrument
     * verb `Counter::inc($by = 1.0)`. The other six kinds have no honest
     * default (a gauge/histogram/summary/up-down/async emit without a
     * number is a bug, not a convenience), so they stay required.
     *
     * @param array<string,string> $tags
     */
    public function counter(string $name, float $value = 1.0, array $tags = []): void
    {
        // A monotonic counter only accumulates: a negative add would drive
        // the stored total backwards and (on the textfile backend) emit a
        // COUNTER sample that violates its own TYPE. Refuse the misuse.
        $this->refuseNegative($name, $value, 'counter');
        // sugar-metrics-015: merge once — the backend verb and the
        // cardinality tracker must ride the SAME merged array.
        $merged = $this->mergeTags($tags);
        $this->backend->counter($name, $value, $merged);
        $this->trackCardinality($name, $merged, $tags === []);
    }

    public function gauge(string $name, float $value, array $tags = []): void
    {
        $merged = $this->mergeTags($tags);
        $this->backend->gauge($name, $value, $merged);
        $this->trackCardinality($name, $merged, $tags === []);
    }

    public function histogram(string $name, float $value, array $tags = []): void
    {
        // Histogram observations feed cumulative `le` bucket counts; a
        // negative sample lands below every classic (non-negative) bucket
        // boundary and would be counted ONLY by +Inf — a sum that moves
        // while no visible bucket does. Refuse at the door.
        $this->refuseNegative($name, $value, 'histogram');
        $merged = $this->mergeTags($tags);
        $this->backend->histogram($name, $value, $merged);
        $this->trackCardinality($name, $merged, $tags === []);
    }

    /**
     * Record one summary observation (client-side quantile family).
     * There is deliberately no negative guard here the histogram has:
     * a summary's sum and quantiles stay meaningful for signed samples
     * (temperature offsets, latency deltas against a baseline), so the
     * histogram's below-every-bucket argument does not apply.
     *
     * @param array<string,string> $tags
     */
    public function summary(string $name, float $value, array $tags = []): void
    {
        $merged = $this->mergeTags($tags);
        $this->backend->summary($name, $value, $merged);
        $this->trackCardinality($name, $merged, $tags === []);
    }

    /**
     * @param array<string,string> $tags
     */
    private function refuseNegative(string $name, float $value, string $kind): void
    {
        if ($value < 0) {
            throw new \RuntimeException(Lang::t('registry.negative_monotonic', [
                'name'  => Util::displaySafe($name),
                'value' => Util::displaySafe((string) $value),
                'kind'  => $kind,
            ]));
        }
    }

    /**
     * Add a positive or negative increment to a synchronous up-down counter.
     *
     * sugar-metrics-017: this parameter was named `$amount`; every direct
     * emit on this door now speaks `$value`, so named-arg calls port
     * identically across all seven kinds.
     *
     * @param array<string,string> $tags
     */
    public function upDownCounter(string $name, float $value, array $tags = []): void
    {
        $merged = $this->mergeTags($tags);
        $this->backend->upDownCounter($name, $value, $merged);
        $this->trackCardinality($name, $merged, $tags === []);
    }

    /**
     * Record an observation from an asynchronous counter callback.
     *
     * @param array<string,string> $tags
     */
    public function asyncCounter(string $name, float $value, array $tags = []): void
    {
        $merged = $this->mergeTags($tags);
        $this->backend->asyncCounter($name, $value, $merged);
        $this->trackCardinality($name, $merged, $tags === []);
    }

    /**
     * Record an observation from an asynchronous gauge callback.
     *
     * @param array<string,string> $tags
     */
    public function asyncGauge(string $name, float $value, array $tags = []): void
    {
        $merged = $this->mergeTags($tags);
        $this->backend->asyncGauge($name, $value, $merged);
        $this->trackCardinality($name, $merged, $tags === []);
    }

    /**
     * Factory: create a new Counter instrument for repeated inc() calls.
     * sugar-metrics-021 symmetry: the three most-used kinds are now as
     * holdable as UpDownCounter/AsyncCounter/AsyncGauge.
     *
     * @param array<string,string> $tags Static tags applied on every inc() call.
     */
    public function newCounter(string $name, string $help = '', array $tags = []): Instrument\Counter
    {
        return new Instrument\Counter($this, $name, $help, $tags);
    }

    /**
     * Factory: create a new Gauge instrument for repeated set() calls.
     *
     * @param array<string,string> $tags Static tags applied on every set() call.
     */
    public function newGauge(string $name, string $help = '', array $tags = []): Instrument\Gauge
    {
        return new Instrument\Gauge($this, $name, $help, $tags);
    }

    /**
     * Factory: create a new Histogram instrument for repeated observe() calls.
     *
     * @param array<string,string> $tags Static tags applied on every observe() call.
     */
    public function newHistogram(string $name, string $help = '', array $tags = []): Instrument\Histogram
    {
        return new Instrument\Histogram($this, $name, $help, $tags);
    }

    /**
     * Factory: create a new Summary instrument for repeated observe() calls.
     *
     * @param array<string,string> $tags Static tags applied on every observe() call.
     */
    public function newSummary(string $name, string $help = '', array $tags = []): Instrument\Summary
    {
        return new Instrument\Summary($this, $name, $help, $tags);
    }

    /**
     * Factory: create a new UpDownCounter instrument for repeated add() calls.
     *
     * @param array<string,string> $tags Static tags applied on every add() call.
     */
    public function newUpDownCounter(string $name, string $help = '', array $tags = []): Instrument\UpDownCounter
    {
        return new Instrument\UpDownCounter($this, $name, $help, $tags);
    }

    /**
     * Factory: create a new AsyncCounter instrument. Nothing collects on a
     * schedule — call $instrument->sample() yourself (typically from your
     * own periodic tick or a shutdown hook) to sample the callback now.
     *
     * @param \Closure(): float $callback Called on every sample() to obtain the current value.
     * @param array<string,string> $tags Static tags attached to observations.
     */
    public function newAsyncCounter(string $name, string $help, \Closure $callback, array $tags = []): Instrument\AsyncCounter
    {
        return new Instrument\AsyncCounter($this, $name, $help, $callback, $tags);
    }

    /**
     * Factory: create a new AsyncGauge instrument. Nothing collects on a
     * schedule — call $instrument->sample() yourself to sample the
     * callback (an exporter's scrape cadence lives in the host, not here).
     *
     * @param \Closure(): float $callback Called on every sample() to obtain the current value.
     * @param array<string,string> $tags Static tags attached to observations.
     */
    public function newAsyncGauge(string $name, string $help, \Closure $callback, array $tags = []): Instrument\AsyncGauge
    {
        return new Instrument\AsyncGauge($this, $name, $help, $callback, $tags);
    }

    /**
     * Start an elapsed-time timer. Returns a closure — when invoked,
     * it records the elapsed seconds as a histogram under `$name`.
     * The pair reads the monotonic clock (`hrtime()`), not wall time:
     * a system clock step (NTP correction, manual set) can never turn
     * a duration negative in a `finally` arm that rethrows.
     *
     * ```php
     * $stop = $registry->time('handler.duration');
     * doExpensiveThing();
     * $stop();
     * ```
     *
     * Or capture the closure to record once on success:
     *
     * ```php
     * $stop = $registry->time('handler.duration', ['route' => '/x']);
     * try { ... } finally { $stop(); }
     * ```
     *
     * The recording is exactly-once: a second invocation (success path
     * plus a `finally` that also fires) returns the elapsed seconds but
     * does NOT sample the histogram again.
     *
     * @param array<string,string> $tags
     * @return callable(): float
     */
    public function time(string $name, array $tags = []): callable
    {
        $start = hrtime(true);
        $done = false;
        return function () use ($name, $tags, $start, &$done): float {
            // Monotonic nanoseconds → seconds. A CLOCK_REALTIME pair (what
            // microtime reads give) stepped back between the two samples
            // yields a negative elapsed, which histogram() refuses — an
            // exception raised inside the caller's finally arm.
            $elapsed = (hrtime(true) - $start) / 1e9;
            if ($done === false) {
                $done = true;
                $this->histogram($name, $elapsed, $tags);
            }
            return $elapsed;
        };
    }

    /**
     * Returns a child registry whose every emit is pre-tagged
     * with `$tags` (merged on top of the existing defaults).
     *
     * @param array<string,string> $tags
     */
    public function withTags(array $tags): self
    {
        // sugar-metrics-037 (dated 2026-11-13): deliberate deviation from the
        // house mutate() idiom — the child must re-run the constructor's validation
        // (cardinality floor, default-tag key precomputation), so the ctor
        // call IS the clone seam here; a field-copying mutate() would skip
        // it. The parent's descriptor ledger rides along as a value copy
        // (sugar-metrics-003): re-registering a clashing name on the child
        // now throws instead of silently overwriting the shared backend's
        // TYPE/HELP.
        //
        // The merge is the key-preserving overlay too (sugar-metrics-003):
        // array_merge() here renumbered numeric default-tag keys on every
        // withTags() child, corrupting the names before any emit ran.
        return new self($this->backend, Util::mergeTagSets($this->defaultTags, $tags), $this->cardinalityLimit, $this->descriptors);
    }

    public function backend(): Backend
    {
        return $this->backend;
    }

    /**
     * The name `$name` reaches THIS registry's backend under — per-backend
     * truth, asked without emitting (sugar-metrics-016).
     *
     * The folds are per-dialect, so no single spelling is "the" exposed
     * name: `a:b` rides the Prometheus textfile raw (a colon is legal in a
     * Prometheus name) and arrives at StatsD as `a_b` (there the colon is
     * the value separator), while `http.requests` is the reverse — dots
     * survive on StatsD and fold to `_` on the textfile. Before this method
     * the only way to learn the answer was to emit a sample and read the
     * wire back, which is the manual-fold dance the README used to document
     * (and which `PrometheusFileBackend`'s untagged collision guard refuses
     * for exactly that reason — the folded descriptor raw and the dotted
     * emit raw are two distinct identities to it).
     *
     * A backend that performs no fold of its own answers with the name
     * unchanged, because that IS its truth: `InMemoryBackend` and
     * `JsonStreamBackend` carry the raw name on their line, and
     * `MultiBackend` forwards names verbatim and lets each child fold them
     * (ask a registry over the child for a per-dialect answer). A
     * third-party `Backend` is treated the same way — the interface
     * promises no fold, so none is assumed. Asking never emits, never
     * allocates a series and never touches the cardinality budget.
     */
    public function exposedName(string $name): string
    {
        if ($this->backend instanceof PrometheusFileBackend) {
            return PrometheusFileBackend::wireName($name);
        }
        if ($this->backend instanceof StatsdBackend) {
            return StatsdBackend::wireName($name);
        }
        return $name;
    }

    /**
     * Number of unique label-value combinations currently tracked
     * for `$name`.
     */
    public function cardinality(string $name): int
    {
        return count($this->labelValueCache[$name] ?? []);
    }

    /**
     * Release one label-combination slot from the cardinality budget.
     *
     * Un-throttles the tracker only: the entry is dropped so the same tag
     * set can be re-tracked without pushing the registry over its limit.
     * `$tags` are the call-site tags — the registry's default tags are
     * merged in first, because the tracker keys entries by the MERGED
     * set that the emit path stored. Backend series are NOT touched by
     * this method — {@see remove()} is the ONLY "erase the series" verb.
     * (sugar-metrics-020: this job shipped under the bigger word
     * `deleteLabelValues()`, and "delete" is the fleet's reclaim verb —
     * calling the wrong one looked like a leak fix while it only freed
     * the budget.)
     *
     * @param array<string,string> $tags
     */
    public function releaseBudget(string $name, array $tags = []): void
    {
        unset($this->labelValueCache[$name][$this->tagKey($this->mergeTags($tags))]);
    }

    /**
     * @deprecated Since 2026-12-21, renamed to {@see releaseBudget()}
     *             (sugar-metrics-020). Forwards unchanged; the alias stays
     *             loadable for one release cycle of the rename wave, and
     *             new code must call releaseBudget().
     *
     * @param array<string,string> $tags
     */
    public function deleteLabelValues(string $name, array $tags = []): void
    {
        $this->releaseBudget($name, $tags);
    }

    /**
     * Remove a specific metric series from the backend and the
     * cardinality cache. Useful for long-running processes or
     * testing cleanup. Backends that keep no retained state
     * (StatsD, JSON stream) treat the removal as a no-op; the
     * tracker entry is always dropped.
     *
     * `$tags` are the call-site tags; the default tags are merged in
     * once here so both the backend key and the tracker key see the
     * same label set the emit path used.
     *
     * @param array<string,string> $tags
     */
    public function remove(string $name, array $tags = []): void
    {
        $merged = $this->mergeTags($tags);
        $this->backend->remove($name, $merged);
        unset($this->labelValueCache[$name][$this->tagKey($merged)]);
    }

    /**
     * @param array<string,string> $tags
     * @return array<string,string>
     */
    private function mergeTags(array $tags): array
    {
        if ($tags === []) {
            return $this->defaultTags;
        }
        // sugar-metrics-003: the emit door — a call-site label key the
        // Prometheus grammar cannot express at all throws here, at the
        // verb, instead of riding the merged set into the backend's
        // silent sanitize fold.
        self::refuseInvalidLabelKeys($tags);
        // Key-preserving overlay, not array_merge(): the renumbering the
        // finding measured (["5"]+["200"] -> [0]+[1]) is what
        // Util::mergeTagSets() exists to forbid here and in the sync
        // instruments. Per-call still wins on true key equality.
        return Util::mergeTagSets($this->defaultTags, $tags);
    }

    /**
     * Loud label-key door (sugar-metrics-003).
     *
     * The strict grammar is Descriptor::isValidLabelKey() — the S03
     * SSOT pattern, label-key half, shared with the Descriptor ctor
     * door so both refuse the same bytes. Digit-only keys are the
     * deliberate exception: PHP has already coerced "5"/"200" to int
     * before any library code sees them, the acceptance pins them as
     * preserved label names, and the backend folds a digit-first key to
     * `_5` — representable, unlike punctuation/whitespace/control bytes
     * or the empty key, which are refused.
     *
     * @param array<string,string> $tags
     */
    private static function refuseInvalidLabelKeys(array $tags): void
    {
        foreach ($tags as $key => $value) {
            $name = (string) $key;
            if (Descriptor::isValidLabelKey($name) === true || preg_match('/^[0-9]+$/D', $name) === 1) {
                continue;
            }
            throw new \InvalidArgumentException(Lang::t('descriptor.label_invalid', ['key' => Util::displaySafe($name)]));
        }
    }

    /**
     * Entry door for the internal descriptor ledger (sugar-metrics-021).
     *
     * The 4th constructor parameter exists for {@see self::withTags()} alone,
     * yet it fills the very map {@see self::register()} consults for clash
     * detection — without that door's own name grammar and without its
     * describe() side. Left unchecked, a hand-minted ledger could suppress a
     * conflict (an entry keyed under a name other than its own is invisible to
     * the register() lookup), carry a name the grammar refuses (a DTO forged
     * past the constructor by unserialize), or smuggle a value that is no
     * Descriptor at all, which register() would then dereference into a fatal
     * Error. Each shape throws here instead, so the seam is a copy of what
     * register() produced and never a way around it.
     *
     * @param array<array-key, mixed> $descriptors
     * @return array<string,Descriptor>
     */
    private static function refuseInvalidLedger(array $descriptors): array
    {
        foreach ($descriptors as $key => $descriptor) {
            if ($descriptor instanceof Descriptor === false) {
                throw new \InvalidArgumentException(
                    'Registry descriptor ledger entries must be Descriptor instances, '
                    . get_debug_type($descriptor) . ' given for ' . Util::displaySafe((string) $key)
                );
            }
            // register() looks the entry up by the descriptor's RAW name, so a
            // key that is not that name hides the entry from the conflict check.
            if ((string) $key !== $descriptor->name) {
                throw new \InvalidArgumentException(
                    'Registry descriptor ledger key ' . Util::displaySafe((string) $key)
                    . ' does not match its descriptor name ' . Util::displaySafe($descriptor->name)
                );
            }
            if (Descriptor::isValidName($descriptor->name) === false) {
                throw new \InvalidArgumentException(Lang::t('descriptor.name_invalid', [
                    'name' => Util::displaySafe($descriptor->name),
                ]));
            }
        }

        return $descriptors;
    }

    /**
     * Track a label-value combination and evict the oldest when
     * the per-metric cardinality limit is exceeded. Eviction is
     * insertion-order FIFO with NO bump-on-touch — an isset cache hit
     * returns early without moving the entry, so the victim is the oldest
     * first-seen combination regardless of heat; hot-series loss under
     * churn is by design (008; mirrors InMemoryBackend::retainSeries()).
     *
     * `$merged` is the ALREADY-MERGED tag set the emit verb handed the
     * backend (sugar-metrics-015 — one array_merge per emit, not two;
     * passing call-site tags here would key the tracker under a different
     * label set than the backend stores). `$mergedIsDefaults` is true for
     * the no-tags emit, the fast path that reuses the precomputed default
     * key instead of re-sorting/joining the default tags every call.
     *
     * Eviction also removes the evicted series from the backend, so a
     * flood of unique tag combinations can't grow backend memory without
     * bound — the cache is capped, but the backend is not. The merged tags
     * are stored as the cache value precisely so the backend key can be
     * rebuilt at eviction time.
     *
     * @param array<string,string> $merged
     */
    private function trackCardinality(string $name, array $merged, bool $mergedIsDefaults = false): void
    {
        $key = $mergedIsDefaults ? $this->defaultTagsKey : $this->tagKey($merged);
        if (isset($this->labelValueCache[$name][$key])) {
            return;
        }
        if (isset($this->labelValueCache[$name]) === false) {
            $this->labelValueCache[$name] = [];
        }
        $this->labelValueCache[$name][$key] = $merged;
        if (count($this->labelValueCache[$name]) > $this->cardinalityLimit) {
            $oldestMergedTags = reset($this->labelValueCache[$name]);
            $oldestKey = key($this->labelValueCache[$name]);
            unset($this->labelValueCache[$name][$oldestKey]);
            // Evicting from the bounded cache alone leaks the series in the
            // unbounded backend — reclaim it so a flood of unique tag combos
            // can't grow backend memory without limit (DoS).
            $this->backend->remove($name, $oldestMergedTags);
        }
    }

    /**
     * Build a stable tag-only string key for cardinality tracking.
     * Returns sorted, backslash-escaped `k=v|k2=v2` (see
     * {@see Util::tagKey()}; no metric name prefix) so separators inside
     * tag payloads cannot forge additional pairs.
     * Distinct from InMemoryBackend::key() which includes the metric name
     * and uses a different separator for storage accumulation.
     *
     * @param array<string,string> $tags
     */
    private function tagKey(array $tags): string
    {
        return Util::tagKey($tags);
    }
}
