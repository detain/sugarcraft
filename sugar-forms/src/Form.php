<?php

declare(strict_types=1);

namespace SugarCraft\Forms;

use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Constraints\Constraint\Constraint;
use SugarCraft\Core\Util\Width;
use SugarCraft\Forms\Field\Input;
use SugarCraft\Forms\Field\MultiSelect;
use SugarCraft\Forms\Field\NumberField;
use SugarCraft\Forms\Field\RadioPills;
use SugarCraft\Forms\Field\Select;
use SugarCraft\Forms\Field\Slider;
use SugarCraft\Forms\Field\Text;
use SugarCraft\Forms\TextArea\TextArea;
use SugarCraft\Forms\TextInput\TextInput;
use SugarCraft\Forms\Util\RenderSafe;

/**
 * Top-level form container.
 *
 * Holds an ordered list of {@see Field}s, exactly one of which is
 * focused at a time (skippable fields are passed over). Tab / Down /
 * Shift+Tab / Up move the focus; Enter on the last non-skippable field
 * submits; Esc / Ctrl+C aborts.
 *
 * Fields whose {@see Field::isHidden()} predicate fires are treated as
 * absent: navigation and the submit gate pass over them, they do not
 * render, and {@see values()} / {@see errors()} / {@see validateAll()} /
 * {@see validateAsync()} leave them out. The predicate sees the values of
 * the visible fields BEFORE it (earlier groups, then earlier fields of the
 * same group) — the same progressive convention groups use. A group
 * whose every field is hidden is passed over like a hidden group, and a
 * page with no interactive field (only notes) moves on / submits on Enter.
 * When the active group has nothing to focus, {@see $focusedIndex} is -1
 * and {@see focusedField()} returns null.
 *
 * After submit (or abort), the form stops absorbing keystrokes and
 * caller code can collect {@see values()} keyed by each field's key.

 * NOTE (2026-11-13): upstream names in this class were re-spelled to canonical grammar from earlier prose and are NOT verified against a pinned charmbracelet checkout; per-symbol verification is gated on a research-lane huh/bubbles reference. Treat them as indicative, not proven. */
final class Form implements Model
{
    /**
     * Lazy memo of {@see values()}. Sound because every
     * Form snapshot is immutable — all state changes flow through
     * mutate(), which builds a fresh instance with a fresh (empty) memo.
     * The hide predicates it walks are contractually pure over the
     * accumulated values, so re-deriving could only repeat work.
     *
     * @var array<string, mixed>|null
     */
    private ?array $valuesMemo = null;

    /**
     * @param list<Group> $groups
     * @param array<int,list<Field>> $fieldsByGroup cached for re-render
     */
    private function __construct(
        public readonly array $groups,
        public readonly int $groupIndex,
        public readonly array $fieldsByGroup,
        public readonly int $focusedIndex,
        public readonly bool $submitted,
        public readonly bool $aborted,
        public readonly Theme $theme,
        public readonly bool $accessible,
        private readonly ?\Closure $initCmd = null,
        public readonly bool $showHelp = true,
        public readonly bool $showErrors = true,
        public readonly bool $errorSummary = false,
        public readonly int $width = 0,
        public readonly int $height = 0,
        public readonly int $timeoutMs = 0,
        public readonly ?FormKeyMap $keyMap = null,
        public readonly ?array $constraints = null,
        /**
         * Submit-gate flight state: an Enter that
         * cleared the sync gate but has {@see AsyncValidatable} fields still
         * answering sets this flag; the verdicts ride back on a
         * {@see FormAsyncValidatedMsg} carrying the same $asyncValidationSeq
         * generation, and further Enter is ignored while a round is pending.
         * Hosts must not change field visibility while `asyncValidating`: a
         * field that hides (or leaves the form) between the press and the
         * settle leaves a verdict no visible control can answer, and the
         * round can only land it as a notice — {@see $asyncNotices}.
         */
        public readonly bool $asyncValidating = false,
        /** @var array<string,string> fieldKey => last async blocking verdict */
        public readonly array $asyncErrors = [],
        /**
         * Settled async verdicts the submit gate could NOT block on: the
         * round named a key that no field the gate judges carries — hidden
         * between press and settle, skippable, on another page, or gone from
         * the form. Holding those in {@see $asyncErrors} kept the gate
         * blocked over a field the user can neither see nor edit, with no
         * reachable fix (sugar-forms-013); they are told here instead —
         * non-blocking, one form-level row each in {@see view()}, and read by
         * {@see errors()} not at all. The async sibling of the
         * {@see $hydrateNotes} channel: a developer-facing notice a host may
         * surface in its own debug output.
         *
         * @var array<string,string> fieldKey => notice
         */
        public readonly array $asyncNotices = [],
        /** Monotonic generation counter for async validation rounds. */
        public readonly int $asyncValidationSeq = 0,
        /**
         * Per-field divergence notes from the most
         * recent {@see hydrate()} call — a snapshot value a setter silently
         * declines (a Select option that no longer exists) keeps the restore
         * succeeding but gets TOLD here instead of swallowed. Keyed by field
         * key; empty on every clean hydrate. Notes never convert to a throw:
         * the two-pass atomic fail-loud machinery stays reserved for values
         * that cannot be parsed at all.
         *
         * @var array<string,string> fieldKey => note
         */
        public readonly array $hydrateNotes = [],
    ) {}

    /**
     * Single-page form. Equivalent to `Form::groups(Group::new(...$fields))`
     * kept as the primary factory for backwards compatibility.
     */
    public static function new(Field ...$fields): self
    {
        return self::groups(Group::new(...$fields));
    }

    /**
     * Multi-page form. Each {@see Group} renders on its own page; the
     * user advances with Tab past the last field on the page and pops
     * back with Shift-Tab. Mirrors charmbracelet/huh.multi-group flow.
     */
    public static function groups(Group ...$groups): self
    {
        $list = array_values($groups);
        if ($list === []) {
            $list = [Group::new()];
        }
        $fieldsByGroup = [];
        foreach ($list as $i => $group) {
            $fieldsByGroup[$i] = $group->fields;
        }
        // Find first focusable in the first navigable group. The probe is an
        // unfocused snapshot: navigability needs the instance-level hidden
        // mask (seeded from earlier groups' visible values).
        $probe = new self(
            groups:         $list,
            groupIndex:     0,
            fieldsByGroup:  $fieldsByGroup,
            focusedIndex:   0,
            submitted:      false,
            aborted:        false,
            theme:          Theme::ansi(),
            accessible:     false,
        );
        $startGroup = $probe->firstNavigableGroup(0, +1) ?? 0;
        $hidden     = $probe->hiddenFieldsIn($startGroup);
        $startField = self::firstNonSkippable($fieldsByGroup[$startGroup], 0, +1, $hidden);
        $initCmd = null;
        if ($startField !== null) {
            [$focused, $cmd] = $fieldsByGroup[$startGroup][$startField]->focus();
            $fieldsByGroup[$startGroup][$startField] = $focused;
            $initCmd = $cmd;
        }
        return new self(
            groups:         $list,
            groupIndex:     $startGroup,
            fieldsByGroup:  $fieldsByGroup,
            focusedIndex:   $startField ?? self::restingIndex($fieldsByGroup[$startGroup], $hidden),
            submitted:      false,
            aborted:        false,
            theme:          Theme::ansi(),
            accessible:     false,
            initCmd:        $initCmd,
        );
    }

    /**
     * Cmd returned the first time the runtime polls — typically the
     * focused field's focus-Cmd (cursor blink, autocomplete preload).
     * Mirrors sugar-core's {@see Model::init()}.
     */
    public function init(): ?\Closure
    {
        return $this->initCmd;
    }

    /**
     * Set the global theme. Per-{@see Group} overrides take priority
     * via {@see activeTheme()}. Mirrors charmbracelet/huh.`WithTheme`.
     */
    public function withTheme(Theme $theme): self
    {
        return $this->mutate(theme: $theme);
    }

    /**
     * Toggle accessibility mode. When on, the Form's view() degrades to
     * plain-text rows: the focused field's one "label: value" line plus
     * its verdict rows, the group title/description and Step-of-N
     * context, the async notices, a validating line while a round is in
     * flight, and the run-state line after submit/abort — designed for
     * screen readers / non-TUI contexts. Mirrors charmbracelet/huh.`WithAccessible`.
     */
    public function withAccessible(bool $on = true): self
    {
        return $this->mutate(accessible: $on);
    }

    /**
     * Show / hide the `Step X of Y` indicator drawn at the foot of a
     * multi-group form's view. It paints only when the form has more than one
     * group and the group's own help flag is on, so a single-group form
     * renders the same either way. The form never draws key-help rows; those
     * come from {@see keyBinds()} for the host to draw.
     * Default on. Mirrors charmbracelet/huh.`WithShowHelp`.
     */
    public function withShowHelp(bool $on = true): self
    {
        return $this->mutate(showHelp: $on);
    }

    /**
     * Show / hide the inline `! error` line (and its `? ` help satellite)
     * rendered by fields with active validation errors: Form::view() passes
     * this flag into every field's `view($showErrors)`. The end-of-form
     * error {@see withErrorSummary()} block is a separate composer and is
     * NOT affected. Default on. Mirrors charmbracelet/huh.`WithShowErrors`.
     */
    public function withShowErrors(bool $on = true): self
    {
        return $this->mutate(showErrors: $on);
    }

