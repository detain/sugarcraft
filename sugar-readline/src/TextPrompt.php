<?php

declare(strict_types=1);

namespace SugarCraft\Readline;

use SugarCraft\Core\Util\Width;
use SugarCraft\Readline\History\HistoryInterface;
use SugarCraft\Readline\History\SearchDirection;
use SugarCraft\Readline\History\SearchHit;
use SugarCraft\Readline\Mode\ModeInterface;
use SugarCraft\Readline\Mode\ViMode;
use SugarCraft\Style\Style;

/**
 * Single-line text input with cursor, optional validation, auto-completion,
 * and hidden (password) display mode.
 *
 * State machine: feed character input via {@see handleChar()} and named keys
 * via {@see handleKey()}. Each call returns a new immutable instance.
 *
 * Port-of-spirit (not literal) of erikgeiser/promptkit `textinput`.
 *
 * @see https://github.com/erikgeiser/promptkit
 */
final class TextPrompt implements PromptInterface, SizingInterface
{
    use HasNotice;

    /**
     * History search direction: toward older entries (readline Ctrl+R).
     *
     * @deprecated The polarity's home is now {@see SearchDirection}
     *     (finding 091); this alias IS the enum case (the int-backed value
     *     was 1), so `$d === TextPrompt::SEARCH_REVERSE` keeps working for
     *     hosts that compare it. Use SearchDirection::Reverse.
     *     REMOVED-IN: 2.0.0.
     *
     *     Deprecated in docs, kept in the API on purpose (finding 061):
     *     these two constants are public surface on the declared stable
     *     baseline, so dropping them is a BC break that waits for the
     *     v2.0.0 major alongside the `getPrevious()`/`getNext()` pair -
     *     not for a review step to take mid-1.x. The enum is the only
     *     spelling new code should name.
     */
    public const SEARCH_REVERSE = SearchDirection::Reverse;

    /**
     * Maps default (emacs-style) Ctrl movement onto the canonical navigation
     * keys that the rest of handleKeyDirect() already implements. Applied
     * before the match so a plain TextPrompt moves with Ctrl+A/B/E/F/P/N.
     *
     * @var array<string, string>
     */
    /** How many (newest) history entries autosuggest scans per repaint — finding 014. */
    private const AUTOSUGGEST_SCAN_WINDOW = 200;

    private const EMACS_MOVEMENT_ALIASES = [
        Key::CtrlA => Key::Home,
        Key::CtrlE => Key::End,
        Key::CtrlB => Key::Left,
        Key::CtrlF => Key::Right,
        Key::CtrlP => Key::Up,
        Key::CtrlN => Key::Down,
    ];

    /**
     * History search direction: toward newer entries (readline Ctrl+S).
     *
     * @deprecated Superseded by {@see SearchDirection::Forward} (finding
     *     091); the alias keeps the legacy value (-1). REMOVED-IN: 2.0.0.
     *     Deprecated in docs, kept in the API until the major - see
     *     {@see self::SEARCH_REVERSE} for the finding-061 reasoning.
     */
    public const SEARCH_FORWARD = SearchDirection::Forward;

    /**
     * Default rejection painted when a validator says no without a reason.
     * Rides the lang/ catalog (key text.invalid_input); en value is the
     * original baked 'Invalid input' — zero render diff (S-09).
     */
    private static function invalidInputMessage(): string
    {
        return Lang::t('text.invalid_input');
    }

    /** The editing state proper — text plus caret, owned by {@see LineBuffer}. */
    private LineBuffer $line;

    private bool $hidden    = false;
    private int $charLimit  = 0;       // 0 = unlimited
    private bool $submitted = false;
    private bool $aborted   = false;
    private string $error   = '';

    /** @var list<string> */
    private array $completions = [];

    /**
     * Lazy completion source attached by withCompleter() (finding 089);
     * null means the static {@see $completions} list is the candidate set.
     *
     * @var (callable(string $buffer, int $cursor): list<string>)|null
     */
    private $completer = null;

    /** @var (callable(string): bool)|null */
    private $validator = null;

    private string $labelStyle      = Styles::LABEL;      // bold cyan
    private string $cursorStyle     = Styles::CURSOR;     // reverse
    private string $errorStyle      = Styles::ERROR;      // red
    private string $completionStyle = Styles::COMPLETION; // bright black
    private string $dimStyle        = Styles::DIM;        // dim auxiliary rows
    private string $hideMask        = '*';

    /**
     * Dim hint text riding the caret row while the buffer is empty
     * (finding 033, promptkit `WithPlaceholder` parity). Pure display
     * state: it never enters the line buffer, so value(), the char-limit
     * clamp, kill deletes, the Tab completion prefix and undo frames
     * structurally cannot see it.
     */
    private string $placeholder = '';

    /**
     * Visible width in terminal CELLS for view()'s single-line buffer row,
     * or null when the caller has not chosen one. null means "auto":
     * Readline::run() adopts COLUMNS for a prompt left at null. A non-null
     * width always wins and is never overwritten — whether a positive
     * bound or an explicit 0 (unbounded). Clipping keeps the cursor inside
     * the window and marks clipped edges with '…'.
     */
    private ?int $displayWidth = null;

    /**
     * Buffer index where the current consecutive-insert run ends, or -1 when
     * no run is open. Consecutive handleChar() calls that keep advancing the
     * caret share ONE undo snapshot (one undo cancels a typed word, vim-style)
     * instead of flooding the stack with single-character states.
     */
    private int $undoRunEnd = -1;

    /** @var list<string> Candidates offered by the last Tab, empty if not cycling. */
    private array $completionRing = [];

    /** Index into {@see $completionRing} the buffer currently holds. */
    private int $completionRingIndex = -1;

    /**
     * Bounded candidate preview armed by Tab on an empty buffer (finding 085).
     * It replaces the old auto-commit of an arbitrary first candidate: the
     * first Tab lists candidates under the prompt, the next Tab advances into
     * the ring and the cycling arm takes over from there. The flag is cleared
     * by the advance and by withCompletions(), and the row paints only while
     * the buffer is still empty, so no keystroke can strand a stale preview.
     */
    private ?string $completionHint = null;

    /**
     * History store consulted by Up/Down navigation: the LIVE handle the
     * caller passed to withHistory(). Navigation state lives on the prompt
     * ({@see $historyPosition}), never in the store's own cursor, so every
     * prompt sharing a store sees the same entries without drifting.
     */
    private ?HistoryInterface $history = null;

    /**
     * The history handle passed to withHistory(), used for persistence
     * (push). Same object as {@see $history}: the prompt never mints a
     * private copy, so navigation, search and push share one live store.
     */
    private ?HistoryInterface $historyOriginal = null;

    /**
     * Navigation cursor into history: -1 = live buffer (no history entry selected).
     * 0 = most recent entry, higher = older entries.
     */
    private int $historyPosition = -1;

    /**
     * Saved buffer captured when history navigation begins, so it can be
     * restored when the user navigates past the oldest entry.
     */
    private ?string $bufferBeforeHistory = null;

    /** Active key-binding mode (vi or emacs), or null for default bindings. */
    private ?ModeInterface $mode = null;

    /** Paint the vi submode indicator row in view(); off by default (BC). */
    private bool $modeIndicator = false;

    /** Undo/redo manager for buffer changes. */
    private ?UndoManager $undoManager = null;

    /** Whether fish-style autosuggest from history is enabled. */
    private bool $autoSuggestEnabled = true;

    /** Whether incremental history search (Ctrl+R / Ctrl+S) is active. */
    private bool $searching = false;

    /** Query typed so far while incremental search is active. */
    private string $searchQuery = '';

    /** Direction the active search scans in. */
    private SearchDirection $searchDirection = SearchDirection::Reverse;

