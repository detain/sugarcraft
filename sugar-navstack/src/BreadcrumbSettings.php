<?php

declare(strict_types=1);

namespace SugarCraft\NavStack;

use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Mouse\Scanner;

/**
 * The immutable configuration of a {@see Breadcrumb} (P2-5 typed state).
 *
 * Separator, truncator, width cap, zone prefix, empty label, item
 * renderer and scanner were seven loose fields the breadcrumb retuned in
 * place. They now live here as one value object: every knob is a `with*`
 * that validates and returns a NEW settings object, leaving the receiver
 * untouched. {@see Breadcrumb} swaps its own reference — which is what
 * lets the legacy in-place `set*` family keep byte-identical observable
 * behavior (validation throws before any slot is reassigned, exactly as
 * before) while the stored configuration becomes typed.
 *
 * Every validation rule, exception class, and message is preserved
 * verbatim from the pre-P2-5 setters (the breadcrumb suite pins the
 * messages); the doc-comments below carry the original reasoning.
 *
 * Mirrors nothing upstream — bubbleo's Breadcrumb holds these as plain
 * mutable fields; this extraction is SugarCraft internal-typing.
 *
 * Dated exemption (P2-5 review NIT-1, 2026-12-10): the seven-field
 * carrier hand-rolls derive() instead of sugar-core Concerns\Mutable.
 * The trait's contract rebuilds positionally through mutate(), while
 * this VO needs a keyword merge with an explicit $scannerSet sentinel
 * (`??` cannot express DETACH for the nullable scanner) — overriding
 * mutate() would re-implement the same merge inside trait ceremony for
 * a single internal object. The smaller honest change is this note.
 */
final class BreadcrumbSettings
{
    private function __construct(
        public readonly string $separator,
        public readonly string $truncator,
        public readonly int $maxWidth,
        public readonly string $zonePrefix,
        public readonly string $emptyLabel,
        public readonly ?\Closure $itemRenderer,
        public readonly ?Scanner $scanner,
    ) {}

    /** Shipped defaults (glyph defaults reference the single source, NS-13). */
    public static function new(): self
    {
        return new self(NavStack::SEPARATOR, NavStack::TRUNCATOR, 0, 'crumb', '', null, null);
    }

    /**
     * The string drawn between crumbs (and folded into each zone's click
     * region except after the last crumb).
     *
     * Host ANSI styling survives; sugar-mouse zone sentinels are stripped
     * (a separator carrying `\x{E000}crumb-0\x{E001}` would forge a fake
     * zone into every crumb's rendered row), and multi-line separators are
     * refused because the breadcrumb is a single-row widget.
     *
     * @throws \InvalidArgumentException On an empty or multi-line separator
     */
    public function withSeparator(string $s): self
    {
        $s = Sanitize::stripZoneSentinels($s);
        if ($s === '') {
            throw new \InvalidArgumentException('Breadcrumb separator must be non-empty');
        }
        if (preg_match('/[\r\n]/', $s) === 1) {
            throw new \InvalidArgumentException('Breadcrumb separator must be single-line');
        }

        return $this->derive(separator: $s);
    }

    /**
     * The elision marker shown in place of dropped leftmost crumbs.
     *
     * An empty truncator is allowed (a silent "older crumbs were dropped"
     * marker); zone sentinels are stripped and CR/LF refused for the same
     * single-line/zone-forgery reasons as {@see withSeparator()}.
     *
     * @throws \InvalidArgumentException On a multi-line truncator
     */
    public function withTruncator(string $s): self
    {
        $s = Sanitize::stripZoneSentinels($s);
        if (preg_match('/[\r\n]/', $s) === 1) {
            throw new \InvalidArgumentException('Breadcrumb truncator must be single-line');
        }

        return $this->derive(truncator: $s);
    }

    /**
     * Depth-0 render label (NS-15). '' preserves the legacy empty bytes;
     * a set label runs through the same width pipeline as a crumb but
     * never carries a clickable zone (there is no item to dispatch).
     */
    public function withEmptyLabel(string $label): self
    {
        return $this->derive(emptyLabel: $label);
    }

    /**
     * Hard cap on rendered cell width; 0 disables the cap.
     *
     * When the cap is smaller than the truncator marker itself, the marker
     * is dropped so the surviving crumb still receives cells — the cap is
     * never breached and crumbs never render as empty unclickable zones.
     *
     * @throws \InvalidArgumentException On a negative cap
     */
    public function withMaxWidth(int $w): self
    {
        if ($w < 0) {
            throw new \InvalidArgumentException('Breadcrumb maxWidth must be >= 0 (0 disables the cap)');
        }

        return $this->derive(maxWidth: $w);
    }