    /**
     * Show / hide an error summary at the end of the form after all
     * fields are rendered. When enabled and validation errors exist,
     * displays a list of field titles with their error messages.
     * Default off. Mirrors charmbracelet/huh.`WithErrorSummary`.
     */
    public function withErrorSummary(bool $on = true): self
    {
        return $this->mutate(errorSummary: $on);
    }

    /**
     * Pin the rendered width to `$cells` cells (clamped to 0). The budget
     * is a CEILING, never an enlargement: each width-aware field keeps its
     * own narrower budget where it set one. Choice lists cap and clip their
     * lines at it, text fields scroll inside it, Slider/RadioPills size
     * their track/row to it; every rendered line of a width-aware field —
     * including its title, description and error rows — never exceeds it.
     * The form's own chrome (group title/description, help footer, error
     * summary) and the submitted/aborted footer rows are clipped to it as
     * well. Confirm, Note, Date, Color and FilePicker carry no meaningful
     * width knob, so nothing is threaded into them — they compose at
     * natural width — but every line they emit still passes the clip as a
     * hard safety ceiling: the budget binds the form's whole rendered
     * output, not only the width-aware set. Default 0 = no budget: every
     * line ships exactly as the field painted it. Mirrors
     * charmbracelet/huh.`WithWidth`.
     */
    public function withWidth(int $cells): self
    {
        return $this->mutate(width: max(0, $cells));
    }

    /**
     * Pin the rendered height. Advisory, and honestly so: the form never
     * clips, scrolls or paginates vertically — view() joins the field
     * blocks at their natural height and never trims to this budget.
     * Fields that carry a real height knob (TextArea rows, ItemList
     * paging, FilePicker entries) decide how to use it; on a short
     * terminal the focused field can still scroll off-screen and nothing
     * in this library pulls it back. Enforcing a vertical viewport
     * (scroll-follow-focus) is host responsibility — wrap the rendered
     * output in {@see \SugarCraft\Forms\Viewport\Viewport} or the host's
     * own window. Default 0 = no cap. Mirrors
     * charmbracelet/huh.`WithHeight`.
     */
    public function withHeight(int $rows): self
    {
        return $this->mutate(height: max(0, $rows));
    }

    /**
     * Auto-abort after `$ms` milliseconds of wall-clock time. The form
     * stores the budget for the runtime to consult — it does not start
     * a timer itself. Default 0 = no timeout. Mirrors
     * charmbracelet/huh.`WithTimeout(time.Duration)`.
     */
    public function withTimeout(int $ms): self
    {
        return $this->mutate(timeoutMs: max(0, $ms));
    }

    /**
     * Replace the form's {@see FormKeyMap} — the bindings for next / prev /
     * submit / abort. Pass null to fall back to {@see FormKeyMap::new()}.
     *
     * Mirrors upstream charmbracelet/huh #272 ("Overriding KeyMaps and
     * KeyBinds"). Use to rebind nav keys without forking the runtime —
     * e.g. swap Tab for `j` / `k`, or add Ctrl-Enter as a submit shortcut.
     *
     * @param FormKeyMap|null $keyMap pass null to reset to the default key map
     * (4.6: null-to-reset is the contract —
     * the set-sentinel distinguishes "cleared"
     * from "never configured", both resolving to
     * {@see FormKeyMap::new()} via {@see activeKeyMap()})
     */
    public function withKeyMap(?FormKeyMap $keyMap): self
    {
        return $this->mutate(keyMap: $keyMap, keyMapSet: true);
    }

    /**
     * Store an explicit constraint set from sugar-constraints.
     *
     * Reserved surface (C6): the setter stores the list on the
     * immutable snapshot and {@see view()} does NOT route it — fields are
     * laid out by the default greedy-vertical stacking regardless of what
     * is set here. The store semantics are pinned by
     * tests/FormTest.php (immutability + null-clears); whether solver
     * region routing is ever implemented, or the knob is deprecated and
     * removed in 2.0.0, is an open product decision — the sugar-constraints
     * dependency exists solely to type this surface in the meantime.
     *
     * @param list<Constraint>|null $constraints
     */
    public function withConstraints(?array $constraints): self
    {
        return $this->mutate(constraints: $constraints, constraintsSet: true);
    }

    /** Resolved keymap — the configured override if set, else the default. */
    public function activeKeyMap(): FormKeyMap
    {
        return $this->keyMap ?? FormKeyMap::new();
    }

    // Short-form aliases.
    public function theme(Theme $t): self          { return $this->withTheme($t); }
    public function accessible(bool $on = true): self { return $this->withAccessible($on); }
    public function showHelp(bool $on = true): self   { return $this->withShowHelp($on); }
    public function showErrors(bool $on = true): self { return $this->withShowErrors($on); }
    public function errorSummary(bool $on = true): self { return $this->withErrorSummary($on); }
    public function width(int $cells): self        { return $this->withWidth($cells); }
    public function height(int $rows): self        { return $this->withHeight($rows); }
    public function timeout(int $ms): self         { return $this->withTimeout($ms); }
    public function keyMap(?FormKeyMap $keyMap): self  { return $this->withKeyMap($keyMap); }
    /** @param list<Constraint>|null $constraints */
    public function constraints(?array $constraints): self { return $this->withConstraints($constraints); }
    public function focus(string $key): self          { return $this->withFocus($key); }

    /** Configured timeout in milliseconds; 0 means none. */
    public function timeoutMs(): int { return $this->timeoutMs; }

    /**
     * Resolved theme for the active group: the group's
     * {@see Group::withTheme()} override when set, otherwise the
     * form-level theme.
     */
    public function activeTheme(): Theme
    {
        return $this->groups[$this->groupIndex]->theme ?? $this->theme;
    }

    /**
     * Advance to the next non-hidden group. No-op (returns the same
     * instance) when already on the last group. The move is gated: the
     * hide-funcs decide the destination and the outgoing group's visible
     * fields are revalidated first — a failing field blocks the turn and
     * takes focus, the same law {@see submitOrGateLastGroup()} applies at
     * the final gate.
     */
    public function nextGroup(): self
    {
        [$next, ] = $this->advanceGroup(+1);
        return $next;
    }

    /** Mirror of {@see nextGroup()} stepping backwards. */
    public function prevGroup(): self
    {
        [$next, ] = $this->advanceGroup(-1);
        return $next;
    }

    /** Index of the active group, 0-based. */
    public function activeGroupIndex(): int { return $this->groupIndex; }

    /** Total number of groups (including hidden ones). */
    public function totalGroups(): int { return count($this->groups); }

    /** The {@see Group} struct that owns the currently-focused field. */
    public function activeGroup(): Group
    {
        return $this->groups[$this->groupIndex];
    }

    /**
     * Field list for the active group, in declaration order.
     *
     * @return list<Field>
     */
    public function activeFields(): array
    {
        return $this->fieldsByGroup[$this->groupIndex];
    }

    /**
     * Bubble-Tea {@see Model} update entry point. Routes the message
     * to the focused field, applies form-level navigation (Tab /
     * Shift-Tab / Up / Down) + abort (Esc / Ctrl-C) + submit (Enter
     * on the last field), and returns `[$next, $cmd]`.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    public function update(Msg $msg): array
    {
        if ($this->submitted || $this->aborted) {
            // F2/6.8: every late-settling async suggestion (and any
            // other message) is discarded at this door — the pending-async
            // surface of all fields turns inert once the form resolves, so
            // no explicit cancel-on-submit bookkeeping is required. The
            // Async-validation verdict shares this discard contract:
            // a settled round after submit/abort changes nothing.
            return [$this, null];
        }

        if ($msg instanceof FormAsyncValidatedMsg) {
            return $this->applyAsyncVerdicts($msg);
        }

        $idx           = $this->focusedIndex;
        $fields        = $this->fieldsByGroup[$this->groupIndex];
        $focusedField  = $fields[$idx] ?? null;

        // Let the focused field eat keys it claims to consume (e.g. Select
        // in filter mode wants Enter / Escape) before applying form-level
        // navigation, submit, or abort.
        if ($focusedField !== null && $focusedField->consumes($msg)) {
            return $this->forward($msg);
        }

        if ($msg instanceof KeyMsg) {
            $keyMap = $this->activeKeyMap();

            // Abort.
            if ($keyMap->isAbort($msg)) {
                return [$this->mutate(aborted: true), Cmd::quit()];
            }

            // Navigation: forward bindings first, then back.
            if ($keyMap->isNext($msg)) {
                return $this->advance(+1);
            }
            if ($keyMap->isPrev($msg)) {
                return $this->advance(-1);
            }

            // Submission: any key in the submit binding list, but only
            // when the form is on the last interactive field of the
            // last navigable group. Default keymap binds Enter here. A
            // group with no interactive field at all (only notes, or every
            // field hidden by host focus) has no "last field" to reach, so
            // Enter there moves on / submits directly instead of dead-ending.
            // Focus PAST the last interactive field counts as being on it:
            // withFocus() may park focus on a hidden trailing field, and
            // advance(+1) from there finds nothing to move to.
            if ($keyMap->isSubmit($msg)) {
                $last = self::firstNonSkippable(
                    $fields, count($fields) - 1, -1, $this->hiddenFieldsIn($this->groupIndex),
                );
                if ($last === null || $this->focusedIndex >= $last) {
                    $isLastGroup = $this->firstNavigableGroup($this->groupIndex + 1, +1) === null;
                    if ($isLastGroup) {
                        return $this->submitOrGateLastGroup();
                    }
                    return $this->advanceGroup(+1);
                }
                return $this->advance(+1);
            }
        }

        // An edit invalidates the last async verdict overlay — the
        // verdicts judged pre-edit values, so they stop blocking (and stop
        // painting the summary) the moment the user changes anything.
        if ($this->asyncErrors !== [] && self::isValueEdit($msg)) {
            return $this->clearAsyncErrorsOn($this->forward($msg));
        }

        // The same law applied BEFORE the verdict lands: an edit while a
        // round is in flight supersedes it, so the pending verdicts cannot
        // submit bytes that no longer exist (TOCTOU, sugar-forms-002).
        if ($this->asyncValidating && self::isValueEdit($msg)) {
            return $this->supersedeAsyncRoundOn($this->forward($msg));
        }

        return $this->forward($msg);
    }

    /**
     * The mutating keystrokes that change a field value (and thus make a
     * settled {@see FormAsyncValidatedMsg} overlay stale). Navigation,
     * abort and submit chords keep their verdicts.
     */
    private static function isValueEdit(Msg $msg): bool
    {
        return $msg instanceof KeyMsg && in_array(
            $msg->type,
            [KeyType::Char, KeyType::Space, KeyType::Backspace, KeyType::Delete],
            true,
        );
    }

