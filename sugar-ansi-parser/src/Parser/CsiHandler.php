<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Parser;

/**
 * Receives CSI (Control Sequence Introducer) dispatches from the parser.
 *
 * This interface is an intentional abstraction boundary — it decouples
 * the ANSI byte-stream parser from any specific terminal-state
 * representation. Implementations translate completed CSI sequences
 * into state mutations appropriate for their context.
 *
 * Geometry is NOT part of this contract: a sink that fronts a real cell
 * grid opts into {@see GridAwareCsiHandler} (finding sugar-ansi-parser-028),
 * so a pure colorizer never has to fabricate a row/column count to satisfy
 * the type.
 *
 * Loosely modeled on charmbracelet/x/vt's per-final single-value function
 * types — those are struct fields there, not interfaces (finding 004); the
 * typed-method interface shape is lib-original.
 */
interface CsiHandler
{
    /**
     * Print one character to the current cell.
     *
     * The unit is one complete UTF-8 codepoint (a full rune, up to four
     * bytes) — not a single byte and not a grapheme cluster.
     * {@see HandlerAdapter::printChar()} forwards runes collected by the
     * parser's Utf8 state (any lead byte >= 0xC2) alongside the 0x20-0x7E
     * range, so implementations must accept multi-byte text.
     */
    public function printable(string $rune): void;

    /**
     * Cursor Up — move cursor up $count rows.
     */
    public function cuu(int $count): void;

    /**
     * Cursor Down — move cursor down $count rows.
     */
    public function cud(int $count): void;

    /**
     * Cursor Forward — move cursor right $count columns.
     */
    public function cuf(int $count): void;

    /**
     * Cursor Back — move cursor left $count columns.
     */
    public function cub(int $count): void;

    /**
     * Cursor Position — move cursor to $row, $col (1-indexed).
     */
    public function cup(int $row, int $col): void;

    /**
     * HVP — Horizontal and Vertical Position. Move cursor to $row, $col
     * (1-indexed). Semantically identical to CUP; kept as a distinct method
     * because upstream treats CSI `f` and CSI `H` as separate control functions.
     */
    public function hvp(int $row, int $col): void;

    /**
     * Select Graphic Rendition — set text attributes from $params.
     *
     * The list is flattened: `:`-separated sub-parameters arrive as adjacent
     * entries. A handler that must tell `SGR 4 : 3` (curly underline) from
     * `SGR 4 ; 3` (underline + italic) opts into {@see SubparamsAwareHandler} and
     * reads the continuation flags the parser pushes in the same dispatch chain —
     * how sugar-vterm's renderer `CsiHandlerImpl` gets them (forwarded down by
     * `RendererHandler`). Alternatively a parser owner reads
     * {@see Parser::subparams()} after the dispatch or reconstitutes groups with
     * {@see Parser::groupSubparameters()}.
     *
     * @param list<int> $params  CSI parameter bytes; -1 means default.
     */
    public function sgr(array $params): void;

    /**
     * Erase Display — clear screen regions.
     *
     * @param int $mode  0=below, 1=above, 2=all, 3=scrollback
     */
    public function ed(int $mode): void;

    /**
     * Erase Line — clear line regions.
     *
     * @param int $mode  0=right, 1=left, 2=all
     */
    public function el(int $mode): void;

    /**
     * DECSET — DEC private mode set (prefix byte 0x3C-0x3F, e.g. '?').
     *
     * @param int        $mode  DEC mode number (e.g. 25 for cursor visible)
     * @param int        $prefix  private marker byte, 0 if none
     */
    public function decset(int $mode, int $prefix): void;

    /**
     * DECRST — DEC private mode reset.
     *
     * @param int        $mode  DEC mode number
     * @param int        $prefix  private marker byte, 0 if none
     */
    public function decrst(int $mode, int $prefix): void;

    /**
     * DECSTBM — set top and bottom scroll region margins.
     *
     * @param int $top    top margin row (1-indexed)
     * @param int $bottom bottom margin row (1-indexed)
     */
    public function decstbm(int $top, int $bottom): void;

    /**
     * TBC — tab clear.
     *
     * @param int $mode  0=clear at cursor, 3=clear all
     */
    public function tbc(int $mode): void;

    /**
     * CHT — Cursor Horizontal Tab. Moves the cursor forward $count tab stops.
     */
    public function cht(int $count = 1): void;

    /**
     * CBT — Cursor Backward Tab. Moves the cursor back $count tab stops.
     */
    public function cbt(int $count = 1): void;

    /**
     * CR — carriage return. Move the cursor to column 0 (row unchanged).
     *
     * Routed from the C0 control byte 0x0D, not from a CSI final.
     */
    public function cr(): void;

    /**
     * LF — line feed. Advance the cursor down one row, scrolling the
     * scroll region when already at the bottom margin.
     *
     * Routed from the C0 control byte 0x0A, not from a CSI final.
     */
    public function lf(): void;

    /**
     * SU — Scroll Up (CSI `S`). Scroll the scroll region up $count lines,
     * introducing blank lines at the bottom.
     */
    public function su(int $count = 1): void;

    /**
     * SD — Scroll Down (CSI `T`). Scroll the scroll region down $count
     * lines, introducing blank lines at the top.
     */
    public function sd(int $count = 1): void;

    /**
     * IL — Insert Line (CSI `L`). Insert $count blank lines at the cursor
     * row, shifting existing lines down within the scroll region.
     */
    public function il(int $count = 1): void;

    /**
     * DL — Delete Line (CSI `M`). Delete $count lines at the cursor row,
     * shifting lines below up within the scroll region.
     */
    public function dl(int $count = 1): void;

    /**
     * ICH — Insert Character (CSI `@`). Insert $count blank cells at the
     * cursor, shifting the rest of the line right.
     */
    public function ich(int $count = 1): void;

    /**
     * DCH — Delete Character (CSI `P`). Delete $count cells at the cursor,
     * shifting the rest of the line left.
     */
    public function dch(int $count = 1): void;

    /**
     * REP — Repeat (CSI `b`). Repeat the last printed graphic character
     * $count times.
     */
    public function rep(int $count = 1): void;

    /**
     * SCOSC — SCO Save Cursor (CSI `s`). Save the current cursor position.
     */
    public function scosc(): void;

    /**
     * SCORC — SCO Restore Cursor (CSI `u`). Restore the saved cursor position.
     */
    public function scorc(): void;
}
