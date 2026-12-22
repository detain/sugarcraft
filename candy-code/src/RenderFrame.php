<?php

declare(strict_types=1);

namespace SugarCraft\Code;

use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Tui\DisplayPath;
use SugarCraft\Code\Tui\Transcript\TranscriptLayout;

/**
 * The per-frame mutable state of one {@see Renderer::renderView()} paint.
 *
 * These fields used to be fourteen process-global statics directly on
 * {@see Renderer}. They were only ever correct because rendering is serial:
 * the registries here are POSITIONAL to the frame being built — rows are
 * recorded while the transcript is walked and consumed after the shell is
 * composed — so two renders in flight at once would have marked each other's
 * rows and registered each other's zones. Collecting them into one object
 * gives that serial contract a name and a lifetime: {@see Renderer::renderView()}
 * owns one instance per paint, threads it through the pipeline, and publishes
 * it when the frame is done, which is what between-frame readers (the mouse
 * hit-test, the wheel clamp, the text selection) query.
 *
 * What stays on {@see Renderer} is deliberately NOT here: the content-keyed
 * render memos and the shared zone Scanner are genuinely process-scoped (their
 * own docblocks say why — a click arrives BETWEEN frames, and the image/markdown
 * caches exist to survive frames). The four compositor inputs below are
 * frame-scoped by their contract (each is "set around one paint and reset on
 * the way out", declared by the shell through
 * {@see Renderer::setPaletteAbandoned()} / {@see Renderer::setAgentsPaneDocked()} /
 * {@see Renderer::setAgentView()} / {@see Renderer::setFocusedToolRowKeys()});
 * they ride a {@see beginNext()} swap
 * because they are declared before the paint they belong to, not during it.
 *
 * The class is mutable by design — it accumulates during a serial paint — and
 * it is public only as {@see Renderer}'s internal storage: nothing outside
 * `Renderer` should construct or fill one.
 *
 * What the shell hands the renderer of an open Agent View ({@see \SugarCraft\Code\App\App::agentViewFrame()}):
 *
 * @phpstan-type OpenView array{id: string, name: string, state: ?\SugarCraft\Code\Agents\Live\AgentLiveState, rows: list<Message>, composer: ?string, to: ?string, outlook: ?\SugarCraft\Code\Host\Runs\RunOutlook, attach: ?\SugarCraft\Code\Tui\AgentOutputState, siblings: list<string>, transcript: bool, workflow: ?\SugarCraft\Code\Tui\Workflow\WorkflowViewState}
 */
final class RenderFrame
{
    /**
     * Tool-call rows this frame wants clickable, in document order, keyed by
     * call id (first-wins, so the key lookup replaces the O(n²) scan audit
     * 15b-10 measured away).
     *
     * @var array<array-key, array{id: string, label: string}>
     */
    private array $toolCallZones = [];

    /**
     * The styled HEAD of every tool row this frame emitted, in document order
     * — the classification {@see \SugarCraft\Code\Renderer::fitToPane()} keys
     * its truncate-instead-of-wrap branch off. A SEPARATE list from
     * {@see $toolCallZones} on purpose: that one is a CLICK registry (empty
     * when clicks are off or an id is off-charset), and keying the LAYOUT
     * decision off it made tool rows wrap in exactly those states. This one is
     * recorded unconditionally. See {@see \SugarCraft\Code\Renderer::fitToPane()}
     * for the full reason.
     *
     * @var list<string>
     */
    private array $toolRowHeads = [];

    /**
     * The {@see Chat::expanded()} key of each row in {@see $toolRowHeads}, by
     * the same index: which output a head on screen belongs to, known with
     * clicks off too.
     *
     * @var list<string>
     */
    private array $toolRowKeys = [];

    /**
     * Where the viewport stood in the transcript this frame laid out: the
     * body row at its top (negative while the tab strip is above it) and its
     * height; then the columns and rows the chat was painted at, which under
     * the shell are its pane's and not the terminal's. Null for a frame that
     * kept no layout.
     *
     * @var array{0: int, 1: int, 2: int, 3: int}|null
     */
    private ?array $transcriptView = null;

