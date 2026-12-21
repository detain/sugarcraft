<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Instrument;

use SugarCraft\Metrics\Descriptor;
use SugarCraft\Metrics\Registry;

/**
 * An asynchronous instrument that reports a non-monotonic
 * instantaneous value. The supplied callback is invoked when
 * you call {@see sample()} — the library arms no collection
 * timer of its own, so a periodic tick (or your scrape/mirror
 * loop) is what samples the external value.
 *
 * Unlike AsyncCounter, the observed value is not expected to be
 * monotonically increasing; it represents a point-in-time snapshot
 * (e.g., current memory usage, queue depth, DB connection pool size,
 * temperature).
 *
 * Mirrors opentelemetry.io/api/metrics#AsyncGauge.
 */
final class AsyncGauge
{
    /**
     * @param \Closure(): float $callback Called by each sample() to obtain the sampled value.
     * @param array<string,string>     $tags Static tags attached to this instrument.
     */
    /**
     * House-idiom factory (sugar-metrics-014): forward-to-ctor while the
     * constructor stays public (privatization is the gated MET-PRIVATECTOR).
     */
    public static function new(Registry $registry, string $name, string $help, \Closure $callback, array $tags = []): self
    {
        return new self($registry, $name, $help, $callback, $tags);
    }

    public function __construct(
        private readonly Registry $registry,
        private readonly string $name,
        private readonly string $help,
        private readonly \Closure $callback,
        private readonly array $tags = [],
    ) {}

    /** Auto-plumbing latch: the first emit decides, once (sugar-metrics-006). */
    private bool $descriptorRegistered = false;

    /**
     * Sample the callback once and record the returned gauge reading.
     *
     * sugar-metrics-017: the verb was `observe()`, which collided with the
     * value-taking sync `Histogram::observe()`/`Summary::observe()`; the
     * async collect verb is `sample()` now, with no alias.
     *
     * Per-call tags merge over the instrument's static tags
     * (a same-key per-call value wins), so one instrument can
     * stamp observation-site detail without cloning.
     *
     * @param array<string,string> $tags
     */
    public function sample(array $tags = []): void
    {
        $this->plumbDescriptor();
        $this->registry->asyncGauge(
            $this->name,
            ($this->callback)(),
            $tags === [] ? $this->tags : array_merge($this->tags, $tags),
        );
    }

    /**
     * sugar-metrics-006: the first emit of an instrument carrying a
     * non-empty help registers a Descriptor for it, so the Prometheus
     * textfile picks up the family's `# HELP` line without a hand-written
     * register() call. A name outside the exposition grammar (dots are
     * idiomatic on StatsD) cannot carry a Descriptor — its constructor
     * checks the RAW name — so those instruments keep help as metadata.
     * A register() that throws (a conflicting descriptor already owns the
     * name) leaves the latch open, so every emit fails loudly until the
     * conflict is resolved.
     */
    private function plumbDescriptor(): void
    {
        if ($this->descriptorRegistered) {
            return;
        }
        if ($this->help !== '' && Descriptor::isValidName($this->name)) {
            $this->registry->register(Descriptor::new($this->name, $this->help, 'asyncGauge'));
        }
        $this->descriptorRegistered = true;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function help(): string
    {
        return $this->help;
    }
}
