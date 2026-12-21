<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Handler;

use SugarCraft\Core\Util\Width;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Charset\Charsets;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Cursor\Cursor;
use SugarCraft\Vterm\Hyperlink\Hyperlink;
use SugarCraft\Vterm\Msg\FocusInMsg;
use SugarCraft\Vterm\Msg\FocusOutMsg;
use SugarCraft\Vterm\Mode\Mode;
use SugarCraft\Vterm\Mode\MouseEncoding;
use SugarCraft\Vterm\Rendition;
use SugarCraft\Vterm\Theme;
use SugarCraft\AnsiParser\Parser\Handler;
use SugarCraft\AnsiParser\Parser\SosPmApcKind;
use SugarCraft\AnsiParser\Parser\SubparamsAwareHandler;
use SugarCraft\Vterm\Screen\Scrollback;
use SugarCraft\Vterm\Sgr\Sgr;

/**
 * Default {@see Handler} implementation: mutates a Buffer + Cursor +
 * Sgr + Mode triple in response to parser actions.
 *
 * State is held as public mutable references so {@see \SugarCraft\Vterm\Terminal\Terminal}
 * (or a test harness) can read it back after `feed()`. Sub-handlers
 * (SgrHandler, CursorHandler, EraseHandler, ScrollHandler, ModeHandler)
 * are stateless and receive parser params.
 *
 * Holds optional saved-main state for the alt-screen swap (DEC 1049):
 * when alt mode is entered, the current Buffer/Cursor/Sgr move into the
 * `saved*` fields and a fresh blank Buffer takes the active slot.
 */
final class ScreenHandler implements SubparamsAwareHandler
{
    public Buffer $buffer;
    public Cursor $cursor;
    public Sgr $sgr;
    public Mode $mode;
    public ?string $windowTitle = null;
    public Scrollback $scrollback;

    /** @var array<int, Color> Indexed palette overrides set via OSC 4. */
    public array $palette = [];

    /**
     * OSC 10/11/12 live state: a SET stores here, a `?` query answers from
     * here (unset answers the initial slot through {@see Theme::rgb()}).
     * The renderer keeps painting the construction-time theme — this state
     * exists so queries have a truth to report and hosts can read what a
     * program set, the same frame as the {@see self::$palette} overrides.
     */
    public ?Color $defaultForeground = null;

    public ?Color $defaultBackground = null;

    public ?Color $cursorColor = null;

    /** Active OSC 8 hyperlink — attached to every cell printed while non-null. */
    public ?Hyperlink $currentHyperlink = null;

    /** @var list<array{kind: string, selection: string, payload?: string}> */
    public array $clipboardEvents = [];

    /** @var array<int, bool> Active tab stops, keyed by column. */
    public array $tabStops;

    /**
     * Focus events recorded when DECSET 1004 is active (CSI I / CSI O).
     *
     * @var list<FocusInMsg|FocusOutMsg>
     */
    public array $focusEvents = [];

    /**
     * Bell characters (BEL 0x07) seen since construction.
     *
     * The emulator swallows no bytes silently any more than it must — a
     * terminal application's attention cue was disappearing down a black
     * hole with no affordance for an embedder to surface it. This is a
     * monotonic session-level counter, deliberately NOT reset by RIS:
     * a bell is a UI cue about the stream, not screen state, and a
     * full-screen reset must not retro-erase a cue that was already owed
     * to the user. (Emulator path only — the renderer discards BEL inside
     * sugar-ansi-parser's HandlerAdapter before any sink sees it.)
     */
    public int $bells = 0;

    /**
     * Optional live-notification sink for focus events —
     * invoked with the SAME message instance that was appended to
     * {@see self::$focusEvents}, immediately after the append. Null by
     * default, so array-polling consumers are untouched.
     */
    private readonly ?\Closure $onFocusEvent;

    /**
     * DECAWM wrap-through ("phantom") flag — a glyph has landed in the
     * last column and the advance to (row+1, 0) is deferred until the
     * next graphic print consumes it.
     *
     * Lives on the handler, not the Cursor, mirroring
     * `charmbracelet/x/vt Emulator.atPhantom` (emulator.go L72-74).
     * Cleared by CR, LF/IND, BS, every CSI cursor movement, DECRC, ECH,
     * IL/DL, RIS/DECSTR and resize; DELIBERATELY preserved by RI/back-index,
     * tabs (HT/CHT/CBT), ED/EL and query reports — exactly the xterm
     * roster (see vt/cc.go "This does not reset the phantom state").
     * The flag itself is set by GEOMETRY after any print, not gated on
     * the mode, so DECAWM can be re-enabled mid-wrap and the deferred
     * advance resumes (xterm overwrite-then-wrap DECAWM semantics).
     *
     * IL/DL homing deliberately DROPS the phantom (charmbracelet's
     * setCursorX(0,true) keeps it, but a phantom armed at the old right
     * margin is meaningless at column 0 and keeping it shifts whole
     * lines — see InsertDeleteLinesTest).
     *
     * @see https://vt100.net/docs/vt510-rm/chapter4.html (DECAWM)
     * @see xterm ctlseqs "DECAWM" wraparound paragraph
     */
    public bool $wrapPending = false;

    /**
     * ECMA-48 colon-continuation flags the parser PUSHED for the sequence
     * currently being dispatched, via {@see SubparamsAwareHandler::setSubparams()}
     * immediately before each CSI/DCS dispatch. SGR needs them to tell
     * `CSI 4 : 3 m` (curly underline) from `CSI 4 ; 3 m` (underline +
     * italic), because sugar-ansi-parser flattens both to [4, 3]. Null — nothing
     * ever pushed, e.g. direct construction with a manual dispatch loop —
     * keeps SGR's historical next-slot peek.
     *
     * Fresh per sequence by contract; never read outside a dispatch.
     *
     * @var list<bool>|null
     */
    private ?array $subparams = null;

    /**
     * {@inheritDoc}
     *
     * @param list<bool> $subparams
     */
    public function setSubparams(array $subparams): void
    {
        $this->subparams = $subparams;
    }

    /**
     * Query→reply channel: answer strings produced by DA1/DA2/DSR-CPR/
     * DECRQM/XTWINOPS requests, in request order. The {@see
     * \SugarCraft\Vterm\Terminal\Terminal} facade either forwards each
     * reply to a `feed()` callback or drains them via `replies()`.
     *
     * @var list<string>
     */
    public array $replies = [];

    /**
     * Optional DCS passthrough sink (sixel payloads and friends). The
     * parser already consumes a DCS string through its ST terminator, so
     * the payload never touches the grid; this slot only decides whether
     * a listener gets to see it. A string return is queued on the reply
     * ring (the DECRQSS answer shape); null — the default — keeps the
     * historical silent drop, byte for byte.
     */
    public ?\Closure $onDcs = null;

    /**
     * Running total of strlen() over the entries currently resident in
     * $replies. External drains clear the ring through the public
     * property, which never decrements this field — the first push after
     * such a drain re-seeds it, so the counter self-heals. Rank 75: the
     * per-reply array_sum() over a 1024-entry ring is gone.
     */
    private int $replyResidentBytes = 0;

    /**
     * Backlog cap for {@see $replies}: hostile streams (sugar-pty renders
     * untrusted program output) can spam queries nobody drains, and a
     * pull queue has no io.Pipe-style write blocking. Drop-oldest ring.
     * Entry count alone is not a memory bound — every ring is ALSO
     * capped by {@see self::MAX_RING_BYTES} resident payload bytes.
     */
    private const MAX_REPLIES = 1024;

    /**
     * Shared backlog cap for the two event logs ({@see $clipboardEvents},
     * {@see $focusEvents}): drop-oldest rings, same shape as MAX_REPLIES.
     * Both logs are fed by hostile streams — OSC 52 self-arms the clipboard
     * log without any consumer opt-in, and DECSET 1004 arms the focus log —
     * and a pull accessor has no back-pressure, so the ceiling is a library
     * memory guarantee rather than a consumer courtesy. Focus messages
     * carry no payload, so for that log the count cap alone binds.
     */
    private const MAX_EVENTS = 1024;

    /**
     * Resident-payload budget per ring (replies, clipboard): once the
     * stored bytes exceed 2 MiB the oldest entries are evicted until the
     * ring fits again, so an attacker writing megabyte OSC 52 payloads
     * cannot hold the backlog open past a bounded size. Evict-whole-entries
     * (never truncate): matches the drop-oldest precedent and loses no
     * half records. A single entry larger than the budget may sit alone —
     * the bound is on accumulated backlog, and the parser's 64 KiB string
     * ceiling already caps one payload's size in practice.
     */
    private const MAX_RING_BYTES = 2 * 1024 * 1024;

    /** Entries evicted from {@see $replies} by the ring ceilings. */
    private int $replyDrops = 0;

    /**
     * Ceiling for the DEC 2026 synchronized-output mutation queue. Past it
     * the queue is FLUSHED to the grid and collecting resumes: under
     * adversarial pressure a bounded partial repaint beats an unbounded
     * buffer (the window's all-or-nothing atomicity is surrendered only
     * when the attacker forces the ceiling).
     */
    private const MAX_SYNC_MUTATIONS = 16384;

    /**
     * SCS designation state: G0..G3 charset bytes ('B', '0', 'U', …).
     *
     * @var array{0: string, 1: string, 2: string, 3: string}
     *
     * @see ECMA-48 §25 designation; xterm ctlseqs SCS (ESC ( ) * +)
     */
    public array $charsets = [Charsets::ASCII, Charsets::ASCII, Charsets::ASCII, Charsets::ASCII];

    /** Which designations occupy GL: 0 = G0 (SI/LS0), 1 = G1 (SO/LS1). */
    public int $gl = 0;

    /** Pending SS2/SS3 single shift (2, 3) or null — applies to one graphic only. */
    public ?int $singleShift = null;

    /** Cell width in pixels reported by XTWINOPS 16t/14t (emulator has no font). */
    public int $cellWidthPx = 8;

    /** Cell height in pixels reported by XTWINOPS 16t/14t (emulator has no font). */
    public int $cellHeightPx = 16;

    /** Top row of the DECSTBM scroll region (0-indexed inclusive). */
    public int $scrollRegionTop = 0;

    /** Bottom row of the DECSTBM scroll region (0-indexed inclusive). */
    public int $scrollRegionBottom;

    private ?Buffer $savedBuffer = null;
    private ?Cursor $savedCursor = null;
    private ?Sgr $savedSgr = null;

    /** Per-screen phantom flag carried across alt-screen swaps (xterm keeps _wrapnext per screen). */
    private ?bool $savedWrapPending = null;

    /**
     * AUX alt-screen slot companions (DEC 1049): the SCS designations, GL
     * invocation and DECOM state riding alongside the saved cursor/pen, so
     * leaving the alt screen restores the FULL rendition context the VT500
     * DECSC-style save implies, not just position + colour.
     *
     * @var array{0: string, 1: string, 2: string, 3: string}|null
     */
    private ?array $savedCharsets = null;
    private ?int $savedGl = null;
    private ?bool $savedOriginMode = null;

    /**
     * Per-screen DECSTBM region parked across the DEC 1049 swap, beside the
     * {@see $savedOriginMode} it belongs with: the alt screen starts on the
     * full margins and a DECSTBM issued inside alt does not leak back to the
     * main screen on exit.
     */
    private ?int $savedScrollRegionTop = null;
    private ?int $savedScrollRegionBottom = null;

    /**
     * GENERAL save slot (VT500 §DECSC/§DECRC): the ESC 7/ESC 8 and CSI s/CSI u
     * pair — ONE slot, deliberately shared, exactly as xterm merges DECSC and
     * the SCO extended-cursor save. The position half lives on the Cursor
     * itself (`savedRow`/`savedCol` via {@see Cursor::save()}); these fields
     * complete the VT500 snapshot with the active SGR rendition, the GL/GR
     * charset designations and the origin mode. `null` in {@see $generalSavedSgr}
     * means "never saved" — DECRC then degrades to the historical position-only
     * no-op instead of conjuring defaults.
     *
     * Independent of the AUX alt-screen slot above: the 1049 swap never
     * restores or consumes these as ITS state — it only parks/unparks them
     * alongside the Cursor's position half so each screen owns its own
     * DECSC slot, exactly as xterm's per-screen `saved_cursor` does.
     */
    private ?Sgr $generalSavedSgr = null;
    /** @var array{0: string, 1: string, 2: string, 3: string}|null */
    private ?array $generalSavedCharsets = null;
    private ?int $generalSavedGl = null;
    private ?bool $generalSavedOriginMode = null;

    /**
     * The GENERAL slot's rendition companions parked while an alt screen is
     * active. The DECSC save is PER SCREEN (xterm indexes its saved cursor
     * by screen buffer): entering the alt screen hands DECRC a slot
     * belonging to that screen — the fresh Cursor's, position half starting
     * empty — not the main screen's. These fields mirror that by stashing
     * the main screen's companions for the duration; the position half
     * already lives on the Cursor objects being swapped. Unlike xterm (whose
     * alt-slot save lingers after exit), the in-alt save is discarded when
     * the alt screen dies — same hygiene as the alt buffer itself.
     *
     * @var null|array{0: ?Sgr, 1: array{0: string, 1: string, 2: string, 3: string}|null, 2: ?int, 3: ?bool}
     */
    private ?array $parkedGeneral = null;

    /**
     * Synchronized-output (DEC 2026) mutation queue.
     * When $mode->syncUpdate is true, all buffer mutations are held here
     * and flushed atomically when the mode is disabled.
     *
     * @var list<array{row: int, col: int, cell: Cell}>
     */
    private array $pendingMutations = [];

    private SgrHandler $sgrHandler;
    private CursorHandler $cursorHandler;
    private EraseHandler $eraseHandler;
    private ScrollHandler $scrollHandler;
    private ModeHandler $modeHandler;
    private OscHandler $oscHandler;
    private TabHandler $tabHandler;

