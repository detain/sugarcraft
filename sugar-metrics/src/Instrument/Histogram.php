<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Instrument;

use SugarCraft\Metrics\Descriptor;
use SugarCraft\Metrics\Registry;
use SugarCraft\Metrics\Util;

/**
 * A histogram — a distribution of observed values (latencies, body
 * sizes) recorded into buckets. Symmetry for the most-used kinds
 * (sugar-metrics-021): hold it once with its static tags and call
 * observe() everywhere instead of restating the tag array per call site.
 *
 * Mirrors opentelemetry.io/api/metrics#Histogram.
 */
final class Histogram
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

    /** Auto-plumbing latch: the first emit decides, once (sugar-metrics-006). */
    private bool $descriptorRegistered = false;

    /**
     * Record one observation. The verb-level negative guard
     * (Registry::histogram) refuses samples below every bucket
     * boundary; the instrument does not fork a second check.
     *
     * The instrument's static tags are emitted on every call; the
     * `$tags` argument adds (or overrides) per-call tags on top.
     *
     * @param array<string,string> $tags
     */
    public function observe(float $value, array $tags = []): void
    {
        $this->plumbDescriptor();
        // sugar-metrics-013: the async polarity — no per-call tags means
        // the static set rides verbatim, no merge paid per emit. The merge
        // itself is key-preserving (sugar-metrics-003): array_merge here
        // would renumber numeric static keys ahead of the Registry door.
        $merged = $tags === [] ? $this->tags : Util::mergeTagSets($this->tags, $tags);
        $this->registry->histogram($this->name, $value, $merged);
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
            $this->registry->register(Descriptor::new($this->name, $this->help, 'histogram'));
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