    /**
     * For a frame of the transcript's end alone: the layout of that end, which
     * {@see $transcriptView} counts its rows in, and the visible row it starts
     * at. Null for a whole frame, whose layout the block cache keeps.
     *
     * @var array{0: TranscriptLayout, 1: int}|null
     */
    private ?array $transcriptEnd = null;

    /**
     * The key of the one thought Ctrl+O reaches in this frame — the only
     * collapsed row {@see \SugarCraft\Code\Renderer::renderThought()} may
     * advertise the chord on. Set at the top of the paint from
     * {@see Chat::latestThoughtKey()}.
     */
    private ?string $ctrlOThoughtKey = null;

    /**
     * How this frame's tool rows shorten a file path: the painted chat's
     * session directory. Set at the top of the paint; without it a path is
     * shown as the call gave it.
     */
    private ?DisplayPath $displayPath = null;

    /**
     * Palette rows this frame wants clickable, as the FULLY rendered box lines
     * they became. Collected before the overlay composite and marked after it:
     * Veil measures the overlay it centres, and a sentinel pair measures ~29
     * columns, so a row marked before the composite shifts the whole palette
     * left and clips short. See {@see \SugarCraft\Code\Renderer::markPaletteItems()}.
     *
     * @var list<array{id: string, line: string}>
     */
    private array $paletteItemZones = [];

    /**
     * Session picker rows this frame wants clickable (E744 WS4), as the fully
     * rendered overlay lines they became — the same pre-composite detour
     * {@see $paletteItemZones} documents, for the identical reason.
     *
     * `acts` carries the highlighted row's action glyphs (verb => styled
     * glyph), wrapped as `session-act:` zones inside the row's own.
     *
     * @var list<array{id: string, line: string, acts: array<string, string>}>
     */
    private array $sessionRowZones = [];

    /**
     * D23 (plan :203) folder-picker rows this frame wants clickable, as the
     * fully rendered overlay lines they became — the same pre-composite
     * detour the palette registry documents, for the identical reason.
     * See {@see \SugarCraft\Code\Renderer::markDirRows()}.
     *
     * @var list<array{id: string, line: string}>
     */
    private array $dirRowZones = [];

    /**
     * D23 (plan :203) history-search rows this frame wants clickable, as the
     * fully rendered overlay lines they became — the same detour again.
     * See {@see \SugarCraft\Code\Renderer::markHistoryRows()}.
     *
     * @var list<array{id: string, line: string}>
     */
    private array $historyRowZones = [];

    /**
     * Live agent lines this frame wants clickable (roadmap P-C2), as
     * `['id' => runId, 'label' => the line's plain text]`, collected while the
     * transcript is built and marked once the shell is drawn — the
     * {@see $toolCallZones} detour, for the same layout reason.
     *
     * @var list<array{id: string, label: string}>
     */
    private array $agentLineZones = [];

    /** Between a run and the number of the row, in the zone id of every row after its first; no run id has it. */
    private const AGENT_LINE_REPEAT = '..';

    /** @var array<string, int> how many rows of this frame name each run */
    private array $agentLineRepeats = [];

    /**
     * Whether the palette this frame would paint is ABANDONED: open on the
     * hosted `Chat` while a keyboard-owning shell view stands in front of it.
     * While true the overlay chain skips the palette link — the ONE rule
     * ordering that chain is that the overlay on screen must be the one
     * `Chat::update()` routes the next keystroke to. Declared per paint by
     * the shell compositor; see {@see \SugarCraft\Code\Renderer::$paletteAbandoned}'s
     * original contract at {@see Renderer::setPaletteAbandoned()}.
     */
    private bool $paletteAbandoned = false;