    /**
     * @param ?Cursor $cursor Injected cursor state, or a fresh homed one.
     * @param ?Mode $mode Injected mode state, or a fresh power-on one.
     *
     * `Cursor::$shape` and `Mode::$cursorShape` are a PAIR — the DECSCUSR
     * handler writes both from one escape (see {@see self::csiDispatch()},
     * case 'q') and every rebuild in this class keeps them equal. Because
     * the two are independent optional parameters, nothing about their types
     * enforces that, so a caller could inject `cursor: new Cursor(shape: 5)`
     * with no `$mode` and start life diverged (5 vs 0). The half that was NOT
     * injected therefore follows the half that was, so the pair is consistent
     * from construction onward. When BOTH are supplied they are taken
     * verbatim — an explicit pair is the caller's own statement of intent,
     * and the next `CSI Ps SP q` resyncs it anyway. The invariant this
     * establishes is upheld by every path the handler itself takes; it is not
     * enforced against an outside writer, because `$cursor` and `$mode` are
     * public properties and {@see \SugarCraft\Vterm\Terminal\Terminal::withCursor()}
     * / {@see \SugarCraft\Vterm\Terminal\Terminal::withMode()} assign one half
     * without reconciling the other (both `@internal`, no in-tree caller).
     */
    public function __construct(
        Buffer $buffer,
        ?Cursor $cursor = null,
        ?Sgr $sgr = null,
        ?Mode $mode = null,
        ?Scrollback $scrollback = null,
        ?\Closure $onFocusEvent = null,
    ) {
        $this->onFocusEvent = $onFocusEvent;
        $this->buffer = $buffer;
        $this->cursor = $cursor ?? new Cursor();
        $this->sgr = $sgr ?? Sgr::empty();
        $this->mode = $mode ?? new Mode();
        if ($cursor !== null && $mode === null) {
            $this->mode = $this->mode->withCursorShape($cursor->shape);
        } elseif ($mode !== null && $cursor === null) {
            $this->cursor = $this->cursor->withShape($mode->cursorShape);
        }
        $this->scrollback = $scrollback ?? new Scrollback();
        $this->sgrHandler = new SgrHandler();
        $this->cursorHandler = new CursorHandler();
        $this->eraseHandler = new EraseHandler();
        $this->scrollHandler = new ScrollHandler();
        $this->modeHandler = new ModeHandler();
        $this->oscHandler = new OscHandler();
        $this->tabHandler = new TabHandler();
        $this->tabStops = TabHandler::defaults($buffer->cols);
        $this->scrollRegionTop = 0;
        $this->scrollRegionBottom = $buffer->rows - 1;
    }

    public function printChar(string $rune): void
    {
        $rune = $this->translateRune($rune);

        $r = $this->cursor->row;
        $c = $this->cursor->col;

        if ($r < 0 || $r >= $this->buffer->rows) {
            return;
        }

        $width = Width::string($rune);
        if ($width <= 0) {
            // Zero-width: combining marks, ZWJ, ZWNJ, variation selectors, etc.
            // Width::string() correctly classifies all zero-width Unicode marks,
            // including U+0300-U+036F, U+1DC0-U+1DFF, U+20D0-U+20FF, U+FE00-FE0F,
            // U+FE20-U+FE2F, and zero-width joiners.
            $this->attachCombiningChar($rune);
            return;
        }

        // DECAWM wrap-through: a graphic landed in the last column deferred
        // its advance; the NEXT graphic consumes it here — move to (row+1, 0)
        // (scrolling at the region bottom) before writing. Mirrors xterm:
        // the wrap decision is made when the next character arrives, so a
        // cursor-position query, erase, or movement in between sees the
        // cursor still in the last column.
        if ($this->wrapPending && $this->mode->autoWrap) {
            $this->cursor = $this->lineFeedNext();
            $r = $this->cursor->row;
            $c = $this->cursor->col;
        }

        // If the char doesn't fit at all (too wide even at col 0), clamp.
        if ($c + $width > $this->buffer->cols) {
            if ($this->mode->autoWrap) {
                $this->cursor = $this->lineFeedNext();
                $r = $this->cursor->row;
                $c = $this->cursor->col;
                // If still doesn't fit after wrap, clamp.
                if ($c + $width > $this->buffer->cols) {
                    $this->cursor = $this->cursor->withCol($this->buffer->cols - 1);
                    $this->wrapPending = false;
                    return;
                }
            } else {
                // No wrap available: the wide glyph is discarded (nothing
                // is written, cursor parks on the last column). The phantom
                // flag is untouched — xterm's cursor_off recomputes it only
                // when a cell is actually painted.
                $this->cursor = $this->cursor->withCol($this->buffer->cols - 1);
                return;
            }
        }

        // A graphic printed onto a line already carrying a DEC "hash" line
        // rendition inherits it: the stamp lives on the cells (so it scrolls
        // with the content), and re-writing one must not silently drop it.
        // Mirror of the renderer's {@see \SugarCraft\Vterm\Parser\CsiHandlerImpl::printable()}.
        $rendition = $this->buffer->cell($r, $c)->rendition;

        // DECDWL (`ESC # 6`) draws this line double-width: while the rendition
        // is DoubleWidth a single-cell glyph claims one extra column (a base +
        // continuation), and only when the pair still fits — at the right
        // margin the glyph stays single-cell so the phantom-wrap geometry is
        // untouched. Identical rule to the renderer path.
        $extra = $rendition === Rendition::DoubleWidth && $c + $width + 1 <= $this->buffer->cols ? 1 : 0;

        // The new glyph claims columns [c, c+width+extra-1]; any OLD wide pair
        // only half-covered by that span loses its exposed partner half-cell
        // first, while the old grid is still readable.
        $this->eraseWidePartners($r, $c, $c + $width + $extra - 1);

        $cell = new Cell(
            grapheme: $rune,
            sgr: $this->sgr,
            rendition: $rendition,
            hyperlink: $this->currentHyperlink,
        );
        $this->putCell($r, $c, $cell);
        for ($i = 1; $i < $width; $i++) {
            $this->putCell($r, $c + $i, Cell::continuation($cell));
        }
        for ($i = 0; $i < $extra; $i++) {
            $this->putCell($r, $c + $width + $i, Cell::continuation($cell));
        }

        // Deferred wrap (xterm `cursor_off` semantics): the cursor parks on
        // the last column with the wrap flag set instead of advancing a full
        // line; the advance happens on the next graphic print. The flag is
        // set by GEOMETRY alone so a DECAWM toggle mid-wrap behaves like
        // xterm — printing with ?7l overwrites the last cell (the flag
        // re-arms), and re-enabling ?7h resumes the deferred wrap.
        $nextCol = $c + $width + $extra;
        $this->cursor = $this->cursor->withCol(min($this->buffer->cols - 1, $nextCol));
        $this->wrapPending = $nextCol >= $this->buffer->cols;
    }

    public function execute(int $byte): void
    {
        match ($byte) {
            0x07 => $this->bells++,         // BEL — counted, not printed
            0x08 => $this->backspace(),
            0x09 => $this->horizontalTab(),
            // SO (LS1) / SI (LS0): shift G1 / G0 into GL. ECMA-48 NISO/LS0;
            // xterm treats them as G1→GL / G0→GL (SI=0x0F selects G0).
            0x0E => $this->gl = 1,
            0x0F => $this->gl = 0,
            0x0A, 0x0B, 0x0C => $this->lineFeed(),
            0x0D => $this->carriageReturn(),
            0x84 => $this->index(),         // IND (C1)
            0x85 => $this->nextLine(),       // NEL (C1)
            0x88 => $this->setTabStop(),     // HTS (C1)
            0x8D => $this->reverseIndex(),   // RI  (C1)
            0x8E => $this->singleShift = 2,  // SS2 — G2 for the next graphic
            0x8F => $this->singleShift = 3,  // SS3 — G3 for the next graphic
            default => null,
        };
    }

    public function csiDispatch(int $final, array $params, int $prefix, int $intermediate): void
    {
        $finalChar = chr($final);

        // Handle focus events first (CSI I / CSI O) when DECSET 1004 is active.
        if ($finalChar === 'I' && $this->mode->reportFocusEvents) {
            $msg = new FocusInMsg();
            $this->pushEvent($this->focusEvents, $msg);
            if ($this->onFocusEvent !== null) {
                ($this->onFocusEvent)($msg);
            }
            return;
        }
        if ($finalChar === 'O' && $this->mode->reportFocusEvents) {
            $msg = new FocusOutMsg();
            $this->pushEvent($this->focusEvents, $msg);
            if ($this->onFocusEvent !== null) {
                ($this->onFocusEvent)($msg);
            }
            return;
        }

        switch ($finalChar) {
            case 'm':
                $this->sgr = $this->sgrHandler->apply($params, $this->sgr, $this->subparams);
                return;
            case 'A': case 'B': case 'C': case 'D': case 'E': case 'F': case 'G':
            case 'H': case 'd': case 'f':
                $this->cursor = $this->cursorHandler->apply(
                    $final,
                    $params,
                    $this->cursor,
                    $this->buffer,
                    $this->scrollRegionTop,
                    $this->scrollRegionBottom,
                    $this->mode->originMode,
                );
                // A graphic-position change disarms the deferred wrap
                // (xterm reset_wrapnext).
                $this->wrapPending = false;
                return;
            case 's':
            case 'u':
                // Private-marker forms are NOT the SCO aliases. xterm switches
                // the whole final-byte table on a `?` marker (VTPrsTbl.c:558
                // `?` = CASE_DEC_STATE → charproc.c:3898-3900 parsestate =
                // dec_table), where 's' saves the DEC private MODE settings
                // (VTPrsTbl.c:4195 CASE_XTERM_SAVE → charproc.c:6209-6210 →
                // savemodes(), "process xterm private modes save",
                // charproc.c:8049-8053) — a feature this emulator does not
                // model, a deliberate gap — and 'u' is ignored outright
                // (VTPrsTbl.c:4198 CASE_GROUND_STATE). tmux agrees by
                // table miss: its CSI entries carry ('s', "") and ('u', "")
                // only (input.c:345,347), marker bytes 0x3c-0x3f collect into
                // the key's interm_buf (input.c:577), and a miss returns
                // before the switch (input.c:1483-1487). So `CSI ? u` — the
                // kitty keyboard-capability QUERY — must be inert here: no
                // cursor move, no GENERAL-slot touch. (We still do not answer
                // it: no kitty reply channel, by design.) Intermediate bytes
                // are deliberately NOT gated on this pair — `CSI SP s`/`CSI !
                // s` still save here, inert in both refs (xterm csi_sp_table
                // 's' = GROUND, VTPrsTbl.c:1920; csi_ex_table VTPrsTbl.c:1271;
                // tmux strcmp miss, input.c:771-779): the marked finals are
                // the query hazard this gate answers.
                if ($prefix !== 0) {
                    return;
                }
                // CSI s / CSI u — SCO save/restore-cursor aliases of DECSC/
                // DECRC: same GENERAL slot as ESC 7/8, and the phantom cell
                // survives the snapshot (it is DECRC that clears on the way
                // back). `CSI Ps s` / `CSI Ps u` (params, NO SP intermediate)
                // stay save/restore: xterm routes them to the very same
                // ANSI_SC/ANSI_RC cases (VTPrsTbl.c:623,626) — it merely
                // no-ops the non-default param spelling via only_default()
                // (charproc.c:4899,4912-4913 + 2219-2223; xterm's LR-margin
                // DECSLRM branch at charproc.c:4885-4898 is not modelled —
                // sugar-vterm has no DECLRMM) — while tmux ignores the param
                // (input.c:1820-1831 → input_save_state/input_restore_state,
                // input.c:849-871). Never a cursor shape: DECSCUSR needs the
                // SP intermediate + 'q' (xterm csi_sp_table, VTPrsTbl.c:1917-
                // 1918; tmux input.c:342 `{ 'q', " ", INPUT_CSI_DECSCUSR }`),
                // handled by the `case 'q'` arm below — following tmux here
                // keeps the request in save/restore, silently swallowed.
                if ($finalChar === 's') {
                    $this->saveCursor();
                } else {
                    $this->restoreCursor();
                }
                return;
            case 'K': case 'J': case 'X': case 'P': case '@':
                if ($finalChar === 'J' && ($params[0] ?? -1) === 3 && $intermediate === 0
                    && ($prefix === 0 || $prefix === 0x3F /* '?' — xterm routes ED by Ps, private marker immaterial */)) {
                    // ED 3 — "clear scrollback": the ring drains, the
                    // visible screen and cursor are untouched. Extra params
                    // (`CSI 3 ; Ps J`) are ignored — xterm has no defined
                    // second param for ED 3. Xterm-side nuance NOT modelled:
                    // xterm gates this branch on its `eraseSavedLines`
                    // resource (default true; when false the sequence is a
                    // total no-op) — this emulator has no scrollback-retention
                    // setting, so the ring alone is the whole of the
                    // scrollback feature and the clear always applies.
                    // (candy-vcr VtParityTest: renderer has no ring at all.)
                    // The drain is immediate even inside a DEC 2026 window —
                    // the ring is history, not screen state, and has no
                    // queue slot.
                    $this->scrollback->clear();
                    return;
                }
                // Synchronized output (DEC 2026): erases must join the REAL
                // pending queue BY REFERENCE. Passing the array by value —
                // the historical bug — made EraseHandler append into a
                // throw-away copy, so every ED/EL/ECH/DCH/ICH issued inside
                // a `CSI ?2026h … CSI ?2026l` window silently vanished on
                // flush. Queue-ordering is preserved relative to queued
                // putCell/attachCombiningChar mutations.
                if ($this->mode->syncUpdate) {
                    // By-reference queue hand: passed through a local so
                    // phpstan models the append-only write-back at its true
                    // (list) shape; the ?? fold is dead in practice —
                    // EraseHandler only appends, never nulls the queue.
                    $pending = $this->pendingMutations;
                    $this->eraseHandler->apply($final, $params, $this->buffer, $this->cursor, $this->sgr, $pending);
                    $this->pendingMutations = $pending ?? $this->pendingMutations;
                    // Erases append through EraseHandler's own hand, past the
                    // queueMutation() choke — enforce the ceiling here too.
                    // A hostile ED-3/DCH storm lands a partial flush instead
                    // of growing the queue without bound.
                    if (\count($this->pendingMutations) >= self::MAX_SYNC_MUTATIONS) {
                        $this->flushPendingMutations();
                    }
                } else {
                    $this->eraseHandler->apply($final, $params, $this->buffer, $this->cursor, $this->sgr);
                }
                // ECH erases from the phantom cell forward → disarm; EL/ED
                // never touch the wrap flag (xterm leaves _wrapnext alone).
                if ($finalChar === 'X') {
                    $this->wrapPending = false;
                }
                return;
            case 'S': case 'T':
                $first = $params[0] ?? -1;
                $count = $first === -1 ? 1 : max(1, $first);
                if ($finalChar === 'S') {
                    $this->scrollUp($count);
                } else {
                    $this->scrollDown($count);
                }
                return;
            case 'L':
                // IL — insert lines (ECMA-48 8.4.15). Only inside DECSTBM;
                // no scrollback push (xterm: region-internal shift).
                if ($prefix === 0 && $intermediate === 0) {
                    $this->insertLines($params);
                }
                return;
            case 'M':
                // DL — delete lines (ECMA-48 8.4.10).
                if ($prefix === 0 && $intermediate === 0) {
                    $this->deleteLines($params);
                }
                return;
            case 'r':
                $this->setScrollRegion($params);
                return;
            case 'c':
                // DA — Device Attributes. CSI c = DA1, CSI > c = DA2.
                $this->deviceAttributes($prefix, $params);
                return;
            case 'n':
                // DSR — Device Status Report: 5 = terminal OK, 6 = CPR.
                // DECXCPR (CSI ? 6 n) is not modelled — silent, like xterm
                // built without the decCPRRequests resource.
                if ($prefix === 0) {
                    $this->deviceStatus($params);
                }
                return;
            case 't':
                // XTWINOPS window manipulation queries (14t/16t/18t answered).
                if ($prefix === 0) {
                    $this->windowOps($params);
                }
                return;
            case 'p':
                if ($intermediate === ord('!') && $prefix === 0) {
                    $this->softReset();          // DECSTR — CSI ! p
                } elseif ($intermediate === ord('$')) {
                    $this->requestMode($params, $prefix); // DECRQM — CSI Ps $ p
                }
                return;
            case 'I': case 'Z':
                $this->cursor = $this->cursor->withCol(
                    $this->tabHandler->applyCsi($final, $params, $this->cursor->col, $this->tabStops, $this->buffer->cols),
                );
                return;
            case 'g':
                $mode = $params[0] ?? -1;
                $this->tabStops = $this->tabHandler->clear($mode === -1 ? 0 : $mode, $this->cursor->col, $this->tabStops);
                return;
            case 'q':
                // DECSCUSR — cursor shape (CSI Ps SP q). Ps is stored verbatim:
                // a non-conformant value (e.g. `CSI 9 SP q`) is kept as given
                // rather than ignored the way xterm's switch drops it. Both
                // fields still receive the same number, so the pair invariant
                // survives; only the 0-6 vocabulary in CursorShape is unenforced.
                // intermediate 0x20 = space (SP), final = 'q' (0x71).
                if ($intermediate === ord(' ') && $prefix === 0) {
                    $shape = $params[0] ?? 0;
                    $this->cursor = $this->cursor->withShape($shape);
                    $this->mode = $this->mode->withCursorShape($shape);
                }
                return;
            case 'h':
                if ($prefix === ord('?')) {
                    $wasSync = $this->mode->syncUpdate;
                    $this->modeHandler->apply($params, true, $this);
                    // DEC 2026 sync-update: flush pending mutations when
                    // exiting synchronized mode (was on, now off).
                    if ($wasSync && !$this->mode->syncUpdate) {
                        $this->flushPendingMutations();
                    }
                }
                return;
            case 'l':
                if ($prefix === ord('?')) {
                    $wasSync = $this->mode->syncUpdate;
                    $this->modeHandler->apply($params, false, $this);
                    // DEC 2026 sync-update: flush pending mutations when
                    // exiting synchronized mode (was on, now off).
                    if ($wasSync && !$this->mode->syncUpdate) {
                        $this->flushPendingMutations();
                    }
                }
                return;
            default:
                return;
        }
    }

