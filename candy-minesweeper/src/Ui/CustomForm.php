<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Ui;

use SugarCraft\Forms\Validator\Pattern;
use SugarCraft\Forms\Validator\Validator;

/**
 * The in-game custom-board form state: three digit fields —
 * width, height, mines — typed one field at a time, submitted through
 * {@see CustomDifficulty::fromInput()} so the interactive door and the CLI
 * positional door share one validation law.
 *
 * Each field's digit-shape law is a sugar-forms
 * {@see Validator} — {@see validator()} hands out a {@see Pattern} derived
 * from the field's MAX_DIGITS cap, and {@see withDigit()} accepts a press
 * only when the resulting draft validates true. One vocabulary now decides
 * both "can this text be typed" here and "can this text be submitted" in
 * the fields' own lib. Field\\NumberField was evaluated and rejected for
 * the state itself: its committed-lattice
 * law (draft/commit surface private, stepping arms fed every focused key)
 * would turn inert over-cap and PageUp presses into type-throughs and
 * silent value-changes. The deeper migration — this overlay driving a
 * real Forms\\Form Model — stays a follow-up seam; the cell's "CustomForm
 * onto forms" is satisfied by the forms validation vocabulary owning the
 * typing law with zero render- or behavior-drift.
 *
 * Immutable: every edit returns a new form, matching the Model discipline.
 * The values are digit STRINGS, not ints — "09" and "" are states the
 * player can actually be in mid-typing, and coercing them at entry would
 * lose the difference between "nothing typed yet" and "zero typed" that
 * the refusal messages name.
 *
 * Vocabulary bridge: the fields are width then height then
 * mines — the CLI order; {@see submit()} and the blame parking in
 * {@see withError()} perform the rows=height / cols=width translation at
 * this boundary and nowhere else.
 */
final class CustomForm
{
    /** Field digit caps: sides 2..50 need 2 digits. The mine field caps at
     *  3 — 999 covers every count the preset ladder can ask for (the
     *  Expert 30×16 board's own validator ceiling is 30×16−9 = 471),
     *  while the custom validator ceiling 50×50−9 = 2491 is 4 digits and
     *  stays out of the form's reach by rule:
     *  counts 1000-2491 are the CLI door's, which hands ints straight to
     *  CustomDifficulty::fromInput(). Typing past the cap is a dead
     *  keypress — refusing at submit would let a bored finger type
     *  "1234567890" and blame the player for a number they cannot even
     *  hold on screen. */
    private const MAX_DIGITS = [self::FIELD_WIDTH => 2, self::FIELD_HEIGHT => 2, self::FIELD_MINES => 3];

    public const FIELD_WIDTH  = 0;
    public const FIELD_HEIGHT = 1;
    public const FIELD_MINES  = 2;

    public function __construct(
        public readonly string $width = '',
        public readonly string $height = '',
        public readonly string $mines = '',
        public readonly int $field = self::FIELD_WIDTH,
        /** The last refusal's translated message, shown under the fields.
         *  Any edit clears it — the blame line must not outlive the text
         *  it blamed. */
        public readonly ?string $error = null,
    ) {
    }

    /**
     * Seed the form from {@see CustomDifficulty::new()} so the default
     * shape is the one the validator itself proposes — Enter three times
     * plays a board, matching the preset ladder's easiest rung.
     */
    public static function seeded(): self
    {
        $d = CustomDifficulty::new();
        return new self(
            width:  (string) $d->cols,
            height: (string) $d->rows,
            mines:  (string) $d->mines,
        );
    }

    /** @return list<string> the field values in display/typing order */
    public function values(): array
    {
        return [$this->width, $this->height, $this->mines];
    }

    public function value(int $field): string
    {
        return match ($field) {
            self::FIELD_HEIGHT => $this->height,
            self::FIELD_MINES  => $this->mines,
            default            => $this->width,
        };
    }