    /**
     * Whether the Agents sidepane is docked in the frame being composited
     * (CL-2 FIX 2): the docked sidebar already lists every run, so the
     * transcript footer must not paint a SECOND listing in the same frame.
     * Same per-paint handoff as {@see $paletteAbandoned}.
     */
    private bool $agentsPaneDocked = false;
    /** {@see noteWaitingCall()}; read off the Chat by the paint itself, so never handed to the next frame. */
    private ?string $waitingCall = null;
    /**
     * Background jobs the shell reports as running for this paint, shown as the
     * status bar's "N bg" segment. Plain int, not a supervisor read: the
     * renderer stays ignorant of the background subsystem, and the count is
     * wired in by the shell compositor the same way the other per-paint
     * signals are.
     */
    private int $backgroundJobCount = 0;

    /**
     * The row-unit keys the shell's SETTLED `Ctrl+F` cursor stands on
     * (v2:a11y-F1, W7-B), or the empty list while no cursor is settled.
     * The keys are the same ones {@see Chat::$expanded} is keyed by, so the
     * highlight follows the ROWS the user picked — identity, not position —
     * exactly like the `Ctrl+O` that answers them. Declared per paint by the
     * shell; it is the shell's state, not the chat's.
     *
     * @var list<string>
     */
    private array $focusedToolRowKeys = [];

    /**
     * The Agent View the shell has open for this frame (roadmap P-C2), as
     * {@see \SugarCraft\Code\App\App::agentViewFrame()} built it, or null for
     * the parent transcript. The view's state is the SHELL's, so it reaches
     * this frame the same way {@see $paletteAbandoned} does.
     *
     * @var OpenView|null
     */
    private ?array $agentView = null;

    /**
     * The Agent View this frame was painted with. Unlike {@see $agentView} it
     * stays after the paint: a key pressed between frames is answered from the
     * transcript that is on screen.
     *
     * @var OpenView|null
     */
    private ?array $paintedView = null;

    /** @var \WeakReference<AgentLiveRegistry>|null the runs of the chat this frame was painted for */
    private ?\WeakReference $paintedOver = null;

    /**
     * Where this frame's top-left cell sits on the TERMINAL, as 0-based
     * `[col, row]` deltas (`[0, 0]` when this renderer's frame IS the root).
     * Reset at the start of every {@see \SugarCraft\Code\Renderer::scanRoot()}
     * pass and re-declared by a hosting compositor after it places the frame;
     * mouse consumers subtract it before hit-testing. See
     * {@see Renderer::setZoneOrigin()}.
     *
     * @var array{0: int, 1: int}
     */
    private array $zoneOrigin = [0, 0];

    /**
     * The rectangle of THIS frame a mouse drag may select text in, as
     * inclusive 1-based `[rowFrom, rowTo, colFrom, colTo]` cells, or null when
     * nothing on it is selectable. Measured after the tail clip and scroll
     * window, and withheld while an overlay owns the frame.
     *
     * @var array{0:int,1:int,2:int,3:int}|null
     */
    private ?array $selectableRegion = null;

    /**
     * THIS frame's lines, unhighlighted — what a finished selection is read
     * from, because the release that copies arrives between frames.
     *
     * @var list<string>
     */
    private array $selectableLines = [];

    /**
     * How many content lines this frame had to drop off the top to fit the
     * terminal — the largest {@see Chat::scrollOffset()} that still shows a
     * full screen of transcript. The wheel event that needs it arrives
     * BETWEEN frames, so it can only be clamped against what was painted.
     */
    private int $maxScrollOffset = 0;

    /** See {@see noteScreenRows()}. */
    private int $transcriptRows = 0;

    /** See {@see noteScreenRows()}. */
    private int $statusBarRow = 0;

    /** See {@see noteScreenRows()}. */
    private int $transcriptCols = 0;

    /** Whether {@see $maxScrollOffset} counts rows nobody has laid out yet. */
    private bool $maxScrollOffsetGuessed = false;

    /** The offset this frame shows when the chat is scrolled further up; null when it shows that. */
    private ?int $scrolledShortAt = null;

