<?php

declare(strict_types=1);

namespace SugarCraft\TreeList;

/**
 * Generates a per-line suffix string for list rendering.
 *
 * Dated no-direct-symbol note: the gutter vocabulary comes from
 * treilik/bubblelister (credited at README.md :593-595), but no one-to-one
 * Go interface symbol is claimed for this contract — the cite names the
 * design door, not a method (sugar-treelist-046).
 *
 * `initSuffixer()` is called once PER ITEM of a rendering pass (not once per
 * pass) to (re)initialise state and report the width reserved for suffixes;
 * `suffix()` is then called once per line of that item to produce the actual
 * suffix string. The reserved width is subtracted from the content budget on
 * every line. On lines where `suffix()` returns a non-empty string the
 * content is right-padded with spaces toward the suffix, so the marker lands
 * right-aligned at the reserved column; an empty return adds no padding.
 * A return wider than the reservation cannot overrun the viewport: the
 * Model clamps every assembled row to it (sugar-treelist-006) — the suffix
 * gives cells first, then the prefix, and only a spent gutter makes the
 * item content fall — so a hostile gutter degrades its own leg instead of
 * corrupting sibling panes of a multi-pane TUI.
 *
 * `suffix()` returns are swept to plain inline text by the Model before they
 * enter the row frame (control/ANSI bytes and zone sentinels stripped, line
 * breaks dropped), so an implementation can forge neither a frame nor a row —
 * emit visible text only and apply styling through the Model's style setters.
 * `initSuffixer()` instead receives the item's RAW value: sanitize before
 * echoing or logging it anywhere.
 *
 * Sink contract (2026-12-20, sugar-treelist-040): a render-time exception
 * escaping into the frame sink has its message painted as frame prose only
 * when this library authored that message — anything escaping an
 * implementation here is replaced by the neutral localized
 * `list.render_failed` sentence (and an `\Error`/`\TypeError` propagates to
 * the caller instead) — so text a user must read belongs in a return value or
 * in prose the host renders around the call, never in an exception message.
 */
interface Suffixer
{
    /**
     * Called once per item within a rendering pass to initialise state.
     *
     * The returned reservation must cover the widest cell count any
     * suffix() emission can carry; measure it with Width::string()
     * (\SugarCraft\Core\Util\Width — the same oracle the Model uses) when
     * the marker carries East-Asian-Ambiguous glyphs (• ★): they are 1 or 2
     * cells depending on host config, and a hand-typed constant desyncs from
     * the renderer on ambiguous-wide hosts. ✦ and ◉ are NOT ambiguous
     * (EAW=Neutral, 1 cell under this measure), but neutrality is no
     * width-proof either — the neutral ☰ costs 2 cells here. Measure
     * anything you are not certain of.
     *
     * @param \Stringable $value          The current item's value (raw, unsanitized — sanitize before echoing/logging)
     * @param int         $currentIndex   Index of the current item in the list
     * @param int         $cursorIndex    The currently selected item index
     * @param int         $lineOffset     Pass-through context value for relative markers; viewport tracking lives in the Model (cursorOffset/width/height), not here - the default hooks ignore it
     * @param int         $width          Viewport width in cells
     * @param int         $height         Viewport height in lines
     * @return int                         Width in cells consumed by the suffix
     */
    public function initSuffixer(
        \Stringable $value,
        int $currentIndex,
        int $cursorIndex,
        int $lineOffset,
        int $width,
        int $height,
    ): int;

    /**
     * Return the suffix string for a given line.
     *
     * The Model sweeps this return to plain inline text before it enters the
     * row frame; anything non-text (control bytes, ANSI, sentinels, breaks)
     * is removed, never rendered.
     *
     * @param int $currentLine  0-based line index within the current item
     * @param int $totalLines   Total number of lines this item spans
     */
    public function suffix(int $currentLine, int $totalLines): string;
}
