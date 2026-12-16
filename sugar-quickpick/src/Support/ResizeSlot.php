<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick\Support;

/**
 * Shared resize-callback slot for one QuickPick clone family.
 *
 * QuickPick holds this by object handle, so a shallow `clone` shares exactly
 * one slot — the same move {@see WidthMemo} makes for the computed width, and
 * for the same reason: the thing it carries outlives any single instance.
 * Here the lifetime fact is the signal: SIGWINCH dispositions are
 * process-global and attachSigwinch() composes its handler ONCE. A per-
 * instance callback property would therefore freeze whichever instance was
 * live at attach — a host retargeting the callback through withOnResize()
 * afterwards kept firing the attach-time instance's callback, the -013
 * freeze. The slot lets the installed handler read the CURRENT callback on
 * every signal: retarget works after attach, and withOnResize(null) detaches
 * without touching the signal disposition.
 *
 * null is the detach value, so — unlike a cache — there is no "unset vs
 * explicitly-null" ambiguity to sentinel here.
 */
final class ResizeSlot
{
    /**
     * The callback currently receiving (cols, rows), or null when the family
     * is detached.
     *
     * @var \Closure(int $cols, int $rows): void|null
     */
    public ?\Closure $callback = null;
}
