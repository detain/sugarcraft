<?php

declare(strict_types=1);

namespace SugarCraft\DatePicker\Tests;

use SugarCraft\DatePicker\DatePicker;
use SugarCraft\DatePicker\EventStore;
use SugarCraft\DatePicker\Model;
use SugarCraft\DatePicker\PickerEvent;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;

final class ModelTest extends TestCase
{
    public function testNewReturnsModelInstance(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));
        $this->assertInstanceOf(Model::class, $model);
        $this->assertSame(5, $model->picker()->viewMonth());
        $this->assertSame(2026, $model->picker()->viewYear());
    }

    public function testInitReturnsNull(): void
    {
        $model = Model::new();
        $this->assertNull($model->init());
    }

    public function testViewDelegatesToDatePickerView(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));
        $view = $model->view();
        $this->assertIsString($view);
        $this->assertStringContainsString('May', $view);
    }

    public function testSubscriptionsReturnsNull(): void
    {
        $model = Model::new();
        $this->assertNull($model->subscriptions());
    }

    public function testUpdateWithRightMovesCursorRight(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));
        $initial = $model->picker()->cursorIndex();

        $keyMsg = new KeyMsg(KeyType::Right);
        [$nextModel, $cmd] = $model->update($keyMsg);

        $this->assertSame($initial + 1, $nextModel->picker()->cursorIndex());
        $this->assertNull($cmd);
    }

    public function testUpdateWithLeftMovesCursorLeft(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));

        // Move right first to get off zero
        $keyMsg = new KeyMsg(KeyType::Right);
        [$model, ] = $model->update($keyMsg);

        $initial = $model->picker()->cursorIndex();
        $keyMsg = new KeyMsg(KeyType::Left);
        [$nextModel, $cmd] = $model->update($keyMsg);

        $this->assertSame($initial - 1, $nextModel->picker()->cursorIndex());
        $this->assertNull($cmd);
    }

    public function testUpdateWithDownMovesCursorDown(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));
        $initial = $model->picker()->cursorIndex();

        $keyMsg = new KeyMsg(KeyType::Down);
        [$nextModel, $cmd] = $model->update($keyMsg);

        $this->assertSame($initial + 7, $nextModel->picker()->cursorIndex());
        $this->assertNull($cmd);
    }

    public function testUpdateWithUpMovesCursorUp(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));

        // Move down first to ensure we're not at top boundary
        $keyMsg = new KeyMsg(KeyType::Down);
        [$model, ] = $model->update($keyMsg);
        $initial = $model->picker()->cursorIndex();

        $keyMsg = new KeyMsg(KeyType::Up);
        [$nextModel, $cmd] = $model->update($keyMsg);

        $this->assertSame($initial - 7, $nextModel->picker()->cursorIndex());
        $this->assertNull($cmd);
    }

    public function testUpdateWithHomeResetsCursorToZero(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));

        // Move right a few times to get off zero
        $keyMsg = new KeyMsg(KeyType::Right);
        [$model, ] = $model->update($keyMsg);
        [$model, ] = $model->update($keyMsg);

        $keyMsg = new KeyMsg(KeyType::Home);
        [$nextModel, $cmd] = $model->update($keyMsg);

        // Home jumps to the first valid day (May 1 at index 5 — May 2026 opens
        // on Friday, so the Sunday lead-in cell 0 is never landed on).
        $this->assertSame(5, $nextModel->picker()->cursorIndex());
        $this->assertNull($cmd);
    }

    public function testUpdateWithEndSetsCursorToLastValidDay(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));

        $keyMsg = new KeyMsg(KeyType::End);
        [$nextModel, $cmd] = $model->update($keyMsg);

        // End lands on the last valid day (May 31 at index 35), not the raw
        // grid position 41 that may be a blank trailing cell.
        $this->assertSame(35, $nextModel->picker()->cursorIndex());
        $this->assertNull($cmd);
    }

    public function testUpdateWithNonKeyMsgReturnsSamePicker(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));

        $msg = new \SugarCraft\Core\Msg\QuitMsg();
        [$nextModel, $cmd] = $model->update($msg);

        $this->assertSame(
            $model->picker()->cursorIndex(),
            $nextModel->picker()->cursorIndex()
        );
        $this->assertNull($cmd);
    }

    public function testModelRecordsCursorMovedEventToStore(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        $model->update(new KeyMsg(KeyType::Right));

        $this->assertTrue($store->hasEvents());
        $events = $store->release();
        $this->assertCount(1, $events);
        $this->assertSame(PickerEvent::CURSOR_MOVED, $events[0]['type']);
    }

    public function testModelRecordsRangeStartedThenDateSelectedInRangeMode(): void
    {
        // D4/MT4: arming the range start is its own observable event (the old
        // wrapper was event-silent until BOTH ends were set, so a host could
        // not see the anchor). The constructor seeds the cursor on May 1 (the
        // viewed date), so the first Enter lands there directly.
        $store = new EventStore();
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'))
            ->withRangeMode(true);
        $model = new Model($picker, $store);

        // First Enter: arms rangeStart and records range_started.
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];
        $armed = $store->release();
        $this->assertNotEmpty($armed, 'arming the range must record an event');
        $this->assertSame(PickerEvent::RANGE_STARTED, $armed[0]['type']);
        $this->assertNotNull($model->picker()->rangeStart(), 'rangeStart should be set');

        // Second Enter on a later day: completes the range, records date_selected
        // carrying BOTH endpoints.
        $model = new Model($model->picker()->moveCursorRight(), $store);
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];
        $events = $store->release();
        $selected = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === PickerEvent::DATE_SELECTED));
        $this->assertCount(1, $selected, 'date_selected should be recorded after rangeEnd is set');
        $this->assertSame('2026-05-01', $selected[0]['payload']['rangeStart'],
            'the completed-range payload must carry the start');
        $this->assertSame('2026-05-02', $selected[0]['payload']['rangeEnd']);
    }

    public function testPageDownAndPageUpStepTheMonth(): void
    {
        // D5: month navigation was keyboard-dead on the TEA path (only eight
        // KEY_* were mapped); PageUp/PageDown now bridge to the picker's
        // GoTo{Previous,Next}Month so a README-only embedder can leave the
        // launch month.
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));
        $this->assertSame(5, $model->picker()->viewMonth());

        [$next, $cmd] = $model->update(new KeyMsg(KeyType::PageDown));
        $this->assertSame(6, $next->picker()->viewMonth());
        $this->assertNull($cmd);

        [$prev, ] = $model->update(new KeyMsg(KeyType::PageUp));
        $this->assertSame(4, $prev->picker()->viewMonth());
    }

    /**
     * dp-07 successor to the two-case testChordedEnterIsIgnored: pins the
     * WHOLE settled chord matrix — every mapped arm under every modifier —
     * as contract. Navigation arms (arrows, Home, End) act bare AND chorded
     * (terminal-compatibility exception); action arms (PageUp, PageDown,
     * Enter, Escape) act ONLY bare and are host-reserved under Ctrl, Alt or
     * Shift. Flipping the polarity of any single arm in applyKey reddens a
     * row here.
     */
    public static function chordMatrixProvider(): array
    {
        $cases = [];
        $modifiers = ['none', 'ctrl', 'alt', 'shift'];
        $navigation = ['Left', 'Right', 'Up', 'Down', 'Home', 'End'];
        $actions = ['PageUp', 'PageDown', 'Enter', 'Escape'];
        foreach ([...$navigation, ...$actions] as $arm) {
            foreach ($modifiers as $chord) {
                $acts = in_array($arm, $navigation, true) || $chord === 'none';
                $cases["{$arm}+{$chord}"] = [$arm, $chord, $acts];
            }
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('chordMatrixProvider')]
    public function testChordMatrix(string $arm, string $chord, bool $acts): void
    {
        $types = [
            'Left' => KeyType::Left,
            'Right' => KeyType::Right,
            'Up' => KeyType::Up,
            'Down' => KeyType::Down,
            'Home' => KeyType::Home,
            'End' => KeyType::End,
            'PageUp' => KeyType::PageUp,
            'PageDown' => KeyType::PageDown,
            'Enter' => KeyType::Enter,
            'Escape' => KeyType::Escape,
        ];

        $model = Model::new(new \DateTimeImmutable('2026-05-15'));
        if ($arm === 'Escape') {
            // Seed a selection so Escape has an observable effect to pin.
            $model = $model->update(new KeyMsg(KeyType::Enter))[0];
            $this->assertNotNull($model->picker()->selectedDate());
        }

        $before = self::stateFingerprint($model->picker());
        [$next, $cmd] = $model->update(new KeyMsg(
            $types[$arm],
            alt: $chord === 'alt',
            ctrl: $chord === 'ctrl',
            shift: $chord === 'shift',
        ));
        $after = self::stateFingerprint($next->picker());
        $this->assertNull($cmd, 'the command is permanently null');

        if ($acts) {
            $this->assertNotSame(
                $before,
                $after,
                "the {$arm} arm must act under '{$chord}' (terminal-compat exception or bare key)",
            );
        } else {
            $this->assertSame(
                $before,
                $after,
                "{$arm} held with '{$chord}' belongs to the host and must be ignored",
            );
        }
    }

    /** @return array{0: ?string, 1: bool, 2: int, 3: int, 4: int} */
    private static function stateFingerprint(DatePicker $picker): array
    {
        return [
            $picker->selectedDate()?->format('Y-m-d'),
            $picker->isSelecting(),
            $picker->cursorIndex(),
            $picker->viewMonth(),
            $picker->viewYear(),
        ];
    }

    // -----------------------------------------------------------------
    // dp-36: printable affordances (h/j/k/l/t/space) through the Model.
    // -----------------------------------------------------------------

    public static function printableMovementProvider(): array
    {
        // Seed 2026-05-15 aims the cursor at index 19 (May 2026 firstDow=5).
        return [
            'h left'  => ['h', 18],
            'j down'  => ['j', 26],
            'k up'    => ['k', 12],
            'l right' => ['l', 20],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('printableMovementProvider')]
    public function testPrintableRunesMoveTheCursor(string $rune, int $expectedIndex): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-15'));
        $this->assertSame(19, $model->picker()->cursorIndex(), 'seed sanity');

        [$next, $cmd] = $model->update(new KeyMsg(KeyType::Char, rune: $rune));
        $this->assertNull($cmd);
        $this->assertSame($expectedIndex, $next->picker()->cursorIndex());
    }

    public function testBareSpaceTogglesSelectionInSingleMode(): void
    {
        // space = no-move Enter for toggle purposes: select, then clear.
        $model = Model::new(new \DateTimeImmutable('2026-05-15'));
        $idxBefore = $model->picker()->cursorIndex();

        $model = $model->update(new KeyMsg(KeyType::Char, rune: ' '))[0];
        $this->assertTrue($model->picker()->isSelecting());
        $this->assertSame('2026-05-15', $model->picker()->selectedDate()?->format('Y-m-d'));
        $this->assertSame($idxBefore, $model->picker()->cursorIndex(), 'toggle must not move');

        $model = $model->update(new KeyMsg(KeyType::Space))[0];
        $this->assertFalse($model->picker()->isSelecting());
        $this->assertNull($model->picker()->selectedDate());
    }

    public function testSpaceIsInertInRangeMode(): void
    {
        // The range step machine speaks Enter only; a stray space changes
        // nothing and announces nothing (the refusal gate mirrors the arm).
        $store = new EventStore();
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-15'))->withRangeMode(true);
        $model = new Model($picker, $store);

        [$next, ] = $model->update(new KeyMsg(KeyType::Space));
        $this->assertSame($picker, $next->picker());
        $this->assertFalse($store->hasEvents(), 'inert means inert — no refusal either');
    }

    public function testTJumpsToPinnedTodayThroughTheModel(): void
    {
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'))
            ->withToday(new \DateTimeImmutable('2026-12-25'));
        $store = new EventStore();
        $model = Model::new(picker: $picker, store: $store);

        $model = $model->update(new KeyMsg(KeyType::Char, rune: 't'))[0];
        $this->assertSame(12, $model->picker()->viewMonth());
        $this->assertSame('2026-12-25', $model->picker()->dateAtCursor()?->format('Y-m-d'));

        $types = array_column($store->release(), 'type');
        $this->assertContains(PickerEvent::MONTH_CHANGED, $types, 'the jump is a transition');
    }

    public function testRefusedSpaceAnnouncesLikeEnter(): void
    {
        // No-move Enter, no-move refusal: dimmed day + bare space announces
        // out_of_bounds exactly as Enter does (dp-09 seam, dp-36 gate).
        $store = new EventStore();
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-15'))
            ->withMinDate(new \DateTimeImmutable('2026-05-16'));
        $model = (new Model($picker, $store))
            ->update(new KeyMsg(KeyType::Left))[0];   // cursor onto dimmed May 14
        $store->release();

        $model = $model->update(new KeyMsg(KeyType::Char, rune: ' '))[0];

        $events = $store->release();
        $this->assertCount(1, $events);
        $this->assertSame(PickerEvent::SELECTION_REFUSED, $events[0]['type']);
        $this->assertSame('out_of_bounds', $events[0]['payload']['reason']);
        $this->assertNull($model->picker()->selectedDate());
    }

    public static function printableNonStealProvider(): array
    {
        $cases = [];
        foreach (['h', 'j', 'k', 'l', 't', 'y', 'u', ' ', 'H', 'Q'] as $rune) {
            foreach (['ctrl', 'alt', 'shift'] as $chord) {
                $cases["{$rune}+{$chord}"] = [$rune, $chord];
            }
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('printableNonStealProvider')]
    public function testChordsNeverStealPrintableArms(string $rune, string $chord): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-15'));
        $before = self::stateFingerprint($model->picker());

        [$next, ] = $model->update(new KeyMsg(
            KeyType::Char,
            rune: $rune,
            alt: $chord === 'alt',
            ctrl: $chord === 'ctrl',
            shift: $chord === 'shift',
        ));

        $this->assertSame($before, self::stateFingerprint($next->picker()),
            "'{$rune}' under '{$chord}' belongs to the host");
    }

    // -----------------------------------------------------------------
    // sdp-S15: year navigation arms (y/u) through the Model.
    // -----------------------------------------------------------------

    public function testYearArmsStepTheViewByOneYear(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-15'), store: $store);
        $this->assertSame(19, $model->picker()->cursorIndex(), 'seed aims the 15th');

        [$next, $cmd] = $model->update(new KeyMsg(KeyType::Char, rune: 'u'));
        $this->assertNull($cmd);
        $this->assertSame(2027, $next->picker()->viewYear(), 'u steps one year forward');
        $this->assertSame(5, $next->picker()->viewMonth(), 'only the year moves');
        $this->assertSame('2027-05-14', $next->picker()->dateAtCursor()?->format('Y-m-d'),
            'the cursor keeps its grid cell across the step (stepView law)');
        $this->assertSame([PickerEvent::MONTH_CHANGED], array_column($store->release(), 'type'),
            'the year step announces through the same view-move channel as PageUp/PageDown');

        [$back, ] = $model->update(new KeyMsg(KeyType::Char, rune: 'y'));
        $this->assertSame(2025, $back->picker()->viewYear(), 'y steps one year back');
        $this->assertSame('2025-05-16', $back->picker()->dateAtCursor()?->format('Y-m-d'));

        $roundTrip = $model
            ->update(new KeyMsg(KeyType::Char, rune: 'u'))[0]
            ->update(new KeyMsg(KeyType::Char, rune: 'y'))[0];
        $this->assertSame('2026-05-15', $roundTrip->picker()->dateAtCursor()?->format('Y-m-d'),
            'u then y lands the seed cell back');
    }

    public function testYearArmsLandOnLeapDayLaw(): void
    {
        // February 29 has no counterpart in a 28-day February: stepping out
        // of the leap year clamps the cursor onto the target month's last
        // cell (or keeps the cell where it exists), and stepping back into
        // the leap year restores the 29th only while the cell survived.
        $model = Model::new(new \DateTimeImmutable('2024-02-29'));
        $this->assertSame('2024-02-29', $model->picker()->dateAtCursor()?->format('Y-m-d'),
            'seed sanity: cursor rests on the leap day');

        $prev = $model->update(new KeyMsg(KeyType::Char, rune: 'y'))[0];
        $this->assertSame(2023, $prev->picker()->viewYear());
        $this->assertSame('2023-02-28', $prev->picker()->dateAtCursor()?->format('Y-m-d'),
            'the 29th backs into a short February and lands on its last day');

        $forth = $model->update(new KeyMsg(KeyType::Char, rune: 'u'))[0];
        $this->assertSame(2025, $forth->picker()->viewYear());
        $this->assertSame('2025-02-27', $forth->picker()->dateAtCursor()?->format('Y-m-d'),
            'the grid cell survives the step; its 2025 date is the 27th');
        $this->assertSame('2024-02-29',
            $forth->update(new KeyMsg(KeyType::Char, rune: 'y'))[0]
                ->picker()->dateAtCursor()?->format('Y-m-d'),
            'the clamp never ran, so stepping back into 2024 restores the 29th');

        $leap = Model::new(new \DateTimeImmutable('2028-02-29'));
        $this->assertSame('2027-02-28',
            $leap->update(new KeyMsg(KeyType::Char, rune: 'y'))[0]
                ->picker()->dateAtCursor()?->format('Y-m-d'),
            '2028 rides the same landing law');
    }

    public function testUnboundRunesStayInert(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-15'));
        $before = self::stateFingerprint($model->picker());

        foreach (['q', 'x', '1', 'é'] as $rune) {
            [$next, ] = $model->update(new KeyMsg(KeyType::Char, rune: $rune));
            $this->assertSame($before, self::stateFingerprint($next->picker()),
                "unbound rune '{$rune}' must not move the picker");
        }
    }

    public function testEscapeInSingleModeRecordsDateCleared(): void
    {
        // MT4: clearing a selection was event-silent; a host watching the store
        // could not tell "cleared" from "never picked".
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];   // select
        $store->release();                                        // discard the date_selected
        $model = $model->update(new KeyMsg(KeyType::Escape))[0];  // clear

        $cleared = array_values(array_filter(
            $store->release(),
            static fn(array $e): bool => $e['type'] === PickerEvent::DATE_CLEARED,
        ));
        $this->assertCount(1, $cleared);
        $this->assertNull($model->picker()->selectedDate());
    }

    public function testSelectingADifferentDateRecordsAgain(): void
    {
        // D4: date_selected fires on a VALUE change, not the false→true edge of
        // IsSelecting. Re-picking a DIFFERENT date emits a second event (the old
        // flag-edge logic dropped it, persisting a stale first pick); re-picking
        // the SAME date stays a single event.
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];           // May 1
        $model = new Model($model->picker()->moveCursorRight(), $store);
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];           // May 2 (different)

        $selected = array_values(array_filter(
            $store->release(),
            static fn(array $e): bool => $e['type'] === PickerEvent::DATE_SELECTED,
        ));
        $this->assertCount(2, $selected, 'a changed selection must re-record');
        $this->assertSame('2026-05-01', $selected[0]['payload']['date']);
        $this->assertSame('2026-05-02', $selected[1]['payload']['date']);

        // Re-pressing Enter on the same date adds nothing.
        $store2 = new EventStore();
        $same = Model::new(new \DateTimeImmutable('2026-05-01'), $store2);
        $same = $same->update(new KeyMsg(KeyType::Enter))[0];
        $same = $same->update(new KeyMsg(KeyType::Enter))[0];
        $this->assertCount(1, array_filter(
            $store2->release(),
            static fn(array $e): bool => $e['type'] === PickerEvent::DATE_SELECTED,
        ), 're-selecting the same date must not duplicate');
    }

    public function testModelDoesNotRecordEventWhenNoStore(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));

        $keyMsg = new KeyMsg(KeyType::Right);
        [$nextModel] = $model->update($keyMsg);

        // No store, no error - model still works
        $this->assertSame(1, $nextModel->picker()->cursorIndex() - $model->picker()->cursorIndex());
    }

    public function testModelPreservesStoreAcrossUpdates(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        $model->update(new KeyMsg(KeyType::Right));
        $model->update(new KeyMsg(KeyType::Right));

        $events = $store->release();
        $this->assertCount(2, $events);
    }

    public function testPickerAccessorReturnsDatePicker(): void
    {
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'));
        $model = new Model($picker);

        $this->assertSame($picker, $model->picker());
    }

    public function testUpdateWithNonKeyMsgIsStable(): void
    {
        // Non-KeyMsg returns same picker unchanged (no-op branch)
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));
        $initialIndex = $model->picker()->cursorIndex();

        $msg = new class implements \SugarCraft\Core\Msg {};
        [$nextModel, $cmd] = $model->update($msg);

        $this->assertSame($initialIndex, $nextModel->picker()->cursorIndex());
        $this->assertNull($cmd);
    }

    public function testModelEscapeKeyClearsRangeInRangeMode(): void
    {
        // Build picker with range mode and a range already set
        $firstDow = (int) (new \DateTimeImmutable('2026-05-01'))->format('w');
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'))
            ->withRangeMode(true);

        // Navigate to May 1
        for ($i = 0; $i < $firstDow; $i++) {
            $picker = $picker->moveCursorRight();
        }
        $picker = $picker->handleKey(DatePicker::KEY_ENTER); // rangeStart set

        // Move to May 5 and set rangeEnd
        for ($i = 0; $i < 4; $i++) {
            $picker = $picker->moveCursorRight();
        }
        $picker = $picker->handleKey(DatePicker::KEY_ENTER); // rangeEnd set

        $this->assertNotNull($picker->rangeStart());
        $this->assertNotNull($picker->rangeEnd());

        // Now wrap in a Model and press Escape
        $store = new EventStore();
        $model = new Model($picker, $store);

        $model = $model->update(new KeyMsg(KeyType::Escape))[0];

        $this->assertNull($model->picker()->rangeStart(),
            'Escape must clear rangeStart in range mode');
        $this->assertNull($model->picker()->rangeEnd(),
            'Escape must clear rangeEnd in range mode');
    }

    public function testModelUpdateWithCharKeyIsNoOp(): void
    {
        // Char keys (default case) should return same picker unchanged
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));
        $initialIndex = $model->picker()->cursorIndex();

        $keyMsg = new KeyMsg(KeyType::Char, 'a');
        [$nextModel, $cmd] = $model->update($keyMsg);

        $this->assertSame($initialIndex, $nextModel->picker()->cursorIndex());
        $this->assertNull($cmd);
    }

    // -------------------------------------------------------------------------
    // Single-mode selection end-to-end (docs-fix-1023 E2 / M1)
    //
    // These pins drive REAL key bytes through update() — the whole point of
    // the TEA wrapper. Before the fix, Enter in single mode no-oped inside
    // handleKey(), the 'date_selected' branch below was dead code, and the
    // docblock promise "Enter to select, Esc to close" was unreachable.
    // -------------------------------------------------------------------------

    public function testEnterInSingleModeSelectsThroughTheTeaLoop(): void
    {
        $store = new EventStore();
        // The constructor now seeds the cursor on the viewed date (May 1, 2026
        // sits at grid index 5), so Enter on a fresh picker selects it directly
        // — the previous edit-existing-value path had no cursor aim.
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        $model = $model->update(new KeyMsg(KeyType::Enter))[0];

        $this->assertTrue($model->picker()->isSelecting(),
            'Enter in single mode must enter selection mode through update()');
        $this->assertSame('2026-05-01', $model->picker()->selectedDate()?->format('Y-m-d'));

        $events = $store->release();
        $selected = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === PickerEvent::DATE_SELECTED));
        $this->assertCount(1, $selected);
        $this->assertSame('2026-05-01', $selected[0]['payload']['date'],
            'The date transition must be recorded once with the selected value');
    }

    public function testSecondEnterInSingleModeDoesNotDuplicateTheRecord(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);
        $model = $model->update(new KeyMsg(KeyType::End))[0];  // May 31 (index 35)
        $model = $model->update(new KeyMsg(KeyType::Home))[0]; // May 1 (index 5 — first selectable day unbounded)
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];
        $this->assertTrue($model->picker()->isSelecting());

        $model = $model->update(new KeyMsg(KeyType::Enter))[0];

        $events = $store->release();
        $selected = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === PickerEvent::DATE_SELECTED));
        $this->assertCount(1, $selected,
            'Re-entering the same selecting state must not re-record');
        $this->assertSame('2026-05-01', $model->picker()->selectedDate()?->format('Y-m-d'));
    }

    public function testEscapeInSingleModeClearsThroughTheTeaLoop(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));
        $model = $model->update(new KeyMsg(KeyType::Home))[0];
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];
        $this->assertTrue($model->picker()->isSelecting());

        $model = $model->update(new KeyMsg(KeyType::Escape))[0];

        $this->assertFalse($model->picker()->isSelecting());
        $this->assertNull($model->picker()->selectedDate());
    }

    public function testEnterOnOutOfBoundDateAnnouncesRefusal(): void
    {
        // dp-09 flip of the old silent-refusal pin: a refused Enter must not
        // fabricate a date_selected, but the Model channel now announces the
        // refusal as an event (state stays the authoritative channel).
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);
        $picker = $model->picker()->withMinDate(new \DateTimeImmutable('2026-05-10'));
        $model = new Model($picker, $store);
        // dp-11: Home clamps to May 10 (the bound); the refusal leg reaches the
        // dimmed May 9 the way arrows allow it — one left. Drain the legitimate
        // cursor_moved transitions so the store shows exactly the refused Enter.
        $model = $model->update(new KeyMsg(KeyType::Home))[0];
        $model = $model->update(new KeyMsg(KeyType::Left))[0];
        $store->release();
        $model = $model->update(new KeyMsg(KeyType::Enter))[0]; // May 9 < min

        $this->assertFalse($model->picker()->isSelecting(),
            'Refused selection must still change no state');
        $events = $store->release();
        $this->assertCount(1, $events);
        $this->assertSame(PickerEvent::SELECTION_REFUSED, $events[0]['type']);
        $this->assertSame('2026-05-09', $events[0]['payload']['date']);
        $this->assertSame('out_of_bounds', $events[0]['payload']['reason']);
    }

    public function testChordedEnterCannotBeRefused(): void
    {
        // Chorded Enter never acts (host-reserved, dp-07), so the refusal
        // announcement must stay silent — deliberate-negative pin.
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);
        $model = new Model($model->picker()->withMinDate(new \DateTimeImmutable('2026-05-10')), $store);
        $model = $model->update(new KeyMsg(KeyType::Home))[0];
        $model = $model->update(new KeyMsg(KeyType::Left))[0];
        $store->release();

        $model->update(new KeyMsg(KeyType::Enter, ctrl: true));

        $this->assertFalse($store->hasEvents(),
            'A chorded Enter is ignored, not refused — no event either way');
    }

    public function testEnterOnBlankCellRefusesWithReasonSingleMode(): void
    {
        // dp-26: a blank lead-in cell is refused in single mode too, and the
        // refused attempt carries NO phantom date — the retired fallback means
        // there is no candidate date to name.
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);
        $model = $model->update(new KeyMsg(KeyType::Left))[0];
        $this->assertNull($model->picker()->dateAtCursor());
        $store->release();

        $prev = $model->picker();
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];

        $events = $store->release();
        $this->assertCount(1, $events);
        $this->assertSame(PickerEvent::SELECTION_REFUSED, $events[0]['type']);
        $this->assertNull($events[0]['payload']['date']);
        $this->assertSame('empty_cell', $events[0]['payload']['reason']);
        $this->assertSame($prev, $model->picker(), 'Refusal keeps the same picker instance');
    }

    public function testEnterOnBlankCellIsSymmetricAcrossModes(): void
    {
        // dp-26 accept-and-compare: single and range modes now answer a blank
        // Enter identically — refuse, announce empty_cell, change nothing.
        $results = [];
        foreach ([false, true] as $range) {
            $store = new EventStore();
            $picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'))
                ->withRangeMode($range);
            $model = (new Model($picker, $store))->update(new KeyMsg(KeyType::Left))[0];
            $this->assertNull($model->picker()->dateAtCursor());
            $store->release();

            $model = $model->update(new KeyMsg(KeyType::Enter))[0];
            $events = $store->release();

            $this->assertCount(1, $events);
            $this->assertSame(PickerEvent::SELECTION_REFUSED, $events[0]['type']);
            $this->assertSame(['date' => null, 'reason' => 'empty_cell'], $events[0]['payload']);
            $this->assertNull($model->picker()->selectedDate());
            $this->assertNull($model->picker()->rangeStart());
            $results[$range] = $events;
        }

        $this->assertSame($results[false], $results[true],
            'Both modes emit the identical refusal');
    }

    public function testMonthStepRecordsMonthChanged(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        $model = $model->update(new KeyMsg(KeyType::PageDown))[0];

        $events = $store->release();
        $changed = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === PickerEvent::MONTH_CHANGED));
        $this->assertCount(1, $changed);
        $this->assertSame(['year' => 2026, 'month' => 6], $changed[0]['payload']);

        // Clamped at the bound month the view cannot step — silence pin.
        $bounded = new Model($model->picker()->withMaxDate(new \DateTimeImmutable('2026-06-20')), $store);
        $bounded->update(new KeyMsg(KeyType::PageDown));
        $this->assertFalse($store->hasEvents(),
            'A month step that cannot happen records nothing');
    }

    public function testRangeRestartAndClearAreVisible(): void
    {
        // The third Enter (restart) and Escape (clear) used to be invisible
        // flag-edge blind spots (dp-09).
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);
        $model = new Model($model->picker()->withRangeMode(true), $store);

        $model = $model->update(new KeyMsg(KeyType::Enter))[0];  // arm May 1

        // Completed range May 1 - May 31. The cursor hop goes through
        // moveToDate on the picker (a constructor swap, not an update), so no
        // cursor_moved is recorded for it — events below are Enter-channel only.
        $end = $model->picker()->moveToDate(new \DateTimeImmutable('2026-05-31'));
        $model = new Model($end, $store);
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];  // completes
        $events = $store->release();
        $this->assertSame([PickerEvent::RANGE_STARTED, PickerEvent::DATE_SELECTED], array_column($events, 'type'));

        // Third Enter on May 20 restarts: end drops, start moves.
        $restart = $model->picker()->moveToDate(new \DateTimeImmutable('2026-05-20'));
        $model = new Model($restart, $store);
        $model = $model->update(new KeyMsg(KeyType::Enter))[0];
        $events = $store->release();
        $restarted = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === PickerEvent::RANGE_RESTARTED));
        $this->assertCount(1, $restarted);
        $this->assertSame(['from' => '2026-05-01', 'to' => '2026-05-20'], $restarted[0]['payload']);

        // Escape clears the pending restart — announced, never silent.
        $model = $model->update(new KeyMsg(KeyType::Escape))[0];
        $events = $store->release();
        $cleared = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === PickerEvent::RANGE_CLEARED));
        $this->assertCount(1, $cleared);
        $this->assertSame(['from' => '2026-05-20'], $cleared[0]['payload']);
        $this->assertNull($model->picker()->rangeStart());
    }

    public function testCursorMovedCarriesDatedPayload(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        $model = $model->update(new KeyMsg(KeyType::Right))[0];
        $model = $model->update(new KeyMsg(KeyType::Left))[0]; // back onto May 1
        $model = $model->update(new KeyMsg(KeyType::Left))[0]; // into the empty lead-in

        $events = $store->release();
        $moved = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === PickerEvent::CURSOR_MOVED));
        $this->assertCount(3, $moved);
        $this->assertSame(['index' => 6, 'date' => '2026-05-02'], $moved[0]['payload'],
            'index kept, date added (dp-09)');
        $this->assertSame(['index' => 5, 'date' => '2026-05-01'], $moved[1]['payload']);
        $this->assertSame(['index' => 4, 'date' => null], $moved[2]['payload'],
            'an empty cell moves the cursor with a null date');
    }

    public function testEscapeWithNothingSelectedRecordsNothing(): void
    {
        // Deliberate-negative pin: clearDate() on an already-clear picker is
        // a no-op transition and stays silent (docblock law).
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        $model->update(new KeyMsg(KeyType::Escape));

        $this->assertFalse($store->hasEvents());
    }

    public function testModelViewDelegatesLayoutArguments(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));

        $this->assertSame(
            $model->picker()->view(40, true),
            $model->view(40, true),
            'view() must forward width/week-number options'
        );
        $this->assertSame($model->picker()->view(), $model->view());
        $this->assertNotSame($model->view(40, true), $model->view());
    }

    public function testArglessModelViewHonoursPickerRenderState(): void
    {
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'))
            ->withWidth(30)
            ->withShowWeekNumbers(true);
        $model = new Model($picker);

        // The argless Core\Model contract renders the CONFIGURED grid.
        $this->assertSame($picker->view(30, true), $model->view());
        // Explicit arguments through Model::view() still win per call.
        $this->assertSame($picker->view(21, false), $model->view(21, false));
    }

    public function testNewAcceptsConfiguredPicker(): void
    {
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'))
            ->withRangeMode(true)
            ->withWidth(30);

        $model = Model::new(picker: $picker);

        $this->assertSame($picker, $model->picker());
        $this->assertTrue($model->picker()->isRangeMode());
        // The configured render state survives construction: argless view
        // renders the 30-wide grid, not a re-defaulted 21.
        $this->assertSame($picker->view(30), $model->view());
    }

    public function testNewRejectsTimeAndPickerTogether(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Model::new(
            new \DateTimeImmutable('2026-05-01'),
            picker: DatePicker::new(new \DateTimeImmutable('2026-06-01')),
        );
    }

    public function testWithPickerCallableFormSeesCurrentPickerAndKeepsStore(): void
    {
        $store  = new EventStore(clock: static fn (): int => 1_777_636_800);
        $model  = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        $seen = null;
        $next = $model->withPicker(static function (DatePicker $p) use (&$seen): DatePicker {
            $seen = $p;

            return $p->withRangeMode(true);
        });

        $this->assertSame($model->picker(), $seen, 'the callable receives the current picker');
        $this->assertTrue($next->picker()->isRangeMode());

        // Store identity proven behaviourally: the event raised through the
        // rebound model lands in the ORIGINAL store instance.
        $next->update(new KeyMsg(KeyType::Enter));
        $this->assertNotSame([], $store->release(), 'withPicker must keep the same EventStore');
    }

    public function testWithPickerInstanceForm(): void
    {
        $store   = new EventStore(clock: static fn (): int => 1_777_636_800);
        $model   = Model::new(new \DateTimeImmutable('2026-05-01'), $store);
        $replacement = DatePicker::new(new \DateTimeImmutable('2026-07-01'));

        $next = $model->withPicker($replacement);

        $this->assertSame($replacement, $next->picker());
        $this->assertSame(7, $next->picker()->viewMonth());
    }

    public function testWithPickerRejectsNonPickerReturn(): void
    {
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));

        $this->expectException(\TypeError::class);

        /** @phpstan-ignore-next-line callable must return DatePicker */
        $model->withPicker(static fn (DatePicker $p) => 'nope');
    }

    public function testLeftClickSelectsDayUnderCell(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-15'), $store);

        $model->update(new MouseClickMsg(17, 4, MouseButton::Left, MouseAction::Press));

        $rows = array_map(
            static fn (array $row): array => [$row['type'], $row['payload']],
            $store->release()
        );
        $this->assertSame([
            [PickerEvent::CURSOR_MOVED, ['index' => 5, 'date' => '2026-05-01']],
            [PickerEvent::DATE_SELECTED, ['date' => '2026-05-01']],
        ], $rows);
    }

    public function testLeftClickUsesTerminalOneBasedCoordinates(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-15'), $store);

        $model->update(new MouseClickMsg(17, 5, MouseButton::Left, MouseAction::Press));

        $events = $store->release();
        $selected = array_values(array_filter(
            $events,
            static fn (array $row): bool => $row['type'] === PickerEvent::DATE_SELECTED
        ));
        $this->assertCount(1, $selected);
        $this->assertSame('2026-05-08', $selected[0]['payload']['date']);
    }

    public function testClickOnChromeIsIgnored(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        [$next, $cmd] = $model->update(new MouseClickMsg(17, 1, MouseButton::Left, MouseAction::Press));

        $this->assertSame($model->picker(), $next->picker());
        $this->assertNull($cmd);
        $this->assertFalse($store->hasEvents());
    }

    public function testRightButtonClickIsIgnored(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        [$next, $cmd] = $model->update(new MouseClickMsg(17, 4, MouseButton::Right, MouseAction::Press));

        $this->assertSame($model->picker(), $next->picker());
        $this->assertNull($cmd);
        $this->assertFalse($store->hasEvents());
    }

    public function testWheelMessageIsIgnored(): void
    {
        $store = new EventStore();
        $model = Model::new(new \DateTimeImmutable('2026-05-01'), $store);

        [$next, $cmd] = $model->update(new MouseWheelMsg(17, 4, MouseButton::WheelUp, MouseAction::Press));

        $this->assertSame($model->picker(), $next->picker());
        $this->assertNull($cmd);
        $this->assertFalse($store->hasEvents());
    }

    public function testRefusedClickAnnouncesSelectionRefusal(): void
    {
        $store = new EventStore();
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-15'))
            ->withMinDate(new \DateTimeImmutable('2026-05-10'));
        $model = Model::new(picker: $picker, store: $store);

        $model->update(new MouseClickMsg(1, 5, MouseButton::Left, MouseAction::Press));

        $rows = array_map(
            static fn (array $row): array => [$row['type'], $row['payload']],
            $store->release()
        );
        $this->assertSame([
            [PickerEvent::CURSOR_MOVED, ['index' => 7, 'date' => '2026-05-03']],
            [PickerEvent::SELECTION_REFUSED, ['date' => '2026-05-03', 'reason' => 'out_of_bounds']],
        ], $rows);
    }

    public function testRangeClicksWalkStartCompleteRestart(): void
    {
        $store = new EventStore();
        $picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'))->withRangeMode(true);
        $model = Model::new(picker: $picker, store: $store);

        $model = $model->update(new MouseClickMsg(17, 4, MouseButton::Left, MouseAction::Press))[0];
        $this->assertSame(
            [[PickerEvent::RANGE_STARTED, ['date' => '2026-05-01']]],
            array_map(
                static fn (array $row): array => [$row['type'], $row['payload']],
                $store->release()
            )
        );

        $model = $model->update(new MouseClickMsg(17, 6, MouseButton::Left, MouseAction::Press))[0];
        $this->assertSame([
            [PickerEvent::CURSOR_MOVED, ['index' => 19, 'date' => '2026-05-15']],
            [PickerEvent::DATE_SELECTED, [
                'date' => '2026-05-15',
                'rangeStart' => '2026-05-01',
                'rangeEnd' => '2026-05-15',
            ]],
        ], array_map(
            static fn (array $row): array => [$row['type'], $row['payload']],
            $store->release()
        ));

        $model = $model->update(new MouseClickMsg(17, 5, MouseButton::Left, MouseAction::Press))[0];
        $this->assertSame([
            [PickerEvent::CURSOR_MOVED, ['index' => 12, 'date' => '2026-05-08']],
            [PickerEvent::RANGE_RESTARTED, ['from' => '2026-05-01', 'to' => '2026-05-08']],
        ], array_map(
            static fn (array $row): array => [$row['type'], $row['payload']],
            $store->release()
        ));
        $this->assertNull($model->picker()->rangeEnd());
    }

    public function testKeymapShipsSixteenRowsIncludingMouse(): void
    {
        $rows = Model::keymap();

        $this->assertCount(16, $rows);
        $keys = array_column($rows, 'keys');
        $this->assertSame($keys, array_values(array_unique($keys)));
        $this->assertSame('Left click', end($keys));
        foreach ($rows as $row) {
            $this->assertIsString($row['action']);
            $this->assertNotSame('', trim($row['action']));
        }
    }

    /**
     * The widest rendered line, SGR stripped and scored with the canonical
     * display-width table — the same oracle the width-band pins use.
     */
    private static function maxLineWidth(string $view): int
    {
        $plain = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $view);
        $widest = 0;
        foreach (explode("\n", $plain) as $line) {
            $widest = max($widest, Width::of($line));
        }

        return $widest;
    }

    public function testResizeRefitsTheGridToTheLiveColumnCount(): void
    {
        // dp-016 acceptance: width 120 (which the band renders at its 63-cell
        // ceiling) is replaced by the live 60 columns, so nothing painted by
        // the model is wider than the terminal it sits in.
        $model = Model::new(picker: DatePicker::new(new \DateTimeImmutable('2026-05-01'))
            ->withWidth(120));
        $this->assertSame(63, $model->picker()->renderWidth(), '120 clamps DOWN to the band ceiling');

        [$next, $cmd] = $model->update(new WindowSizeMsg(60, 24));

        $this->assertNull($cmd, 'the resize leg stays command-less, like every other arm');
        $this->assertSame(60, $next->picker()->renderWidth());
        $this->assertLessThanOrEqual(60, self::maxLineWidth($next->view()), 'no line may overflow the terminal');
        $this->assertStringContainsString('31', $next->view(), 'refitting must not drop the last day column');
        $this->assertNotSame($model->picker(), $next->picker(), 'the picker is replaced, never mutated');
        $this->assertSame(63, $model->picker()->renderWidth(), 'the original model is untouched');
    }

    public function testResizeSubtractsTheWeekGutterFromTheTotal(): void
    {
        // The gutter is part of the TOTAL, so storing the raw column count on
        // a week-number picker would overflow the terminal by four cells —
        // the same wrap garbage the seam exists to stop, four cells smaller.
        $model = Model::new(picker: DatePicker::new(new \DateTimeImmutable('2026-05-01'))
            ->withWidth(120)
            ->withShowWeekNumbers(true));

        [$next, $cmd] = $model->update(new WindowSizeMsg(60, 24));

        $this->assertNull($cmd);
        $this->assertSame(60, $next->picker()->renderWidth());
        $this->assertLessThanOrEqual(60, self::maxLineWidth($next->view()));
    }

    public function testResizeBelowTheNaturalFloorKeepsTheBandLaw(): void
    {
        // A terminal narrower than the grid cannot be honoured: the silent
        // clamp floors at 21 (25 with the gutter) and renders wider than
        // asked — the documented law, unchanged by the seam.
        $model = Model::new(picker: DatePicker::new(new \DateTimeImmutable('2026-05-01'))
            ->withWidth(120));

        [$narrow, ] = $model->update(new WindowSizeMsg(10, 24));
        $this->assertSame(21, $narrow->picker()->renderWidth());
        $this->assertLessThanOrEqual(21, self::maxLineWidth($narrow->view()));

        $guttered = $model->withPicker(static fn (DatePicker $p): DatePicker => $p->withShowWeekNumbers(true));
        [$narrowWeek, ] = $guttered->update(new WindowSizeMsg(10, 24));
        $this->assertSame(25, $narrowWeek->picker()->renderWidth());
        $this->assertLessThanOrEqual(25, self::maxLineWidth($narrowWeek->view()));
    }

    public function testResizeIgnoresANonPositiveColumnCount(): void
    {
        // 0×0 is a failed measurement (a headless driver), not a size: the
        // configured width stands rather than being floored away.
        $model = Model::new(picker: DatePicker::new(new \DateTimeImmutable('2026-05-01'))
            ->withWidth(40));

        [$next, $cmd] = $model->update(new WindowSizeMsg(0, 0));

        $this->assertSame($model, $next, 'an unknowable size returns the same model');
        $this->assertNull($cmd);
        $this->assertSame(40, $next->picker()->renderWidth());
    }

    public function testResizeRecordsNoEventsAndOutlivesLaterKeys(): void
    {
        // A width change is not a cursor, selection or month transition, and
        // the refitted intent must persist through the arms that follow.
        $store = new EventStore();
        $model = Model::new(
            picker: DatePicker::new(new \DateTimeImmutable('2026-05-01'))->withWidth(120),
            store: $store,
        );

        [$next, ] = $model->update(new WindowSizeMsg(48, 24));
        $this->assertFalse($store->hasEvents(), 'the resize leg is geometry only');

        [$after, ] = $next->update(new KeyMsg(KeyType::PageDown));
        $this->assertSame(48, $after->picker()->renderWidth(), 'the live width outlives the key arm');
        $this->assertLessThanOrEqual(48, self::maxLineWidth($after->view()));
        $this->assertSame([PickerEvent::MONTH_CHANGED], array_column($store->release(), 'type'));
    }

    public function testStartupWindowSizeMsgSizesAnUnconfiguredPicker(): void
    {
        // sugar-core dispatches one WindowSizeMsg at startup, so a host that
        // never calls withWidth() gets a grid sized to the real terminal — in
        // both directions, which is what "the message is the source of truth"
        // costs and what makes the shrink leg honest.
        $model = Model::new(new \DateTimeImmutable('2026-05-01'));
        $this->assertSame(21, $model->picker()->renderWidth(), 'the natural grid is the pre-resize default');

        [$wide, ] = $model->update(new WindowSizeMsg(40, 24));
        $this->assertSame(40, $wide->picker()->renderWidth());
        $this->assertLessThanOrEqual(40, self::maxLineWidth($wide->view()));
    }
}