    /**
     * Apply the async-error clear on top of whatever forward() produced
     * (the forwarded field state is kept; only the Form overlay resets).
     *
     * @param array{0:Model, 1:?\Closure} $result
     * @return array{0:Model, 1:?\Closure}
     */
    private function clearAsyncErrorsOn(array $result): array
    {
        $next = $result[0];
        if ($next instanceof self && $next->asyncErrors !== []) {
            $result[0] = $next->mutate(asyncErrors: []);
        }

        return $result;
    }

    /**
     * Supersede an in-flight async round on top of whatever forward()
     * produced: bump the seq so the pending verdicts fail the guard in
     * {@see applyAsyncVerdicts()} and clear the validating flag, so a
     * later Enter starts a fresh round on the CURRENT bytes instead of
     * being swallowed by the pending-round gate. The batch promise still
     * settles — its message simply lands as a superseded seq and drops.
     *
     * @param array{0:Model, 1:?\Closure} $result
     * @return array{0:Model, 1:?\Closure}
     */
    private function supersedeAsyncRoundOn(array $result): array
    {
        $next = $result[0];
        if ($next instanceof self && $next->asyncValidating) {
            $result[0] = $next->mutate(
                asyncValidating: false,
                asyncValidationSeq: $next->asyncValidationSeq + 1,
            );
        }

        return $result;
    }

    /**
     * Enter on the last field of the last visible group: revalidate the current
     * group and either submit (every field clean) or keep the form open, moving
     * focus to the first erroring field. Extracted from {@see update()} to keep
     * the submit path flat.
     *
     * When a field errors we blur the field that was focused and focus() the
     * target so the cursor — and its blink Cmd — follow the error rather than
     * stranding on the last field, which never submitted. (A bare focusedIndex
     * hop would leave the old field rendering its cursor and the new one with
     * none.)
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function submitOrGateLastGroup(): array
    {
        // A round is already in flight — a second Enter (or any
        // submit chord) is ignored rather than restarting the batch and
        // orphaning the pending verdicts.
        if ($this->asyncValidating) {
            return [$this, null];
        }
        // Revalidate every field in the current group so that untouched-but-
        // required fields surface their errors, tracking the first that fails.
        $revalidated = [];
        $firstErrorIdx = null;
        $hidden = $this->hiddenFieldsIn($this->groupIndex);
        // Pre-scan: fields that will still be answering when the sync
        // gate passes. A field implementing AsyncValidatable without a set
        // async validator is a settled no-op — it must not delay submit.
        // asyncValidator() lives on the HasAsyncValidation trait, not the
        // interface, so custom implementors are trusted with their own
        // always-async shape (method_exists seam, no interface BC break).
        $asyncFlights = [];
        foreach ($this->fieldsByGroup[$this->groupIndex] as $i => $f) {
            if (isset($hidden[$i]) || $f->skippable()) {
                continue;
            }
            if ($f instanceof AsyncValidatable
                && (!method_exists($f, 'asyncValidator') || $f->asyncValidator() !== null)
            ) {
                $asyncFlights[$f->key()] = $f;
            }
        }
        foreach ($this->fieldsByGroup[$this->groupIndex] as $i => $f) {
            // A hidden field does not exist for the submit gate: its
            // (possibly stale, possibly required-and-empty) value must
            // neither block submission nor steal focus.
            if (isset($hidden[$i])) {
                $revalidated[$i] = $f;
                continue;
            }
            $rf = $f->revalidate();
            $revalidated[$i] = $rf;
            if ($firstErrorIdx === null && $rf->error() !== null && $rf->error() !== '') {
                $firstErrorIdx = $i;
            }
        }
        if ($firstErrorIdx === null) {
            if ($asyncFlights === []) {
                return [$this->mutate(submitted: true), Cmd::quit()];
            }
            // Sync-clean but async validators are still answering: the form
            // Stays open in a pending round (gate is
            // WIRED here, not disclosed as a host duty per the fix-not-
            // delete ruling). Further Enter is ignored while in flight;
            // the batch settles onto FormAsyncValidatedMsg at the door.
            $seq = $this->asyncValidationSeq + 1;

            return [
                $this->mutate(asyncValidating: true, asyncErrors: [], asyncNotices: [], asyncValidationSeq: $seq),
                fn (): AsyncCmd => $this->asyncValidationCmd($asyncFlights, $seq),
            ];
        }

        [$rows, $cmd] = $this->gateFocus($revalidated, $firstErrorIdx);
        $newByGroup = $this->fieldsByGroup;
        $newByGroup[$this->groupIndex] = $rows;

        return [$this->mutate(fieldsByGroup: $newByGroup, focusedIndex: $firstErrorIdx), $cmd];
    }

    /**
     * Move focus to a failing field: blur the incumbent so exactly one
     * cursor paints, and take the blink Cmd from the target's focus().
     * Shared by the sync gate and the async verdict application.
     *
     * @param array<int, Field> $rows
     * @return array{0:array<int, Field>, 1:?\Closure}
     */
    private function gateFocus(array $rows, int $targetIdx): array
    {
        $cmd = null;
        if ($targetIdx !== $this->focusedIndex) {
            if (isset($rows[$this->focusedIndex])) {
                $rows[$this->focusedIndex] = $rows[$this->focusedIndex]->blur();
            }
            [$focused, $cmd] = $rows[$targetIdx]->focus();
            $rows[$targetIdx] = $focused;
        }

        return [$rows, $cmd];
    }

    /**
     * The in-flight batch promise: every async validator answers
     * (or fails) and the settled verdicts ride back as one
     * {@see FormAsyncValidatedMsg}. Rejections are ABSORBED per field — a
     * validator that cannot answer BLOCKS submit with a typed verdict
     * (fail-closed: an unanswered security-flavored check must never wave
     * data through) — so the batch promise never rejects and the Program
     * otherwise-arm stays a true can't-happen for this path.
     *
     * @param array<string, AsyncValidatable> $flights
     */
    private function asyncValidationCmd(array $flights, int $seq): AsyncCmd
    {
        $settled = [];
        foreach ($flights as $key => $field) {
            $settled[$key] = $field->validateAsync()
                ->then(static fn (mixed $verdict): ?string => $verdict === true || $verdict === null || $verdict === ''
                    ? null
                    : (string) $verdict)
                ->otherwise(static fn (\Throwable $e): string => Lang::t('form.async_unavailable', ['field' => $key, 'reason' => $e->getMessage()]));
        }

        $round = \React\Promise\all($settled)->then(
            /** @param array<string,string|null> $verdicts */
            static function (array $verdicts) use ($seq): FormAsyncValidatedMsg {
                $errors = [];
                foreach ($verdicts as $key => $verdict) {
                    if ($verdict !== null && $verdict !== '') {
                        $errors[$key] = $verdict;
                    }
                }

                return new FormAsyncValidatedMsg($errors, $seq);
            }
        );

        return new AsyncCmd($round);
    }

