<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Diff;

/**
 * Abstract base for all buffer-diff operations.
 *
 * Each op encodes one minimal terminal-state transition (move cursor,
 * set cell, erase run, repeat run, set style, set hyperlink).
 *
 * The operation map follows ratatui's Buffer::diff, rendered onto the
 * xterm control sequences for ECH / REP / CUP / SGR / OSC 8.
 *
 * ## Read-surface contract (HH07 / sugar-cellbuffer-009)
 *
 * Every concrete op exposes its payload through bare accessor methods —
 * `MoveCursorOp::col()/row()`, `SetCellOp::cells()/count()`,
 * `SetStyleOp::style()`, `SetHyperlinkOp::hyperlink()`,
 * `RepeatRunOp::rune()/count()/width()`, `EraseRunOp::count()` — the
 * canonical read surface per the house bare-accessor law. The
 * `public readonly` constructor properties stay published and byte-frozen
 * for hand-built op streams, but are `@deprecated` as a read surface:
 * cross-object reads in this package's own sources go through the
 * accessors only, while same-class `$this->prop` stays the storage idiom.
 *
 * `count()` carries one meaning across the family — how many units the op
 * touches — with one deliberate shape difference: on the run ops it
 * mirrors a stored `count` property, on `SetCellOp` it is DERIVED from the
 * cell list (`count($this->cells)`; there is no `count` property to
 * mirror). That is the resolved form of the count property-vs-method
 * collision: callers never branch on which shape a class uses.
 */
abstract class DiffOp
{
}
