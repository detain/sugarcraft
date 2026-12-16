<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Instrument;

use SugarCraft\Metrics\Registry;
use SugarCraft\Metrics\Util;

/**
 * A summary — a client-side quantile family (classic Prometheus shape).
 * Hold it once with its static tags and call observe() everywhere
 * instead of restating the tag array per call site (sugar-metrics-021
 * symmetry with Histogram).
 *
 * Mirrors opentelemetry.io/api/metrics#Summary (the Prometheus
 * quantile rendering rides SugarCraft\Metrics\Backend\PrometheusFileBackend).
 */
final class Summary
{
    /**
     * House-idiom factory (sugar-metrics-014): forward-to-ctor while the
     * constructor stays public (privatization is the gated MET-PRIVATECTOR).
     */
    public static function new(Registry $registry, string $name, string $help = '', array $tags = []): self
    {
        return new self($registry, $name, $help, $tags);
    }

    /**
     * @param array<string,string> $tags Static tags applied on every observe()
     *                                   call; per-call tags win on key conflicts.
     */
    public function __construct(
        private readonly Registry $registry,
        private readonly string $name,
        private readonly string $help = '',
        private readonly array $tags = [],
    ) {}

    /**
     * Record one observation. Unlike the histogram verb there is no
     * negative guard: a summary's sum/quantiles stay meaningful for
     * signed samples (temperature offsets, latency deltas against a
     * baseline), so refusing them would reject legitimate data.
     *
     * The instrument's static tags are emitted on every call; the
     * `$tags` argument adds (or overrides) per-call tags on top.
     *
     * @param array<string,string> $tags
     */
    public function observe(float $value, array $tags = []): void
    {
        // sugar-metrics-013: the async polarity — no per-call tags means
        // the static set rides verbatim, no merge paid per emit. The merge
        // itself is key-preserving (sugar-metrics-003): array_merge here
        // would renumber numeric static keys ahead of the Registry door.
        $merged = $tags === [] ? $this->tags : Util::mergeTagSets($this->tags, $tags);
        $this->registry->summary($this->name, $value, $merged);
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
