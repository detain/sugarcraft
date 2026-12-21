<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Diff;

use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Style;
use SugarCraft\CellBuffer\Support\RepeatGate;
use SugarCraft\CellBuffer\Support\SgrEmitter;

/**
 * Encodes a list of DiffOp objects into a minimal ANSI byte stream.
 *
 * DiffEncoder maintains running state — cursor position and current
 * SGR style — across ops so that redundant sequences are omitted.
 * For example, if the previous op already positioned the cursor
 * at (5, 2), a MoveCursorOp for (5, 2) is a no-op and is skipped.
 *
 * ANSI sequences emitted (per xterm ctlseqs):
 *   - CUP  \x1b[row;colH  (cursor position, 1-based; every NON-EMPTY stream
 *                          OPENS with a home anchor \x1b[1;1H so a painted
 *                          frame never depends on where the terminal was
 *                          left — the same promise sugar-panels used to
 *                          patch in from outside. The one exception is the
 *                          empty op list: zero bytes, nothing to anchor
 *                          (MM03 / sugar-cellbuffer-002))
 *   - ECH  \x1b[N X        (erase N chars)
 *   - REP  \x1b[N b        (repeat preceding char N times — emitted only
 *                          when RepeatGate::worth() says it beats the
 *                          literal bytes, a byte-arithmetic rule chafa's
 *                          canvas printer follows too)
 *   - SGR  \x1b[...m      (style transitions)
 *   - OSC 8;id=<id>;<url>\x1b\\    (hyperlink open, id rides the params field)
 *   - OSC 8;;<url>\x1b\\           (hyperlink open, EMPTY params field — the
 *                          spec grammar is OSC 8 ; params ; URI, so the
 *                          id-less form keeps both semicolons; single-field
 *                          spellings land the URL in params and read as a
 *                          CLOSE to conforming decoders)
 *   - OSC 8;;\x1b\\        (hyperlink close)
 *   - trailing \x1b[0m    (conditional SGR reset closing the stream when the
 *                          frame ended styled — same contract as toAnsi())
 *
 * The operation map follows ratatui's Buffer::diff framing (as stated in
 * {@see DiffOp}'s note); rendering those transitions onto xterm control
 * sequences — CUP/ECH/REP/SGR/OSC 8 with the home-anchor prologue — is
 * this package's own synthesis, not an upstream mirror.
 */
final class DiffEncoder
{
    /** 1-based column for CUP. */
    private int $cursorCol = 1;

    /** 1-based row for CUP. */
    private int $cursorRow = 1;

    /** Currently active SGR style (null = reset/default). */
    private ?Style $currentStyle = null;

    /** Currently active hyperlink, tracked by VALUE (url+id) (null = none open). */
    private ?Hyperlink $currentLink = null;

    /** Last emitted rune (used to validate REP sequences). */
    private ?string $lastRune = null;

    /** Home anchor every encoded frame opens with (1-based CUP to (1,1)). */
    private const HOME_CUP = "\x1b[1;1H";

    /**
     * One-shot static entry: encode a whole op list in a single call without
     * minting an encoder at the call site (HH05 / sugar-cellbuffer-014).
     *
     * Four frame loops (sugar-charts, sugar-flexbox, sugar-overlay,
     * sugar-panels) hand-rolled `new DiffEncoder()` + encode() per frame
     * because that was the only public shape — but encode() resets all state
     * at entry, so the per-frame mint bought nothing a reused instance would
     * not already do. This entry collapses the pair into one call; it
     * delegates to the instance path, so its bytes are identical by
     * construction, pinned across the op battery in DiffEncoderTest.
     *
     * A session encoding many frames may still hold one instance and reuse
     * it ({@see self::encode()}); both shapes emit the same stream.
     *
     * @param list<DiffOp> $ops
     */
    public static function encodeAll(array $ops): string
    {
        return (new self())->encode($ops);
    }

