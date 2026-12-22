<?php

declare(strict_types=1);

namespace SugarCraft\Forms\TextArea;

use SugarCraft\Forms\Cursor\BlinkMsg;
use SugarCraft\Forms\Cursor\Cursor;
use SugarCraft\Forms\Cursor\Mode;
use SugarCraft\Forms\HasKeyOverrides;
use SugarCraft\Forms\Util\Clusters;
use SugarCraft\Forms\Util\ViewportPan;
use SugarCraft\Forms\Vim\VimAction;
use SugarCraft\Forms\Vim\VimKeyHandler;
use SugarCraft\Forms\Vim\VimState;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Forms\Util\RenderSafe;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Editor;
use SugarCraft\Core\Util\Width;

/**
 * Multi-line text input. Holds a list of lines and a (row, col) cursor.
 * Enter splits the current line; Backspace at the start of a line merges
 * with the previous one. Caret, selection and editing are quantized to
 * GRAPHEME CLUSTERS through the shared walker
 * `SugarCraft\Forms\Util\Clusters`: a wide character (`日本`), a base plus its
 * combining mark (`e` + U+0301) and a ZWJ family each move, paint and delete
 * as ONE cell-group, never as half of one.
 *
 * Column / row navigation: ←→↑↓, Home/End (line), Ctrl+Home / Ctrl+End
 * (document), Ctrl+A / Ctrl+E (line), Ctrl+U (delete to start of line),
 * Ctrl+K (delete to end of line). Tab inserts four spaces.
 *
 * Embeds a {@see Cursor} for the visual caret. The parent Model decides
 * what to do with `Enter` when no insertion is desired (this component
 * always inserts a newline on Enter).
 *
 * Clipboard: {@see withSelect()} anchors one corner
 * of a selection at the current cursor; the other corner tracks the caret.
 * `Ctrl+C` copies the selection to the terminal clipboard through the Cmd
 * channel (`Cmd::setClipboard` → OSC 52; never a direct write — TEA law),
 * `Ctrl+X` copies then deletes it, and a `PasteMsg` replaces the selection
 * and inserts at the caret. Chord precedence: under the default `FormKeyMap`
 * Ctrl+C is the form's ABORT chord and `Form::update()` checks abort before
 * forwarding, so inside a form the copy works only when a custom map (via
 * `Form::withKeyMap()`) frees Ctrl+C; driven raw, the widget always answers
 * the chord. An empty selection makes copy/cut silent no-ops.
 * Selection spans render as reverse-video. The anchor survives plain typing
 * (deliberate: clearing it from every edit path would churn the keyboard
 * behaviour this component has shipped with); `clearSelection()` resets it.
 *
 * Vim Mode (TUI-3B): `withVimMode(true)` routes keys through the shared
 * {@see VimKeyHandler} exactly like TextInput does — host key-override
 * bindings still win first, Insert mode preserves this widget's built-in
 * editing verbatim, and the multi-line buffer adds what the single-line
 * consumer could not: vertical motion (`j`/`k` via `VimAction::CursorDown`/
 * `CursorUp`), character-wise visual selection (`v` anchors a selection,
 * motion extends it, Escape cancels) and the visual operators over that
 * span — `d`/`x` delete it, `y` copies it to the terminal clipboard
 * through the same OSC 52 Cmd channel as Ctrl+C (TUI-3A). A visual yank
 * feeds the clipboard, not any host paste register — the widget owns
 * none. Visual-LINE entry stays un-wired here:
 * Its pinned j/k direction is an open owner ruling (plan 3.2 / campaign
 * R4) and this port deliberately does not pre-empt it.

 * NOTE (2026-11-13): upstream names in this class were re-spelled to canonical grammar from earlier prose and are NOT verified against a pinned charmbracelet checkout; per-symbol verification is gated on a research-lane huh/bubbles reference. Treat them as indicative, not proven. */
final class TextArea implements Model
{
    use Mutable;
    use HasKeyOverrides;

    /**
     * F2/2.4: per-snapshot memo for totalLength()'s O(lines)
     * mb_strlen scan (charLimit guard + stats hit it every keystroke). The
     * widget is immutable — every mutate() rebuilds a fresh instance so the
     * memo is structurally snapshot-scoped, same convention as
     * Form::valuesMemo.
     */
    private ?int $totalLengthMemo = null;
    /**
     * @param list<string> $lines
     * @param ?\Closure(string): ?string $validate
     */
    private function __construct(
        public readonly array $lines,
        public readonly int $row,
        public readonly int $col,
        public readonly string $placeholder,
        public readonly int $charLimit,
        public readonly int $width,
        public readonly int $height,
        public readonly bool $focused,
        public readonly Cursor $cursor,
        /**
         * Index of the first PAINTED visual row in the buffer flattened to its
         * soft-wrapped pieces — the unit every height figure on this class
         * counts in. 0 when the window is unbounded.
         */
        public readonly int $rowOffset,
        public readonly bool $showLineNumbers = false,
        public readonly int $maxWidth = 0,
        public readonly int $maxHeight = 0,
        public readonly string $endOfBufferCharacter = '~',
        public readonly string $prompt = '',
        public readonly ?\Closure $validate = null,
        public readonly ?string $err = null,
        /** Optional dynamic-prompt closure: `fn(int $rowIndex, string $line): string`. Wins over $prompt when set. */
        public readonly ?\Closure $promptFunc = null,
        /**
         * Dynamic-height mode (mirrors upstream Bubbles #910). When on,
         * {@see view()} renders only as many rows as the content has,
         * capped by `$maxHeight` (0 = unlimited). When off (default),
         * `$height` is the fixed row count.
         */
        public readonly bool $dynamic = false,
        /**
         * Filename suffix used when {@see openInEditor()} writes the
         * seed temp file. Mirrors charmbracelet/bubbles.editor example —
         * `.md` triggers vim's markdown ftplugin, `.json` opens with
         * JSON syntax highlighting, etc. Default `.txt`.
         */
        public readonly string $editorExtension = '.txt',
        /**
         * Selection anchor cell. The ACTIVE end of the
         * selection is always the current cursor (`row`,`col`); the anchor is
         * the fixed end set via {@see withSelect()}. `null` anchor = no
         * selection. Both ints move together — the paired `anchorSet`
         * sentinel on {@see mutate()} keeps the nullable-field house law.
         */
        public readonly ?int $anchorRow = null,
        /** Column of the {@see $anchorRow} anchor; null exactly when anchorRow is. */
        public readonly ?int $anchorCol = null,
        /**
         * 5.4 — canonical parsed key-override map (`'ctrl+u' => action`).
         * Built only through {@see withKeyOverrides()}; empty = pure built-in
         * handling. Row-relative semantics: move_start/move_end/delete_to_*
         * operate on the caret's line, not the whole buffer.
         *
         * @var array<string,string>
         */
        public readonly array $keyOverrides = [],
        /**
         * TUI-3B — vim editing toggle (mirrors
         * {@see \SugarCraft\Forms\TextInput\TextInput::$vimMode}).
         * False (default) leaves the built-in key handling byte-identical to
         * the pre-vim widget.
         */
        public readonly bool $vimMode = false,
        /**
         * TUI-3B — the parsed vim editing state. Normal whenever vim mode is
         * (re-)armed; Insert while typing; Visual while the selection anchor
         * is live for the mode. TextArea never enters VisualLine from its own
         * dispatch (R4 ruling pending), but the slot keeps every
         * {@see VimState} representable for consumers that drive it directly.
         */
        public readonly VimState $vimState = VimState::Normal,
    ) {}

    /**
     * Construct a fresh instance with default state.
     *
     * `charLimit` defaults to 65536 to bound the buffer against a
     * paste-DoS (an unbounded multi-line buffer lets a single paste
     * balloon memory). Opt out with `withCharLimit(0)` for genuinely
     * unlimited input — enforcement is gated on `charLimit > 0`, so 0
     * restores the old unbounded behaviour.
     */
    public static function new(): self
    {
        return new self(
            lines: [''],
            row: 0,
            col: 0,
            placeholder: '',
            charLimit: 65536,
            width: 0,
            height: 0,
            focused: false,
            cursor: Cursor::new(),
            rowOffset: 0,
        );
    }

    /** Bubble-Tea Init — returns the bootstrap Cmd (cursor blink, first tick, etc.) or null. */
    public function init(): ?\Closure
    {
        return null;
    }

    /**
     * @return array{0:Model, 1:?\Closure}
     */
    public function update(Msg $msg): array
    {
        if ($msg instanceof BlinkMsg) {
            [$cursor, $cmd] = $this->cursor->update($msg);
            return [$this->mutate(cursor: $cursor), $cmd];
        }
        if ($msg instanceof TextAreaEditedMsg) {
            return [$this->setValue($msg->value), null];
        }
        if ($msg instanceof PasteMsg) {
            // 5.13: bracketed paste replaces the selection (when any) and
            // inserts at the caret — the same insertString seam the host app
            // Routes its own paste through (candy-code law: verbatim
            // payload, cursor lands at the end of the inserted text).
            if (!$this->focused) {
                return [$this, null];
            }
            return [$this->deleteSelection()->insertString($msg->content), null];
        }
        if (!$msg instanceof KeyMsg || !$this->focused) {
            return [$this, null];
        }

        // 5.4 — host bindings win over the built-in arms below.
        $override = $this->keyOverrideAction($msg);
        if ($override !== null) {
            return $this->applyKeyOverride($override);
        }

        // TUI-3B — vim mode takes the wheel after the override door, the
        // identical seam order TextInput ships (overrides > vim > built-ins).
        if ($this->vimMode) {
            return $this->vimUpdate($msg);
        }

        return $this->applyEditKey($msg);
    }

