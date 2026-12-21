<?php

declare(strict_types=1);

namespace SugarCraft\DatePicker;

use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\BufferBuilder;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Style;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;

/**
 * Interactive date picker component.
 *
 * Manages: current view month/year, cursor position (row/col grid),
 * selected date, today marker, optional min/max selection bounds, the week
 * start column, and navigation.
 *
 * Navigation and selection methods are immutable: a state change returns a
 * new instance and never mutates the receiver; a no-op or refused operation
 * returns the receiver itself.
 *
 * Design antecedent: EthanEFung/bubble-datepicker, implemented as a native
 * PHP component (there is no Go runtime dependency).
 *
 * Methods are declared camelCase per the house naming rule (AGENTS.md).
 * The upstream PascalCase spellings (`GoToPreviousMonth()`, `SetTime()`,
 * `View()`, `With*Style()`, …) remain supported: PHP resolves method names
 * case-insensitively, so every legacy call site keeps working against the
 * renamed declarations — deprecated in guidance, never in dispatch.
 *
 * @see https://github.com/EthanEFung/bubble-datepicker
 */
final class DatePicker
{
    private const DAYS_IN_WEEK = 7;

    /** Day columns each occupy 3 cells (2 for the number + 1 space). */
    private const CELL_CHARS = 3;

    /** Total grid cells: 6 week rows × 7 days. */
    private const GRID_CELLS = 42;

    /**
     * Upper clamp for the TOTAL rendered width (calendar area + optional
     * week column). Public with MIN_TOTAL_WIDTH so hosts can predict the
     * silent-clamp band of dp-23 instead of shadowing its arithmetic.
     */
    public const MAX_TOTAL_WIDTH = 63;

    /**
     * Lower clamp for the TOTAL rendered width WITHOUT the week column —
     * the natural 7×3 grid. With `showWeekNumbers` the floor rises by
     * WEEK_COL_CHARS (to 25); {@see renderWidth()} is the exact oracle.
     */
    public const MIN_TOTAL_WIDTH = 21;

    /** Characters reserved for the optional ISO week-number column. */
    private const WEEK_COL_CHARS = 4;

    /** Longest SGR string any style setter accepts. */
    private const SGR_MAX_LEN = 32;

    /**
     * The SGR accept set — single source of truth for what {@see assertSgr()}
     * admits, enumerated exactly as {@see sgrToBufferStyle()} decodes: no code
     * may live in one without the other (the style test matrix pins every
     * member round-trips and every outsider is refused).
     */
    private const SUPPORTED_SGR = [
        1, 2, 3, 4, 5, 6, 7, 9,                // attributes (8=hidden has no arm)
        30, 31, 32, 33, 34, 35, 36, 37,      // standard foregrounds
        40, 41, 42, 43, 44, 45, 46, 47,      // standard backgrounds
        90, 91, 92, 93, 94, 95, 96, 97,      // bright foregrounds
        100, 101, 102, 103, 104, 105, 106, 107, // bright backgrounds
    ];

    /**
     * Lower month-position bound of the calendar itself: January 0001
     * (position encoding is year*12 + month-1). The library represents no
     * dates below year 1 — the view floors there so grid dates stay valid
     * and the cursor never lands on an unrepresentable month.
     */
    private const VIEW_FLOOR_POS = 12;

    /**
     * December 9999 — the calendar ceiling, mirror of VIEW_FLOOR_POS
     * (9999*12 + 11). Year 10000 cannot round-trip the strict four-digit
     * `!Y-m-d` grid encoding, so forward stepping clamps here exactly as it
     * clamps against the floor.
     */
    private const VIEW_CEILING_POS = 119999;

    /** Largest cursor grid index (the 6×7 day grid minus one cell). */
    private const DAY_INDEX_MAX = 41;

    // Key constants for handleKey()
    public const KEY_LEFT  = 'left';
    public const KEY_RIGHT = 'right';
    public const KEY_UP    = 'up';
    public const KEY_DOWN  = 'down';
    public const KEY_ENTER = 'enter';
    // The value string is the handleKey() wire contract; sugar-core spells the
    // same key KeyType::Escape = 'escape'. dp-18 accepts BOTH spellings at the
    // widget surface (KEY_ESCAPE stays 'esc' for BC); Model still routes the
    // canonical constant.
    public const KEY_ESCAPE = 'esc';
    public const KEY_ESCAPE_ALT = 'escape';
    public const KEY_HOME  = 'home';
    public const KEY_END   = 'end';
    // dp-10: month stepping on the non-TEA surface. The Quick Start advertises
    // handleKey() alone, so a direct host must be able to leave its month —
    // the Model always had KeyType::PageUp/PageDown; these are the wire-string
    // twins of the same arms, respecting the settled chord policy at the Model.
    public const KEY_PAGE_UP   = 'pgup';
    public const KEY_PAGE_DOWN = 'pgdn';

    /** Currently viewed month (1-indexed). */
    private int $viewMonth;

    /** Currently viewed year. */
    private int $viewYear;

    /** Selected date (null if none selected). */
    private ?\DateTimeImmutable $selectedDate = null;

    /** Injected "today" reference (null = real wall-clock now). */
    private ?\DateTimeImmutable $today = null;

    /** dp-33: withoutToday() is a TRUE hide; withClockToday() restores the wall-clock marker. */
    private bool $todayHidden = false;

    /** Cursor grid index 0-41 (6 weeks × 7 days). */
    private int $cursorIndex = 0;

    /** Whether the date is currently being selected (cursor shown). */
    private bool $selecting = false;

    /** Range selection start date. */
    private ?\DateTimeImmutable $rangeStart = null;

    /** Range selection end date. */
    private ?\DateTimeImmutable $rangeEnd = null;

    /** Whether range selection mode is active. */
    private bool $rangeMode = false;

    /** Earliest selectable/visible date (null = unbounded below). */
    private ?\DateTimeImmutable $minDate = null;

    /** Latest selectable/visible date (null = unbounded above). */
    private ?\DateTimeImmutable $maxDate = null;

    /**
     * Configured render width, as stored by withWidth(). The intent is kept
     * verbatim; the renderer clamps into the visible band at draw time, so a
     * host sizing from a live terminal never needs a pre-validation dance.
     */
    private int $renderWidth = 21;

    /** Configured week-number column intent, as stored by withShowWeekNumbers(). */
    private bool $showWeekNumbers = false;

    /**
     * Weekday shown in the grid's LEFTMOST column, as stored by
     * withFirstDayOfWeek(): 0=Sun … 6=Sat, default 0.
     *
     * This is layout, not locale data. The `day.0`–`day.6` keys keep their
     * positional identity (index = PHP `date('w')`, so index 0 is always that
     * locale's Sunday name) and the rotation moves whole columns, so no
     * catalog can ever label a column with the wrong weekday.
     */
    private int $firstDayOfWeek = 0;

    /**
     * Sink for the unknown-key diagnostic (sdp-S03, sugar-datepicker-013).
     * null = the default `\error_log` path; otherwise a host callable that
     * receives the sanitized, bounded projection. PHP forbids a `callable`
     * property type, so the seam is stored untyped and validated instead by
     * the `?callable` signature of {@see withUnknownKeySink()}.
     *
     * @var (callable(string $sanitizedKey): void)|null
     */
    private $unknownKeySink = null;

    /** Styling (SGR ANSI codes). */
    private string $headerStyle        = '1;37';  // bold white
    private string $dayNameStyle       = '90';    // bright black
    private ?string $dayStyle          = null;    // plain day cells: ambient foreground
    private string $todayStyle         = '1;32';  // bold green
    private string $selectedStyle      = '1;36';  // bold cyan
    private string $selectedTodayStyle = '1;33';  // bold yellow
    private string $cursorStyle        = '7';     // reverse
    private string $rangeStyle         = '1;35';  // bold magenta (range highlight)
    private string $weekNumberStyle    = '90';    // bright black (week gutter)

    // -------------------------------------------------------------------------
    // i18n helpers
    // -------------------------------------------------------------------------

    /**
     * @param int $dow 0=Sun … 6=Sat
     */
    private static function dayName(int $dow): string
    {
        return Lang::t('day.' . $dow);
    }

    /**
     * @param int $month 1=Jan … 12=Dec
     */
    private static function monthName(int $month): string
    {
        return Lang::t('month.' . $month);
    }

    // -------------------------------------------------------------------------
    // Factory
    // -------------------------------------------------------------------------