    public function escDispatch(int $final, int $intermediate): void
    {
        // ESC # <final> — DEC's private "hash" family, decoded BEFORE the
        // SCS designation fallback: '#' (0x23) is NOT a charset designator,
        // so letting it reach designate() would silently swallow DECALN.
        // Authoritative encoding is `ESC # 8` — VT510 ch.4 ("ESC # 8 invokes
        // the Screen Alignment test"), DEC ansicode.txt "#8 DECALN", and the
        // vttest vector decaln(){ esc("#8"); }. NOTE FOR FUTURE READERS: the
        // `ESC [ # 8` spelling that circulates in some references is a
        // misquote — after `ESC [`, '#' enters xterm's separate palette-stack
        // substate (csi_hash_table[] = the XT{PUSH,POP,REPORT}-COLORS family
        // `CSI # P/Q/R/S`) where '8' is a collected digit, not a final; no
        // surveyed emulator dispatches DECALN from a CSI form and the
        // sugar-ansi-parser transition table we mirror agrees. Do not "fix" the
        // parser for it. The DEC line-rendition family `ESC # 3`/`# 4` (DECDHL
        // double-height top/bottom), `ESC # 5` (DECSWL single) and `ESC # 6`
        // (DECDWL double-width) are implemented via {@see setLineRendition()};
        // any OTHER `#` final still falls through to designate(), preserving
        // its historical silent-ignore exactly.
        // (The sugar-ansi-parser parser keeps a SINGLE intermediate byte, last-wins,
        // so the malformed double-intermediate stream `ESC ( # 8` arrives as
        // ('8', '#') and now runs DECALN where it used to be ignored — an
        // accepted consequence of mirroring the upstream table; xterm ignores
        // it, garbage streams are the only way to send it.)
        if ($intermediate === 0x23 /* '#' */) {
            match ($final) {
                0x33 /* '3' */ => $this->setLineRendition(Rendition::DoubleTop),     // DECDHL top half
                0x34 /* '4' */ => $this->setLineRendition(Rendition::DoubleBottom),  // DECDHL bottom half
                0x35 /* '5' */ => $this->setLineRendition(Rendition::None),          // DECSWL single width/height
                0x36 /* '6' */ => $this->setLineRendition(Rendition::DoubleWidth),   // DECDWL double width
                0x38 /* '8' */ => $this->displayAlignmentTest(),                      // DECALN
                default => $this->designate($intermediate, $final),
            };
            return;
        }

        if ($intermediate !== 0) {
            $this->designate($intermediate, $final);
            return;
        }

        match ($final) {
            0x37 /* '7' */ => $this->saveCursor(),
            0x38 /* '8' */ => $this->restoreCursor(),
            0x44 /* 'D' */ => $this->index(),
            0x45 /* 'E' */ => $this->nextLine(),
            0x48 /* 'H' */ => $this->setTabStop(),
            0x4D /* 'M' */ => $this->reverseIndex(),
            0x63 /* 'c' */ => $this->hardReset(), // RIS — full reset to power-on
            // LS2 / LS3 locking shifts into GL (ECMA-48, mirrors
            // charmbracelet x/vt handlers.go RegisterEscHandler 'n'/'o').
            0x6E /* 'n' */ => $this->gl = 2,
            0x6F /* 'o' */ => $this->gl = 3,
            // ESC F = S7C1T (ECMA-48): switch the C1 transmission form.
            // This emulator receives BOTH (the parser dispatches
            // 0x84/0x85/0x8D C1 bytes and their ESC-7bit equivalents
            // alike), so acceptance is a documented no-op.
            0x46 /* 'F' */ => null,
            // ESC G = the legacy SCO idiom "DEC Special Graphics into
            // GL" (deliverable 4): designate '0' on G0 and hang it in GL.
            0x47 /* 'G' */ => $this->decSpecialGl(),
            default => null,
        };
    }

    /** ESC G — DEC Special Graphics designated straight into GL (SCO hardware idiom). */
    private function decSpecialGl(): void
    {
        $this->designate(0x28 /* '(' */, ord('0'));
        $this->gl = 0;
    }

    /**
     * DECSC — ESC 7 / CSI s: snapshot the GENERAL save slot.
     *
     * VT500 §DECSC saves cursor position, active SGR rendition, the
     * G0..G3 charset designations (SCS state) and DECOM. The position
     * half rides on the Cursor value object (`savedRow`/`savedCol`); the
     * remaining three halves land in the `generalSaved*` fields. DECALN
     * preserves this whole slot, but DECSTR OVERWRITES it with home and
     * re-saves the companions from the post-reset default state — xterm's
     * DECSTR branch issues `CursorSave` then forces `sc[whichBuf].row/.col`
     * to 0 (`charproc.c:14559-14561`); see {@see self::softReset()}. The AUX
     * alt-screen slot is untouched — the two saves are independent.
     */
    private function saveCursor(): void
    {
        $this->cursor = $this->cursor->save();
        $this->generalSavedSgr = $this->sgr;
        $this->generalSavedCharsets = $this->charsets;
        $this->generalSavedGl = $this->gl;
        $this->generalSavedOriginMode = $this->mode->originMode;
    }

    /**
     * Stash the GENERAL slot's rendition companions at an alt-screen entry
     * and start the alt screen with an EMPTY slot — matching the fresh
     * Cursor the swap installs on the position half (xterm's saved cursor is
     * per-screen). Counterpart of {@see unparkGeneralCompanions()}.
     */
    private function parkGeneralCompanions(): void
    {
        $this->parkedGeneral = [
            $this->generalSavedSgr,
            $this->generalSavedCharsets,
            $this->generalSavedGl,
            $this->generalSavedOriginMode,
        ];
        $this->generalSavedSgr = null;
        $this->generalSavedCharsets = null;
        $this->generalSavedGl = null;
        $this->generalSavedOriginMode = null;
    }

    /** Hand the main screen's parked GENERAL companions back at alt-screen exit. */
    private function unparkGeneralCompanions(): void
    {
        if ($this->parkedGeneral === null) {
            return;
        }
        [$this->generalSavedSgr, $this->generalSavedCharsets, $this->generalSavedGl, $this->generalSavedOriginMode] = $this->parkedGeneral;
        $this->parkedGeneral = null;
    }

    /**
     * DECRC — ESC 8 / CSI u: restore the GENERAL save slot.
     *
     * A position change, so the phantom cell is dropped (VT500 also
     * restores the DECARM wrap flag with it; this port keeps its
     * established clear-on-move geometry). With no save on record the
     * restore degrades to the historical position-only no-op — the
     * pen, designations and origin mode stay as they are.
     */
    private function restoreCursor(): void
    {
        $this->cursor = $this->cursor->restore();
        $this->wrapPending = false;
        if ($this->generalSavedSgr === null) {
            return;
        }
        $this->sgr = $this->generalSavedSgr;
        /** @var array{0: string, 1: string, 2: string, 3: string} $sets */
        $sets = $this->generalSavedCharsets;
        $this->charsets = $sets;
        $this->gl = $this->generalSavedGl ?? 0;
        $this->mode = $this->mode->withOriginMode($this->generalSavedOriginMode ?? false);
    }

    /**
     * SCS — designate a charset into G0..G3 (ECMA-48 §25, xterm ctlseqs
     * "Single character selections and invocation of the character sets").
     *
     * ESC ( c → G0, ESC ) c → G1, ESC * c → G2, ESC + c → G3. Recognised
     * designation finals: 'B' US ASCII, '0' DEC Special Graphics,
     * 'A' United Kingdom, 'U' ISO Latin-1 (no-break space); anything else
     * leaves the previous designation untouched, as upstream's
     * handler-returns-false fallthrough does.
     *
     * Mirrors charmbracelet/x/vt handlers.go RegisterEscHandler SCS block.
     */
    private function designate(int $intermediate, int $final): void
    {
        $index = match ($intermediate) {
            0x28 /* '(' */ => 0,
            0x29 /* ')' */ => 1,
            0x2A /* '*' */ => 2,
            0x2B /* '+' */ => 3,
            default => null, // ESC #, SP, etc. — not designations; ignore.
        };
        if ($index === null) {
            return;
        }
        $charset = match ($final) {
            ord('A'), ord('B'), ord('U'), ord('0') => chr($final),
            default => null, // Unknown 94/96-set finals keep the old set.
        };
        if ($charset === null) {
            return;
        }
        /** @var array{0: string, 1: string, 2: string, 3: string} $sets */
        $sets = $this->charsets;
        $sets[$index] = $charset;
        $this->charsets = $sets;
    }

    public function oscDispatch(string $data): void
    {
        $this->oscHandler->apply($data, $this);
    }

