<?php

declare(strict_types=1);

namespace SugarCraft\Forms\TextInput;

use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\Forms\Cursor\BlinkMsg;
use SugarCraft\Forms\Cursor\Cursor;
use SugarCraft\Forms\Cursor\Mode;
use SugarCraft\Forms\HasKeyOverrides;
use SugarCraft\Forms\Lang;
use SugarCraft\Forms\Vim\VimAction;
use SugarCraft\Forms\Vim\VimKeyHandler;
use SugarCraft\Forms\Vim\VimState;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Forms\Util\RenderSafe;
use SugarCraft\Forms\Validator\Pattern;
use SugarCraft\Style\Style;

/**
 * Single-line text input.
 *
 * Handles printable insertion, backspace / delete, arrow / Home / End
 * cursor movement, and a few common Emacs-style chord shortcuts (Ctrl+A
 * / Ctrl+E / Ctrl+U / Ctrl+K). Grapheme- and cell-aware — `cursorPos` is
 * a codepoint offset quantized to grapheme-cluster boundaries (ICU
 * segmentation via `Width::nextCluster`): one Left/Right press crosses a
 * whole cluster (base + combining marks, ZWJ families, skin-tone pairs),
 * backspace/delete never orphan a mark, and the `width` scroll window is
 * measured in terminal cells — a 20-wide field shows ten CJK glyphs,
 * not twenty codepoints.
 *
 * The component embeds a {@see Cursor} so its visual cursor blinks via
 * `Cmd::tick`. The parent Model is responsible for deciding what an
 * {@see KeyType::Enter} press means — TextInput simply leaves the value
 * unchanged on Enter.
 *
 * Vim Mode:
 * When enabled via `withVimMode(true)`, the input supports vim-style
 * keybindings in two modes:
 * Normal mode: `h/l` move, `w/b` word navigation, `0/$` line boundaries,
 * `i/a/A/I` enter insert mode, `x` delete character
 * Insert mode: standard editing behavior, Escape returns to normal mode

 * NOTE (2026-11-13): upstream names in this class were re-spelled to canonical grammar from earlier prose and are NOT verified against a pinned charmbracelet checkout; per-symbol verification is gated on a research-lane huh/bubbles reference. Treat them as indicative, not proven. */
final class TextInput implements Model
{

    /** Sentinel: the host redirected echoChar while Mask mode was armed. */
    private const HOST_ECHO = '__sc-forms-host-retargeted__';

    use HasKeyOverrides;

    /**
     * Character count of {@see $value} as measured by mb_strlen (UTF-8
     * codepoints — the same unit cursorPos uses), derived once in the
     * constructor. Sound for the life of the instance:
     * `value` is a promoted readonly property, every mutation path
     * rebuilds through the constructor, and a shallow clone copies value
     * and length together.
     */
    private readonly int $length;

    /**
     * @param list<string> $suggestions full set of completion candidates
     * @param ?\Closure(string): ?string $validate null = valid; non-null = error message
     */
    private function __construct(
        public readonly string $value,
        public readonly int $cursorPos,
        public readonly string $placeholder,
        public readonly Style $placeholderStyle,
        public readonly string $prompt,
        public readonly int $charLimit,
        public readonly int $width,
        public readonly bool $focused,
        public readonly Cursor $cursor,
        public readonly EchoMode $echoMode,
        public readonly string $echoChar,
        public readonly int $offset,
        public readonly array $suggestions = [],
        public readonly bool $showSuggestions = false,
        public readonly int $currentSuggestionIndex = 0,
        public readonly ?\Closure $validate = null,
        public readonly ?string $err = null,
        public readonly ?Styles $styles = null,
        public readonly bool $vimMode = false,
        public readonly bool $vimNormalMode = true,
        public readonly string $prefix = '',
        public readonly string $suffix = '',
        /** @var list<string> Command/input history for up/down arrow navigation */
        public readonly array $history = [],
        /** Current position in history when browsing (-1 = current input) */
        public readonly int $historyIndex = -1,
        /** Maximum number of history entries to keep (0 = unlimited) */
        public readonly int $historyLimit = 0,
        /**
         * The in-progress line captured by the first history Up:
         * navigating back past the newest entry restores it, shell parity.
         * Null = no draft stored for the current browse.
         */
        public readonly ?string $historyDraft = null,
        /** When to run validation. */
        public readonly ValidateOn $validateOn = ValidateOn::None,
        /** Regex pattern; only matching characters are accepted. */
        public readonly string $restrict = '',
        /**
         * 5.4 — canonical parsed key-override map (`'ctrl+u' => action`).
         * Built only through {@see withKeyOverrides()}; empty = pure built-in handling.
         *
         * @var array<string,string>
         */
        public readonly array $keyOverrides = [],
        /**
         * 5.5 — character-class pattern selecting which characters
         * {@see EchoMode::Mask} replaces with `$echoChar` (no delimiters, same
         * convention as {@see $restrict}). Empty outside Mask mode; built only
         * through {@see withMask()} — the compile door runs with the very
         * `/u` flags the renderer uses, so a broken pattern is refused at set
         * time and never reaches displayValue().
         */
        public readonly string $maskPattern = '',
        /**
         * Pre-mask echo character remembered by withMask():
         * clearMask() restores it so a Password mode entered AFTER a mask
         * round-trip still renders the host's own echo char, not the mask's.
         * The sentinel '__sc-forms-host-retargeted__' records that the host
         * redirected echoChar deliberately while masked — clearMask() then
         * leaves the host choice alone. Unset (null) = nothing to restore.
         */
        public readonly ?string $maskPreviousEchoChar = null,
    ) {
        $this->length = mb_strlen($value, 'UTF-8');
    }

    /**
     * Construct a fresh instance with default state.
     *
     * `charLimit` defaults to 4096 to bound the input buffer against a
     * paste-DoS (an unbounded buffer lets a single paste balloon memory).
     * Opt out with `withCharLimit(0)` for genuinely unlimited input —
     * enforcement is gated on `charLimit > 0`, so 0 restores the old
     * unbounded behaviour.
     */
    public static function new(): self
    {
        return new self(
            value: '',
            cursorPos: 0,
            placeholder: '',
            placeholderStyle: Style::new()->faint(),
            prompt: '> ',
            charLimit: 4096,
            width: 0,
            focused: false,
            cursor: Cursor::new(),
            echoMode: EchoMode::Normal,
            echoChar: '*',
            offset: 0,
        );
    }