    /**
     * How far this frame's keybinding reference overflowed its box, in lines;
     * 0 when it fits or was not painted. {@see Chat::withKeyHelp()} clamps
     * against it, and {@see \SugarCraft\Code\Renderer::renderKeyHelp()} runs
     * FIRST in the overlay chain so every painted frame re-measures it.
     */
    private int $keyHelpMaxOffset = 0;

    /**
     * The transcript-layout writes (tool-row heads, tool-call zones, agent
     * line zones) made since {@see beginCapture()}, in order, or null while
     * nothing is capturing. The windowed transcript keeps them beside a
     * block's bytes so that a block it does not render again still leaves
     * the frame's registries exactly as a render would ({@see replay()}).
     *
     * @var list<array{0: string, 1: mixed, 2?: string}>|null
     */
    private ?array $capture = null;

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    /**
     * The frame for the next paint, begun from this published one.
     *
     * Only the four compositor INPUTS are carried: they describe the shell
     * state App::view arms around each paint (palette handoff, docked Agents
     * pane, open Agent View, settled `Ctrl+F` row cursor) and reset after it,
     * so the fresh frame must see
     * them to build the frame the user is looking at. Everything else —
     * registries, zone origin, selection, offsets — is reborn empty from the
     * chat state renderView walks; a leftover row from a previous frame would
     * be marked at the wrong place (or registered twice, which makes the zone
     * scan throw).
     */
    public function beginNext(): self
    {
        $next = new self();
        $next->paletteAbandoned = $this->paletteAbandoned;
        $next->agentsPaneDocked = $this->agentsPaneDocked;
        $next->backgroundJobCount = $this->backgroundJobCount;
        $next->agentView = $this->agentView;
        $next->focusedToolRowKeys = $this->focusedToolRowKeys;

        return $next;
    }

    // ------------------------------------------------------------------
    // Click/layout registries (built during the walk, consumed after it)
    // ------------------------------------------------------------------

    /**
     * Remember tool call $key as a clickable row, first call per id winning
     * (a duplicate zone id makes the scan throw and costs the frame every
     * zone — see {@see \SugarCraft\Code\Renderer::recordToolCallZone()} for
     * the guards that decide whether a row is recordable at all).
     */
    public function recordToolCallZone(string $key, string $label): void
    {
        // Keyed by id so the first-wins check is a lookup. A scan here made
        // the frame quadratic in the number of tool calls (audit 15b-10).
        if ($this->capture !== null) {
            $this->capture[] = ['z', $key, $label];
        }
        if (isset($this->toolCallZones[$key])) {
            return;
        }

        $this->toolCallZones[$key] = ['id' => $key, 'label' => $label];
    }

    /** @return array<array-key, array{id: string, label: string}> in document order, keyed by id */
    public function toolCallZones(): array
    {
        return $this->toolCallZones;
    }

    /** Note the styled head of a tool row this frame emitted, in document order, and its expansion key. */
    public function recordToolRowHead(string $head, string $key = ''): void
    {
        if ($this->capture !== null) {
            $this->capture[] = ['h', $head, $key];
        }
        $this->toolRowHeads[] = $head;
        $this->toolRowKeys[] = $key;
    }

    /** @return list<string> */
    public function toolRowHeads(): array
    {
        return $this->toolRowHeads;
    }

    /** @return list<string> */
    public function toolRowKeys(): array
    {
        return $this->toolRowKeys;
    }

    public function noteTranscriptView(int $top, int $rows, int $chatCols, int $chatRows): void
    {
        $this->transcriptView = [$top, $rows, $chatCols, $chatRows];
    }

    /** @return array{0: int, 1: int, 2: int, 3: int}|null */
    public function transcriptView(): ?array
    {
        return $this->transcriptView;
    }

    public function noteTranscriptEnd(TranscriptLayout $layout, int $from): void
    {
        $this->transcriptEnd = [$layout, $from];
    }