    /**
     * Public constructor — kept as a house exception pending a v2 convergence
     * on private ctors; the docs advertise `DatePicker::new()` as the entry point.
     */
    public function __construct(?\DateTimeImmutable $time = null)
    {
        $t = $time ?? new \DateTimeImmutable();
        [$this->viewYear, $this->viewMonth] = self::flooredView(
            (int) $t->format('Y'),
            (int) $t->format('n'),
        );
        // Aim the cursor at the initial date when it falls inside the viewed
        // month (edit-existing-value integrations), else at the first valid
        // day — the picker never opens focus-invisible on an empty cell.
        $this->cursorIndex = $this->cursorForDate($t);
    }

    public static function new(?\DateTimeImmutable $time = null): self
    {
        return new self($time);
    }

    /**
     * Open the picker on an explicit calendar date — the positional-integer
     * twin of `new(new DateTimeImmutable(...))` for hosts that hold year,
     * month and day as DATA (a database row, a parsed user entry) rather than
     * as a date object. The result views the resolved month with the cursor on
     * the resolved day and carries NO selection: `at()` seeds the view, it does
     * not select, so `selectedDate()` stays null until Enter applies the cursor
     * date like it would on any freshly built picker.
     *
     * Normalisation law for $day (sdp-S17): an out-of-month day rolls through
     * the real calendar rather than being clamped to the month's edge, exactly
     * as PHP's own parser resolves the same wall date — `at(2026, 2, 30)` opens
     * March 2026 aimed at the 2nd, the very state the date-object spelling
     * reaches for that identical date. The two spellings of one intent must not
     * disagree, which is why this normalizes and does not clamp.
     * A $day below 1 walks backwards under the same law (`at(2026, 3, 0)` is
     * February 28th). A $day large enough to walk past December 9999 lands
     * inside the window only after the constructor's own view floor pulls it
     * back, and the cursor then falls to that month's first selectable day —
     * the never-focus-invisible law the constructor already follows.
     *
     * $month and $year are validated BEFORE the month is built: an unvalidated
     * month silently rolls into an adjacent period instead of failing loudly
     * (`!Y-m-d` reads '2026-13-01' as 2027-01-01), and a year outside the
     * 0001..9999 window cannot round-trip the strict four-digit grid encode the
     * renderer depends on — the same dp-32 boundary `assertRepresentableBound()`
     * holds the bounds setters to, stated here for the ints a caller passes in.
     *
     * @throws \InvalidArgumentException when $month is outside 1-12, or when
     *         $year lies outside the representable calendar window. Both
     *         messages name the offending value.
     */
    public static function at(int $year, int $month, int $day = 1): self
    {
        if ($month < 1 || $month > 12) {
            throw new \InvalidArgumentException(
                \sprintf('Month must be in 1-12, got: %d', $month)
            );
        }

        $firstOfMonth = \DateTimeImmutable::createFromFormat(
            '!Y-m-d', \sprintf('%04d-%02d-01', $year, $month)
        );
        // monthPos() is the window the view floor already uses, so the ceiling
        // and the floor are checked against one source of truth instead of a
        // second pair of literals; the false arm is the year 10000+ case the
        // four-digit encode cannot represent.
        if ($firstOfMonth === false
            || self::monthPos($firstOfMonth) < self::VIEW_FLOOR_POS
            || self::monthPos($firstOfMonth) > self::VIEW_CEILING_POS) {
            throw new \InvalidArgumentException(
                'year ' . $year . ' lies outside the representable calendar window 0001-01-01..9999-12-31'
            );
        }

        return new self($firstOfMonth->modify(($day - 1) . ' days'));
    }

    // -------------------------------------------------------------------------
    // Navigation
    // -------------------------------------------------------------------------

    public function goToPreviousMonth(): self
    {
        return $this->stepView(-1);
    }

    public function goToNextMonth(): self
    {
        return $this->stepView(1);
    }

    public function goToPreviousYear(): self
    {
        return $this->stepView(-12);
    }

    public function goToNextYear(): self
    {
        return $this->stepView(12);
    }

    /**
     * Step the viewed month by $deltaMonths, clamped to the calendar floor
     * (year >= 1) and to the [minDate, maxDate] month window when set.
     */
    private function stepView(int $deltaMonths): self
    {
        $clone = clone $this;
        [$clone->viewYear, $clone->viewMonth] = $this->boundedView(
            $this->viewYear,
            $this->viewMonth,
            $deltaMonths,
        );
        $clone->cursorIndex = $clone->clampedCursor($clone->cursorIndex);

        return $clone;
    }

    public function goToToday(): self
    {
        $today = $this->today();
        $clone = clone $this;
        [$clone->viewYear, $clone->viewMonth] = $this->boundedView(
            (int) $today->format('Y'),
            (int) $today->format('n'),
            0,
        );
        // Same law as setTime()/moveToDate() (dp-25): RE-AIM the cursor at
        // today's cell — carrying the previous month's index would leave it
        // on a different weekday column than the day we just navigated to.
        // A dimmed in-view today is still aimed (Enter there refuses, dp-09);
        // only an unaimable target (bounds suppressed today's month) falls
        // back to the view's first selectable day.
        $clone->cursorIndex = $clone->cursorForDate($today);

        return $clone;
    }

    /**
     * Clamp a target year/month (optionally shifted by $deltaMonths) into
     * the viewable window: never outside the configured min/max months, and
     * finally inside January 0001 .. December 9999 (symmetric calendar
     * edges — forward stepping at Dec 9999 no-ops exactly as backward
     * stepping no-ops at Jan 0001).
     *
     * The calendar floor/ceiling are applied LAST, after the bounds clamp,
     * so no bound or drift can drag the view out of the representable
     * window; the bounds setters already reject unrepresentable dates, this
     * is the defense-in-depth seam. Pure — reads only.
     *
     * @return array{0:int,1:int} [viewYear, viewMonth]
     */
    private function boundedView(int $year, int $month, int $deltaMonths = 0): array
    {
        $pos = $year * 12 + ($month - 1) + $deltaMonths;
        if ($this->minDate !== null) {
            $pos = \max($pos, self::monthPos($this->minDate));
        }
        if ($this->maxDate !== null) {
            $pos = \min($pos, self::monthPos($this->maxDate));
        }
        $pos = \min(self::VIEW_CEILING_POS, \max(self::VIEW_FLOOR_POS, $pos));

        return [intdiv($pos, 12), ($pos % 12) + 1];
    }

    /**
     * Clamp a raw year/month pair into the representable calendar window
     * (January 0001 .. December 9999) and a valid month. Used at
     * construction where no bounds exist yet.
     *
     * @return array{0:int,1:int} [viewYear, viewMonth]
     */
    private static function flooredView(int $year, int $month): array
    {
        $pos = $year * 12 + ($month - 1);
        $pos = \min(self::VIEW_CEILING_POS, \max(self::VIEW_FLOOR_POS, $pos));

        return [intdiv($pos, 12), ($pos % 12) + 1];
    }

    /** Month-window position encoding (year*12 + month-1) for a date. */
    private static function monthPos(\DateTimeImmutable $date): int
    {
        return (int) $date->format('Y') * 12 + ((int) $date->format('n') - 1);
    }

    // -------------------------------------------------------------------------
    // Selection bounds (min/max constraints)
    //
    // Bounds clamp navigation to the containing months and refuse selection
    // of dates outside them. Existing selections are NOT retroactively
    // cleared when a bound is tightened — the bounds govern future
    // navigation and selection only. All comparisons are made on the calendar
    // day (Y-m-d), never the absolute instant, so a bound expressed in one
    // zone and a probe in another agree when they show the same wall date.
    // -------------------------------------------------------------------------

    /**
     * Set the earliest selectable date. If the current view is before the
     * bound's month it is pulled back into the window.
     *
     * @throws \InvalidArgumentException if $min falls outside the
     *         representable calendar window, or after the current maxDate.
     */
    public function withMinDate(\DateTimeImmutable $min): self
    {
        self::assertRepresentableBound('minDate', $min);
        if ($this->maxDate !== null && self::dayKey($min) > self::dayKey($this->maxDate)) {
            throw new \InvalidArgumentException('minDate must not be after maxDate');
        }

        return $this->withBounds($min, $this->maxDate);
    }

    /** Remove the lower selection bound. */
    public function withoutMinDate(): self
    {
        return $this->withBounds(null, $this->maxDate);
    }

    /**
     * Set the latest selectable date. If the current view is after the
     * bound's month it is pulled back into the window.
     *
     * @throws \InvalidArgumentException if $max falls outside the
     *         representable calendar window, or before the current minDate.
     */
    public function withMaxDate(\DateTimeImmutable $max): self
    {
        self::assertRepresentableBound('maxDate', $max);
        if ($this->minDate !== null && self::dayKey($max) < self::dayKey($this->minDate)) {
            throw new \InvalidArgumentException('maxDate must not be before minDate');
        }

        return $this->withBounds($this->minDate, $max);
    }