    public function dcsDispatch(int $final, array $params, int $prefix, int $intermediate, string $data): void
    {
        // The parser has already consumed the DCS string through its ST
        // terminator, so the grid sees nothing either way. A sink that
        // answers owns the reply byte for byte; the built-in DECRQSS
        // responder only fires when no sink is wired or the sink abstains,
        // and every other DCS stays the historical silent drop.
        $hook = $this->onDcs;
        if ($hook !== null) {
            $reply = $hook($final, $params, $prefix, $intermediate, $data);
            if (\is_string($reply) && $reply !== '') {
                $this->reply($reply);
                return;
            }
        }
        // DECRQSS request: `DCS $ q <setting> ST`. The engine delivers the
        // request 'q' with the SP intermediate (the '$' is folded into the
        // string-state header, so ESC P $ q m ST arrives as final 113,
        // intermediate 32, data 'm'); direct dispatchers may pass ord('$')
        // instead, so both spellings are accepted. Sixel shares the 'q'
        // final but carries NO intermediate, so the guard never intercepts
        // a sixel payload.
        if ($final === ord('q') && ($intermediate === ord('$') || $intermediate === ord(' '))) {
            $this->requestSetting($data);
        }
    }

    public function sosPmApcDispatch(string|SosPmApcKind $kind, string $data): void
    {
        // No-op — SOS/PM/APC strings are consumed and discarded until
        // there is a consumer for them.
    }

    private function backspace(): void
    {
        // BS moves the cursor back out of the phantom cell (charmbracelet
        // x/vt moveCursor resets it; xterm do_backspaces → reset_wrapnext).
        $this->wrapPending = false;
        $this->cursor = $this->cursor->withCol(max(0, $this->cursor->col - 1));
    }

    private function horizontalTab(): void
    {
        // Tabs deliberately do NOT reset the deferred-wrap flag — the
        // graphic still owes the line advance. Matches charmbracelet x/vt
        // nextTab ("we use t.scr.setCursor here because we don't want to
        // reset the phantom state") and xterm's _wrapnext survival over HT.
        $this->cursor = $this->cursor->withCol(
            $this->tabHandler->forward($this->cursor->col, $this->tabStops, $this->buffer->cols),
        );
    }

    private function setTabStop(): void
    {
        if ($this->cursor->col >= 0 && $this->cursor->col < $this->buffer->cols) {
            $this->tabStops[$this->cursor->col] = true;
        }
    }

    private function lineFeed(): void
    {
        $this->index();
    }

    private function carriageReturn(): void
    {
        $this->wrapPending = false;
        $this->cursor = $this->cursor->withCol(0);
    }

    private function index(): void
    {
        // IND/LF consumes vertical motion — the phantom cell is gone
        // (charmbracelet x/vt index() "always clears"; xterm too).
        $this->wrapPending = false;
        if ($this->cursor->row >= $this->scrollRegionBottom) {
            // A one-row region is non-scrollable: xterm's
            // scrollTToBottom requires top < bottom, so IND at the bottom
            // of a degenerate region leaves the cursor on the sole row
            // instead of evicting its content.
            if ($this->regionIsScrollable()) {
                $this->scrollUp(1);
            }
        } else {
            $this->cursor = $this->cursor->withRow($this->cursor->row + 1);
        }
    }

    private function reverseIndex(): void
    {
        // RI / back-index: vertical move only — xterm's reverse_index and
        // charmbracelet x/vt both preserve the phantom state here.
        if ($this->cursor->row <= $this->scrollRegionTop) {
            // Non-scrollable one-row region — see index().
            if ($this->regionIsScrollable()) {
                $this->scrollDown(1);
            }
        } else {
            $this->cursor = $this->cursor->withRow($this->cursor->row - 1);
        }
    }

    private function nextLine(): void
    {
        $this->cursor = $this->cursor->withCol(0);
        $this->index();
    }

    /**
     * Move cursor to column 0 of the next line, scrolling if at the
     * bottom of the scroll region. Returns the new cursor.
     */
    private function lineFeedNext(): Cursor
    {
        $this->wrapPending = false;
        $this->cursor = $this->cursor->withCol(0);
        if ($this->cursor->row >= $this->scrollRegionBottom) {
            // Non-scrollable one-row region — see index().
            if ($this->regionIsScrollable()) {
                $this->scrollUp(1);
            }
            return $this->cursor;
        }
        $this->cursor = $this->cursor->withRow($this->cursor->row + 1);
        return $this->cursor;
    }

    /**
     * DECSTBM — set top and bottom margins of the scroll region.
     *
     * Params: [top;bottom] where 1 is the topmost row.
     * Defaults: top=1, bottom=rows.
     * A missing or identical top/bottom resets to the full screen.
     *
     * @param list<int> $params
     */
    private function setScrollRegion(array $params): void
    {
        $top = ($params[0] ?? -1) === -1 ? 1 : (int) $params[0];
        $bottom = ($params[1] ?? -1) === -1 ? $this->buffer->rows : (int) $params[1];

        // Clamp to valid range (VT100 spec: top >= 1, bottom <= rows).
        if ($top < 1) {
            $top = 1;
        }
        if ($bottom > $this->buffer->rows) {
            $bottom = $this->buffer->rows;
        }
        // xterm treats same/inverted rows as an INVALID region — ignored
        // whole (no one-row region, no home). top == bottom is not a legal
        // scroll region.
        if ($top >= $bottom) {
            return; // Invalid; ignore.
        }

        $this->scrollRegionTop = $top - 1;       // Convert to 0-indexed.
        $this->scrollRegionBottom = $bottom - 1;  // Convert to 0-indexed.

        // VT510 §DECSTBM: "moves the cursor to column 1, line 1 of the
        // page" — the margins set homes the cursor; xterm's CursorSet honours
        // a live DECOM, so under origin mode the home lands on the region
        // top instead (DECOM survives DECSTBM in both — it resets only on
        // RIS/DECSTR). An invalid region took the early return above and
        // homes nothing.
        $this->cursor = $this->cursor
            ->withRow($this->mode->originMode ? $this->scrollRegionTop : 0)
            ->withCol(0);
        // Column-home + row move: the phantom flag cannot survive it.
        $this->wrapPending = false;
    }

    // ─── IL / DL (ECMA-48 insert/delete lines) ──────────────────────────────

    /**
     * IL — CSI Ps L: insert Ps blank lines at the cursor row, shifting
     * lines down within the DECSTBM region.
     *
     * Per VT500 §IL and xterm ctlseqs: ignored when the cursor sits
     * outside the scroll region; on success the cursor moves to the left
     * margin (column 0) on its original row, exactly like
     * charmbracelet/x/vt handlers.go IL; scrolled-off content is lost
     * (no scrollback push — IL/DL edits stay region-internal).
     *
     * @param list<int> $params
     */
    private function insertLines(array $params): void
    {
        $first = $params[0] ?? -1;
        if ($first === 0) {
            return; // Explicit CSI 0 L is a no-op (charm InsertLine guard).
        }
        $count = $first < 0 ? 1 : $first;
        $row = $this->cursor->row;
        if ($row < $this->scrollRegionTop || $row > $this->scrollRegionBottom) {
            return;
        }
        $this->scrollHandler->insertLines(
            $this->buffer,
            $this->scrollRegionTop,
            $this->scrollRegionBottom,
            $row,
            $count,
        );
        // Column-home is a movement: the phantom (armed against the OLD
        // right margin) must not survive it, or the next graphic would
        // skip a line. Documented divergence from charm's keep-phantom
        // setCursorX(0,true), which corrupts content under this port's
        // geometry-only flag.
        $this->cursor = $this->cursor->withCol(0);
        $this->wrapPending = false;
    }

    /**
     * DL — CSI Ps M: delete Ps lines at the cursor row, shifting lines
     * up within the DECSTBM region; blanks land at the region bottom.
     *
     * Same region-clipping + column-home rules as {@see insertLines()}.
     * When the deletion starts exactly at the region top and the region
     * covers the WHOLE screen, the deleted rows fall into scrollback first
     * — mirroring charmbracelet/x/vt `Screen.DeleteLine`'s
     * `scrollback.PushN` guard, so `less`-style scrolling up through
     * deleted context keeps working. A sub-region DL leaves the ring
     * untouched: nothing crossed the screen edge (see {@see scrollUp()}).
     *
     * @param list<int> $params
     */
    private function deleteLines(array $params): void
    {
        $first = $params[0] ?? -1;
        if ($first === 0) {
            return; // Explicit CSI 0 M is a no-op (charm DeleteLine guard).
        }
        $count = $first < 0 ? 1 : $first;
        $row = $this->cursor->row;
        if ($row < $this->scrollRegionTop || $row > $this->scrollRegionBottom) {
            return;
        }
        if ($row === $this->scrollRegionTop && $this->regionIsFullScreen()) {
            $lines = min($count, $this->scrollRegionBottom - $row + 1);
            for ($i = 0; $i < $lines; $i++) {
                $this->scrollback->push($this->rowAt($row + $i));
            }
        }
        $this->scrollHandler->deleteLines(
            $this->buffer,
            $this->scrollRegionTop,
            $this->scrollRegionBottom,
            $row,
            $count,
        );
        $this->cursor = $this->cursor->withCol(0); // Phantom dropped — see insertLines().
        $this->wrapPending = false;
    }

    // ─── Query → reply channel ───────────────────────────────────────────────

    /**
     * Queue one reply, dropping the oldest past {@see self::MAX_REPLIES}
     * entries or {@see self::MAX_RING_BYTES} resident bytes. Each eviction
     * increments {@see self::replyOverflowCount()}.
     */
    private function reply(string $bytes): void
    {
        $this->replies[] = $bytes;
        // An external drain of the public ring never decrements the
        // counter, so the first push into a (re)emptied ring re-seeds it.
        if (\count($this->replies) === 1) {
            $this->replyResidentBytes = \strlen($bytes);
        } else {
            $this->replyResidentBytes += \strlen($bytes);
        }
        while (\count($this->replies) > 1
            && (\count($this->replies) > self::MAX_REPLIES || $this->replyResidentBytes > self::MAX_RING_BYTES)) {
            $this->replyResidentBytes -= \strlen((string) \array_shift($this->replies));
            $this->replyDrops++;
        }
    }

    /**
     * Number of queued replies evicted by the ring ceilings — the
     * overflow-detection seam for hosts that drain lazily.
     */
    public function replyOverflowCount(): int
    {
        return $this->replyDrops;
    }

    /**
     * Append one entry to a capped event log, dropping the oldest past
     * {@see self::MAX_EVENTS} entries or {@see self::MAX_RING_BYTES}
     * resident payload bytes. Mirrors {@see self::reply()}
     * for the two hostile-stream event lists so neither can grow without
     * bound; focus messages carry no payload, so the count cap alone binds
     * that log.
     *
     * @template T of mixed
     * @param list<T> $log
     * @param T $event
     */
    private function pushEvent(array &$log, mixed $event): void
    {
        $log[] = $event;
        $resident = self::eventBytes($log);
        while (\count($log) > 1
            && (\count($log) > self::MAX_EVENTS || $resident > self::MAX_RING_BYTES)) {
            $first = \array_shift($log);
            $resident -= self::eventBytes([$first]);
        }
    }

    /**
     * Resident payload bytes of an event log — the sum of `payload` string
     * fields, the only attacker-sized value in these entries. strlen is
     * O(1) on PHP strings, so recomputing per push stays cheap and cannot
     * go stale when consumers drain the public arrays directly.
     *
     * @param array<array-key, mixed> $log
     */
    private static function eventBytes(array $log): int
    {
        $bytes = 0;
        foreach ($log as $event) {
            if (\is_array($event) && isset($event['payload']) && \is_string($event['payload'])) {
                $bytes += \strlen($event['payload']);
            }
        }
        return $bytes;
    }

    /**
     * Queue a DEC 2026 synchronized-output mutation, flushing the existing
     * batch to the grid first when it has reached {@see
     * self::MAX_SYNC_MUTATIONS}. All three append paths (putCell,
     * attachCombiningChar, and the erase-by-reference handoff in
     * csiDispatch) funnel the ceiling decision through bounded growth; the
     * erase path checks the count explicitly after its by-reference append.
     */
    private function queueMutation(int $row, int $col, Cell $cell): void
    {
        if (\count($this->pendingMutations) >= self::MAX_SYNC_MUTATIONS) {
            $this->flushPendingMutations();
        }
        $this->pendingMutations[] = ['row' => $row, 'col' => $col, 'cell' => $cell];
    }

    /**
     * Public entry for OSC 52 to record a clipboard event without appending
     * to the property directly (keeps the ring ceiling in one place).
     *
     * @param array{kind: string, selection: string, payload?: string} $event
     */
    public function recordClipboardEvent(array $event): void
    {
        $this->pushEvent($this->clipboardEvents, $event);
    }

    /**
     * Public entry onto the reply ring for collaborators (the OSC handler
     * answering color queries) — same ceiling-in-one-place rationale as
     * {@see self::recordClipboardEvent()}: the drop-oldest bookkeeping
     * lives in {@see self::reply()} and nowhere else.
     */
    public function queueReply(string $bytes): void
    {
        $this->reply($bytes);
    }

    /**
     * DA / DA2 — Device Attributes request (xterm ctlseqs "Device Attributes").
     *
     * DA1 (CSI c / CSI 0 c) is answered with the same attribute list
     * charmbracelet/x/vt emits — `ESC [ ?62;1;6;22 c` (VT220, 132-column,
     * selective erase, ANSI colour) — deliberately WITHOUT the `;4` sixel
     * attribute: the emulator renders no sixel, and sugar-image's
     * `Detect::parseDa1Reply()` scans for `;4;` / `;4c` / `?4c` to enable
     * sixel, so this reply correctly keeps mosaic on its text/half-block
     * fallback. DA2 (CSI > c) answers `ESC [ >1;10;0 c`, again mirroring
     * upstream. Requests with other first params (vendor DA variants)
     * are left unanswered, as upstream guards them.
     *
     * @see https://vt100.net/docs/vt510-rm/chapter4.html (Device Attributes)
     * @see charmbracelet/x/vt handlers.go PrimaryDeviceAttributes/SecondaryDeviceAttributes
     *
     * @param list<int> $params CSI parameter list as dispatched by the parser
     *                         (the whole fleet annotates CSI params this way)
     */
    private function deviceAttributes(int $prefix, array $params): void
    {
        if ($prefix === ord('>')) {
            if (($params[0] ?? -1) > 0) {
                return;
            }
            $this->reply("\x1b[>1;10;0c");
            return;
        }
        if ($prefix === 0 && ($params[0] ?? -1) <= 0) {
            $this->reply("\x1b[?62;1;6;22c");
        }
        // Other private prefixes (ESC [ = / < c) belong to vendor
        // trees we do not emulate — silent, like xterm unbound DA requests.
    }

