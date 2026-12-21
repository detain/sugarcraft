<?php

declare(strict_types=1);

namespace SugarCraft\Charts;

use SugarCraft\Core\I18n\Lang as BaseLang;

/**
 * Per-library translation facade for sugar-charts.
 *
 * Wraps the shared {@see \SugarCraft\Core\I18n\T} registry with the
 * `'charts'` namespace baked in.
 *
 * Convention (sugar-charts-061): user-visible domain refusals
 * (InvalidArgumentException/RuntimeException raised for bad input) carry
 * `Lang::t(...)` messages so they translate; pure programming errors
 * (TypeErrors from signature violations, internal invariant belts such as
 * Graph's LogicException path) stay raw — they are never shown to end
 * users and must not gain a locale round-trip. Translated strings live in
 * {@see ../lang/en.php} (and any sibling `<locale>.php` files).
 *
 * Carved-out raw families (sugar-charts-STEP-135, SC-DD04 path (b)): a raw
 * English refusal may live in exactly one place — the roster in
 * tests/ThrowI18nTest.php, which scans every PHP file under src/ and fails
 * on a throw outside it as loudly as on a roster line that has gone stale.
 * Four families are adjudicated there; the reason each is allowed to stay
 * bare English is stated here, and the two documents are pinned to each
 * other by testEveryRosteredFamilyIsCarvedOutInTheLangConvention.
 *  - belt — the tick-ladder and cell-index arithmetic belts (Graph::niceNumbers,
 *    NiceScale::ceiling, the Foundation Buffer and GradientStore lookups). The
 *    sentence describes an impossibility inside the library's own scale
 *    machinery, so its payload is a domain boundary rather than UI copy.
 *  - private-guard — refusals raised by a private helper: assertLineStyle,
 *    parseSegmentValue, guardLabelFormat, assertFamily, assertRamp, direction,
 *    assertFits, rampSgr, ingest and the private constructors of LineChart and
 *    TreemapChart. The trace names a method no application can call, and the
 *    test re-checks that visibility, so widening one of these to public forces
 *    a fresh adjudication instead of a silent exception.
 *  - plot-family — the chart classes absorbed from sugar-dashboard, which still
 *    carries them as a twin copy. The CH-46 sweep routed this library's own
 *    top-level renderers and never reached the subtree; routing it is SC-DD04's
 *    path (a) — a 16-locale mint that has to move the twin in the same pass —
 *    so the family is frozen in the roster here rather than left to grow.
 *  - type-contract — signature refusals whose meaning rides on code vocabulary
 *    (the MarkLine class name, the SPL ValueError for a ring-buffer size): the
 *    pre-existing signature-violation clause, restated so a roster line in
 *    this family is not a guess about why it is bare.
 *
 * @extends BaseLang
 */
final class Lang extends BaseLang
{
    protected const NAMESPACE = 'charts';
    protected const DIR = __DIR__ . '/../lang';
}
