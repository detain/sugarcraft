<?php

declare(strict_types=1);

namespace SugarCraft\Flexbox\Support;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Sanitize;

/**
 * Single home for the two text legs every painted cell shares: the
 * data-origin sanitizer and the style wrapper (finding 029).
 *
 * FlexBox and Table each carried a byte-identical private copy of both, and
 * the ECMA-48/C1 explanation that justifies the full strip was maintained
 * twice — a wording fix to one copy silently orphaned the other. This is the
 * same hoist the SGR door already made: {@see Sgr} is "the single home of the
 * door that FlexItem, Column and Table each carried a private copy of", and
 * the consumers call in rather than re-state.
 *
 * The sweep's law, maintained here and nowhere else:
 *
 *  - Delegates to the canonical {@see Sanitize::untrusted()} — `Ansi::strip()`
 *    over the whole ECMA-48 family in BOTH 7-bit and 8-bit form
 *    (CSI/OSC/SGR + DCS/SOS/PM/APC payloads + lone C1 bytes, fail-closed on
 *    an unterminated sequence) followed by a C0-minus-{\t,\n,\r} + DEL sweep,
 *    valid UTF-8 (e.g. CJK `東京`) preserved.
 *  - A full strip — INCLUDING \x1b[...m SGR — is correct here, not
 *    over-aggressive, because the library adds its OWN styling DOWNSTREAM of
 *    this method: the render loops wrap the laid-out line (which already ran
 *    through here) in `applyStyle()`, and truncation/padding is ANSI-aware
 *    `Width::`. So a hostile or stale escape living in the raw value must
 *    never reach the terminal, while the cell's real colour is applied
 *    afterward and is untouched. The column title rides this same sweep at
 *    ingress, so a break-bearing title can never inflate the single header
 *    row into extra physical lines.
 *  - Control bytes must not survive into a cell: an embedded newline or tab
 *    forges extra physical lines/columns on the terminal that the cell grid
 *    never sees, desynchronising full-frame from delta paint for the rest of
 *    the session. Line breaking is the container's job; a cell contributes
 *    one visual line only. So after the strip the break table below folds
 *    CRLF/LF/TAB to a space and drops a lone CR — the exact truth
 *    ReadmeTruthPinsTest pins per control byte.
 *  - The pre-hardening hand-rolled regexes this replaces were \x1b-only:
 *    blind to 8-bit C1 (`\x9b` CSI → cursor-move / sixel / title-set without
 *    ever using \x1b) and they leaked unterminated DCS/APC payload text.
 *
 * Byte identity with the two deleted private copies IS the acceptance
 * contract — tests/Support/CellTextTest.php pins this door against the
 * inline legacy pairing over the adversarial corpus, both polarities, the
 * way CellPadTest pins fit+pad (finding-040).
 */
final class CellText
{
    private function __construct()
    {
    }

    /**
     * Neutralize data-origin content before it reaches the terminal.
     *
     * The class docblock is the single home of the ECMA-48/C1 law this
     * enforces; change the sweep's meaning there, never at a caller.
     */
    public static function sanitize(string $s): string
    {
        return \str_replace(
            ["\r\n", "\n", "\t", "\r"],
            [' ', ' ', ' ', ''],
            Sanitize::untrusted($s),
        );
    }

    /**
     * Wrap a laid-out line in `CSI <style> m … reset`.
     *
     * $style is a bare SGR parameter string that already passed the
     * {@see Sgr} door; '' — the door's cleared-style spelling — wraps
     * nothing, so callers may hand the stored style straight in.
     */
    public static function applyStyle(string $s, string $style): string
    {
        if ($style === '') {
            return $s;
        }

        return Ansi::CSI . $style . 'm' . $s . Ansi::reset();
    }
}