    /**
     * DSR — CSI Ps n: 5 → terminal OK (`ESC [ 0 n`), 6 → cursor position
     * report (`ESC [ row ; col R`, 1-based).
     *
     * Answering CPR does NOT disturb a pending DECAWM wrap: the report
     * only reads state — xterm likewise leaves `_wrapnext` set while the
     * cursor keeps reporting the last column it painted.
     *
     * @param list<int> $params
     *
     * @see ECMA-48 §9.41 (MSR/DSR), xterm ctlseqs DSR
     */
    private function deviceStatus(array $params): void
    {
        $first = $params[0] ?? -1;
        if ($first === -1 || $first === 5) {
            $this->reply("\x1b[0n");
            return;
        }
        if ($first === 6) {
            $this->reply("\x1b[" . ($this->cursor->row + 1) . ';' . ($this->cursor->col + 1) . 'R');
        }
        // 15/25/26/55 (printer/status) — not modelled, no reply (xterm
        // with printer off behaves the same).
    }

    /**
     * DECRQM — CSI ? Ps $ p (private) / CSI Ps $ p (ANSI).
     *
     * Replies DECRPM `ESC [ ? Ps ; Pd $ y` with Pd: 0 unrecognized,
     * 1 set, 2 reset (3/4 permanently set/reset are never produced — no
     * mode here is hardware-locked). ANSI (non-private) modes report 0:
     * this emulator routes only DEC private modes through ModeHandler.
     *
     * @param list<int> $params
     *
     * @see xterm ctlseqs DECRQM/DECRPM
     * @see VT500 §DECRCQM
     */
    private function requestMode(array $params, int $prefix): void
    {
        $mode = $params[0] ?? -1;
        if ($mode <= 0) {
            return;
        }
        $private = $prefix === ord('?');
        if ($private) {
            $state = $this->decModeStatus($mode);
            $this->reply("\x1b[?{$mode};{$state}\$y");
            return;
        }
        $this->reply("\x1b[{$mode};0\$y");
    }

    /** Map a DEC private mode number to DECRQM status (0/1/2). */
    private function decModeStatus(int $mode): int
    {
        $on = static fn (bool $v): int => $v ? 1 : 2;
        return match ($mode) {
            6 => $on($this->mode->originMode),
            7 => $on($this->mode->autoWrap),
            25 => $on($this->mode->cursorVisible),
            47, 1047 => $on($this->mode->altScreenVariant === Mode::ALT_NO_SAVE),
            1048 => $on($this->mode->altScreenVariant === Mode::ALT_CURSOR_ONLY),
            1049 => $on($this->mode->altScreenVariant === Mode::ALT_FULL),
            1000 => $on($this->mode->mouseAny),
            1001 => $on($this->mode->mouseHighlights),
            1002 => $on($this->mode->mouseCellMotion),
            1003 => $on($this->mode->mouseExtended),
            1004 => $on($this->mode->reportFocusEvents),
            // vterm-12: each encoder answers for its OWN flag — DECRQM sees
            // 1005/1006/1015 on exactly while that mode is switched, even
            // when a higher-priority encoder wins the report format (the
            // retired slot model made a shadowed encoder answer "off").
            1005 => $on($this->mode->mouseUtf8),
            1006 => $on($this->mode->mouseSgr),
            1015 => $on($this->mode->mouseUrxvt),
            2004 => $on($this->mode->bracketedPaste),
            2026 => $on($this->mode->syncUpdate),
            default => 0,
        };
    }

    /**
     * DECRQSS — Request Status or Setting (xterm ctlseqs). The request
     * arrives as `DCS $ q <setting> ST` with the embedded setting handed
     * over verbatim; answers follow the `DCS <0|1|2> $ r <setting> ST`
     * grammar (1 = recognized and set, 2 = recognized at its reset
     * default, 0 = not recognized). Mode-numbered settings consult the
     * same table as DECRQM, so the two request paths can never disagree
     * about a mode's state. A request is never left silent — unknown
     * settings answer 0$r with the echo sanitized to printable bytes,
     * because an echoed ESC could forge the ST terminator inside our own
     * reply (framing law, not a trust call about the sender).
     */
    private function requestSetting(string $setting): void
    {
        // DECSCUSR '<n> SP q' (leading number optional; it names the SET
        // form, the ANSWER always reports the live value). Verbatim like
        // the set side: a stored non-conformant shape is echoed as kept.
        if (preg_match('/^(?:\d+)? q$/', $setting) === 1) {
            $shape = $this->mode->cursorShape;
            $state = $shape === 0 ? 2 : 1;
            $this->reply($this->settingAnswer($state, $shape . ' q'));
            return;
        }

        // DECSTBM '<t>[;<b>] r' — answer with the LIVE region (1-based),
        // regardless of what the request embedded. A full-screen region
        // is the reset default, hence 2$r.
        if (preg_match('/^(?:\d+(?:;\d+)?)?r$/', $setting) === 1) {
            $top = $this->scrollRegionTop + 1;
            $bottom = $this->scrollRegionBottom + 1;
            $state = $this->regionIsFullScreen() ? 2 : 1;
            $this->reply($this->settingAnswer($state, $top . ';' . $bottom . 'r'));
            return;
        }

        // DECRPSS (legacy spelling) mode form '(question-mark)(n) $ p': the
        // private family consults decModeStatus (1/2/0 map straight through);
        // the bare ANSI family answers 0 — not modelled, mirroring
        // requestMode's set-not-tracked stance for non-private DECRQM.
        if (preg_match('/^(\??)(\d+)\$p$/', $setting, $m) === 1) {
            $state = $m[1] === '?' ? $this->decModeStatus((int) $m[2]) : 0;
            $this->reply($this->settingAnswer($state, $setting));
            return;
        }

        // Everything else — SGR 'm' (no default-rendition summary state
        // to serialize honestly), DECSC/DECALN/word-wrap settings, and
        // any shape the regexes above refuse: 0$r, sanitized echo.
        $echo = preg_replace('/[^\x20-\x7E]/', '', $setting) ?? '';
        $this->reply($this->settingAnswer(0, $echo));
    }

    /** One `DCS <state> $ r <setting> ST` answer byte string. */
    private function settingAnswer(int $state, string $setting): string
    {
        return "\x1bP" . $state . '$r' . $setting . "\x1b\\";
    }

    /**
     * XTWINOPS — CSI Ps t window queries (xterm ctlseqs "XTWINOPS").
     *
     * 16t answers `ESC [ 6 ; height ; width t` and 14t answers
     * `ESC [ 4 ; height ; width t` from the emulator's nominal cell
     * metrics (8×16 px unless `cellWidthPx`/`cellHeightPx` were set) —
     * the exact field order sugar-image's `Detect::parseXtwinoReply()`
     * expects. 18t answers `ESC [ 8 ; rows ; cols t` from true geometry.
     * A bare `CSI t` defaults to 1t in xterm (de-iconify, no reply), so
     * a missing Ps stays silent rather than emitting an unsolicited 4t.
     *
     * @param list<int> $params
     *
     * @see https://invisible-island.net/xterm/ctlseqs/ctlseqs.html#h3-Window-manipulation-functions
     */
    private function windowOps(array $params): void
    {
        $rows = $this->buffer->rows;
        $cols = $this->buffer->cols;
        match ($params[0] ?? 0) {
            14 => $this->reply("\x1b[4;" . ($rows * $this->cellHeightPx) . ';' . ($cols * $this->cellWidthPx) . 't'),
            16 => $this->reply("\x1b[6;{$this->cellHeightPx};{$this->cellWidthPx}t"),
            18 => $this->reply("\x1b[8;{$rows};{$cols}t"),
            default => null, // Resize/move requests (0-13, 15, 17, 19, 20+): not answered.
        };
    }

    // ─── Reset family (RIS / DECSTR / DECALN) ────────────────────────────────

    /**
     * RIS — ESC c, full reset to the power-on state.
     *
     * RESETS: screen contents (fresh Buffer), cursor to home with the
     * DECAWM phantom flag and saved cursor dropped, the DECSCUSR cursor
     * shape on both `cursor->shape` and `mode->cursorShape`, SGR pen, every DEC
     * mode to its power-on value (DECAWM on, DECOM off, DECTCEM
     * visible …), DECSTBM margins to full screen, tab stops to the
     * 8-column default, SCS designations + GL shift + single-shift slot,
     * active OSC 8 hyperlink, the alt-screen swap (returns to main
     * screen), and any queued synchronized-update mutations.
     * PRESERVED: scrollback ring — like charmbracelet/x/vt
     * `Emulator.fullReset()`, which resets both Screen buffers but never
     * the Scrollback (only ED 3 clears it), and xterm, whose RIS erase
     * does not feed or flush the ring; window title; indexed palette;
     * recorded clipboard/focus event logs; the pending reply queue.
     *
     * @see https://vt100.net/docs/vt510-rm/chapter4.html (RIS)
     * @see charmbracelet/x/vt Emulator.fullReset
     */
    public function hardReset(): void
    {
        $cols = $this->buffer->cols;
        $rows = $this->buffer->rows;

        $this->buffer = new Buffer($cols, $rows);
        $this->cursor = new Cursor();
        $this->wrapPending = false;
        $this->sgr = Sgr::empty();
        $this->mode = new Mode();
        $this->tabStops = TabHandler::defaults($cols);
        $this->scrollRegionTop = 0;
        $this->scrollRegionBottom = $rows - 1;
        $this->charsets = [Charsets::ASCII, Charsets::ASCII, Charsets::ASCII, Charsets::ASCII];
        $this->gl = 0;
        $this->singleShift = null;
        $this->currentHyperlink = null;
        $this->savedBuffer = null;
        $this->savedCursor = null;
        $this->savedSgr = null;
        $this->savedWrapPending = null;
        $this->savedCharsets = null;
        $this->savedGl = null;
        $this->savedOriginMode = null;
        $this->savedScrollRegionTop = null;
        $this->savedScrollRegionBottom = null;
        $this->generalSavedSgr = null;
        $this->generalSavedCharsets = null;
        $this->generalSavedGl = null;
        $this->generalSavedOriginMode = null;
        $this->parkedGeneral = null;
        $this->pendingMutations = [];
    }