    /**
     * Fail-fast on bounds the component can never honour (dp-32): a date
     * outside 0001-01-01 .. 9999-12-31 either floors the view into an
     * all-dim dead month (zero dates, MySQL-era rows) or degrades the grid
     * past the `!Y-m-d` four-digit encode. The window is parseable at this
     * boundary so every internal seam can trust it.
     */
    private static function assertRepresentableBound(string $label, \DateTimeImmutable $date): void
    {
        $year = (int) $date->format('Y');
        if ($year < 1 || $year > 9999) {
            throw new \InvalidArgumentException(
                $label . ' ' . $date->format('Y-m-d') . ' lies outside the representable calendar window 0001-01-01..9999-12-31'
            );
        }
    }

    /** Remove the upper selection bound. */
    public function withoutMaxDate(): self
    {
        return $this->withBounds($this->minDate, null);
    }

    public function minDate(): ?\DateTimeImmutable
    {
        return $this->minDate;
    }

    public function maxDate(): ?\DateTimeImmutable
    {
        return $this->maxDate;
    }

    /** Whether $date lies inside the configured bounds (inclusive). */
    public function inBounds(\DateTimeImmutable $date): bool
    {
        $d = self::dayKey($date);
        if ($this->minDate !== null && $d < self::dayKey($this->minDate)) {
            return false;
        }

        return !($this->maxDate !== null && $d > self::dayKey($this->maxDate));
    }

    /**
     * The date an Enter on the CURRENT cursor state would attempt to apply:
     * the cursor date, or null on a blank lead-in/trailing cell — the
     * single-mode first-of-month fallback was retired in dp-26 so both modes
     * treat the blank cell identically (refuse, announce). Pure query over
     * current state (dp-09 refusal seam), which is exactly what
     * {@see selectDate()} and {@see handleRangeEnter()} act on.
     */
    public function selectionTarget(): ?\DateTimeImmutable
    {
        return $this->dateAtCursor();
    }

    /**
     * Why a bare Enter on the CURRENT cursor state would be refused, or null
     * when it would apply (dp-09, symmetric for both modes by dp-26).
     * Vocabulary mirrors PickerEvent::SELECTION_REFUSED payloads:
     * `out_of_bounds` (dimmed day under cursor) and `empty_cell` (blank
     * lead-in/trailing cell — Enter there never selects a distant day).
     */
    public function selectionRefusal(): ?string
    {
        $target = $this->selectionTarget();
        if ($target !== null && $this->inBounds($target)) {
            return null;
        }

        return $this->dateAtCursor() !== null ? 'out_of_bounds' : 'empty_cell';
    }

    /**
     * Stable calendar-day key (Y as 4 digits + m + d) for timezone-safe
     * comparison: two dates showing the same wall date compare equal
     * regardless of the zone each \DateTimeImmutable carries.
     */
    private static function dayKey(\DateTimeImmutable $date): int
    {
        return (int) $date->format('Ymd');
    }

    /** Shared write path for the bound setters; re-clamps the view. */
    private function withBounds(?\DateTimeImmutable $min, ?\DateTimeImmutable $max): self
    {
        $clone = clone $this;
        $clone->minDate = $min;
        $clone->maxDate = $max;
        [$clone->viewYear, $clone->viewMonth] = $clone->boundedView($clone->viewYear, $clone->viewMonth);
        $clone->cursorIndex = $clone->clampedCursor($clone->cursorIndex);

        return $clone;
    }

    /**
     * Pin the "today" reference (testability). Default (unset) uses the
     * real wall-clock now, so production behavior is unchanged. Pinning also
     * un-hides the marker if withoutToday() had hidden it (dp-33).
     */
    public function withToday(\DateTimeImmutable $today): self
    {
        $clone = clone $this;
        $clone->today = $today;
        $clone->todayHidden = false;

        return $clone;
    }

    /**
     * Hide the today marker entirely (dp-33 honest semantics): no cell renders
     * with the today/selected-today style until `withClockToday()` restores
     * the wall-clock anchor or `withToday()` pins a new one — the resolved
     * anchor itself stays readable through `today()`, the marker state
     * through `todayHidden()`. Navigation by `goToToday()` still works while
     * hidden — the date exists, only the marker is off.
     */
    public function withoutToday(): self
    {
        $clone = clone $this;
        $clone->today = null;
        $clone->todayHidden = true;

        return $clone;
    }

    /**
     * Follow the real wall clock as "today" again after withoutToday() — the
     * state a freshly built picker starts in. The marker re-reads the clock on
     * every render, so a session crossing midnight silently repaints a
     * different today (no tick source, by design; dp-33 documentation flip).
     */
    public function withClockToday(): self
    {
        $clone = clone $this;
        $clone->today = null;
        $clone->todayHidden = false;

        return $clone;
    }

    /** True while the today marker is hidden by withoutToday() (dp-33). */
    public function todayHidden(): bool
    {
        return $this->todayHidden;
    }

    /**
     * The RESOLVED "today" anchor: the `withToday()` pin when one is set,
     * the real wall-clock now otherwise (dp-33, sugar-datepicker-035). This
     * is the public mirror of the internal precedence, which is last-call
     * wins across the three setters — `withToday()` pins, `withoutToday()`
     * drops the pin and hides the marker, `withClockToday()` drops the pin
     * and follows the clock again. A hidden picker still resolves an anchor
     * here (the date exists; only the marker is off) — the marker state
     * lives in `todayHidden()`, so a host labelling its own "Jump to today"
     * button never has to re-derive the pin/hide/clock truth itself.
     */
    public function today(): \DateTimeImmutable
    {
        return $this->today ?? new \DateTimeImmutable();
    }

    public function setTime(\DateTimeImmutable $t): self
    {
        $clone = clone $this;
        [$clone->viewYear, $clone->viewMonth] = $clone->boundedView(
            (int) $t->format('Y'),
            (int) $t->format('n'),
        );
        $clone->cursorIndex = $clone->cursorForDate($t);

        return $clone;
    }

    /**
     * Aim the cursor at an arbitrary date (the edit-existing-value recipe):
     * when $date falls inside the currently viewed month the cursor lands on
     * its cell; otherwise the view is unchanged and the cursor is re-aimed
     * at the viewed month's FIRST SELECTABLE day (min/max consulted via
     * firstValidIndex — the same "aim or reset to first valid" law the
     * constructor and setTime follow). The cursor never keeps a stale
     * position on an out-of-month jump: an off-screen cursor is worse than
     * a reset one. Immutable.
     */
    public function moveToDate(\DateTimeImmutable $date): self
    {
        $clone = clone $this;
        $clone->cursorIndex = $clone->cursorForDate($date);

        return $clone;
    }

    // -------------------------------------------------------------------------
    // Cursor movement
    //
    // NOTE: Cursor navigation is GRID-INDEX based (0-41), not date-based like
    // upstream bubbles/calendar (which uses DateTimeImmutable cursor). When at
    // the first selectable day and pressing Left, the cursor steps into the
    // lead-in (empty or dimmed) and stays there (no month-boundary wrap); the
    // same on the trailing edge. Arrow keys therefore CAN rest on empty or
    // dimmed cells — Enter there is REFUSED in every mode (dp-26 retired the
    // single-mode first-of-month fallback), announced as selection_refused
    // through the Model — while Home and
    // End always land on a SELECTABLE day (dp-11: min/max consulted).
    // This is an architectural difference from upstream.
    //
    // A withFirstDayOfWeek() rotation leaves this law untouched: it moves the
    // DATES under the indices, not the indices, so Left/Right are still one day
    // and Up/Down one week for every week start. The setter re-aims the cursor
    // so it keeps pointing at the same date after the rotation.
    // -------------------------------------------------------------------------

    public function moveCursorLeft(): self
    {
        $clone = clone $this;
        $clone->cursorIndex = \max(0, $clone->cursorIndex - 1);

        return $clone;
    }

    public function moveCursorRight(): self
    {
        $clone = clone $this;
        $clone->cursorIndex = \min(self::DAY_INDEX_MAX, $clone->cursorIndex + 1);

        return $clone;
    }

    public function moveCursorUp(): self
    {
        $clone = clone $this;
        $clone->cursorIndex = \max(0, $clone->cursorIndex - self::DAYS_IN_WEEK);

        return $clone;
    }

    public function moveCursorDown(): self
    {
        $clone = clone $this;
        $clone->cursorIndex = \min(self::DAY_INDEX_MAX, $clone->cursorIndex + self::DAYS_IN_WEEK);

        return $clone;
    }

    // -------------------------------------------------------------------------
    // Selection
    // -------------------------------------------------------------------------