    /**
     * Encode a list of DiffOps to a raw ANSI byte string.
     *
     * Every NON-EMPTY frame starts with a home CUP: consumers return
     * these bytes verbatim to a live terminal (sugar-overlay, sugar-
     * dashboard), and a frame whose first change is (0,0) used to carry no
     * positioning at all — mis-painting whole frames wherever the terminal
     * had been left. The logical cursor starts home, so the anchor costs one
     * 6-byte CUP and buys the self-contained contract the README promises.
     * The single exception is the empty op list (MM03 / sugar-cellbuffer-002):
     * a frame with nothing to paint encodes to `''`. The anchor exists to
     * place paint; emitting it with no paint behind it is a terminal write
     * that does nothing but move the cursor, and callers that skip empty
     * diffs (sugar-flexbox's `ops === []` guard) already read the empty list
     * as silence. A NON-EMPTY list whose every op no-ops still opens with
     * the anchor — emptiness is a property of the list, not of the output.
     *
     * @param list<DiffOp> $ops
     */
    public function encode(array $ops): string
    {
        // Reset all state at start of encode() so the instance is safe
        // to reuse across multiple diffs without stale cursor/style bleed.
        $this->cursorCol = 1;
        $this->cursorRow = 1;
        $this->currentStyle = null;
        $this->currentLink = null;
        $this->lastRune = null;

        // MM03: the empty list is the one stream that emits nothing. The
        // state reset above still runs, so a reused instance stays
        // home-consistent either way.
        if ($ops === []) {
            return '';
        }

        $out = self::HOME_CUP;

        foreach ($ops as $op) {
            $out .= $this->encodeOp($op);
        }

        // Close any open hyperlink + reset SGR.
        if ($this->currentLink !== null) {
            $out .= Hyperlink::CLOSE;
            $this->currentLink = null;
        }
        // The reset half of that promise is load-bearing: sugar-overlay and
        // sugar-dashboard return encode() output verbatim to a live terminal, so
        // a frame ending on a styled cell would leave the terminal styled
        // and every following UNSTYLED write (a clear, a space, the next
        // frame's blanks) inherits the ghost colour. Buffer::toAnsi() has
        // always closed its stream conditionally the same way — the two
        // emitters must agree on end-of-stream terminal state.
        if ($this->currentStyle !== null) {
            $out .= "\x1b[0m";
            $this->currentStyle = null;
        }

        return $out;
    }

    private function encodeOp(DiffOp $op): string
    {
        if ($op instanceof MoveCursorOp) {
            return $this->encodeMoveCursor($op);
        }
        if ($op instanceof SetCellOp) {
            return $this->encodeSetCells($op);
        }
        if ($op instanceof EraseRunOp) {
            return $this->encodeEraseRun($op);
        }
        if ($op instanceof RepeatRunOp) {
            return $this->encodeRepeatRun($op);
        }
        if ($op instanceof SetStyleOp) {
            return $this->encodeSetStyle($op);
        }
        if ($op instanceof SetHyperlinkOp) {
            return $this->encodeSetHyperlink($op);
        }

        // Unknown op subclasses must never vanish from the byte stream
        // silently: a seventh op type reaching an encoder that predates it
        // is a programmer error, refused loudly like every other bad data
        // path in this lib.
        throw new \InvalidArgumentException('Unencodable diff op ' . $op::class);
    }

    private function encodeMoveCursor(MoveCursorOp $op): string
    {
        // 1-based for CUP; negatives clamp to the grid edge (fail-soft render
        // path — applyDiff refuses negative coords fail-loud).
        $row = max(0, $op->row()) + 1;
        $col = max(0, $op->col()) + 1;

        if ($col === $this->cursorCol && $row === $this->cursorRow) {
            return ''; // Already there.
        }

        $this->cursorCol = $col;
        $this->cursorRow = $row;

        return "\x1b[{$row};{$col}H";
    }

    private function encodeSetCells(SetCellOp $op): string
    {
        $out = '';

        foreach ($op->cells() as $cell) {
            // Emit hyperlink open/close if the link VALUE (url+id) changed.
            $cellLink = $cell->link();
            if (!Hyperlink::valuesEqual($cellLink, $this->currentLink)) {
                if ($this->currentLink !== null) {
                    $out .= Hyperlink::CLOSE;
                    $this->currentLink = null;
                }
                if ($cellLink !== null) {
                    $out .= $this->openHyperlink($cellLink);
                    $this->currentLink = $cellLink;
                }
            }

            // Emit SGR transition if style changed (by value, not identity).
            if (!Style::valuesEqual($cell->style(), $this->currentStyle)) {
                $out .= $this->emitSgr($cell->style());
                $this->currentStyle = $cell->style();
            }

            // Write the rune.
            $out .= $cell->rune();
            $this->lastRune = $cell->rune();

            // Advance cursor.
            $this->cursorCol += $cell->width() > 0 ? $cell->width() : 1;
        }

        return $out;
    }