    /** History index of the current search match; -1 = no match yet. */
    private int $searchIndex = -1;

    /** True when the current query has no match (readline "failed" indicator). */
    private bool $searchFailed = false;

    /** Line + cursor captured when search began, restored on cancel. */
    private ?string $bufferBeforeSearch = null;
    private int $cursorBeforeSearch = 0;

    public function __construct(private readonly string $label)
    {
        $this->line = LineBuffer::empty();
    }

    public static function new(string $label): self
    {
        return new self($label);
    }

    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    /**
     * The house value-object idiom (finding 027): every fluent with*
     * returns a clone carrying the given property changes. sugar-core's
     * generic Concerns\Mutable constructor-spreads promoted properties;
     * this carrier keeps its state in private fields, not constructor
     * parameters, so the mutate is hand-rolled with an identical shape.
     *
     * @param array<string, mixed> $changes
     */
    private function mutate(array $changes): self
    {
        $clone = clone $this;
        foreach ($changes as $property => $value) {
            $clone->$property = $value;
        }
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Style seam (finding 036): palette defaults come from Styles;
    // setters accept a composed sugar-style Style or a raw SGR code string.
    // -------------------------------------------------------------------------

    public function withLabelStyle(Style|string $style): self
    {
        return $this->mutate(['labelStyle' => Styles::code($style)]);
    }

    public function withCursorStyle(Style|string $style): self
    {
        return $this->mutate(['cursorStyle' => Styles::code($style)]);
    }

    public function withErrorStyle(Style|string $style): self
    {
        return $this->mutate(['errorStyle' => Styles::code($style)]);
    }

    public function withCompletionStyle(Style|string $style): self
    {
        return $this->mutate(['completionStyle' => Styles::code($style)]);
    }

    /**
     * Style for the dim auxiliary rows — the fish-style autosuggest tail
     * and the vi submode indicator (finding 025). Both were raw SGR '2'
     * literals outside the palette seam until sr-S20.
     */
    public function withDimStyle(Style|string $style): self
    {
        return $this->mutate(['dimStyle' => Styles::code($style)]);
    }

    /**
     * Paint a dim placeholder hint on the caret row while the buffer is
     * empty; typing hides it and clear-to-empty re-shows it (promptkit
     * `WithPlaceholder` parity, finding 033). The hint is display-only:
     * it never joins value(), the char-limit math, the completion
     * prefix, the kill register or an undo frame, and it leaves
     * `withDefault()` semantics byte-untouched — a seeded default is a
     * real value, so the placeholder never paints over it.
     *
     * A hidden (password) prompt still paints it: the hint is host
     * wording, not buffered input, and hinting the expected format
     * without seeding the buffer is the motivating case of the finding.
     * Empty (the default) paints nothing and keeps every existing frame
     * byte-identical.
     */
    public function withPlaceholder(string $hint): self
    {
        return $this->mutate(['placeholder' => $hint]);
    }

    public function withDefault(string $value): self
    {
        // Order-independence law (finding 092): whichever of the limit
        // setters runs last enforces the clamp.
        $buffer = $this->charLimit > 0
            ? self::sliceChars($value, 0, $this->charLimit)
            : $value;
        return $this->mutate(['line' => LineBuffer::of($buffer)]);
    }

    /**
     * Toggle the hidden (password) render.
     *
     * The mask glyph is its own setting: toggling hidden OFF no longer
     * resets it to '*' (finding 092), so a prompt can be switched off and
     * back on without losing a configured glyph. Pass $mask explicitly
     * when this call should also change it; for the glyph alone use
     * withMask().
     *
     * @param bool       $hidden render buffered characters as the mask
     * @param string|null $mask  set the mask glyph (null keeps the current one)
     */
    public function withHidden(bool $hidden = true, ?string $mask = null): self
    {
        $changes = ['hidden' => $hidden];
        if ($mask !== null) {
            $changes['hideMask'] = $mask;
        }
        return $this->mutate($changes);
    }

    /** Set the glyph repeated in place of each buffered char when hidden. */
    public function withMask(string $mask): self
    {
        return $this->mutate(['hideMask' => $mask]);
    }

    /** @param list<string> $completions */
    public function withCompletions(array $completions): self
    {
        // A new candidate set invalidates any armed empty-buffer preview.
        return $this->mutate([
            'completions'    => array_values($completions),
            'completionHint' => null,
        ]);
    }

    /**
     * Attach a lazy completion source (finding 089).
     *
     * The callable is invoked once per Tab as (string $buffer, int $cursor)
     * and answers with the candidate list for that context. The cursor lets
     * a completer slice the word under the caret itself — path completion
     * matches only the last segment — instead of the host rebuilding the
     * whole list and prompt on every keystroke. With a completer attached
     * its returned list IS the candidate set (no outer prefix filter is
     * applied); the static {@see withCompletions()} list stays the fallback
     * while no completer is set. Pass null to fall back to the list again.
     *
     * @param (callable(string $buffer, int $cursor): list<string>)|null $completer
     */
    public function withCompleter(?callable $completer): self
    {
        return $this->mutate(['completer' => $completer]);
    }

    /**
     * Gate `submit()` on a rule that can tell the user WHY.
     *
     * The callable receives the buffer and answers with:
     *  - `true` (or any truthy non-string) — accept;
     *  - `false`, `''` or any falsy value — reject with the default
     *    `Invalid input` message;
     *  - a non-empty string — reject and paint THAT string as the error
     *    row (sanitized, cell-clipped to the display width).
     *
     * Rejection still never happens by throwing — but a throwing validator
     * is now also caught: the exception is contained as a default-message
     * rejection instead of escaping `submit()`, `handleKey()` and `run()`.
     *
     * @param callable(string): bool|string $fn
     */
    public function withValidator(callable $fn): self
    {
        return $this->mutate(['validator' => $fn]);
    }

    /**
     * Cap the buffer at $limit characters (0 = unlimited).
     *
     * A limit applied after a default re-clamps the default immediately —
     * the clamp is enforced by whichever setter runs last, not by chain
     * order (finding 092).
     */
    public function withCharLimit(int $limit): self
    {
        $limit   = max(0, $limit);
        $changes = ['charLimit' => $limit];
        if ($limit > 0 && $this->line->length() > $limit) {
            $changes['line'] = LineBuffer::of(self::sliceChars($this->line->text(), 0, $limit));
        }
        return $this->mutate($changes);
    }

    /**
     * Attach a history store.
     *
     * The store handed in is the LIVE one: submit() pushes recalled or
     * newly typed lines into it directly, and navigation and search
     * consult the same handle, so entries pushed earlier in the session
     * are reachable by Up/Down (and Ctrl+R) without rebuilding the
     * prompt chain. Neither read path moves the store's own cursor (they
     * use the read-only search() window with indices kept on the prompt),
     * so navigation state is per-prompt by construction and search and
     * navigation can never disagree about what the store holds.
     */
    public function withHistory(HistoryInterface $history): self
    {
        // One live handle for both read paths (finding 082): Up/Down and
        // Ctrl+R follow the store the caller keeps pushing into.
        return $this->mutate(['history' => $history, 'historyOriginal' => $history]);
    }

    /**
     * Attach a key-binding mode (ViMode or EmacsMode), replacing the
     * default keymap's Escape-to-abort: in `EmacsMode` Escape arms the
     * meta prefix (a second Escape cancels it), and in `ViMode` Escape
     * only switches submodes — it never aborts. Both modes still abort on
     * Ctrl+C (vi additionally aborts on `Q` in normal mode), but callers
     * who want the plain Escape-abort affordance should leave the mode
     * unattached.
     */
    public function withMode(ModeInterface $mode): self
    {
        return $this->mutate(['mode' => $mode]);
    }

    /**
     * Paint the vi submode (`--NORMAL--` / `--VISUAL--` / `--INSERT--`) as
     * a dim bottom row of view() when a {@see ViMode} is attached, so the
     * current input state is legible without host-side rendering. Off by
     * default; without a vi mode attached it paints nothing.
     */
    public function withModeIndicator(bool $enabled = true): self
    {
        return $this->mutate(['modeIndicator' => $enabled]);
    }

    public function withUndoManager(UndoManager $undoManager): self
    {
        return $this->mutate(['undoManager' => $undoManager]);
    }

    public function withAutoSuggest(bool $enabled): self
    {
        return $this->mutate(['autoSuggestEnabled' => $enabled]);
    }

    /**
     * Bound the buffer row to $cells terminal columns; 0 is an explicit
     * unbounded row (rendered full width, and Readline::run() will NOT
     * adopt COLUMNS over it). Pass null to return to the unset state,
     * which is the only state eligible for COLUMNS adoption.
     * Prevents the repaint staircase: a wrapped row breaks the row-count
     * bookkeeping repaint() relies on, so long values are windowed around
     * the cursor instead. Cells (not chars) — CJK/emoji widths are honored.
     */
    public function withDisplayWidth(?int $cells): static
    {
        return $this->mutate(['displayWidth' => $cells === null ? null : max(0, $cells)]);
    }

    /** Current display viewport width in cells; null = unset (COLUMNS-eligible), 0 = explicit unbounded. */
    public function displayWidth(): ?int
    {
        return $this->displayWidth;
    }

    /**
     * The attached editing mode, or null for the default keymap. Queryable
     * so callers can render their own mode indicator — view() itself never
     * paints mode state.
     */
    public function mode(): ?ModeInterface
    {
        return $this->mode;
    }

    // -------------------------------------------------------------------------
    // Input
    // -------------------------------------------------------------------------

    public function handleChar(string $char): static
    {
        if ($this->notice !== '') {
            // Transient notice law (finding 033): any pump-visible key
            // ends the previous announce before this one may replace it.
            return $this->withoutNotice()->handleChar($char);
        }
        if ($this->submitted || $this->aborted) {
            return $this;
        }
        if ($char === '' || self::charCount($char) !== 1) {
            return $this;
        }
        // While searching, typed characters refine the query instead of the
        // buffer, so this runs before the charLimit guard.
        if ($this->searching) {
            return $this->refineSearch($char);
        }
        // A mode may claim plain characters as commands (vi normal mode, an
        // armed emacs meta prefix). Route them through the mode instead of
        // inserting — otherwise the Readline dispatch would type straight
        // over the mode's key table.
        if ($this->mode !== null && $this->mode->consumesCharacters()) {
            return $this->mode->handleKey($this, $char);
        }
        // Past the searching/mode claim points, only plain text belongs in
        // the buffer. Control bytes (including \n, \r, NUL, DEL) are keys,
        // never content: before this gate they reached the buffer as plain
        // text, forging multi-line values that corrupted newline-delimited
        // history files.
        if (\ord($char) < 32 || \ord($char) === 127) {
            return $this;
        }
        if ($this->charLimit > 0 && self::charCount($this->line->text()) >= $this->charLimit) {
            return $this;
        }

        $clone = clone $this;
        // The history store is shared across clones on purpose: navigation
        // state lives in $historyPosition and search() is read-only, so
        // there is nothing per-instance to isolate here (cloning the store
        // on every keystroke only threw away its write-side caches).
        // Consecutive inserts share ONE undo snapshot (pushUndoOn folds the
        // run); skipped on hidden prompts so secrets never enter undo state.
        $this->pushUndoOn($clone, true);
        $clone->line = $clone->line->insert($char);
        // The caret now sits at the end of the open insert run; the next
        // handleChar that lands here folds into the same undo snapshot.
        $clone->undoRunEnd = $clone->line->caret();
        $clone->error = '';
        // Reset history navigation so Up goes back to the start of history.
        $clone->historyPosition = -1;
        $clone->bufferBeforeHistory = null;
        return $clone;
    }

    /**
     * Insert a run of pasted text at the cursor as PLAIN text.
     *
     * Unlike repeated handleChar() calls this bypasses the active mode (a
     * vi-normal-mode paste must not execute letters as commands) and drops
     * control bytes (a pasted newline must not forge a submit). The Readline
     * pump routes bracketed PasteEvents through here whenever a prompt
     * exposes it.
     */
    public function insertPastedText(string $text): self
    {
        // Single-line prompt: drop every control byte except TAB — including
        // newlines, which would otherwise forge a multi-line value.
        $clean = Ansi::sanitizeForSingleLine($text);
        if ($clean === '') {
            return $this;
        }

        if ($this->searching) {
            // Paste while searching refines the query, char by char — the
            // buffer must not be touched mid-search.
            $prompt = $this;
            foreach (mb_str_split($clean, 1, 'UTF-8') as $char) {
                $prompt = $prompt->refineSearch($char);
            }
            return $prompt;
        }

        if ($this->submitted || $this->aborted) {
            return $this;
        }

        $clone = clone $this;
        if ($clone->charLimit > 0) {
            $room = $clone->charLimit - self::charCount($clone->line->text());
            if ($room <= 0) {
                return $this;
            }
            $clean = self::sliceChars($clean, 0, $room);
        }
        $this->pushUndoOn($clone);
        $clone->line = $clone->line->insertText($clean);
        $clone->error = '';
        $clone->historyPosition = -1;
        $clone->bufferBeforeHistory = null;
        return $clone;
    }

    public function handleKey(string $key): static
    {
        if ($this->notice !== '') {
            // Transient notice law (finding 033): any pump-visible key
            // ends the previous announce before this one may replace it.
            return $this->withoutNotice()->handleKey($key);
        }
        if ($this->submitted || $this->aborted) {
            return $this;
        }

        // One canonical key language: raw control bytes become symbolic
        // names here so modes and search arms see the same strings whether
        // they were driven through Readline or fed bytes directly.
        $key = Key::normalize($key);

        // Active incremental search owns every key — checked before mode
        // delegation so vi/emacs bindings can't hijack search navigation.
        if ($this->searching) {
            return $this->handleSearchKey($key);
        }

        // Delegate to active key-binding mode if set
        if ($this->mode !== null) {
            return $this->mode->handleKey($this, $key);
        }

        return $this->handleKeyDirect($key);
    }

    /**
     * Handle a key directly, bypassing the active mode.
     * Used internally by modes to apply standard TextPrompt operations.
     */
    public function handleKeyDirect(string $key): static
    {
        if ($this->submitted || $this->aborted) {
            return $this;
        }

        // Same canonical language as handleKey(); idempotent for the
        // symbolic names modes replay.
        $key = Key::normalize($key);

        // The default keymap is emacs-style (GNU readline's default): bare
        // Ctrl movement works on a plain prompt, no EmacsMode attachment
        // required. The mode keeps its own arms for the meta-prefix
        // extensions (ESC b/f/d, alt_*).
        $key = self::EMACS_MOVEMENT_ALIASES[$key] ?? $key;

        // History navigation: Up / Down
        if ($key === Key::Up || $key === Key::Down) {
            return $this->navigateHistory($key);
        }

        return match ($key) {
            Key::Left      => $this->moveCursor(-1),
            Key::Right     => $this->moveCursor(1),
            // Space is a printable character, but the symbolic name is
            // reserved (isPrintable() routes real space keys here, not to
            // handleChar), so it must have its own arm or it vanishes.
            Key::Space     => $this->handleChar(' '),
            Key::Home      => $this->moveCursorTo(0),
            Key::End       => $this->moveCursorTo(self::charCount($this->line->text())),
            Key::Backspace => $this->deleteBeforeCursor(),
            // Ctrl+H is the historic terminal erase key (many terminals
            // send it for the Backspace key itself; sugar-input hands the
            // raw byte through Key::normalize as 'backspace', while an
            // explicit Ctrl+H arrives symbolically).
            Key::CtrlH, 'ctrl_backspace' => $this->deleteBeforeCursor(),
            Key::Delete    => $this->deleteUnderCursor(),
            Key::CtrlU     => $this->deleteAllBeforeCursor(),
            Key::CtrlK     => $this->deleteAllAfterCursor(),
            Key::Tab       => $this->applyCompletion(),
            Key::ShiftTab  => $this->applyCompletionReverse(),
            Key::Enter, Key::AltEnter => $this->submit(),
            Key::CtrlR => $this->startHistorySearch(SearchDirection::Reverse),
            Key::CtrlS => $this->startHistorySearch(SearchDirection::Forward),
            // Ctrl+Z / Ctrl+Y are the keyboard doors to the undo stack —
            // the Key::Undo/Key::Redo names below stay available for
            // callers that produce them programmatically.
            Key::CtrlZ     => $this->undo(),
            Key::CtrlY     => $this->redo(),
            // Ctrl+D mirrors GNU readline's delete-char-or-eof: it deletes
            // the character under the cursor, and on an empty line it acts
            // as end-of-input (abort).
            Key::CtrlD     => $this->line->text() === '' ? $this->abort() : $this->deleteUnderCursor(),
            Key::Undo      => $this->undo(),
            Key::Redo      => $this->redo(),
            Key::Escape, Key::CtrlC => $this->abort(),
            Key::CtrlW     => $this->deleteWordBefore(),
            default        => $this,
        };
    }

    public function submit(): self
    {
        if ($this->submitted || $this->aborted) {
            return $this;
        }
        $clone = clone $this;
        if ($clone->validator !== null) {
            $rejection = self::validatorRejection($clone->validator, $clone->line->text());
            if ($rejection !== null) {
                $clone->error = $rejection;
                return $clone;
            }
        }
        // Push to the ORIGINAL history so the caller's reference is updated.
        // Hidden (password) prompts never persist their input: the secret
        // stays out of both in-memory and on-disk history.
        if ($clone->historyOriginal !== null && $clone->line->text() !== '' && !$clone->hidden) {
            $clone->historyOriginal->push($clone->line->text());
        }
        $clone->submitted = true;
        $clone->error     = '';
        return $clone;
    }

    /**
     * Interpret a validator verdict as the rejection message to paint
     * (null = accepted). A validator that throws is contained: the
     * exception becomes the default rejection rather than escaping the
     * key loop (rejection still never travels by throw — see withValidator).
     */
    private static function validatorRejection(callable $validator, string $buffer): ?string
    {
        try {
            $verdict = $validator($buffer);
        } catch (\Throwable) {
            return self::invalidInputMessage();
        }

        if ($verdict === true) {
            return null;
        }

        if (is_string($verdict)) {
            return $verdict === '' ? self::invalidInputMessage() : $verdict;
        }

        return $verdict ? null : self::invalidInputMessage();
    }

    public function abort(): self
    {
        if ($this->submitted || $this->aborted) {
            return $this;
        }
        $clone = clone $this;
        $clone->aborted = true;
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Undo / Redo
    // -------------------------------------------------------------------------

    private function undo(): self
    {
        if ($this->undoManager === null || !$this->undoManager->canUndo()) {
            return $this;
        }
        $current = self::undoFrame($this->line->text(), $this->line->caret());
        if ($current === null) {
            // Unencodable current buffer: refuse rather than hand the redo
            // stack a silent '' frame (finding 015).
            return $this->withNotice(Lang::t('text.notice_undo_frame_failed'));
        }
        [$newManager, $frame, $ok] = $this->undoManager->undo($current);
        if (!$ok) {
            return $this;
        }
        [$text, $caret] = self::decodeUndoFrame($frame);
        $clone = clone $this;
        $clone->undoManager = $newManager;
        $clone->line = LineBuffer::of($text, $caret);
        $clone->undoRunEnd = -1;
        $clone->error = '';
        return $clone;
    }

    private function redo(): self
    {
        if ($this->undoManager === null || !$this->undoManager->canRedo()) {
            return $this;
        }
        $current = self::undoFrame($this->line->text(), $this->line->caret());
        if ($current === null) {
            // Symmetric with undo(): no encodable current frame, no redo
            // step — announce instead of corrupting the stack (finding 015).
            return $this->withNotice(Lang::t('text.notice_undo_frame_failed'));
        }
        [$newManager, $frame, $ok] = $this->undoManager->redo($current);
        if (!$ok) {
            return $this;
        }
        [$text, $caret] = self::decodeUndoFrame($frame);
        $clone = clone $this;
        $clone->undoManager = $newManager;
        $clone->line = LineBuffer::of($text, $caret);
        $clone->undoRunEnd = -1;
        $clone->error = '';
        return $clone;
    }

    // -------------------------------------------------------------------------
    // History navigation
    // -------------------------------------------------------------------------

    /**
     * Navigate history with Up (previous) or Down (next) keys.
     *
     * $historyPosition is the authoritative index into the newest-first
     * entry list (-1 = live buffer). The store is consulted through the
     * same live handle incremental search uses ({@see searchSource()}),
     * read-only via search() with an empty query — it never uses the store's
     * own cursor, and the store is never cloned per keystroke (a per-keystroke
     * clone reset the walk, so every Up returned the newest entry again and
     * no older history was reachable).
     */
    private function navigateHistory(string $key): self
    {
        if ($this->history === null) {
            return $this;
        }

        $clone = clone $this;
        // Recalled entries are not part of any typing run.
        $clone->undoRunEnd = -1;

        if ($key === Key::Up) {
            $target = $clone->historyPosition === -1 ? 0 : $clone->historyPosition + 1;
            if ($clone->historyPosition === -1 && $clone->line->text() !== '') {
                // Starting navigation from a live buffer: remember it so Down
                // at the newest entry can restore what was typed.
                $clone->bufferBeforeHistory = $clone->line->text();
            }
            $found = $clone->searchSource()->search('', $target, SearchDirection::Reverse);
            if ($found === null) {
                // Already at the oldest entry — stay put, like GNU readline.
                return $clone;
            }
            $clone->historyPosition = $target;
            $clone->line = LineBuffer::of($found->entry);
            return $clone;
        }

        // Key::Down
        if ($clone->historyPosition === -1) {
            // Already at live buffer — nothing to navigate.
            return $clone;
        }
        $target = $clone->historyPosition - 1;
        $found = $target >= 0 ? $clone->searchSource()->search('', $target, SearchDirection::Forward) : null;
        if ($found === null) {
            // Stepping past the newest entry returns the saved buffer.
            $clone->line = LineBuffer::of($clone->bufferBeforeHistory ?? '');
            $clone->historyPosition = -1;
            $clone->bufferBeforeHistory = null;
        } else {
            $clone->historyPosition = $target;
            $clone->line = LineBuffer::of($found->entry);
        }
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Incremental history search (readline Ctrl+R / Ctrl+S)
    // -------------------------------------------------------------------------

    /**
     * Enter incremental history search mode.
     *
     * While active: typed characters refine the query, Ctrl+R/Ctrl+S step to
     * the next match older/newer, Enter accepts the match into the buffer,
     * and Escape/Ctrl+G cancels back to the pre-search line. With an empty
     * history the mode still engages but renders a "failed" indicator, so the
     * user gets feedback instead of a dead prompt.
     *
     * @param SearchDirection|int $direction Enum (canonical). A raw int is the
     *                                         deprecated legacy polarity (>= 0
     *                                         reverse, < 0 forward), accepted only for
     *                                         BC and dropped with the alias constants
     *                                         at v2.0.0 (finding 061).
     */
    public function startHistorySearch(SearchDirection|int $direction = SearchDirection::Reverse): self
    {
        if ($this->submitted || $this->aborted || $this->history === null) {
            return $this;
        }
        if ($this->searchSource()->entries() === []) {
            // Ctrl+R over an empty store must not open a search that can
            // only fail: announce instead (finding 084; the GNU bell seat).
            return $this->withNotice(Lang::t('text.notice_no_history'));
        }
        $clone = clone $this;
        $clone->searching = true;
        $clone->searchDirection = self::toDirection($direction);
        $clone->searchQuery = '';
        $clone->searchIndex = -1;
        $clone->bufferBeforeSearch = $clone->line->text();
        $clone->cursorBeforeSearch = $clone->line->caret();
        // Empty history can never match anything: flag as failed immediately
        // so view() shows "(failed …)" feedback rather than a broken state.
        $clone->searchFailed = $clone->searchSource()->search('', 0, SearchDirection::Reverse) === null;
        return $clone;
    }

    private function handleSearchKey(string $key): self
    {
        // refineSearch forwards RAW control bytes; normalize at the entry so
        // every command below is reachable whether it arrives symbolically
        // (handleKey path) or as a raw keystroke byte (pump path).
        $key = Key::normalize($key);

        return match ($key) {
            // Repeated Ctrl+R / Ctrl+S step past the current match.
            Key::CtrlR => $this->stepSearch(SearchDirection::Reverse),
            Key::CtrlS => $this->stepSearch(SearchDirection::Forward),
            Key::Enter         => $this->acceptSearch(),
            Key::Escape, Key::CtrlG, Key::CtrlC
                               => $this->cancelSearch(),
            Key::Backspace     => $this->eraseSearchChar(),
            // Anything else is swallowed: search mode owns the keyboard until
            // it is accepted or canceled (matches readline-lite behavior).
            default            => $this,
        };
    }

    /** Append a typed character to the query and re-run the search. */
    private function refineSearch(string $char): self
    {
        // Control bytes reaching handleChar() are search commands, not query text.
        if (\ord($char[0]) < 32 || $char === "\x7f") {
            return $this->handleSearchKey($char);
        }
        $clone = clone $this;
        $clone->searchQuery .= $char;
        // Re-anchor at the current match: readline keeps the same entry as
        // long as it still matches the extended query.
        $from = max(0, $clone->searchIndex);
        return $clone->applySearchResult(
            $clone->searchSource()->search($clone->searchQuery, $from, $clone->searchDirection)
        );
    }

    /** Move to the next match in $direction, past the current one. */
    private function stepSearch(SearchDirection $direction): self
    {
        $clone = clone $this;
        $clone->searchDirection = $direction;
        // No match yet: start scanning from the newest entry rather than
        // skipping past a match that does not exist.
        $from = $clone->searchIndex === -1 ? 0 : $clone->searchIndex + $direction->value;
        return $clone->applySearchResult(
            $clone->searchSource()->search($clone->searchQuery, $from, $direction)
        );
    }

    /** Remove the last query character and re-search from the newest entry. */
    private function eraseSearchChar(): self
    {
        if ($this->searchQuery === '') {
            return $this;
        }
        $clone = clone $this;
        $clone->searchQuery = self::sliceChars(
            $clone->searchQuery,
            0,
            self::charCount($clone->searchQuery) - 1
        );
        // A shorter query may match a newer entry, so restart from the top.
        return $clone->applySearchResult(
            $clone->searchSource()->search($clone->searchQuery, 0, SearchDirection::Reverse)
        );
    }

    /**
     * Exit search keeping the current match in the buffer.
     *
     * Deliberately does NOT auto-submit: the user reviews the recalled line
     * and presses Enter again to submit, avoiding accidental execution.
     */
    private function acceptSearch(): self
    {
        $clone = clone $this;
        if ($clone->searchIndex === -1) {
            // Nothing ever matched — fall back to the pre-search line.
            $clone->line = LineBuffer::of($clone->bufferBeforeSearch ?? '');
        }
        return $clone->clearSearchState();
    }

    /** Exit search restoring the exact pre-search line and cursor. */
    private function cancelSearch(): self
    {
        $clone = clone $this;
        $clone->line = LineBuffer::of($clone->bufferBeforeSearch ?? '', $clone->cursorBeforeSearch);
        return $clone->clearSearchState();
    }

    /**
     * Paint a search hit onto the buffer. Non-mutating: it works on the
     * fresh copy of the receiver it is handed (callers already pass their
     * working clone, which carries the updated query/direction state into
     * it).
     *
     * @param SearchHit|null $match
     */
    private function applySearchResult(?SearchHit $match): self
    {
        $clone = clone $this;
        if ($match === null) {
            // Keep the last successful match visible; only flag the failure.
            $clone->searchFailed = true;
            return $clone;
        }
        $clone->searchFailed = false;
        $clone->searchIndex = $match->index;
        $clone->line = LineBuffer::of($match->entry);
        $clone->undoRunEnd = -1;
        return $clone;
    }

    /** Leave search mode, dropping all query state. Pure (returns a copy). */
    private function clearSearchState(): self
    {
        $clone = clone $this;
        $clone->searching = false;
        $clone->searchQuery = '';
        $clone->searchIndex = -1;
        $clone->searchFailed = false;
        $clone->bufferBeforeSearch = null;
        $clone->cursorBeforeSearch = 0;
        $clone->undoRunEnd = -1;
        return $clone;
    }

    /**
     * History read by navigation and searching: the live (caller-owned)
     * store, matching what autosuggest reads, so entries pushed after
     * withHistory() are found by Up/Down and Ctrl+R alike.
     */
    private function searchSource(): HistoryInterface
    {
        return $this->historyOriginal ?? $this->history;
    }

    // -------------------------------------------------------------------------
    // Queries
    // -------------------------------------------------------------------------

    /** The user's typed input. Empty string when aborted. */
    public function value(): string
    {
        return $this->aborted ? '' : $this->line->text();
    }

    /** Cursor column inside {@see value()} (0..length). */
    public function cursor(): int
    {
        return $this->line->caret();
    }

    /** Whether the buffer renders masked; secrets stay out of mode state too. */
    public function isHidden(): bool
    {
        return $this->hidden;
    }

    public function isSubmitted(): bool
    {
        return $this->submitted;
    }
    public function isAborted(): bool
    {
        return $this->aborted;
    }
    public function error(): string
    {
        return $this->error;
    }

    /** Whether incremental history search is active. */
    public function isSearching(): bool
    {
        return $this->searching;
    }

    /** Query typed so far in the active incremental search ('' when inactive). */
    public function searchQuery(): string
    {
        return $this->searchQuery;
    }

    /** First completion that starts with the current input, or null. */
    public function suggestion(): ?string
    {
        if ($this->line->text() === '') {
            return null;
        }
        foreach ($this->completions as $c) {
            if (str_starts_with($c, $this->line->text())) {
                return $c;
            }
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    public function view(): string
    {
        if ($this->searching) {
            return $this->searchView();
        }

        $display = $this->hidden
            ? str_repeat($this->hideMask, self::charCount($this->line->text()))
            : Ansi::sanitize($this->line->text());

        // Window the buffer into the display viewport when one is set
        // (null lets Readline adopt COLUMNS; an explicit width — bound or
        // 0 — always wins).
        [$display, $viewCursor] = $this->fitToDisplay($display, $this->line->caret());

        $before = self::sliceChars($display, 0, $viewCursor);
        $under  = self::sliceChars($display, $viewCursor, 1);
        $after  = self::sliceChars($display, $viewCursor + 1);

        // Compute fish-style autosuggestion from history. A hidden prompt
        // is excluded twice over: nothing is computed from the secret, and
        // no suggestion can echo context around it.
        $autoSuggestText = '';
        if ($this->autoSuggestEnabled && !$this->hidden
            && $this->historyOriginal !== null && $this->line->text() !== '') {
            $autoSuggestText = Ansi::sanitize($this->computeAutoSuggest());
        }

        $line = Ansi::wrap(Ansi::sanitize($this->label), $this->labelStyle)
              . $before
              . Ansi::wrap($under === '' ? ' ' : $under, $this->cursorStyle)
              . $after;

        // Placeholder hint (finding 033): dim text after the caret cell,
        // painted ONLY while the buffer is empty — clear-to-empty
        // re-shows it. It never enters LineBuffer, so value(), the
        // char-limit clamp, kill deletes, the completion prefix and undo
        // frames cannot see it by construction. Bounded like every other
        // cell of the frame: the caret ' ' costs one cell, and when no
        // cell is left the hint does not paint rather than soft-wrap the
        // row into the repaint staircase.
        if ($this->placeholder !== '' && $this->line->text() === '') {
            $hint = Ansi::sanitize($this->placeholder);
            if ($this->displayWidth === null || $this->displayWidth <= 0) {
                $line .= Ansi::wrap($hint, $this->dimStyle);
            } else {
                $room = $this->displayWidth - Width::of(Ansi::sanitize($this->label)) - 1;
                if ($room >= 1) {
                    $line .= Ansi::wrap(self::clipToCells($hint, $room), $this->dimStyle);
                }
            }
        }

        $lines = [$line];

        if ($this->error !== '') {
            $lines[] = RowFit::row([[Ansi::sanitize($this->error), $this->errorStyle]], $this->displayWidth);
        }

        // Auxiliary rows (completion hint, fish-style autosuggest) sit under
        // the main line: pad to the END of the visible window (cell-aware,
        // wide glyphs included), never to the caret column, so the dim tail
        // marks where the buffer actually stops on screen. With a bound set,
        // the tail is clipped into the remaining cells exactly like the main
        // row — an auxiliary row must never wrap the repaint the windowing
        // exists to protect.
        $padCells = Width::of(Ansi::sanitize($this->label)) + Width::of($display);
        $pad = str_repeat(' ', max(0, $padCells));
        $tailCells = ($this->displayWidth !== null && $this->displayWidth > 0)
            ? $this->displayWidth - $padCells
            : null;

        $hint = $this->suggestion();
        if (!$this->hidden && $hint !== null && $hint !== $this->line->text()) {
            // Character-aware tail (substr/strlen would split UTF-8).
            $tail = self::sliceChars($hint, self::charCount($this->line->text()));
            $tail = Ansi::sanitize($tail);
            if ($tailCells !== null) {
                if ($tailCells < 1) {
                    // No room under the pad: the hint row cannot paint.
                } else {
                    $lines[] = $pad . Ansi::wrap(self::clipToCells($tail, $tailCells), $this->completionStyle);
                }
            } else {
                $lines[] = $pad . Ansi::wrap($tail, $this->completionStyle);
            }
        }

        // Render fish-style autosuggestion in dim gray (the DIM slot,
        // finding 025 — was a raw '2' literal outside the palette seam).
        if ($autoSuggestText !== '' && ($tailCells === null || $tailCells >= 1)) {
            $lines[] = $pad . Ansi::wrap(
                $tailCells !== null ? self::clipToCells($autoSuggestText, $tailCells) : $autoSuggestText,
                $this->dimStyle,
            );
        }

        // Tab-armed candidate preview (finding 085): painted only while the
        // buffer is still empty; advancing into the ring clears the flag.
        if (!$this->hidden && $this->line->text() === '' && $this->completionHint !== null) {
            $preview = Ansi::sanitize($this->completionHint);
            if ($tailCells === null || $tailCells >= 1) {
                $lines[] = $pad . Ansi::wrap(
                    $tailCells !== null ? self::clipToCells($preview, $tailCells) : $preview,
                    $this->completionStyle,
                );
            }
        }

        // Optional vi submode indicator (off by default): without it a
        // keyboard-only or screen-reader user in normal mode sees a dead
        // prompt with no clue why typing does nothing. Painted as a dim
        // bottom status row, mirroring vim's own statusline — on the DIM
        // slot (finding 025) and bounded through RowFit like every other
        // row (finding 026): an unbounded 9-11-cell append soft-wrapped
        // on a narrow terminal while the painter counted one row,
        // re-creating the repaint staircase RowFit exists to prevent.
        if ($this->modeIndicator && $this->mode instanceof ViMode) {
            $lines[] = RowFit::row([[match ($this->mode->viMode()) {
                ViModeState::Normal => '--NORMAL--',
                ViModeState::Visual => '--VISUAL--',
                default             => '--INSERT--',
            }, $this->dimStyle]], $this->displayWidth);
        }

        if (($notice = $this->noticeRowIfAny()) !== null) {
            $lines[] = $notice;
        }

        return implode("\n", $lines);
    }

    /**
     * Clip to at most $cells display columns (cell-aware, same per-cluster
     * measurement as fitToDisplay()). On truncation the last usable cell is
     * replaced by '…' so the clipped end is visible, never silently lost.
     */
    private static function clipToCells(string $text, int $cells): string
    {
        return RowFit::clip($text, $cells);
    }

    /**
     * Render the readline-style incremental-search line, e.g.
     * `(reverse-i-search)`git': git status` with the cursor after the match.
     * On a hidden prompt the query is masked with the same idiom as the
     * buffer: search still works (matches are found), but neither the typed
     * query nor the matched entry ever reaches the frame in clear text.
     */
    private function searchView(): string
    {
        // Whole-line key (LOCALES.md): direction + failure wording live in
        // the sentence itself, not in fragments spliced around it here.
        $lineKey = 'text.search_line_' . ($this->searchDirection === SearchDirection::Reverse ? 'reverse' : 'forward')
            . ($this->searchFailed ? '_failed' : '');
        $labelRaw = Ansi::sanitize($this->label);
        $display = $this->hidden
            ? str_repeat($this->hideMask, self::charCount($this->line->text()))
            : Ansi::sanitize($this->line->text());
        $query = $this->hidden
            ? str_repeat($this->hideMask, self::charCount($this->searchQuery))
            : Ansi::sanitize($this->searchQuery);

        // The whole line — label, `(reverse-i-search)`q': ` chrome, the
        // matched entry, and one cursor cell — must fit the bound like any
        // other row: it is painted through the same repaint() maths and a
        // wrapped search line desyncs the frame exactly like a wrapped
        // buffer. The expendable tail is the entry echo, so it clips first;
        // when even the fixed chrome cannot fit (a 19-cell indicator in a
        // tiny window), the whole plain line falls back to one last-resort
        // clip that sacrifices the label's style to keep the row on one
        // line — a bound is a promise the prompt never makes the host wrap
        // on.
        $bound = $this->displayWidth;
        if ($bound !== null && $bound > 0) {
            $head = Lang::t($lineKey, ['label' => $labelRaw, 'query' => $query]);
            $avail = $bound - Width::of($head) - 1;
            if ($avail >= 0) {
                return Lang::t($lineKey, ['label' => Ansi::wrap($labelRaw, $this->labelStyle), 'query' => $query])
                    . self::clipToCells($display, $avail)
                    . Ansi::wrap(' ', $this->cursorStyle);
            }
            return self::clipToCells($head . $display, max(0, $bound - 1))
                . Ansi::wrap(' ', $this->cursorStyle);
        }

        return Lang::t($lineKey, ['label' => Ansi::wrap($labelRaw, $this->labelStyle), 'query' => $query])
            . $display
            . Ansi::wrap(' ', $this->cursorStyle);
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Record the pre-edit (buffer, caret) frame on the undo stack —
     * suppressed entirely on hidden prompts so secrets never enter undo
     * state (and through it, snapshots of the prompt object).
     *
     * Passing $insertRun folds a consecutive typing run into ONE snapshot:
     * while the caret sits exactly where the previous inserted character
     * landed, the run is open and nothing new is pushed; any other mutation
     * (delete, paste, navigation) pushes and closes the run.
     */
    private function pushUndoOn(self $clone, bool $insertRun = false): void
    {
        if ($clone->undoManager === null || $clone->hidden) {
            return;
        }
        if ($insertRun && $this->undoRunEnd === $clone->line->caret()) {
            return; // run already snapshotted at its start
        }
        $frame = self::undoFrame($clone->line->text(), $clone->line->caret());
        if ($frame === null) {
            // Skip the snapshot and announce (finding 015): the edit
            // stands, only its undo is forfeit — a silent '' frame on the
            // stack would wipe the line on the next Ctrl+Z instead.
            $clone->notice = Lang::t('text.notice_undo_frame_failed');
            return;
        }
        $clone->undoManager = $clone->undoManager->push($frame);
        $clone->undoRunEnd = -1;
    }

    /**
     * Encode an undo frame: the buffer plus the caret position at the
     * moment of the snapshot (finding 086). Undoing restores both, so an
     * edit run does not leave the cursor stranded at end-of-text.
     *
     * Invalid UTF-8 in the buffer (a lone 0xFF survives handleChar's byte
     * gates) rides JSON_INVALID_UTF8_SUBSTITUTE and lands as U+FFFD
     * instead of failing the encode (finding 015): the old `(string)` cast
     * turned a false result into a silent '' frame, and the next Ctrl+Z
     * dutifully restored that blank — wiping the line. An encode that
     * still fails returns null; callers skip the frame and announce.
     */
    private static function undoFrame(string $buffer, int $cursor): ?string
    {
        $frame = \json_encode(
            [$buffer, $cursor],
            \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE
        );
        return $frame === false ? null : $frame;
    }

    /**
     * Decode an undo frame into [text, caret] with the caret clamped into
     * the restored text. A frame that is not an encoded pair — a raw
     * string a host pushed into a seeded UndoManager, or any legacy
     * text-only snapshot — decodes to the old law: that text, caret at
     * end.
     *
     * @return array{0: string, 1: int}
     */
    private static function decodeUndoFrame(string $frame): array
    {
        $decoded = \json_decode($frame, true);
        if (
            !\is_array($decoded)
            || \count($decoded) !== 2
            || !\is_string($decoded[0])
            || !\is_int($decoded[1])
        ) {
            return [$frame, self::charCount($frame)];
        }

        $text  = $decoded[0];
        $caret = \max(0, \min($decoded[1], self::charCount($text)));
        return [$text, $caret];
    }

    /**
     * Clip $display to the display viewport, keeping the character under
     * $cursor visible. Returns [window, windowCursor] in characters; clipped
     * edges carry a '…' marker that costs one of the two cells reserved for
     * it below, so the worst case never wraps.
     *
     * @return array{0: string, 1: int}
     */
    private function fitToDisplay(string $display, int $cursor): array
    {
        if ($this->displayWidth === null || $this->displayWidth <= 0) {
            return [$display, $cursor];
        }
        // Label cells + one cell under the cursor + two edge markers.
        $budget = $this->displayWidth - Width::of(Ansi::sanitize($this->label)) - 3;
        if ($budget < 1) {
            $budget = 1;
        }
        if (Width::of($display) <= $budget) {
            return [$display, $cursor];
        }

        $chars  = mb_str_split($display, 1, 'UTF-8');
        $count  = count($chars);
        if ($count === 0) {
            return ['', 0];
        }
        $widths = array_map(static fn (string $c): int => max(1, Width::of($c)), $chars);
        // The caret may sit one past the last character; the window must
        // still contain the character preceding it.
        $at = max(0, min($cursor, $count - 1));

        // Grow right from the cursor first (ahead-of-caret context is what
        // users read while typing), then spend what remains growing left.
        $left  = $at;
        $right = $at;
        $used  = $widths[$at];
        while ($right + 1 < $count && $used + $widths[$right + 1] <= $budget) {
            $right++;
            $used += $widths[$right];
        }
        while ($left - 1 >= 0 && $used + $widths[$left - 1] <= $budget) {
            $left--;
            $used += $widths[$left];
        }

        $marker = $left > 0 ? 1 : 0;
        $window = implode('', array_slice($chars, $left, $right - $left + 1));
        if ($marker === 1) {
            $window = '…' . $window;
        }
        if ($right < $count - 1) {
            $window .= '…';
        }

        $clamped      = max($left, min($cursor, $right + 1));
        $windowCursor = $clamped - $left + $marker;

        return [$window, $windowCursor];
    }

    /**
     * Delete the codepoint range [from, to) in ONE snapshot.
     *
     * The atomic-kill law (GNU readline): a kill is a single edit - one
     * undo frame, never a replay of per-character Deletes that would make
     * the user mash Ctrl+Z to walk it back. Modes and hosts use this
     * instead of synthesising motion+Delete key sequences; the default
     * map's word-kill is the same shape implemented over the buffer
     * directly (see deleteWordBefore).
     *
     * Both bounds are clamped to the buffer; an empty or inverted range
     * returns the prompt untouched (no undo frame is pushed). The cursor
     * lands at `from`, where the deleted text used to start.
     */
    public function deleteRange(int $from, int $to): self
    {
        $line = $this->line->deleteRange($from, $to);
        if ($line === $this->line) {
            return $this;
        }

        $clone = clone $this;
        $this->pushUndoOn($clone);
        $clone->line = $line;
        $clone->error = '';

        return $clone;
    }

    /**
     * Jump the caret straight to a codepoint index - O(1), not a replay of
     * Left/Right presses (finding 017: word motions under EmacsMode walked
     * one clone per column). Clamped to the buffer; a no-op jump returns
     * the same instance. As with the arrow keys, a caret jump closes any
     * open insert run so typing after it starts a fresh undo segment.
     */
    public function withCursor(int $position): self
    {
        $line = $this->line->caretTo($position);
        if ($line === $this->line) {
            return $this;
        }

        // A caret jump closes any open insert run: typing after it starts
        // a fresh undo segment rather than folding into the previous run.
        return $this->mutate(['line' => $line, 'undoRunEnd' => -1]);
    }

    private function moveCursor(int $delta): self
    {
        $target = $this->line->caret() + $delta;
        return $this->moveCursorTo($target);
    }

    private function moveCursorTo(int $position): self
    {
        return $this->withCursor($position);
    }

    private function deleteBeforeCursor(): self
    {
        if ($this->line->caret() === 0) {
            return $this;
        }
        $clone = clone $this;
        $this->pushUndoOn($clone);
        $clone->line = $clone->line->backspace();
        $clone->error = '';
        return $clone;
    }

    private function deleteUnderCursor(): self
    {
        if ($this->line->caret() >= self::charCount($this->line->text())) {
            return $this;
        }
        $clone = clone $this;
        $this->pushUndoOn($clone);
        $clone->line = $clone->line->deleteUnder();
        $clone->error = '';
        return $clone;
    }

    private function deleteAllBeforeCursor(): self
    {
        if ($this->line->caret() === 0) {
            return $this;
        }
        $clone = clone $this;
        $this->pushUndoOn($clone);
        $clone->line = $clone->line->killBefore();
        $clone->error  = '';
        return $clone;
    }

    private function deleteAllAfterCursor(): self
    {
        if ($this->line->caret() >= self::charCount($this->line->text())) {
            return $this;
        }
        $clone = clone $this;
        $this->pushUndoOn($clone);
        $clone->line = $clone->line->killAfter();
        $clone->error  = '';
        return $clone;
    }

    /**
     * Delete the word before the cursor.
     *
     * Uses the same word-boundary classification as EmacsMode:
     * word chars = [a-zA-Z0-9_\p{L}] (Unicode-aware letter).
     */
    private function deleteWordBefore(): self
    {
        if ($this->line->caret() === 0) {
            return $this;
        }

        // Skip non-word chars before the caret, then the word characters
        // ahead of them - the cut boundary is the LineBuffer's `C-w` law.
        $start = $this->line->killWordStart();
        if ($start === $this->line->caret()) {
            return $this;
        }

        $clone = clone $this;
        $this->pushUndoOn($clone);
        $clone->line = $clone->line->deleteRange($start, $clone->line->caret());
        $clone->error = '';
        return $clone;
    }

    /**
     * Shift+Tab walks the completion ring backwards (finding 083): the
     * chord is produced by Readline's symbolic naming, so it must have a
     * consumer here rather than an orphan name. With no ring engaged it
     * behaves like Tab — the fresh arm (LCP, preview, or first candidate)
     * is direction-free.
     */
    private function applyCompletionReverse(): self
    {
        if (
            $this->completionRing !== []
            && $this->line->text() === ($this->completionRing[$this->completionRingIndex] ?? null)
        ) {
            $clone = clone $this;
            $this->pushUndoOn($clone); // finding 042: reverse cycle is also a replacement
            $count = count($this->completionRing);
            $prev = ($this->completionRingIndex - 1 + $count) % $count;
            $clone->line = LineBuffer::of($this->completionRing[$prev]);
            $clone->completionRingIndex = $prev;
            $clone->error = '';
            $clone->undoRunEnd = -1;
            return $clone;
        }

        return $this->applyCompletion();
    }

    private function applyCompletion(): self
    {
        // Cycling: the buffer currently holds one of the candidates offered
        // by the last Tab, so Tab walks to the next one (classic readline
        // behavior — repeated Tab cycles the match list instead of no-op'ing).
        if (
            $this->completionRing !== []
            && $this->line->text() === ($this->completionRing[$this->completionRingIndex] ?? null)
        ) {
            $clone = clone $this;
            $this->pushUndoOn($clone); // finding 042: one Tab is one undo step
            $next = ($this->completionRingIndex + 1) % count($this->completionRing);
            $clone->line = LineBuffer::of($this->completionRing[$next]);
            $clone->completionRingIndex = $next;
            $clone->error = '';
            return $clone;
        }

        $prefix = $this->line->text();
        if ($this->completer !== null) {
            // Lazy seam (finding 089): the completer owns the context slice,
            // so its answer IS the candidate set — no outer prefix filter.
            $candidates = array_values(($this->completer)($this->line->text(), $this->line->caret()));
        } else {
            $candidates = array_values(array_filter(
                $this->completions,
                static fn(string $c): bool => str_starts_with($c, $prefix),
            ));
        }
        if ($candidates === []) {
            return $this;
        }

        $clone = clone $this;
        $clone->completionRing = $candidates;
        $common = self::longestCommonPrefix($candidates);
        if ($common !== $prefix) {
            // Ambiguous: complete to the longest common prefix; the next Tab
            // will move from the prefix into the first full candidate.
            $this->pushUndoOn($clone); // finding 042
            $clone->line = LineBuffer::of($common);
            $clone->completionRingIndex = -1;
        } else {
            if ($prefix === '') {
                // Finding 085: Tab on an empty buffer used to commit
                // candidates[0] wholesale — one keystroke inserting an
                // arbitrary first match with no menu. First Tab arms the
                // bounded preview; the next Tab advances into the ring.
                // A hidden prompt cannot paint the preview, so it keeps the
                // plain commit rather than swallowing a key invisibly.
                if (!$this->hidden && $this->completionHint !== null) {
                    $this->pushUndoOn($clone); // finding 042
                    $clone->line = LineBuffer::of($candidates[0]);
                    $clone->completionRingIndex = 0;
                    $clone->completionHint = null;
                    $clone->error = '';
                    $clone->undoRunEnd = -1;
                    return $clone;
                }
                if (!$this->hidden) {
                    $clone->completionRing = $candidates;
                    $clone->completionRingIndex = -1;
                    $clone->completionHint = self::completionPreview($candidates);
                    return $clone;
                }
            }
            $this->pushUndoOn($clone); // finding 042
            $clone->line = LineBuffer::of($candidates[0]);
            $clone->completionRingIndex = 0;
        }
        $clone->error = '';
        $clone->undoRunEnd = -1;
        return $clone;
    }

    /** @param list<string> $candidates @return string */
    private static function longestCommonPrefix(array $candidates): string
    {
        if ($candidates === []) {
            return '';
        }
        $common = $candidates[0];
        foreach ($candidates as $c) {
            $chars = mb_str_split($common, 1, 'UTF-8');
            $other = mb_str_split($c, 1, 'UTF-8');
            $i = 0;
            while ($i < count($chars) && $i < count($other) && $chars[$i] === $other[$i]) {
                $i++;
            }
            $common = implode('', array_slice($chars, 0, $i));
        }
        return $common;
    }

    /**
     * Bounded single-line preview of completion candidates: the first few
     * names plus an overflow count (finding 085).
     *
     * @param non-empty-list<string> $candidates
     */
    private static function completionPreview(array $candidates): string
    {
        $shown = array_slice($candidates, 0, 4);
        $text = implode('   ', $shown);
        $rest = count($candidates) - count($shown);
        if ($rest > 0) {
            $text .= '   +' . $rest;
        }
        return $text;
    }

    private static function charCount(string $s): int
    {
        return LineBuffer::charCount($s);
    }

    private static function sliceChars(string $s, int $start, ?int $length = null): string
    {
        return LineBuffer::sliceChars($s, $start, $length);
    }

    /**
     * Compute fish-style autosuggestion from history.
     *
     * Finds the first history entry that starts with the current buffer
     * and returns the remainder of that entry.
     */
    private function computeAutoSuggest(): string
    {
        if ($this->historyOriginal === null || $this->line->text() === '') {
            return '';
        }

        // Bounded scan of the storage-order view — index 0 is the NEWEST
        // entry (finding 014): entries() is a read view (arrays copy on
        // write), so a repaint costs at most AUTOSUGGEST_SCAN_WINDOW
        // comparisons — no history clone, no position-replay walk per
        // keystroke. Same first-match-wins order the old previous() walk
        // had; entries older than the window simply stop competing.
        $entries = $this->historyOriginal->entries();
        $limit = min(\count($entries), self::AUTOSUGGEST_SCAN_WINDOW);
        for ($i = 0; $i < $limit; $i++) {
            if (str_starts_with($entries[$i], $this->line->text())) {
                // Return the remainder after the buffer prefix.
                return self::sliceChars($entries[$i], self::charCount($this->line->text()));
            }
        }

        return '';
    }

    /**
     * Map a legacy int polarity onto the canonical enum (finding 091):
     * >= 0 scans toward older entries, < 0 toward newer — the exact step
     * law the int constants always carried.
     */
    private static function toDirection(SearchDirection|int $direction): SearchDirection
    {
        return $direction instanceof SearchDirection
            ? $direction
            : ($direction >= 0 ? SearchDirection::Reverse : SearchDirection::Forward);
    }
}