    /**
     * Enter selection mode and set the selected date to the cursor date.
     *
     * Early exit: Enter on a BLANK lead-in/trailing cell is refused in every
     * mode (dp-26 — the single-mode first-of-month fallback that could select
     * a day up to six cells away is retired), and a dimmed out-of-bounds day
     * is refused too. The receiver is returned unchanged (same reference,
     * not a copy); the Model surfaces the refusal as a SELECTION_REFUSED
     * event with reason out_of_bounds / empty_cell.
     */
    public function selectDate(): self
    {
        $date = $this->dateAtCursor();
        if ($date === null || !$this->inBounds($date)) {
            return $this;
        }

        $clone = clone $this;
        $clone->selecting = true;
        $clone->selectedDate = $date;

        return $clone;
    }

    /**
     * Clear selection / exit selection mode.
     */
    public function clearDate(): self
    {
        $clone = clone $this;
        $clone->selecting = false;
        $clone->selectedDate = null;

        return $clone;
    }

    public function toggleSelection(): self
    {
        return $this->selecting ? $this->clearDate() : $this->selectDate();
    }

    // -------------------------------------------------------------------------
    // Range selection
    // -------------------------------------------------------------------------

    public function withRangeMode(bool $mode): self
    {
        $clone = clone $this;
        $clone->rangeMode = $mode;
        if (!$mode) {
            $clone->rangeStart = null;
            $clone->rangeEnd = null;
        }

        return $clone;
    }

    public function rangeStart(): ?\DateTimeImmutable
    {
        return $this->rangeStart;
    }

    public function rangeEnd(): ?\DateTimeImmutable
    {
        return $this->rangeEnd;
    }

    public function isRangeMode(): bool
    {
        return $this->rangeMode;
    }

    /**
     * Preset both range endpoints programmatically (dp-19,
     * sugar-datepicker-021): restores a saved [from, to] pair without
     * keystroke simulation — the fragile path that had to survive bounds,
     * clamps and month arithmetic by accident.
     *
     * This does NOT enable range mode — pair it with
     * {@see withRangeMode}(true). The asymmetry is deliberate: toggling the
     * mode off clears the endpoints, so a setter that also toggled the mode
     * would give two methods joint ownership of the same transition.
     *
     * Both endpoints must lie inside the current min/max bounds and must not
     * be crossed ($end, when given, on or after $start — compared on the
     * calendar day), mirroring the bounds setters' throw-early law. A null
     * $start clears BOTH endpoints (the programmatic twin of Escape's
     * full-clear), ignoring $end.
     *
     * Why this refuses a crossed pair while the second Enter of keystroke
     * selection NORMALIZES one: the Enter path preserves wire behaviour of
     * existing UIs; withRange is a data boundary — a crossed pair arriving
     * programmatically is caller corruption, and fail-fast is the house law
     * there (parse, don't validate).
     *
     * @throws \InvalidArgumentException naming the offending date
     */
    public function withRange(?\DateTimeImmutable $start, ?\DateTimeImmutable $end = null): self
    {
        if ($start === null) {
            $clone = clone $this;
            $clone->rangeStart = null;
            $clone->rangeEnd = null;

            return $clone;
        }

        if (!$this->inBounds($start)) {
            throw new \InvalidArgumentException('range start ' . $start->format('Y-m-d') . ' lies outside the configured bounds');
        }

        if ($end !== null) {
            if (!$this->inBounds($end)) {
                throw new \InvalidArgumentException('range end ' . $end->format('Y-m-d') . ' lies outside the configured bounds');
            }
            if (self::dayKey($end) < self::dayKey($start)) {
                throw new \InvalidArgumentException(
                    'range end ' . $end->format('Y-m-d') . ' must not be before range start ' . $start->format('Y-m-d')
                );
            }
        }

        $clone = clone $this;
        $clone->rangeStart = $start;
        $clone->rangeEnd = $end;

        return $clone;
    }

    /**
     * Route the unknown-key diagnostic to a host sink instead of the default
     * `\error_log` (sdp-S03, sugar-datepicker-013). The callable receives the
     * SAME sanitized, bounded projection the default sink logs — control, NUL
     * and ESC bytes dotted out and the result capped at 64 characters — never
     * the raw key, so forwarding it into a host logger cannot be fed a log
     * injection through a keystroke. Pass null to restore the error_log
     * default. Immutable: the receiver is untouched.
     *
     * @param (callable(string $sanitizedKey): void)|null $sink
     */
    public function withUnknownKeySink(?callable $sink): self
    {
        $clone = clone $this;
        $clone->unknownKeySink = $sink;

        return $clone;
    }

    /**
     * Handle keyboard navigation and selection (single AND range mode).
     *
     * Arrow keys: move cursor (grid clamp, no month-boundary wrap)
     * Enter:      range mode — set range start (first press) or range end
     *             (second press); single mode — select the highlighted date
     *             (same semantics as SelectDate(): blank cells and dimmed
     *             out-of-bounds days are refused in BOTH modes, dp-26)
     * Escape / esc: range mode — clear the range; single mode — clear the
     *             selection (same as ClearDate()); both spellings act (dp-18
     *             accepts the core spelling alongside the BC 'esc' wire value)
     * Home/End:   jump to the first / last SELECTABLE day of the viewed month
     *             (min/max are consulted: the jump scans past dimmed days;
     *             a whole month outside the window leaves the cursor in place)
     * PgUp/PgDn:  step the viewed month back/forward (dp-10), clamped to the
     *             bound months by withMinDate()/withMaxDate()
     *
     * An unrecognized key returns the receiver UNCHANGED (no state change) but
     * is not side-effect-free: it reports the event to the unknown-key sink —
     * the default `\error_log` of `datepicker: unknown key …`, or the host
     * callable installed with {@see withUnknownKeySink()} — so a typo is loud
     * at integration time. The key is sanitized and bounded before it reaches
     * any sink (control/NUL/ESC bytes dotted out, capped at 64 chars — see
     * {@see logUnknownKey()}); no throw: the widget never fails a caller for an
     * unrecognised binding. A refused selection likewise returns state-equal
     * results at this surface — the non-TEA channel cannot announce; the TEA
     * Model records PickerEvent::SELECTION_REFUSED for the same attempt.
     * Callers must compare on state, not object identity, to detect a no-op.
     */
    public function handleKey(string $key): self
    {
        if ($key === self::KEY_LEFT) {
            return $this->moveCursorLeft();
        }
        if ($key === self::KEY_RIGHT) {
            return $this->moveCursorRight();
        }
        if ($key === self::KEY_UP) {
            return $this->moveCursorUp();
        }
        if ($key === self::KEY_DOWN) {
            return $this->moveCursorDown();
        }
        if ($key === self::KEY_HOME) {
            return $this->jumpToFirstValidDay();
        }
        if ($key === self::KEY_END) {
            return $this->jumpToLastValidDay();
        }
        if ($key === self::KEY_PAGE_UP) {
            return $this->goToPreviousMonth();
        }
        if ($key === self::KEY_PAGE_DOWN) {
            return $this->goToNextMonth();
        }
        if ($key === self::KEY_ENTER) {
            return $this->rangeMode
                ? $this->handleRangeEnter()
                : $this->selectDate();
        }
        if ($key === self::KEY_ESCAPE || $key === self::KEY_ESCAPE_ALT) {
            if ($this->rangeMode) {
                $clone = clone $this;
                $clone->rangeStart = null;
                $clone->rangeEnd = null;

                return $clone;
            }

            return $this->clearDate();
        }

        // Unknown key: loud at integration, state-safe at runtime. The key is
        // sanitized and bounded before it reaches any sink (sdp-S03).
        $this->logUnknownKey($key);

        return $this;
    }

    private function jumpToFirstValidDay(): self
    {
        $clone = clone $this;
        $clone->cursorIndex = $clone->firstValidIndex();

        return $clone;
    }

    private function jumpToLastValidDay(): self
    {
        $clone = clone $this;
        $clone->cursorIndex = $clone->lastValidIndex();

        return $clone;
    }

    private function handleRangeEnter(): self
    {
        $date = $this->dateAtCursor();
        if ($date === null || !$this->inBounds($date)) {
            // Early exit: empty cell or out-of-bounds date cannot anchor a range.
            return $this;
        }

        $clone = clone $this;

        if ($this->rangeStart === null) {
            $clone->rangeStart = $date;
            $clone->rangeEnd = null;
        } elseif ($this->rangeEnd === null) {
            // Set end to cursor date; ensure start <= end
            if (self::dayKey($date) < self::dayKey($this->rangeStart)) {
                $clone->rangeEnd = $this->rangeStart;
                $clone->rangeStart = $date;
            } else {
                $clone->rangeEnd = $date;
            }
        } else {
            // Both set — start fresh
            $clone->rangeStart = $date;
            $clone->rangeEnd = null;
        }

        return $clone;
    }

