<?php

declare(strict_types=1);

namespace SugarCraft\Flexbox\Table;

use SugarCraft\Flexbox\Lang;
use SugarCraft\Flexbox\Support\CellText;
use SugarCraft\Flexbox\Support\Sgr;
use SugarCraft\Core\Util\Width;

/**
 * Sortable, filterable data table renderer.
 *
 * Renders a list of rows (each row is a list of string values) into a
 * formatted table with column headers, alignment, sorting, and filtering.
 *
 * Design antecedent: 76creates/stickers Table (PHP).
 *
 * @see https://github.com/76creates/stickers
 *
 * NOTE: Diff-based emission has moved to TableRenderer. Call TableRenderer::render()
 * for bandwidth-efficient delta output. Table::render() always returns the full frame.
 *
 * Construction: `Table::new()` is the house shape. The public constructor
 * stays available until 2.0.0, when `new()` becomes the only door (FBX-24
 * note — not enforced yet).
 */
final class Table
{
    /** @var list<Column> */
    private array $columns = [];

    /**
     * Canonical, unfiltered, original-insertion-order rows.
     * Source of truth — only mutated by addRow().
     *
     * @var list<list<string>>
     */
    private array $allRows = [];

    /**
     * Visible row view: $allRows with the current sort + filter applied.
     * Rebuilt by rebuildView() whenever sort or filter state changes.
     *
     * @var list<list<string>>
     */
    private array $rows = [];

    private int $sortColIndex = -1;
    private bool $sortAscending = true;
    private string $filterText = '';
    private int $cursorRow = 0;

    /**
     * Content of the row the cursor sat on when the last sort/filter
     * writer fired. rebuildView() resolves it to the matching index in
     * the new settled view — the selection travels with its row through
     * a re-sort or refilter (first occurrence when equal rows exist:
     * the view cannot tell them apart any more than the screen can).
     * Null means "nothing to follow": the cursor addressed no visible
     * row at capture time and simply keeps its index.
     */
    private ?array $cursorAnchor = null;

    /**
     * @var array<int, list<string>>|null UTF-8 fold of every cell, keyed
     *      by allRows index; see foldedRow() for the invalidation law.
     */
    private ?array $foldedCells = null;

    /**
     * Memo identity (active column | authored-secondary signature) and the
     * derived sort-key vectors for the first $keyVecRows canonical rows;
     * see settledOrder() for the reuse law (sugar-flexbox-008).
     *
     * @var array<int, array{digit: ?string, num: ?float, fold: string}>
     */
    private string $keyVecKey = '';
    private array $keyVec = [];
    /** @var array<int, array<int, array{digit: ?string, num: ?float, fold: string}>> secondary column => row index => key */
    private array $secKeyVecs = [];
    private int $keyVecRows = 0;

    /**
     * allRows indices in settled sort order, carried across settles under
     * $permKey (sort state) for $permRows rows — the append path extends it
     * by binary insertion instead of re-running the decorate-sort
     * (sugar-flexbox-003). The carry runs only while every column feeding
     * the comparator stays single-lane ($keyLaneMask / $secKeyLaneMasks);
     * see settledOrder() for the homogeneity gate (sugar-flexbox-STEP-02).
     *
     * @var list<int>|null
     */
    private ?array $perm = null;
    private string $permKey = '';
    private int $permRows = 0;

    /**
     * Comparator lane classes — the three arms of compareSortKeys().
     * Each arm is a total preorder on its own; the union is not:
     * '2' < '10' (digit arm) < '1a' (fold arm) < '2' (fold arm) is a
     * strict cycle, so a permutation carried over a cross-lane column
     * sorts differently depending on the settle HISTORY it was fed in.
     */
    private const LANE_DIGIT   = 1; // ctype_digit cells — exact decimal arm
    private const LANE_NUMERIC = 2; // is_numeric, not digit-only — float arm
    private const LANE_TEXT    = 4; // everything else — folded strcmp arm

    /**
     * Bitmask of the lane classes seen so far in the primary sort column
     * (and, per column, in the authored secondaries), extended one OR per
     * appended key — O(1) per settle row. A single set bit means the
     * column is homogeneous and the permutation carry is sound; more
     * than one class is sticky until the next re-key on sort-state
     * change (allRows is append-only, classes can only be added).
     */
    private int $keyLaneMask = 0;
    /** @var array<int, int> secondary column index => lane-class bitmask */
    private array $secKeyLaneMasks = [];

    /** Style for cursor row (ANSI string). */
    private string $cursorStyle = '';

    /** Non-colour focus marker prepended to the cursor row's first cell. */
    private string $cursorMarker = '';

    /**
     * No-match row text (FBX-41). Null — the stored default — renders the
     * library's own i18n copy through Lang::t(); '' is the explicit
     * opt-out and keeps the historical bare header+ruler frame.
     */
    private ?string $emptyText = null;

    /** Style for header row (ANSI string). */
    private string $headerStyle = '';

    /** Separator string between cells. */
    private string $separator = ' │ ';

    /** Ruler fill/joint runes (FBX-42) — themable like the separator, default unicode exactly as shipped. */
    private string $rulerFill = '─';
    private string $rulerJointChar = '┬';

    /** Sort arrow runes (FBX-S29) — themable like the ruler runes, default unicode exactly as shipped. */
    private string $sortArrowAsc = '▲';
    private string $sortArrowDesc = '▼';

    /**
     * Cell budget the terminal-fit door paints inside (sugar-flexbox-011).
     * Null — the default — leaves the authored layout untouched, so every
     * frame a table ever rendered is byte-identical while the door is off.
     */
    private ?int $maxWidth = null;

    /**
     * Memoized painted layout: [key, painted columns], the key folding
     * layoutVersion and the armed budget. paintCols() owns the law.
     *
     * @var array{0: string, 1: array<int, array{col: Column, w: int}>}|null
     */
    private ?array $fitMemo = null;

    /**
     * The visible $rows view is derived state; these two fields make it
     * LAZY so N appends do not cost N sorts (m5). Reads go through
     * ensureView().
     */
    private bool $viewDirty = false;

    /**
     * Paint window: view rows below $visibleFrom or at/above $visibleTo
     * are never emitted (header and ruler always paint). Data semantics
     * are untouched — rowCount(), rawCurrentRow() and the cursor index all
     * address the FULL settled view. Default (0, null) renders everything.
     */
    private int $visibleFrom = 0;
    private ?int $visibleTo = null;

    /**
     * Per-render row-line memo: view index => [(version key), (line)].
     * A cursor move re-renders ONLY the two cursor rows; every other row
     * is served from here. Rows carrying the cursor are never stored —
     * their marker and style are cursor-dependent, so the cache could
     * poison the frame after the cursor moves on. Keys carry both
     * versions: $rowsVersion moves whenever rebuildView() settles new
     * content (append/sort/filter), $layoutVersion whenever column or
     * separator changes alter every row's shape.
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private array $rowMemo = [];

    private int $rowsVersion = 0;
    private int $layoutVersion = 0;

    /**
     * Random instance-family token (lazily minted by frameKey). Clones —
     * every with*() mutation — share it; independently built tables do not.
     * Version counters alone cannot separate two tables built from scratch
     * with equal shapes but different column styles, and a frame key must
     * not alias those (finding 007).
     */
    private string $lineage = '';

    public static function new(): self
    {
        return new self();
    }

    /**
     * Returns a new Table with $col appended; receiver unchanged.
     */
    public function withColumn(Column $col): self
    {
        // Every row gains a cell: the line memo is about the old shape.
        return $this->mutate([
            'columns' => [...$this->columns, $col],
            'layoutVersion' => $this->layoutVersion + 1,
        ]);
    }

    /**
     * @deprecated Renamed to {@see self::withColumn()} for the fluent house
     *             vocabulary; returns a new Table, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function addColumn(Column $col): self { return $this->withColumn($col); }

    /**
     * Bulk door: append every Column of $columns in ONE merged spread.
     *
     * Chained withColumn() copies the whole column list once per call —
     * O(n²) list copies to build n columns. This door takes the set
     * in a single spread, and the layout version still moves ONCE: every
     * row's shape changes whether the list grew by one column or by ten.
     *
     * Per-item validation is not relaxed: a non-Column element refuses
     * at the door, naming its index.
     *
     * The name matches sibling sugar-table's withColumns(); the verb
     * follows this class's singular withColumn() — it APPENDS to the
     * authored set, it does not replace it (sugar-flexbox-010).
     *
     * @param array<array-key, Column> $columns
     */
    public function withColumns(array $columns): self
    {
        $appended = [];
        foreach ($columns as $i => $col) {
            if (!$col instanceof Column) {
                throw new \InvalidArgumentException(
                    "Column at withColumns()[{$i}] must be a Column; " . \get_debug_type($col) . ' given.'
                );
            }
            $appended[] = $col;
        }

        if ($appended === []) {
            return $this->mutate();
        }

        // Every row gains a cell: the line memo is about the old shape.
        return $this->mutate([
            'columns' => [...$this->columns, ...$appended],
            'layoutVersion' => $this->layoutVersion + 1,
        ]);
    }