    /**
     * Apply a settled round: clean -> submit and quit (the submit the user
     * pressed); failures -> stay open, overlay the verdicts, and move focus
     * to the first failing visible field (mirroring the sync gate). A
     * verdict from a superseded round is dropped — the seq guard says which
     * state it judged.
     *
     * Only a verdict the sync gate would also judge may block: the gate
     * skips hidden and skippable rows, so a verdict for one of those (the
     * host hid the field between press and settle) or for a key that left
     * the form cannot be fixed by anyone at the keyboard. It becomes a
     * {@see $asyncNotices} entry instead of an unbreakable lock, and a round
     * whose verdicts are ALL of that kind ends without blocking the submit.
     */
    private function applyAsyncVerdicts(FormAsyncValidatedMsg $msg): array
    {
        if ($msg->seq !== $this->asyncValidationSeq) {
            return [$this, null];
        }
        if ($msg->errors === []) {
            return [
                $this->mutate(asyncValidating: false, asyncErrors: [], asyncNotices: [], submitted: true),
                Cmd::quit(),
            ];
        }

        $byGroup = $this->fieldsByGroup;
        $rows    = $byGroup[$this->groupIndex];
        $hidden  = $this->hiddenFieldsIn($this->groupIndex);
        // The keys this gate can act on, in row order: exactly the fields
        // submitOrGateLastGroup() revalidates. First row wins a duplicated
        // key, same read the old scan had.
        $actionable = [];
        foreach ($rows as $i => $f) {
            if (!isset($hidden[$i]) && !$f->skippable()) {
                $actionable[$f->key()] ??= $i;
            }
        }
        // Which keys the form knows at all — the notice tells a hidden
        // field apart from a verdict for a field that no longer exists.
        $known = [];
        foreach ($byGroup as $groupRows) {
            foreach ($groupRows as $f) {
                $known[$f->key()] = true;
            }
        }

        $blocking = [];
        $notices  = [];
        foreach ($msg->errors as $key => $verdict) {
            if (isset($actionable[$key])) {
                $blocking[$key] = $verdict;
                continue;
            }
            $notices[$key] = Lang::t(
                isset($known[$key]) ? 'form.async_verdict_hidden' : 'form.async_verdict_unknown',
                ['field' => $key, 'verdict' => $verdict],
            );
        }
        $target = null;
        foreach ($actionable as $key => $i) {
            if (isset($blocking[$key])) {
                $target = $i;
                break;
            }
        }

        if ($blocking === []) {
            // Nothing the user can act on failed: end the round without
            // holding the gate. Focus stays put (an invisible caret is not a
            // fix path either) and the next Enter reaches the submit — the
            // notice row is what the user is told instead of a dead form.
            return [
                $this->mutate(asyncValidating: false, asyncErrors: [], asyncNotices: $notices),
                null,
            ];
        }

        [$rows, $cmd] = $this->gateFocus($rows, $target);
        $byGroup[$this->groupIndex] = $rows;

        return [
            $this->mutate(
                fieldsByGroup: $byGroup,
                focusedIndex: $target,
                asyncValidating: false,
                asyncErrors: $blocking,
                asyncNotices: $notices,
            ),
            $cmd,
        ];
    }

    /**
     * Render the form as a multi-line ANSI string. Honours the
     * {@see withAccessible()} switch — when on, degrades to plain-text
     * rows: the focused field's one "label: value" line plus its verdict
     * rows, the group title/description and Step-of-N context, the async
     * notices and the run-state line after submit/abort. The non-focused
     * fields and the error summary stay out (screen-reader friendly).
     */
    public function view(): string
    {
        if ($this->accessible) {
            return $this->accessibleView();
        }
        $group = $this->groups[$this->groupIndex];
        $theme = $group->theme ?? $this->theme;
        $blocks = [];
        if ($group->title !== '') {
            $blocks[] = $this->clipToWidth($theme->title->render($group->title));
        }
        if ($group->description !== '') {
            $blocks[] = $this->clipToWidth($theme->description->render($group->description));
        }
        $hidden = $this->hiddenFieldsIn($this->groupIndex);
        foreach ($this->fieldsByGroup[$this->groupIndex] as $i => $f) {
            // Hidden fields do not render — except a field the host focused
            // by name via withFocus()/focusField(), so the caret is never
            // invisible.
            if (isset($hidden[$i]) && $i !== $this->focusedIndex) {
                continue;
            }
            if (self::widthAware($f) && $this->width > 0) {
                // The form budget threads into the
                // field's native knob (clamped, never enlarged), and every
                // line of the composed block is clipped as a safety net —
                // title/description/error rows included.
                $blocks[] = $this->clipToWidth($this->applyFormWidth($f)->view($this->showErrors, $theme));
            } else {
                // The exemptions compose at natural width — no knob is
                // threaded into them — but the clip stays a HARD SAFETY
                // CEILING on every emitted line: a Date grid or a
                // FilePicker row carrying a whole filesystem path must
                // not overshoot the declared budget (soft-wrap, desynced
                // height/mouse zones). Cell-safe: truncateAnsi is SGR-aware.
                $blocks[] = $this->clipToWidth($f->view($this->showErrors, $theme));
            }
            // A settled async verdict on THIS field paints as its
            // error row too — sync errors come from the field's own
            // validator, async ones are form-held overlay state (the field
            // cannot know them), so the Form composes the row. showErrors
            // gates it exactly like the field-level inline row.
            $asyncVerdict = $this->asyncErrors[$f->key()] ?? null;
            if ($this->showErrors && $asyncVerdict !== null && $asyncVerdict !== '') {
                $blocks[] = $this->clipToWidth($theme->error->render('! ' . RenderSafe::clean($asyncVerdict)));
            }
        }
        foreach ($this->asyncNotices as $notice) {
            // A verdict the gate refused to block on is still TOLD: one
            // form-level row naming the key, the reason and the verdict.
            $blocks[] = $this->clipToWidth($theme->error->render('! ' . RenderSafe::clean($notice)));
        }
        if ($this->asyncValidating) {
            // The round is in flight — say so instead of painting a
            // dead form while the async validators answer.
            $blocks[] = $this->clipToWidth($theme->description->render(Lang::t('form.validating')));
        }
        if (count($this->groups) > 1 && $this->showHelp && $group->showHelp) {
            // The Step-of-N copy rides the catalogue; en bytes are
            // identical to the pre-catalogue sprintf it replaces.
            $blocks[] = $this->clipToWidth($theme->help->render(
                Lang::t('form.step_of', ['current' => $this->groupIndex + 1, 'total' => count($this->groups)])
            ));
        }
        if ($this->errorSummary && $this->hasErrors()) {
            $blocks[] = $this->clipToWidth($this->renderErrorSummary($theme));
        }
        $body = implode("\n\n", $blocks);
        // The two terminal lines were the last
        // chrome drawn as raw literals outside the theme; they now route
        // through the catalogue and the submitted/aborted slots, whose
        // plain defaults reproduce the old bytes exactly.
        if ($this->submitted) {
            return $body . "\n\n" . $this->clipToWidth($theme->submitted->render(Lang::t('form.submitted')));
        }
        if ($this->aborted) {
            return $body . "\n\n" . $this->clipToWidth($theme->aborted->render(Lang::t('form.aborted')));
        }
        return $body;
    }

    /**
     * Plain-text fallback for screen readers / non-TUI contexts. Honest
     * scope (m8, widened by sugar-forms-005): the FOCUSED field's one
     * "label: value" line — a value carrying newlines folds each LF into
     * " · " so the ONE-line contract holds (sugar-forms-051) — plus the
     * group title/description and "Step X of Y" pagination the TUI view
     * draws, the focused field's sync `! error` row and its settled async
     * verdict, the form-level async notices, a validating line while an
     * async round is in flight, and the run-state line after submit/abort.
     * What stays out: the non-focused fields' rows and the error-summary
     * block; values that carry an echo mode (Input password/mask) project
     * through the same display characters the TUI shows, never the stored
     * secret. Programs that want the full page layout render the normal
     * view(); see examples/ for runnable shapes.
     */
    private function accessibleView(): string
    {
        $group = $this->groups[$this->groupIndex];
        $rows  = [];
        if ($group->title !== '') {
            $rows[] = RenderSafe::clean($group->title);
        }
        if ($group->description !== '') {
            $rows[] = RenderSafe::clean($group->description);
        }
        if (count($this->groups) > 1 && $this->showHelp && $group->showHelp) {
            $rows[] = Lang::t('form.step_of', ['current' => $this->groupIndex + 1, 'total' => count($this->groups)]);
        }
        $field = $this->focusedField();
        if ($field !== null) {
            $title = $field->getTitle();
            $value = $field instanceof Input
                ? $field->displayValue()
                : (self::coerceString($field->value()) ?? '');
            $line  = $title === '' ? $value : ($title . ': ' . $value);
            // (M8): titles/errors/values all reach a terminal surface.
            // RenderSafe::clean deliberately spares LF, so a Text value
            // carrying newlines would forge extra rows on this one-line
            // surface — fold each LF into a visible separator.
            $rows[] = strtr(RenderSafe::clean($line), ["\n" => ' · ']);
            $err = $field->error();
            if ($this->showErrors && $err !== null) {
                $rows[] = '! ' . RenderSafe::clean($err);
            }
            // A settled async verdict on the focused field is its error row
            // here too: the overlay is form-held state the field cannot
            // know, and the accessible view used to drop it silently
            // (sugar-forms-005). showErrors gates it exactly like the TUI
            // composition.
            $asyncVerdict = $this->asyncErrors[$field->key()] ?? null;
            if ($this->showErrors && $asyncVerdict !== null && $asyncVerdict !== '') {
                $rows[] = '! ' . RenderSafe::clean($asyncVerdict);
            }
        }
        foreach ($this->asyncNotices as $notice) {
            // A verdict the gate refused to block on is still TOLD —
            // form-level, naming key, reason and verdict, as in view().
            $rows[] = '! ' . RenderSafe::clean($notice);
        }
        if ($this->asyncValidating) {
            $rows[] = Lang::t('form.validating');
        }
        if ($this->submitted) {
            $rows[] = Lang::t('form.submitted');
        } elseif ($this->aborted) {
            $rows[] = Lang::t('form.aborted');
        }

        return implode("\n", $rows);
    }