    /**
     * Bubble-Tea Init — returns the bootstrap Cmd (cursor blink, first tick, etc.) or null.
     *
     * Always null by design: the cursor blink command is produced
     * by {@see focus()}, and {@see Form::init()} hands the runtime exactly
     * that focus-Cmd for the initially focused field. A TextInput therefore
     * blinks whenever it is shown inside a Form — there is nothing for init()
     * to schedule itself. The asymmetry only shows when a bare TextInput is
     * driven stand-alone: its blink starts at focus(), not at construction.
     */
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
            return [$this->withCursor($cursor), $cmd];
        }
        if ($msg instanceof PasteMsg) {
            // A single-line field treats a bracketed paste
            // as typed text — every CR/LF of the payload is stripped first
            // (the widget cannot carry a newline) and the rest splices in
            // through insert(), the SAME per-rune seam the keystrokes use,
            // so withRestrict, charLimit, mask and password echo semantics
            // are inherited, not re-implemented. The cursor lands after the
            // inserted text, matching TextArea's paste contract.
            if (!$this->focused) {
                return [$this, null];
            }
            return [$this->insert(str_replace(["\r", "\n"], '', $msg->content)), null];
        }
        if (!$msg instanceof KeyMsg || !$this->focused) {
            return [$this, null];
        }

        // 5.4 — host bindings win over vim mode and over every built-in
        // arm below (parse door guarantees the action is implementable).
        $override = $this->keyOverrideAction($msg);
        if ($override !== null) {
            return $this->applyKeyOverride($override);
        }

        // Vim mode handling
        if ($this->vimMode) {
            return $this->vimUpdate($msg);
        }

        // Cursor movement / line edits.
        if ($msg->ctrl) {
            return match ($msg->rune) {
                'a'     => [$this->moveCursor(0), null],
                'e'     => [$this->moveCursor($this->length()), null],
                'u'     => [$this->deleteToStart(), null],
                'k'     => [$this->deleteToEnd(), null],
                default => [$this, null],
            };
        }

        return match ($msg->type) {
            KeyType::Left      => [$this->clusterLeft(), null],
            KeyType::Right     => [$this->clusterRight(), null],
            KeyType::Up        => $this->historyNavigateUp(),
            KeyType::Down      => $this->historyNavigateDown(),
            KeyType::Home      => [$this->moveCursor(0), null],
            KeyType::End       => [$this->moveCursor($this->length()), null],
            KeyType::Backspace => [$this->backspace(), null],
            KeyType::Delete    => [$this->deleteForward(), null],
            KeyType::Space     => [$this->insert(' '), null],
            KeyType::Char      => [$this->insert($msg->rune), null],
            KeyType::Escape    => [$this, null],
            KeyType::Enter     => $this->handleEnter(),
            default            => [$this, null],
        };
    }

    /**
     * {@see HasKeyOverrides} registry for this widget — every constant here is
     * backed by a primitive below; history_* is TextInput-only (TextArea has
     * no history model).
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
            self::OVERRIDE_HISTORY_UP,
            self::OVERRIDE_HISTORY_DOWN,
            self::OVERRIDE_NOOP,
        ];
    }

    /**
     * @return array{0:Model, 1:?\Closure}
     */
    protected function applyKeyOverride(string $action): array
    {
        return match ($action) {
            self::OVERRIDE_MOVE_START      => [$this->moveCursor(0), null],
            self::OVERRIDE_MOVE_END        => [$this->moveCursor($this->length()), null],
            self::OVERRIDE_MOVE_LEFT       => [$this->clusterLeft(), null],
            self::OVERRIDE_MOVE_RIGHT      => [$this->clusterRight(), null],
            self::OVERRIDE_BACKSPACE       => [$this->backspace(), null],
            self::OVERRIDE_DELETE_FORWARD  => [$this->deleteForward(), null],
            self::OVERRIDE_DELETE_TO_START => [$this->deleteToStart(), null],
            self::OVERRIDE_DELETE_TO_END   => [$this->deleteToEnd(), null],
            self::OVERRIDE_HISTORY_UP      => $this->historyNavigateUp(),
            self::OVERRIDE_HISTORY_DOWN    => $this->historyNavigateDown(),
            self::OVERRIDE_NOOP            => [$this, null],
            default                        => throw self::unreachableOverrideAction($action),
        };
    }

    /**
     * Handle vim mode key events.
     *
     * Uses VimKeyHandler for normal mode navigation/commands.
     * Preserves original insert mode behavior for character insertion and edits.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function vimUpdate(KeyMsg $msg): array
    {
        // VimKeyHandler handles normal mode
        if ($this->vimNormalMode) {
            return $this->vimUpdateNormalMode($msg);
        }

        // Insert mode: preserve original behavior
        return $this->vimUpdateInsertMode($msg);
    }

    /**
     * Handle vim mode in normal mode - delegates to VimKeyHandler.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function vimUpdateNormalMode(KeyMsg $msg): array
    {
        [$key, $ctrl] = VimKeyHandler::normalizeKeyMsg($msg);
        $action = VimKeyHandler::handle($key, VimState::Normal, VimKeyHandler::FEAT_ALL, $ctrl);

        if ($action === null || $action === VimAction::NoOp) {
            // For unhandled keys in normal mode, check if it's a character to insert
            if ($msg->type === KeyType::Char && !$msg->ctrl) {
                // In normal mode, most characters are not handled (vim beeps)
                return [$this, null];
            }
            return [$this, null];
        }

        return $this->consumeVimAction($action, $msg);
    }

    /**
     * Handle vim mode in insert mode - preserves original behavior.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function vimUpdateInsertMode(KeyMsg $msg): array
    {
        // Escape enters normal mode
        if ($msg->type === KeyType::Escape) {
            return [$this->mutate(vimNormalMode: true), null];
        }

        // Handle Ctrl combos in insert mode
        if ($msg->ctrl) {
            return match ($msg->rune) {
                'a'     => [$this->moveCursor(0), null],
                'e'     => [$this->moveCursor($this->length()), null],
                'u'     => [$this->deleteToStart(), null],
                'k'     => [$this->deleteToEnd(), null],
                default => [$this, null],
            };
        }

        return match ($msg->type) {
            KeyType::Left      => [$this->clusterLeft(), null],
            KeyType::Right     => [$this->clusterRight(), null],
            KeyType::Home      => [$this->moveCursor(0), null],
            KeyType::End       => [$this->moveCursor($this->length()), null],
            KeyType::Backspace => [$this->backspace(), null],
            KeyType::Delete    => [$this->deleteForward(), null],
            KeyType::Space     => [$this->insert(' '), null],
            KeyType::Char      => [$this->insert($msg->rune), null],
            KeyType::Enter     => $this->handleEnter(),
            default            => [$this, null],
        };
    }

    /**
     * Consume a VimAction returned by VimKeyHandler.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function consumeVimAction(VimAction $action, KeyMsg $msg): array
    {
        return match (true) {
            // State transitions
            $action === VimAction::EnterNormalMode
                => [$this->mutate(vimNormalMode: true), null],

            $action === VimAction::EnterInsertMode
                => $this->handleEnterInsertMode($msg),

            // Cursor movements
            $action === VimAction::CursorLeft
                => [$this->clusterLeft(), null],

            $action === VimAction::CursorRight
                => [$this->clusterRight(), null],

            $action === VimAction::CursorLineStart
                => [$this->moveCursor(0), null],

            $action === VimAction::CursorLineEnd
                => [$this->moveCursor($this->length()), null],

            $action === VimAction::CursorWordForward
                => [$this->vimWordForward(), null],

            $action === VimAction::CursorWordBackward
                => [$this->vimWordBackward(), null],

            // History navigation
            $action === VimAction::HistoryUp
                => $this->historyNavigateUp(),

            $action === VimAction::HistoryDown
                => $this->historyNavigateDown(),

            // Deletions
            $action === VimAction::DeleteChar
                => [$this->vimDeleteChar(), null],

            // Unhandled actions (undo, redo, paste, etc. not yet implemented)
            default
                => [$this, null],
        };
    }

    /**
     * Handle EnterInsertMode action with cursor adjustments for a/A/I.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function handleEnterInsertMode(KeyMsg $msg): array
    {
        // Determine the rune for cursor adjustment decisions
        $rune = $msg->type === KeyType::Char ? $msg->rune : '';

        $cursorPos = $this->cursorPos;

        // 'a' = append (move cursor right before entering insert mode)
        if ($rune === 'a') {
            $cursorPos = $this->nextClusterStart($cursorPos);
        }
        // 'A' = append at end of line
        elseif ($rune === 'A') {
            $cursorPos = $this->length();
        }
        // 'I' = insert at beginning of line
        elseif ($rune === 'I') {
            $cursorPos = 0;
        }
        // 'i' = just enter insert mode at current position

        return [$this->mutate(cursorPos: $cursorPos, vimNormalMode: false), null];
    }

    /**
     * Move cursor to the start of the next word (vim w).
     */
    private function vimWordForward(): self
    {
        $len = $this->length();
        $pos = $this->cursorPos;

        if ($pos >= $len) {
            return $this;
        }

        // Skip current word characters
        while ($pos < $len && $this->isWordChar($pos)) {
            $pos++;
        }
        // Skip non-word characters
        while ($pos < $len && !$this->isWordChar($pos)) {
            $pos++;
        }

        return $this->moveCursor($pos);
    }

    /**
     * Move cursor to the start of the previous word (vim b).
     */
    private function vimWordBackward(): self
    {
        $pos = $this->cursorPos;

        if ($pos <= 0) {
            return $this;
        }

        $pos--; // Move back one from current position

        // Skip non-word characters
        while ($pos > 0 && !$this->isWordChar($pos)) {
            $pos--;
        }
        // Skip word characters
        while ($pos > 0 && $this->isWordChar($pos - 1)) {
            $pos--;
        }

        return $this->moveCursor($pos);
    }

    /**
     * Check if character at position is a word character (alphanumeric or underscore).
     */
    private function isWordChar(int $pos): bool
    {
        if ($pos < 0 || $pos >= $this->length()) {
            return false;
        }
        $char = mb_substr($this->value, $pos, 1, 'UTF-8');
        return $char !== '' && preg_match('/[a-zA-Z0-9_]/', $char) === 1;
    }

    /**
     * Delete character under cursor (vim x) — the same whole-cluster
     * deletion the Delete key performs: `x` on the base of an
     * accented cluster takes the marks with it.
     */
    private function vimDeleteChar(): self
    {
        return $this->deleteForward();
    }

    /** Render the component as a multi-line ANSI string. */
    public function view(): string
    {
        $stylePrompt      = fn (string $s): string => $this->styles !== null ? $this->styles->prompt->render($s)      : $s;
        $stylePlaceholder = fn (string $s): string => $this->styles !== null ? $this->styles->placeholder->render($s) : $this->placeholderStyle->render($s);
        $styleText        = fn (string $s): string => $this->styles !== null ? $this->styles->text->render($s)        : $s;

        $prefixStr = $this->prefix !== '' ? $this->prefix : '';
        $suffixStr = $this->suffix !== '' ? $this->suffix : '';

        // Empty + unfocused with a placeholder: show the placeholder.
        if ($this->value === '' && !$this->focused && $this->placeholder !== '') {
            return $prefixStr . $stylePrompt($this->prompt) . $stylePlaceholder($this->placeholder) . $suffixStr;
        }

        $display = $this->displayedValue();
        $runs    = self::graphemeRuns($display);
        $count   = count($runs);
        $totalCp = $count > 0 ? $runs[$count - 1]['cpEnd'] : 0;
        $pos     = min($this->cursorPos, $totalCp);

        // The run the cursor paints on: the run whose end is right of $pos
        // (a cursor left mid-cluster by a charLimit-clipped paste still
        // shows its WHOLE cluster — never half an emoji in reverse video);
        // at end-of-text a virtual one-cell space run.
        $j = $count;
        for ($i = 0; $i < $count; $i++) {
            if ($pos < $runs[$i]['cpEnd']) {
                $j = $i;
                break;
            }
        }

        // Scroll window in TERMINAL CELLS: the old
        // codepoint budget showed ~2x too much CJK. The cursor run keeps
        // its slot, the runs left of it are admitted newest-first, then the
        // rest of the budget fills behind it.
        $first = 0;
        $last  = $count;
        if ($this->width > 0) {
            $used  = $j < $count ? max(1, $runs[$j]['cells']) : 1;
            $first = $j;
            for ($i = $j - 1; $i >= 0; $i--) {
                if ($used + $runs[$i]['cells'] > $this->width) {
                    break;
                }
                $used += $runs[$i]['cells'];
                $first = $i;
            }
            $last = min($count, $j + 1);
            while ($last < $count && $used + $runs[$last]['cells'] <= $this->width) {
                $used += $runs[$last]['cells'];
                $last++;
            }
        }

        $textOf = static fn (int $from, int $to): string => $to <= $from
            ? ''
            : implode('', array_map(
                static fn (array $run): string => $run['text'],
                array_slice($runs, $from, $to - $from),
            ));

        if (!$this->focused) {
            return $prefixStr . $stylePrompt($this->prompt) . $styleText($textOf($first, $last)) . $suffixStr;
        }

        $charAt     = $j < $count ? $runs[$j]['text'] : ' ';
        $cursorView = $this->cursor->setChar($charAt)->view();
        return $prefixStr
            . $stylePrompt($this->prompt)
            . $styleText($textOf($first, $j))
            . $cursorView
            . $styleText($textOf($j + 1, $last))
            . $suffixStr;
    }

    // ---- focus + setters ------------------------------------------------

    /**
     * @return array{0:self, 1:?\Closure}
     */
    public function focus(): array
    {
        [$cursor, $cmd] = $this->cursor->focus();
        return [$this->withCursor($cursor)->withFocused(true), $cmd];
    }

    /** Release focus; companion to { focus()}. */
    public function blur(): self
    {
        $next = $this->withCursor($this->cursor->blur())
            ->withFocused(false)
            ->mutate(vimNormalMode: true);
        // Run validation on blur if timing is set to Blur.
        if ($this->validateOn === ValidateOn::Blur && $this->validate !== null) {
            $next = $next->mutate(err: ($this->validate)($next->value), errSet: true);
        }
        return $next;
    }

    /**
     * Retune the visual caret of this field. Pass a {@see Mode} to change how
     * the cursor it already holds paints — the blink lineage is carried, so a
     * {@see BlinkMsg} already in flight is refused by the new mode instead of
     * landing on a stranger — or pass a whole {@see Cursor} to adopt a
     * pre-configured one (its own style and blink speed; its `char` is inert
     * here, because the widget repaints that cell from the character under the
     * caret on every frame).
     *
     * This is the reduced-motion door, and the only public one: the widget
     * constructs its cursor as {@see Mode::Blink} (see {@see self::new()}) and
     * the cursor itself is private state, so before this wither
     * {@see Mode::Static} and {@see Mode::Hidden} were unreachable from a host.
     * Static paints a steady reverse-video block and arms no blink Cmd at all
     * (so the tick loop stops by itself, without the host having to drop
     * messages); Hidden paints no caret. {@see Mode::Blink} stays the default
     * and renders byte-identically to an untouched field.
     *
     * Nothing here reads `REDUCE_MOTION`: sugar-forms takes the same posture as
     * it does for `NO_COLOR` — detection is the host's wiring, and the recipe
     * is in README § Themes & accessibility.
     *
     * The Mode arm mirrors charmbracelet/bubbles `cursor.Model.SetMode`, which
     * upstream exposes on the cursor model itself; here the cursor is private
     * field state, so the door sits on the widget.
     */
    public function withCursorMode(Cursor|Mode $mode): self
    {
        return $this->withCursor($mode instanceof Mode ? $this->cursor->setMode($mode) : $mode);
    }

    public function setValue(string $v): self
    {
        if ($this->charLimit > 0) {
            $v = mb_substr($v, 0, $this->charLimit, 'UTF-8');
        }
        // Skip mutation if value unchanged to avoid spurious re-validation.
        // The asymmetry with withValidator() is intentional:
        // setValue() is a PROGRAMMATIC write — re-judging a value the field
        // already holds (and already judged against the same rule) is pure
        // noise. withValidator() instead evaluates on attach even when the
        // value never moves, because a NEW rule must classify the CURRENT
        // value immediately (the user may never type again).
        if ($v === $this->value) {
            return $this;
        }
        // mutate() already copies — the explicit
        // `clone $this` in front of it was a misleading-idiom artifact.
        return $this->mutate(value: $v, cursorPos: mb_strlen($v, 'UTF-8'));
    }

    public function reset(): self
    {
        return $this->mutate(value: '', cursorPos: 0, offset: 0);
    }

    public function withPlaceholder(string $p): self { return $this->mutate(placeholder: $p); }
    public function withPrompt(string $p): self      { return $this->mutate(prompt: $p); }

    /**
     * NOTE (accessor era, 2026-10-24): this getWidth() read cannot lose its
     * get* prefix — the bare width() slot is a live fluent setter defined
     * above, and PHP admits one method per name. Treated as the documented
     * legal exception (sugar-style precedent); owner-pending and rostered in
     * tests/AccessorDeprecationTest.php until a vocabulary ruling lands.
     * Configured display width. 0 = no cap. Mirrors charmbracelet/bubbles.`Width()`.
     */
    public function getWidth(): int  { return $this->width; }

    /** Cursor position (0-based char index). Mirrors charmbracelet/bubbles.`Position()`. */
    public function position(): int  { return $this->cursorPos; }

    /** Mirror of {@see $focused}. Mirrors charmbracelet/bubbles.`Focused()`. */
    public function isFocused(): bool { return $this->focused; }

    /** Read-only accessor for the underlying {@see Cursor}. */
    public function cursor(): Cursor { return $this->cursor; }

    /**
     * Full configured suggestion list. Mirrors charmbracelet/bubbles.
     * `AvailableSuggestions()`.
     *
     * @return list<string>
     */
    public function availableSuggestions(): array { return $this->suggestions; }

    /** Index of the currently-highlighted suggestion. */
    public function currentSuggestionIndex(): int { return $this->currentSuggestionIndex; }

    /**
     * Apply per-element styling. Mirrors charmbracelet/bubbles.`Styles`
     * struct + `SetStyles`. Pass null to clear.
     */
    public function withStyles(?Styles $styles): self
    {
        return $this->mutate(styles: $styles, stylesSet: true);
    }

    /**
     * NOTE (accessor era, 2026-10-24): this getStyles() read cannot lose its
     * get* prefix — the bare styles() slot is a live fluent setter defined
     * above, and PHP admits one method per name. Treated as the documented
     * legal exception (sugar-style precedent); owner-pending and rostered in
     * tests/AccessorDeprecationTest.php until a vocabulary ruling lands.
     */
    public function getStyles(): ?Styles { return $this->styles; }

    /**
     * Set the style used to render placeholder text when the input is empty.
     * Defaults to a faint (dim) style.
     */
    public function withPlaceholderStyle(Style $style): self
    {
        return $this->mutate(placeholderStyle: $style);
    }

    /**
     * Set a fixed prefix string rendered before the input text.
     * The prefix is not editable and is not part of the value.
     */
    public function withPrefix(string $prefix): self
    {
        return $this->mutate(prefix: $prefix);
    }

    /**
     * Set a fixed suffix string rendered after the input text.
     * The suffix is not editable and is not part of the value.
     */
    public function withSuffix(string $suffix): self
    {
        return $this->mutate(suffix: $suffix);
    }

    /**
     * Set the input history for up/down arrow navigation.
     * When history is set, pressing Up/Down arrows will cycle through
     * previous entries. The most recent entry (last in array) is shown
     * first when pressing Up.
     *
     * @param list<string> $history List of previous input values in chronological
     * order (oldest first, newest last)
     */
    public function withHistory(array $history): self
    {
        return $this->mutate(history: array_values($history), historyIndex: -1, historyDraftClear: true);
    }

    /**
     * Set the maximum number of history entries to retain.
     * When the limit is reached, oldest entries are discarded.
     * A limit of 0 means unlimited (default).
     *
     * @param int $limit Maximum entries (0 = unlimited)
     */
    public function withHistoryLimit(int $limit): self
    {
        return $this->mutate(historyLimit: max(0, $limit));
    }

    /**
     * Add an entry to the history. NOT wired into Enter automatically —
     * handleEnter only submits; the host app owns which submissions are
     * Worth remembering and calls this on its own submit path (
     * audit truth-flip: the old "called automatically when the user presses
     * Enter" claim described no existing code path). You can also call it
     * manually to pre-populate history.
     *
     * New entries are added at the end (newest position) for chronological ordering.
     * If the entry already exists, it's moved to the newest position.
     */
    public function addToHistory(string $entry): self
    {
        if ($entry === '') {
            return $this;
        }
        $history = $this->history;
        // Remove if already exists (to move to end as newest)
        $history = array_values(array_filter($history, static fn(string $h): bool => $h !== $entry));
        // Add at the end (newest position)
        $history[] = $entry;
        // Trim oldest entries if over limit
        if ($this->historyLimit > 0 && count($history) > $this->historyLimit) {
            $history = array_slice($history, -$this->historyLimit);
        }
        return $this->mutate(history: $history, historyIndex: -1, historyDraftClear: true);
    }

    public function withCharLimit(int $n): self      { return $this->mutate(charLimit: max(0, $n)); }
    public function withWidth(int $w): self          { return $this->mutate(width: max(0, $w)); }
    public function withEchoMode(EchoMode $m): self  { return $this->mutate(echoMode: $m); }
    public function withEchoChar(string $c): self
    {
        // A host retargeting the echo char WHILE masked owns the char from
        // now on: clearMask() must not resurrect a choice
        // the host has since replaced.
        return $this->echoMode === EchoMode::Mask
            ? $this->mutate(echoChar: $c, maskPreviousEchoChar: self::HOST_ECHO)
            : $this->mutate(echoChar: $c);
    }

    /**
     * Enable or disable vim keybindings mode.
     *
     * When enabled, the input starts in normal mode with vim-style navigation:
     * - `h/l` or arrows: move left/right
     * - `w/b`: word forward/backward
     * - `0/$`: beginning/end of line
     * - `i/a/A/I`: enter insert mode
     * - `x`: delete character under cursor
     * - `Escape`: return to normal mode
     */
    public function withVimMode(bool $enabled = true): self
    {
        return $this->mutate(vimMode: $enabled, vimNormalMode: true);
    }

    /**
     * Short-form alias for withVimMode.
     */
    public function vimMode(bool $enabled = true): self
    {
        return $this->withVimMode($enabled);
    }

    /**
     * Replace the suggestion pool. Call {@see withShowSuggestions()} to
     * enable rendering of the matching subset.
     *
     * @param list<string> $candidates
     */
    public function withSuggestions(array $candidates): self
    {
        return $this->mutate(suggestions: array_values($candidates), currentSuggestionIndex: 0);
    }

    /**
     * @deprecated Use the with-spelling {@see self::withSuggestions()} —
     * the set-name promised in-place mutation this immutable
     * model never performed (accessor-law completion,
     * 2026-11-13;). REMOVED-IN: 2.0.0
     *
     * @param list<string> $candidates
     */
    public function setSuggestions(array $candidates): self { return $this->withSuggestions($candidates); }

    /** Toggle whether suggestions render below the input. Default off. */
    public function withShowSuggestions(bool $on = true): self
    {
        return $this->mutate(showSuggestions: $on);
    }

    /**
     * @deprecated Use the with-spelling {@see self::withShowSuggestions()}
     * (accessor completion 2026-11-13).
     * REMOVED-IN: 2.0.0
     */
    public function showSuggestions(bool $on = true): self { return $this->withShowSuggestions($on); }

    /**
     * Filter the suggestion pool by current prefix, case-insensitively.
     *
     * @return list<string>
     */
    public function matchedSuggestions(): array
    {
        if ($this->value === '' || $this->suggestions === []) {
            return [];
        }
        $needle = mb_strtolower($this->value, 'UTF-8');
        $out = [];
        foreach ($this->suggestions as $candidate) {
            if (str_starts_with(mb_strtolower($candidate, 'UTF-8'), $needle)) {
                $out[] = $candidate;
            }
        }
        return $out;
    }

    /** Currently-highlighted suggestion (or null when none match). */
    public function currentSuggestion(): ?string
    {
        $matches = $this->matchedSuggestions();
        if ($matches === []) {
            return null;
        }
        $i = $this->currentSuggestionIndex % max(1, count($matches));
        return $matches[$i];
    }

    /**
     * Set a validator. Receives the current value, returns an error
     * message (string) for invalid input or null for valid. The
     * latest message is exposed via {@see err()} after every edit.
     *
     * The rule is evaluated against the current value AT ATTACH (unless
     * {@see withValidateOn()} defers to Blur/Submit) — see the
     * note in {@see setValue()} for why attach validates but an unchanged
     * programmatic write does not.
     *
     * Interaction with {@see withValidateOn()}: on Blur or
     * Submit the initial error is DEFERRED — attaching a validator never
     * paints err() itself; the first blur/submit pass surfaces it. On
     * None or Change the error is immediate on first attach. The timing
     * is read at attach time, so set validateOn BEFORE withValidator()
     * when deferral is wanted (attaching first with the None default has
     * already evaluated the validator by then).
     *
     * @param ?\Closure(string): ?string $fn pass null to clear
     */
    public function withValidator(?\Closure $fn): self
    {
        // When validateOn is Blur or Submit, defer validation to those events.
        // For None/Change, validate immediately (backward-compatible default).
        $defer = $this->validateOn === ValidateOn::Blur
              || $this->validateOn === ValidateOn::Submit;
        return $this->mutate(
            validate: $fn,
            validateSet: true,
            err: $defer ? null : ($fn !== null ? $fn($this->value) : null),
            errSet: !$defer,
        );
    }

    /**
     * Set when validation fires.
     *
     * - {@see ValidateOn::None} — validate on every edit (immediate, default).
     * - {@see ValidateOn::Blur} — validate when the input loses focus.
     * - {@see ValidateOn::Change} — validate on every keystroke.
     * - {@see ValidateOn::Submit} — validate only on Enter keypress.
     */
    public function withValidateOn(ValidateOn $timing): self
    {
        return $this->mutate(validateOn: $timing);
    }

    /**
     * Set a regex pattern that filters which keystrokes are accepted.
     * Only characters matching the pattern enter the buffer.
     * An empty string (default) accepts all characters.
     *
     * @param string $pattern PCRE regex pattern (no delimiters, e.g. `'[a-zA-Z0-9]'`)
     */
    public function withRestrict(string $pattern): self
    {
        // The empty subject is deliberate: this call is a COMPILE
        // probe, not a match — preg_match() returns false iff PCRE refuses to
        // compile the pattern, which is subject-independent (a well-formed
        // pattern that simply cannot match '' returns 0, not false, and is
        // accepted below). Probing against '' additionally cannot trip
        // match-time failures (backtrack/recursion limits return false too),
        // so a valid-but-expensive pattern is never falsely rejected here.
        // The @-suppression only hides the compile E_WARNING we already
        // branch on via === false.
        if ($pattern !== '' && @preg_match('/' . $pattern . '/', '') === false) {
            throw new \InvalidArgumentException(Lang::t('input.bad_restrict', ['pattern' => $pattern]));
        }
        return $this->mutate(restrict: $pattern);
    }

    /**
     * 5.5 — pattern-based masking (upstream `charmbracelet/huh` has only
     * the all-or-nothing Password mode; this is the SugarCraft partial-mask
     * extension behind {@see EchoMode::Mask}). Characters matched by the
     * pattern render as `$echoChar`; everything else stays visible, so a card
     * field can echo `4111 **** **** 1111`.
     *
     * Door (same compile-probe discipline as {@see withRestrict()}):
     * the empty subject is a subject-independent compile check; it runs with
     * the `/u` flags the renderer will use. An empty pattern is refused: Mask
     * mode without a pattern is ambiguous — use {@see clearMask()} or Password
     * mode instead (fail-loud, never a silently-degenerate mask).
     *
     * @param string $pattern PCRE character class, no delimiters (e.g. `'[0-9]'`)
     *
     * Runtime: the renderer runs this pattern against the
     * live user buffer EVERY frame under the same scoped PCRE backtrack/
     * recursion budget as {@see \SugarCraft\Forms\Validator\Pattern} — an
     * explosive pattern degrades to full-mask rendering in milliseconds
     * instead of wedging the UI, and a very long paste costs linear-ish
     * time only up to that budget. A field `charLimit` still bounds the
     * subject directly and remains the cheaper guard.
     */
    public function withMask(string $pattern, string $echoChar = '*'): self
    {
        if ($pattern === '' || @preg_match('/' . $pattern . '/u', '') === false) {
            throw new \InvalidArgumentException(Lang::t('input.bad_mask', ['pattern' => $pattern]));
        }
        return $this->mutate(
            echoMode: EchoMode::Mask,
            echoChar: $echoChar === '' ? '*' : $echoChar,
            maskPattern: $pattern,
            maskPreviousEchoChar: $this->echoChar,
        );
    }

    /**
     * Leave Mask mode: back to Normal rendering with the pattern forgotten.
     * A no-op on unmasked widgets keeps withers composable.
     */
    public function clearMask(): self
    {
        if ($this->echoMode !== EchoMode::Mask) {
            return $this;
        }

        $hostRetargeted = $this->maskPreviousEchoChar === self::HOST_ECHO;

        return $this->mutate(
            echoMode: EchoMode::Normal,
            maskPattern: '',
            // The mask's echo char was borrowed for the
            // Mask arm only; hand the host's pre-mask choice back. A host
            // that re-targeted the char WHILE masked keeps its choice.
            echoChar: $hostRetargeted || $this->maskPreviousEchoChar === null || $this->maskPreviousEchoChar === ''
                ? $this->echoChar
                : $this->maskPreviousEchoChar,
            // '' is the CLEARED marker (mutate threads null as "unchanged",
            // so null cannot express the reset itself).
            maskPreviousEchoChar: '',
        );
    }

    // Short-form aliases.
    public function placeholder(string $p): self  { return $this->withPlaceholder($p); }
    public function prompt(string $p): self       { return $this->withPrompt($p); }
    public function charLimit(int $n): self       { return $this->withCharLimit($n); }
    public function width(int $w): self           { return $this->withWidth($w); }
    public function echoMode(EchoMode $m): self   { return $this->withEchoMode($m); }
    public function echoChar(string $c): self     { return $this->withEchoChar($c); }
    /** @param list<string> $candidates */
    public function suggest(array $candidates): self { return $this->withSuggestions($candidates); }
    public function validator(?\Closure $fn): self   { return $this->withValidator($fn); }
    public function styles(?Styles $styles): self    { return $this->withStyles($styles); }
    public function prefix(string $p): self          { return $this->withPrefix($p); }
    public function suffix(string $s): self          { return $this->withSuffix($s); }
    public function placeholderStyle(Style $s): self { return $this->withPlaceholderStyle($s); }

    /** Latest validator error or null. */
    public function error(): ?string
    {
        return $this->err;
    }

    /**
     * @deprecated Use the {@see self::error()} reader — the field-level
     * and FilePicker widgets all answer to `error()`, the
     * Third spelling was (accessor-law
     * completion, 2026-11-13). REMOVED-IN: 2.0.0
     */
    public function err(): ?string { return $this->error(); }

    /** Manually move the cursor (clamped to `[0, length()]` and snapped down to the start of the cluster at the target). */
    public function setCursor(int $pos): self
    {
        return $this->moveCursor($pos);
    }

    public function cursorStart(): self
    {
        return $this->moveCursor(0);
    }

    public function cursorEnd(): self
    {
        return $this->moveCursor($this->length());
    }

    /**
     * Insert `$text` at the cursor position. Newlines are stripped (a
     * single-line input can't represent them). Honors `charLimit` and —
     * rune by rune, exactly like typing — `restrict` (F2).
     */
    public function paste(string $text): self
    {
        $text = str_replace(["\r\n", "\r", "\n"], '', $text);
        return $this->insert($text);
    }

    /** Cycle to the next matching suggestion. No-op when none match. */
    public function nextSuggestion(): self
    {
        $matches = $this->matchedSuggestions();
        if ($matches === []) {
            return $this;
        }
        $next = ($this->currentSuggestionIndex + 1) % count($matches);
        return $this->mutate(currentSuggestionIndex: $next);
    }

    public function prevSuggestion(): self
    {
        $matches = $this->matchedSuggestions();
        if ($matches === []) {
            return $this;
        }
        $count = count($matches);
        $next = ($this->currentSuggestionIndex - 1 + $count) % $count;
        return $this->mutate(currentSuggestionIndex: $next);
    }

    /** Replace the current value with the highlighted suggestion. */
    public function acceptSuggestion(): self
    {
        $s = $this->currentSuggestion();
        return $s !== null ? $this->setValue($s) : $this;
    }

    /**
     * Buffer length in codepoints — O(1) via the constructor-derived
     * cache; the public contract is unchanged from the old live
     * `mb_strlen($this->value)`.
     */
    public function length(): int
    {
        return $this->length;
    }

    // ---- internal mutations -------------------------------------------

    private function insert(string $rune): self
    {
        // the restrict gate is per codepoint, not per payload. One
        // unanchored preg_match over a whole paste only had to match
        // SOMEWHERE, so '12ab34' sailed through a '\d' restrict. Each rune of
        // any payload — typed or pasted — now faces the identical gate, and
        // refused runes are dropped BEFORE the charLimit budget so they can
        // never consume room (matching the typed path, where a refused rune
        // mutates nothing). Empty-after-filtering keeps the old whole-reject
        // outcome; an empty payload still costs nothing either way.
        if ($this->restrict !== '') {
            $allowed = '';
            for ($i = 0, $count = mb_strlen($rune, 'UTF-8'); $i < $count; $i++) {
                $cp = mb_substr($rune, $i, 1, 'UTF-8');
                if (preg_match('/' . $this->restrict . '/', $cp) === 1) {
                    $allowed .= $cp;
                }
            }
            if ($allowed === '') {
                return $this;
            }
            $rune = $allowed;
        }
        // charLimit is a budget, not a gate: a multi-codepoint payload (a
        // paste) is clipped to the room left, so one clipboard action can
        // never carry the buffer past the cap. Checking only "already at the
        // limit?" let a paste at limit-1 append its whole length.
        if ($this->charLimit > 0) {
            $budget = $this->charLimit - $this->length();
            if ($budget <= 0) {
                return $this;
            }
            if (mb_strlen($rune, 'UTF-8') > $budget) {
                $rune = mb_substr($rune, 0, $budget, 'UTF-8');
            }
        }
        $before = mb_substr($this->value, 0, $this->cursorPos, 'UTF-8');
        $after  = mb_substr($this->value, $this->cursorPos, null, 'UTF-8');
        return $this->mutate(
            value: $before . $rune . $after,
            cursorPos: $this->cursorPos + mb_strlen($rune, 'UTF-8'),
        );
    }

    // ---- grapheme-cluster + cell math -----------------

    /**
     * Walk $text one grapheme cluster at a time (ICU segmentation via
     * Width::nextCluster — the same helper Viewport and TextArea run on),
     * scoring each cluster its terminal-cell cost. A ZWJ family is ONE
     * entry costing two cells, not three entries costing six; `e` + U+0301
     * is one entry costing one cell. Every cursor move, deletion and window
     * slice quantizes through this walk, so the cursor never sits inside a
     * cluster for user-driven motion and the width budget counts cells,
     * never codepoints.
     *
     * @return list<array{text:string, cells:int, cpStart:int, cpEnd:int}>
     */
    private static function graphemeRuns(string $text): array
    {
        $runs  = [];
        $byte  = 0;
        $cp    = 0;
        $bytes = strlen($text);
        while ($byte < $bytes) {
            $cluster = Width::nextCluster($text, $byte);
            if ($cluster === '') {
                // A stray byte is a run of one; advancing by strlen of a
                // refused answer would stall the walk on invalid input.
                $cluster = substr($text, $byte, 1);
            }
            $runs[] = [
                'text'    => $cluster,
                'cells'   => Width::of($cluster),
                'cpStart' => $cp,
                'cpEnd'   => $cp + mb_strlen($cluster, 'UTF-8'),
            ];
            $byte += strlen($cluster);
            $cp   += mb_strlen($cluster, 'UTF-8');
        }
        return $runs;
    }

    /**
     * Ascending codepoint offsets of the cluster boundaries of the buffer:
     * 0 first, then one end-offset per cluster (the last equals length()).
     * For a value with no multi-codepoint clusters this is just 0..n — the
     * unit the old codepoint math used, which is why every existing pin
     * still holds.
     *
     * @return list<int>
     */
    private function clusterBoundaries(): array
    {
        $bounds = [0];
        foreach (self::graphemeRuns($this->value) as $run) {
            $bounds[] = $run['cpEnd'];
        }
        return $bounds;
    }

    /**
     * The cluster boundary just left of $pos (0 at the start) — where a
     * Left press lands, and the start of the cluster a backspace doomed.
     *
     * @return int
     */
    private function prevClusterStart(int $pos): int
    {
        $target = 0;
        foreach ($this->clusterBoundaries() as $bound) {
            if ($bound >= $pos) {
                break;
            }
            $target = $bound;
        }
        return $target;
    }

    /**
     * The next cluster boundary strictly right of $pos (length() at the
     * end) — where a Right press lands.
     */
    private function nextClusterStart(int $pos): int
    {
        foreach ($this->clusterBoundaries() as $bound) {
            if ($bound > $pos) {
                return $bound;
            }
        }
        return $this->length();
    }

    /** $pos snapped down to the start of the cluster it sits in (identity at a boundary). */
    private function snapToClusterStart(int $pos): int
    {
        $target = 0;
        foreach ($this->clusterBoundaries() as $bound) {
            if ($bound > $pos) {
                break;
            }
            $target = $bound;
        }
        return $target;
    }

    /**
     * The cluster immediately left of $pos, as [start, end] codepoint
     * offsets. When $pos sits inside a cluster the whole containing cluster
     * Is the doomed span (: backspace must never orphan a combining
     * mark). Caller guarantees $pos > 0.
     *
     * @return array{0:int, 1:int}
     */
    private function backwardClusterSpan(int $pos): array
    {
        $bounds = $this->clusterBoundaries();
        for ($i = 1, $count = count($bounds); $i < $count; $i++) {
            if ($bounds[$i] >= $pos) {
                return [$bounds[$i - 1], $bounds[$i]];
            }
        }
        return [0, 0];
    }

    /**
     * The cluster under $pos, as [start, end] codepoint offsets, or null
     * past the end. Boundary-exact $pos deletes the run starting there
     * (one cluster in ASCII — identical to the old `+1` math).
     *
     * @return ?array{0:int, 1:int}
     */
    private function forwardClusterSpan(int $pos): ?array
    {
        $bounds = $this->clusterBoundaries();
        for ($i = 1, $count = count($bounds); $i < $count; $i++) {
            if ($bounds[$i] > $pos) {
                return [$bounds[$i - 1], $bounds[$i]];
            }
        }
        return null;
    }

    /**
     * Splice out codepoints [from, to) and hand back the survivor.
     */
    private function spliceOut(int $from, int $to): string
    {
        return mb_substr($this->value, 0, $from, 'UTF-8')
            . mb_substr($this->value, $to, null, 'UTF-8');
    }

    private function clusterLeft(): self
    {
        return $this->mutate(cursorPos: $this->prevClusterStart($this->cursorPos));
    }

    private function clusterRight(): self
    {
        return $this->mutate(cursorPos: $this->nextClusterStart($this->cursorPos));
    }

    private function backspace(): self
    {
        if ($this->cursorPos === 0) {
            return $this;
        }
        [$cut, $end] = $this->backwardClusterSpan($this->cursorPos);
        return $this->mutate(value: $this->spliceOut($cut, $end), cursorPos: $cut);
    }

    private function deleteForward(): self
    {
        $span = $this->forwardClusterSpan($this->cursorPos);
        if ($span === null) {
            return $this;
        }
        [$cut, $end] = $span;
        return $this->mutate(value: $this->spliceOut($cut, $end));
    }

    private function deleteToStart(): self
    {
        $after = mb_substr($this->value, $this->cursorPos, null, 'UTF-8');
        return $this->mutate(value: $after, cursorPos: 0);
    }

    private function deleteToEnd(): self
    {
        $before = mb_substr($this->value, 0, $this->cursorPos, 'UTF-8');
        return $this->mutate(value: $before);
    }

    private function moveCursor(int $pos): self
    {
        $clamped = max(0, min($this->length(), $pos));
        return $this->mutate(cursorPos: $this->snapToClusterStart($clamped));
    }

    /**
     * Handle Enter keypress, running validation if validateOn is Submit.
     *
     * @return array{0:Model, 1:?\Closure}
     */
    private function handleEnter(): array
    {
        if ($this->validateOn === ValidateOn::Submit && $this->validate !== null) {
            $err = ($this->validate)($this->value);
            return [$this->mutate(err: $err, errSet: true), null];
        }
        return [$this, null];
    }

    /**
     * Echo-safe projection of the buffer for every display surface: Normal
     * passes through, Password renders echoChar × length, Mask renders the
     * masked runs, None renders empty. The raw secret never leaves through
     * a display path — consumers that need the real value read value().
     */
    public function displayedValue(): string
    {
        // (M8): the projection is the display contract, so hostile
        // control bytes (screen clears, OSC payloads) are stripped HERE —
        // every consumer (view(), Input::displayValue(), the accessible
        // line) inherits it. The buffer keeps its bytes verbatim; only
        // what reaches the screen is sanitised.
        return match ($this->echoMode) {
            EchoMode::Normal   => RenderSafe::clean($this->value),
            EchoMode::Password => str_repeat($this->echoChar, $this->length()),
            EchoMode::Mask     => RenderSafe::clean($this->maskedValue()),
            EchoMode::None     => '',
        };
    }

    /**
     * 5.5 — mask arm of {@see displayedValue()}: every run matched by the
     * (door-compiled, `/u`) pattern becomes `strlen × $echoChar`; unmatched
     * characters pass through verbatim. A null return means PCRE refused the
     * SUBJECT (lone surrogates etc. — pattern validity was already proven at
     * set time); masking EVERYTHING is the fail-closed answer for a secret
     * field, so a hostile paste can never render unmasked.
     */
    private function maskedValue(): string
    {
        $everything = str_repeat($this->echoChar, $this->length());

        // Empty pattern = mask-everything (follow-up rider):
        // preg('//u') matches the EMPTY string at every position, so an
        // unpatterned Mask mode (reachable via withEchoMode(EchoMode::Mask)
        // directly — withMask() refuses '') used to pass the value through
        // RAW. A secret field fails closed instead.
        if ($this->maskPattern === '') {
            return $everything;
        }

        // The pattern is developer-supplied but the SUBJECT
        // is user-typed/pasted, and this runs every frame — a catastrophic
        // backtracker would wedge the UI on an adversarial paste. Same scoped
        // PCRE budget the Validator\Pattern door applies (shared constants,
        // finally-restore); budget exhaustion makes preg_replace_callback()
        // return null, and the pre-existing null fallback already answers
        // full-mask, so the hostile subject can never be read off the screen.
        $origBacktrack = ini_get('pcre.backtrack_limit');
        $origRecursion = ini_get('pcre.recursion_limit');
        ini_set('pcre.backtrack_limit', (string) Pattern::DEFAULT_BACKTRACK_LIMIT);
        ini_set('pcre.recursion_limit', (string) Pattern::DEFAULT_RECURSION_LIMIT);
        try {
            $masked = preg_replace_callback(
                '/' . $this->maskPattern . '/u',
                fn (array $m): string => str_repeat($this->echoChar, mb_strlen($m[0], 'UTF-8')),
                $this->value,
            );
        } finally {
            if ($origBacktrack !== false) {
                ini_set('pcre.backtrack_limit', $origBacktrack);
            }
            if ($origRecursion !== false) {
                ini_set('pcre.recursion_limit', $origRecursion);
            }
        }

        return $masked ?? $everything;
    }

    private function withCursor(Cursor $c): self    { return $this->mutate(cursor: $c); }
    private function withFocused(bool $f): self     { return $this->mutate(focused: $f); }

    private function mutate(
        ?string $value = null,
        ?int $cursorPos = null,
        ?string $placeholder = null,
        ?Style $placeholderStyle = null,
        ?string $prompt = null,
        ?int $charLimit = null,
        ?int $width = null,
        ?bool $focused = null,
        ?Cursor $cursor = null,
        ?EchoMode $echoMode = null,
        ?string $echoChar = null,
        ?int $offset = null,
        ?array $suggestions = null,
        ?bool $showSuggestions = null,
        ?int $currentSuggestionIndex = null,
        ?\Closure $validate = null, bool $validateSet = false,
        ?string $err = null, bool $errSet = false,
        ?Styles $styles = null, bool $stylesSet = false,
        ?bool $vimMode = null,
        ?bool $vimNormalMode = null,
        ?string $prefix = null,
        ?string $suffix = null,
        ?array $history = null,
        ?int $historyIndex = null,
        ?int $historyLimit = null,
        ?string $historyDraft = null,
        bool $historyDraftClear = false,
        ?ValidateOn $validateOn = null,
        ?string $restrict = null,
        ?array $keyOverrides = null,
        ?string $maskPattern = null,
        ?string $maskPreviousEchoChar = null,
    ): self {
        $newValue = $value ?? $this->value;
        // Auto-revalidate when the value changes and a validator is set,
        // unless the caller explicitly supplied an err override.
        // Only run on every edit when validateOn is None or Change;
        // for Blur/Submit, validation is deferred to those events.
        $resolvedValidate = $validateSet ? $validate : $this->validate;
        $resolvedValidateOn = $validateOn ?? $this->validateOn;
        if (!$errSet) {
            $deferred = $resolvedValidateOn === ValidateOn::Blur
                || $resolvedValidateOn === ValidateOn::Submit;
            $err = !$deferred && $resolvedValidate !== null && ($value !== null)
                ? ($resolvedValidate)($newValue)
                : ($value !== null ? null : $this->err);
        }
        return new self(
            value:                  $newValue,
            cursorPos:              $cursorPos              ?? $this->cursorPos,
            placeholder:            $placeholder            ?? $this->placeholder,
            placeholderStyle:       $placeholderStyle       ?? $this->placeholderStyle,
            prompt:                 $prompt                 ?? $this->prompt,
            charLimit:              $charLimit              ?? $this->charLimit,
            width:                  $width                  ?? $this->width,
            focused:                $focused                ?? $this->focused,
            cursor:                 $cursor                 ?? $this->cursor,
            echoMode:               $echoMode               ?? $this->echoMode,
            echoChar:               $echoChar               ?? $this->echoChar,
            offset:                 $offset                 ?? $this->offset,
            suggestions:            $suggestions            ?? $this->suggestions,
            showSuggestions:        $showSuggestions        ?? $this->showSuggestions,
            currentSuggestionIndex: $currentSuggestionIndex ?? $this->currentSuggestionIndex,
            validate:               $resolvedValidate,
            err:                    $err,
            styles:                 $stylesSet ? $styles : $this->styles,
            vimMode:                $vimMode                ?? $this->vimMode,
            vimNormalMode:          $vimNormalMode          ?? $this->vimNormalMode,
            prefix:                 $prefix                 ?? $this->prefix,
            suffix:                 $suffix                 ?? $this->suffix,
            history:                $history                ?? $this->history,
            historyIndex:           $historyIndex           ?? $this->historyIndex,
            historyLimit:           $historyLimit           ?? $this->historyLimit,
            historyDraft:           $historyDraftClear ? null : ($historyDraft ?? $this->historyDraft),
            validateOn:             $validateOn             ?? $this->validateOn,
            restrict:               $restrict               ?? $this->restrict,
            keyOverrides:           $keyOverrides           ?? $this->keyOverrides,
            maskPattern:            $maskPattern            ?? $this->maskPattern,
            maskPreviousEchoChar:   $maskPreviousEchoChar   ?? $this->maskPreviousEchoChar,
        );
    }

    /**
     * Navigate up in history (show older entry).
     * History is indexed from oldest (0) to newest (n-1).
     * UP goes from newest towards oldest. The first UP stores the
     * in-progress line as the draft so navigation can never
     * destroy it.
     *
     * @return array{0:TextInput, 1:?\Closure}
     */
    private function historyNavigateUp(): array
    {
        if ($this->history === []) {
            return [$this, null];
        }
        $count = count($this->history);
        // historyIndex starts at -1 (not browsing). After first UP, it becomes
        // $count - 1 (newest entry). Subsequent UP decrements towards 0 (oldest).
        if ($this->historyIndex === -1) {
            // First UP: go to newest (last element)
            $nextIndex = $count - 1;
        } else {
            $nextIndex = $this->historyIndex - 1;
            if ($nextIndex < 0) {
                $nextIndex = 0; // Stay at oldest
            }
        }
        $entry = $this->history[$nextIndex];
        return [
            $this->mutate(
                value: $entry,
                cursorPos: mb_strlen($entry, 'UTF-8'),
                historyIndex: $nextIndex,
                // The first Up captures the line the user was writing;
                // later Ups carry it (the null param threads the existing draft).
                historyDraft: $this->historyIndex === -1 ? $this->value : null,
            ),
            null,
        ];
    }

    /**
     * Navigate down in history (show newer entry).
     * DOWN goes from oldest towards newest.
     *
     * @return array{0:TextInput, 1:?\Closure}
     */
    private function historyNavigateDown(): array
    {
        if ($this->history === []) {
            return [$this, null];
        }
        $count = count($this->history);
        if ($this->historyIndex === -1) {
            // Wasn't browsing history, stay at current
            return [$this, null];
        }
        $nextIndex = $this->historyIndex + 1;
        if ($nextIndex >= $count) {
            // Past the newest - back to the line the user was writing
            // Before navigation started (shell parity; an empty
            // draft restores exactly the old clear-to-empty behavior).
            $draft = $this->historyDraft ?? '';
            return [
                $this->mutate(historyIndex: -1, value: $draft, cursorPos: mb_strlen($draft, 'UTF-8'), historyDraftClear: true),
                null,
            ];
        }
        $entry = $this->history[$nextIndex];
        return [
            $this->mutate(
                value: $entry,
                cursorPos: mb_strlen($entry, 'UTF-8'),
                historyIndex: $nextIndex,
            ),
            null,
        ];
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}
