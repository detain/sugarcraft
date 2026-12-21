<?php

declare(strict_types=1);

namespace SugarCraft\DatePicker;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Subscriptions;

/**
 * TEA Model wrapper for the DatePicker component.
 *
 * Wraps a DatePicker and an optional EventStore, exposing the full
 * DatePicker keyboard navigation via the TEA update() loop. P2-11 folds
 * mouse day selection into the same loop: a left {@see MouseClickMsg}
 * over a grid cell aims the cursor at that day and applies the
 * selection key (refusals announce exactly as keyboard refusals do);
 * wheel, release, motion and non-left clicks are ignored. The full
 * vocabulary — keyboard arms plus the click seam — ships as
 * machine-readable data via {@see Model::keymap()} for hosts to render
 * their own help surface. dp-016 folds the terminal's own size into the
 * loop: a {@see WindowSizeMsg} refits the render width to the live column
 * count, so a shrink never leaves the grid wider than the terminal it is
 * painted on.
 */
final class Model implements \SugarCraft\Core\Model
{
    /**
     * The complete input vocabulary as data: `keys` is the label a host
     * shows, `action` the English description. Row order follows the
     * README keyboard table, mouse row last. Static and public — hosts
     * localize the display themselves; the lib carries no UI strings of
     * its own (no help overlay, so no locale churn).
     */
    public const KEYMAP = [
        ['keys' => 'Left', 'action' => 'Move cursor left'],
        ['keys' => 'Right', 'action' => 'Move cursor right'],
        ['keys' => 'Up', 'action' => 'Move cursor up'],
        ['keys' => 'Down', 'action' => 'Move cursor down'],
        ['keys' => 'h / j / k / l', 'action' => 'Vim-style cursor moves'],
        ['keys' => 't', 'action' => 'Jump to today'],
        ['keys' => 'Home', 'action' => 'Move to first selectable day'],
        ['keys' => 'End', 'action' => 'Move to last selectable day'],
        ['keys' => 'PageUp', 'action' => 'Month back'],
        ['keys' => 'PageDown', 'action' => 'Month forward'],
        ['keys' => 'Enter', 'action' => 'Select day under cursor, or arm or complete a range leg'],
        ['keys' => 'Space', 'action' => 'Toggle selection without moving (single mode only)'],
        ['keys' => 'Escape', 'action' => 'Clear selection / cancel range'],
        ['keys' => 'y', 'action' => 'Year back'],
        ['keys' => 'u', 'action' => 'Year forward'],
        ['keys' => 'Left click', 'action' => 'Aim the cursor at the clicked day and select it (range-aware)'],
    ];

    /**
     * Public constructor — kept as a house exception pending a v2 convergence
     * on private ctors; the docs advertise `Model::new()` as the entry point
     * (same declared deviation as {@see DatePicker}'s ctor note).
     */
    public function __construct(
        private readonly DatePicker $picker,
        private readonly ?EventStoreInterface $store = null,
    ) {
    }

    /**
     * Factory: build a new date-picker model.
     *
     * Pass either a seed `$time` or a fully configured `$picker` (bounds,
     * range mode, render state — all honoured as-is). Supplying both is a
     * programming error and throws: the picker would silently discard the
     * time, and silent precedence is how integration bugs ship.
     *
     * Mirrors the EthanEFung/bubble-datepicker construction pattern.
     */
    public static function new(
        ?\DateTimeImmutable $time = null,
        ?EventStoreInterface $store = null,
        ?DatePicker $picker = null,
    ): self {
        if ($time !== null && $picker !== null) {
            throw new \InvalidArgumentException(
                'Model::new() takes either a seed time or a configured picker, never both',
            );
        }

        return new self($picker ?? DatePicker::new($time), $store);
    }

    /**
     * Init returns null — no startup command needed.
     */
    public function init(): ?\Closure
    {
        return null;
    }

