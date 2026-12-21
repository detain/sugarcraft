<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Parser;

/**
 * Opt-in capability: a {@see CsiHandler} that fronts a real cell grid reports
 * its geometry, so parser-side legs that need it can ask (finding
 * sugar-ansi-parser-028).
 *
 * Before this interface the two geometry queries lived on {@see CsiHandler}
 * itself, which forced every sink — including pure colorizers and
 * transcribers that own no grid — to fabricate a row/column count just to
 * satisfy the type. The lib's own published double was the visible cost:
 * {@see \SugarCraft\AnsiParser\Support\RecordingCsiHandler} answered
 * `gridRows()`/`gridCols()` from hard-coded ctor defaults it never used.
 *
 * Only two legs in the ecosystem consume geometry: DECSTBM's no-bottom
 * default (resolved inside {@see HandlerAdapter::csiDispatch()} — a sink
 * that is not grid-aware gets the documented {@see HandlerAdapter::DEFAULT_GRID_ROWS}
 * instead of a query) and the SCO restore clamp, which lives on the sink
 * side in consumers that own a grid (sugar-vterm's renderer handler). A
 * sink with no grid therefore opts into nothing it has to fake.
 *
 * Like {@see BulkPrintHandler} and {@see SubparamsAwareHandler}, this is
 * deliberately a capability interface extending {@see CsiHandler} rather
 * than two more required methods on it: {@see HandlerAdapter} resolves it
 * once per dispatch via `instanceof`, and implementations outside this
 * repository that never learned it keep compiling — adding required methods
 * to `CsiHandler` would have been a load-time fatal for every existing
 * implementation, the same BC law the other two capabilities cite. Every
 * real grid-backed sink IS grid-aware (sugar-vterm's `CsiHandlerImpl` and
 * `RecordingCsiHandler` both implement this interface), so the branch is
 * behavior-preserving where it matters.
 *
 * Lib-original — charmbracelet/x/ansi has no geometry capability; upstream's
 * function-field handlers reach the terminal struct directly.
 */
interface GridAwareCsiHandler extends CsiHandler
{
    /**
     * Number of rows in the cell grid (used as bottom-margin default).
     */
    public function gridRows(): int;

    /**
     * Number of columns in the cell grid.
     */
    public function gridCols(): int;
}