    /**
     * Returns a new Table with one more row (values are matched to
     * columns by index).
     *
     * Values must be strings or scalars convertible to one (null, bool,
     * int, float, or an object with __toString); arrays, resources and
     * objects without __toString throw, naming the column index — a
     * silent 'Array' string used to poison cells and trip failOnWarning
     * through strval()'s notice path, and strval() on a resource would
     * have stored 'Resource id #N' as a cell.
     *
     * More values than columns throws, naming both counts — surplus
     * cells never render but still feed sorting and filtering. Fewer
     * values than columns is legal: the trailing cells stay empty.
     *
     * Appending does NOT reset the cursor (the view rebuild did): a
     * streaming feed keeps its selection. Sort and filter changes still
     * reset it.
     *
     * @param array<array-key, string|int|float|bool|null|object> $values
     */
    public function withRow(array $values): self
    {
        $row = $this->coercedRow($values, 'withRow()');

        // The fold cache is index-addressed over allRows and allRows is
        // append-only: an existing index can never change meaning, so an
        // append PRESERVES the fold (sugar-flexbox-003 — nulling it here
        // charged a cold re-normalisation of the whole table to every
        // settle of a streaming feed). The dependency is still stated: a
        // future row REWRITE must drop the cache at this door.
        return $this->mutate([
            'allRows' => [...$this->allRows, $row],
            'viewDirty' => true,
        ]);
    }

    /**
     * @deprecated Renamed to {@see self::withRow()} for the fluent house
     *             vocabulary; returns a new Table, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function addRow(array $values): self { return $this->withRow($values); }

    /**
     * Bulk door: append every row of $rows in ONE merged spread.
     *
     * Loading a 1k-row dataset through chained withRow() copies the whole
     * row list once per call (O(n²) spreads); this door takes the set
     * in a single spread and rides the same fold-cache-preserving append
     * path as the singular door: allRows stays append-only, so the UTF-8
     * fold and the carried permutation survive, and the derived view
     * settles ONCE on first read instead of once per appended row
     * (sugar-flexbox-010, on the caches sugar-flexbox-003/STEP-02 built).
     *
     * Per-item validation is not relaxed: every element must be an array
     * of values, and every value rides the singular door's checks —
     * arrays, resources and objects without __toString refuse at the
     * door, naming the row and column that carried the bad element.
     *
     * The name matches sibling sugar-table's withRows(); the verb follows
     * this class's singular withRow() — it APPENDS, it does not replace
     * the stored rows. A replacement would be a row REWRITE and must drop
     * the fold cache at its own door; see foldedRow().
     *
     * @param array<array-key, array<array-key, string|int|float|bool|null|object>> $rows
     */
    public function withRows(array $rows): self
    {
        $appended = [];
        foreach ($rows as $i => $row) {
            if (!\is_array($row)) {
                throw new \InvalidArgumentException(
                    "Row at withRows()[{$i}] must be an array of values; " . \get_debug_type($row) . ' given.'
                );
            }
            $at = "withRows()[{$i}]";
            $appended[] = $this->coercedRow($row, $at, "{$at}: ");
        }

        if ($appended === []) {
            return $this->mutate();
        }

        return $this->mutate([
            'allRows' => [...$this->allRows, ...$appended],
            'viewDirty' => true,
        ]);
    }

    /**
     * Sort rows by column index.
     *
     * The index must address a real column: silently sorting NOTHING for
     * an out-of-range index used to leave callers believing a sort had
     * happened. The selection FOLLOWS the row it stood on: the cursor's
     * row is matched by its stored cell values in the re-sorted view, so
     * re-sorting a list keeps the highlighted record highlighted (rows
     * with identical cells resolve to the first survivor).
     *
     * Comparison semantics: when BOTH cells are numeric they compare as
     * numbers (2 sorts before 100 — and ONLY then: '9' precedes '10'
     * silently, a mixed numeric/text column sorts as text); otherwise
     * they compare as Unicode case-folded strings (full folding via
     * mbstring, plus accent folding when ext-intl is loaded), so 'a'
     * precedes 'B' and 'Ärger' sorts with the A's — the binary strcmp
     * order ('B' first, every accented word last) would read as a bug
     * to every human looking at a sorted name column in a 12-locale
     * ecosystem.
     *
     * A primary-key tie falls through to the columns authored through
     * Column::sorted(), walked in priority order (1 first; 0 consulted
     * last, in column order), each with its own direction — clicking
     * never rewrites those declarations (FBX-37).
     */
    public function withSort(int $colIndex, bool $ascending = true): self
    {
        if ($colIndex < 0 || $colIndex >= \count($this->columns)) {
            $n = \count($this->columns);
            throw new \InvalidArgumentException(
                "Sort column index {$colIndex} is out of range for a table with {$n} column(s)."
            );
        }
        $this->ensureView();
        $clone = $this->mutate();
        $clone->followSelection();
        $clone->sortColIndex = $colIndex;
        $clone->sortAscending = $ascending;
        $clone->viewDirty = true;
        return $clone;
    }

    /**
     * @deprecated Renamed to {@see self::withSort()} for the fluent house
     *             vocabulary; returns a new Table, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function sortBy(int $colIndex, bool $ascending = true): self { return $this->withSort($colIndex, $ascending); }

    /**
     * Toggle sort direction on column, or start ascending if different column.
     *
     * Delegates to withSort(), so the range guard and the
     * selection-follows-its-row law apply here too.
     */
    public function sortByNext(int $colIndex): self
    {
        if ($this->sortColIndex === $colIndex) {
            $clone = $this->withSort($colIndex, !$this->sortAscending);
        } else {
            $clone = $this->withSort($colIndex, true);
        }
        return $clone;
    }

    /**
     * Filter rows by text (Unicode case-folded substring match:
     * 'ärger' finds 'Ärger' and 'strasse' finds 'Straße'; full accent
     * folding too when ext-intl is loaded).
     *
     * Matching runs against the stored raw cell strings, exactly as sort
     * ordering does; the render-time sanitize pass never widens what can
     * match. A value that must only match its cleaned form should be
     * sanitized by the caller before being stored.
     *
     * The selection follows its row: a row that survives the narrowed
     * set keeps the cursor (at its new index), and only a cursor whose
     * row got filtered away falls back to 0 — an index left alone would
     * silently address a different record.
     */
    public function withFilter(string $text): self
    {
        $this->ensureView();
        $clone = $this->mutate();
        $clone->followSelection();
        $clone->filterText = $text;
        $clone->viewDirty  = true;
        return $clone;
    }

    /**
     * @deprecated Renamed to {@see self::withFilter()} for the fluent house
     *             vocabulary; returns a new Table, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function filter(string $text): self { return $this->withFilter($text); }

    public function clearFilter(): self
    {
        return $this->withFilter('');
    }

    /**
     * Move the cursor to $rowIndex of the materialized view.
     *
     * The view is settled FIRST (a pending sort or filter is applied),
     * then the index must address a visible row: out-of-range refuses
     * with the row count it checked, and a view that settled to nothing
     * refuses by saying it is empty — 'indexes run 0..0' contradicts
     * itself. Silent acceptance used to let a
     * typo'd index park the selection on nothing — rawCurrentRow() answered
     * null and every keyboard interaction looked broken with no error
     * to point at. The one legal null-answer state is an empty view
     * holding the default index 0; cursor() names it.
     */
    public function withCursor(int $rowIndex): self
    {
        $this->ensureView();
        $visible = \count($this->rows);
        if ($visible === 0) {
            throw new \InvalidArgumentException(
                "Cursor row {$rowIndex} is out of range: the settled view is empty — there is no row to address."
            );
        }
        if ($rowIndex < 0 || $rowIndex >= $visible) {
            throw new \InvalidArgumentException(
                "Cursor row {$rowIndex} is out of range for a settled view of {$visible} row(s); indexes run 0.." . ($visible - 1) . '.'
            );
        }
        return $this->mutate(['cursorRow' => $rowIndex]);
    }

