<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Support;

/**
 * Tests-only kill switch for the diff() unchanged-row prefilter (CB-17).
 *
 * The prefilter must be OUTPUT-NEUTRAL, and the equivalence pins prove it
 * by diffing the same frame pair twice — once with the row skip on, once
 * with it off — and comparing the op streams. That comparison needs a
 * switch, but the switch is not production API: the only legitimate state
 * in the field is ON, and a public Buffer::setRowPrefilterEnabled() bolted
 * a footgun onto the package's headline class (sugar-cellbuffer-024/030).
 * The toggle therefore lives here, @internal, and Buffer consults it at
 * its two read sites (the fromGrid() memo seed and the diff() row skip).
 *
 * @internal In-package seam for the diff-prefilter behavior pins only;
 *           zero production API surface.
 */
final class RowPrefilter
{
    /** Production default is ON. */
    private static bool $enabled = true;

    public static function setEnabled(bool $on): void
    {
        self::$enabled = $on;
    }

    public static function enabled(): bool
    {
        return self::$enabled;
    }
}
