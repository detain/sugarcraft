<?php

declare(strict_types=1);

namespace SugarCraft\Metrics;

use SugarCraft\Metrics\Backend\PrometheusFileBackend;

/**
 * Registration DTO for metric descriptors.
 *
 * Descriptors allow backends to pre-emit TYPE and HELP lines
 * before any samples are recorded. The Prometheus textfile
 * collector does NOT require them — a family that only ever
 * appears with samples is valid exposition — so descriptors are
 * metadata + declaration: they give a family its HELP text, and
 * they announce families that are currently idle so a dashboard
 * distinguishes "zero" from "never wired up".
 *
 * @readonly
 */
final class Descriptor
{
    /**
     * The declarable kind roster (sugar-metrics-018): the four Prometheus
     * wire types plus the three kinds the registry's other instruments
     * carry. The whitelist lives here — the ctor door and the message
     * roster read this const, and PrometheusFileBackend::wireType() maps
     * the async/up-down arms onto their wire types.
     */
    private const TYPES = ['counter', 'gauge', 'histogram', 'summary', 'upDownCounter', 'asyncCounter', 'asyncGauge'];

    /**
     * @param non-empty-string                           $name      Fully-qualified metric name.
     * @param non-empty-string                           $help      Human-readable description.
     * @param 'counter'|'gauge'|'histogram'|'summary'|'upDownCounter'|'asyncCounter'|'asyncGauge'
     *                                                               $type      Declarable metric kind (sugar-metrics-018:
     *                                                                      the seven instrument kinds; the exposition maps
     *                                                                      upDownCounter/asyncGauge onto TYPE gauge and
     *                                                                      asyncCounter onto TYPE counter).
     *                                                                      "summary" renders quantile / _sum / _count lines via
     *                                                                      PrometheusFileBackend::summary() (exemplars unsupported).
     * @param list<non-empty-string>                     $labelKeys Ordered list of label names for this metric.
     */
    /**
     * House-idiom factory (sugar-metrics-014): `Descriptor::new(name:, help:, type:)`.
     */
    public static function new(string $name, string $help, string $type, array $labelKeys = []): self
    {
        return new self($name, $help, $type, $labelKeys);
    }

    /**
     * Register-ready descriptor built FROM an emit name (sugar-metrics-016):
     * fold `$name` the way the exposition folds it, then hand the result to
     * the constructor. The name a `Descriptor` declares is therefore, by
     * construction, the name the samples arrive under — the caller no longer
     * re-derives `ssh_session_connect` from `ssh.session.connect` by hand,
     * which is the dance that let a registration and its emissions
     * disagree silently.
     *
     * The fold is `PrometheusFileBackend::wireName()` — the one
     * implementation `Registry::exposedName()` answers with too — because a
     * descriptor's whole job is the `# TYPE`/`# HELP` lines of the Prometheus
     * textfile exposition, so its name must be that dialect's spelling; a
     * second copy of the fold is how two spellings start disagreeing. The
     * StatsD leg folds differently (`a:b` → `a_b` there, dots survive; the
     * reverse on the file leg) and has no descriptor channel at all — ask
     * `exposedName()` per backend for that answer. The import is deliberate
     * layering: a root-namespace DTO reaching a shipped backend for the
     * fold is cheaper than a duplicated fold, and `Registry` already names
     * concrete backends for its own factories.
     *
     * Validation is the S03 grammar (`isValidName()`) through the
     * constructor door, run on the FOLDED name — the name that actually
     * rides the exposition line, not the caller's spelling of it. The fold
     * maps onto the charset by construction (`ssh.session` → `ssh_session`,
     * `7up` → `_7up`), so what is left for the grammar to refuse is the name
     * that folds to nothing (the empty string) — and the help, type and
     * label-key doors run unchanged on the arguments as passed.
     *
     * One asymmetry to know about: emit an UNTAGGED `ssh.session.connect`,
     * then register this descriptor, and `PrometheusFileBackend` refuses —
     * its collision guard keys raw identities per family, so the folded
     * descriptor looks like an impostor of the dotted emit. Register before
     * the first sample, or emit the folded spelling (what `SessionMetrics`
     * does since this step). The refusal is loud, never silent.
     *
     * @param non-empty-string       $help
     * @param list<non-empty-string> $labelKeys
     */
    public static function newFromEmitName(string $name, string $help, string $type, array $labelKeys = []): self
    {
        return self::new(PrometheusFileBackend::wireName($name), $help, $type, $labelKeys);
    }

    /**
     * Single source of truth for the metric-name grammar (sugar-metrics-054).
     *
     * The name rides the exposition line unescaped; without this charset
     * check a help/name built from user input could inject a whole second
     * TYPE line. The /D anchor matters: a bare $ also matches before a
     * trailing newline, so "foo\n" would pass while still forking an extra
     * line in the published exposition.
     */
    public static function isValidName(string $name): bool
    {
        return preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*$/D', $name) === 1;
    }

    /**
     * Single source of truth for the label-name grammar (sugar-metrics-003).
     *
     * Label names are stricter than metric names: the colon is legal in a
     * metric name but NOT in a label name, and label keys ride the
     * exposition line unescaped just like the name. The /D anchor matters
     * for the same reason as isValidName(): a bare $ also matches before a
     * trailing newline. The Descriptor ctor is one door; the Registry emit
     * verbs are the other (they never construct a DTO).
     */
    public static function isValidLabelKey(string $key): bool
    {
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $key) === 1;
    }

    public function __construct(
        public readonly string $name,
        public readonly string $help,
        public readonly string $type,
        public readonly array $labelKeys = [],
    ) {
        if ($name === '') {
            throw new \InvalidArgumentException(Lang::t('descriptor.name_empty'));
        }
        // Metric-name grammar is owned by self::isValidName(); this is
        // its first door.
        if (self::isValidName($name) === false) {
            throw new \InvalidArgumentException(Lang::t('descriptor.name_invalid', ['name' => Util::displaySafe($name)]));
        }
        if ($help === '') {
            throw new \InvalidArgumentException(Lang::t('descriptor.help_empty'));
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $help) === 1) {
            throw new \InvalidArgumentException(Lang::t('descriptor.help_invalid'));
        }
        if (in_array($type, self::TYPES, true) === false) {
            throw new \InvalidArgumentException(Lang::t('descriptor.type_invalid', ['type' => Util::displaySafe($type)]));
        }
        $seen = [];
        foreach ($labelKeys as $k) {
            if (is_string($k) === false || $k === '') {
                throw new \InvalidArgumentException(Lang::t('descriptor.label_empty'));
            }
            // Label-key grammar is owned by self::isValidLabelKey(); this
            // is its first door (the Registry emit verbs are the second).
            if (self::isValidLabelKey($k) === false) {
                throw new \InvalidArgumentException(Lang::t('descriptor.label_invalid', ['key' => Util::displaySafe($k)]));
            }
            // A duplicated key silently collapses the series: two label
            // slots with one name render a single {a="..."} pair, so the
            // second value vanishes. Refuse it at the ctor instead.
            if (isset($seen[$k])) {
                throw new \InvalidArgumentException(Lang::t('descriptor.label_duplicate', ['key' => Util::displaySafe($k)]));
            }
            $seen[$k] = true;
        }
    }
}