    /** @return array{0: TranscriptLayout, 1: int}|null */
    public function transcriptEnd(): ?array
    {
        return $this->transcriptEnd;
    }

    public function resetToolRowHeads(): void
    {
        $this->toolRowHeads = [];
        $this->toolRowKeys = [];
    }

    /**
     * Set the three transcript-layout registries (tool-row heads, tool-call
     * zones, agent-line zones) to what they held at some earlier point of a
     * frame. The windowed transcript calls this with last frame's
     * registries cut back to the first block it paints again, so the frame
     * ends up with exactly the entries a walk of every block makes.
     *
     * @param list<string>                                      $heads
     * @param array<array-key, array{id: string, label: string}> $toolCallZones
     * @param list<array{id: string, label: string}>             $agentLineZones
     * @param list<string>                                      $rowKeys        each head's expansion key
     */
    public function restoreTranscriptRegistries(array $heads, array $toolCallZones, array $agentLineZones, array $rowKeys = []): void
    {
        $this->toolRowHeads = $heads;
        $this->toolRowKeys = $rowKeys;
        $this->toolCallZones = $toolCallZones;
        $this->agentLineZones = $agentLineZones;
        $this->agentLineRepeats = array_count_values(array_map(self::agentLineRun(...), array_column($agentLineZones, 'id')));
    }

    public function noteCtrlOThoughtKey(?string $key): void
    {
        $this->ctrlOThoughtKey = $key;
    }

    public function ctrlOThoughtKey(): ?string
    {
        return $this->ctrlOThoughtKey;
    }

    public function noteDisplayPath(DisplayPath $paths): void
    {
        $this->displayPath = $paths;
    }

    public function displayPath(): ?DisplayPath
    {
        return $this->displayPath;
    }

    /**
     * Remember one rendered palette box line as a clickable item row.
     *
     * @param array{id: string, line: string} $item
     */
    public function recordPaletteItemZone(array $item): void
    {
        $this->paletteItemZones[] = $item;
    }

    /** @return list<array{id: string, line: string}> in row order */
    public function paletteItemZones(): array
    {
        return $this->paletteItemZones;
    }

    /**
     * Remember one rendered session-picker overlay line as a clickable row.
     *
     * @param array{id: string, line: string, acts: array<string, string>} $row
     */
    public function recordSessionRowZone(array $row): void
    {
        $this->sessionRowZones[] = $row;
    }

    /** @return list<array{id: string, line: string, acts: array<string, string>}> in row order */
    public function sessionRowZones(): array
    {
        return $this->sessionRowZones;
    }

    /**
     * Remember one rendered folder-picker overlay line as a clickable row.
     *
     * @param array{id: string, line: string} $row
     */
    public function recordDirRowZone(array $row): void
    {
        $this->dirRowZones[] = $row;
    }

    /** @return list<array{id: string, line: string}> in row order */
    public function dirRowZones(): array
    {
        return $this->dirRowZones;
    }

    /**
     * Remember one rendered history-search overlay line as a clickable row.
     *
     * @param array{id: string, line: string} $row
     */
    public function recordHistoryRowZone(array $row): void
    {
        $this->historyRowZones[] = $row;
    }

    /** @return list<array{id: string, line: string}> in row order */
    public function historyRowZones(): array
    {
        return $this->historyRowZones;
    }

    /**
     * Remember one line that names a run as a clickable row. A run named by
     * several rows has a zone in each, told apart by {@see AGENT_LINE_REPEAT}:
     * one zone id drawn twice would cost the whole frame its zones.
     *
     * @param array{id: string, label: string} $line
     */
    public function recordAgentLineZone(array $line): void
    {
        if ($this->capture !== null) {
            $this->capture[] = ['a', $line];
        }
        $nth = $this->agentLineRepeats[$line['id']] = ($this->agentLineRepeats[$line['id']] ?? 0) + 1;
        if ($nth > 1) {
            $line['id'] .= self::AGENT_LINE_REPEAT . $nth;
        }
        $this->agentLineZones[] = $line;
    }