    /**
     * Render error summary as a formatted block using the theme's
     * error styling for each entry.
     */
    /** Fields that carry a real width knob  (the thread set). */
    private static function widthAware(Field $f): bool
    {
        return $f instanceof Input
            || $f instanceof Text
            || $f instanceof NumberField
            || $f instanceof Select
            || $f instanceof MultiSelect
            || $f instanceof Slider
            || $f instanceof RadioPills;
    }

    /**
     * Thread the form's width budget into one width-aware field, keeping
     * the field's own narrower budget where it set one. Unbounded encodings
     * differ per field (0 for the text inputs and MultiSelect, null for
     * RadioPills, always-concrete for Slider and ItemList) and normalise to
     * "adopt the ceiling" here.
     */
    private function applyFormWidth(Field $f): Field
    {
        $current = match (true) {
            $f instanceof Input       => $f->input->width,
            $f instanceof Text        => $f->area->width,
            $f instanceof NumberField => $f->text->width,
            $f instanceof Select      => $f->list->width,
            $f instanceof MultiSelect => $f->width,
            $f instanceof Slider      => $f->width,
            $f instanceof RadioPills  => $f->width ?? 0,
            default                   => 0,
        };
        // The text fields measure their scroll window on the BUFFER TEXT
        // alone — the prompt/prefix/suffix (and TextArea's line-number
        // gutter) ride on top of it. Thread the budget minus that chrome
        // so the composed caret row fits the ceiling; a clip-only thread
        // would lop the caret off the tail of the row. clipToWidth stays
        // the safety net for rows no knob can bound (titles, errors).
        $budget = max(1, match (true) {
            $f instanceof Input       => $this->width - self::inputChrome($f->input),
            $f instanceof NumberField => $this->width - self::inputChrome($f->text),
            $f instanceof Text        => $this->width - self::areaChrome($f->area),
            default                   => $this->width,
        });
        return $f->withWidth($current > 0 ? min($current, $budget) : $budget);
    }

    /** Zero-cell chrome a TextInput paints outside its width-measured window. */
    private static function inputChrome(TextInput $input): int
    {
        return Width::of($input->prompt) + Width::of($input->prefix) + Width::of($input->suffix);
    }

    /** Zero-cell chrome around TextArea's wrap window (static prompt + gutter). */
    private static function areaChrome(TextArea $area): int
    {
        $gutter = $area->showLineNumbers
            ? max(2, strlen((string) count($area->lines)) + 1) + 1
            : 0;
        return Width::of($area->prompt) + $gutter;
    }

    /** Per-line cell-clip (SGR-aware) — no-op while the form has no width budget. */
    private function clipToWidth(string $block): string
    {
        if ($this->width <= 0 || $block === '') {
            return $block;
        }
        return implode("\n", array_map(
            fn (string $line): string => Width::truncateAnsi($line, $this->width),
            explode("\n", $block),
        ));
    }

    private function renderErrorSummary(Theme $theme): string
    {
        $lines = [];
        foreach ($this->errors() as $key => $error) {
            $field = $this->findFieldByKey($key);
            $title = $field !== null ? $field->getTitle() : $key;
            // (M8): validator error strings are built from untrusted
            // input — clean before styling so the theme's own SGR is the
            // only escape sequence that reaches the terminal.
            // The per-field bullet rides the split
            // errorSummaryItem slot (huh's pair), not the field-error slot.
            $lines[] = $theme->errorSummaryItem->render(RenderSafe::clean($title . ': ' . $error));
        }
        return implode("\n", $lines);
    }

    /**
     * Find a field by its key across all groups.
     */
    private function findFieldByKey(string $key): ?Field
    {
        foreach ($this->fieldsByGroup as $fields) {
            foreach ($fields as $f) {
                if ($f->key() === $key) {
                    return $f;
                }
            }
        }
        return null;
    }

    /**
     * Final value map keyed on each field's {@see Field::key()}.
     * Hidden groups, hidden fields and skippable fields (notes,
     * separators) are excluded — only fields that participate in the user-driven flow
     * appear in the result.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        if ($this->valuesMemo !== null) {
            return $this->valuesMemo;
        }
        // F2/2.9: the walk shape is shared with
        // collectValues() (navigation's hide-predicate input) via valueWalk().
        return $this->valuesMemo = $this->valueWalk(stopBeforeGroup: null);
    }

    /**
     * Shared group-walk used by {@see values()} and {@see collectValues()}
     * (F2). Collects non-skippable field values per group,
     * optionally stopping before a group index, and skips groups AND fields
     * whose hideFunc fires against the progressively accumulated map — the
     * progressive convention every consumer shares. Hidden fields are never
     * part of the map, so no later predicate (group or field) can see them.
     *
     * @return array<string,mixed>
     */
    private function valueWalk(?int $stopBeforeGroup): array
    {
        $out         = [];
        $accumulated = [];
        foreach ($this->groups as $i => $group) {
            if ($stopBeforeGroup !== null && $i >= $stopBeforeGroup) {
                break;
            }
            if ($group->isHidden($accumulated)) {
                continue;
            }
            foreach ($this->fieldsByGroup[$i] as $f) {
                if ($f->skippable()) {
                    continue;
                }
                if ($f->isHidden($accumulated)) {
                    continue;
                }
                $out[$f->key()]         = $f->value();
                $accumulated[$f->key()] = $f->value();
            }
        }
        return $out;
    }

    /**
     * Restore values from a persisted snapshot (5.9 era).
     * The symmetric counterpart of
     * {@see values()}: `hydrate($form->values())` round-trips every field.
     * Dispatch is on the {@see Hydratable} capability interface (the
     * {@see Field} interface stays un-widened): Input / Text / Color /
     * Select take stringables, MultiSelect takes its option string list,
     * Confirm takes a bool, Slider takes int|float, NumberField takes
     * int|float|null (null restores the empty box), Date and FilePicker
     * take null|string (FilePicker the selected path — never navigation
     * state), RadioPills takes a null|string option label. Third-party
     * fields hydrate identically by implementing {@see Hydratable}.
     *
     * Fail loud, atomically: every key is located and type-checked BEFORE any
     * field is touched, so a bad map cannot half-hydrate. An unknown key, a
     * key belonging to a skippable field, a value whose type the field cannot
     * accept, or a field that never opted in (a plain {@see Field}
     * implementation) all throw an {@see \InvalidArgumentException} naming the
     * offending key.
     *
     * Hydration deliberately bypasses per-keystroke guards (Input char limits
     * still clamp inside the {@see TextInput}, MultiSelect caps are surfaced as
     * the constraint error instead of dropping picks) — the snapshot is the
     * caller's trusted saved state; validation answers it via
     * {@see validateAll()} / the submit gate afterwards.
     *
     * One divergence class is TOLD, not thrown: a
     * Select whose snapshot value is no longer among its options keeps the
     * restore succeeding (withSelected()'s documented public no-op) and
     * records a per-field note on the returned form's {@see $hydrateNotes}
     * map. A clean hydrate resets the slot to empty.
     *
     * @param array<string,mixed> $values
     */
    public function hydrate(array $values): self
    {
        if ($values === []) {
            // Pinned early-exit (identity): a no-op hydrate touches nothing —
            // including the $hydrateNotes slot, which keeps telling the last
            // real hydrate's divergences until the next non-empty call
            // replaces it.
            return $this;
        }

        // Pass 1 — parse the whole map to trusted setter closures before
        // mutating anything (Law: boundary parsing, atomic application).
        $applies = [];
        foreach ($values as $key => $raw) {
            $key    = (string) $key;
            $target = $this->locateField($key);
            if ($target === null) {
                throw new \InvalidArgumentException(Lang::t('form.hydrate_unknown_key', ['key' => $key]));
            }
            [$group, $index] = $target;
            $field = $this->fieldsByGroup[$group][$index];
            if ($field->skippable()) {
                // Notes / separators never appear in values(); a key colliding
                // with one is a caller mistake, not a silent no-op.
                throw new \InvalidArgumentException(Lang::t('form.hydrate_skippable', ['key' => $key]));
            }
            $applies[] = [$group, $index, self::hydrateSetter($field, $key, $raw)];
        }

        // Pass 2 — apply onto one working copy so the fluent chain costs a
        // single mutate() (each setter returns the new field instance).
        //$notes collects divergence notes from setters that decline a
        // parsed value (an absent Select option): the restore still succeeds,
        // the divergence is told on the returned form's hydrateNotes slot.
        $fieldsByGroup = $this->fieldsByGroup;
        $notes         = [];
        foreach ($applies as [$group, $index, $setter]) {
            $fieldsByGroup[$group][$index] = $setter($fieldsByGroup[$group][$index], $notes);
        }

        return $this->mutate(fieldsByGroup: $fieldsByGroup, hydrateNotes: $notes);
    }