    /**
     * The built-in editing arms (ctrl chords + key-type dispatch). Shared by
     * the non-vim path and vim Insert mode verbatim — a port copy would drift,
     * this seam cannot (TUI-3B; TextInput keeps its own inline twin because
     * its extract would churn a byte-pinned file).
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function applyEditKey(KeyMsg $msg): array
    {
        if ($msg->ctrl) {
            return match ($msg->rune) {
                'a'     => [$this->moveCursor($this->row, 0), null],
                'e'     => [$this->moveCursor($this->row, $this->lineLen($this->row)), null],
                'u'     => [$this->deleteToLineStart(), null],
                'k'     => [$this->deleteToLineEnd(), null],
                'c'     => $this->copySelection(),
                'x'     => $this->cutSelection(),
                'o'     => [$this, $this->openInEditor()],
                default => [$this, null],
            };
        }

        return match ($msg->type) {
            KeyType::Up        => [$this->moveCursor($this->row - 1, $this->col), null],
            KeyType::Down      => [$this->moveCursor($this->row + 1, $this->col), null],
            KeyType::Left      => [$this->moveLeft(), null],
            KeyType::Right     => [$this->moveRight(), null],
            KeyType::Home      => [$this->moveCursor($this->row, 0), null],
            KeyType::End       => [$this->moveCursor($this->row, $this->lineLen($this->row)), null],
            KeyType::Backspace => [$this->backspace(), null],
            KeyType::Delete    => [$this->deleteForward(), null],
            KeyType::Enter     => [$this->insertNewline(), null],
            KeyType::Tab       => [$this->insert('    '), null],
            KeyType::Space     => [$this->insert(' '), null],
            KeyType::Char      => [$this->insert($msg->rune), null],
            default            => [$this, null],
        };
    }

    /**
     * {@see HasKeyOverrides} registry for this widget. Row-relative: caret
     * start/end and delete-to-start/end act on the caret's LINE (the multi-line
     * analogue of the built-in Home/End/ctrl-u/ctrl-k). history_* is
     * deliberately absent — TextArea carries no history model, so the door
     * rejects those actions here rather than silently doing nothing.
     *
     * @return list<string>
     */
    protected static function keyOverrideActions(): array
    {
        return [
            self::OVERRIDE_MOVE_START,
            self::OVERRIDE_MOVE_END,
            self::OVERRIDE_MOVE_LEFT,
            self::OVERRIDE_MOVE_RIGHT,
            self::OVERRIDE_BACKSPACE,
            self::OVERRIDE_DELETE_FORWARD,
            self::OVERRIDE_DELETE_TO_START,
            self::OVERRIDE_DELETE_TO_END,
            self::OVERRIDE_NOOP,
        ];
    }

    /**
     * @return array{0:Model, 1:?\Closure}
     */
    protected function applyKeyOverride(string $action): array
    {
        return match ($action) {
            self::OVERRIDE_MOVE_START      => [$this->moveCursor($this->row, 0), null],
            self::OVERRIDE_MOVE_END        => [$this->moveCursor($this->row, $this->lineLen($this->row)), null],
            self::OVERRIDE_MOVE_LEFT       => [$this->moveLeft(), null],
            self::OVERRIDE_MOVE_RIGHT      => [$this->moveRight(), null],
            self::OVERRIDE_BACKSPACE       => [$this->backspace(), null],
            self::OVERRIDE_DELETE_FORWARD  => [$this->deleteForward(), null],
            self::OVERRIDE_DELETE_TO_START => [$this->deleteToLineStart(), null],
            self::OVERRIDE_DELETE_TO_END   => [$this->deleteToLineEnd(), null],
            self::OVERRIDE_NOOP            => [$this, null],
            default                        => throw self::unreachableOverrideAction($action),
        };
    }

    // ---- vim mode (TUI-3B) ---------------------------------------------

    /**
     * Dispatch a focused KeyMsg through the vim state machine. The key is
     * answered by {@see VimKeyHandler} for the current state (Insert keeps
     * the built-in editing arms instead — the mode where characters are
     * typed, not commanded).
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function vimUpdate(KeyMsg $msg): array
    {
        // Clipboard chords are this widget's contract and Ctrl+O
        // opens the external editor — none of the three are vim bindings, the
        // shared layer models none of them, so Ctrl+C/X/O reach applyEditKey()
        // from any vim state. Vim's own y/p register is unaffected (it stays
        // in the unconsumed operator family, identical to TextInput).
        if ($msg->ctrl && ($msg->rune === 'c' || $msg->rune === 'x' || $msg->rune === 'o')) {
            return $this->applyEditKey($msg);
        }

        return match ($this->vimState) {
            VimState::Insert     => $this->vimUpdateInsertMode($msg),
            VimState::VisualLine => $this->vimUpdateViaHandler($msg, VimState::VisualLine),
            VimState::Visual     => $this->vimUpdateViaHandler($msg, VimState::Visual),
            VimState::Normal     => $this->vimUpdateViaHandler($msg, VimState::Normal),
        };
    }

    /**
     * Normal/Visual dispatch: ask the handler, consume what it returns,
     * beep (no-op) on anything it declines to translate — the same shape
     * TextInput's normal-mode arm has.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function vimUpdateViaHandler(KeyMsg $msg, VimState $state): array
    {
        [$key, $ctrl] = VimKeyHandler::normalizeKeyMsg($msg);
        $action = VimKeyHandler::handle($key, $state, VimKeyHandler::FEAT_ALL, $ctrl);

        if ($action === null || $action === VimAction::NoOp) {
            return [$this, null];
        }

        return $this->consumeVimAction($action, $msg);
    }

    /**
     * Insert mode: Escape returns to normal, everything else falls through
     * to {@see applyEditKey()} verbatim — arrows, Enter (newline), Tab,
     * Backspace line-merge, ctrl chords and character insertion all behave
     * exactly as they do with vim mode off (TextInput's insert arm ships the
     * same "preserve original behavior" contract).
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function vimUpdateInsertMode(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Escape) {
            return [$this->mutate(vimState: VimState::Normal), null];
        }

        return $this->applyEditKey($msg);
    }

    /**
     * Execute a {@see VimAction} on this model — the consumer side of the
     * shared handler vocabulary. Unhandled actions (the pending-operator
     * and clipboard family — the two-keystroke dd/yy/p grammar) fall
     * through untouched, exactly as in TextInput: this port owns the mode
     * machine, single-key motions, the visual selection and the operators
     * over that selection (TUI-3A) — not a pending-key operator engine.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function consumeVimAction(VimAction $action, KeyMsg $msg): array
    {
        return match ($action) {
            // Mode switches. Visual cancel clears the anchor (the mode owns
            // it); plain blur keeps the selection per the clipboard docblock.
            VimAction::EnterNormalMode
                => [$this->clearSelection()->mutate(vimState: VimState::Normal), null],

            VimAction::EnterInsertMode
                => $this->handleEnterInsertMode($msg),

            VimAction::EnterVisualMode
                => $this->handleEnterVisualMode(),

            // Horizontal motion — the line-crossing arrows the widget ships.
            VimAction::CursorLeft
                => [$this->moveLeft(), null],

            VimAction::CursorRight
                => [$this->moveRight(), null],

            // Vertical motion: j/k (TUI-3B cases) and the arrow keys, whose
            // HistoryUp/HistoryDown spelling this widget re-reads as its row
            // move — TextArea carries no history model, so the vertical
            // INTENT resolves to buffer rows. (Same consumer-interprets-the-
            // vocabulary law the visual-line Left/Right pin documents.)
            VimAction::CursorUp, VimAction::HistoryUp
                => [$this->cursorUp(), null],

            VimAction::CursorDown, VimAction::HistoryDown
                => [$this->cursorDown(), null],

            VimAction::CursorWordForward
                => [$this->vimWordForward(), null],

            VimAction::CursorWordBackward
                => [$this->vimWordBackward(), null],

            VimAction::CursorLineStart
                => [$this->moveCursor($this->row, 0), null],

            VimAction::CursorLineEnd
                => [$this->moveCursor($this->row, $this->lineLen($this->row)), null],

            VimAction::DeleteChar
                => [$this->vimDeleteChar(), null],

            // Visual operators (TUI-3A): d/x kill the selected span, y copies
            // it through the same Cmd::setClipboard channel as Ctrl+C. Both
            // clear the anchor and return to Normal, as vim does.
            VimAction::DeleteSelection
                => $this->vimOperateSelection(delete: true),

            VimAction::YankSelection
                => $this->vimOperateSelection(delete: false),

            default
                => [$this, null],
        };
    }

    /**
     * Resolve a visual-mode operator against the live selection (TUI-3A).
     *
     * Both operators park the caret at the span START — the rule
     * {@see deleteSelection()} already enforces for delete, mirrored for the
     * yank so the two exit identically to vim (backwards drags normalize
     * first, so it is always the top-left corner; the one exception is a
     * delete that fuses a glyph, see there). Delete splices the span
     * out; yank leaves the buffer untouched and raises
     * `Cmd::setClipboard` exactly like Ctrl+C — the OSC 52 → RawMsg channel,
     * never a direct write (TEA law). The yanked
     * text deliberately does NOT land in any host paste register: the
     * widget owns none, and reaching across the layer boundary is the
     * host's job (see ComposerVim's class docblock for the candy-code
     * side of this seam). An operator pressed on an empty span does
     * nothing and stays in Visual — vim's beep-and-stay, the same
     * empty-selection silent no-op law the clipboard copy/cut pins.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function vimOperateSelection(bool $delete): array
    {
        $span = $this->normalizedSelection();
        if ($span === null) {
            return [$this, null];
        }
        [$r0, $c0] = $span;

        if (!$delete) {
            return [
                $this->moveCursor($r0, $c0)->clearSelection()->mutate(vimState: VimState::Normal),
                Cmd::setClipboard($this->selectedText()),
            ];
        }

        return [$this->deleteSelection()->mutate(vimState: VimState::Normal), null];
    }

    /**
     * `i`/`a`/`A`/`I` — enter Insert with the line-relative cursor adjust.
     * The handler lowercases keys (all four return EnterInsertMode), so the
     * original rune is read off the KeyMsg — TextInput's identical seam,
     * clamped to the CARET LINE rather than the buffer.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function handleEnterInsertMode(KeyMsg $msg): array
    {
        $rune    = $msg->type === KeyType::Char ? $msg->rune : '';
        $lineLen = $this->lineLen($this->row);
        $col     = $this->col;

        if ($rune === 'a') {
            $col = Clusters::nextStart($this->lines[$this->row], $col);
        } elseif ($rune === 'A') {
            $col = $lineLen;
        } elseif ($rune === 'I') {
            $col = 0;
        }

        return [$this->mutate(col: $col, vimState: VimState::Insert), null];
    }

    /**
     * `v` — open character-wise visual selection: anchor at the caret (the
     * Existing 5.13 anchor model), the caret then extends the span
     * through any motion below, across rows and soft-wrapped pieces alike.
     * `V` arrives as the same action (the handler lowercases) and opens the
     * same character-wise mode: line-wise entry would have to reinterpret
     * the pinned visual-line j/k direction, and that is exactly what the
     * 3.2 / R4 owner ruling reserves.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function handleEnterVisualMode(): array
    {
        return [$this->withSelect($this->row, $this->col)->mutate(vimState: VimState::Visual), null];
    }

    /**
     * Start of the next word ON THE CARET LINE (vim `w`). Line-local like
     * 0/$/I/A — the row-crossing variant lives in the host app, not in this
     * port (TextInput's single-line algorithm, transplanted per line).
     */
    private function vimWordForward(): self
    {
        $line = $this->lines[$this->row];
        $len  = mb_strlen($line, 'UTF-8');
        $pos  = $this->col;

        if ($pos >= $len) {
            return $this;
        }

        while ($pos < $len && $this->isWordCharAt($line, $pos)) {
            $pos++;
        }
        while ($pos < $len && !$this->isWordCharAt($line, $pos)) {
            $pos++;
        }

        return $this->moveCursor($this->row, $pos);
    }