    /**
     * Precondition (same house law as {@see encodeRepeatRun()}'s glyph
     * caveat): ECH erases with the TERMINAL'S ACTIVE pen — the erased
     * columns take the current SGR background, they are not forced to the
     * default blank. Real {@see Buffer::diff()} output always settles the
     * pen to the default style before an EraseRunOp (blank runs are only
     * detected against default-style cells, and the pen transition riding
     * the preceding ops clears it), so the wire and the grid agree. A
     * HAND-BUILT stream that erases under an active pen diverges from the
     * model it claims to paint: {@see Buffer::applyDiff()} writes true
     * default blanks into the grid regardless of the pen, so the model
     * reads blank-by-value while the wire says "blank in the pen's
     * colour". The encoder deliberately does NOT inject a reset: that
     * would tax every real frame (the safe path) to cover a caller bug.
     * Byte-shape evidence: see the wire-shape pin in DiffEncoderTest
     * (documents, does not bless).
     */
    private function encodeEraseRun(EraseRunOp $op): string
    {
        if ($op->count() <= 0) {
            return '';
        }

        // ECH erases characters in-place; the logical cursor does NOT
        // advance (the cursor stays at the start of the erased region).
        return "\x1b[{$op->count()}X";
    }

    private function encodeRepeatRun(RepeatRunOp $op): string
    {
        if ($op->count() <= 0) {
            return '';
        }

        // REP repeats whatever glyph actually sits under the cursor. The
        // diff algorithm guarantees a SetCellOp is emitted before any
        // RepeatRunOp in the same diff, so $this->lastRune already matches
        // $op->rune() when REP is encountered. If a hand-built op stream
        // violates that invariant, this fallback only RELABELS lastRune for
        // downstream cursor bookkeeping — it does NOT write $op->rune(), so
        // the terminal would still repeat the preceding glyph. Defensive
        // only; correct diff output never reaches this branch.
        if ($op->rune() !== $this->lastRune) {
            $this->lastRune = $op->rune();
        }

        $this->cursorCol += $op->count() * ($op->width() > 0 ? $op->width() : 1);

        // Chafa gates REP on byte arithmetic too, and never
        // emits it unconditionally. Below the break-even the run is written
        // as literal repeats — same cells, same cursor advance, no escape.
        // The literal arm also happens to paint $op->rune() rather than the
        // stale preceding glyph, so on the (defensive, never-reached-by-real-
        // diffs) rune-mismatch shape it is strictly MORE faithful than REP.
        if (!RepeatGate::worth($op->count(), strlen($op->rune()))) {
            return str_repeat($op->rune(), $op->count());
        }

        return "\x1b[{$op->count()}b";
    }

    private function encodeSetStyle(SetStyleOp $op): string
    {
        // The same by-value transition guard the SetCellOp write path and
        // Buffer::diff() apply: a redundant SetStyleOp (hand-built streams
        // are the documented consumer shape) must not ship duplicate SGR
        // bytes. The SetStyleOp docblock always promised this skip; here it
        // is actually true.
        if (Style::valuesEqual($this->currentStyle, $op->style())) {
            return '';
        }

        $sgr = $this->emitSgr($op->style());
        $this->currentStyle = $op->style();

        return $sgr;
    }

    private function encodeSetHyperlink(SetHyperlinkOp $op): string
    {
        if ($op->hyperlink() === null) {
            if ($this->currentLink !== null) {
                $this->currentLink = null;
                return Hyperlink::CLOSE;
            }

            return '';
        }

        // Twin of the SetStyleOp redundant-skip: re-asserting the live link
        // by value (url+id, not identity) carries no transition, so it
        // emits nothing. Real Buffer::diff() never produces this shape — it
        // tracks pendingLink under the same valuesEqual law — only
        // hand-built op streams (the README-documented consumer path) do.
        if (Hyperlink::valuesEqual($this->currentLink, $op->hyperlink())) {
            return '';
        }

        $out = '';

        // Link switch: close the live link before opening the new one,
        // mirroring encodeSetCells(). Two bare OSC 8 opens back to back
        // leave the first link dangling on the wire.
        if ($this->currentLink !== null) {
            $out .= Hyperlink::CLOSE;
        }

        $this->currentLink = $op->hyperlink();

        return $out . $this->openHyperlink($op->hyperlink());
    }

    /**
     * OSC 8 open frame for a hyperlink — delegates to {@see Hyperlink::toAnsi()},
     * the single wire-format home shared with Buffer::toAnsi() so both paths
     * emit byte-identical opens (id as the spec's `id=` parameter, and the
     * empty-params double semicolon on the id-less form).
     */
    private function openHyperlink(Hyperlink $link): string
    {
        return $link->toAnsi();
    }

    /**
     * Emit SGR sequence for a style (or reset if null).
     */
    private function emitSgr(?Style $style): string
    {
        return SgrEmitter::emit($style);
    }
}