    /**
     * @deprecated Renamed to {@see self::withCursor()} for the fluent house
     *             vocabulary; returns a new Table, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setCursor(int $rowIndex): self { return $this->withCursor($rowIndex); }

    /**
     * SGR style painted over the cursor row. The semicolon form passes
     * through byte-identical; the colon sub-param form canonicalizes at
     * the shared Sgr door (colorspace id dropped). '' or null clears the
     * style — null is coerced to '' at this door — so a host can drop a
     * previously set cursor style without naming the empty string.
     */
    public function withCursorStyle(?string $ansiStyle): self
    {
        return $this->mutate(['cursorStyle' => Sgr::normalize($ansiStyle, 'Table cursor style') ?? '']);
    }

    /**
     * Non-colour focus marker prepended to the cursor row's first cell.
     *
     * Colour-only focus is invisible on monochrome terminals, to colour-blind
     * users and under NO_COLOR hosts (finding-023). The prefix rides INSIDE
     * the first column's allocated width — mirroring the header's ▲/▼ sort
     * arrow precedent — so frame dimensions never move; a value wider than
     * the remaining space truncates on the focused row only. The string is
     * sanitized at ingress like the separator. Default '' renders exactly
     * the bytes it always did.
     *
     * Accessibility pairing (FBX-09): the marker is a GLYPH change — a
     * screen reader announces neither colour nor shape, so pair the cue
     * with a spoken one by reading cursor()/currentRow() on every move.
     * The prefix is free text: carry a localized label ('  › ',
     * '  ➜ ', a translated word) through the app's i18n layer instead
     * of hard-coding a symbol that assumes what the glyph means.
     */
    public function withCursorMarker(string $prefix): self
    {
        return $this->mutate(['cursorMarker' => \SugarCraft\Core\Util\Sanitize::untrusted($prefix)]);
    }

    /**
     * SGR style painted over the header titles. The semicolon form passes
     * through byte-identical; the colon sub-param form canonicalizes at
     * the shared Sgr door (colorspace id dropped). '' or null clears the
     * style — null is coerced to '' at this door.
     */
    public function withHeaderStyle(?string $ansiStyle): self
    {
        return $this->mutate(['headerStyle' => Sgr::normalize($ansiStyle, 'Table header style') ?? '']);
    }

    /**
     * Set the cell separator. The string is rendered raw between every
     * pair of cells, so it is sanitized at ingress exactly like data
     * cells: control sequences cannot ride the separator into the
     * terminal (ruler jointing then measures the sanitized display
     * width).
     */
    public function withSeparator(string $s): self
    {
        // The joint rides inside every data row: retire the memo's keys.
        return $this->mutate([
            'separator' => \SugarCraft\Core\Util\Sanitize::untrusted($s),
            'layoutVersion' => $this->layoutVersion + 1,
        ]);
    }

    /**
     * Theme the ruler's two runes: the horizontal fill and the column
     * joint (default '─' / '┬', byte-identical to every frame ever
     * rendered). ASCII-themed tables mixed unicode rulers under ASCII
     * separators until the ruler characters rode the same ingress as
     * the separator: sanitized, and STRICTLY one cell — a multi-cell
     * or zero-cell rune would desync the ruler line from the header
     * width arithmetic that FBX-16/FBX-34 welded together, so the door
     * refuses anything but a single-cell grapheme, loudly and by name.
     */
    public function withRulerChars(string $fill, string $joint): self
    {
        $cleanFill   = self::assertSingleCellRune($fill, 'ruler fill');
        $cleanJoint  = self::assertSingleCellRune($joint, 'ruler joint');
        return $this->mutate([
            'rulerFill' => $cleanFill,
            'rulerJointChar' => $cleanJoint,
            'layoutVersion' => $this->layoutVersion + 1,
        ]);
    }

    /**
     * Theme the two sort-arrow runes: the ascending and descending glyphs
     * prepended to a sorted column's title (default '▲' / '▼',
     * byte-identical to every frame ever rendered). An ASCII-themed table
     * kept smuggling unicode arrows into the header after the ruler and
     * the separator went ASCII, so the arrows ride the same ingress as the
     * ruler runes: sanitized, and STRICTLY one cell — the arrow is
     * prepended before the title is truncated, so an off-by-one arrow
     * desyncs the header width arithmetic exactly the way a bad ruler rune
     * desyncs the ruler line, and the door refuses by name.
     */
    public function withSortArrows(string $asc, string $desc): self
    {
        $cleanAsc   = self::assertSingleCellRune($asc, 'ascending sort arrow');
        $cleanDesc  = self::assertSingleCellRune($desc, 'descending sort arrow');
        return $this->mutate([
            'sortArrowAsc' => $cleanAsc,
            'sortArrowDesc' => $cleanDesc,
            'layoutVersion' => $this->layoutVersion + 1,
        ]);
    }

    private static function assertSingleCellRune(string $rune, string $what): string
    {
        $clean = \SugarCraft\Core\Util\Sanitize::untrusted($rune);
        if (\SugarCraft\Core\Util\Width::string($clean) !== 1) {
            $cells = \SugarCraft\Core\Util\Width::string($clean);
            throw new \InvalidArgumentException(
                "The {$what} must measure exactly one terminal cell; received a string measuring {$cells} cells. An off-by-one rune desyncs every frame's width arithmetic."
            );
        }
        return $clean;
    }

    /**
     * Paint a spanning row when a filter ate every row (FBX-41).
     *
     * The row appears ONLY in the 'no match' state — data exists
     * (totalRowCount() > 0) but the settled view is empty. The 'no
     * data' case (nothing was ever added) deliberately stays bare: the
     * app owns its own empty canvas, and the library guessing here
     * would move bytes on first paint of an empty table.
     *
     * The no-match state needs no opt-in: by default (a null field) the
     * line carries the library's own neutral copy, resolved through
     * Lang::t() so a host or a locale can reword it without touching the
     * builder. Pass '' to switch the row off and get the bare
     * header+ruler frame back, null to return to the default copy; a
     * supplied string is sanitized at ingress like the cursor marker and
     * may be any Lang::t()-produced copy the app maintains.
     */
    public function withEmptyText(?string $text): self
    {
        return $this->mutate(['emptyText' => $text === null
            ? null
            : \SugarCraft\Core\Util\Sanitize::untrusted($text)]);
    }

    /**
     * Paint only the view rows in [$from, $to) (open-ended when $to is
     * null). This is the virtualization door for large tables: a 24-line
     * viewport never renders the cells of 20k rows, only its window.
     *
     * Header and ruler always paint; the cursor is unaffected in the data
     * sense — rawCurrentRow() and rowCount() still address the FULL view, so
     * a windowed frame is byte-identical to the slice of a full frame at
     * the same indices (pinned in TableTest). Out-of-range $to simply
     * renders fewer rows; $from < 0 or a closed range that does not
     * advance throws at this door (house fail-fast).
     */
    public function withVisibleRange(int $from, ?int $to = null): self
    {
        if ($from < 0) {
            throw new \InvalidArgumentException(
                "Visible range start must be >= 0; got {$from}."
            );
        }
        if ($to !== null && $to <= $from) {
            throw new \InvalidArgumentException(
                "Visible range end {$to} must be greater than its start {$from} (or null for open-ended)."
            );
        }
        return $this->mutate(['visibleFrom' => $from, 'visibleTo' => $to]);
    }

    /**
     * Paint the frame inside a terminal-fit budget of $cells columns-wide.
     *
     * The hazard this door closes: a table wider than the terminal used to
     * be emitted as measured, and a console SOFT-WRAPS the overflow — a
     * name column bleeds onto the next row's cells and the alignment the
     * frame was built to express is gone, while a delta renderer keeps
     * addressing a grid the screen no longer shows. Gate before you paint
     * (compare computeTotalWidth() against the terminal), or let this door
     * do it: the painted columns share the budget in proportion to their
     * authored widths, each keeps at least one cell, and when one cell per
     * column cannot fit the TAIL is dropped. Every physical line then
     * measures at most $cells, and computeTotalWidth() answers that fitted
     * number, so the arithmetic and the bytes stay one source of truth.
     *
     * Fitting only SHRINKS: a table already inside the budget paints
     * exactly as authored, never stretched to fill it. This is not a paging
     * door either — a table whose columns must keep their authored widths
     * belongs in a Viewport, whose scrollLeft()/scrollRight() move whole
     * cells through the over-wide region.
     *
     * $cells < 1 asks for a frame with no cells to paint and throws at this
     * door (house fail-fast, the same law withVisibleRange() keeps).
     */
    public function withMaxWidth(int $cells): self
    {
        if ($cells < 1) {
            throw new \InvalidArgumentException(
                "Terminal-fit budget must be >= 1 cell; got {$cells}."
            );
        }
        return $this->mutate(['maxWidth' => $cells]);
    }