    /** The run $key of a clicked line names, whichever of its rows was clicked. */
    public static function agentLineRun(string $key): string
    {
        return (string) preg_replace('/' . preg_quote(self::AGENT_LINE_REPEAT, '/') . '[0-9]+$/D', '', $key);
    }

    /**
     * How many tool-call zones and agent-line zones are recorded so far. A
     * windowed transcript notes this before each block, so the zone marking
     * can start at the first zone of the first block it paints.
     *
     * @return array{0: int, 1: int}
     */
    public function zoneCounts(): array
    {
        return [\count($this->toolCallZones), \count($this->agentLineZones)];
    }

    /** Start keeping every transcript-layout write, see {@see $capture}. */
    public function beginCapture(): void
    {
        $this->capture = [];
    }

    /**
     * Stop capturing and hand back the writes made since {@see beginCapture()}.
     *
     * @return list<array{0: string, 1: mixed, 2?: string}>
     */
    public function endCapture(): array
    {
        $writes = $this->capture ?? [];
        $this->capture = null;

        return $writes;
    }

    /**
     * Make again, in order, writes an earlier {@see endCapture()} returned:
     * the registries end up as if the block that made them had been rendered
     * at this point of the frame, first-wins zone ids included.
     *
     * @param list<array{0: string, 1: mixed, 2?: string}> $writes
     */
    public function replay(array $writes): void
    {
        foreach ($writes as $write) {
            if ($write[0] === 'h') {
                $this->recordToolRowHead($write[1], $write[2] ?? '');
            } elseif ($write[0] === 'z') {
                $this->recordToolCallZone($write[1], $write[2] ?? '');
            } else {
                $this->recordAgentLineZone($write[1]);
            }
        }
    }

    /** @return list<array{id: string, label: string}> */
    public function agentLineZones(): array
    {
        return $this->agentLineZones;
    }

    // ------------------------------------------------------------------
    // Compositor inputs (declared around one paint, ride a frame swap)
    // ------------------------------------------------------------------

    public function notePaletteAbandoned(bool $abandoned): void
    {
        $this->paletteAbandoned = $abandoned;
    }

    public function paletteAbandoned(): bool
    {
        return $this->paletteAbandoned;
    }

    public function noteAgentsPaneDocked(bool $docked): void
    {
        $this->agentsPaneDocked = $docked;
    }

    public function noteBackgroundJobCount(int $count): void
    {
        $this->backgroundJobCount = max(0, $count);
    }

    public function backgroundJobCount(): int
    {
        return $this->backgroundJobCount;
    }

    /** The tool call a prompt is open for, whose row waits instead of running. */
    public function noteWaitingCall(?string $callId): void
    {
        $this->waitingCall = $callId;
    }

    public function isWaitingCall(string $callId): bool
    {
        return $callId !== '' && $callId === $this->waitingCall;
    }

    public function agentsPaneDocked(): bool
    {
        return $this->agentsPaneDocked;
    }

    /**
     * @param OpenView|null $view
     */
    public function noteAgentView(?array $view): void
    {
        $this->agentView = $view;
    }

    /** @return OpenView|null */
    public function agentView(): ?array
    {
        return $this->agentView;
    }

    /** @param OpenView|null $view */
    public function notePaintedView(?array $view, AgentLiveRegistry $over): void
    {
        $this->paintedView = $view;
        $this->paintedOver = \WeakReference::create($over);
    }

    /**
     * @param ?AgentLiveRegistry $over the chat's registry; null for whichever chat was painted
     *
     * @return OpenView|null
     */
    public function paintedView(?AgentLiveRegistry $over = null): ?array
    {
        return $over === null || $this->paintedOver?->get() === $over ? $this->paintedView : null;
    }