    /**
     * Handle a KeyMsg, a mouse left-click (P2-11) or a window resize
     * (dp-016), returning [nextModel, optionalCmd].
     *
     * The resize arm is geometry-only: it stores the live column count as
     * the picker's render width and records nothing — see
     * {@see applyResize()} for the band law it follows.
     *
     * Maps arrow keys to cursor movement, PageUp/PageDown to previous/next
     * month, Enter to selectDate (non-range mode) or range-start/end (range
     * mode), Escape to clearDate in single mode — in range mode Escape clears
     * the pending range and never the selection — and Home/End to the
     * first/last selectable day (the jump scans past dimmed bound-violating
     * days — see handleKey() dp-11 contract). dp-36 routes upstream's
     * printable affordances through the same table: bare lowercase h/j/k/l
     * move the cursor, t jumps to today, and space (own KeyType or Char
     * rune) toggles the selection as a no-move Enter in single mode. sdp-S15
     * adds the year arms: bare y steps the view one year back, u one year
     * forward — the PageUp/PageDown stepView law, twelve months at a time.
     * Records events to the EventStore when one is injected — and this is the
     * ONLY recording channel: {@see DatePicker::handleKey()} is the non-TEA
     * imperative surface and records nothing by design (see {@see PickerEvent}).
     *
     * Chord policy (single source of truth, pinned in full by
     * {@see ModelTest::testChordMatrix()}): the action keys
     * Enter/Escape/PageUp/PageDown and the printable arms are reserved to the
     * host under ANY chord —
     * Ctrl, Alt or Shift held means the key is ignored, so a chat host's
     * Shift+Enter newline is never hijacked. The six NAVIGATION keys
     * Left/Right/Up/Down/Home/End keep the deliberate terminal-compatibility
     * exception and act bare AND chorded.
     *
     * The command is permanently null: this widget never drives side effects of
     * its own. A host that wants "picked, now quit" must inspect
     * {@see picker()}'s selectedDate()/isSelecting() after update() and emit
     * its own Cmd — do not wait for a selection command that will not arrive.
     *
     * @return array{0: Model, 1: ?\Closure}
     */
    public function update(Msg $msg): array
    {
        if ($msg instanceof MouseClickMsg) {
            return $this->applyClick($msg);
        }

        if ($msg instanceof WindowSizeMsg) {
            return $this->applyResize($msg);
        }

        if (!$msg instanceof KeyMsg) {
            return [$this, null];
        }

        $prev = $this->picker;
        $next = $this->applyKey($prev, $msg);

        // P2-11: the selection-key test lives here (was inside
        // recordTransitions) so the click arm can feed the same refusal
        // announcement. Chorded keys never act (host-reserved) and so
        // cannot be refused. Toggle-space is a no-move Enter, so it
        // refuses identically — but only where it acts at all (single
        // mode). Computed off $prev because a refusal is exactly
        // "next == prev on the selection channels".
        $chorded = $msg->ctrl || $msg->alt || $msg->shift;
        $selectKey = ($msg->type === KeyType::Enter && !$chorded)
            || (self::isToggleSpace($msg) && !$chorded && !$prev->isRangeMode());

        $this->recordTransitions($prev, $next, $selectKey);

        return [new self($next, $this->store), null];
    }

    /**
     * P2-11 mouse day selection. Coordinates arrive as 1-BASED terminal
     * SGR cells (sugar-core MouseMsg law: no translation layer), while
     * {@see DatePicker::hitTest()} answers 0-based view char coords — so
     * the model subtracts one on both axes. A host whose widget is not
     * painted at terminal origin (1,1) must subtract its zone origin
     * before forwarding (the contract sugar-forms `Slider::handleZoneMouse()`
     * documents for layout owners). The seam resolves the picker's configured
     * week start on its own (withFirstDayOfWeek()), so a rotated grid needs no
     * matching change here: the model forwards cells, hitTest answers days.
     *
     * Left button only; press-only in v1 (no drag state). A hit aims the
     * cursor at the cell under it via moveToDate EVEN WHEN that day is
     * dimmed out of the min/max window: gridIndexOf() consults no bounds,
     * and moveToDate's first-valid-day re-aim fires only for dates
     * outside the viewed month, which hitTest() never returns. The Enter
     * arm applied next is what refuses: selectDate() hands back the
     * picker unchanged on a bounds violation, so single select, range
     * legs and refused selections all announce through the exact
     * keyboard event channels. This mirrors the arrow-key rest policy
     * (DatePicker's Cursor movement note): the cursor may rest on a
     * dimmed cell, selection never lands there. WHY: a picker viewed on
     * 2026-05 with minDate 2026-05-20 leaves moveToDate('2026-05-05')
     * parked at cursorIndex 9 on the dimmed 2026-05-05 (inBounds false);
     * Enter there refuses with out_of_bounds. Clicks over chrome,
     * outside the grid band, or on blank lead-in/trailing cells change
     * nothing and record nothing.
     */
    private function applyClick(MouseClickMsg $msg): array
    {
        if ($msg->button !== MouseButton::Left) {
            return [$this, null];
        }

        $prev = $this->picker;
        $date = $prev->hitTest($msg->x - 1, $msg->y - 1);
        if ($date === null) {
            return [$this, null];
        }

        $mid = $prev->moveToDate($date);
        $next = $mid->handleKey(DatePicker::KEY_ENTER);

        $this->recordTransitions($prev, $mid, false);
        $this->recordTransitions($mid, $next, true);

        return [new self($next, $this->store), null];
    }

