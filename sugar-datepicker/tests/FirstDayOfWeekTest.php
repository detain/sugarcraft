<?php

declare(strict_types=1);

namespace SugarCraft\DatePicker\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\DatePicker\DatePicker;
use SugarCraft\DatePicker\Navigation;

/**
 * Week-start rotation — `withFirstDayOfWeek()` (sugar-datepicker-STEP-12,
 * covers sugar-datepicker-014).
 *
 * The grid was Sunday-first for every locale while `lang/en.php` named a
 * week-start knob as its own ship precondition, so a Monday-first culture could
 * only get its calendar by re-seating the positional `day.*` values — which is
 * the sugar-datepicker-001/-002 corruption. These pins hold both halves of the
 * fix: the LAYOUT rotates (label row, day columns, `hitTest()`,
 * `dateAtCursor()`, cursor, ISO gutter), while the locale VALUES never move
 * (index 0 stays each locale's Sunday name).
 *
 * Default `0` must be invisible: the four committed goldens, the 17-locale hash
 * proof in the step report and
 * {@see testDefaultWeekStartRendersTheSundayFirstGridByteForByte} pin that.
 */
final class FirstDayOfWeekTest extends TestCase
{
    /** May 2026: 31 days, and the 1st is a Friday (date('w') = 5). */
    private const MONTH_START = '2026-05-01';

    private const DAYS_IN_WEEK = 7;

    /** Cells per month grid: six week rows. */
    private const GRID_CELLS = 42;

    /** Rendered rows: header, day names, separator, then six week rows. */
    private const FIRST_WEEK_ROW = 3;

    /** 2-digit day cells + 1 separator, as the renderer lays them out. */
    private const CELL_CHARS = 3;

    /** The optional ISO gutter, in columns. */
    private const WEEK_COL_CHARS = 4;

    private string $prevLocale;

    protected function setUp(): void
    {
        $this->prevLocale = (string) T::locale();
    }

    protected function tearDown(): void
    {
        T::setLocale($this->prevLocale);
        T::overrideNamespace('datepicker', __DIR__ . '/../lang');
    }

    // ------------------------------------------------------------------
    // The knob: default, coercion, immutability
    // ------------------------------------------------------------------

    public function testDefaultWeekStartIsSunday(): void
    {
        $dp = $this->picker();

        $this->assertSame(0, $dp->firstDayOfWeek(), 'the shipped default is Sunday, so no existing host changes bytes');
        $this->assertSame('Su Mo Tu We Th Fr Sa', rtrim($this->dayRow($dp)));
    }