    /**
     * Per-crumb zone id prefix (default `crumb`, ids `crumb-{stackIndex}`).
     *
     * Restricted to sugar-mouse's zone-id alphabet
     * (`[A-Za-z0-9._:-]`, non-empty) so a prefix can never carry sentinel,
     * delimiter, or control bytes. The prefix serves the reachable
     * multi-widget shape — a host merging the zone enumerations of several
     * breadcrumbs keeps `crumb-2` unambiguous across the combined view.
     *
     * @throws \InvalidArgumentException On an empty or out-of-alphabet prefix
     */
    public function withZonePrefix(string $prefix): self
    {
        if ($prefix === '' || preg_match('/[^A-Za-z0-9._:-]/', $prefix) === 1) {
            throw new \InvalidArgumentException('Breadcrumb zone prefix must be non-empty and use only [A-Za-z0-9._:-]');
        }

        return $this->derive(zonePrefix: $prefix);
    }

    /**
     * Custom per-item renderer. The closure MUST return string|null:
     * fn(NavigationItem $item, int $index, bool $focused): ?string.
     * Return null to fall back to the default (sanitized) title rendering.
     *
     * SMOKE CALL (NS-17): assignment probes the closure once with a
     * SYNTHETIC item — `new NavigationItem('probe', null)`, index 0, focus
     * false — and refuses a non-string/non-null answer right there, instead
     * of letting a misconfiguration surface at first paint. The probe is a
     * documented contract, not an accident: renderers must be side-effect
     * free (repo law) and must not assume real stack data on argument one.
     * `null` is ALWAYS a legal answer, so no legitimately-correct closure
     * can fail the probe; a closure that THROWS during the probe is
     * rejected with its own exception, uncaught and unmodified.
     *
     * Returned strings are emitted RAW by the renderer — theme styling is
     * preserved, sanitizing host data is the closure's own responsibility
     * (trust split, see the Breadcrumb class docblock).
     *
     * @throws \InvalidArgumentException Raised at ASSIGNMENT when the smoke
     *                                   call answers with a non-string,
     *                                   non-null value (NS-17)
     */
    public function withItemRenderer(\Closure $fn): self
    {
        $probe = $fn(new NavigationItem('probe', null), 0, false);
        if ($probe !== null && \is_string($probe) === false) {
            throw new \InvalidArgumentException(
                'itemRenderer rejected by smoke call: renderer returned ' . \get_debug_type($probe) . ', expected string|null'
            );
        }

        return $this->derive(itemRenderer: $fn);
    }

    /**
     * Settings carrying this scanner reference AS GIVEN — copying the
     * scanner is Breadcrumb attach policy (see its withScanner()), not a
     * property of the value object.
     */
    public function withScanner(?Scanner $scanner): self
    {
        return $this->derive(scanner: $scanner, scannerSet: true);
    }

    /**
     * The single construction point for every derived settings object:
     * omitted legs carry the trusted current values, and NULLABLE LEGS
     * THAT MEAN SOMETHING (scanner, itemRenderer) are passed through
     * XSet-style flags rather than `??` merging — `withScanner(null)`
     * DETACHES, it must not silently keep the old scanner.
     *
     * @param string|null $separator      already validated by withSeparator
     * @param \Closure|null $itemRenderer renderer to install (with null plus
     *                                    itemRendererSet=true meaning clear)
     * @param Scanner|null $scanner       scanner reference as given (with
     *                                    scannerSet=true meaning explicit)
     * @param bool        $scannerSet     whether $scanner replaces the current leg
     */
    private function derive(
        ?string $separator = null,
        ?string $truncator = null,
        ?int $maxWidth = null,
        ?string $zonePrefix = null,
        ?string $emptyLabel = null,
        ?\Closure $itemRenderer = null,
        ?Scanner $scanner = null,
        bool $scannerSet = false,
    ): self {
        return new self(
            $separator ?? $this->separator,
            $truncator ?? $this->truncator,
            $maxWidth ?? $this->maxWidth,
            $zonePrefix ?? $this->zonePrefix,
            $emptyLabel ?? $this->emptyLabel,
            $itemRenderer ?? $this->itemRenderer,
            $scannerSet === true ? $scanner : $this->scanner,
        );
    }
}