    /**
     * dp-016 — the resize seam. A sugar-core `Program` dispatches one
     * {@see WindowSizeMsg} at startup and another on every terminal resize;
     * before this arm the message fell through update()'s early return, so a
     * picker configured for a wide terminal kept drawing that width after a
     * shrink — lines longer than the terminal, which the terminal wraps
     * mid-frame.
     *
     * The terminal size is the source of truth for size, so the live column
     * count replaces whatever `withWidth()` had stored, in both directions.
     * What gets stored is the CALENDAR-AREA intent, not the column count:
     * `renderWidth()` adds the optional week gutter to the intent and clamps
     * the TOTAL, so a naive `withWidth($msg->cols)` on a
     * `withShowWeekNumbers(true)` picker still measures four cells past the
     * terminal — the same wrap garbage, four cells smaller. The gutter's cost
     * comes off the public oracle at a zero-width request
     * (`renderWidth(0)` answers the band floor for the stored week state),
     * which keeps the resize law in this file and DatePicker's constants
     * private.
     *
     * Two edges stay honest to the documented clamp law rather than inventing
     * a new one: below the natural floor the grid cannot shrink further (21
     * columns, 25 with the gutter) and renders wider than asked; and a
     * non-positive `$cols` is a failed measurement, not a size (a headless
     * driver reports 0×0), so the configured width stands. Height is ignored
     * by design — every render is nine rows and clipping is the host's duty
     * (README "Sizing for hosts"). Nothing is recorded: a width change is not
     * a cursor, selection or month transition, and the event census is those
     * plus refusals.
     */
    private function applyResize(WindowSizeMsg $msg): array
    {
        if ($msg->cols <= 0) {
            return [$this, null];
        }

        $gutter = $this->picker->renderWidth(0) - DatePicker::MIN_TOTAL_WIDTH;

        return [new self($this->picker->withWidth($msg->cols - $gutter), $this->store), null];
    }

