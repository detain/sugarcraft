<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Mode;

/**
 * The DECSCO save/restore bracket for the alternate screen buffer.
 *
 * A consumer that must guard a foreign byte stream hands the terminal a
 * save-state sequence on entry and the matching restore sequence on exit:
 * CSI ? 1049 s (SCO, save DEC private mode settings - the DEC 1049 family's
 * save half, complementary to the DECSET 1049 h/l swap) and CSI ? 1049 u
 * (restore them). The restored-state bracket appends cursor-show (DECTCEM 25 h)
 * and SGR reset so a stream that was interrupted mid-attribute hands back a
 * clean prompt; {@see self::RESTORE_GUARD} fixes that order.
 *
 * This catalog is the library's only emit-side surface. The screen-state
 * machinery here (Mode plus the handlers) stays state-only - it records the
 * mode and emits nothing for it - because an application guard bracket is
 * alt-screen semantics the library owns, while the renderer must keep working
 * over byte streams that were captured, not written. Parsing and modelling
 * the s/u forms are deliberately NOT claimed here: the parser treats an
 * UNMARKED CSI s/u as the DECSC/DECRC cursor aliases, routes the private
 * marker (the s/u forms cataloged here) to a documented no-op, and ignores
 * the u form so a kitty query cannot corrupt state - see
 * tests/Handler/CsiSaveRestorePrivateMarkerTest.php. Only the emit side lands
 * in this step, and swap-aware rendering is not part of it either: the light
 * renderer's alt-screen parity stubs keep throwing by design. The DECSET
 * enter/leave forms (1049 h/l) are orchestrated in sugar-core's Ansi::
 * altScreenEnter()/altScreenLeave(); these s/u constants complete the
 * alt-screen story at the sequence-catalog level.
 */
final class AltScreen
{
    /** CSI Ps ? 1049 s - SCO: save DEC private mode settings (DEC 1049 family). */
    public const string SAVE = "\x1b[?1049s";

    /** CSI Ps ? 1049 u - SCO: restore DEC private mode settings (DEC 1049 family). */
    public const string RESTORE = "\x1b[?1049u";

    /** DECTCEM CSI ? 25 h - show the cursor (a guarded stream may have hidden it). */
    public const string CURSOR_SHOW = "\x1b[?25h";

    /** SGR reset CSI 0 m - every rendition attribute back to default. */
    public const string SGR_RESET = "\x1b[0m";

    /**
     * The full exit bracket: restore the saved mode settings, show the
     * cursor, then reset every SGR attribute - in that order.
     */
    public const string RESTORE_GUARD = self::RESTORE . self::CURSOR_SHOW . self::SGR_RESET;

    private function __construct()
    {
    }
}