    /**
     * Resolve the field's hydration hook after the opt-in gate. A field
     * persists itself by implementing {@see Hydratable} ; the
     * closed match over concrete final classes is gone, so third-party
     * fields are as hydratable as the shipped ones. Returns a closure
     * (Field, notes-by-ref)→Field so application stays decoupled from
     * resolution (pass 1 judges, pass 2 writes) and a field that declines
     * Its value can surface an divergence note without throwing.
     *
     * @return \Closure(Field, array<string,string>): Field
     */
    private static function hydrateSetter(Field $field, string $key, mixed $raw): \Closure
    {
        if (!$field instanceof Hydratable) {
            throw new \InvalidArgumentException(Lang::t('form.hydrate_not_hydratable', [
                'key' => $key, 'type' => get_debug_type($field),
            ]));
        }
        return static function (Field $f, array &$notes) use ($raw): Field {
            \assert($f instanceof Hydratable); // same slot, parsed in pass 1
            return $f->hydrateValue($raw, $notes);
        };
    }

    /**
     * Untyped value lookup by key. Returns the field's raw `value()`
     * for the given key, or `$default` when the key is unknown or the
     * containing group is hidden.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $values = $this->values();
        return array_key_exists($key, $values) ? $values[$key] : $default;
    }

    /**
     * String accessor — coerces scalar or stringable values; arrays are
     * imploded with `, ` to mirror charmbracelet/huh `GetString`. Returns `$default`
     * on missing key or values that don't coerce sensibly.
     */
    public function string(string $key, string $default = ''): string
    {
        return self::coerceString($this->get($key)) ?? $default;
    }

    /**
     * @deprecated Use the bare {@see self::string()} read (accessor era,
     * 2026-10-24). REMOVED-IN: 2.0.0
     */
    public function getString(string $key, string $default = ''): string { return $this->string($key, $default); }