    /**
     * DECSTR — CSI ! p, soft reset.
     *
     * Design choice — xterm's ctlseqs records DECSTR in a single line;
     * VT510 Table 5-9 enumerates DEC hardware, whose variant resets more.
     * We now match xterm-411 on the full soft-reset subset (see RESETS vs
     * PRESERVES below), having closed the earlier narrower-subset divergence
     * on margins, character sets and the DECSC slot. The one place we still
     * differ from xterm is the VISIBLE cursor: xterm's DECSTR leaves it in
     * place (only the `if (full)` branch calls `CursorSet(0,0)`,
     * `charproc.c:14546`), while sugar-vterm homes it — a pre-existing choice,
     * orthogonal to the four in-scope buffer-geometry items (margins, charsets
     * and the DECSC slot now reset; tab stops left preserved — all four now
     * matching xterm), pinned by the reset matrix.
     *
     * RESETS — everything in this list matches xterm-411's DECSTR except the
     * visible-cursor home, the declared divergence disclosed above:
     * SGR pen, cursor home + visible,
     * DECOM off, DECAWM back to its power-on ON, sync output off (flushing
     * whatever the queue held), wrap flag dropped, the DECSCUSR cursor shape on
     * BOTH {@see Cursor::$shape} and {@see Mode::$cursorShape}, the scrolling
     * region to full screen, the character-set designations (G0/G1 to ASCII,
     * G2/G3 to the supplemental-set default that sugar-vterm holds as ASCII, GL→G0,
     * single shift dropped), and the DECSC saved slot to home — with its
     * rendition companions re-saved from the post-reset state, exactly what
     * xterm's `CursorSave` leaves in `sc[whichBuf]` for the state this port
     * models (xterm's `wrap_flag`/`curgr` members have no sugar-vterm counterpart).
     * PRESERVES: screen contents, scrollback, tab stops, line rendition
     * (DECDHL/DECSWL/DECDWL), the alt screen, and the DEC-private extension
     * modes outside the list above (mouse tracking, bracketed paste, focus
     * reporting) — tab stops and the scrollback preserved because xterm gates
     * them behind `full`/`saved` arguments DECSTR passes False, not a divergence.
     * Cursor shape is NOT in the preserve list; it is reset, for the
     * source-backed reason below.
     *
     * CURSOR SHAPE: xterm resets DECSCUSR on the soft reset. `CASE_DECSTR`
     * (`charproc.c:6154-6156`) calls `VTReset(xw, False, False)`, which runs
     * `ReallyReset()` with `full == False` (`charproc.c:14358`); its cursor
     * block sits at `charproc.c:14377-14387`, ABOVE the RIS-only
     * `if (full) {` that opens at `charproc.c:14432`, so the soft reset
     * executes it too. That block sets `screen->cursor_set = ON`, calls
     * `InitCursorShape(screen, screen)` (`charproc.c:14379`) and, under
     * `OPT_BLINK_CURS`, `screen->cursor_blink_esc = 0` (`charproc.c:14382`).
     * `InitCursorShape` (`charproc.c:10315-10317`) recomputes
     * `screen->cursor_shape` purely from the `cursorUnderLine`/`cursorBar` X
     * resources (`charproc.c:569-570`, both default `False`) — never from the
     * DECSCUSR-set value, because `CASE_DECSCUSR` (`charproc.c:4949-5005`)
     * writes only `screen->cursor_shape` (`charproc.c:4968-4988`) and
     * `screen->cursor_blink_esc` (`charproc.c:4999`), never those resources.
     * With stock resources DECSTR therefore lands on a
     * steady, non-blinking block: a shape set by `CSI Ps SP q` does not
     * outlive it. sugar-vterm models no X-resource configuration, so "back to
     * the initial shape" is the 0 that {@see Cursor} and {@see Mode} already
     * default to. The two fields are reset TOGETHER for the same reason the
     * CSI Ps SP q handler sets them together (see {@see self::csiDispatch()}):
     * an earlier revision zeroed `cursor->shape` while leaving
     * `mode->cursorShape` at its DECSCUSR value, so `CSI 4 SP q` then
     * `CSI ! p` left the two fields holding different shapes. Nothing in-tree
     * renders or reports either one yet: the only consumers of
     * `Mode::$cursorShape` are {@see Mode::equals()} and the reconcile in
     * {@see self::__construct()}, and no rasterizer reads this Cursor class,
     * so this is state-integrity work, not a visible-drawing fix.
     *
     * RESOLVED DIVERGENCE: an earlier revision preserved the scrolling region,
     * the character-set designations and the DECSC saved cursor across DECSTR as
     * a deliberately narrower subset. That was a divergence from xterm, whose
     * soft reset runs `resetMarginMode(xw)` (`charproc.c:14398`) and
     * `resetCharsets(screen)` (`charproc.c:14410`) above the RIS-only
     * `if (full)` gate, and whose DECSTR branch issues `CursorSave(xw)` then
     * forces `screen->sc[screen->whichBuf].row` and `.col` to 0
     * (`charproc.c:14559-14561`) — overwriting the save slot with home. Those
     * three are now reset to match. What remains untouched — tab stops and the
     * scrollback — AGREES with xterm rather than diverging: `TabReset` sits
     * inside `if (full)` (`charproc.c:14449`) and the scrollback flush is gated
     * on the separate `saved` argument (`charproc.c:14372-14375`) that DECSTR
     * passes False.
     *
     * LINE RENDITION (`ESC # 3`–`ESC # 6`): DECDHL/DECSWL/DECDWL act on the
     * cursor's current line the instant they arrive — they stamp a per-cell
     * attribute onto existing screen content rather than arming a pending
     * mode. DECSTR clears no screen content, so it clears no rendition either,
     * and there is no "double-size mode" state for it to forget; this AGREES
     * with xterm, whose soft reset likewise leaves the per-cell double-height/
     * double-width attributes in place (contrast {@see self::displayAlignmentTest()},
     * DECALN, which rewrites every cell to a default-rendition 'E' and so does
     * reset them — again matching xterm's `xterm_ResetDouble` under DECALN).
     *
     * @see https://vt100.net/docs/vt510-rm/DECSTR.html (DECSTR)
     * @see https://invisible-island.net/xterm/ctlseqs/ctlseqs.html (DECSTR)
     */
    public function softReset(): void
    {
        if ($this->mode->syncUpdate) {
            // Exiting synchronized output — same flush rule as CSI 2026 l.
            $this->flushPendingMutations();
        }

        // Scrolling region back to full screen. xterm's `CASE_DECSTR` routes to
        // `VTReset(xw, False, False)` (`charproc.c:6154-6156`), and
        // `ReallyReset()` runs `resetMarginMode(xw)` (`charproc.c:14398`)
        // ABOVE the RIS-only `if (full)` gate at `charproc.c:14432` — so the
        // soft reset resets top/bottom margins exactly as the hard one does.
        $this->scrollRegionTop = 0;
        $this->scrollRegionBottom = $this->buffer->rows - 1;

        $this->sgr = Sgr::empty();

        // Character-set designations back to their reset defaults, GL to G0, any
        // armed single shift dropped. xterm runs `resetCharsets(screen)`
        // (`charproc.c:14410`), likewise above the gate: `initCharset(0/1,
        // nrc_ASCII)` sends G0/G1 to ASCII (`charproc.c:1271-1272`), G2/G3 to
        // `dft_upss` (`charproc.c:1273-1274`) which UTF-8 forces back to ASCII
        // (`charproc.c:1259-1261` — this port is UTF-8 only), and `curgl = 0` /
        // `curgr = 2` / `curss = 0` (`charproc.c:1277-1279`) drop the GL/GR/SS
        // invocations. sugar-vterm models no UPSS/GR resource, so all four GL slots
        // land on ASCII exactly as hardReset()/DECALN already leave them, and the
        // single shift is dropped.
        $this->charsets = [Charsets::ASCII, Charsets::ASCII, Charsets::ASCII, Charsets::ASCII];
        $this->gl = 0;
        $this->singleShift = null;

        // DECSC slot home. xterm's DECSTR branch (the `else` of `if (full)`)
        // issues `CursorSave(xw)` then forces `screen->sc[whichBuf].row` and
        // `.col` to 0 (`charproc.c:14559-14561`) — it OVERWRITES the saved
        // position with home rather than preserving it, so `savedRow`/`savedCol`
        // go to 0 (a real save), NOT the carried-through value this method used
        // to keep. `shape: 0` equals Cursor's own default (see CURSOR SHAPE
        // above); the visible cursor homes as before.
        $this->cursor = new Cursor(
            visible: true,
            shape: 0,
            savedRow: 0,
            savedCol: 0,
        );
        $this->wrapPending = false;
        $this->mode = $this->mode
            ->withOriginMode(false)
            ->withAutoWrap(true)
            ->withCursorVisible(true)
            ->withSyncUpdate(false)
            ->withCursorShape(0);

        // The DECSC slot's rendition companions — VT500 §DECSC also saves SGR,
        // G0..G3, GL and DECOM, and xterm keeps those in the very same `sc[]`
        // struct that DECSTR's `CursorSave` just overwrote (cursor.c:419-423
        // indexes `sc[whichBuf]`, so the OTHER buffer's slot — ours `parkedGeneral`
        // — is not written here either). Because xterm issues a fresh save from
        // the post-reset cursor, these now hold the DEFAULT (post-reset) state,
        // so a following DECRC restores home + default pen + ASCII rather than a
        // stale pre-reset snapshot. Read from the live fields exactly like
        // saveCursor() does — origin mode is already false from the
        // withOriginMode(false) above, so this mirrors a literal false today but
        // stays honest if the reset order ever changes.
        $this->generalSavedSgr = $this->sgr;
        $this->generalSavedCharsets = $this->charsets;
        $this->generalSavedGl = $this->gl;
        $this->generalSavedOriginMode = $this->mode->originMode;

        // Tab stops and the scrollback are DELIBERATELY untouched — and these
        // two never diverged from xterm at all (unlike the three items above,
        // which this change just aligned): its `TabReset(xw->tabs)` sits INSIDE
        // `if (full)` (`charproc.c:14449`),
        // so DECSTR never rebuilds the stops (only RIS does), and its scrollback
        // flush is gated on the separate `saved` argument (`charproc.c:14372-14375`)
        // that DECSTR passes as False. The line rendition (DECDHL/DECSWL/DECDWL)
        // likewise survives — DECSTR clears no screen content, so it clears no
        // stamped cell attribute (see LINE RENDITION above).

        $this->pendingMutations = [];
    }

    /**
     * DECALN — ESC # 8, screen-alignment pattern.
     *
     * Fills the whole screen with 'E' (default rendition), resets the scroll
     * margins to full, homes the cursor, resets the SGR pen, and resets the
     * character-set designations to ASCII.
     *
     * xterm-411 `charproc.c` `CASE_DECALN` does, in order (eliding three steps
     * that change no persistent emulator state: the leading `HideCursor`
     * draw-time cursor bookkeeping — DECALN does not alter DECTCEM visibility —
     * the `xtermParseRect` fill-argument setup, and the trailing `ResetState(sp)`
     * parser housekeeping): clear ORIGIN
     * (`UIntClr(xw->flags, ORIGIN)`) — DECOM goes OFF, never toggled-then-
     * restored as was previously mis-stated here; clear the pending-wrap FLAG
     * (`screen->do_wrap = False`) — NOT the DECAWM mode; `resetRendition`;
     * `resetMargins`; `xterm_ResetDouble`; `CursorSet(screen, 0, 0, ...)`; and
     * `ScrnFillRectangle(..., 'E', nrc_ASCII, ...)`. This method reproduces every
     * step of that list which sugar-vterm models, `xterm_ResetDouble` included:
     * the whole-screen fill re-writes every cell with a default-rendition 'E'
     * cell, which clears any DECDHL/DECSWL/DECDWL line state set by
     * {@see setLineRendition()} as a side effect. Because the fill walks
     * the whole buffer (rows × cols) and homes to absolute 0,0, the 'E' pattern
     * covers the screen regardless of any DECSTBM region or origin mode left
     * behind, and origin mode is off afterwards.
     *
     * DECSCUSR cursor shape is DELIBERATELY PRESERVED: CASE_DECALN does not
     * touch cursor style, so `cursor->shape` is carried through (see the body)
     * and stays equal to `mode->cursorShape`.
     *
     * Charset DEVIATION (the `$this->charsets` / `$this->gl` / `$this->singleShift`
     * assignments below): sugar-vterm resets the G0-G3 designations, GL and any
     * armed single-shift PERSISTENTLY to ASCII. xterm's `CASE_DECALN` issues no
     * SCS designator at all — it leaves the designation state untouched and
     * simply passes `nrc_ASCII` as the charset ARGUMENT of `ScrnFillRectangle`,
     * filling with a raw ASCII 'E' — so a line-drawing designation set before
     * DECALN resumes on the next printable in xterm, but is gone here.
     * Deliberate, documented divergence, not an oversight.
     *
     * The authoritative wire encoding is `ESC # 8` (bytes 1B 23 38): DEC
     * VT510 ch.4, DEC ansicode.txt, xterm ctlseqs, and vttest all agree.
     * The `ESC [ # 8` rendering seen in some references is a misquote —
     * in xterm `ESC [` + `#` switches to the palette-stack substate
     * (`csi_hash_table[]`, the `CSI # P/Q/R/S` XT*COLORS family), never a
     * DECALN trigger. The sequence reaches here through
     * {@see self::escDispatch()}; sugar-core's `Ansi::decaln()` emits the
     * same bytes, closing the emitter→emulator round trip.
     *
     * @see https://vt100.net/docs/vt510-rm/DECALN.html (DECALN)
     * @see https://invisible-island.net/xterm/ctlseqs/ctlseqs.html (ESC # 8; CSI # = palette stack)
     */
    public function displayAlignmentTest(): void
    {
        $blank = new Cell(grapheme: 'E');
        for ($r = 0; $r < $this->buffer->rows; $r++) {
            for ($c = 0; $c < $this->buffer->cols; $c++) {
                $this->buffer->put($r, $c, $blank);
            }
        }
        $this->sgr = Sgr::empty();
        // Re-home and reset rendition, but CARRY the DECSCUSR shape through:
        // xterm-411 CASE_DECALN never touches cursor style, so `cursor->shape`
        // and `mode->cursorShape` (set together by the CSI Ps SP q handler) must
        // stay in agreement across DECALN.
        $this->cursor = new Cursor(
            visible: $this->cursor->visible,
            shape: $this->cursor->shape,
            savedRow: $this->cursor->savedRow,
            savedCol: $this->cursor->savedCol,
        );
        $this->wrapPending = false;
        // xterm-411 CASE_DECALN does `UIntClr(xw->flags, ORIGIN)` — DECOM goes
        // OFF and is never restored. (It also clears the pending-wrap FLAG above,
        // not the DECAWM MODE.)
        $this->mode = $this->mode->withOriginMode(false);
        $this->scrollRegionTop = 0;
        $this->scrollRegionBottom = $this->buffer->rows - 1;
        $this->charsets = [Charsets::ASCII, Charsets::ASCII, Charsets::ASCII, Charsets::ASCII];
        $this->gl = 0;
        $this->singleShift = null;
    }

    /**
     * DECDHL / DECSWL / DECDWL — apply a line width/height rendition to the
     * CURSOR row by re-stamping every cell on it.
     *
     * The state rides on the cells (not a side table) so it scrolls with the
     * content and reaches the snapshot; {@see printChar()} reads it back off
     * the under-cursor cell to keep painting the line in the selected
     * rendition. `ESC # 3`/`# 4` mark the row double-height (top/bottom half),
     * `ESC # 5` (DECSWL) clears it to {@see Rendition::None}, and `ESC # 6`
     * (DECDWL) marks it double-width — the extra-column-per-glyph consequence
     * is applied in {@see printChar()}. Mirror of the renderer's
     * {@see \SugarCraft\Vterm\Parser\CsiHandlerImpl::escLineRendition()}.
     *
     * @see https://vt100.net/docs/vt510-rm/DECST8.html (DECDHL/DECSWL/DECDWL)
     */
    private function setLineRendition(Rendition $rendition): void
    {
        $row = $this->cursor->row;
        if ($row < 0 || $row >= $this->buffer->rows) {
            return;
        }

        $cols = $this->buffer->cols;
        for ($c = 0; $c < $cols; $c++) {
            $this->putCell($row, $c, $this->buffer->cell($row, $c)->withRendition($rendition));
        }
    }

    /**
     * Resolve a rune through the GL-invoked designation (or the armed
     * SS2/SS3 set), consuming any single shift.
     */
    private function translateRune(string $rune): string
    {
        if ($this->singleShift !== null) {
            $charset = $this->charsets[$this->singleShift];
            $this->singleShift = null;
            return Charsets::translate($charset, $rune);
        }
        return Charsets::translate($this->charsets[$this->gl], $rune);
    }