    /**
     * The single keyboard dispatch table. Both cursor movement and month
     * stepping resolve here, so there is exactly one source of truth for the
     * key → action mapping (no second hand-restated table). The one chord
     * policy: `$chorded` names all three modifier legs (Ctrl|Alt|Shift), and
     * it gates the four ACTION arms plus the dp-36 printable arms; the navigation arms stay
     * reachable under every chord by design.
     */
    private function applyKey(DatePicker $picker, KeyMsg $msg): DatePicker
    {
        $chorded = $msg->ctrl || $msg->alt || $msg->shift;

        return match (true) {
            $msg->type === KeyType::Left   => $picker->moveCursorLeft(),
            $msg->type === KeyType::Right  => $picker->moveCursorRight(),
            $msg->type === KeyType::Up     => $picker->moveCursorUp(),
            $msg->type === KeyType::Down   => $picker->moveCursorDown(),
            $msg->type === KeyType::Home   => $picker->handleKey(DatePicker::KEY_HOME),
            $msg->type === KeyType::End    => $picker->handleKey(DatePicker::KEY_END),
            // dp-36: upstream's printable affordances, routed verbatim — bare
            // lowercase runes only, never under a chord (a host's Ctrl/Cmd
            // combo or shifted 'H' must not be stolen by the picker).
            $msg->type === KeyType::Char && !$chorded && $msg->rune === 'h' => $picker->moveCursorLeft(),
            $msg->type === KeyType::Char && !$chorded && $msg->rune === 'j' => $picker->moveCursorDown(),
            $msg->type === KeyType::Char && !$chorded && $msg->rune === 'k' => $picker->moveCursorUp(),
            $msg->type === KeyType::Char && !$chorded && $msg->rune === 'l' => $picker->moveCursorRight(),
            $msg->type === KeyType::Char && !$chorded && $msg->rune === 't' => $picker->goToToday(),
            // sdp-S15: year arms, same dp-36 printable policy — bare lowercase
            // runes only, never under a chord. They step the view twelve
            // months through the same stepView clamp as PageUp/PageDown.
            $msg->type === KeyType::Char && !$chorded && $msg->rune === 'y' => $picker->goToPreviousYear(),
            $msg->type === KeyType::Char && !$chorded && $msg->rune === 'u' => $picker->goToNextYear(),
            self::isToggleSpace($msg) && !$chorded && !$picker->isRangeMode() => $picker->toggleSelection(),
            $msg->type === KeyType::PageUp   && !$chorded => $picker->goToPreviousMonth(),
            $msg->type === KeyType::PageDown && !$chorded => $picker->goToNextMonth(),
            $msg->type === KeyType::Enter  && !$chorded => $picker->handleKey(DatePicker::KEY_ENTER),
            $msg->type === KeyType::Escape && !$chorded => $picker->handleKey(DatePicker::KEY_ESCAPE),
            default                       => $picker,
        };
    }

    /** Space arrives either as its own KeyType or as a Char rune, per parser. */
    private static function isToggleSpace(KeyMsg $msg): bool
    {
        return $msg->type === KeyType::Space
            || ($msg->type === KeyType::Char && $msg->rune === ' ');
    }

    /**
     * Emit events for state TRANSITIONS (value change), never for flag edges:
     * re-selecting a different date must notify, re-selecting the same one
     * must not double-notify.
     *
     * dp-09 completes the census: range restarts (both-set → fresh start),
     * pending- and completed-range clears, month steps, and refused Enters
     * are all transitions over the prev/next diff plus the pure refusal seam
     * {@see DatePicker::selectionRefusal()} — no picker state is consulted
     * beyond public queries, so mutability law holds. A refusal is an
     * ANNOUNCEMENT only: polling the picker stays the authoritative channel.
     */
    private function recordTransitions(DatePicker $prev, DatePicker $next, bool $selectKey): void
    {
        if ($this->store === null) {
            return;
        }

        if ($next->cursorIndex() !== $prev->cursorIndex()) {
            $this->store->record(PickerEvent::CURSOR_MOVED, [
                'index' => $next->cursorIndex(),
                'date'  => $next->dateAtCursor()?->format('Y-m-d'),
            ]);
        }

        // Refused selection key (dp-09, printables routed by dp-36; P2-11
        // also folds mouse clicks through this announcement): $selectKey is
        // the caller's verdict that a selection-intent input acted on the
        // pre-input state — computed by the keyboard arm off $prev, and by
        // the click arm from the clicked cell (dp-26 refusal machinery is
        // input-channel agnostic, so it reuses this channel unchanged).
        if ($selectKey) {
            $reason = $prev->selectionRefusal();
            if ($reason !== null) {
                $this->store->record(PickerEvent::SELECTION_REFUSED, [
                    'date'   => $prev->selectionTarget()?->format('Y-m-d'),
                    'reason' => $reason,
                ]);
            }
        }

        // Month step (PageUp/PageDown — any public channel that moved the
        // view window): a transition in its own right, recorded for the host.
        if ($prev->viewMonth() !== $next->viewMonth() || $prev->viewYear() !== $next->viewYear()) {
            $this->store->record(PickerEvent::MONTH_CHANGED, [
                'year'  => $next->viewYear(),
                'month' => $next->viewMonth(),
            ]);
        }

        if ($next->isRangeMode()) {
            $ps = $prev->rangeStart();
            $pe = $prev->rangeEnd();
            $ns = $next->rangeStart();
            $ne = $next->rangeEnd();

            // range start armed (unset → set): the start transition.
            if ($ps === null && $ns !== null) {
                $this->store->record(PickerEvent::RANGE_STARTED, [
                    'date' => $ns->format('Y-m-d'),
                ]);
            }
            // Both had been set and the end is now gone while a start stands:
            // the third Enter restarted the range (dp-09). to may equal from —
            // dropping a completed end IS the transition.
            if ($ps !== null && $pe !== null && $ne === null && $ns !== null) {
                $this->store->record(PickerEvent::RANGE_RESTARTED, [
                    'from' => $ps->format('Y-m-d'),
                    'to'   => $ns->format('Y-m-d'),
                ]);
            }
            // Endpoints went armed → fully cleared (Escape, pending or
            // completed alike; the completed case also drops the end, but the
            // surviving null start distinguishes it from a restart).
            if ($ps !== null && $ns === null) {
                $this->store->record(PickerEvent::RANGE_CLEARED, [
                    'from' => $ps->format('Y-m-d'),
                ]);
            }
            // Range completed (end just became non-null).
            if ($ne !== null && $pe === null) {
                $this->store->record(PickerEvent::DATE_SELECTED, [
                    'date'       => $ne->format('Y-m-d'),
                    'rangeStart' => $ns?->format('Y-m-d'),
                    'rangeEnd'   => $ne->format('Y-m-d'),
                ]);
            }
        } else {
            $prevDate = $prev->selectedDate();
            $nextDate = $next->selectedDate();

            if ($nextDate !== null && self::day($nextDate) !== self::day($prevDate)) {
                $this->store->record(PickerEvent::DATE_SELECTED, [
                    'date' => $nextDate->format('Y-m-d'),
                ]);
            } elseif ($nextDate === null && $prevDate !== null) {
                $this->store->record(PickerEvent::DATE_CLEARED, []);
            }
        }
    }