    /** Start of the previous word ON THE CARET LINE (vim `b`). */
    private function vimWordBackward(): self
    {
        $line = $this->lines[$this->row];
        $pos  = $this->col;

        if ($pos <= 0) {
            return $this;
        }

        $pos--;

        while ($pos > 0 && !$this->isWordCharAt($line, $pos)) {
            $pos--;
        }
        while ($pos > 0 && $this->isWordCharAt($line, $pos - 1)) {
            $pos--;
        }

        return $this->moveCursor($this->row, $pos);
    }

    private function isWordCharAt(string $line, int $pos): bool
    {
        if ($pos < 0 || $pos >= mb_strlen($line, 'UTF-8')) {
            return false;
        }
        $char = mb_substr($line, $pos, 1, 'UTF-8');
        return $char !== '' && preg_match('/[a-zA-Z0-9_]/', $char) === 1;
    }

    /**
     * Delete the character under the cursor (vim `x`), line-local and
     * end-of-line-refusing like TextInput's — the Delete KEY keeps its
     * merge-next-line behaviour; `x` never eats a row boundary.
     */
    private function vimDeleteChar(): self
    {
        $line = $this->lines[$this->row];
        $len  = mb_strlen($line, 'UTF-8');
        if ($this->col >= $len) {
            return $this;
        }

        $span = Clusters::forwardSpan($line, $this->col);
        if ($span === null) {
            return $this;
        }
        [$cut, $end] = $span;
        $newLines             = $this->lines;
        $newLines[$this->row] = mb_substr($line, 0, $cut, 'UTF-8')
            . mb_substr($line, $end, null, 'UTF-8');

        // Normal mode rests ON a glyph: when the text behind the cut fuses
        // with the text before it, that glyph is the fused one.
        return $this->mutate(lines: $newLines, col: Clusters::snapDown($newLines[$this->row], $cut));
    }

    /**
     * Enable or disable vim keybindings mode. Mirrors
     * {@see \SugarCraft\Forms\TextInput\TextInput::withVimMode()}: arming starts in normal mode, and the
     * widget's own navigation primitives (j/k rows, w/b, 0/$, i/a/A/I, x,
     * Escape, visual selection via v) come from the shared VimKeyHandler
     * rather than a per-widget binding table.
     */
    public function withVimMode(bool $enabled = true): self
    {
        return $this->mutate(vimMode: $enabled, vimState: VimState::Normal);
    }

    /**
     * Short-form alias for {@see withVimMode()} (TextInput's twin alias).
     */
    public function vimMode(bool $enabled = true): self
    {
        return $this->withVimMode($enabled);
    }

    /** Render the component as a multi-line ANSI string. */
    public function view(): string
    {
        // Empty + unfocused with placeholder.
        if ($this->totalLength() === 0 && !$this->focused && $this->placeholder !== '') {
            return $this->prefixWithGutter([$this->placeholder], 0)[0];
        }

        // The buffer flattened to the screen: one entry per buffer row, holding
        // the soft-wrapped pieces that row paints as. Windowing, filler and the
        // height budget all count on THIS sequence, never on buffer lines.
        $piecesPerRow = self::wrapAll($this->lines, $this->width);
        $totalVisual  = self::countVisualRows($piecesPerRow);

        // Resolve the effective row count for this render. In static
        // mode this is just `$this->height`; in dynamic mode it's
        // `min(maxHeight, max(1, visual row count))`.
        $effectiveHeight = self::resolveHeight($this->dynamic, $this->height, $this->maxHeight, $totalVisual);

        // Window by VISUAL row (height = 0 means show all): `$this->rowOffset`
        // is the index of the first painted row in the flattened buffer, so a
        // soft-wrapped line spends height budget exactly the way the terminal
        // spends screen rows and the frame never runs past the window.
        $start  = max(0, $this->rowOffset);
        $window = self::windowUnits($piecesPerRow, $start, $effectiveHeight);

        // Selection spans paint reverse-video per row; rows with
        // neither the caret nor a span keep the exact pre-clipboard render
        // path. Unfocused renders paint no caret piece and query no span.
        $rows = $this->renderUnits($window, $piecesPerRow);

        // End-of-buffer filler — vim-style `~` rows when the buffer
        // doesn't fill the configured height. Counted in VISUAL rows, so a
        // wrapped line eats filler rather than overflowing the pane. Skipped in
        // dynamic mode since the effective height matches the content.
        if ($effectiveHeight > 0 && !$this->dynamic) {
            $fillerRow = count($this->lines);
            for ($i = count($rows); $i < $effectiveHeight; $i++) {
                $body   = $this->endOfBufferCharacter;
                $rows[] = $this->rowPrefix($fillerRow++, $body) . $body;
            }
        }

        // (M8): buffer rows can carry pasted control bytes; the render
        // output is sanitised at this single display choke. Our own styling
        // is true SGR and survives; the buffer keeps its bytes verbatim.
        return RenderSafe::clean(implode("\n", $rows));
    }

    /**
     * Paint the windowed VISUAL rows. The caret / selection span rides the
     * piece that owns it, the per-row gutter + prompt prefixes a buffer row's
     * leading piece, and an equal-width indent prefixes each continuation
     * piece so wrapped columns stay aligned under the text they belong to.
     *
     * A unit whose leading piece sits above the window still paints piece 0
     * (without emitting it) because that prefix is what the continuation rows
     * it does emit indent by.
     *
     * With `$width <= 0` every buffer row collapses to a single piece and the
     * emitted rows are byte-for-byte what the legacy unwrapped render produced.
     *
     * @param list<array{row: int, from: int, to: int}> $units windowed visual rows
     * @param list<list<array{text: string, startCol: int, endCol: int}>> $piecesPerRow
     * @return list<string>
     */
    private function renderUnits(array $units, array $piecesPerRow): array
    {
        $out = [];
        foreach ($units as $unit) {
            $bufferRow = $unit['row'];
            $pieces    = $piecesPerRow[$bufferRow];
            $span      = $this->focused ? $this->selectionSpanOn($bufferRow) : null;
            $caretIdx  = $this->focused && $bufferRow === $this->row
                ? self::caretPieceIndex($pieces, $this->col)
                : -1;
            $padWidth  = 0;
            for ($j = 0; $j <= $unit['to']; $j++) {
                $text = $pieces[$j]['text'];
                $base = $pieces[$j]['startCol'];
                $body = match (true) {
                    $j === $caretIdx && $span !== null => $this->renderCursorAndSpan($text, $span, $base),
                    $j === $caretIdx                   => $this->renderCursorLine($text, $base),
                    $span !== null                     => $this->paintSpan($text, $span, $base),
                    default                            => $text,
                };
                if ($j === 0) {
                    $prefix   = $this->rowPrefix($bufferRow, $body);
                    $padWidth = Width::string($prefix);
                    if ($unit['from'] === 0) {
                        $out[] = $prefix . $body;
                    }
                    continue;
                }
                if ($j >= $unit['from']) {
                    $out[] = ($padWidth > 0 ? str_repeat(' ', $padWidth) : '') . $body;
                }
            }
        }
        return $out;
    }

    /**
     * Soft-wrap the whole buffer into the visual model: one entry per buffer
     * row, holding the {@see wrapSegments()} pieces that row paints as. Read
     * in order, the pieces ARE the screen — visual row `n` is the nth piece of
     * the flattened list — which is what lets the window, the filler rows and
     * the pan clamp all speak the same unit.
     *
     * @param list<string> $lines
     * @return list<list<array{text: string, startCol: int, endCol: int}>>
     */
    private static function wrapAll(array $lines, int $width): array
    {
        return array_map(
            static fn (string $line): array => self::wrapSegments($line, $width),
            $lines,
        );
    }