    /**
     * Push the top $count rows of the scroll region into scrollback,
     * then delegate the actual buffer shift to ScrollHandler.
     */
    private function scrollUp(int $count): void
    {
        $height = $this->scrollRegionBottom - $this->scrollRegionTop + 1;
        $count = min($count, $height);
        if ($count <= 0) {
            return;
        }

        // Scrollback is the history of what ran off the TOP OF THE SCREEN.
        // A scroll inside a strict DECSTBM sub-region (top > 0, or bottom
        // short of the last row) shifts nothing off the screen edge, so it
        // must not feed the ring — the old unconditional push let
        // htop/tmux-style region redraws bury real history in placeholder
        // rows (VT500 §scroll region hygiene; port spec pins the full-screen
        // gate. xterm is slightly looser — a top-anchored region still
        // feeds history — documented divergence, `top===0 &&
        // bottom===rows-1` is the stricter, predictable half).
        if ($this->regionIsFullScreen()) {
            for ($i = 0; $i < $count; $i++) {
                $this->scrollback->push($this->rowAt($this->scrollRegionTop + $i));
            }
        }

        $this->scrollHandler->scrollUp(
            $this->buffer,
            $this->scrollRegionTop,
            $this->scrollRegionBottom,
            $count,
        );
    }

    /**
     * Push the bottom $count rows of the scroll region into scrollback,
     * then delegate the actual buffer shift to ScrollHandler.
     */
    private function scrollDown(int $count): void
    {
        $height = $this->scrollRegionBottom - $this->scrollRegionTop + 1;
        $count = min($count, $height);
        if ($count <= 0) {
            return;
        }

        // Full-screen gate — see scrollUp(). RI at a sub-region top
        // reverse-scrolls inside the region without touching the screen
        // edge, so nothing enters (and nothing should) the ring.
        // Multi-count SD pushes its rows in ascending order — the same
        // top-before-bottom reading order scrollUp uses — so the ring reads
        // oldest→newest as visual order for both directions (pushing
        // bottom-first inverted a `CSI 2 T` entry pair).
        if ($this->regionIsFullScreen()) {
            for ($i = 0; $i < $count; $i++) {
                $this->scrollback->push($this->rowAt($this->scrollRegionBottom - $count + 1 + $i));
            }
        }

        $this->scrollHandler->scrollDown(
            $this->buffer,
            $this->scrollRegionTop,
            $this->scrollRegionBottom,
            $count,
        );
    }

    /** True when the DECSTBM region spans the entire screen — the only geometry whose scroll feeds scrollback. */
    private function regionIsFullScreen(): bool
    {
        return $this->scrollRegionTop === 0
            && $this->scrollRegionBottom === $this->buffer->rows - 1;
    }

    /**
     * True when the DECSTBM region spans at least two rows — the geometry a
     * scroll actually needs. A one-row region (top === bottom) is
     * non-scrollable: xterm's scrollTToBottom/scrollTToTop bail when
     * top >= bottom, so IND/RI/LF at the margin keep the cursor on the sole
     * row instead of evicting it.
     */
    private function regionIsScrollable(): bool
    {
        return $this->scrollRegionBottom > $this->scrollRegionTop;
    }

    /**
     * Copy the row at the given absolute index as `array<int, Cell>`.
     *
     * Buffer::row() hands the row over by value (copy-on-write, readonly
     * cells), so the scrollback push pays one dispatch per row instead of
     * one bounds-checked cell read per column.
     *
     * @return array<int, Cell>
     */
    private function rowAt(int $row): array
    {
        return $this->buffer->row($row);
    }

    /**
     * Resize the active Buffer and, when alt-screen state is saved, the
     * saved main Buffer to the new dimensions, preserving content overlap.
     *
     * A resize while in the alt screen (or in DECSET 47/1047 no-save alt)
     * must not leave a stale-size grid waiting behind the swap — leaving
     * alt would otherwise restore the old dimensions (real terminals
     * resize both screens).
     */
    public function resizeBuffers(int $cols, int $rows): void
    {
        // A DEC 2026 synchronized-output window can queue mutations whose
        // absolute (row, col) sit past a smaller grid. Drain the queue against
        // the OLD grid BEFORE resizing so flushPendingMutations() — an
        // in-library writer — never replays an out-of-range coordinate into the
        // strict Buffer::put(). withSize() then keeps only the intersection, so
        // cells that fall off the new grid are dropped exactly as they were
        // before put() became strict.
        $this->flushPendingMutations();
        $oldRows = $this->buffer->rows;
        // A full-screen scroll region must track the screen across a resize
        // GROWTH: under the scrollback full-screen gate (w4-vt) a stale
        // [0, oldRows-1] region becomes a strict sub-region after the view
        // grows, permanently silencing history for apps that never re-issue
        // DECSTBM (the plain-shell-in-a-resized-window case).
        $wasFullScreenRegion = $this->scrollRegionTop === 0
            && $this->scrollRegionBottom === $oldRows - 1;
        $this->buffer = $this->buffer->withSize($cols, $rows);
        // Tab stops follow the constructor's TabHandler::defaults($cols)
        // law — no stop lives outside the grid. A SHRINK re-trims stops
        // that fell past the new width so a dropped stop can never revive
        // after a later widening (pairs with the set-time trim in
        // Terminal\Terminal::withTabStops()).
        foreach ($this->tabStops as $stopCol => $_) {
            if ($stopCol >= $cols) {
                unset($this->tabStops[$stopCol]);
            }
        }
        // The saved alt-state buffer must follow the active one, or
        // leaving DEC 1049/1047 later would restore a stale-size grid into
        // an already-resized terminal (real terminals resize both screens).
        if ($this->savedBuffer !== null) {
            $this->savedBuffer = $this->savedBuffer->withSize($cols, $rows);
        }
        // Deferred-wrap + bounds maintenance on the new geometry, mirroring
        // charmbracelet/x/vt Emulator.Resize (emulator.go L218-221): a
        // phantom cell that became a plain in-bounds position after a width
        // growth resolves to a real advance; any out-of-range cursor is
        // clamped back into the grid.
        $cursor = $this->cursor;
        if ($this->wrapPending && $cursor->col < $cols - 1) {
            $this->wrapPending = false;
            $this->cursor = $cursor->withCol($cursor->col + 1);
            $cursor = $this->cursor;
        }
        $clampedCol = min($cursor->col, $cols - 1);
        $clampedRow = min($cursor->row, $rows - 1);
        if ($clampedCol !== $cursor->col || $clampedRow !== $cursor->row) {
            $this->cursor = $cursor->withCol($clampedCol)->withRow($clampedRow);
        }
        if ($this->scrollRegionBottom > $rows - 1) {
            $this->scrollRegionBottom = $rows - 1;
            $this->scrollRegionTop = min($this->scrollRegionTop, $rows - 1);
            if ($this->scrollRegionTop >= $this->scrollRegionBottom) {
                // The shrink pushed the whole region off (or onto a single
                // row of) the new screen. A degenerate [r,r] clamp strands
                // the cursor at the last row and freezes scrolling — every
                // line fed past it silently destroyed the row's content
                // (DECSTBM 20;23 + resize to 10 rows clamped to [9,9]). xterm
                // resets the margins to full screen when the region cannot
                // survive the resize; a sub-region that still fits keeps its
                // clamp above.
                $this->scrollRegionTop = 0;
                $this->scrollRegionBottom = $rows - 1;
            }
        } elseif ($wasFullScreenRegion) {
            $this->scrollRegionBottom = $rows - 1;
        }
        // The parked DECSTBM (1049 swap) follows the same law as the active
        // one: clamp an outgrown saved region, and keep a saved full-screen
        // region full-screen across a resize, or the post-restore scrollback
        // gate would see a stale sub-region.
        if ($this->savedScrollRegionBottom !== null && $this->savedScrollRegionTop !== null) {
            $savedWasFullScreen = $this->savedScrollRegionTop === 0
                && $this->savedScrollRegionBottom === $oldRows - 1;
            if ($this->savedScrollRegionBottom > $rows - 1) {
                $this->savedScrollRegionBottom = $rows - 1;
                $this->savedScrollRegionTop = min($this->savedScrollRegionTop, $rows - 1);
                // Same degenerate-clamp law as the active region above: the
                // parked margins must not hand back a [r,r] region on
                // leaving alt either.
                if ($this->savedScrollRegionTop >= $this->savedScrollRegionBottom) {
                    $this->savedScrollRegionTop = 0;
                    $this->savedScrollRegionBottom = $rows - 1;
                }
            } elseif ($savedWasFullScreen) {
                $this->savedScrollRegionBottom = $rows - 1;
            }
        }
    }

    /**
     * DEC 25 (DECTCEM) cursor visibility — the ONLY write path for this
     * bit.
     *
     * One boolean lives in two public value objects: {@see Cursor::$visible}
     * is what renderers read (candy-vcr's rasterizers consume it directly)
     * and {@see Mode::$cursorVisible} is what the DEC-mode snapshot reports.
     * Flipping them independently let the two sources of truth drift; every
     * visibility change now funnels through this method so the pair moves
     * atomically. Alt-screen saves carry Cursor::$visible across the swap.
     */
    public function setCursorVisible(bool $visible): void
    {
        $this->mode = $this->mode->withCursorVisible($visible);
        $this->cursor = $this->cursor->withVisible($visible);
    }

    /**
     * Enter the alt screen (DEC 1049 set). Saves the current Buffer +
     * Cursor + Sgr + SCS designations + origin mode and swaps in a fresh
     * blank Buffer of the same size. This is the AUX save slot — the
     * DECSC/CSI s GENERAL slot is never consumed by it (xterm keeps the two
     * independent; `less` saving with ESC 7 before entering alt must still
     * find its rendition on the way back). The companions only PARK for the
     * duration so the alt screen starts with its own empty slot, matching
     * xterm's per-screen saved cursor. The DECSTBM scroll region rides the
     * same save: the alt screen starts on full margins and a DECSTBM issued
     * inside alt never leaks back to the main screen.
     *
     * Re-entering while already ALT_FULL is a no-op, and so is `?1049h`
     * arriving inside the DECSET 47/1047 no-save alt (upgrading would
     * overwrite the single saved-buffer slot with the alt buffer itself and
     * lose the main screen). A `?1049h` arriving while the DEC 1048
     * cursor-only swap is live UPGRADES to the full swap — xterm-411 runs
     * save+swap+clear on the 1049 set whatever the cursor-save state was,
     * and dropping it here would also strand the caller, because the
     * matching `?1049l` would no-op against a cursor-only variant.
     *
     * The fresh cursor homes and keeps DECTCEM visibility, but CARRIES the
     * DECSCUSR shape across the swap — see the body for the xterm-411 lines
     * that make cursor style per-terminal rather than per-buffer.
     */
    public function enterAltScreen(): void
    {
        if (
            $this->mode->altScreenVariant === Mode::ALT_FULL
            || $this->mode->altScreenVariant === Mode::ALT_NO_SAVE
        ) {
            return;
        }
        // Arriving from the 1048 cursor-only variant means the companions are
        // already parked; parking again would overwrite that park with
        // empties.
        if (!$this->mode->isAltScreen()) {
            $this->parkGeneralCompanions();
        }
        $this->savedBuffer = $this->buffer;
        $this->savedCursor = $this->cursor;
        $this->savedSgr = $this->sgr;
        $this->savedWrapPending = $this->wrapPending;
        $this->savedCharsets = $this->charsets;
        $this->savedGl = $this->gl;
        $this->savedOriginMode = $this->mode->originMode;
        $this->savedScrollRegionTop = $this->scrollRegionTop;
        $this->savedScrollRegionBottom = $this->scrollRegionBottom;
        $this->buffer = new Buffer($this->buffer->cols, $this->buffer->rows);
        // The alt screen's own margins: DECSTBM is per-screen state here, so
        // a main-screen region must not shrink the fresh screen's scroll area
        // (mirrors the savedOriginMode save right above).
        $this->scrollRegionTop = 0;
        $this->scrollRegionBottom = $this->buffer->rows - 1;
        // CARRY the DECSCUSR shape through the swap: xterm's alt-screen entry
        // is `CursorSave(xw); ToAlternate(xw, True); ClearScreen(xw);`
        // (`charproc.c:7732-7745`, case `srm_OPT_ALTBUF_CURSOR`) and none of
        // those touches cursor style — `SavedCursor` (`ptyx.h:2347-2363`) has
        // no shape member and `ToAlternate`/`SwitchBufs` (`charproc.c:9529-9545`,
        // `charproc.c:9564-9594`) never write `screen->cursor_shape`, which is a
        // single per-terminal field (`ptyx.h:2806`) rather than a per-buffer one.
        // Homing the cursor must therefore leave the shape alone, keeping
        // `cursor->shape` equal to `mode->cursorShape` while the alt screen is live.
        $this->cursor = new Cursor(visible: $this->cursor->visible, shape: $this->cursor->shape);
        $this->wrapPending = false;
        $this->sgr = Sgr::empty();
        $this->mode = $this->mode->withAltScreenVariant(Mode::ALT_FULL);
    }

