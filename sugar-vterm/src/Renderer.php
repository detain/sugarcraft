<?php

declare(strict_types=1);

namespace SugarCraft\Vterm;

use SugarCraft\AnsiParser\Parser\HandlerAdapter;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Handler\OscHandler;
use SugarCraft\Vterm\Parser\CsiHandlerImpl;
use SugarCraft\Vterm\Parser\PenForwardingOscHandler;
use SugarCraft\Vterm\Parser\RendererHandler;

/**
 * Canonical renderer surface for the vcr path.
 *
 * Role-namespaced 2026-12-23: the old `SugarCraft\Vterm\Terminal` FQN stays
 * loadable through the class_alias shim in `src/Terminal.php` for one major,
 * so consumers written against either name reach this same class.
 *
 * Holds a Buffer, Cursor, and sugar-ansi-parser's Parser with CsiHandlerImpl +
 * PenForwardingOscHandler wired through sugar-ansi-parser's HandlerAdapter. Feed bytes
 * through `feed()` (mutates in place, returns `$this` for chaining), capture
 * frames via `snapshot()` — which deep-copies the grid so a captured frame
 * is frozen against all later feeds.
 */
final class Renderer
{
    /**
     * String-buffer ceiling for the parser's OSC/DCS accumulation, shared by
     * BOTH facade parsers (renderer here, emulator in {@see Emulator}) so
     * the hostile-payload memory bound is one constant, not two literals.
     * Equal to sugar-ansi-parser's Parser default (64 KiB) today; pinned
     * explicitly so this security bound survives parser-default drift, and
     * pinned by ParamLimitTest's facade legs.
     */
    public const MAX_STRING_BUFFER = 65536;

    private Buffer $grid;
    private Cursor $cursor;
    private Parser $parser;
    private CsiHandlerImpl $csi;
    private PenForwardingOscHandler $osc;
    private Theme $theme;
    private int $revision = 0;

    public function __construct(
        public readonly int $cols,
        public readonly int $rows,
        Buffer $grid,
        Cursor $cursor,
        Parser $parser,
        CsiHandlerImpl $csi,
        PenForwardingOscHandler $osc,
        ?Theme $theme = null,
    ) {
        $this->grid = $grid;
        $this->cursor = $cursor;
        $this->parser = $parser;
        $this->csi = $csi;
        $this->osc = $osc;
        $this->theme = $theme ?? new Theme();
    }

    public static function new(int $cols = 80, int $rows = 24, ?Theme $theme = null): self
    {
        $theme ??= new Theme();
        $grid = new Buffer($cols, $rows);
        $cursor = new Cursor();

        $csi = new CsiHandlerImpl($grid, $cursor, $theme);
        // The OSC handler feeds the CSI pen: OSC 8 links must reach the cells
        // printable() writes (ESC-2), mirroring the emulator's single-handler
        // wiring where both live inside ScreenHandler.
        $osc = new PenForwardingOscHandler($csi);

        $handler = new RendererHandler($csi, new HandlerAdapter($csi, $osc));
        // 64 KiB string-buffer cap bounds OSC/DCS payload memory. The value
        // equals sugar-ansi-parser's Parser default (65536) today; it is
        // pinned explicitly as self::MAX_STRING_BUFFER so this security bound
        // survives any future change to the parser's default.
        // forSinks() assembles the parser's HandlerAdapter over the same
        // $csi/$osc pair with this composite wired as its fallback: the adapter
        // keeps the ESC/DCS recovery legs it always forwarded, and its
        // SubparamsAwareHandler bridge keeps the colon continuation flags
        // pushed down to CsiHandlerImpl on every dispatch — no late-bound
        // back-reference to this parser exists.
        $parser = Parser::forSinks($csi, $osc, $handler, maxStringBuffer: self::MAX_STRING_BUFFER);

        return new self($cols, $rows, $grid, $cursor, $parser, $csi, $osc, $theme);
    }

    public function theme(): Theme
    {
        return $this->theme;
    }

    /**
     * Consume bytes. MUTATES this terminal in place and returns $this for
     * chaining — it does not produce a new instance (frames are frozen by
     * {@see self::snapshot()}, which deep-copies the grid at capture).
     */
    public function feed(string $bytes): self
    {
        $this->parser->feed($bytes);
        $this->revision++;
        $this->syncState();
        return $this;
    }

    /**
     * Feed captured program output: every newline is expanded to `\r\n`
     * before the bytes reach {@see self::feed()}, applying the README's
     * "Captured-stream gotcha (ONLCR)" normalisation for you. Existing
     * `\r\n` pairs and lone `\r` are collapsed to one break first, so a
     * capture with mixed terminators lands consistently. The transform is
     * idempotent — already-CRLF bytes pass through untouched — which makes
     * it safe over streams a producer may have pre-expanded.
     */
    public function feedCaptured(string $bytes): self
    {
        return $this->feed(self::expandNewlines($bytes));
    }

