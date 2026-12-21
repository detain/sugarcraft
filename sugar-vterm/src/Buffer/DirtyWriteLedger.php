<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Buffer;

/**
 * Process-wide dirty-box extension census.
 *
 * @internal Test-only structural pin for the bulk-erase guard (VT-PERF-003,
 * sugar-vterm-STEP-30). A rectangle erase must extend the dirty box ONCE via
 * {@see Buffer::fillRect()}, not once per cell via {@see Buffer::put()} — and
 * the only way to assert "once" rather than "fast" is to count the extensions.
 * Bumped from Buffer's three dirty-box sites (put, fillRect, markRowsDirty);
 * resize()/clear() mint fresh boxes and are not extensions. Not part of the
 * public API: nothing outside the allocation tests reads or resets it — see
 * the {@see Buffer::dirtyWriteCount()} accessors, mirroring
 * {@see \SugarCraft\Vterm\Sgr\SgrConstructionLedger}.
 */
final class DirtyWriteLedger
{
    public static int $count = 0;
}