    public function testDefaultWeekStartRendersTheSundayFirstGridByteForByte(): void
    {
        // An explicit 0 is the same layout as never calling the setter at all.
        $dp = $this->picker();
        $rotated = $dp->withFirstDayOfWeek(0);

        $this->assertSame($dp->view(), $rotated->view());
        $this->assertSame($dp->view(30, true), $rotated->view(30, true));
        $this->assertSame($dp->cursorIndex(), $rotated->cursorIndex());
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function coercionProvider(): array
    {
        return [
            'one below clamps to Sunday' => [-1, 0],
            'far below clamps to Sunday' => [-99, 0],
            'int minimum clamps to Sunday' => [PHP_INT_MIN, 0],
            'seven clamps to Saturday' => [7, 6],
            'a whole row width clamps to Saturday' => [42, 6],
            'int maximum clamps to Saturday' => [PHP_INT_MAX, 6],
            'Sunday stays Sunday' => [0, 0],
            'Wednesday stays Wednesday' => [3, 3],
            'Saturday stays Saturday' => [6, 6],
        ];
    }

    #[DataProvider('coercionProvider')]
    public function testInvalidWeekStartsClampToTheNearestLegalWeekday(int $input, int $expected): void
    {
        $dp = $this->picker()->withFirstDayOfWeek($input);

        $this->assertSame(
            $expected,
            $dp->firstDayOfWeek(),
            'the setter stores the EFFECTIVE week start, never an intent no layout can show',
        );
        // The layout agrees with the number the accessor reports: a clamp that
        // moved only the value, or only the grid, fails here.
        $this->assertSame($this->picker()->withFirstDayOfWeek($expected)->view(), $dp->view());
    }

    public function testRotationIsImmutable(): void
    {
        $dp = $this->picker();
        $rotated = $dp->withFirstDayOfWeek(3);

        $this->assertNotSame($dp, $rotated);
        $this->assertSame(0, $dp->firstDayOfWeek(), 'the receiver keeps its own week start');
        $this->assertSame(3, $rotated->firstDayOfWeek());
    }

    // ------------------------------------------------------------------
    // The layout: day-name row
    // ------------------------------------------------------------------

    /**
     * @return array<string, array{int}>
     */
    public static function weekStartProvider(): array
    {
        $cases = [];
        for ($day = 0; $day <= 6; $day++) {
            $cases['week start ' . $day] = [$day];
        }

        return $cases;
    }

    public function testMondayStartPutsMoLeftmostForEn(): void
    {
        // The acceptance sentence, spelled out: withFirstDayOfWeek(1) renders
        // Mon-first columns for en.
        $this->assertSame('Mo Tu We Th Fr Sa Su', rtrim($this->dayRow($this->picker()->withFirstDayOfWeek(1))));
    }

    public function testMondayStartPutsMoLeftmostForDe(): void
    {
        // The other half of the same acceptance: the German catalog keeps its
        // positional Sunday-first values (day.0 = 'So', still pinned by
        // LangCoverageTest) and STILL gets Monday leftmost, because the
        // rotation moves whole columns instead of re-seating translations.
        T::setLocale('de');
        $dp = $this->picker()->withFirstDayOfWeek(1);

        $row = $this->dayRow($dp);
        // de's catalog is So Mo Di Mi Do Fr Sa; rotated one column, Sunday's
        // 'So' wraps to the RIGHT edge — the labels move, the catalog does not.
        $this->assertSame('Mo Di Mi Do Fr Sa So', rtrim($row));
        $this->assertSame('Mo', trim(mb_substr($row, 0, 3)), 'Mo must be the leftmost label');
    }

    /**
     * Every shipped locale against every legal week start — the cross product
     * PHPUnit 10 cannot derive from two stacked attributes.
     *
     * @return array<string, array{string, int}>
     */
    public static function localeWeekStartProvider(): array
    {
        $cases = [];
        foreach (glob(__DIR__ . '/../lang/*.php') ?: [] as $file) {
            $locale = basename($file, '.php');
            for ($start = 0; $start <= 6; $start++) {
                $cases["{$locale} @ week start {$start}"] = [$locale, $start];
            }
        }

        return $cases;
    }

    #[DataProvider('localeWeekStartProvider')]
    public function testEveryLocaleStaysPositionallyConsistentUnderEveryWeekStart(
        string $locale,
        int $start,
    ): void {
        T::setLocale($locale);
        $catalog = require __DIR__ . '/../lang/' . $locale . '.php';
        $this->assertIsArray($catalog);

        $values = [];
        for ($dow = 0; $dow <= 6; $dow++) {
            $values[$dow] = (string) $catalog['day.' . $dow];
        }

        $dp = $this->picker()->withFirstDayOfWeek($start);
        $lines = explode("\n", Ansi::strip($dp->view()));

        // (a) The label row is that locale's own catalog, rotated: slot $s
        // shows day.($start + $s) — never a re-ordered or re-translated file.
        $this->assertSame(
            rtrim($this->nameRow($values, $start)),
            rtrim($lines[1]),
            "locale {$locale} at week start {$start}: the label row is not its catalog rotated",
        );

        // (b) Every painted day sits in the slot of its own weekday, so the
        // label above it (fixed by (a)) is that weekday's name. This is the
        // -001/-002 failure shape, and it is now impossible by configuration.
        for ($day = 1; $day <= 31; $day++) {
            $date = (new \DateTimeImmutable(self::MONTH_START))->modify('+' . ($day - 1) . ' days');
            $slot = $this->daySlot($dp, $day);

            $this->assertSame(
                ($start + $slot) % self::DAYS_IN_WEEK,
                (int) $date->format('w'),
                "locale {$locale} at week start {$start}: {$date->format('D')} the {$day}th is not in its own weekday's column",
            );
        }
    }

    // ------------------------------------------------------------------
    // The geometry: grid cells, hitTest(), dateAtCursor()
    // ------------------------------------------------------------------

    #[DataProvider('weekStartProvider')]
    public function testRotatedGridCellsHitTestAndCursorAgreeForEveryWeekStart(int $start): void
    {
        $dp = $this->picker()->withFirstDayOfWeek($start);
        $firstOfMonth = new \DateTimeImmutable(self::MONTH_START);
        $daysInMonth = (int) $firstOfMonth->format('t');
        // Lead-in derived by hand in the test, independent of the helper.
        $lead = ((int) $firstOfMonth->format('w') - $start + self::DAYS_IN_WEEK) % self::DAYS_IN_WEEK;
        $lines = explode("\n", Ansi::strip($dp->view()));

        for ($index = 0; $index < self::GRID_CELLS; $index++) {
            $dayNum = $index - $lead + 1;
            $expected = ($dayNum >= 1 && $dayNum <= $daysInMonth)
                ? $firstOfMonth->modify('+' . ($dayNum - 1) . ' days')
                : null;

            $row = self::FIRST_WEEK_ROW + intdiv($index, self::DAYS_IN_WEEK);
            $col = ($index % self::DAYS_IN_WEEK) * self::CELL_CHARS;

            // (a) The painted cell carries the expected day number, or is blank.
            $this->assertSame(
                $expected === null ? '' : $expected->format('j'),
                trim(mb_substr($lines[$row], $col, self::CELL_CHARS)),
                "week start {$start}: grid index {$index} paints the wrong day",
            );

            // (b) hitTest() answers the date the cell shows.
            $this->assertSame(
                $expected?->format('Y-m-d'),
                $dp->hitTest($col, $row)?->format('Y-m-d'),
                "week start {$start}: hitTest() disagrees with the rotated grid at index {$index}",
            );

            // (c) dateAtCursor() answers it too, once aimed at that cell.
            $aimed = $this->aim($dp, $index);
            $this->assertSame($index, $aimed->cursorIndex());
            $this->assertSame(
                $expected?->format('Y-m-d'),
                $aimed->dateAtCursor()?->format('Y-m-d'),
                "week start {$start}: dateAtCursor() disagrees with the rotated grid at index {$index}",
            );
        }
    }

    #[DataProvider('weekStartProvider')]
    public function testNavigationLawMatchesTheRotatedGrid(int $start): void
    {
        $firstOfMonth = new \DateTimeImmutable(self::MONTH_START);
        $daysInMonth = (int) $firstOfMonth->format('t');
        $lead = ((int) $firstOfMonth->format('w') - $start + self::DAYS_IN_WEEK) % self::DAYS_IN_WEEK;

        for ($index = 0; $index < self::GRID_CELLS; $index++) {
            $dayNum = $index - $lead + 1;
            $expected = ($dayNum >= 1 && $dayNum <= $daysInMonth)
                ? $firstOfMonth->modify('+' . ($dayNum - 1) . ' days')
                : null;

            $this->assertSame(
                $expected?->format('Y-m-d'),
                Navigation::gridIndexToDate($index, 5, 2026, $start)?->format('Y-m-d'),
                "Navigation::gridIndexToDate() at index {$index} under week start {$start}",
            );
        }
    }

    public function testNavigationKeepsItsThreeArgumentSundayFirstBehaviour(): void
    {
        // BC: the pre-knob call signature still means a Sunday-first grid.
        $this->assertSame(
            Navigation::gridIndexToDate(9, 5, 2026, 0)?->format('Y-m-d'),
            Navigation::gridIndexToDate(9, 5, 2026)?->format('Y-m-d'),
        );
        $this->assertSame('2026-05-05', Navigation::gridIndexToDate(9, 5, 2026)?->format('Y-m-d'));
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function leadInProvider(): array
    {
        return [
            // [date('w') of the 1st, week start, expected blank lead-in cells]
            'Friday 1st, Sunday start' => [5, 0, 5],
            'Friday 1st, Monday start' => [5, 1, 4],
            'Friday 1st, Friday start' => [5, 5, 0],
            'Friday 1st, Saturday start' => [5, 6, 6],
            'Sunday 1st, Sunday start' => [0, 0, 0],
            'Sunday 1st, Monday start' => [0, 1, 6],
            'out-of-range start clamps to Saturday' => [5, 9, 6],
            'negative start clamps to Sunday' => [5, -3, 5],
        ];
    }

    #[DataProvider('leadInProvider')]
    public function testLeadInCellsIsTheSingleRotationLaw(int $firstDow, int $start, int $expected): void
    {
        $this->assertSame($expected, Navigation::leadInCells($firstDow, $start));
    }

    // ------------------------------------------------------------------
    // The cursor: a rotation keeps the day it was pointing at
    // ------------------------------------------------------------------

    #[DataProvider('weekStartProvider')]
    public function testCursorKeepsItsDateAcrossEveryRotation(int $start): void
    {
        $dp = $this->picker();
        $this->assertSame('2026-05-01', $dp->dateAtCursor()?->format('Y-m-d'));

        $rotated = $dp->withFirstDayOfWeek($start);
        $this->assertSame(
            '2026-05-01',
            $rotated->dateAtCursor()?->format('Y-m-d'),
            "rotating to week start {$start} must not teleport the cursor to another day",
        );
        if ($start !== 0) {
            $this->assertNotSame(
                $dp->cursorIndex(),
                $rotated->cursorIndex(),
                'the cursor really moved columns: keeping the date while the index stood still would point at the wrong cell',
            );
        }
    }

    public function testCursorOnABlankCellIsPulledIntoTheRotatedDayWindow(): void
    {
        // Sunday start, May 2026: index 0 is a lead-in blank. Rotate to a
        // Saturday start, where index 0 is still blank but the day window has
        // moved — the cursor must land on a real day, never on a stale blank.
        $blank = $this->aim($this->picker(), 0);
        $this->assertNull($blank->dateAtCursor());

        $rotated = $blank->withFirstDayOfWeek(6);
        $this->assertSame(
            '2026-05-01',
            $rotated->dateAtCursor()?->format('Y-m-d'),
            'a layout change never leaves the cursor resting on a blank cell',
        );
    }

    public function testHomeAndEndLandOnTheRotatedEdges(): void
    {
        $dp = $this->picker()->withFirstDayOfWeek(1);

        // May 2026 under a Monday start: lead-in 4 cells, so the 1st sits at
        // index 4 and the 31st at index 34 (4 + 31 - 1), Sunday's right edge.
        $this->assertSame(4, $dp->handleKey('home')->cursorIndex());
        $this->assertSame('2026-05-01', $dp->handleKey('home')->dateAtCursor()?->format('Y-m-d'));
        $this->assertSame(34, $dp->handleKey('end')->cursorIndex());
        $this->assertSame('2026-05-31', $dp->handleKey('end')->dateAtCursor()?->format('Y-m-d'));
    }

    public function testArrowsStillStepOneDayAndOneWeekUnderRotation(): void
    {
        $dp = $this->picker()->withFirstDayOfWeek(2)->handleKey('home');
        $this->assertSame('2026-05-01', $dp->dateAtCursor()?->format('Y-m-d'));

        $this->assertSame('2026-05-02', $dp->moveCursorRight()->dateAtCursor()?->format('Y-m-d'));
        $this->assertSame('2026-05-08', $dp->moveCursorDown()->dateAtCursor()?->format('Y-m-d'));
        $this->assertSame('2026-05-01', $dp->moveCursorDown()->moveCursorUp()->dateAtCursor()?->format('Y-m-d'));
        // Navigation is grid-index based, so Left at the month's first cell
        // still steps into the lead-in blank rather than wrapping (dp-26 law).
        $this->assertNull($dp->moveCursorLeft()->dateAtCursor());
    }

    public function testSelectingARotatedGridSelectsTheDayUnderTheCursor(): void
    {
        $dp = $this->picker()->withFirstDayOfWeek(3)
            ->moveToDate(new \DateTimeImmutable('2026-05-27'));
        $index = $dp->cursorIndex();

        // Enter takes the cursor's date, and the coordinate of that same cell
        // answers it back — the click seam and the keyboard seam cannot fork.
        $selected = $dp->handleKey('enter');
        $this->assertSame('2026-05-27', $selected->selectedDate()?->format('Y-m-d'));
        $this->assertSame(
            '2026-05-27',
            $dp->hitTest(
                ($index % self::DAYS_IN_WEEK) * self::CELL_CHARS,
                self::FIRST_WEEK_ROW + intdiv($index, self::DAYS_IN_WEEK),
            )?->format('Y-m-d'),
            'the selected day must be the cell the cursor sat in, per the rotated geometry',
        );
    }

    // ------------------------------------------------------------------
    // The ISO gutter: labelled by the row's own week, wherever it is cut
    // ------------------------------------------------------------------

    #[DataProvider('weekStartProvider')]
    public function testWeekGutterLabelsTheMajorityWeekOfItsOwnRow(int $start): void
    {
        $dp = $this->picker()->withFirstDayOfWeek($start);
        $lines = explode("\n", Ansi::strip($dp->view(21, true)));

        for ($row = self::FIRST_WEEK_ROW; $row < self::FIRST_WEEK_ROW + 6; $row++) {
            $gutter = trim(mb_substr($lines[$row], 0, self::WEEK_COL_CHARS));
            $visible = [];
            for ($slot = 0; $slot < self::DAYS_IN_WEEK; $slot++) {
                $cell = trim(mb_substr($lines[$row], self::WEEK_COL_CHARS + $slot * self::CELL_CHARS, self::CELL_CHARS));
                if ($cell !== '') {
                    $visible[$slot] = (int) $cell;
                }
            }

            if ($visible === []) {
                // Ghost suppression is unchanged by the rotation: a row with
                // no in-month day prints no number.
                $this->assertSame('', $gutter, "week start {$start}: blank row " . ($row - 3) . ' printed a week number');
                continue;
            }

            // Reconstruct the row's seven calendar days from the render alone
            // (any visible cell minus its slot is the row's first cell), then
            // ask PHP which ISO week the majority of those days belongs to.
            $slot = array_key_first($visible);
            $rowStart = (new \DateTimeImmutable(
                \sprintf('%04d-%02d-%02d', $dp->viewYear(), $dp->viewMonth(), $visible[$slot]),
            ))->modify('-' . $slot . ' days');

            $weeks = [];
            for ($k = 0; $k < self::DAYS_IN_WEEK; $k++) {
                $weeks[] = (int) $rowStart->modify('+' . $k . ' days')->format('W');
            }
            // No tie is possible: a 7-day row spans one ISO week, or two split
            // 1|6 through 4|3, so the modal week is unique.
            $counts = \array_count_values($weeks);
            \arsort($counts);
            $this->assertLessThan(
                self::DAYS_IN_WEEK,
                \count($counts),
                "week start {$start}: row " . ($row - 3) . ' spans more than two ISO weeks',
            );
            $majority = (int) key($counts);

            $this->assertSame(
                $majority,
                (int) $gutter,
                "week start {$start}: row " . ($row - 3) . ' is labelled W' . $gutter
                    . " but most of its days are in W{$majority}",
            );
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function picker(): DatePicker
    {
        return DatePicker::new(new \DateTimeImmutable(self::MONTH_START))
            ->withToday(new \DateTimeImmutable('2026-05-15'));
    }

    /** Stripped day-name row (render row 1) at the natural width. */
    private function dayRow(DatePicker $dp): string
    {
        return explode("\n", Ansi::strip($dp->view()))[1];
    }

    /**
     * The label row the renderer must produce: each catalog name placed at its
     * own 3-column stride, padded by DISPLAY width (a CJK name fills one slot
     * differently from a Latin one).
     *
     * @param array<int, string> $values
     */
    private function nameRow(array $values, int $start): string
    {
        $row = '';
        for ($slot = 0; $slot < self::DAYS_IN_WEEK; $slot++) {
            $name = $values[($start + $slot) % self::DAYS_IN_WEEK];
            $row .= $name . \str_repeat(' ', \max(0, self::CELL_CHARS - Width::of($name)));
        }

        return $row;
    }

    /** Which 0-based column slot a day number is painted in. */
    private function daySlot(DatePicker $dp, int $day): int
    {
        $lines = explode("\n", Ansi::strip($dp->view()));
        for ($row = self::FIRST_WEEK_ROW; $row < self::FIRST_WEEK_ROW + 6; $row++) {
            for ($slot = 0; $slot < self::DAYS_IN_WEEK; $slot++) {
                if (trim(mb_substr($lines[$row], $slot * self::CELL_CHARS, self::CELL_CHARS)) === (string) $day) {
                    return $slot;
                }
            }
        }

        $this->fail("day {$day} is not painted anywhere in the grid");
    }

    /** Aim the cursor at an arbitrary grid index by stepping from where it is. */
    private function aim(DatePicker $dp, int $index): DatePicker
    {
        $delta = $index - $dp->cursorIndex();
        for ($k = 0; $k < abs($delta); $k++) {
            $dp = $delta > 0 ? $dp->moveCursorRight() : $dp->moveCursorLeft();
        }

        return $dp;
    }
}
