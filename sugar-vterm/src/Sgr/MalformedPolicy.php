<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Sgr;

/**
 * What the SGR walk does with a malformed top-level slot — an omitted or
 * empty parameter (`CSI 1;;4m`, flattened to `[1, -1, 4]`).
 *
 * Two real-world consumers of this pen disagree, so the choice is a named
 * policy instead of a silent default swap:
 *
 * - {@see MalformedPolicy::RepaintDefaults()} is vterm's long-standing
 *   behavior: the empty slot resolves to parameter 0 and resets the pen,
 *   matching how a stray `CSI m` repaints. Existing consumers (candy-top,
 *   the sugar-dashboard legs) get byte-identical pens — this is the default.
 * - {@see MalformedPolicy::KeepPrevious()} is candy-codeshot's behavior:
 *   its SgrStateHandler keeps the previous style when a group is
 *   unresolvable, because changing it "would repaint malformed input"
 *   (candy-codeshot/src/SgrStateHandler.php docblock, historic divergence
 *   note). Under this policy a malformed top-level slot is CONSUMED and the
 *   pen rides unchanged.
 *
 * Scope notes (pinned by {@see \SugarCraft\Vterm\Tests\SgrMalformedPolicyTest}):
 * - Only TOP-LEVEL slots are governed. An empty slot INSIDE a colon group
 *   (`4:3` colour space omitted, `58:2::R:G:B`) is a sub-parameter the group
 *   decoders already handle; it never reaches this switch.
 * - `CSI m` with no parameters at all still means SGR 0 under BOTH
 *   policies — the empty-list default is the well-formed zero, not
 *   malformed input, and codeshot's walk defaults it identically.
 * - The policy only changes which pen rides forward; slot CONSUMPTION is
 *   the same one slot either way, so parser-side accounting
 *   ({@see \SugarCraft\Vterm\Parser\CsiHandlerImpl}) is unaffected.
 */
enum MalformedPolicy
{
    /** Resolve the malformed top-level slot to SGR 0 — reset the pen (vterm default). */
    case RepaintDefaults;

    /** Ignore the malformed top-level slot — keep the previous pen (codeshot parity). */
    case KeepPrevious;
}