    /**
     * Leave the alt screen (DEC 1049 reset). Restores the saved Buffer
     * + Cursor + Sgr + SCS + origin mode + DECSTBM region. No-op if not
     * currently in the full-swap (or upgraded-to-full) alt mode.
     */
    public function leaveAltScreen(): void
    {
        if ($this->mode->altScreenVariant !== Mode::ALT_FULL) {
            return;
        }
        // Local capture: the unpark call below would invalidate phpstan's
        // property narrowing (conservative method-call reset); the saved
        // Buffer itself is immutable state, reading it before is identical.
        $savedBuffer = $this->savedBuffer;
        if ($savedBuffer === null) {
            return;
        }
        $this->unparkGeneralCompanions();
        $this->buffer = $savedBuffer;
        $this->cursor = $this->savedCursor ?? $this->cursor;
        $this->sgr = $this->savedSgr ?? Sgr::empty();
        $this->wrapPending = $this->savedWrapPending ?? false;
        $this->charsets = $this->savedCharsets ?? $this->charsets;
        $this->gl = $this->savedGl ?? $this->gl;
        $this->mode = $this->mode->withOriginMode($this->savedOriginMode ?? $this->mode->originMode);
        $this->scrollRegionTop = $this->savedScrollRegionTop ?? $this->scrollRegionTop;
        $this->scrollRegionBottom = $this->savedScrollRegionBottom ?? $this->scrollRegionBottom;
        $this->savedBuffer = null;
        $this->savedCursor = null;
        $this->savedSgr = null;
        $this->savedWrapPending = null;
        $this->savedCharsets = null;
        $this->savedGl = null;
        $this->savedOriginMode = null;
        $this->savedScrollRegionTop = null;
        $this->savedScrollRegionBottom = null;
        // The restored cursor is the visibility truth for the main screen —
        // re-point the Mode mirror at it so a DEC 25 toggled inside the alt
        // screen does not survive the restore (invariant).
        $this->mode = $this->mode
            ->withCursorVisible($this->cursor->visible)
            ->withAltScreenVariant(Mode::ALT_NONE);
    }

    /**
     * Enter the alt screen without saving cursor or SGR (DECSET 47, 1047).
     * Only swaps the buffer — cursor visibility is preserved.
     *
     * No-op while ANY alt-screen variant is live, not just this one: the
     * `?1049h ?47h` interleave would overwrite the single saved-buffer slot
     * with the alt buffer itself and strand the variant at ALT_NO_SAVE, so
     * the matching `?1049l` early-returns and the main screen is lost (and
     * `?47l` then hands back the alt buffer). Same protection the
     * {@see self::enterAltScreen()} guard gives the reverse direction;
     * unlike 1049 there is no upgrade to allow — DEC 47/1047 has nothing to
     * gain from a cursor-only or full alt that is already live.
     */
    public function enterAltScreenNoSave(): void
    {
        if ($this->mode->isAltScreen()) {
            return;
        }
        $this->savedBuffer = $this->buffer;
        // Do NOT save cursor or SGR
        $this->buffer = new Buffer($this->buffer->cols, $this->buffer->rows);
        $this->mode = $this->mode->withAltScreenVariant(Mode::ALT_NO_SAVE);
    }

    /**
     * Leave the alt screen (DECSET 47, 1047 reset). Restores the saved Buffer
     * only. Cursor and SGR are NOT restored (they were not saved).
     */
    public function leaveAltScreenNoSave(): void
    {
        if ($this->mode->altScreenVariant !== Mode::ALT_NO_SAVE || $this->savedBuffer === null) {
            return;
        }
        $this->buffer = $this->savedBuffer;
        $this->savedBuffer = null;
        // Do NOT restore cursor or SGR
        $this->mode = $this->mode->withAltScreenVariant(Mode::ALT_NONE);
    }

    /**
     * Enter the alt screen with cursor save only (DECSET 1048).
     * Saves cursor position but NOT buffer or SGR. The buffer is swapped
     * to a fresh blank one and cursor is reset to origin, keeping its
     * DECTCEM visibility and DECSCUSR shape. On exit, only
     * the cursor is restored.
     *
     * No-op while ANY alt-screen variant is live, mirroring the
     * {@see self::enterAltScreen()} cross-variant guard: the `?1049h ?1048h`
     * interleave would overwrite the AUX saved cursor with the alt one and
     * re-swap the buffer, then the matching `?1049l` early-returns against
     * the stranded ALT_CURSOR_ONLY variant and the main screen never comes
     * back. 1048 has nothing to upgrade (1049 is the one that upgrades FROM
     * it), so every non-ALT_NONE variant — including its own — is inert.
     */
    public function enterAltScreenCursorOnly(): void
    {
        if ($this->mode->isAltScreen()) {
            return;
        }
        $this->parkGeneralCompanions();
        $this->savedCursor = $this->cursor;
        $this->savedWrapPending = $this->wrapPending;
        $this->buffer = new Buffer($this->buffer->cols, $this->buffer->rows);
        // Homed, visibility kept, DECSCUSR shape CARRIED through. NOTE the
        // asymmetry with xterm: DEC 1048 there is `srm_SAVE_CURSOR`
        // (`ptyx.h:1275`), a bare `CursorSave(xw)` / `CursorRestore(xw)` with
        // NO buffer swap at all (`charproc.c:7915-7922`); sugar-vterm's 1048 is a
        // cursor-only alt swap, which is this port's own pre-existing model.
        // The shape survives either way for the same reason — cursor style is
        // per-terminal and `SavedCursor` carries none (see
        // {@see self::enterAltScreen()} for those lines).
        $this->cursor = new Cursor(visible: $this->cursor->visible, shape: $this->cursor->shape);
        $this->wrapPending = false;
        $this->mode = $this->mode->withAltScreenVariant(Mode::ALT_CURSOR_ONLY);
    }

    /**
     * Leave the alt screen (DECSET 1048 reset). Restores cursor position only.
     * Buffer and SGR are NOT restored (they were not saved).
     */
    public function leaveAltScreenCursorOnly(): void
    {
        if ($this->mode->altScreenVariant !== Mode::ALT_CURSOR_ONLY) {
            return;
        }
        // Local capture (same narrowing law as leaveAltScreen()).
        $savedCursor = $this->savedCursor;
        if ($savedCursor === null) {
            return;
        }
        $this->unparkGeneralCompanions();
        $this->cursor = $savedCursor;
        $this->wrapPending = $this->savedWrapPending ?? false;
        $this->savedCursor = null;
        $this->savedWrapPending = null;
        // Do NOT restore buffer or SGR. Same visibility re-point as the
        // full 1049 restore: the saved cursor is the truth.
        $this->mode = $this->mode
            ->withCursorVisible($this->cursor->visible)
            ->withAltScreenVariant(Mode::ALT_NONE);
    }

    /**
     * Append a combining character to the previous cell (column cur-1).
     * If the previous cell is out of bounds or is a continuation cell,
     * the combining mark is silently dropped.
     *
     * When synchronized-output (DEC 2026) mode is active, the mutation is
     * queued for later flush; otherwise it is applied immediately.
     */
    private function attachCombiningChar(string $combining): void
    {
        $r = $this->cursor->row;
        // While the phantom cell is armed the last glyph sits UNDER the
        // cursor (not one before it) — attach there instead.
        $c = $this->wrapPending ? $this->cursor->col : $this->cursor->col - 1;

        if ($c < 0) {
            return; // Nothing before cursor to attach to.
        }

        $prev = $this->buffer->cell($r, $c);

        // Don't attach to a wide-char continuation cell — skip.
        if ($prev->continuation) {
            return;
        }

        $updated = $prev->withCombining($combining);

        if (
            $combining === "\u{FE0F}"
            && $updated->combiningCount > $prev->combiningCount
            && $this->presentationWidens($r, $c, $updated->grapheme . $updated->combining, $prev->rendition)
        ) {
            $this->widenToEmojiPresentation($r, $c, $updated);
            return;
        }

        if ($this->mode->syncUpdate) {
            $this->queueMutation($r, $c, $updated);
            return;
        }
        $this->buffer->put($r, $c, $updated);
    }

    /**
     * True when U+FE0F just turned the 1-cell glyph at ($row, $col) into a
     * 2-cell cluster that this grid can re-lay out as a wide pair.
     *
     * The width verdict is sugar-core's Width::string() on the whole cluster
     * (Extended_Pictographic base + VS16 = 2; VS15 or any other base stays
     * 1, so a keycap `1` U+FE0F U+20E3 is untouched), which keeps the grid in
     * step with every pane that measured the same text before writing it.
     * A host already followed by its own continuation is wide already, and a
     * DECDWL line keeps its glyph-plus-pad geometry, so neither re-lays out.
     */
    private function presentationWidens(int $row, int $col, string $cluster, Rendition $rendition): bool
    {
        if ($rendition === Rendition::DoubleWidth || $this->buffer->cols < 2) {
            return false;
        }
        if ($col + 1 < $this->buffer->cols && $this->buffer->cell($row, $col + 1)->continuation) {
            return false;
        }
        return Width::string($cluster) === 2;
    }

    /**
     * Re-lay out the glyph at ($row, $col) as a wide pair once VS16 arrived.
     *
     * Mirrors charmbracelet/x/vt, which writes a whole grapheme cluster at
     * the width x/ansi scores for it: the base was printed 1 cell wide
     * before its selector arrived (the rune stream has no look-ahead), so the
     * pair is claimed now, exactly as kitty, WezTerm and Ghostty widen the
     * cell on VS16. With room on the row the glyph takes the column the
     * cursor sits on as its tail. Parked on the last column (phantom cell
     * armed) it cannot widen in place, so it wraps the way any wide glyph
     * that misses the margin does: the old cell is blanked and the pair lands
     * at column 0 of the next line. With DECAWM off there is nowhere to go,
     * so the glyph keeps its single cell, the mark attached.
     */
    private function widenToEmojiPresentation(int $row, int $col, Cell $glyph): void
    {
        if ($col + 1 >= $this->buffer->cols) {
            if (!$this->mode->autoWrap) {
                $this->putCell($row, $col, $glyph);
                return;
            }
            $this->putCell($row, $col, $this->eraseHandler->blankCell($this->sgr));
            $this->cursor = $this->lineFeedNext();
            $row = $this->cursor->row;
            $col = 0;
            // The target line's DEC rendition stamp wins, as for any print.
            $glyph = $glyph->withRendition($this->buffer->cell($row, $col)->rendition);
        }

        $this->eraseWidePartners($row, $col, $col + 1);
        $this->putCell($row, $col, $glyph);
        $this->putCell($row, $col + 1, Cell::continuation($glyph));

        $nextCol = $col + 2;
        $this->cursor = $this->cursor->withCol(min($this->buffer->cols - 1, $nextCol));
        $this->wrapPending = $nextCol >= $this->buffer->cols;
    }

    /**
     * Erase the partner half-cells of double-width pairs orphaned when the
     * column span [fromCol, toCol] of a row is overwritten — head→tail and
     * tail→head both directions.
     *
     * xterm clears the other half of a double-width character whenever either
     * half is painted over (`eraseDoubleCell()` fed from the print path in
     * xterm-411 `charproc.c`); without this, a narrow glyph written over a
     * wide base leaves the old continuation as a styled ghost, a glyph
     * written over a continuation orphans the old base, and a wide glyph
     * written one column off an old wide pair doubles the orphan tail.
     * The exposed partner takes the BCE blank, exactly like every other
     * erase in this emulator ({@see EraseHandler::blankCell()}).
     *
     * Must run BEFORE the new glyph is painted, while the old pairs are still
     * in the grid. A pair whose two halves lie both inside the span is
     * covered by the write itself and needs no partner action; only the
     * outside half is orphaned.
     */
    private function eraseWidePartners(int $row, int $fromCol, int $toCol): void
    {
        for ($col = max(0, $fromCol); $col <= min($this->buffer->cols - 1, $toCol); $col++) {
            if ($this->buffer->cell($row, $col)->continuation) {
                // This half is a pair's tail: its base sits one column left.
                $head = $col - 1;
                if ($head >= 0 && $head < $fromCol) {
                    $this->putCell($row, $head, $this->eraseHandler->blankCell($this->sgr));
                }
                continue;
            }
            // This half is a base: its tail sits one column right, if any.
            $tail = $col + 1;
            if (
                $tail > $toCol
                && $tail < $this->buffer->cols
                && $this->buffer->cell($row, $tail)->continuation
            ) {
                $this->putCell($row, $tail, $this->eraseHandler->blankCell($this->sgr));
            }
        }
    }

    /**
     * Write a cell to the buffer, or queue it when synchronized output
     * (DEC 2026) mode is active.
     *
     * @see flushPendingMutations()
     */
    private function putCell(int $row, int $col, Cell $cell): void
    {
        if ($this->mode->syncUpdate) {
            $this->queueMutation($row, $col, $cell);
            return;
        }
        $this->buffer->put($row, $col, $cell);
    }

    /**
     * Replay all pending mutations accumulated during synchronized-output
     * (DEC 2026) mode and clear the queue.
     */
    private function flushPendingMutations(): void
    {
        foreach ($this->pendingMutations as $mutation) {
            $this->buffer->put($mutation['row'], $mutation['col'], $mutation['cell']);
        }
        $this->pendingMutations = [];
    }

    /**
     * Deep-copy on clone: PHP's default semantics would leave the clone
     * writing THROUGH into the original's grid and scrollback ring, so
     * `clone $terminal` (the snapshot/rewind idiom every consumer reaches
     * for) silently corrupted the state it was meant to preserve.
     *
     * Only the two mutable aggregates matter — {@see Buffer}'s grid and
     * the alt-screen {@see Scrollback} ring (plus the parked main-screen
     * buffer while in alt). Cursor, Sgr, Mode, Cell, Color and Hyperlink
     * are immutable value objects: every mutation replaces rather than
     * edits, so sharing them across clones is safe. Arrays
     * (charsets/replies/tabStops/palette/pendingMutations) copy by value,
     * and the objects inside them are immutable for the same reason.
     */
    public function __clone(): void
    {
        $this->buffer = clone $this->buffer;
        $this->scrollback = clone $this->scrollback;
        if ($this->savedBuffer !== null) {
            $this->savedBuffer = clone $this->savedBuffer;
        }
    }
}