    /**
     * Expand every newline shape to `\r\n` in one pass: collapse `\r\n`
     * pairs, then lone `\r`, then re-expand every remaining `\n`.
     */
    private static function expandNewlines(string $bytes): string
    {
        return str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\r\n"], $bytes);
    }

    /**
     * Force any in-flight string sequence (OSC/DCS) to dispatch with its
     * current payload and reset the parser to ground.
     *
     * Mirrors {@see \SugarCraft\Vterm\Emulator::flush()} — lets vcr
     * consumers feeding a partial stream capture the final window title (or
     * any other OSC side effect) before {@see self::snapshot()} instead of
     * waiting for a terminator byte that never arrives.
     */
    public function flush(): void
    {
        $this->parser->flush();
        $this->revision++;
        $this->syncState();
    }

    /**
     * Install (or clear, with null) a DCS passthrough sink on the renderer.
     * With no sink the parser still consumes the DCS string through ST and
     * silently drops the payload — byte-identical to history; installing one
     * never changes grid or frame bytes (the return value is ignored here;
     * only the full emulator queues replies).
     */
    public function attachOnDcs(?\Closure $onDcs): self
    {
        $this->csi->onDcs = $onDcs;

        return $this;
    }

    /**
     * Alt screen (DEC 1049) belongs to the full emulator path; the vcr
     * renderer has no screen-swap machinery. These parity stubs exist so
     * consumers written against both entry points fail loudly rather than
     * discovering the asymmetry via a silent method-not-found.
     *
     * @throws \LogicException always — use {@see \SugarCraft\Vterm\Emulator}
     */
    public function enableAltScreen(): never
    {
        throw new \LogicException('Alt screen requires the full Terminal\Terminal path');
    }

    /**
     * Counterpart of {@see self::enableAltScreen()} — parity stub only.
     *
     * @throws \LogicException always — use {@see \SugarCraft\Vterm\Emulator}
     */
    public function disableAltScreen(): never
    {
        throw new \LogicException('Alt screen requires the full Terminal\Terminal path');
    }

    /**
     * Freeze the current frame: the grid is deep-copied (clone) so the
     * Snapshot is unaffected by any later {@see self::feed()}, and the
     * terminal's feed revision rides along for cheap change detection.
     */
    public function snapshot(float $time = 0.0): Snapshot
    {
        return new Snapshot(clone $this->grid, $this->cursor, $time, $this->revision);
    }

    /**
     * Monotonic write counter: bumped once per {@see self::feed()} and
     * {@see self::flush()} call. Two snapshots with equal revision and
     * equal grid are provably the same frame without a deep compare —
     * for feeds and flushes: a direct {@see self::grid()} mutation
     * changes the frame without bumping this counter.
     */
    public function revision(): int
    {
        return $this->revision;
    }

    public function cursor(): Cursor
    {
        return $this->cursor;
    }

    /**
     * Grid width. The public readonly `$cols` property stays supported;
     * this accessor is the façade-parity door — the emulator's `cols()`
     * counterpart, so one call shape reads dimensions on either entry
     * point (SV-04). The root facade has no resize path, so accessor and
     * property can never diverge here.
     */
    public function cols(): int
    {
        return $this->cols;
    }

    /** Grid height; same parity contract as {@see self::cols()}. */
    public function rows(): int
    {
        return $this->rows;
    }

    /**
     * Deferred-wrap (phantom-cell) state — mirrors the emulator's
     * {@see \SugarCraft\Vterm\Emulator::isWrapPending()}.
     */
    public function isWrapPending(): bool
    {
        return $this->csi->wrapPending();
    }

    /**
     * The LIVE mutable grid — a borrow, not a snapshot. It is the very
     * Buffer the parser writes into: callers that mutate it directly
     * (put()/fillRow()/shift ops) BYPASS the write bookkeeping — such a
     * change is visible to every later grid()/cursor() read but does NOT
     * bump {@see self::revision()} and does not move the cursor. Take a
     * {@see self::snapshot()} for a frozen copy. (The name predates this
     * contract; a rename to mutableGrid() would break every consumer,
     * so the contract is documented here — Phase 5 may upgrade.)
     */
    public function grid(): Buffer
    {
        return $this->grid;
    }

    /**
     * The OSC title stored verbatim, or null when no title has been set
     * yet — the same value contract the emulator façade keeps, so a
     * `null === $t->windowTitle()` title-check answers identically on
     * either entry point (SV-04 façade-contract parity).
     */
    public function windowTitle(): ?string
    {
        return $this->osc->lastTitle();
    }

    /**
     * The last OSC title with control bytes neutralized — the safe form for
     * display or onward propagation ({@see OscHandler::sanitizeControl()}).
     * {@see self::windowTitle()} keeps the stored-verbatim contract; a
     * never-set title stays null — there is nothing to sanitize.
     */
    public function windowTitleSanitized(): ?string
    {
        $title = $this->osc->lastTitle();

        return $title === null ? null : OscHandler::sanitizeControl($title);
    }

    private function syncState(): void
    {
        $this->grid = $this->csi->grid();
        $this->cursor = $this->csi->cursor();
    }
}