    /**
     * Visual rows the flattened model paints.
     *
     * @param list<list<array{text: string, startCol: int, endCol: int}>> $piecesPerRow
     */
    private static function countVisualRows(array $piecesPerRow): int
    {
        $rows = 0;
        foreach ($piecesPerRow as $pieces) {
            $rows += count($pieces);
        }
        return $rows;
    }

    /**
     * Total VISUAL rows the buffer paints at `$width` — the height budget's
     * denominator and the bound the pan clamp stops at. `$width <= 0` is the
     * unbounded fast path: no wrap, so one buffer line is one visual row.
     *
     * @param list<string> $lines
     */
    private static function visualRowCount(array $lines, int $width): int
    {
        if ($width <= 0) {
            return count($lines);
        }
        $rows = 0;
        foreach ($lines as $line) {
            $rows += count(self::wrapSegments($line, $width));
        }
        return $rows;
    }

    /**
     * Visual geometry of a snapshot: `[total visual rows, caret's visual row]`,
     * both in the unit the window is measured in, from one walk of the buffer.
     * `$width <= 0` takes the unbounded fast path — the visual model is the
     * line list itself, so the caret's row is its own buffer row.
     *
     * @param list<string> $lines
     * @return array{0: int, 1: int}
     */
    private static function visualGeometry(array $lines, int $width, int $row, int $col): array
    {
        if ($width <= 0) {
            return [count($lines), $row];
        }
        $total     = 0;
        $caret     = 0;
        $caretSeen = false;
        foreach ($lines as $i => $line) {
            $pieces = self::wrapSegments($line, $width);
            if ($i === $row) {
                $caret     = $total + self::caretPieceIndex($pieces, $col);
                $caretSeen = true;
            }
            $total += count($pieces);
        }
        if (!$caretSeen) {
            // A caret row past the end of a shrunk buffer rides the last
            // painted row rather than stranding the window above the content.
            $caret = max(0, $total - 1);
        }
        return [$total, $caret];
    }

    /**
     * The buffer rows the visual window `[start, start + $height)` touches,
     * each paired with the inclusive piece range of it that survives. A row the
     * window cuts in half comes back with `from > 0`, which is what tells the
     * renderer to indent its continuation pieces. `$height <= 0` is unbounded:
     * every row, whole.
     *
     * @param list<list<array{text: string, startCol: int, endCol: int}>> $piecesPerRow
     * @return list<array{row: int, from: int, to: int}>
     */
    private static function windowUnits(array $piecesPerRow, int $start, int $height): array
    {
        $last   = $height > 0 ? $start + $height - 1 : PHP_INT_MAX;
        $units  = [];
        $visual = 0;
        foreach ($piecesPerRow as $row => $pieces) {
            $first  = $visual;
            $visual += count($pieces);
            if ($first > $last) {
                break;
            }
            if ($visual - 1 < $start) {
                continue;
            }
            $units[] = [
                'row'  => $row,
                'from' => max(0, $start - $first),
                'to'   => min(count($pieces) - 1, $last - $first),
            ];
        }
        return $units;
    }

    /**
     * Soft-wrap one buffer line into display pieces no wider than `$width`
     * cells, preserving every codepoint (this is an editor, so the wrap never
     * drops or reflows characters the way {@see Width::wrap()} would). Each
     * piece records the codepoint range `[startCol, endCol)` it carries so the
     * caret and selection spans — both buffer-absolute codepoint offsets —
     * resolve to the right visual row and column.
     *
     * A `$width` of `0` (or less) means unbounded: the whole line is one piece.
     * When a single grapheme is wider than the full width, it still gets its
     * own piece so the walk always advances; an over-wide row beats a hang.
     *
     * @return list<array{text: string, startCol: int, endCol: int}>
     */
    private static function wrapSegments(string $line, int $width): array
    {
        $lineLen = mb_strlen($line, 'UTF-8');
        if ($width <= 0 || $lineLen === 0) {
            return [['text' => $line, 'startCol' => 0, 'endCol' => $lineLen]];
        }

        $pieces   = [];
        $consumed = 0;
        while ($consumed < $lineLen) {
            $rest    = mb_substr($line, $consumed, null, 'UTF-8');
            $segment = Width::truncate($rest, $width);
            if ($segment === '') {
                // Over-wide: hand the glyph its own piece. One CODEPOINT
                // here would cut a multi-codepoint cluster across two visual
                // rows, and a piece edge is exactly where the paint helpers
                // are allowed to open an SGR run.
                $segment = Width::nextCluster($rest, 0);
            }
            $segLen   = mb_strlen($segment, 'UTF-8');
            $pieces[] = [
                'text'     => $segment,
                'startCol' => $consumed,
                'endCol'   => $consumed + $segLen,
            ];
            $consumed += $segLen;
        }
        return $pieces;
    }

    /**
     * Which wrapped piece of a line owns a caret parked at codepoint `$col`.
     * The caret sits before the piece whose codepoint range contains `$col`; a
     * caret parked at end-of-line rides the last piece.
     *
     * @param non-empty-list<array{text: string, startCol: int, endCol: int}> $pieces
     */
    private static function caretPieceIndex(array $pieces, int $col): int
    {
        foreach ($pieces as $j => $piece) {
            if ($col < $piece['endCol']) {
                return $j;
            }
        }
        return count($pieces) - 1;
    }

    /**
     * Gutter + prompt prefix for one visual row, computed from the already
     * rendered body so a dynamic prompt sees the same string the legacy render
     * handed it. Returns '' when the row carries neither a number nor a prompt.
     */
    private function rowPrefix(int $row, string $rendered): string
    {
        if (!$this->showLineNumbers && $this->prompt === '' && $this->promptFunc === null) {
            return '';
        }
        $totalLines = count($this->lines);
        $gutter     = '';
        if ($this->showLineNumbers) {
            $gutterWidth = max(2, strlen((string) $totalLines) + 1);
            $isFiller    = $rendered === $this->endOfBufferCharacter && $row >= $totalLines;
            $label       = $isFiller ? '' : (string) ($row + 1);
            $gutter      = str_pad($label, $gutterWidth, ' ', STR_PAD_LEFT) . ' ';
        }
        $prompt = $this->promptFunc !== null
            ? ($this->promptFunc)($row, $rendered)
            : $this->prompt;
        return $gutter . $prompt;
    }

    /**
     * Apply line-number gutter + prompt to each visible line. `$startRow`
     * is the offset of the first row in `$lines` within the full buffer
     * (0-based) so line numbers stay correct under scroll.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private function prefixWithGutter(array $lines, int $startRow): array
    {
        if (!$this->showLineNumbers && $this->prompt === '' && $this->promptFunc === null) {
            return $lines;
        }
        $totalLines = count($this->lines);
        $gutterWidth = $this->showLineNumbers ? max(2, strlen((string) $totalLines) + 1) : 0;
        $out = [];
        foreach ($lines as $i => $line) {
            $row = $startRow + $i;
            $gutter = '';
            if ($this->showLineNumbers) {
                $isFiller = $line === $this->endOfBufferCharacter && $row >= $totalLines;
                $label = $isFiller ? '' : (string) ($row + 1);
                $gutter = str_pad($label, $gutterWidth, ' ', STR_PAD_LEFT) . ' ';
            }
            $prompt = $this->promptFunc !== null
                ? ($this->promptFunc)($row, $line)
                : $this->prompt;
            $out[] = $gutter . $prompt . $line;
        }
        return $out;
    }

    // ---- focus + setters --------------------------------------------

    /**
     * @return array{0:self, 1:?\Closure}
     */
    public function focus(): array
    {
        [$cursor, $cmd] = $this->cursor->focus();
        return [$this->mutate(cursor: $cursor, focused: true), $cmd];
    }

    /** Release focus; companion to { focus()}. Resets the vim mode to normal (TextInput's twin). */
    public function blur(): self
    {
        return $this->mutate(cursor: $this->cursor->blur(), focused: false, vimState: VimState::Normal);
    }

    /**
     * Retune the visual caret of this buffer — the multi-line twin of
     * {@see \SugarCraft\Forms\TextInput\TextInput::withCursorMode()}.
     *
     * Pass a {@see Mode} to change how the cursor it already holds paints (the
     * blink lineage is carried, so an in-flight {@see BlinkMsg} is refused by
     * the new mode rather than landing on a stranger), or a whole {@see Cursor}
     * to adopt a pre-configured one (its `char` is inert — the buffer repaints
     * that cell from the character under the caret on every frame). {@see Mode::Static} paints a steady
     * reverse-video block and arms no blink Cmd, {@see Mode::Hidden} paints no
     * caret, and {@see Mode::Blink} — the value {@see self::new()} builds —
     * stays the byte-identical default. This is the reduced-motion door; the
     * lib never reads `REDUCE_MOTION` itself (README § Themes & accessibility).
     *
     * The Mode arm mirrors charmbracelet/bubbles `cursor.Model.SetMode`, which
     * upstream exposes on the cursor model itself; here the cursor is private
     * field state, so the door sits on the widget.
     */
    public function withCursorMode(Cursor|Mode $mode): self
    {
        return $this->mutate(cursor: $mode instanceof Mode ? $this->cursor->setMode($mode) : $mode);
    }