    private static function day(?\DateTimeImmutable $d): string
    {
        return $d?->format('Y-m-d') ?? '';
    }

    /**
     * Render the grid. Null arguments fall back to the picker's configured
     * state (withWidth()/withShowWeekNumbers()), so a framework-driven host
     * invoking the argless Core\Model contract gets the configured grid —
     * not a hard-coded 21×9.
     */
    public function view(?int $width = null, ?bool $showWeekNumbers = null): string
    {
        return $this->picker->view($width, $showWeekNumbers);
    }

    /**
     * No subscriptions needed.
     */
    public function subscriptions(): ?Subscriptions
    {
        return null;
    }

    /**
     * P2-11 keymap help as data: every input the Model consumes — keyboard
     * arms and the mouse click seam — in README row order. Hosts render
     * their own help surface (localized if they wish); the widget's grid
     * bytes never change (library-first: no in-band help overlay).
     *
     * @return list<array{keys: string, action: string}>
     */
    public static function keymap(): array
    {
        return self::KEYMAP;
    }

    /**
     * Expose the wrapped picker for direct inspection by callers that
     * prefer the imperative API — including month/year navigation reached
     * through `goToNextMonth()` and friends. The keyboard covers one-step
     * months (PageUp/PageDown) and one-step years (y/u); every larger jump
     * is only reachable through these methods.
     */
    public function picker(): DatePicker
    {
        return $this->picker;
    }

    /**
     * Swap the wrapped picker, keeping the SAME EventStore instance wired in.
     *
     * Accepts a ready DatePicker, or a callable that receives the current
     * picker and returns its replacement — the TEA-idiomatic way for a host
     * to reconfigure a running model (flip range mode, tighten bounds)
     * mid-flight without hand-threading the store through a constructor.
     * The readonly DatePicker-typed constructor is the validation seam: a
     * callable returning anything else is a TypeError, not a silent skew.
     */
    public function withPicker(callable|DatePicker $picker): self
    {
        $next = $picker instanceof DatePicker
            ? $picker
            : $picker($this->picker);

        return new self($next, $this->store);
    }

}