    /**
     * Take the fit door off: the frame goes back to the authored widths,
     * whatever they measure.
     */
    public function clearMaxWidth(): self
    {
        return $this->mutate(['maxWidth' => null]);
    }

    /**
     * Set the cursor and, if the paint window would hide it, slide the
     * window so the selection is visible again (sugar-flexbox-051) —
     * the clamp-with-follow cure the finding names, in door form for
     * keyboard handlers that walk rows with withCursor().
     *
     * The cursor door stays strict: withCursor()'s range law applies
     * unchanged and an out-of-range index throws there. The window
     * only ever MOVES, never shrinks: a closed window keeps its height
     * and the followed row lands on the edge it crossed (top walking
     * up, bottom walking down); an open-ended window lowers its floor
     * to the cursor. A cursor already inside the window paints
     * untouched, so a handler may call this on every move without
     * polling cursorPainted() first. The slid bounds always contain a
     * valid view index, so the follow is clamped by construction.
     */
    public function withCursorFollowing(int $rowIndex): self
    {
        $moved = $this->withCursor($rowIndex);
        if ($moved->cursorPainted()) {
            return $moved;
        }
        $from = $moved->visibleFrom;
        $to   = $moved->visibleTo;
        if ($to === null) {
            // Open-ended: only a cursor below the floor can go unpainted.
            return $moved->mutate(['visibleFrom' => $rowIndex]);
        }
        $height = $to - $from;
        if ($rowIndex < $from) {
            return $moved->mutate([
                'visibleFrom' => $rowIndex,
                'visibleTo'   => $rowIndex + $height,
            ]);
        }
        return $moved->mutate([
            'visibleFrom' => $rowIndex + 1 - $height,
            'visibleTo'   => $rowIndex + 1,
        ]);
    }

    // -------------------------------------------------------------------------
    // Queries
    // -------------------------------------------------------------------------

    public function rowCount(): int
    {
        $this->ensureView();
        return \count($this->rows);
    }

    public function colCount(): int
    {
        return \count($this->columns);
    }

    /**
     * The armed terminal-fit budget in cells, or null when the door is off
     * and the frame paints at its authored width.
     */
    public function maxWidth(): ?int
    {
        return $this->maxWidth;
    }

    /**
     * Rows SUPPLIED, before any filter or window: totalRowCount() > 0
     * with rowCount() === 0 is the 'no match' state; totalRowCount()
     * being 0 is plain 'no data'. The pair is what lets an app paint
     * its own empty-state row with different copy (FBX-41).
     */
    public function totalRowCount(): int
    {
        return \count($this->allRows);
    }

    /** The active filter text ('' when unfiltered). */
    public function filterText(): string
    {
        return $this->filterText;
    }

    /**
     * The column roster, index-addressed exactly as the sort keys and
     * header render see it.
     *
     * @return list<Column>
     */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * The cursor's index in the materialized view, settling any pending
     * sort/filter first — the same law as rawCurrentRow(). Null means the
     * index addresses no visible row: with FBX-26's refused out-of-range
     * cursors and the follow-its-row re-sort, the only reachable case is
     * an empty view holding the default index 0.
     */
    public function cursor(): ?int
    {
        $this->ensureView();
        return ($this->cursorRow >= 0 && $this->cursorRow < \count($this->rows))
            ? $this->cursorRow
            : null;
    }

    /**
     * Does the cursor row survive the paint window? True exactly when
     * render() marks a selection: the index addresses a row of the
     * settled view AND that row sits inside [$visibleFrom, $visibleTo)
     * — an open-ended window paints everything at or below its floor.
     * The answer settles a pending sort/filter first, the same law as
     * every other cursor query (sugar-flexbox-051).
     *
     * This is the sensor a key handler polls when it wants to decide
     * for itself; withCursorFollowing() is the door that acts on it.
     * A false here is the once-silent state the finding names: the
     * cursor addresses a real row that no frame will ever paint.
     */
    public function cursorPainted(): bool
    {
        $this->ensureView();
        if ($this->cursorRow < 0 || $this->cursorRow >= \count($this->rows)) {
            return false;
        }
        if ($this->cursorRow < $this->visibleFrom) {
            return false;
        }
        return $this->visibleTo === null || $this->cursorRow < $this->visibleTo;
    }

    /**
     * The cursor row of the MATERIALIZED view, RAW: a pending sort or
     * filter is settled first, so this always answers about what render() would
     * show, not about the stale last-settled frame. Null when the view
     * has no rows at all — an out-of-range cursor cannot exist to fall
     * off (withCursor() refuses it, and re-sorts carry the selection
     * with its row), so the empty view is the one honest null source.
     *
     * The cells are returned RAW — exactly the strings addRow() stored,
     * before the render-time sanitize sweep (which lives inside
     * Column::padded(), reached only through render()) — so echoing them
     * bypasses every guard the table owns. Clean untrusted values first;
     * the README "Trust boundary" section carries the user-facing rule.
     */
    public function rawCurrentRow(): ?array
    {
        $this->ensureView();
        $idx = $this->cursorRow;
        if ($idx < 0 || $idx >= \count($this->rows)) {
            return null;
        }
        return $this->rows[$idx];
    }

    /**
     * One cell under the cursor, RAW like {@see self::rawCurrentRow()} —
     * the stored string with no sweep applied — or null when the cursor
     * is off the view or the column index is out of range.
     */
    public function rawCurrentCell(int $colIndex): ?string
    {
        $row = $this->rawCurrentRow();
        return $row[$colIndex] ?? null;
    }

    /**
     * @deprecated Renamed to {@see self::rawCurrentRow()} (FBX-49) — the
     *             benign name hiddenly answered with RAW unsanitized
     *             stored strings; the raw* spelling says so at every
     *             call site. REMOVED-IN: 2.0.0
     */
    public function currentRow(): ?array { return $this->rawCurrentRow(); }

    /**
     * @deprecated Renamed to {@see self::rawCurrentCell()} (FBX-49);
     *             see rawCurrentRow() for the trust-disclosure law.
     *             REMOVED-IN: 2.0.0
     */
    public function currentCell(int $colIndex): ?string { return $this->rawCurrentCell($colIndex); }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    /**
     * Render the table to a full string (always full frame, never delta).
     *
     * For bandwidth-efficient delta emission, use TableRenderer::render()
     * which tracks diff state across frames.
     */
    public function render(): string
    {
        return \implode("\n", $this->buildLines());
    }

