<?php

declare(strict_types=1);

namespace SugarCraft\DatePicker;

/**
 * Grid-index → date conversion for the calendar.
 *
 * The former move() helper and its ROW/COL constants duplicated
 * DatePicker's own moveCursor* family (the production path) and were never
 * called from src/ — removed 2026-10-23 under the
 * single-source-of-truth law; cursor clamping lives in DatePicker alone.
 */
final readonly class Navigation
{
    /** Columns in one week row; the grid is six of them (42 cells). */
    private const DAYS_IN_WEEK = 7;

    /**
     * Blank lead-in cells that precede the 1st of the month.
     *
     * THE ROTATION LAW, SEATED ONCE (sugar-datepicker-014, 2026-12-21). The grid
     * is a block of consecutive days whose column $c displays weekday
     * ($firstDayOfWeek + $c) mod 7, so the 1st — weekday $firstDow — sits in
     * column ($firstDow - $firstDayOfWeek + 7) mod 7 of the first row holding a
     * real day, and that column IS the number of blank cells before it. Under
     * the default Sunday start the expression collapses to $firstDow, the
     * pre-knob law, so every Sunday-first render keeps its exact bytes.
     *
     * $firstDayOfWeek is clamped here as well as in
     * {@see DatePicker::withFirstDayOfWeek()}: this is public API, and an
     * unclamped 9 would drive the modulo negative and return a wrong-but-
     * plausible date. Both arms clamp, never wrap — the same coercion the
     * render width follows.
     *
     * @param int $firstDow       date('w') of the month's first day (0=Sun … 6=Sat)
     * @param int $firstDayOfWeek weekday displayed in the leftmost column (0=Sun … 6=Sat)
     */
    public static function leadInCells(int $firstDow, int $firstDayOfWeek = 0): int
    {
        $start = \max(0, \min(self::DAYS_IN_WEEK - 1, $firstDayOfWeek));

        return ($firstDow - $start + self::DAYS_IN_WEEK) % self::DAYS_IN_WEEK;
    }

    /**
     * Convert grid index to \DateTimeImmutable for given month/year.
     *
     * Returns null when the index falls outside the valid day range of the
     * month (same semantics as DatePicker::dateAtCursor()).
     *
     * @param int $month 1-12 (1=Jan … 12=Dec)
     * @param int $year  Gregorian year, >= 1
     * @param int $firstDayOfWeek weekday the grid's leftmost column shows,
     *        0=Sun … 6=Sat (default 0 = Sunday, the pre-knob seating). The
     *        index is a cell of THAT rotated grid, not of a Sunday-first one:
     *        the two differ by {@see leadInCells()}.
     *
     * @throws \InvalidArgumentException when $month is outside 1-12 or $year < 1.
     *         The range check MUST precede date construction: an unvalidated
     *         month silently rolls into an adjacent period rather than failing
     *         loudly — e.g. createFromFormat('!Y-m-d', '2026-13-01') yields
     *         2027-01-01 and "2026-00-01" yields 2025-12-01. Both produce a
     *         wrong-but-plausible date, so we reject out-of-range input up front.
     */
    public static function gridIndexToDate(
        int $gridIndex,
        int $month,
        int $year,
        int $firstDayOfWeek = 0,
    ): ?\DateTimeImmutable {
        if ($month < 1 || $month > 12) {
            throw new \InvalidArgumentException(
                \sprintf('Month must be in 1-12, got: %d', $month)
            );
        }
        if ($year < 1) {
            throw new \InvalidArgumentException(
                \sprintf('Year must be >= 1, got: %d', $year)
            );
        }

        // Leading "!" zeroes the time-of-day so returned dates are at 00:00:00,
        // matching DatePicker::firstOfViewMonth(). Month/year are range-checked
        // above, so createFromFormat cannot silently roll into a neighbour.
        $firstOfMonth = \DateTimeImmutable::createFromFormat(
            '!Y-m-d', \sprintf('%04d-%02d-01', $year, $month)
        );
        if ($firstOfMonth === false) {
            return null;
        }

        $daysInMonth = (int) $firstOfMonth->format('t');
        $dayNum      = $gridIndex
            - self::leadInCells((int) $firstOfMonth->format('w'), $firstDayOfWeek)
            + 1;

        if ($dayNum < 1 || $dayNum > $daysInMonth) {
            return null;
        }
        return $firstOfMonth->modify('+' . ($dayNum - 1) . ' days');
    }
}