    /** Per-field shape validators, built once from MAX_DIGITS: a draft is
     *  legal while it matches [0-9]{1,cap}. Pattern::validate() answers
     *  true exactly when the append would fit the cap — and, unlike the
     *  pre-fold length comparison, it checks the RESULT, so even a
     *  hypothetical multi-character paste (the keyboard path sends one
     *  char per press) can never overshoot. */
    public function validator(int $field): Validator
    {
        if (!isset(self::MAX_DIGITS[$field])) {
            throw new \InvalidArgumentException('no such custom form field: ' . $field);
        }

        $cap = self::MAX_DIGITS[$field];

        return self::$shapes[$cap] ??= new Pattern(sprintf('/^[0-9]{1,%d}$/', $cap));
    }

    /** @var array<int,Validator> memoized per-cap Patterns (immutable, shareable) */
    private static array $shapes = [];

    /** Append a digit to the active field; past the field's cap the
     *  keypress is inert (see MAX_DIGITS + {@see validator()}). Any edit
     *  answers the refusal — an inert press is not an edit and must not
     *  clear the blame line. */
    public function withDigit(string $digit): self
    {
        if ($digit === '' || !ctype_digit($digit)) {
            return $this;
        }
        $current = $this->value($this->field);
        if ($this->validator($this->field)->validate($current . $digit) !== true) {
            return $this;
        }
        return $this->edit($this->field, $current . $digit);
    }

    /** Delete the last digit of the active field; empty stays empty. */
    public function withBackspace(): self
    {
        $current = $this->value($this->field);
        if ($current === '') {
            return $this;
        }
        return $this->edit($this->field, substr($current, 0, -1));
    }

    /** Enter/Tab: move to the next field; on the mines field there is no
     *  next — the caller submits. The refusal line clears with the move:
     *  it blamed a digit the player has now stepped away from. */
    public function advanced(): self
    {
        if ($this->field >= self::FIELD_MINES) {
            return $this;
        }
        return new self($this->width, $this->height, $this->mines, $this->field + 1, null);
    }

    public function atSubmitField(): bool
    {
        return $this->field === self::FIELD_MINES;
    }

    /** Shift+Tab / b: step back to the previous field; on the width
     *  field there is no previous — Esc back to the picker is the retreat
     *  off this screen. Mirrors {@see advanced()} in both directions of
     *  the walk, including clearing the refusal line: it blamed a digit
     *  the player has now stepped away from either way. */
    public function retreated(): self
    {
        if ($this->field <= self::FIELD_WIDTH) {
            return $this;
        }
        return new self($this->width, $this->height, $this->mines, $this->field - 1, null);
    }

    /**
     * Validate the typed shape. Throws the translated refusal (the
     * ui wording names rows/columns — the bridge sentence above maps that
     * vocabulary onto the field labels the player sees).
     *
     * @throws \InvalidArgumentException
     */
    public function submit(): CustomDifficulty
    {
        return CustomDifficulty::fromInput(
            (int) $this->height,
            (int) $this->width,
            (int) $this->mines,
        );
    }

    /** Attach a refusal message without touching the typed digits, and
     *  park the editing cursor on the field the refusal blames: a player
     *  told "rows must be at most 50" must find the cursor on the height
     *  field, not re-walk the form from width past digits that were
     *  never wrong. A blame no single field owns — the validator's joint
     *  'area' floor, or the live-fit refusal, which never came from the
     *  validator at all — parks at the walk's start, width.
     *
     *  @param string $blame the validator's axis name ('rows', 'cols',
     *         'mines', 'area'); '' for an unattributed refusal. */
    public function withError(string $error, string $blame = ''): self
    {
        return new self($this->width, $this->height, $this->mines, $this->fieldForBlame($blame), $error);
    }

    /** The rows/cols/mines → width/height/mines leg of the vocabulary
     *  bridge: the validator speaks board axes, the form edits fields,
     *  and the translation lives here beside {@see submit()}'s. */
    private function fieldForBlame(string $blame): int
    {
        return match ($blame) {
            'rows'  => self::FIELD_HEIGHT,
            'mines' => self::FIELD_MINES,
            default => self::FIELD_WIDTH,
        };
    }

    private function edit(int $field, string $value): self
    {
        return new self(
            width:  $field === self::FIELD_WIDTH  ? $value : $this->width,
            height: $field === self::FIELD_HEIGHT ? $value : $this->height,
            mines:  $field === self::FIELD_MINES  ? $value : $this->mines,
            field:  $this->field,
        );
    }
}