    /**
     * Build all rendered lines (header, separator, data rows).
     *
     * @return list<string>
     */
    public function buildLines(): array
    {
        if ($this->columns === []) {
            return [];
        }

        $this->ensureView();

        $lines = [];

        // A width-0 column is a HIDDEN column: it contributes no cell,
        // no joint, and no ruler cluster (FBX-34) — hiding the middle of
        // A/H/B must read 'A │ B', not 'A │  │ B'. The cursor marker and
        // the sort arrows keep working: 'first column' means first
        // VISIBLE column, and hidden columns are simply not a leg of the
        // frame at all. computeTotalWidth() counts the same joints, so
        // the arithmetic and the bytes never disagree.
        $paint = $this->paintCols();

        // Header
        $headerCols = [];
        foreach ($paint as $ci => $cell) {
            $col = $cell['col'];
            // The active column's arrow comes from the Table's own sort
            // state (a click owns it, nothing else); every other column's
            // arrow is authored Column::sorted() state — the secondary
            // tiebreak keys, shown honestly (FBX-37).
            $arrow = $ci === $this->sortColIndex
                ? ($this->sortAscending ? 1 : -1)
                : $col->sortDir();
            $title = $arrow !== 0
                ? ($arrow > 0 ? $this->sortArrowAsc : $this->sortArrowDesc) . ' ' . $col->title
                : $col->title;

            $titleStr = $this->padHeader($title, $cell['w'], $col->align);
            if ($this->headerStyle !== '') {
                $titleStr = CellText::applyStyle($titleStr, $this->headerStyle);
            }
            $headerCols[] = $titleStr;
        }
        $lines[] = \implode($this->separator, $headerCols);

        // Separator line — the joint between column runs is derived from the
        // configured separator's cell width so a custom separator can never
        // desync header from ruler. The default ' │ ' is
        // 3 cells wide, producing '─┬─' exactly as before.
        $sepParts = [];
        foreach ($paint as $cell) {
            $sepParts[] = \str_repeat($this->rulerFill, $cell['w']);
        }
        $lines[] = \implode($this->rulerJoint(), $sepParts);

        // Data rows — windowed, and served from the line memo wherever
        // the row is plain and its (view, layout) version still matches.
        // The window is SLICED, not skipped: walking rows 0..$from only to
        // `continue` past them charged every frame the whole scrolled-
        // past prefix (sugar-flexbox-037). $this->rows is a list after
        // rebuildView, so preserve_keys hands the view indices back.
        $from   = $this->visibleFrom;
        $to     = $this->visibleTo;
        $key    = $this->rowsVersion . ':' . $this->layoutVersion . ':' . ($this->maxWidth ?? '-');
        $cached = $this->rowMemo;
        $memo   = [];

        $window = match (true) {
            $from === 0 && $to === null => $this->rows, // CoW: no copy at all
            $to === null => \array_slice($this->rows, $from, null, true),
            default => \array_slice($this->rows, $from, $to - $from, true),
        };

        foreach ($window as $ri => $row) {
            $isCursor = ($ri === $this->cursorRow);
            if ($isCursor) {
                $lines[] = $this->buildRowLine($ri, $row, true, $paint);
                continue;
            }
            if (($cached[$ri][0] ?? null) === $key) {
                $line = $cached[$ri][1];
            } else {
                $line = $this->buildRowLine($ri, $row, false, $paint);
            }
            $memo[$ri] = [$key, $line];
            $lines[]   = $line;
        }

        $this->rowMemo = $memo;

        // 'No match' (FBX-41): rows were supplied, the settled view is
        // empty (the filter ate them all), and the row was not opted out
        // of. A null field is the DEFAULT, not 'off' — the state
        // announces itself with the library's own Lang::t() copy, so an
        // app never has to author text to avoid a silent empty frame;
        // '' is the opt-out. A window scrolled past the end is NOT this
        // state — $this->rows answers about the settled view, not the
        // slice.
        if ($this->emptyText !== '' && $this->rows === [] && $this->allRows !== []) {
            $span = $this->computeTotalWidth();
            if ($span > 0) {
                $lines[] = Width::padRight(
                    Width::truncateAnsi($this->emptyText ?? Lang::t('table.no_matches'), $span),
                    $span
                );
            }
        }

        return $lines;
    }