    /**
     * The string coercion shared by {@see string()} and the accessible
     * view: scalars cast, bools spell `true`/`false`, arrays (MultiSelect)
     * implode with `, ` as charmbracelet/huh `GetString` does. Null when the value has
     * no sensible string form (null, non-stringable objects).
     */
    private static function coerceString(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_string($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        if (is_array($v)) {
            return implode(', ', array_map(static fn ($x) => (string) $x, $v));
        }
        if (is_object($v) && method_exists($v, '__toString')) {
            return (string) $v;
        }
        return null;
    }

    /**
     * Int accessor — coerces numeric values via `(int) $v`. Strings
     * that aren't numeric return `$default`.
     */
    public function int(string $key, int $default = 0): int
    {
        $v = $this->get($key);
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_string($v) && is_numeric($v)) {
            return (int) $v;
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        return $default;
    }

    /**
     * @deprecated Use the bare {@see self::int()} read (accessor era,
     * 2026-10-24). REMOVED-IN: 2.0.0
     */
    public function getInt(string $key, int $default = 0): int { return $this->int($key, $default); }

    /**
     * Bool accessor — true / false / "true" / "false" / "yes" / "no" /
     * "1" / "0" / 1 / 0. Anything else returns `$default`.
     */
    public function bool(string $key, bool $default = false): bool
    {
        $v = $this->get($key);
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v)) {
            return $v !== 0;
        }
        if (is_string($v)) {
            $low = strtolower(trim($v));
            return match ($low) {
                'true', 'yes', 'y', '1', 'on'   => true,
                'false', 'no', 'n', '0', 'off' => false,
                default                          => $default,
            };
        }
        return $default;
    }

    /**
     * @deprecated Use the bare {@see self::bool()} read (accessor era,
     * 2026-10-24). REMOVED-IN: 2.0.0
     */
    public function getBool(string $key, bool $default = false): bool { return $this->bool($key, $default); }

    /**
     * Array accessor — returns a list when the underlying value is an
     * array (multi-select); a single-element list when the value is
     * a non-empty scalar; an empty list otherwise.
     *
     * @return list<mixed>
     */
    public function array(string $key): array
    {
        $v = $this->get($key);
        if (is_array($v)) {
            return array_values($v);
        }
        if ($v === null || $v === '' || $v === false) {
            return [];
        }
        return [$v];
    }

    /**
     * @deprecated Use the bare {@see self::array()} read (accessor era,
     * 2026-10-24). REMOVED-IN: 2.0.0
     */
    public function getArray(string $key): array { return $this->array($key); }

    /** True after the last interactive field's Enter — `values()` is final. */
    public function isSubmitted(): bool { return $this->submitted; }
    /** True after Esc / Ctrl-C — partial values may still be available via `values()`. */
    public function isAborted(): bool   { return $this->aborted; }

    /**
     * The run's outcome as one value object — the P2-6 fold of
     * `values()` + `isSubmitted()` + `isAborted()` into a {@see FormResult}.
     * Read-only: it snapshots the current answers without touching model state.
     */
    public function result(): FormResult
    {
        return FormResult::new($this->values(), $this->submitted, $this->aborted);
    }

    /** The focused field, or null when the form is empty / submitted / aborted. */
    public function focusedField(): ?Field
    {
        return $this->fieldsByGroup[$this->groupIndex][$this->focusedIndex] ?? null;
    }

    /**
     * @deprecated Use the bare {@see self::focusedField()} read; the alias
     * for charmbracelet/huh `GetFocusedField` (accessor era, 2026-10-24).
     * REMOVED-IN: 2.0.0
     */
    public function getFocusedField(): ?Field { return $this->focusedField(); }

    /**
     * Move focus to the field with the given key.
     *
     * Fluent builder mirroring {@see nextGroup()}: performs the full
     * blur-old / focus-new dance — including the cross-group jump when the
     * key lives on another page — and discards the focus Cmd (cursor blink
     * etc.), exactly like the group-jump verbs. Use {@see focusField()}
     * instead when you need the Cmd, e.g. when driving focus from inside
     * the host's own update() handler.
     *
     * Early-exit (same instance returned) when the key matches no field,
     * when the match is already focused, or when the target is skippable —
     * notes and separators do not take focus, and honouring the request
     * would strand an un-focusable cursor. Hidden groups and hidden fields
     * are deliberately NOT refused: this is the programmatic escape hatch,
     * the host asked for it by name (a focused hidden field still renders).
     */
    public function withFocus(string $key): self
    {
        [$next, ] = $this->focusField($key);
        return $next;
    }

    /**
     * Programmatic focus with the TEA-shaped return.
     * Same rules as {@see withFocus()}; additionally surfaces the focused
     * field's focus Cmd (blink / preload) so the runtime can schedule it.
     *
     * @return array{0:self, 1:?\Closure}
     */
    public function focusField(string $key): array
    {
        $target = $this->locateField($key);
        if ($target === null) {
            return [$this, null];
        }
        [$group, $index] = $target;
        if ($group === $this->groupIndex && $index === $this->focusedIndex) {
            return [$this, null];
        }
        if ($this->fieldsByGroup[$group][$index]->skippable()) {
            return [$this, null];
        }

        $fieldsByGroup = $this->fieldsByGroup;
        // Blur the currently focused field (identity-safe on an empty page).
        $cur = $fieldsByGroup[$this->groupIndex];
        if (isset($cur[$this->focusedIndex])) {
            $cur[$this->focusedIndex] = $cur[$this->focusedIndex]->blur();
            $fieldsByGroup[$this->groupIndex] = $cur;
        }
        // Focus the target.
        $targetFields      = $fieldsByGroup[$group];
        [$focused, $cmd]   = $targetFields[$index]->focus();
        $targetFields[$index] = $focused;
        $fieldsByGroup[$group] = $targetFields;

        return [
            $this->mutate(fieldsByGroup: $fieldsByGroup, groupIndex: $group, focusedIndex: $index),
            $cmd,
        ];
    }

    /**
     * Locate a field by key across all groups, returning its
     * [group, field] indices or null when no field carries the key.
     * Index-shaped sibling of the key lookup in {@see renderErrorSummary()}.
     *
     * @return ?array{0:int, 1:int}
     */
    private function locateField(string $key): ?array
    {
        foreach ($this->fieldsByGroup as $group => $fields) {
            foreach ($fields as $index => $f) {
                if ($f->key() === $key) {
                    return [$group, $index];
                }
            }
        }
        return null;
    }

    /**
     * Validation errors keyed by field key. Hidden groups, hidden fields
     * and skippable fields (Note) are excluded. Empty when every visible field
     * validates cleanly. Mirrors charmbracelet/huh.`Errors()`.
     *
     * @return array<string, string>
     */
    public function errors(): array
    {
        $out = [];
        $accumulated = [];
        foreach ($this->groups as $i => $group) {
            if ($group->isHidden($accumulated)) {
                continue;
            }
            foreach ($this->fieldsByGroup[$i] as $f) {
                if ($f->skippable() || $f->isHidden($accumulated)) {
                    continue;
                }
                $accumulated[$f->key()] = $f->value();
                $err = $f->error();
                if ($err !== null && $err !== '') {
                    $out[$f->key()] = $err;
                }
            }
        }
        // Settled async verdicts join the error surface (summary +
        // hasErrors read this method). A sync field error wins over the
        // overlay for the same key — the sync gate ran on the same value.
        foreach ($this->asyncErrors as $key => $verdict) {
            $out[$key] ??= $verdict;
        }
        return $out;
    }

    /**
     * True when any visible field has a non-empty validation error.
     */
    public function hasErrors(): bool
    {
        return $this->errors() !== [];
    }

    /**
     * Run all field validators and return the full error map.
     * Unlike {@see errors()} which only reports per-field inline errors
     * (min/max violations, format errors), this also triggers any
     * attached validators so cross-field constraints are evaluated.
     * Returns `array<fieldKey, errorMessage>` for fields that fail.
     * Mirrors charmbracelet/huh.`ValidateAll()`.
     *
     * F2/2.1: single progressive pass. The old shape
     * walked every group twice — once to build the FULL accumulated value
     * map, once to revalidate while testing group visibility against it —
     * i.e. O(2n) plus a convention mismatch: visibility was decided from
     * values collected across ALL groups (including not-yet-visited ones),
     * while {@see values()}/pagination decide it progressively. The pass
     * now accumulates as it goes (the house progressive convention) and
     * calls revalidate() inline; validators are self-contained per field,
     * so first-error ordering and the error map are unchanged.
     *
     * @return array<string, string>
     */
    public function validateAll(): array
    {
        $out         = [];
        $accumulated = [];
        foreach ($this->groups as $i => $group) {
            if ($group->isHidden($accumulated)) {
                continue;
            }
            foreach ($this->fieldsByGroup[$i] as $f) {
                if ($f->skippable() || $f->isHidden($accumulated)) {
                    continue;
                }
                $accumulated[$f->key()] = $f->value();
                // revalidate() forces validators/constraints to run even on
                // untouched fields; the recomputed field is query-only.
                $err = $f->revalidate()->error();
                if ($err !== null && $err !== '') {
                    $out[$f->key()] = $err;
                }
            }
        }
        return $out;
    }

    /**
     * Async counterpart to {@see validateAll()} (plan 5.2, lane y3):
     * walks the SAME progressive pass (hidden groups skipped, skippable
     * fields skipped, values accumulated as it goes) but resolves through
     * the event loop instead of returning inline. Fields implementing
     * {@see AsyncValidatable} answer with a promise; every other field is
     * resolved immediately from its synchronous revalidate() — so a form of
     * purely synchronous fields settles in one microtask with EXACTLY the
     * map `validateAll()` returns (parity pinned in FormAsyncValidateTest).
     *
     * The library adds no timeout around the caller's promise (
     * hanging validator hangs only its own promise; bounding it is the
     * consumer's product decision, e.g. via sugar-async AsyncOps).
     * A rejected field promise rejects the aggregate map: "could not
     * answer" never masquerades as "valid" or "invalid".
     *
     * CONCURRENCY SHAPE: dispatch is UNBOUNDED. Every
     * field promise is created in the synchronous loop above, so one
     * validateAsync() call fires every async validator of the form AT
     * ONCE — a 20-field form issues 20 simultaneous requests. Chunking or
     * a concurrency ceiling lives in the HOST: wrap the per-field call in
     * a sugar-async throttle before handing it here. And the drain is
     * silent: React's aggregate rejects on the FIRST rejection, but the
     * outstanding promises are not cancellable — they all run to
     * completion and their verdicts are dropped. The submit-gate path
     * ({@see asyncValidationCmd}) sidesteps both by absorbing rejections
     * per field into a typed verdict, so that batch always settles whole.
     *
     * Mirrors no upstream symbol: charmbracelet/huh validates synchronously
     * only; this is the SugarCraft async extension of `ValidateAll()`.
     *
     * @return PromiseInterface<array<string,string>>
     */
    public function validateAsync(): PromiseInterface
    {
        $promises    = [];
        $accumulated = [];
        foreach ($this->groups as $i => $group) {
            if ($group->isHidden($accumulated)) {
                continue;
            }
            foreach ($this->fieldsByGroup[$i] as $f) {
                if ($f->skippable() || $f->isHidden($accumulated)) {
                    continue;
                }
                $accumulated[$f->key()] = $f->value();
                if ($f instanceof AsyncValidatable) {
                    $promises[$f->key()] = $f->validateAsync();
                    continue;
                }
                // Synchronous field: identical recompute to validateAll(); a
                // throwing validator propagates synchronously, never swallowed.
                $err       = $f->revalidate()->error();
                $promises[$f->key()] = \React\Promise\resolve($err !== null && $err !== '' ? $err : null);
            }
        }
        return \React\Promise\all($promises)->then(
            /** @param array<string,?string> $errors */
            static function (array $errors): array {
                $out = [];
                foreach ($errors as $key => $err) {
                    if ($err !== null && $err !== '') {
                        $out[$key] = $err;
                    }
                }
                return $out;
            }
        );
    }

    /**
     * Currently-applicable key bindings rendered as `[label, keys]` rows
     * suitable for a HOST status / help bar — the form's own view() never
     * draws them (the showHelp flag gates only the Step-of indicator).
     * The four navigation rows are
     * derived live from {@see self::activeKeyMap()} (m21) — the labels follow
     * whatever map the form actually uses, including custom bindings —
     * Followed by the advisory Enter row (split advance/submit
     * role) and, when the form spans groups, the fixed next-page /
     * prev-page rows. Label copy is catalogued ; the keys column of
     * the derived rows stays the physical spelling. There is no per-field extras channel: keys a field consumes
     * beyond the map live in that field's own update() (the README
     * field-types table inventories them) and are deliberately not rendered
     * here. Mirrors the surface of charmbracelet/huh.`KeyBinds()`.
     *
     * @return list<array{0:string, 1:string}>
     */
    public function keyBinds(): array
    {
        $keyMap = $this->activeKeyMap();
        // (107): the action labels and the fixed
        // paging/Enter copy now ride the catalogue (default-en bytes
        // unchanged); the keys column of the four map-derived rows stays
        // the physical key spelling — those are wires, not words. The
        // advisory `enter` row makes the split Enter role (advance on
        // non-final fields, submit on the last) visible to hosts.
        $binds = [
            [Lang::t('keybind.next'),   implode(' / ', $keyMap->labelsFor('next'))],
            [Lang::t('keybind.prev'),   implode(' / ', $keyMap->labelsFor('prev'))],
            [Lang::t('keybind.submit'), implode(' / ', $keyMap->labelsFor('submit'))],
            [Lang::t('keybind.quit'),   implode(' / ', $keyMap->labelsFor('abort'))],
            [Lang::t('keybind.enter'),  Lang::t('keybind.enter_keys')],
        ];
        if (count($this->groups) > 1) {
            $binds[] = [Lang::t('keybind.next_page'), Lang::t('keybind.next_page_keys')];
            $binds[] = [Lang::t('keybind.prev_page'), Lang::t('keybind.prev_page_keys')];
        }
        return $binds;
    }

    /**
     * Single-line help string composed from {@see keyBinds()}. Useful
     * for host status bars / footers — like keyBinds(), the form's own
     * view() never renders it; calling it is the host's choice.
     * Mirrors charmbracelet/huh.`Help()`.
     */
    public function help(): string
    {
        $parts = [];
        foreach ($this->keyBinds() as [$label, $keys]) {
            $parts[] = $label . ' ' . $keys;
        }
        return implode(' • ', $parts);
    }

    /**
     * Forward a Msg to the focused field and return the resulting Form.
     *
     * @return array{0:self, 1:?\Closure}
     */
    private function forward(Msg $msg): array
    {
        $idx = $this->focusedIndex;
        $fields = $this->fieldsByGroup[$this->groupIndex];
        if (!isset($fields[$idx])) {
            return [$this, null];
        }
        [$updated, $cmd] = $fields[$idx]->update($msg);
        $newFields = $fields;
        $newFields[$idx] = $updated;
        $newByGroup = $this->fieldsByGroup;
        $newByGroup[$this->groupIndex] = $newFields;
        return [$this->mutate(fieldsByGroup: $newByGroup), $cmd];
    }

    /**
     * Advance focus within the current group; if we run off either end,
     * jump to the previous / next visible group.
     *
     * @return array{0:self, 1:?\Closure}
     */
    private function advance(int $direction): array
    {
        $fields = $this->fieldsByGroup[$this->groupIndex];
        $next = self::firstNonSkippable(
            $fields, $this->focusedIndex + $direction, $direction,
            $this->hiddenFieldsIn($this->groupIndex),
        );
        if ($next === null) {
            // Off the end of this group — try the next/prev group.
            return $this->advanceGroup($direction);
        }
        if ($next === $this->focusedIndex) {
            return [$this, null];
        }
        $newFields = $fields;
        if (isset($newFields[$this->focusedIndex])) {
            $newFields[$this->focusedIndex] = $newFields[$this->focusedIndex]->blur();
        }
        [$focused, $cmd] = $newFields[$next]->focus();
        $newFields[$next] = $focused;
        $newByGroup = $this->fieldsByGroup;
        $newByGroup[$this->groupIndex] = $newFields;
        return [$this->mutate(fieldsByGroup: $newByGroup, focusedIndex: $next), $cmd];
    }

    /**
     * @return array{0:self, 1:?\Closure}
     */
    private function advanceGroup(int $direction): array
    {
        $nextGroup = $this->firstNavigableGroup($this->groupIndex + $direction, $direction);
        if ($nextGroup === null) {
            return [$this, null];
        }
        if ($direction > 0) {
            // Leaving a group forwards revalidates it first (sugar-forms-001):
            // a failing field in the outgoing group blocks the page turn and
            // takes focus, the same law the last-group submit gate applies.
            // Backwards moves stay ungated — reviewing earlier pages must
            // always work, error state or not.
            [$blocked, $blockCmd] = $this->gateOutgoingGroup();
            if ($blocked !== null) {
                return [$blocked, $blockCmd];
            }
        }
        // Blur current focused field.
        $fieldsByGroup = $this->fieldsByGroup;
        $curFields = $fieldsByGroup[$this->groupIndex];
        if (isset($curFields[$this->focusedIndex])) {
            $curFields[$this->focusedIndex] = $curFields[$this->focusedIndex]->blur();
            $fieldsByGroup[$this->groupIndex] = $curFields;
        }
        // Focus the first non-skippable in the new group.
        $newFields = $fieldsByGroup[$nextGroup];
        $hidden    = $this->hiddenFieldsIn($nextGroup);
        $first     = self::firstNonSkippable($newFields, 0, +1, $hidden)
            ?? self::restingIndex($newFields, $hidden);
        $cmd = null;
        if (isset($newFields[$first])) {
            [$focused, $cmd] = $newFields[$first]->focus();
            $newFields[$first] = $focused;
            $fieldsByGroup[$nextGroup] = $newFields;
        }
        return [$this->mutate(
            fieldsByGroup: $fieldsByGroup,
            groupIndex:    $nextGroup,
            focusedIndex:  $first,
        ), $cmd];
    }

    /**
     * Revalidate the group being left on a forward page turn. A hidden
     * field does not exist for the gate — the same law as
     * {@see submitOrGateLastGroup()}: its (possibly stale, possibly
     * required-and-empty) value must neither block the move nor steal
     * focus. Returns [null, null] when every visible field is clean;
     * otherwise the form with surfaced errors and focus on the first
     * erroring field.
     *
     * @return array{0:?\self, 1:?\Closure}
     */
    private function gateOutgoingGroup(): array
    {
        $revalidated   = [];
        $firstErrorIdx = null;
        $hidden        = $this->hiddenFieldsIn($this->groupIndex);
        foreach ($this->fieldsByGroup[$this->groupIndex] as $i => $f) {
            if (isset($hidden[$i])) {
                $revalidated[$i] = $f;
                continue;
            }
            $rf = $f->revalidate();
            $revalidated[$i] = $rf;
            if ($firstErrorIdx === null && $rf->error() !== null && $rf->error() !== '') {
                $firstErrorIdx = $i;
            }
        }
        if ($firstErrorIdx === null) {
            return [null, null];
        }
        [$rows, $cmd] = $this->gateFocus($revalidated, $firstErrorIdx);
        $newByGroup = $this->fieldsByGroup;
        $newByGroup[$this->groupIndex] = $rows;
        return [$this->mutate(fieldsByGroup: $newByGroup, focusedIndex: $firstErrorIdx), $cmd];
    }

    /**
     * The values view every hide predicate for group `$group` — the group's
     * own {@see Group::isHidden()} and its fields' {@see Field::isHidden()}
     * seeds — is evaluated against: the visible fields of every visible
     * group BEFORE `$group`, exactly the prefix {@see values()} accumulates
     * when it reaches that group.
     *
     * It is deliberately per-candidate rather than "everything before the
     * current group": navigation used to hand every candidate the raw map up
     * to the page being left, so a field hidden by its own hide func still
     * leaked into a later group's predicate, the page being left was
     * invisible to the very next group's predicate, and stepping backwards a
     * candidate saw values from its own future — each time disagreeing with
     * values() about which page exists. Upstream huh has one shared state
     * that navigation and rendering both evaluate a group's hide func
     * against; this is that single view.
     *
     * @return array<string,mixed>
     */
    private function collectValues(int $beforeGroup): array
    {
        return $this->valueWalk(stopBeforeGroup: $beforeGroup);
    }

    /**
     * Whether group `$group`'s own hide predicate fires against its
     * {@see collectValues()} view — the same verdict {@see values()},
     * {@see errors()} and the validators reach for that group.
     */
    private function isGroupHidden(int $group): bool
    {
        return $this->groups[$group]->isHidden($this->collectValues($group));
    }

    /**
     * First group from `$start` (stepping `$step`) that navigation may land
     * on: its own {@see Group::isHidden()} does not fire (see
     * {@see isGroupHidden()}), and its field-level hiding has not emptied
     * it. A group whose every field is hidden has nothing to show or focus,
     * so it is passed over exactly like a hidden group — otherwise Enter
     * would strand on an empty page (or, as the last group, never submit).
     * A group declared with no fields at all stays navigable: that is a
     * deliberate title-only page.
     */
    private function firstNavigableGroup(int $start, int $step): ?int
    {
        $n = count($this->groups);
        for ($i = $start; $i >= 0 && $i < $n; $i += $step) {
            if ($this->isGroupHidden($i)) {
                continue;
            }
            $fields = $this->fieldsByGroup[$i] ?? [];
            if ($fields !== [] && count($this->hiddenFieldsIn($i)) === count($fields)) {
                continue;
            }
            return $i;
        }
        return null;
    }

    /**
     * Where focus rests in a group that has no focusable field: the first
     * field that is not hidden (a passive note, which renders), else -1 —
     * "nothing focused" — so a hidden field never becomes the focused index,
     * which would render it and route keystrokes into it. A field-less group
     * keeps index 0, which addresses nothing either.
     *
     * @param list<Field> $fields
     * @param array<int,true> $hidden
     */
    private static function restingIndex(array $fields, array $hidden): int
    {
        foreach ($fields as $i => $_) {
            if (!isset($hidden[$i])) {
                return $i;
            }
        }
        return $fields === [] ? 0 : -1;
    }

    /**
     * @param list<Field> $fields
     * @param int $start starting index (may be out of range)
     * @param int $step +1 or -1
     * @param array<int,true> $hidden indices to pass over (see {@see hiddenFieldMask()})
     */
    private static function firstNonSkippable(array $fields, int $start, int $step, array $hidden = []): ?int
    {
        $n = count($fields);
        for ($i = $start; $i >= 0 && $i < $n; $i += $step) {
            if (!$fields[$i]->skippable() && !isset($hidden[$i])) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Indices of the fields in `$fields` whose {@see Field::isHidden()} fires,
     * walking progressively: each predicate sees `$accumulated` plus the
     * values of the visible fields before it — never a hidden field's value.
     *
     * @param list<Field> $fields
     * @param array<string,mixed> $accumulated values of the visible fields preceding this group
     * @return array<int,true>
     */
    private static function hiddenFieldMask(array $fields, array $accumulated): array
    {
        $hidden = [];
        foreach ($fields as $i => $f) {
            // A skippable field (a passive note) can be hidden too — it must
            // then not render — but it never contributes a value.
            if ($f->isHidden($accumulated)) {
                $hidden[$i] = true;
                continue;
            }
            if (!$f->skippable()) {
                $accumulated[$f->key()] = $f->value();
            }
        }
        return $hidden;
    }

    /**
     * {@see hiddenFieldMask()} for group `$group`, seeded with the visible
     * values of every earlier group — the same map {@see values()} builds.
     *
     * @return array<int,true>
     */
    private function hiddenFieldsIn(int $group): array
    {
        return self::hiddenFieldMask(
            $this->fieldsByGroup[$group] ?? [],
            $this->collectValues($group),
        );
    }

    /** @param array<int,list<Field>>|null $fieldsByGroup */
    private function mutate(
        ?array $fieldsByGroup = null,
        ?int $groupIndex = null,
        ?int $focusedIndex = null,
        ?bool $submitted = null,
        ?bool $aborted = null,
        ?Theme $theme = null,
        ?bool $accessible = null,
        ?bool $showHelp = null,
        ?bool $showErrors = null,
        ?bool $errorSummary = null,
        ?int $width = null,
        ?int $height = null,
        ?int $timeoutMs = null,
        ?FormKeyMap $keyMap = null, bool $keyMapSet = false,
        ?array $constraints = null, bool $constraintsSet = false,
        ?bool $asyncValidating = null,
        ?array $asyncErrors = null,
        ?array $asyncNotices = null,
        ?int $asyncValidationSeq = null,
        ?array $hydrateNotes = null,
    ): self {
        return new self(
            groups:         $this->groups,
            groupIndex:     $groupIndex     ?? $this->groupIndex,
            fieldsByGroup:  $fieldsByGroup  ?? $this->fieldsByGroup,
            focusedIndex:   $focusedIndex   ?? $this->focusedIndex,
            submitted:      $submitted      ?? $this->submitted,
            aborted:        $aborted        ?? $this->aborted,
            theme:          $theme          ?? $this->theme,
            accessible:     $accessible     ?? $this->accessible,
            initCmd:        null,
            showHelp:       $showHelp       ?? $this->showHelp,
            showErrors:     $showErrors     ?? $this->showErrors,
            errorSummary:   $errorSummary   ?? $this->errorSummary,
            width:          $width          ?? $this->width,
            height:         $height         ?? $this->height,
            timeoutMs:      $timeoutMs      ?? $this->timeoutMs,
            keyMap:         $keyMapSet      ? $keyMap : $this->keyMap,
            constraints:    $constraintsSet ? $constraints : $this->constraints,
            asyncValidating:     $asyncValidating     ?? $this->asyncValidating,
            asyncErrors:         $asyncErrors         ?? $this->asyncErrors,
            asyncNotices:        $asyncNotices        ?? $this->asyncNotices,
            asyncValidationSeq:  $asyncValidationSeq  ?? $this->asyncValidationSeq,
            hydrateNotes:        $hydrateNotes        ?? $this->hydrateNotes,
        );
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}