    /**
     * Project an unknown key onto its sanitized, bounded form and hand it to
     * the configured sink. The prefix `datepicker: unknown key ` is the default
     * sink's pinned wire text (dp-18); the projection — what a host sink
     * receives — is the sanitized key alone.
     */
    private function logUnknownKey(string $key): void
    {
        // Every byte outside printable ASCII (NUL, ESC, control, DEL and the
        // whole non-ASCII range) becomes '.', so a keystroke can never forge a
        // log line or smuggle an escape sequence; the result is then capped at
        // 64 characters so a megabyte of typed junk cannot flood the sink.
        $projection = substr(preg_replace('/[^\x20-\x7e]/', '.', $key), 0, 64);

        if ($this->unknownKeySink === null) {
            \error_log('datepicker: unknown key ' . $projection);

            return;
        }

        ($this->unknownKeySink)($projection);
    }

    // -------------------------------------------------------------------------
    // Queries
    // -------------------------------------------------------------------------

    public function selectedDate(): ?\DateTimeImmutable
    {
        return $this->selectedDate;
    }

    public function isSelecting(): bool
    {
        return $this->selecting;
    }

    public function cursorIndex(): int
    {
        return $this->cursorIndex;
    }

    public function viewMonth(): int
    {
        return $this->viewMonth;
    }

    public function viewYear(): int
    {
        return $this->viewYear;
    }

    /**
     * Get the date at the current cursor position, or null when the cursor
     * sits on an empty cell (before the 1st of the month or past the last
     * day in the 6×7 grid).
     *
     * Delegates to Navigation::gridIndexToDate() with this picker's week start,
     * so the index is read as a cell of the ROTATED grid the host sees. The
     * constructor and SetTime floor the view year to >= 1 and clamp the month
     * to 1-12, so the delegated call never receives out-of-range input and
     * cannot throw.
     */
    public function dateAtCursor(): ?\DateTimeImmutable
    {
        return Navigation::gridIndexToDate(
            $this->cursorIndex,
            $this->viewMonth,
            $this->viewYear,
            $this->firstDayOfWeek,
        );
    }

    /**
     * Map a character coordinate in a rendered view to the date under it, or
     * null (dp-34). This is the click-to-select seam: a host that receives
     * mouse cells from its framework hits them here instead of reimplementing
     * the grid math — no cell is ever "selected" by a coordinate that renders
     * a blank lead-in/trailing cell, a header, the day-name row, the separator,
     * or out-of-grid padding. NEVER throws.
     *
     * Columns are counted on a view of $this (same week-column geometry the
     * week flag state or argument selects, same first-day-of-week rotation
     * withFirstDayOfWeek() set); the total width only stretches header/padding
     * rows, never the seven-cell band, so it cannot change a hit outcome.
     * Zone-marking (which cells are clickable chrome vs content) stays
     * host-side — this helper only answers "what day is at (col,row)".
     */
    public function hitTest(int $col, int $row, ?bool $showWeekNumbers = null): ?\DateTimeImmutable
    {
        $showWeekNumbers ??= $this->showWeekNumbers;

        // Rows: 0 header, 1 day-names, 2 separator; 3-8 are week rows.
        if ($row < 3 || $row > 8) {
            return null;
        }

        $weekColWidth = $showWeekNumbers ? self::WEEK_COL_CHARS : 0;
        $gridCol      = intdiv($col - $weekColWidth, self::CELL_CHARS);
        if ($col < $weekColWidth || $gridCol < 0 || $gridCol >= self::DAYS_IN_WEEK) {
            return null;
        }

        // Shared grid law (Navigation::gridIndexToDate): blanks are null, and
        // the view is floored to a representable month, so this cannot throw.
        // The column is read under the picker's week start — the same rotation
        // view() painted — so a coordinate always answers the day drawn there.
        return Navigation::gridIndexToDate(
            ($row - 3) * self::DAYS_IN_WEEK + $gridCol,
            $this->viewMonth,
            $this->viewYear,
            $this->firstDayOfWeek,
        );
    }

    private function firstOfViewMonth(): ?\DateTimeImmutable
    {
        // Leading "!" zeroes time-of-day so cursor dates are at 00:00:00
        // instead of inheriting the current wall clock from createFromFormat.
        $d = \DateTimeImmutable::createFromFormat(
            '!Y-m-d', \sprintf('%04d-%02d-01', $this->viewYear, $this->viewMonth)
        );
        return $d === false ? null : $d;
    }

    /**
     * Blank lead-in cells before the 1st of the viewed month, under THIS
     * picker's week start. Every grid-index arm (buildCells, gridIndexOf,
     * edgeIndex, clampedCursor, isoWeekNumber) reads its offset here, and the
     * law itself is single-sourced in {@see Navigation::leadInCells()}: the
     * picker never keeps a second copy that could drift from the one
     * dateAtCursor()/hitTest() delegate to.
     */
    private function leadInCells(\DateTimeImmutable $firstOfMonth): int
    {
        return Navigation::leadInCells(
            (int) $firstOfMonth->format('w'),
            $this->firstDayOfWeek,
        );
    }

    /**
     * Grid index of the day-number within the viewed month, or null when the
     * date is not in this month (so the cursor cannot be aimed at it).
     */
    private function gridIndexOf(?\DateTimeImmutable $date): ?int
    {
        if ($date === null) {
            return null;
        }
        if ((int) $date->format('n') !== $this->viewMonth || (int) $date->format('Y') !== $this->viewYear) {
            return null;
        }
        $firstOfMonth = $this->firstOfViewMonth();
        if ($firstOfMonth === null) {
            return null;
        }
        return $this->clampedCursor(
            $this->leadInCells($firstOfMonth) + (int) $date->format('j') - 1,
        );
    }

    /** Cursor index for a seed date: its cell if in-month, else the first selectable day. */
    private function cursorForDate(?\DateTimeImmutable $date): int
    {
        return $this->gridIndexOf($date) ?? $this->firstValidIndex();
    }

    /**
     * Grid index of the viewed month's first SELECTABLE day — day 1 scanned
     * forward through inBounds() until min/max accept it. A jump therefore
     * never parks the cursor on a dimmed out-of-bounds day. When the entire
     * viewed month lies outside the window the cursor stays where it is (the
     * old grid-valid landing place is unreachable then anyway: navigation
     * clamps month stepping to the bound months).
     */
    private function firstValidIndex(): int
    {
        return $this->edgeIndex(true);
    }

    /**
     * Grid index of the viewed month's last SELECTABLE day — day N scanned
     * backward through inBounds(). Same whole-month-out fallback as
     * {@see firstValidIndex()}: current cursor.
     */
    private function lastValidIndex(): int
    {
        return $this->edgeIndex(false);
    }