    /**
     * Render one data-row line for view index $ri.
     *
     * The index reaches Column::padded() — a formatter may branch on it —
     * and the window never renumbers rows, so a windowed line is the very
     * bytes the full frame paints at the same index.
     *
     * @param array<int, array{col: Column, w: int}> $paint one entry per PAINTED
     *     column: width-0 columns emit NOTHING (buildLines() keeps the hidden-column
     *     law) and withMaxWidth() may have shrunk what is left
     */
    private function buildRowLine(int $ri, array $row, bool $isCursor, array $paint): string
    {
        $rowCols = [];
        $firstVisible = \array_key_first($paint);
        foreach ($paint as $ci => $cell) {
            $col = $cell['col'];
            $w   = $cell['w'];
            $val = $row[$ci] ?? '';
            $cellStr = $this->cellAt($col, $val, $ri, $w);

            // Per-column style reaches every data cell — the knob was
            // once stored but never rendered.
            if ($col->ansiStyle !== '') {
                $cellStr = CellText::applyStyle($cellStr, $col->ansiStyle);
            }

            // Non-colour focus marker (finding-023): prepend like the
            // header's sort arrow, then re-clamp so the cell keeps its
            // exact allocated width. Applied AFTER the column style so
            // the prefix always renders un-styled and bare.
            if ($isCursor && $this->cursorMarker !== '' && $ci === $firstVisible) {
                $clamped = Width::truncateAnsi(
                    $this->cursorMarker . $cellStr,
                    $w
                );
                $cellStr = match ($col->align) {
                    'right'  => Width::padLeft($clamped, $w),
                    'center' => Width::padCenter($clamped, $w),
                    default  => Width::padRight($clamped, $w),
                };
            }

            $rowCols[] = $cellStr;
        }

        $line = \implode($this->separator, $rowCols);

        // Row style wraps the IMPLoded line (finding-019): a per-cell
        // wrap left every ' │ ' joint bare between reset runs, so the
        // focused row rendered striped instead of solid.
        if ($isCursor && $this->cursorStyle !== '') {
            $line = CellText::applyStyle($line, $this->cursorStyle);
        }

        return $line;
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * The authored secondary sort keys, in tiebreak order: every column
     * that declares sorted() — other than the active one, which the
     * Table owns outright — walked by explicit priority first (1 = the
     * FIRST tiebreak; priority 0 means 'authored but unprioritised' and
     * sorts after every numbered one, in column order).
     *
     * A sort click never authors and never erases these (FBX-37): the
     * old sync clobbered the whole roster, so sorted(-1, 5) survived
     * exactly zero interactions with sortBy(). Column::sorted() is the
     * only writer; this is the only reader.
     *
     * @return list<array{col: int, dir: int, priority: int}>
     */
    private function secondarySortKeys(): array
    {
        $secs = [];
        foreach ($this->columns as $i => $col) {
            if ($i !== $this->sortColIndex && $col->sortDir() !== 0) {
                $secs[] = ['col' => $i, 'dir' => $col->sortDir(), 'priority' => $col->sortPriority()];
            }
        }
        \usort($secs, static fn (array $a, array $b): int =>
            [$a['priority'] > 0 ? $a['priority'] : \PHP_INT_MAX, $a['col']]
            <=> [$b['priority'] > 0 ? $b['priority'] : \PHP_INT_MAX, $b['col']]
        );
        return $secs;
    }

    /**
     * Rebuild the visible $rows view from $allRows by applying the current
     * sort and filter state. Always derives from the canonical $allRows
     * (never from already-shrunk data), so filter('') restores the full set.
     *
     * The rebuild is LAZY (m5): writers mark $viewDirty and readers settle
     * it through ensureView(), so N addRow() calls cost one sort instead
     * of N. The cursor is carried through here rather than reset: a
     * sort/filter writer parked the content of the selected row in
     * $cursorAnchor (see followSelection()), and the settle re-finds it
     * in the new view — first occurrence when equal rows exist — or
     * falls back to 0 when the row got filtered away. An append neither
     * anchors nor moves the cursor.
     */
    private function rebuildView(): void
    {
        $this->viewDirty = false;
        // New settled content: the line memo keys on this version, so
        // every cached row becomes stale the moment rows change identity.
        $this->rowsVersion++;

        $sorting = $this->sortColIndex >= 0 && $this->sortColIndex < \count($this->columns);

        if (!$sorting && $this->filterText === '') {
            // Identity settle: PHP arrays are copy-on-write, so sharing
            // allRows IS the view — an append feed with neither sort nor
            // filter settles in O(1) instead of re-copying the whole list
            // per row (sugar-flexbox-003: 8k appends + rowCount per
            // append cost 5,493 ms when every settle rebuilt it). Nothing
            // writes an element of $rows, and CoW separates on a write in
            // any case, so the shared array cannot leak mutation.
            $this->rows = $this->allRows;
        } else {
            $order = $sorting
                ? $this->settledOrder()
                : ($this->allRows === [] ? [] : \range(0, \count($this->allRows) - 1));

            if ($this->filterText !== '') {
                $needle = self::fold($this->filterText);
                $kept   = [];
                foreach ($order as $i) {
                    foreach ($this->foldedRow($i) as $folded) {
                        if ($folded !== '' && \str_contains($folded, $needle)) {
                            $kept[] = $i;
                            break;
                        }
                    }
                }
                $order = $kept;
            }

            $rowsOut = [];
            foreach ($order as $i) {
                $rowsOut[] = $this->allRows[$i];
            }
            $this->rows = $rowsOut;
        }

        if ($this->cursorAnchor !== null) {
            $anchor = $this->cursorAnchor;
            $this->cursorAnchor = null;
            $this->cursorRow = $this->resolveCursorAnchor($anchor);
        }
    }

    /**
     * The allRows indices in settled sort order, assembled from the
     * memoized key vectors and the permutation carried across settles.
     *
     * The reuse law: allRows is append-only, so a stored cell's derived
     * key can never change, and an order over the first m rows remains a
     * valid prefix of the comparator once row m lands — new rows ride in
     * by binary insertion at the upper bound (ties land after every equal
     * older row, which is exactly what the stable usort produced; PHP 8
     * sorts are stable). The carry is gated on LANE-HOMOGENEITY: the
     * prefix law needs a total preorder, compareSortKeys() is not one
     * across lanes ('2' < '10' < '1a' < '2' is a strict cycle), and
     * binary insertion under a cyclic comparator answers by settle
     * HISTORY (sugar-flexbox-STEP-02 r1). While every column feeding the
     * comparator stays single-class the warm path runs; once a second
     * lane lands the column cold-decorates every settle — the same full
     * per-settle sort the pre-carry parent ran, which is what keeps the
     * frame bytes parent-identical on cycle-straddling data. The caches
     * re-key on the sort STATE:
     * (sortColIndex, authored secondary declarations) for the key
     * vectors, plus direction for the permutation — a column or
     * declaration move rebuilds what it can no longer trust, a filter
     * move rebuilds nothing (finding-055's decorate-sort-undecorate
     * pairing survives here unchanged, it just stops re-decorating).
     *
     * @return list<int>
     */
    private function settledOrder(): array
    {
        $n    = \count($this->allRows);
        $secs = $this->secondarySortKeys();

        // Key identity: which columns feed the vectors. Direction is
        // absent on purpose — flipping the sort reorders, it never
        // re-derives a key.
        $keySig = $this->sortColIndex . ':' . \implode(',', \array_map(
            static fn (array $s): string => $s['col'] . ':' . $s['dir'] . ':' . $s['priority'],
            $secs
        ));
        // MINOR-1 disclosure: the $keyVecRows > $n shrink guard is
        // unreachable through the public API today — allRows has no
        // row-removal door — it is defense-in-depth for a future
        // REMOVE/REWRITE door, so a silently shrinking row set can
        // never serve stale memo state.
        if ($this->keyVecKey !== $keySig || $this->keyVecRows > $n) {
            $this->keyVec          = [];
            $this->secKeyVecs      = [];
            $this->keyVecRows      = 0;
            $this->keyVecKey       = $keySig;
            $this->keyLaneMask     = 0;
            $this->secKeyLaneMasks = [];
        }
        // Decorate: one precomputed key per row per sort column, built
        // only for indices the memo has not seen (finding-055: comparing
        // against a re-folded cell inside every comparison was ~250 ms
        // per 20k of pure re-normalisation churn). Each new key also ORs
        // its lane class into its column's bitmask — the O(1) homogeneity
        // ledger the carry gate below reads.
        for ($i = $this->keyVecRows; $i < $n; $i++) {
            $row    = $this->allRows[$i];
            $folded = $this->foldedRow($i);
            $key = $this->sortKey($row[$this->sortColIndex] ?? '', $folded[$this->sortColIndex] ?? '');
            $this->keyVec[$i] = $key;
            $this->keyLaneMask |= self::keyLane($key);
            foreach ($secs as $sec) {
                $secKey = $this->sortKey($row[$sec['col']] ?? '', $folded[$sec['col']] ?? '');
                $this->secKeyVecs[$sec['col']][$i] = $secKey;
                $this->secKeyLaneMasks[$sec['col']] =
                    ($this->secKeyLaneMasks[$sec['col']] ?? 0) | self::keyLane($secKey);
            }
        }
        $this->keyVecRows = $n;

        $permKey = $keySig . ':' . ($this->sortAscending ? 'a' : 'd');
        // The $permRows > $n leg is the same defense-in-depth shrink
        // guard as the keyVec one above (MINOR-1): unreachable until a
        // row-removal door exists.
        if (
            $this->perm === null
            || $this->permKey !== $permKey
            || $this->permRows > $n
            || !$this->lanesHomogeneous($secs)
        ) {
            // Cold (sort state moved, or a cross-lane column the carry
            // cannot be trusted on): decorate-sort from scratch over the
            // index range. Ties keep index order through PHP 8's stable
            // sort, the same law the old per-settle usort applied — on
            // cycle-straddling data this per-settle full sort IS the
            // parent behavior, which is what keeps the bytes identical.
            $perm = $n === 0 ? [] : \range(0, $n - 1);
            \usort($perm, fn (int $a, int $b): int => $this->compareSettled($a, $b, $secs));
        } else {
            // Warm: extend the carried permutation, one binary upper-
            // bound insertion per row appended since the last settle.
            $perm = $this->perm;
            for ($i = $this->permRows; $i < $n; $i++) {
                $lo = 0;
                $hi = \count($perm);
                while ($lo < $hi) {
                    $mid = intdiv($lo + $hi, 2);
                    if ($this->compareSettled($perm[$mid], $i, $secs) <= 0) {
                        $lo = $mid + 1;
                    } else {
                        $hi = $mid;
                    }
                }
                \array_splice($perm, $lo, 0, [$i]);
            }
        }
        $this->perm     = $perm;
        $this->permKey  = $permKey;
        $this->permRows = $n;
        return $perm;
    }

    /**
     * Which comparator arm a decorated key belongs to: digit-only cells
     * ride the exact-decimal arm, other numeric cells the float arm,
     * everything else the folded-text arm — the three branches of
     * compareSortKeys(), whose semantics this only classifies, never
     * changes.
     *
     * @param array{digit: ?string, num: ?float, fold: string} $key
     */
    private static function keyLane(array $key): int
    {
        if ($key['digit'] !== null) {
            return self::LANE_DIGIT;
        }
        return $key['num'] !== null ? self::LANE_NUMERIC : self::LANE_TEXT;
    }

    /**
     * Is every column feeding compareSettled() single-lane? While a
     * column's bitmask carries one class (or none, for the empty table)
     * all its pairwise comparisons stay inside one total preorder and
     * the permutation carry is sound; a second class opens the
     * cross-lane cycle, so the warm path must not run on it.
     *
     * @param list<array{col: int, dir: int, priority: int}> $secs
     */
    private function lanesHomogeneous(array $secs): bool
    {
        if (($this->keyLaneMask & ($this->keyLaneMask - 1)) !== 0) {
            return false;
        }
        foreach ($secs as $sec) {
            $mask = $this->secKeyLaneMasks[$sec['col']] ?? 0;
            if (($mask & ($mask - 1)) !== 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * The settle comparator over memoized keys: the active column's key
     * first (the Table owns its direction), then every authored
     * secondary in priority order, each with its own direction (FBX-37).
     *
     * @param list<array{col: int, dir: int, priority: int}> $secs
     */
    private function compareSettled(int $a, int $b, array $secs): int
    {
        $cmp = self::compareSortKeys($this->keyVec[$a], $this->keyVec[$b]);
        if ($cmp !== 0) {
            return $this->sortAscending ? $cmp : -$cmp;
        }
        foreach ($secs as $sec) {
            $tie = self::compareSortKeys($this->secKeyVecs[$sec['col']][$a], $this->secKeyVecs[$sec['col']][$b]);
            if ($tie !== 0) {
                return $sec['dir'] > 0 ? $tie : -$tie;
            }
        }
        return 0;
    }

    /**
     * One comparable key for a sort cell, built ONCE per settle per row.
     * The fold is read through the persistent cell cache (shared with
     * the filter); the numeric classification decides the comparison
     * lane in compareSortKeys().
     *
     * @return array{digit: ?string, num: ?float, fold: string}
     */
    private function sortKey(string $value, string $fold): array
    {
        return [
            // Digit-only strings keep their EXACT value as a zero-stripped
            // decimal string: a float cast would silently collapse every
            // pair beyond 2^53 (10^18 and 10^18+1 tie at double
            // precision, and the sort order becomes insertion order).
            'digit' => ($value !== '' && \ctype_digit($value)) ? (ltrim($value, '0') ?: '0') : null,
            'num'   => \is_numeric($value) ? (float) $value : null,
            'fold'  => $fold,
        ];
    }

    /**
     * Lane order: two digit-only cells compare EXACTLY at any magnitude
     * (length first — the values carry no leading zeros — then
     * lexicographic, which for equal-length digits is the numeric
     * order); otherwise two numeric-looking cells compare as floats
     * (2 before 100); everything else compares as folded text.
     *
     * @param array{digit: ?string, num: ?float, fold: string} $ka
     * @param array{digit: ?string, num: ?float, fold: string} $kb
     */
    private static function compareSortKeys(array $ka, array $kb): int
    {
        if ($ka['digit'] !== null && $kb['digit'] !== null) {
            $la = \strlen($ka['digit']);
            $lb = \strlen($kb['digit']);
            return $la !== $lb ? $la <=> $lb : \strcmp($ka['digit'], $kb['digit']);
        }
        if ($ka['num'] !== null && $kb['num'] !== null) {
            return $ka['num'] <=> $kb['num'];
        }
        return \strcmp($ka['fold'], $kb['fold']);
    }

    /**
     * The UTF-8 fold of every cell of canonical row $index, built on
     * first need and kept for the life of this row set. allRows is
     * append-only — no stored cell ever changes once written — so an
     * index-keyed cache cannot go stale by construction; withRow()
     * PRESERVES it across appends (sugar-flexbox-003: nulling it there
     * charged every settle of a streaming feed a cold re-normalisation
     * of the whole table) and a future row REWRITE must drop it at that
     * door. A filter chain therefore pays the fold cost ONCE per row
     * (first touch), then every keystroke is a predicate sweep over
     * cached keys instead of ~2×20k renormalisations at 20k rows.
     *
     * @return list<string>
     */
    private function foldedRow(int $index): array
    {
        if ($this->foldedCells === null) {
            $this->foldedCells = [];
        }
        return $this->foldedCells[$index] ??= \array_map(self::fold(...), $this->allRows[$index]);
    }

    /**
     * Index of the first row with the same stored cells as $anchor, or 0
     * when the anchored row is gone (filtered away) — the cursor's
     * settle-time remap for the selection-follows-its-row law.
     *
     * @param list<string> $anchor
     */
    private function resolveCursorAnchor(array $anchor): int
    {
        foreach ($this->rows as $i => $row) {
            if ($row === $anchor) {
                return $i;
            }
        }
        return 0;
    }

    /**
     * Validate one authored row and return its string cells, or throw
     * naming the offending column. The law itself is documented on
     * withRow(); $door names the calling door in the surplus-value
     * sentence, and $at prefixes the per-value sentences when the caller
     * is the bulk door ("withRows()[3]: ") so a refused element says
     * which row carried it. The singular door passes no prefix and keeps
     * its byte-identical sentences.
     *
     * @param array<array-key, string|int|float|bool|null|object> $values
     * @return list<string>
     */
    private function coercedRow(array $values, string $door, string $at = ''): array
    {
        $values = \array_values($values);
        foreach ($values as $i => $value) {
            if (\is_array($value)) {
                throw new \InvalidArgumentException(
                    "{$at}Row value for column {$i} must be a string or scalar; array given."
                );
            }
            if (\is_resource($value)) {
                $kind = \get_resource_type($value);
                throw new \InvalidArgumentException(
                    "{$at}Row value for column {$i} must be a string or scalar; resource ({$kind}) given."
                );
            }
            if (\is_object($value) && !\method_exists($value, '__toString')) {
                $type = \get_class($value);
                throw new \InvalidArgumentException(
                    "{$at}Row value for column {$i} must be a string or scalar; {$type} without __toString given."
                );
            }
        }

        // A value with no column to wear it is a phantom: it never renders,
        // yet the sort/filter settle scans every cell of the row, so it can make
        // a row match a filter the user cannot explain from the screen.
        // Refuse the shape at the door instead of shipping the illusion.
        $columnCount = \count($this->columns);
        if (\count($values) > $columnCount) {
            $valueCount = \count($values);
            if ($columnCount === 0) {
                throw new \InvalidArgumentException(
                    "{$door} got {$valueCount} value(s) but the table has no columns yet — add the columns before the rows."
                );
            }
            $titles = \implode(', ', \array_map(
                static fn(Column $col): string => $col->title,
                $this->columns
            ));
            throw new \InvalidArgumentException(
                "{$door} got {$valueCount} value(s) but the table has {$columnCount} column(s) ({$titles}): surplus cells never render yet still feed sorting and filtering — trim the row or add the columns first."
            );
        }

        return \array_map(\strval(...), $values);
    }

    /**
     * The class's single copy path (FBX-23). Table's constructor takes
     * no arguments, so the core Mutable trait's spread cannot apply —
     * cloning IS the full-fidelity copy: every field, caches included,
     * rides the clone by construction instead of by hand. The two
     * selection-anchoring writers (withSort/withFilter) call
     * mutate() first and follow with their capture, so even they never
     * hand-write a `clone $this`.
     *
     * @param array<string, mixed> $changes
     */
    private function mutate(array $changes = []): static
    {
        $copy = clone $this;
        foreach ($changes as $field => $value) {
            $copy->{$field} = $value;
        }
        return $copy;
    }

    /**
     * Called on a freshly built clone BEFORE its sort/filter state moves
     * the rows: parks the content currently under the cursor so the
     * settle can re-find it. Must run after the receiver (and therefore
     * this clone) is settled, or the capture would anchor a stale frame.
     */
    private function followSelection(): void
    {
        $this->cursorAnchor =
            ($this->cursorRow >= 0 && $this->cursorRow < \count($this->rows))
                ? $this->rows[$this->cursorRow]
                : null;
    }

    /**
     * Settle the derived view if any writer marked it stale. Mutates only
     * internal derived state on an already-published instance, mirroring
     * the established clone-then-populate pattern; observable results are
     * unchanged.
     */
    private function ensureView(): void
    {
        if ($this->viewDirty) {
            $this->rebuildView();
        }
    }

    /**
     * The Unicode fold shared by BOTH matching paths: the filter
     * substring test and the string-sort leg (FBX-27).
     *
     * mbstring's full case fold is the guaranteed floor: 'Ärger' answers
     * to 'ärger', and 'ß' answers to 'ss'. When ext-intl is loaded the
     * text is compatibility-decomposed first and combining marks are
     * dropped, so accents fold too — 'Ä' matches and sorts with plain
     * 'A'. Without intl, accented letters still case-fold but keep
     * their code-point neighbourhood in the ordering.
     */
    private static function fold(string $value): string
    {
        // Short-circuit: with no uppercase byte and no high byte the
        // fold is provably the identity — skip normalizer, preg and the
        // mb conversion over whole numeric/ASCII columns.
        if (\preg_match('/[A-Z\x80-\xFF]/', $value) !== 1) {
            return $value;
        }
        if (\function_exists('normalizer_normalize')) {
            $decomposed = \normalizer_normalize($value, \Normalizer::FORM_KD);
            if (\is_string($decomposed)) {
                $stripped = \preg_replace('/\p{Mn}+/u', '', $decomposed);
                if (\is_string($stripped)) {
                    $value = $stripped;
                }
            }
        }
        return \mb_convert_case($value, \MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * Cell-width ruler segment joining two column runs, honoring the
     * configured separator's display width.
     */
    private function rulerJoint(): string
    {
        $sepWidth = Width::string($this->separator);
        if ($sepWidth <= 0) {
            return '';
        }
        $left  = intdiv($sepWidth - 1, 2);
        $right = $sepWidth - 1 - $left;
        return \str_repeat($this->rulerFill, $left) . $this->rulerJointChar . \str_repeat($this->rulerFill, $right);
    }

    private function padHeader(string $text, int $width, string $align): string
    {
        // Header titles carry '▲ '/'▼ ' prefixes and may hold wide (CJK) glyphs;
        // padding must be display-cell based, not byte based.
        // For plain ASCII this is byte-identical to the old strlen path.
        $truncated = Width::truncateAnsi($text, $width);
        return match ($align) {
            'right'  => Width::padLeft($truncated, $width),
            'center' => Width::padCenter($truncated, $width),
            default  => Width::padRight($truncated, $width),
        };
    }

    /**
     * Total display width of a rendered line, in CELLS: column widths
     * plus the separator's display width at every joint. Byte counting
     * the separator (strlen) over-reported any non-ASCII joint — ' │ '
     * is 5 bytes but 3 cells — and zero columns used to yield a negative
     * total from the (n - 1) joint term.
     *
     * With withMaxWidth() armed this answers the FITTED layout — the budget
     * the frame paints inside, tail columns dropped and widths shrunk — not
     * the authored grid, which is what keeps TableRenderer's output box and
     * the emitted bytes describing the same rectangle.
     */
    public function computeTotalWidth(): int
    {
        $paint = $this->paintCols();
        if ($paint === []) {
            return 0;
        }
        return \array_sum(\array_column($paint, 'w'))
            + Width::string($this->separator) * (\count($paint) - 1);
    }

    /**
     * The columns a frame paints and the cell budget each one gets.
     *
     * Two doors decide it: the authored width-0 HIDE (FBX-34 — a hidden
     * column takes neither a cell nor a joint) and the terminal-fit door
     * (sugar-flexbox-011). With no budget armed the answer is the authored
     * layout untouched, so every frame a table ever rendered is byte-for-byte
     * what it renders today.
     *
     * Memoized on layoutVersion plus the armed budget: withColumn() and
     * withSeparator()/withRulerChars() all bump the layout counter, and
     * withMaxWidth()/clearMaxWidth() move the folded half, so a stale entry
     * cannot be addressed under a changed key. The memo is derived state
     * written on an already-published instance, the same discipline
     * ensureView() documents.
     *
     * @return array<int, array{col: Column, w: int}> column index => painted column and cells
     */
    private function paintCols(): array
    {
        $key = $this->layoutVersion . ':' . ($this->maxWidth ?? '-');
        if ($this->fitMemo !== null && $this->fitMemo[0] === $key) {
            return $this->fitMemo[1];
        }

        $paint = [];
        foreach ($this->columns as $ci => $col) {
            if ($col->width > 0) {
                $paint[$ci] = ['col' => $col, 'w' => $col->width];
            }
        }
        if ($this->maxWidth !== null && $paint !== []) {
            $paint = $this->fitToBudget($paint, $this->maxWidth);
        }

        $this->fitMemo = [$key, $paint];
        return $paint;
    }

    /**
     * Shrink the painted columns into $budget cells, dropping the tail when
     * no honest shrink can fit. Fitting never grows a column and never
     * spends a cell the authored frame did not already claim.
     *
     * The arithmetic is a largest-remainder apportionment of the SPARE
     * cells (budget minus one guaranteed cell per column, minus the joints)
     * in proportion to each column's room above one cell, so the rounding
     * is even, a column that authored wide stays widest, and the frame
     * lands on exactly the budget rather than a cell short of it.
     *
     * @param array<int, array{col: Column, w: int}> $paint
     * @return array<int, array{col: Column, w: int}>
     */
    private function fitToBudget(array $paint, int $budget): array
    {
        $sepCells = Width::string($this->separator);
        $idx      = \array_keys($paint);
        $n        = \count($idx);

        if (\array_sum(\array_column($paint, 'w')) + $sepCells * ($n - 1) <= $budget) {
            return $paint;   // already inside the budget: paint as authored
        }

        // Tail-drop fallback: every kept column needs a cell and the joints
        // between them need theirs. One column always fits a budget of >= 1
        // cell, which withMaxWidth() refuses to go below.
        while ($n > 1 && $n + $sepCells * ($n - 1) > $budget) {
            \array_pop($idx);
            $n--;
        }

        $available = $budget - $sepCells * ($n - 1);   // >= $n by the loop above
        $extra     = $available - $n;                  // cells beyond the guaranteed one
        $room      = [];
        $sumRoom   = 0;
        foreach ($idx as $ci) {
            $room[$ci]  = $paint[$ci]['w'] - 1;
            $sumRoom   += $room[$ci];
        }

        $alloc = [];
        $frac  = [];
        $used  = 0;
        foreach ($idx as $ci) {
            $exact      = $sumRoom > 0 ? $room[$ci] * $extra / $sumRoom : 0.0;
            $alloc[$ci] = 1 + \min((int) \floor($exact), $room[$ci]);
            $frac[$ci]  = $exact - \floor($exact);
            $used      += $alloc[$ci] - 1;
        }

        // Hand the leftovers out by largest remainder. The budget is by
        // construction no wider than the authored frame it replaces, so a
        // column always has room left while cells remain; the guard is
        // there so a broken invariant shrinks the frame instead of looping.
        $left  = $extra - $used;
        $order = $idx;
        \usort($order, static fn (int $a, int $b): int => ($frac[$b] <=> $frac[$a]) ?: ($a <=> $b));
        while ($left > 0) {
            $moved = false;
            foreach ($order as $ci) {
                if ($left === 0) {
                    break;
                }
                if ($alloc[$ci] < $paint[$ci]['w']) {
                    $alloc[$ci]++;
                    $left--;
                    $moved = true;
                }
            }
            if (!$moved) {
                break;
            }
        }

        $fitted = [];
        foreach ($idx as $ci) {
            $fitted[$ci] = ['col' => $paint[$ci]['col'], 'w' => $alloc[$ci]];
        }
        return $fitted;
    }

    /**
     * One data cell clamped and padded to $cells.
     *
     * The authored-width path IS Column::padded() — the same call the frame
     * made before the fit door existed, byte for byte. Only a column the
     * door shrank takes the local leg, which repeats padded()'s
     * formatter → sanitize → truncate → pad pipeline at the fitted budget,
     * hint leg included. padded() cannot take a budget, it reads its own
     * width, so the local leg re-implements the whole pipeline including
     * the truncation-hint branch: an armed column the door shrank still
     * ends a cut cell with its hint (audit fixer, sugar-flexbox-STEP-04).
     */
    private function cellAt(Column $col, string $value, int $rowIndex, int $cells): string
    {
        if ($cells === $col->width) {
            return $col->padded($value, $rowIndex);
        }
        $v = $col->format($value, $rowIndex);
        if (
            $col->truncationHint !== ''
            && $cells > 0
            && Width::string($v) > $cells
        ) {
            $v = Width::truncateAnsi($v, $cells - 1) . $col->truncationHint;
        }
        $v = Width::truncateAnsi($v, $cells);
        return match ($col->align) {
            'right'  => Width::padLeft($v, $cells),
            'center' => Width::padCenter($v, $cells),
            default  => Width::padRight($v, $cells),
        };
    }

    /**
     * Identity of the frame this table would paint next, as an opaque key.
     *
     * Exists so TableRenderer can short-circuit idle redraws (finding 007):
     * two renders of the same table lineage whose keys match are guaranteed
     * to produce byte-identical frames, so the expensive rebuild-and-diff
     * path is skipped entirely. The view is settled first (ensureView) —
     * rowsVersion only bumps when a dirty rebuild actually changes the row
     * list, and keying BEFORE that settle would hand an addRow clone its
     * parent's key and silence the new row. Style/cursor/window fields carry
     * raw values, not counters: withHeaderStyle-class setters mutate with no
     * version bump, so a key built from versions alone would wrongly idle a
     * restyled frame.
     *
     * The key is scoped to one table lineage by a lazily minted random
     * token: independently built tables never share a key (two fresh
     * tables with equal counters but different column styles would, on
     * counters alone, idle-silence a restyle), and clones within one
     * lineage are separated by the version counters and raw fields above.
     *
     * Each field is emitted length-prefixed, so the fold is injective on
     * byte content alone: a field boundary cannot be shifted by bytes
     * inside a field, whatever ingress law the field's setter carries
     * today (fb09 NIT-1 — sanitization keeps NUL out of the raw fields
     * now, but the key must never lean on that to stay honest).
     */
    public function frameKey(): string
    {
        $this->ensureView();
        if ($this->lineage === '') {
            $this->lineage = \bin2hex(\random_bytes(8));
        }

        $key = '';
        foreach ([
            $this->lineage,
            (string) $this->rowsVersion,
            (string) $this->layoutVersion,
            (string) $this->visibleFrom,
            $this->visibleTo === null ? '-' : (string) $this->visibleTo,
            (string) $this->cursorRow,
            $this->cursorStyle,
            $this->cursorMarker,
            $this->headerStyle,
            // A null field folds the copy it RENDERS, not a placeholder:
            // a host that overrides the flexbox namespace (or a locale
            // switch) rewords the default no-match row, and a delta
            // renderer must not idle-silence that frame.
            $this->emptyText ?? Lang::t('table.no_matches'),
            $this->separator,
            $this->rulerFill,
            $this->rulerJointChar,
            $this->sortArrowAsc,
            $this->sortArrowDesc,
            // The fit door moves every line's cell count, so a frame that
            // only re-budgeted must never idle-silence.
            $this->maxWidth === null ? '-' : (string) $this->maxWidth,
        ] as $field) {
            // Digits up to the first ':' can only be the length: the
            // payload is consumed whole, never re-scanned for structure.
            $key .= \strlen($field) . ':' . $field;
        }
        return $key;
    }
}