    public function setValue(string $v): self
    {
        $lines = $v === '' ? [''] : explode("\n", $v);
        if ($this->charLimit > 0) {
            // Same accounting as totalLength() and the insert paths: each
            // line break costs one unit of budget, so a setValue() buffer
            // never measures longer than the cap the editor enforces.
            $remaining = $this->charLimit;
            $clamped   = [];
            foreach ($lines as $i => $line) {
                if ($i > 0) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $remaining--;
                }
                $len = mb_strlen($line, 'UTF-8');
                if ($len <= $remaining) {
                    $clamped[]  = $line;
                    $remaining -= $len;
                    continue;
                }
                $clamped[] = mb_substr($line, 0, $remaining, 'UTF-8');
                $remaining = 0;
                break;
            }
            $lines = $clamped === [] ? [''] : $clamped;
        }
        $lastRow = count($lines) - 1;
        return $this->mutate(
            lines: $lines,
            row: $lastRow,
            col: mb_strlen($lines[$lastRow], 'UTF-8'),
            anchorRow: null,
            anchorCol: null,
            anchorSet: true,
        );
    }

    public function value(): string
    {
        return implode("\n", $this->lines);
    }

    public function reset(): self
    {
        return $this->mutate(
            lines: [''], row: 0, col: 0, rowOffset: 0,
            anchorRow: null, anchorCol: null, anchorSet: true,
        );
    }

    public function withPlaceholder(string $p): self { return $this->mutate(placeholder: $p); }
    public function withCharLimit(int $n): self      { return $this->mutate(charLimit: max(0, $n)); }
    public function withWidth(int $w): self          { return $this->mutate(width: max(0, $w)); }
    public function withHeight(int $h): self         { return $this->mutate(height: max(0, $h)); }
    public function withMaxWidth(int $w): self       { return $this->mutate(maxWidth: max(0, $w)); }
    public function withMaxHeight(int $h): self      { return $this->mutate(maxHeight: max(0, $h)); }

    /**
     * Toggle dynamic-height mode. When on, {@see view()} renders only
     * as many rows as the content has, capped at {@see $maxHeight} (0
     * means uncapped). When off (default), `$height` is the fixed row
     * count and short content gets padded with end-of-buffer glyphs.
     *
     * Mirrors charmbracelet/bubbles.`WithDynamicHeight` (#910).
     */
    public function withDynamic(bool $on = true): self
    {
        return $this->mutate(dynamic: $on);
    }

    /** Short alias for {@see withDynamic()}. */
    public function dynamic(bool $on = true): self { return $this->withDynamic($on); }

    /**
     * Filename suffix used when Ctrl+O opens the buffer in the user's
     * external `$EDITOR`. Pass with the leading dot (`'.md'`) or
     * without (`'md'`); both are accepted. Empty string skips the
     * suffix entirely. Mirrors the editor-example pattern in
     * charmbracelet/bubbles textarea.
     *
     * @throws \InvalidArgumentException when the suffix is not a single
     * safe filename extension — after the optional leading dot
     * it must match /^[A-Za-z0-9_-]{1,16}$/. The suffix is
     * concatenated into the rename target of {@see openInEditor()},
     * and apps that feed this knob from user-editable settings
     * must not be able to turn it into a traversal-write path
     *.
     */
    public function withEditorExtension(string $ext): self
    {
        if (!self::isSafeEditorExtension($ext)) {
            throw new \InvalidArgumentException(
                "editor extension '{$ext}' is not a safe filename suffix: after an optional leading dot it must match [A-Za-z0-9_-]{1,16}"
            );
        }

        return $this->mutate(editorExtension: $ext);
    }

    /**
     * Whitelist for {@see withEditorExtension()}: an optional leading dot
     * plus a 1-16 byte ASCII word-ish suffix — no separators, no dots, so
     * the value can never redirect the {@see openInEditor()} rename out of
     * the temp directory.
     */
    private static function isSafeEditorExtension(string $ext): bool
    {
        // '' (and a bare '.') means "no suffix" — openInEditor skips the
        // rename for those already; anything else must be one word-ish run.
        return $ext === '' || $ext === '.' || \preg_match('/\A\.?[A-Za-z0-9_-]{1,16}\z/', $ext) === 1;
    }

    /** Short alias for {@see withEditorExtension()}. */
    public function editorExtension(string $ext): self
    {
        return $this->withEditorExtension($ext);
    }

    /**
     * Number of VISUAL rows {@see view()} renders given the current mode. In
     * static mode (`dynamic=false`) returns `$height`; in dynamic mode returns
     * `min(maxHeight ?: ∞, max(1, visual row count))` — at least one row, at
     * most maxHeight if set, otherwise the rows the wrapped content paints.
     * The dynamic figure counts painted rows, not buffer lines, so it is what
     * a host pane has to fit.
     */
    public function effectiveHeight(): int
    {
        return self::resolveHeight(
            $this->dynamic,
            $this->height,
            $this->maxHeight,
            self::visualRowCount($this->lines, $this->width),
        );
    }

    /** Pure form of {@see effectiveHeight()} so mutate() can resolve it for the NEXT snapshot. */
    private static function resolveHeight(bool $dynamic, int $height, int $maxHeight, int $visualRows): int
    {
        if (!$dynamic) {
            return $height;
        }
        $contentRows = max(1, $visualRows);
        if ($maxHeight > 0) {
            return min($maxHeight, $contentRows);
        }
        return $contentRows;
    }

    /**
     * Scroll offset that keeps the caret's VISUAL row inside the rendered window.
     *
     * Resolved on EVERY snapshot (from {@see mutate()}) rather than at
     * selected call sites: arrows, Enter, Backspace line-merges, paste,
     * setValue(), page moves and a height change all move the caret or the
     * window, and missing one strands the cursor off-screen. Same pan math
     * as ItemList/FilePicker ({@see ViewportPan}), plus a clamp so the window
     * never scrolls past the last painted row (deleting lines pulls it back).
     * Every argument is in VISUAL rows — the row the caret paints on, the
     * first painted row, the budget and the buffer total — so a soft-wrapped
     * line pans like the rows it takes rather than like its one buffer line.
     * An unbounded window (height 0) renders every row, so its offset is 0.
     */
    private static function panOffset(int $row, int $offset, int $height, int $visualRows): int
    {
        if ($height <= 0) {
            return 0;
        }
        $offset = ViewportPan::offsetFor($row, $offset, $height);
        return min($offset, max(0, $visualRows - $height));
    }

    /** Show 1-based line numbers in a left gutter. Default off. */
    public function withShowLineNumbers(bool $on = true): self
    {
        return $this->mutate(showLineNumbers: $on);
    }

    /**
     * @deprecated Use the with-spelling {@see self::withShowLineNumbers()}
     * (accessor completion 2026-11-13).
     * REMOVED-IN: 2.0.0
     */
    public function showLineNumbers(bool $on = true): self { return $this->withShowLineNumbers($on); }

    /**
     * Character drawn for empty rows beyond the last line of content
     * (the "end of buffer" filler vim shows). Defaults to `~`.
     */
    public function withEndOfBufferCharacter(string $c): self
    {
        return $this->mutate(endOfBufferCharacter: $c);
    }

    /** Static prefix prepended to every line. Mirrors charmbracelet/bubbles.`Prompt`. */
    public function withPrompt(string $p): self
    {
        return $this->mutate(prompt: $p);
    }

    /**
     * Dynamic prompt: closure `fn(int $rowIndex, string $line): string`.
     * Called once per visible row to compute the line prefix. When set,
     * wins over the static {@see withPrompt()} prefix. Pass null to
     * clear and revert to the static prompt. Mirrors charmbracelet/bubbles.
     * `SetPromptFunc` (with the row-index argument also exposed so
     * callers can render `> ` on the active row, ` ` elsewhere).
     */
    public function setPromptFunc(?\Closure $fn): self
    {
        return $this->mutate(promptFunc: $fn, promptFuncSet: true);
    }

    /**
     * Set a validator. Receives the joined value, returns an error
     * message or null. Re-runs after every edit; result is exposed via
     * {@see err()}.
     *
     * @param ?\Closure(string): ?string $fn pass null to clear
     */
    public function withValidator(?\Closure $fn): self
    {
        return $this->mutate(
            validate: $fn,
            validateSet: true,
            err: $fn !== null ? $fn($this->value()) : null,
            errSet: true,
        );
    }

    // Short-form aliases.
    public function placeholder(string $p): self  { return $this->withPlaceholder($p); }
    public function charLimit(int $n): self       { return $this->withCharLimit($n); }
    public function width(int $w): self           { return $this->withWidth($w); }
    public function height(int $h): self          { return $this->withHeight($h); }
    public function maxWidth(int $w): self        { return $this->withMaxWidth($w); }
    public function maxHeight(int $h): self       { return $this->withMaxHeight($h); }
    public function prompt(string $p): self       { return $this->withPrompt($p); }
    public function validator(?\Closure $fn): self { return $this->withValidator($fn); }

    /** Latest validator error, or null when the buffer passes. */
    public function error(): ?string { return $this->err; }

    /**
     * @deprecated Use the {@see self::error()} reader (accessor-law
     * Completion, 2026-11-13;).
     * REMOVED-IN: 2.0.0
     */
    public function err(): ?string { return $this->error(); }

    /** Move the cursor to (`$row`, `$col`); both clamp to range. */
    public function setCursor(int $row, int $col): self
    {
        return $this->moveCursor($row, $col);
    }

    /** Clamp the cursor's column on the current row. */
    public function setCursorColumn(int $col): self
    {
        return $this->moveCursor($this->row, $col);
    }

    // ---- selection + clipboard ----------------------------

    /**
     * Anchor a selection at (`$row`, `$col`); both clamp into the live
     * buffer. The ACTIVE end follows the caret from now on, so a caller
     * implementing shift-selection calls this on press, then lets arrows
     * move the caret. Re-anchoring at the caret position clears the
     * selection (empty span).
     */
    public function withSelect(int $row, int $col): self
    {
        $row = max(0, min(count($this->lines) - 1, $row));
        return $this->mutate(
            anchorRow: $row,
            anchorCol: max(0, min($this->lineLen($row), $col)),
            anchorSet: true,
        );
    }

    /** Drop the selection anchor; the caret itself is untouched. Idempotent. */
    public function clearSelection(): self
    {
        if ($this->anchorRow === null) {
            return $this;
        }
        return $this->mutate(anchorRow: null, anchorCol: null, anchorSet: true);
    }

    /** True when anchor and caret delimit a non-empty span. */
    public function hasSelection(): bool
    {
        return $this->normalizedSelection() !== null;
    }

    /**
     * The selected text, lines joined with `"\n"`; `''` when there is no
     * selection. Anchor/caret order is normalised — a backwards drag
     * (anchor below the caret) selects the same span as a forwards one.
     */
    public function selectedText(): string
    {
        $span = $this->normalizedSelection();
        if ($span === null) {
            return '';
        }
        [$r0, $c0, $r1, $c1] = $span;
        if ($r0 === $r1) {
            return mb_substr($this->lines[$r0], $c0, $c1 - $c0, 'UTF-8');
        }
        $parts = [mb_substr($this->lines[$r0], $c0, null, 'UTF-8')];
        for ($r = $r0 + 1; $r < $r1; $r++) {
            $parts[] = $this->lines[$r];
        }
        $parts[] = mb_substr($this->lines[$r1], 0, $c1, 'UTF-8');
        return implode("\n", $parts);
    }

    /**
     * Move cursor up one row, preserving column where possible.
     * Mirrors charmbracelet/bubbles.`CursorUp`. Clamps at the first row.
     */
    public function cursorUp(): self
    {
        if ($this->row === 0) {
            return $this;
        }
        return $this->moveCursor($this->row - 1, $this->col);
    }

    /**
     * Move cursor down one row, preserving column where possible.
     * Mirrors charmbracelet/bubbles.`CursorDown`. Clamps at the last row.
     */
    public function cursorDown(): self
    {
        if ($this->row >= count($this->lines) - 1) {
            return $this;
        }
        return $this->moveCursor($this->row + 1, $this->col);
    }

    /**
     * Jump to (0, 0). Mirrors charmbracelet/bubbles.`MoveToBegin`.
     */
    public function moveToBegin(): self
    {
        return $this->moveCursor(0, 0);
    }

    /**
     * Jump to the last row, end of last line. Mirrors charmbracelet/bubbles.`MoveToEnd`.
     */
    public function moveToEnd(): self
    {
        $lastRow = count($this->lines) - 1;
        return $this->moveCursor($lastRow, $this->lineLen($lastRow));
    }

    /**
     * Move cursor up by the configured display height (one viewport).
     * Mirrors charmbracelet/bubbles.`PageUp`. Falls back to a single row when height
     * is unset (`height = 0`).
     */
    public function pageUp(): self
    {
        $delta = $this->height > 0 ? $this->height : 1;
        return $this->moveCursor(max(0, $this->row - $delta), $this->col);
    }

    /**
     * Move cursor down by the configured display height. Mirrors
     * charmbracelet/bubbles `PageDown`.
     */
    public function pageDown(): self
    {
        $delta = $this->height > 0 ? $this->height : 1;
        $lastRow = count($this->lines) - 1;
        return $this->moveCursor(min($lastRow, $this->row + $delta), $this->col);
    }

    /**
     * Insert a single rune (one or more bytes — multibyte safe) at the
     * cursor. Mirrors charmbracelet/bubbles.`InsertRune`.
     */
    public function insertRune(string $rune): self
    {
        if ($rune === '' || str_contains($rune, "\n")) {
            return $this->insertString($rune);
        }
        return $this->insert($rune);
    }

    /**
     * Return the word containing the cursor — a maximal run of
     * non-whitespace characters that the cursor sits in or adjacent
     * to. Mirrors charmbracelet/bubbles.`Word`. Returns the empty string when the
     * cursor is on whitespace.
     */
    public function word(): string
    {
        $line = $this->lines[$this->row] ?? '';
        $len  = mb_strlen($line, 'UTF-8');
        if ($len === 0) {
            return '';
        }
        $col = max(0, min($len, $this->col));
        // If the cursor is at the very end, look at the previous char.
        $probeAt = $col >= $len ? $len - 1 : $col;
        $charAt  = mb_substr($line, $probeAt, 1, 'UTF-8');
        if ($charAt === '' || ctype_space($charAt)) {
            return '';
        }

        // Walk left to the start of the word.
        $start = $probeAt;
        while ($start > 0) {
            $c = mb_substr($line, $start - 1, 1, 'UTF-8');
            if (ctype_space($c)) break;
            $start--;
        }
        // Walk right to the end of the word.
        $end = $probeAt;
        while ($end < $len - 1) {
            $c = mb_substr($line, $end + 1, 1, 'UTF-8');
            if (ctype_space($c)) break;
            $end++;
        }
        return mb_substr($line, $start, $end - $start + 1, 'UTF-8');
    }

    /**
     * Insert a string at the cursor; embedded newlines split lines.
     * Mirrors charmbracelet/bubbles.`InsertString` / `InsertRune`.
     *
     * `\r\n` and a lone `\r` are line breaks too — Bubbles' runeutil
     * sanitizer (`ReplaceNewlines`) makes the same substitution. Bracketed
     * paste is where they come from: terminals (and tmux's `paste-buffer`)
     * send a pasted newline as CR, and a CR left inside a line reaches the
     * terminal on the next paint as a carriage return, so the rest of the
     * row is drawn from column 0 — over whatever sits left of the box.
     */
    public function insertString(string $text): self
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $next = $this;
        $first = true;
        foreach (explode("\n", $text) as $segment) {
            if (!$first) {
                $next = $next->insertNewline();
            }
            if ($segment !== '') {
                $next = $next->insert($segment);
            }
            $first = false;
        }
        return $next;
    }

    /** Pixel/cell width of the current line up to the cursor. */
    public function lineInfo(): array
    {
        return [
            'row'        => $this->row,
            'col'        => $this->col,
            'lineWidth'  => $this->lineLen($this->row),
            'totalLines' => count($this->lines),
            'totalChars' => $this->totalLength(),
        ];
    }

    public function lineCount(): int { return count($this->lines); }

    // ---- public read-only accessors ---------------------------------

    /** Mirrors charmbracelet/bubbles.`Focused()` — true when the area accepts input. */
    public function focused(): bool { return $this->focused; }

    /** Read-only access to the embedded {@see Cursor}. */
    public function cursor(): Cursor { return $this->cursor; }

    /** Currently-active line (0-based). Mirrors charmbracelet/bubbles.`Line()`. */
    public function line(): int { return $this->row; }

    /** Cursor column on {@see line()} (0-based, codepoint count). Mirrors charmbracelet/bubbles.`Column()`. */
    public function column(): int { return $this->col; }

    /**
     * Cursor column measured in DISPLAY CELLS rather than codepoints — the
     * x-offset the caret paints at once wide characters (CJK, emoji) and
     * zero-width marks are accounted for. `column()` stays the codepoint
     * offset the flat draft-index math (and candy-code's seekInput) relies
     * on; this is the presentation-side companion, wrapping aside (each
     * visual row restarts at 0 — add {@see wrapSegments()} offsets to locate
     * the caret inside a soft-wrapped line).
     */
    public function visualColumn(): int
    {
        $line = $this->lines[$this->row] ?? '';
        return Width::string(mb_substr($line, 0, $this->col, 'UTF-8'));
    }

    /**
     * NOTE (accessor era, 2026-10-24): this getWidth() read cannot lose its
     * get* prefix — the bare width() slot is a live fluent setter defined
     * above, and PHP admits one method per name. Treated as the documented
     * legal exception (sugar-style precedent); owner-pending and rostered in
     * tests/AccessorDeprecationTest.php until a vocabulary ruling lands.
     * Configured visible width in cells (0 = unbounded).
     */
    public function getWidth(): int { return $this->width; }

    /**
     * NOTE (accessor era, 2026-10-24): this getHeight() read cannot lose its
     * get* prefix — the bare height() slot is a live fluent setter defined
     * above, and PHP admits one method per name. Treated as the documented
     * legal exception (sugar-style precedent); owner-pending and rostered in
     * tests/AccessorDeprecationTest.php until a vocabulary ruling lands.
     * Configured visible height in rows (0 = unbounded).
     */
    public function getHeight(): int { return $this->height; }

    /**
     * Vertical scroll offset — the 0-based index of the topmost visible VISUAL
     * row, which is the row a soft-wrapped line paints as, not the buffer line
     * it is stored as. Follows the caret automatically: every edit/navigation
     * snapshot pans it so the cursor's visual row stays inside the
     * {@see effectiveHeight()} window.
     *
     * @deprecated Use the bare {@see self::rowOffset()} accessor (the house
     * no-get rule); kept for back-compat, delegates identically
     * (accessor era, 2026-10-24). REMOVED-IN: 2.0.0
     */
    public function getRowOffset(): int { return $this->rowOffset(); }

    /**
     * Bare scroll-offset accessor (F4) — first visible row counted in VISUAL
     * rows (see {@see self::getRowOffset()} for the unit law). The get-form on
     * the property violated the house no-get rule; `width`/`height` have no
     * twin here because those bare names are already the setters (1.x
     * aliases) — read them off the public readonly properties instead.
     */
    public function rowOffset(): int { return $this->rowOffset; }

    /**
     * @deprecated Use the with-spelling {@see self::withWidth()} /
     * {@see self::withHeight()} — the set-names promised
     * in-place mutation these return-new clones never
     * performed (accessor-law completion, 2026-11-13;
     * ). REMOVED-IN: 2.0.0
     */
    public function setWidth(int $w): self { return $this->withWidth($w); }

    /**
     * @deprecated Use the with-spelling {@see self::withHeight()}
     * (accessor completion 2026-11-13).
     * REMOVED-IN: 2.0.0
     */
    public function setHeight(int $h): self { return $this->withHeight($h); }

    // ---- editing primitives -----------------------------------------

    private function insert(string $rune): self
    {
        // charLimit is a budget, not a gate: clip a multi-codepoint payload
        // (paste segment, Tab's four spaces) to the room left so the buffer
        // can never be carried past the cap by a single insert.
        if ($this->charLimit > 0) {
            $budget = $this->charLimit - $this->totalLength();
            if ($budget <= 0) {
                return $this;
            }
            if (mb_strlen($rune, 'UTF-8') > $budget) {
                $rune = mb_substr($rune, 0, $budget, 'UTF-8');
            }
        }
        $line   = $this->lines[$this->row];
        $before = mb_substr($line, 0, $this->col, 'UTF-8');
        $after  = mb_substr($line, $this->col, null, 'UTF-8');
        $newLines             = $this->lines;
        $newLines[$this->row] = $before . $rune . $after;
        return $this->mutate(
            lines: $newLines,
            // Advance by whole clusters. The arithmetic offset is already an
            // edge for anything that does not fuse with the text behind it;
            // snapping UP covers the one case that does — a typed base
            // character landing in front of a trailing combining mark now
            // belongs to that mark's cluster, and the caret must clear all of
            // it rather than sit inside the newly fused glyph.
            col: Clusters::snapUp($newLines[$this->row], $this->col + mb_strlen($rune, 'UTF-8')),
        );
    }

    private function insertNewline(): self
    {
        if ($this->charLimit > 0 && $this->totalLength() >= $this->charLimit) {
            return $this;
        }
        $line   = $this->lines[$this->row];
        $before = mb_substr($line, 0, $this->col, 'UTF-8');
        $after  = mb_substr($line, $this->col, null, 'UTF-8');

        $newLines = $this->lines;
        array_splice($newLines, $this->row, 1, [$before, $after]);

        return $this->mutate(lines: $newLines, row: $this->row + 1, col: 0);
    }

    private function backspace(): self
    {
        if ($this->col > 0) {
            $line = $this->lines[$this->row];
            // Whole cluster, never one codepoint of it: cutting a base
            // character out from under its combining mark leaves an orphan
            // mark that fuses onto whatever is typed next.
            [$cut, $end] = Clusters::backwardSpan($line, $this->col);
            $newLines             = $this->lines;
            $newLines[$this->row] = mb_substr($line, 0, $cut, 'UTF-8')
                . mb_substr($line, $end, null, 'UTF-8');
            return $this->mutate(lines: $newLines, col: Clusters::snapUp($newLines[$this->row], $cut));
        }
        if ($this->row === 0) {
            return $this;
        }
        // Merge with previous line.
        $prev   = $this->lines[$this->row - 1];
        $newCol = mb_strlen($prev, 'UTF-8');
        $merged = $prev . $this->lines[$this->row];
        $newLines = $this->lines;
        $newLines[$this->row - 1] = $merged;
        array_splice($newLines, $this->row, 1);
        // Snapped UP for insert()'s reason: a removal can fuse the text on its
        // two sides into one glyph, and the caret must clear all of it.
        return $this->mutate(lines: $newLines, row: $this->row - 1, col: Clusters::snapUp($merged, $newCol));
    }

    private function deleteForward(): self
    {
        $line = $this->lines[$this->row];
        $len  = mb_strlen($line, 'UTF-8');
        if ($this->col < $len) {
            $span = Clusters::forwardSpan($line, $this->col);
            if ($span === null) {
                return $this;
            }
            [$cut, $end] = $span;
            $newLines             = $this->lines;
            $newLines[$this->row] = mb_substr($line, 0, $cut, 'UTF-8')
                . mb_substr($line, $end, null, 'UTF-8');
            return $this->mutate(lines: $newLines, col: Clusters::snapUp($newLines[$this->row], $cut));
        }
        if ($this->row >= count($this->lines) - 1) {
            return $this;
        }
        // Merge next line into this one.
        $merged = $line . $this->lines[$this->row + 1];
        $newLines = $this->lines;
        $newLines[$this->row] = $merged;
        array_splice($newLines, $this->row + 1, 1);
        return $this->mutate(lines: $newLines, col: Clusters::snapUp($merged, $this->col));
    }

    private function deleteToLineStart(): self
    {
        $line   = $this->lines[$this->row];
        $after  = mb_substr($line, $this->col, null, 'UTF-8');
        $newLines = $this->lines;
        $newLines[$this->row] = $after;
        return $this->mutate(lines: $newLines, col: 0);
    }

    private function deleteToLineEnd(): self
    {
        $line   = $this->lines[$this->row];
        $before = mb_substr($line, 0, $this->col, 'UTF-8');
        $newLines = $this->lines;
        $newLines[$this->row] = $before;
        return $this->mutate(lines: $newLines);
    }

    /**
     * Anchor/caret pair normalised to `[startRow, startCol, endRow, endCol]`
     * (lexicographic order, so a backwards selection is identical to the
     * forwards one), or null when empty. Ends clamp against the LIVE buffer:
     * a dangling anchor left by an external shrink can only ever collapse
     * the span, never index a missing line (fail-soft total function).
     *
     * @return ?array{0:int, 1:int, 2:int, 3:int}
     */
    private function normalizedSelection(): ?array
    {
        if ($this->anchorRow === null || $this->anchorCol === null) {
            return null;
        }
        $lastRow = count($this->lines) - 1;
        $ar = max(0, min($lastRow, $this->anchorRow));
        $ac = max(0, min($this->lineLen($ar), $this->anchorCol));
        $br = max(0, min($lastRow, $this->row));
        $bc = max(0, min($this->lineLen($br), $this->col));
        if ($ar === $br && $ac === $bc) {
            return null;
        }
        if ($ar < $br || ($ar === $br && $ac < $bc)) {
            [$r0, $c0, $r1, $c1] = [$ar, $ac, $br, $bc];
        } else {
            [$r0, $c0, $r1, $c1] = [$br, $bc, $ar, $ac];
        }
        // Quantize the ORDERED pair to cluster edges — start DOWN, end UP —
        // so a span that touches any part of a glyph covers all of it and the
        // reverse run always begins and ends on a cell boundary (the caret
        // itself is already on one; a host-anchored selection is not). The
        // emptiness test above deliberately reads the RAW pair, so a caret
        // parked on its own anchor never grows into a one-cluster selection.
        $c0 = Clusters::snapDown($this->lines[$r0], $c0);
        $c1 = Clusters::snapUp($this->lines[$r1], $c1);
        return [$r0, $c0, $r1, $c1];
    }

    /**
     * The half-open cell window `[start, end)` this selection covers ON
     * `$row` (codepoint indices), or null when the row holds no cells —
     * fully-selected middle rows report `[0, lineLen)`, an empty middle row
     * reports null (nothing to paint, the newline between rows is implicit).
     *
     * @return ?array{0:int, 1:int}
     */
    private function selectionSpanOn(int $row): ?array
    {
        $span = $this->normalizedSelection();
        if ($span === null) {
            return null;
        }
        [$r0, $c0, $r1, $c1] = $span;
        if ($row < $r0 || $row > $r1) {
            return null;
        }
        $start = $row === $r0 ? $c0 : 0;
        $end   = $row === $r1 ? $c1 : $this->lineLen($row);
        return $start >= $end ? null : [$start, $end];
    }

    /**
     * Wrap `$text`'s overlap with `$span` in reverse video. `$base` is the
     * cell offset `$text` starts at within its row, so the same painter
     * handles whole rows and the before/after fragments of a caret row.
     *
     * @param array{0:int, 1:int} $span
     */
    private function paintSpan(string $text, array $span, int $base = 0): string
    {
        $len = mb_strlen($text, 'UTF-8');
        $from = max(0, $span[0] - $base);
        $to   = min($len, $span[1] - $base);
        if ($from >= $to) {
            return $text;
        }
        return mb_substr($text, 0, $from, 'UTF-8')
            . Ansi::sgr(Ansi::REVERSE)
            . mb_substr($text, $from, $to - $from, 'UTF-8')
            . Ansi::reset()
            . mb_substr($text, $to, null, 'UTF-8');
    }

    /**
     * Caret row inside a selection: pre/caret/post fragments each painted
     * through {@see paintSpan()}. The cursor cell itself stays delegated to
     * the Cursor primitive (which already paints reverse video, same as
     * renderCursorLine) — a caret sitting on a selected cell lands inside
     * the same bar, so no extra wrap is emitted here. Adjacent runs render
     * as one continuous selection. `$base` is the piece's codepoint offset
     * within the buffer line, so spans stay buffer-absolute across a wrap.
     *
     * @param array{0:int, 1:int} $span
     */
    private function renderCursorAndSpan(string $line, array $span, int $base = 0): string
    {
        $col     = max(0, min(Clusters::length($line), $this->col - $base));
        $cluster = self::caretCluster($line, $col);
        return $this->paintSpan(mb_substr($line, 0, $cluster['cpStart'], 'UTF-8'), $span, $base)
            . $this->cursor->setChar($cluster['text'])->view()
            . $this->paintSpan(
                mb_substr($line, $cluster['cpEnd'], null, 'UTF-8'),
                $span,
                $base + $cluster['cpEnd'],
            );
    }

    /**
     * Delete the selected cells (joining lines across a multi-row span) and
     * park the caret at the span start, or behind the glyph when the removal
     * fuses the text on its two sides into one. No-op when the selection is
     * empty.
     */
    private function deleteSelection(): self
    {
        $span = $this->normalizedSelection();
        if ($span === null) {
            return $this;
        }
        [$r0, $c0, $r1, $c1] = $span;
        $lines = $this->lines;
        if ($r0 === $r1) {
            $lines[$r0] = mb_substr($lines[$r0], 0, $c0, 'UTF-8')
                . mb_substr($lines[$r0], $c1, null, 'UTF-8');
        } else {
            $merged = mb_substr($lines[$r0], 0, $c0, 'UTF-8')
                . mb_substr($lines[$r1], $c1, null, 'UTF-8');
            array_splice($lines, $r0, $r1 - $r0 + 1, [$merged]);
        }
        return $this->mutate(
            lines: $lines,
            row: $r0,
            col: Clusters::snapUp($lines[$r0], $c0),
            anchorRow: null,
            anchorCol: null,
            anchorSet: true,
        );
    }

    /**
     * @return array{0:Model, 1:?\Closure}
     */
    private function copySelection(): array
    {
        $text = $this->selectedText();
        if ($text === '') {
            return [$this, null];
        }
        return [$this, Cmd::setClipboard($text)];
    }

    /**
     * @return array{0:Model, 1:?\Closure}
     */
    private function cutSelection(): array
    {
        $text = $this->selectedText();
        if ($text === '') {
            return [$this, null];
        }
        return [$this->deleteSelection(), Cmd::setClipboard($text)];
    }

    private function moveLeft(): self
    {
        if ($this->col > 0) {
            // One CLUSTER per press: a stop between a base character and its
            // combining mark is a column that no reader can see.
            return $this->mutate(col: Clusters::prevStart($this->lines[$this->row], $this->col));
        }
        if ($this->row > 0) {
            $prevLen = $this->lineLen($this->row - 1);
            return $this->mutate(row: $this->row - 1, col: $prevLen);
        }
        return $this;
    }

    private function moveRight(): self
    {
        $lineLen = $this->lineLen($this->row);
        if ($this->col < $lineLen) {
            return $this->mutate(col: Clusters::nextStart($this->lines[$this->row], $this->col));
        }
        if ($this->row < count($this->lines) - 1) {
            return $this->mutate(row: $this->row + 1, col: 0);
        }
        return $this;
    }

    private function moveCursor(int $row, int $col): self
    {
        $row = max(0, min(count($this->lines) - 1, $row));
        $col = max(0, min($this->lineLen($row), $col));
        // This is the door every jump lands on — arrows across rows, Home/End,
        // Ctrl+A/E, page moves, vim motions, `setCursor()` from a host
        // restoring a draft — so a caller-supplied column is snapped DOWN to
        // the edge of the cluster it fell inside, and no other path has to
        // re-derive the quantization.
        return $this->mutate(row: $row, col: Clusters::snapDown($this->lines[$row], $col));
    }

    private function lineLen(int $row): int
    {
        return mb_strlen($this->lines[$row] ?? '', 'UTF-8');
    }

    private function totalLength(): int
    {
        if ($this->totalLengthMemo !== null) {
            return $this->totalLengthMemo;
        }
        $sum = 0;
        foreach ($this->lines as $l) {
            $sum += mb_strlen($l, 'UTF-8');
        }
        $sum += max(0, count($this->lines) - 1); // newlines
        return $this->totalLengthMemo = $sum;
    }

    /**
     * Build the `Cmd::exec` Cmd that hands the current value to the
     * user's external editor and dispatches a {@see TextAreaEditedMsg}
     * with the result. Returns `null` (no Cmd) when no editor can be
     * discovered or the temp file cannot be created — the keystroke
     * collapses to a no-op so the UI never wedges.
     *
     * Non-zero exit (vim `:cq`, child crash, proc_open failure) does
     * not produce a Msg either; the pre-edit value is preserved.
     */
    private function openInEditor(): ?\Closure
    {
        try {
            $argv = Editor::command();
        } catch (\RuntimeException) {
            return null;
        }

        $tmp = @tempnam(sys_get_temp_dir(), 'sc-textarea-');
        if ($tmp === false) {
            return null;
        }
        // Belt-braces: withEditorExtension refuses unsafe
        // suffixes at the config door, but a TextArea hydrated from an older
        // config could still carry one — rename only down the whitelist, and
        // fall back to the plain suffixless temp path otherwise.
        $ext = ltrim($this->editorExtension, '.');
        if ($ext !== '' && self::isSafeEditorExtension($this->editorExtension)) {
            $renamed = $tmp . '.' . $ext;
            if (@rename($tmp, $renamed)) {
                $tmp = $renamed;
            }
        }
        if (@file_put_contents($tmp, $this->value()) === false) {
            @unlink($tmp);
            return null;
        }

        return Cmd::exec(
            [...$argv, $tmp],
            captureOutput: false,
            onComplete: static function (int $exit, string $out, string $err, ?\Throwable $error) use ($tmp): ?Msg {
                try {
                    if ($exit !== 0 || $error !== null) {
                        return null;
                    }
                    $content = @file_get_contents($tmp);
                    if ($content === false) {
                        return null;
                    }
                    return new TextAreaEditedMsg($content);
                } finally {
                    @unlink($tmp);
                }
            },
        );
    }

    /**
     * The cluster the caret paints on within `$line`, as its text plus the
     * codepoint range it occupies. Past the last cluster the caret rides a
     * virtual single-space cell (an empty-line caret still has to show),
     * whose range is empty so the whole line stays on its left.
     *
     * @return array{text: string, cpStart: int, cpEnd: int}
     */
    private static function caretCluster(string $line, int $col): array
    {
        $span = Clusters::forwardSpan($line, $col);
        if ($span === null) {
            $end = Clusters::length($line);
            return ['text' => ' ', 'cpStart' => $end, 'cpEnd' => $end];
        }
        return [
            'text'    => mb_substr($line, $span[0], $span[1] - $span[0], 'UTF-8'),
            'cpStart' => $span[0],
            'cpEnd'   => $span[1],
        ];
    }

    /**
     * Render one physical line with the cursor CLUSTER spliced in.
     *
     * Cursor::view() paints exactly what setChar handed it, and after
     * sugar-forms-003 what it hands is the WHOLE cluster under the caret,
     * never one codepoint of it: `e` + U+0301 and a five-codepoint ZWJ family
     * each arrive as one string, so the reverse-video bar wraps the glyph and
     * no SGR byte lands inside it (sugar-forms-064). The "renders exactly ONE
     * cell" claim this docblock used to make was false for wide and
     * multi-codepoint glyphs alike.
     *
     * The before/after split around that cluster is inherently the buffer
     * renderer's job — moving it into Cursor would invert the layering
     * (primitive learning about lines). The apparent "manual ANSI" is only
     * line composition; the cell itself already delegates to the cursor
     * primitive. Past the line end the cursor paints a space so an empty-line
     * caret still shows.
     */
    private function renderCursorLine(string $line, int $base = 0): string
    {
        $col     = max(0, min(Clusters::length($line), $this->col - $base));
        $cluster = self::caretCluster($line, $col);
        return mb_substr($line, 0, $cluster['cpStart'], 'UTF-8')
            . $this->cursor->setChar($cluster['text'])->view()
            . mb_substr($line, $cluster['cpEnd'], null, 'UTF-8');
    }

    /**
     * @param list<string>|null $lines
     */
    private function mutate(
        ?array $lines = null,
        ?int $row = null,
        ?int $col = null,
        ?string $placeholder = null,
        ?int $charLimit = null,
        ?int $width = null,
        ?int $height = null,
        ?bool $focused = null,
        ?Cursor $cursor = null,
        ?int $rowOffset = null,
        ?bool $showLineNumbers = null,
        ?int $maxWidth = null,
        ?int $maxHeight = null,
        ?string $endOfBufferCharacter = null,
        ?string $prompt = null,
        ?\Closure $validate = null, bool $validateSet = false,
        ?string $err = null, bool $errSet = false,
        ?\Closure $promptFunc = null, bool $promptFuncSet = false,
        ?bool $dynamic = null,
        ?string $editorExtension = null,
        ?int $anchorRow = null, bool $anchorSet = false,
        ?int $anchorCol = null,
        ?array $keyOverrides = null,
        ?bool $vimMode = null,
        ?VimState $vimState = null,
    ): self {
        $newLines = $lines ?? $this->lines;
        $resolvedValidate = $validateSet ? $validate : $this->validate;
        if (!$errSet) {
            if ($resolvedValidate !== null && $lines !== null) {
                $err = $resolvedValidate(implode("\n", $newLines));
            } else {
                $err = $this->err;
            }
        }
        $newRow     = $row     ?? $this->row;
        $newCol     = $col     ?? $this->col;
        $newWidth   = $width   ?? $this->width;
        $newHeight  = $height  ?? $this->height;
        $newDynamic = $dynamic ?? $this->dynamic;
        $newMaxH    = $maxHeight ?? $this->maxHeight;
        [$totalVisual, $caretVisual] = self::visualGeometry($newLines, $newWidth, $newRow, $newCol);
        $newOffset  = self::panOffset(
            $caretVisual,
            $rowOffset ?? $this->rowOffset,
            self::resolveHeight($newDynamic, $newHeight, $newMaxH, $totalVisual),
            $totalVisual,
        );
        return new self(
            lines:                 $newLines,
            row:                   $newRow,
            col:                   $col                  ?? $this->col,
            placeholder:           $placeholder          ?? $this->placeholder,
            charLimit:             $charLimit            ?? $this->charLimit,
            width:                 $width                ?? $this->width,
            height:                $newHeight,
            focused:               $focused              ?? $this->focused,
            cursor:                $cursor               ?? $this->cursor,
            rowOffset:             $newOffset,
            showLineNumbers:       $showLineNumbers      ?? $this->showLineNumbers,
            maxWidth:              $maxWidth             ?? $this->maxWidth,
            maxHeight:             $newMaxH,
            endOfBufferCharacter:  $endOfBufferCharacter ?? $this->endOfBufferCharacter,
            prompt:                $prompt               ?? $this->prompt,
            validate:              $resolvedValidate,
            err:                   $err,
            promptFunc:            $promptFuncSet        ? $promptFunc : $this->promptFunc,
            dynamic:               $newDynamic,
            editorExtension:       $editorExtension      ?? $this->editorExtension,
            anchorRow:             $anchorSet            ? $anchorRow : $this->anchorRow,
            anchorCol:             $anchorSet           ? $anchorCol : $this->anchorCol,
            keyOverrides:          $keyOverrides        ?? $this->keyOverrides,
            vimMode:               $vimMode             ?? $this->vimMode,
            vimState:              $vimState            ?? $this->vimState,
        );
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}