    /** Shared scan for the first/last selectable day-cell of the viewed month. */
    private function edgeIndex(bool $fromStart): int
    {
        $firstOfMonth = $this->firstOfViewMonth();
        if ($firstOfMonth === null) {
            // Defensive: flooredView keeps year>=1/month 1-12, so this is
            // unreachable in practice. Leaving the cursor in place beats
            // aiming it at a cell this helper knows nothing about.
            return $this->cursorIndex;
        }
        $lead        = $this->leadInCells($firstOfMonth);
        $daysInMonth = (int) $firstOfMonth->format('t');

        for ($i = 0; $i < $daysInMonth; $i++) {
            $day = $fromStart ? $i + 1 : $daysInMonth - $i;
            $date = \DateTimeImmutable::createFromFormat(
                '!Y-m-d', \sprintf('%04d-%02d-%02d', $this->viewYear, $this->viewMonth, $day)
            );
            if ($date !== false && $this->inBounds($date)) {
                return $this->clampedCursor($lead + $day - 1);
            }
        }

        return $this->cursorIndex;
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    /**
     * Exact total width the renderer will produce for the given intent,
     * following the SAME clamp path view() takes — the predictable oracle
     * behind the silent-clamp contract (dp-23, sugar-datepicker-026).
     * Null arguments fall back to the stored withWidth()/
     * withShowWeekNumbers() state, so `renderWidth()` answers "what will
     * my argless view() measure?" for TEA hosts.
     */
    public function renderWidth(?int $width = null, ?bool $showWeekNumbers = null): int
    {
        $width ??= $this->renderWidth;
        $showWeekNumbers ??= $this->showWeekNumbers;
        $weekColWidth = $showWeekNumbers ? self::WEEK_COL_CHARS : 0;
        $minTotal = self::MIN_TOTAL_WIDTH + $weekColWidth;

        return \max($minTotal, \min(self::MAX_TOTAL_WIDTH, $width + $weekColWidth));
    }

    /**
     * Render the date-picker view as an ANSI string using a Buffer.
     *
     * @param ?int $width    Requested calendar-area width in characters.
     *                      Null (default) falls back to the withWidth() state
     *                      intent, so the argless Core\Model contract renders
     *                      the configured grid. The TOTAL buffer width
     *                      (calendar area + the optional 4-cell week column)
     *                      is clamped into [natural, 63]: the floor
     *                      guarantees all seven day columns stay visible
     *                      (21 without a week column, 25 with one); the
     *                      ceiling is 63. Widths outside that band are
     *                      silently clamped, never rejected.
     * @param ?bool $showWeekNumbers Show ISO week number column on the left.
     *                      Null (default) falls back to the
     *                      withShowWeekNumbers() state intent.
     * @see renderWidth() for the exact total this clamp produces.
     */
    public function view(?int $width = null, ?bool $showWeekNumbers = null): string
    {
        $width ??= $this->renderWidth;
        $showWeekNumbers ??= $this->showWeekNumbers;
        $weekColWidth = $showWeekNumbers ? self::WEEK_COL_CHARS : 0;
        $totalWidth = $this->renderWidth($width, $showWeekNumbers);
        $height = 9; // header + day-names + sep + 6 week rows

        $buffer = Buffer::builder($totalWidth, $height);

        // Row 0: header via the locale template (dp-15) so year-first locales
        // can reorder without patching code; en renders "May 2026" exactly as
        // the pre-template byte string. Budget = the calendar
        // area (total width minus the week column); at the natural 21 floor
        // that leaves "September 2026" room, and a fatter locale clips on
        // width instead of bleeding over the day-name row's columns.
        $headerText = Lang::t('header', [
            'month' => self::monthName($this->viewMonth),
            'year'  => (string) $this->viewYear,
        ]);
        $headerText = Width::truncate($headerText, $totalWidth - $weekColWidth);
        $this->placeStringAt($buffer, $weekColWidth, 0, $headerText, $this->sgrToBufferStyle($this->headerStyle));

        // Row 1: day-name row. Each name is clamped to its own 3-column
        // slot (the locale budget, see lang/*.php contract): an oversized
        // translation degrades cosmetically (a clip) instead of
        // sequentially overwriting the NEXT header column. Slot $slot shows
        // the weekday the rotated grid puts in that column, so the labels
        // always travel with the day cells beneath them; at the default week
        // start this is day.0 … day.6 left to right, exactly the pre-knob row.
        for ($slot = 0; $slot < self::DAYS_IN_WEEK; $slot++) {
            $col = $weekColWidth + $slot * self::CELL_CHARS; // 3-char cells
            $dow = ($this->firstDayOfWeek + $slot) % self::DAYS_IN_WEEK;
            $dayName = Width::truncate(self::dayName($dow), self::CELL_CHARS);
            $this->placeStringAt($buffer, $col, 1, $dayName, $this->sgrToBufferStyle($this->dayNameStyle));
        }

        // Row 2: separator
        for ($col = $weekColWidth; $col < $totalWidth; $col++) {
            $buffer->setCellAt($col, 2, Cell::new('─'));
        }

        // Rows 3-8: week rows — rebuild the 42-cell grid on every render.
        // View() is a pure query: it must not mutate $this (a memoised cache
        // broke immutability, since two callers sharing an instance would see
        // each other's writes). O(42) is negligible, so we recompute instead.
        $cells = $this->buildCells();

        for ($week = 0; $week < 6; $week++) {
            $row = 3 + $week;

            // Optional week number column — omitted on rows with no in-month
            // day (a ghost week number over an all-blank row is meaningless).
            if ($showWeekNumbers && $this->weekRowHasDay($cells, $week)) {
                $weekNum = $this->isoWeekNumber($week);
                $this->placeStringAt($buffer, 0, $row, $weekNum, $this->sgrToBufferStyle($this->weekNumberStyle));
            }

            // Day cells — each day is a 2-char number centered in a 3-char cell
            for ($dow = 0; $dow < self::DAYS_IN_WEEK; $dow++) {
                $idx = $week * self::DAYS_IN_WEEK + $dow;
                [$plain, $style] = $cells[$idx] ?? ['  ', null];
                if ($plain === '  ' && $style === null) {
                    continue;
                }
                $col = $weekColWidth + $dow * self::CELL_CHARS;
                $this->placeStringAt($buffer, $col, $row, $plain, $style);
            }
        }

        return $buffer->toBuffer()->toAnsi();
    }

    /** Whether a displayed week row (0-5) contains at least one real day. */
    private function weekRowHasDay(array $cells, int $week): bool
    {
        for ($dow = 0; $dow < self::DAYS_IN_WEEK; $dow++) {
            $idx = $week * self::DAYS_IN_WEEK + $dow;
            if (isset($cells[$idx]) && \trim($cells[$idx][0]) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute the ISO week number for a given grid row (0-5).
     *
     * A displayed row is a week that can start on any weekday (the
     * withFirstDayOfWeek() knob; default Sunday), but ISO weeks run Monday to
     * Sunday, so a row can straddle two of them: under a Sunday start the
     * row's Sunday belongs to the PRECEDING ISO week, and reading the number
     * off that first cell under-labels the row by one. The row is therefore
     * labelled by its THURSDAY — ISO 8601's own week identifier (the week
     * containing a year's first Thursday is week 1), and the one weekday that
     * always lands in the ISO week the majority of a 7-day row shares, for
     * every legal start. The pre-knob code read the Wednesday instead: the two
     * are the same ISO week for all starts but one, so the Sunday default (and
     * the goldens) are byte-identical either way, while a Thursday-start row
     * would otherwise be labelled by its 3-day Monday tail instead of its
     * 4-day Thursday head.
     *
     * @param int $weekRow 0-based week row index (0 = first week displayed)
     */
    private function isoWeekNumber(int $weekRow): string
    {
        // Compute the date of the first day shown in this week row
        $firstOfMonth = $this->firstOfViewMonth();
        if ($firstOfMonth === null) {
            return '   ';
        }
        $lead = $this->leadInCells($firstOfMonth);
        // %+d forces an explicit sign: for week row 0 the offset is negative
        // (step back to the row's first cell, before the 1st). String-
        // concatenating "+" with a negative int yields the malformed
        // "+-4 days", which PHP mis-parses as +4, shifting every week number a
        // full week forward.
        $startOfWeekRow = $firstOfMonth->modify(
            \sprintf('%+d days', -$lead + $weekRow * self::DAYS_IN_WEEK)
        );
        // ISO week representative: the Thursday of this displayed row, which
        // sits at cell (4 - start) mod 7 of it. At the Sunday default that
        // offset is 4 — one day later than the pre-knob Wednesday anchor, and
        // in the same ISO week, so the printed number is unchanged.
        $midWeek = $startOfWeekRow->modify(\sprintf(
            '+%d days',
            (4 - $this->firstDayOfWeek + self::DAYS_IN_WEEK) % self::DAYS_IN_WEEK,
        ));

        $isoWeek = (int) $midWeek->format('W');
        return \sprintf('%2d ', $isoWeek);
    }

    // -------------------------------------------------------------------------
    // Styling helpers
    // -------------------------------------------------------------------------

    public function withHeaderStyle(string $s): self
    {
        self::assertSgr($s);
        $clone = clone $this;
        $clone->headerStyle = $s;

        return $clone;
    }

    public function withDayNameStyle(string $s): self
    {
        self::assertSgr($s);
        $clone = clone $this;
        $clone->dayNameStyle = $s;

        return $clone;
    }

    /**
     * Style for the plain day cells — the unselected, non-today, non-range
     * bulk of the grid, upstream's base-cell `Text` slot. The default null
     * leaves those cells on the terminal's ambient foreground, so a picker
     * that never calls this setter renders byte-identically; null (or the
     * empty string, as in every other slot) clears a configured style back
     * to ambient.
     */
    public function withDayStyle(?string $s): self
    {
        if ($s !== null) {
            self::assertSgr($s);
        }
        $clone = clone $this;
        $clone->dayStyle = $s;

        return $clone;
    }

    public function withTodayStyle(string $s): self
    {
        self::assertSgr($s);
        $clone = clone $this;
        $clone->todayStyle = $s;

        return $clone;
    }

    public function withSelectedStyle(string $s): self
    {
        self::assertSgr($s);
        $clone = clone $this;
        $clone->selectedStyle = $s;

        return $clone;
    }

    public function withSelectedTodayStyle(string $s): self
    {
        self::assertSgr($s);
        $clone = clone $this;
        $clone->selectedTodayStyle = $s;

        return $clone;
    }

    public function withCursorStyle(string $s): self
    {
        self::assertSgr($s);
        $clone = clone $this;
        $clone->cursorStyle = $s;

        return $clone;
    }

    public function withRangeStyle(string $s): self
    {
        self::assertSgr($s);
        $clone = clone $this;
        $clone->rangeStyle = $s;

        return $clone;
    }

    /**
     * Style for the ISO week-number gutter. The default `'90'` reproduces the
     * literal the renderer hardcoded before this slot existed, so a picker
     * that never calls this setter renders byte-identically.
     */
    public function withWeekNumberStyle(string $s): self
    {
        self::assertSgr($s);
        $clone = clone $this;
        $clone->weekNumberStyle = $s;

        return $clone;
    }

    /**
     * Configure the render width used by view() and Model::view() whenever no
     * explicit width argument is passed. The intent is stored as given — the
     * renderer clamps into the visible band at draw time (a host sizing from
     * a live terminal may set anything; it will never be rejected).
     */
    public function withWidth(int $width): self
    {
        $clone = clone $this;
        $clone->renderWidth = $width;

        return $clone;
    }

    /**
     * Configure whether the ISO week-number column renders by default. As
     * with withWidth(), this is the state-side default; an explicit
     * view($width, $showWeekNumbers) argument still wins per call.
     */
    public function withShowWeekNumbers(bool $show): self
    {
        $clone = clone $this;
        $clone->showWeekNumbers = $show;

        return $clone;
    }

    /**
     * Configure which weekday the grid's leftmost column shows — the week
     * start. 0=Sun … 6=Sat, default 0 (Sunday).
     *
     * An extension, not a parity restoration: the design antecedent is
     * Sunday-only, so there is no upstream arm to mirror. What it closes is
     * this lib's own ship precondition (lang/en.php named the knob before any
     * Monday-first locale shipped) — a German or French host can now open its
     * week on Monday while its catalog keeps the positional Sunday-first key
     * domain intact.
     *
     * Coercion: out-of-range values CLAMP to the nearest legal weekday
     * (`-3` → 0, `9` → 6), never wrap and never throw — the same law
     * withWidth() follows for its band. The stored value is the clamped one,
     * so firstDayOfWeek() reports what the grid will actually render rather
     * than a number no layout can show.
     *
     * The cursor follows the rotation: it keeps its DATE (a cell move under a
     * changed layout must not teleport the day the host is pointing at, which
     * is the up-to-six-cells surprise dp-26 retired for Enter). A cursor that
     * sat on a blank lead-in/trailing cell has no date to keep, so it is
     * re-clamped into the new month layout's day-cell window instead.
     */
    public function withFirstDayOfWeek(int $day): self
    {
        $keep = $this->dateAtCursor();

        $clone = clone $this;
        $clone->firstDayOfWeek = \max(0, \min(self::DAYS_IN_WEEK - 1, $day));
        $clone->cursorIndex = $keep !== null
            ? $clone->cursorForDate($keep)
            : $clone->clampedCursor($clone->cursorIndex);

        return $clone;
    }

    /** The configured week start: 0=Sun … 6=Sat, the clamped setter value. */
    public function firstDayOfWeek(): int
    {
        return $this->firstDayOfWeek;
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Validate an SGR code string — must be empty, or digit groups joined by
     * single semicolons (e.g. "1;31", "7", ""). Dangling or empty parameter
     * shapes (";", "1;", "1;;2") are refused: sgrToBufferStyle() explodes on
     * ';' and would silently mis-parse them. Every numeric code must be a
     * member of {@see self::SUPPORTED_SGR} — the accept set and the decoder
     * are one enumerated truth, and the widget's standing principle applies:
     * accepting a code that then gets silently dropped or mis-decoded (the
     * old `58;5;9` → blink+strike read, the `39` "reset" that suppressed a
     * marker) is worse than a loud refusal. Off-codes (`0`, `21`-`29`, …) are
     * refused for the same reason: a no-op setter is a misleading setter.
     * Throws if a full escape sequence is passed, which would mangle that
     * parsing. The offending input is control-byte-escaped in the message so
     * a forged ESC can never reach the terminal through the error path.
     *
     * @throws \InvalidArgumentException
     */
    private static function assertSgr(string $s): void
    {
        if ($s === '') {
            return;
        }

        $quoted = '"' . \addcslashes($s, "\x00..\x1f\x7f\x80..\x9f\"\\") . '"';

        if (\strlen($s) > self::SGR_MAX_LEN) {
            throw new \InvalidArgumentException(
                'SGR code exceeds ' . self::SGR_MAX_LEN . ' characters, got: ' . $quoted
            );
        }

        // \z (not $) so a trailing newline is not silently accepted; no
        // unbounded digit runs beyond the length cap above.
        if (!\preg_match('/\A(?:\d+(?:;\d+)*)\z/', $s)) {
            throw new \InvalidArgumentException(
                'SGR code must be empty or digits/semicolons only, got: ' . $quoted
            );
        }

        foreach (\explode(';', $s) as $code) {
            if (!\in_array((int) $code, self::SUPPORTED_SGR, true)) {
                throw new \InvalidArgumentException(
                    'SGR code ' . $quoted . ' contains ' . $code
                    . ', which has no decoder arm; only attributes 1-7, 9, foregrounds 30-37/90-97'
                    . ' and backgrounds 40-47/100-107 are supported'
                );
            }
        }
    }

    /**
     * Place a string into the buffer at (col, row), handling wide chars.
     *
     * C0 control bytes, DEL, the C1 range (U+0080-U+009F) and clusters mb_ord
     * cannot decode are dropped before they reach the buffer: the cell grid
     * only suppresses zero-width clusters, but a control character such as TAB
     * is scored width 4 and would otherwise land on the wire. The guard is the
     * boundary — sugar-cellbuffer's Buffer::toAnsi() emits each cell rune
     * verbatim — so untrusted translated text cannot smuggle control codes
     * (including the one-byte CSI at U+009B) into output.
     *
     */
    private function placeStringAt(BufferBuilder $buf, int $col, int $row, string $s, ?Style $style): void
    {
        if ($col >= $buf->width()) {
            return; // the walk used to clip here on its first iteration
        }

        $clusters = function_exists('grapheme_str_split')
            ? (grapheme_str_split($s) ?: \mb_str_split($s, 1, 'UTF-8'))
            : \mb_str_split($s, 1, 'UTF-8');

        $safe = '';
        foreach ($clusters as $cluster) {
            $ord = \mb_ord($cluster, 'UTF-8');
            if ($ord === false || $ord < 0x20 || $ord === 0x7f
                || ($ord >= 0x80 && $ord <= 0x9f)) {
                // C0, DEL, C1 (U+0080-U+009F — includes the one-byte CSI
                // U+009B) or a malformed UTF-8 cluster: drop it, consuming no
                // column. The malformed case is fail-CLOSED on purpose: a
                // sequence mb_ord cannot score may embed a raw ESC byte, and
                // sugar-cellbuffer emits whatever rune it is given verbatim.
                // This stays the ingress boundary; placement is not.
                continue;
            }
            if ($this->graphemeWidth($cluster) === 0) {
                // Zero-width clusters consume no column (they are not grapheme-
                // joined to the previous cell in this buffer model — dropping
                // them is correct; advancing used to shift later cells right).
                continue;
            }
            $safe .= $cluster;
        }

        if ($safe === '') {
            return;
        }

        // HH06: the placement legs (wide lead + continuation, the straddle
        // degrade, the frame-edge clip) are cellbuffer's law, painted through
        // BufferBuilder::writeString(). This method used to mirror that law
        // cluster by cluster with a comment saying it was mirroring; the
        // mirror is gone, so the widget cannot drift from the sibling it
        // depends on.
        $buf->writeString($col, $row, $safe, $style);
    }

    /**
     * Convert SGR code string (e.g. "1;32" or "7") to a Buffer Style.
     */
    private function sgrToBufferStyle(string $sgr): ?Style
    {
        if ($sgr === '') {
            return null;
        }
        $fg = null;
        $bg = null;
        $attrs = 0;
        $codes = \explode(';', $sgr);
        foreach ($codes as $code) {
            $code = (int) $code;
            // Colors mirror SUPPORTED_SGR: 30-37/90-97 foregrounds,
            // 40-47/100-107 backgrounds (bright arms share ansiColorToRgb)
            if ($code >= 30 && $code <= 37) {
                $fg = $this->ansiColorToRgb($code - 30, false);
            } elseif ($code >= 40 && $code <= 47) {
                $bg = $this->ansiColorToRgb($code - 40, false);
            } elseif ($code >= 90 && $code <= 97) {
                $fg = $this->ansiColorToRgb($code - 90, true);
            } elseif ($code >= 100 && $code <= 107) {
                $bg = $this->ansiColorToRgb($code - 100, true);
            } elseif ($code === 1) {
                $attrs |= Style::ATTR_BOLD;
            } elseif ($code === 2) {
                $attrs |= Style::ATTR_FAINT;
            } elseif ($code === 3) {
                $attrs |= Style::ATTR_ITALIC;
            } elseif ($code === 4) {
                $attrs |= Style::ATTR_UNDERLINE;
            } elseif ($code === 5 || $code === 6) {
                $attrs |= Style::ATTR_BLINK;
            } elseif ($code === 7) {
                $attrs |= Style::ATTR_REVERSE;
            } elseif ($code === 9) {
                $attrs |= Style::ATTR_STRIKE;
            }
        }
        return ($fg !== null || $bg !== null || $attrs !== 0)
            ? new Style($fg, $bg, $attrs)
            : null;
    }

    /**
     * Map an SGR colour index (0-7, bright variant when {@see $bright}) to a
     * packed 24-bit RGB int. The triples come from sugar-core's canonical
     * xterm table — slot 4 = `#0000EE` (`main.h DEF_COLOR4 "blue2"`), slot 12
     * = `#5C5CFF` (`DEF_COLOR12 "rgb:5c/5c/ff"`) — indexed from
     * {@see Color::ANSI16_RGB} so this decode can never fork its own blues
     * again. Indices that resolve outside the 16-slot table fall back to its
     * white slot (7, or 15 for the bright half), preserving the old
     * default-to-white.
     */
    private function ansiColorToRgb(int $idx, bool $bright): int
    {
        $offset = $bright ? 8 : 0;
        [$r, $g, $b] = Color::ANSI16_RGB[$offset + $idx] ?? Color::ANSI16_RGB[$offset + 7];
        return ($r << 16) | ($g << 8) | $b;
    }

    /**
     * Display width of one cluster, delegated to the canonical
     * SugarCraft\Core\Util\Width table (Unicode 16.0 East_Asian_Width +
     * Emoji_Presentation). The former hand-rolled range fork here was a
     * stale copy that scored modern emoji as 1 cell and misjudged CJK
     * punctuation.
     */
    private function graphemeWidth(string $g): int
    {
        return Width::of($g);
    }

    /**
     * Build 42-cell grid (6 weeks). Each cell is a 2-tuple: [plainText, ?Style].
     *
     * @return list<array{0: string, 1: Style|null}>
     */
    private function buildCells(): array
    {
        // Leading "!" per the firstOfViewMonth law: the grid must not inherit
        // the wall-clock time-of-day from createFromFormat.
        $firstOfMonth = \DateTimeImmutable::createFromFormat(
            '!Y-m-d', \sprintf('%04d-%02d-01', $this->viewYear, $this->viewMonth)
        );
        if ($firstOfMonth === false) {
            return [];
        }

        $daysInMonth = (int) $firstOfMonth->format('t');
        // Blank cells before the 1st under THIS picker's week start; the
        // Sunday default reproduces the old raw firstDow seating byte for byte.
        $lead        = $this->leadInCells($firstOfMonth);

        $todayKey = $this->todayHidden ? 0 : self::dayKey($this->today());
        $selectedKey = $this->selectedDate !== null
            ? self::dayKey($this->selectedDate) : 0;

        $range = $this->buildRange();

        $cells = [];

        for ($i = 0; $i < self::GRID_CELLS; $i++) {
            $dayNum = $i - $lead + 1;

            $cellDate = ($dayNum >= 1 && $dayNum <= $daysInMonth)
                ? $firstOfMonth->modify('+' . ($dayNum - 1) . ' days')
                : null;

            // Cursor override is applied to EVERY cell the cursor rests on —
            // including empty lead-in/trailing cells — so the single focus
            // cue stays visible wherever the cursor lands.
            $isCursor = $i === $this->cursorIndex;

            if ($cellDate === null) {
                $cells[] = ['  ', $isCursor ? $this->applyCursorStyle(null) : null];
                continue;
            }

            $dayKey   = self::dayKey($cellDate);
            $isToday  = $dayKey === $todayKey;

            $isInRange   = $range !== null && $range->contains($cellDate);
            $isRangeEdge = $range !== null
                && (self::dayKey($this->rangeStart) === $dayKey
                    || self::dayKey($this->rangeEnd) === $dayKey);
            // In-progress anchor: range start armed but not yet completed.
            $isRangeArm = $this->rangeMode
                && $range === null
                && $this->rangeStart !== null
                && $dayKey === self::dayKey($this->rangeStart);

            $text = \sprintf('%2d', $dayNum);

            if ($isToday && $dayKey === $selectedKey) {
                $style = $this->sgrToBufferStyle($this->selectedTodayStyle);
            } elseif ($isInRange) {
                $style = $this->sgrToBufferStyle($this->rangeStyle);
            } elseif ($isRangeArm) {
                $style = $this->sgrToBufferStyle($this->selectedStyle);
            } elseif ($dayKey === $selectedKey && $this->selecting) {
                $style = $this->sgrToBufferStyle($this->selectedStyle);
            } elseif ($isToday) {
                $style = $this->sgrToBufferStyle($this->todayStyle);
            } else {
                // Plain day cell: the withDayStyle() slot; null keeps the
                // ambient foreground (the pre-slot byte-identical default).
                $style = $this->dayStyle === null
                    ? null
                    : $this->sgrToBufferStyle($this->dayStyle);
            }

            // Range endpoints keep a textual/underline cue distinct from the
            // fill so the start/end are visible, not two identical magenta days.
            if ($isRangeEdge && $style !== null) {
                $style = new Style(
                    $style->fg(),
                    $style->bg(),
                    $style->attrs() | Style::ATTR_UNDERLINE,
                );
            }

            // Out-of-bounds (disabled) days are dimmed so a host shows the
            // difference between an unselectable day and a selectable one.
            // The faint attribute COMPOSES onto whatever state style the chain
            // chose (buffer-level attr union, not an SGR string concat): a
            // disabled today/selected cell keeps its colour cue and still reads
            // disabled, so no out-of-bounds day can masquerade as live.
            if (!$this->inBounds($cellDate)) {
                $style = $style === null
                    ? new Style(null, null, Style::ATTR_FAINT)
                    : new Style($style->fg(), $style->bg(), $style->attrs() | Style::ATTR_FAINT);
            }

            // Apply cursor as final override — compose reverse attr onto existing style
            // so the cursor is visible even on today/selected/range cells.
            if ($isCursor) {
                $style = $this->applyCursorStyle($style);
            }

            $cells[] = [$text, $style];
        }

        return $cells;
    }

    /**
     * Compose the cursor's reverse attribute onto a base style, preserving
     * fg/bg colours so the cursor is visible on today/selected/range cells.
     */
    private function applyCursorStyle(?Style $base): Style
    {
        $cursorStyle = $this->sgrToBufferStyle($this->cursorStyle);
        if ($base === null) {
            return $cursorStyle ?? Style::reverse();
        }
        // OR the cursor attrs into the base style, keeping base fg/bg
        return new Style(
            $base->fg(),
            $base->bg(),
            $base->attrs() | ($cursorStyle?->attrs() ?? Style::ATTR_REVERSE),
        );
    }

    private function buildRange(): ?DateRange
    {
        if ($this->rangeStart === null || $this->rangeEnd === null) {
            return null;
        }
        // Highlight any portion of the range that overlaps the view month.
        // Return null only when the range cannot possibly intersect this month:
        // i.e. the range ends entirely before the first of this month, OR
        // the range starts entirely after the last of this month.
        $firstOfMonth = $this->firstOfViewMonth();
        if ($firstOfMonth === null) {
            return null;
        }
        $lastOfMonth = $firstOfMonth->modify('last day of this month');

        if (self::dayKey($this->rangeEnd) < self::dayKey($firstOfMonth)
            || self::dayKey($this->rangeStart) > self::dayKey($lastOfMonth)) {
            return null;
        }
        return new DateRange($this->rangeStart, $this->rangeEnd);
    }

    /**
     * Compute the clamped cursor index for the current view month: pulled
     * into the [first day, last day] window so a view change never leaves the
     * cursor resting on an empty lead-in or trailing cell.
     *
     * Pure: returns the clamped value without mutating $this.
     *
     * When the month itself is unconstructable (view year beyond the 4-digit
     * %04d representation), fall back to the raw grid clamp instead of
     * dereferencing a false createFromFormat() result.
     */
    private function clampedCursor(int $idx): int
    {
        $firstOfMonth = $this->firstOfViewMonth();
        if ($firstOfMonth === null) {
            return \min(self::DAY_INDEX_MAX, \max(0, $idx));
        }

        $lead         = $this->leadInCells($firstOfMonth);
        $daysInMonth  = (int) $firstOfMonth->format('t');
        $firstIndex   = $lead;
        $lastIndex    = $lead + $daysInMonth - 1;

        return \min(\max($idx, $firstIndex), $lastIndex);
    }
}