    /**
     * @param list<string> $keys row-unit keys the settled cursor stands on, empty when none
     */
    public function noteFocusedToolRowKeys(array $keys): void
    {
        $this->focusedToolRowKeys = $keys;
    }

    /** @return list<string> */
    public function focusedToolRowKeys(): array
    {
        return $this->focusedToolRowKeys;
    }

    // ------------------------------------------------------------------
    // Frame outputs (published with the frame, read between frames)
    // ------------------------------------------------------------------

    /**
     * @param array{0: int, 1: int} $origin
     */
    public function setZoneOrigin(array $origin): void
    {
        $this->zoneOrigin = $origin;
    }

    public function resetZoneOrigin(): void
    {
        $this->zoneOrigin = [0, 0];
    }

    /** @return array{0: int, 1: int} */
    public function zoneOrigin(): array
    {
        return $this->zoneOrigin;
    }

    /**
     * @param array{0:int,1:int,2:int,3:int}|null $region
     */
    public function setSelectableRegion(?array $region): void
    {
        $this->selectableRegion = $region;
    }

    /** @return array{0:int,1:int,2:int,3:int}|null */
    public function selectableRegion(): ?array
    {
        return $this->selectableRegion;
    }

    /**
     * @param list<string> $lines
     */
    public function setSelectableLines(array $lines): void
    {
        $this->selectableLines = $lines;
    }

    /** @return list<string> */
    public function selectableLines(): array
    {
        return $this->selectableLines;
    }

    /** @param bool $guessed whether rows nobody has laid out yet are in $overflow */
    public function noteMaxScrollOffset(int $overflow, bool $guessed = false): void
    {
        $this->maxScrollOffset = $overflow;
        $this->maxScrollOffsetGuessed = $guessed;
    }

    public function maxScrollOffsetGuessed(): bool
    {
        return $this->maxScrollOffsetGuessed;
    }

    /**
     * How the screen was divided: the rows it had for the transcript, with
     * everything around it counted, and the 1-based row of the status bar;
     * and the columns the chat was painted at, fewer than the terminal has
     * when a pane stands beside it.
     */
    public function noteScreenRows(int $transcript, int $statusBar, int $cols): void
    {
        $this->transcriptRows = $transcript;
        $this->statusBarRow = $statusBar;
        $this->transcriptCols = $cols;
    }

    public function transcriptCols(): int
    {
        return $this->transcriptCols;
    }

    public function transcriptRows(): int
    {
        return $this->transcriptRows;
    }

    public function statusBarRow(): int
    {
        return $this->statusBarRow;
    }

    public function noteScrolledShort(int $at): void
    {
        $this->scrolledShortAt = $at;
    }

    /** The chat is scrolled to what this frame shows by now. */
    public function forgetScrolledShort(): void
    {
        $this->scrolledShortAt = null;
    }

    public function scrolledShort(): bool
    {
        return $this->scrolledShortAt !== null;
    }

    public function scrolledShortAt(): ?int
    {
        return $this->scrolledShortAt;
    }

    public function maxScrollOffset(): int
    {
        return $this->maxScrollOffset;
    }

    public function noteKeyHelpMaxOffset(int $overflow): void
    {
        $this->keyHelpMaxOffset = $overflow;
    }

    public function keyHelpMaxOffset(): int
    {
        return $this->keyHelpMaxOffset;
    }

    /**
     * Drop the between-frame zone/selection/origin state. This is what
     * {@see Renderer::clearZones()} applies to the published frame when a
     * shell paints something that does NOT contain this renderer's output —
     * stale boxes under fresh content would fire the wrong click.
     * `maxScrollOffset` and `keyHelpMaxOffset` are NOT zeroed here: every
     * paint that sets them runs before they matter, and a frame that never
     * renders must leave the last clamps standing, exactly as the loose
     * statics always did.
     */
    public function clearZoneState(): void
    {
        $this->selectableRegion = null;
        $this->selectableLines = [];
        $this->zoneOrigin = [0, 0];
        $this->paletteAbandoned = false;
    }
}
