<?php

declare(strict_types=1);

namespace SugarCraft\MdView;

use SugarCraft\Async\PollingWatcher;
use SugarCraft\Forms\Viewport\Viewport;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Width;

/**
 * Pager Model used by {@see RenderCommand} when `-p` / `--pager` is set.
 * Wraps a {@see Viewport} containing the already-rendered (styled) text.
 * Standard reader keys are forwarded to the Viewport; plain `q` / `Esc` /
 * `Ctrl+C` exit the loop (modified runes like Alt+q belong to the reader,
 * never to the exit gate).
 *
 * Resize: every `WindowSizeMsg` (SIGWINCH, plus the startup dispatch)
 * rebuilds the viewport geometry at the real terminal size, so wrapped
 * rows are clamped to the CURRENT width — a stale width used to let
 * over-long rows tear the alt-screen via terminal auto-wrap.
 *
 * Document mode: {@see withDocument()} adds a one-line status header
 * (name · scroll% · reload counter) and reserves its row. Plain
 * {@see fromContent()} stays chrome-free so golden frames never move.
 *
 * File-watch auto-reload: when armed with {@see withWatch()}, the model
 * rides a fixed 0.5 s `ReloadTickMsg` chain (MdViewModel::RELOAD_POLL_SECONDS,
 * re-armed per handled tick — the sugar-widgets Stopwatch shape). Each sweep
 * is ONE non-blocking (dev, inode, mtime, size) probe through {@see FileWatcher::pollTuple()};
 * a differing tuple consumes the baseline and queues the read+re-render for
 * the FOLLOWING tick, so a save burst never parks the loop behind a parse
 * while keys wait, and rapid edits coalesce to the newest bytes (an interval
 * bound, never a request deadline). Reload applies when the recreated file's
 * (dev, inode, mtime, size) differs from the baseline — a restore that
 * overwrites the same inode with an identical fingerprint stays invisible,
 * and `r` forces a reload of the current bytes either way. Refused replacements (oversize, device swap, binary) and
 * throwing re-renders never blank the pager: the last good frame stays, the
 * tuple is consumed, and the header marks `↻!` until the next accepted
 * reload.
 *
 * Adaptive cadence: {@see withPollingWatch()} swaps the fixed 0.5 s sweep
 * for the SugarCraft\Async\PollingWatcher primitive — the same deferred
 * apply shape and the same `r` / `↻!` laws, with the watcher's bounded
 * exponential backoff driving the ReloadTickMsg re-arm interval.
 *
 * Mirrors charmbracelet/glow's fullscreen pager view (its bubbletea model's
 * update loop: key messages in, a new immutable view state plus optional
 * commands out).
 */
final class MdViewModel implements Model
{
    /** Pager file-watch sweep interval in seconds (fixed tick, re-armed per handled ReloadTickMsg). */
    public const RELOAD_POLL_SECONDS = 0.5;

    /**
     * The chords this model owns (the Viewport takes every navigation key).
     * Config's keymap block may replace any of them; the Escape and Ctrl+C
     * quit legs are structural and never remap.
     */
    public const DEFAULT_KEYMAP = ['quit' => 'q', 'reload' => 'r', 'help' => '?'];

    /**
     * The one-row key strip — every binding from the README's table,
     * condensed — and its ever-shorter degradation tiers. Language policy,
     * stated doctrine (dated 2026-12-15): these rows are keyboard chrome,
     * not prose. Each token is a chord exactly as printed on the keycaps
     * (`j/k`, `PgUp`, `Ctrl+U/D`, `Home`, `End`, `h/l`, `r`, `q`, `?`) with a
     * few one-word labels naming what the chord does, so the family stays
     * OUT of the Lang::t pipeline on purpose: a 16-locale fan of keycap
     * literals would translate nothing a reader understands better, and the
     * tier ladder must fit inside ASCII-safe cells on the narrowest boxes.
     * This is the same posture the status line takes with its
     * symbols-not-words law; the ASCII twin swaps glyphs, never words. The
     * README's Pager section states the policy for users.
     */
    private const HELP_ROW       = '↑↓ j/k · PgUp b space f · Ctrl+U/D · Home g End G · h/l scroll · r reload · q quit · ? toggle';
    private const HELP_ROW_COMPACT = 'j/k PgUp Ctrl+U/D Home g End G h/l r reload q quit ? toggle';
    private const HELP_ROW_MINIMAL = 'j/k PgUp r reload q quit ? toggle';
    private const HELP_ROW_TOGGLE  = '? toggle';
    private const HELP_ROW_ASCII = 'up/down j/k | PgUp b space f | Ctrl+U/D | Home g End G | h/l scroll | r reload | q quit | ? toggle';

    public static function fromContent(string $content, int $width = 80, int $height = 24): self
    {
        $vp = Viewport::new($width, max(1, $height))->setContent($content);
        // Sole genesis site: every later state change rides mutate().
        return new self($vp, false);
    }

    private function __construct(
        public readonly Viewport $viewport,
        public readonly bool $exited,
        /** Source file to sweep, null when the watch is unarmed. */
        public readonly ?string $watchPath = null,
        /** fn(rawMarkdown): renderedText — supplied by {@see RenderCommand}. */
        private readonly ?\Closure $reRender = null,
        /** Baseline (dev, inode, mtime, size); [0, 0, 0, 0] means "file was absent at arm time". */
        private readonly int $watchDev = 0,
        private readonly int $watchInode = 0,
        private readonly int $watchMtime = 0,
        private readonly int $watchSize = 0,
        /** How many successful reloads this pager has applied. */
        public readonly int $reloadCount = 0,
        /** Status-header label (file basename); null keeps the frame chrome-free. */
        public readonly ?string $documentName = null,
        /** True when the latest sweep's replacement was refused at the gate. */
        public readonly bool $reloadBlocked = false,
        /** True between change-detection and the deferred read+re-render tick. */
        public readonly bool $pendingReload = false,
        /** fn(liveCols): renderedText — set ONLY when the width was not pinned (finding 014). */
        private readonly ?\Closure $reflowAt = null,
        /** action => chord for this model's own keys; starts at DEFAULT_KEYMAP. */
        public readonly array $keymap = self::DEFAULT_KEYMAP,
        /** True while the `?` key strip replaces the top body row. */
        public readonly bool $helpShown = false,
        /** Adaptive arm: PollingWatcher owns the sweep + cadence; null = fixed pump. */
        private readonly ?PollingWatcher $polling = null,
    ) {}

    /**
     * Structural clone with named overrides — the ONE derivation site, so
     * no state field can be silently zeroed by a hand-rolled copy.
     *
     * @param array{viewport?:Viewport,exited?:bool,watchPath?:?string,reRender?:?\Closure,watchDev?:int,watchInode?:int,watchMtime?:int,watchSize?:int,reloadCount?:int,documentName?:?string,reloadBlocked?:bool,pendingReload?:bool,reflowAt?:?\Closure,keymap?:array<string,string>,helpShown?:bool,polling?:?PollingWatcher} $overrides
     */
    private function mutate(array $overrides = []): self
    {
        // array_key_exists, not ??: an override may explicitly carry null
        // (the quit branch drops the watch closure and path).
        $pick = static fn(string $key, mixed $current): mixed =>
            array_key_exists($key, $overrides) ? $overrides[$key] : $current;

        return new self(
            $pick('viewport', $this->viewport),
            $pick('exited', $this->exited),
            $pick('watchPath', $this->watchPath),
            $pick('reRender', $this->reRender),
            $pick('watchDev', $this->watchDev),
            $pick('watchInode', $this->watchInode),
            $pick('watchMtime', $this->watchMtime),
            $pick('watchSize', $this->watchSize),
            $pick('reloadCount', $this->reloadCount),
            $pick('documentName', $this->documentName),
            $pick('reloadBlocked', $this->reloadBlocked),
            $pick('pendingReload', $this->pendingReload),
            $pick('reflowAt', $this->reflowAt),
            $pick('keymap', $this->keymap),
            $pick('helpShown', $this->helpShown),
            $pick('polling', $this->polling),
        );
    }

    /**
     * Enter document mode: paint a status header and reserve its row. The
     * viewport height shrinks by one so header + body never exceed the
     * terminal, and every later resize recomputes with the same accounting.
     */
    public function withDocument(string $name): self
    {
        $vp = $this->viewport->withSize($this->viewport->width, max(0, $this->viewport->height - 1));
        return $this->mutate(['viewport' => self::withIndicator($vp, $name), 'documentName' => $name]);
    }

    /**
     * Discoverability for hidden tails (finding 089): a document that
     * overflows its rows paints the forms scrollbar; one that fits must
     * stay byte-identical to the plain path. The flag is re-synced ONLY at
     * content/height transitions (the steady state returns the SAME
     * viewport — no clone per frame, no per-keystroke width re-scan).
     * The richer `›` right-edge corner rides the Viewport maxXOffset memo
     * (finding 012 / S22) — owner-gated upgrade, deliberately not taken.
     */
    private static function withIndicator(Viewport $viewport, ?string $documentName): Viewport
    {
        if ($documentName === null) {
            return $viewport;
        }
        $overflow = count($viewport->lines) > $viewport->height;

        return $viewport->showScrollbar === $overflow ? $viewport : $viewport->withScrollbar($overflow);
    }

    /**
     * Arm the auto-reload watch on $path. Every returned instance carries
     * the closure forward (immutability), so later key handling cannot
     * silently drop the watch state.
     *
     * @param \Closure(string):string $reRender Turns freshly read Markdown
     *                                          into rendered pager text.
     */
    public function withWatch(string $path, \Closure $reRender): self
    {
        $baseline = FileWatcher::snapshot($path) ?? [0, 0, 0, 0];

        return $this->mutate([
            'watchPath'  => $path,
            'reRender'   => $reRender,
            'watchDev'   => $baseline[0],
            'watchInode' => $baseline[1],
            'watchMtime' => $baseline[2],
            'watchSize'  => $baseline[3],
        ]);
    }

    public function isWatching(): bool
    {
        return $this->watchPath !== null;
    }

    /**
     * Arm the auto-reload watch on $path on an ADAPTIVE cadence, consuming
     * the SugarCraft\Async\PollingWatcher primitive (D25 / ASYNC-FW): the
     * watcher owns the per-generation sweep with a bounded exponential
     * backoff that resets on change, and its next-generation delay drives
     * the SAME ReloadTickMsg re-arm chain the fixed watch uses. Manual
     * mode — the model calls tick() per handled sweep and no loop timer is
     * ever armed here. Laws inherited from the Watcher contract: the first
     * tick establishes a baseline and is never an event; a burst coalesces
     * to ONE pending reload per generation; creation and deletion are both
     * changes; the [device, inode, mtime, size] fingerprint is now shared
     * by both arms, so a rename-onto-target rewrite is caught by either —
     * what differs between them is only the cadence.
     *
     * The deferred-apply shape (finding 017), the `r` force leg, the `↻!`
     * refusal state and the quit drop all behave exactly as in fixed mode;
     * FileWatcher stays the tuple API the apply pass uses for its own
     * baseline bookkeeping.
     *
     * @param \Closure(string):string $reRender Turns freshly read Markdown
     *                                          into rendered pager text.
     * @param ?PollingWatcher         $watcher  Fresh, never-registered
     *                                          watcher to consume; defaults
     *                                          to PollingWatcher::new()
     *                                          (1 s floor, 60 s ceiling,
     *                                          factor 2.0). A watcher that
     *                                          already STARTED or STOPPED
     *                                          throws LogicException at
     *                                          registration; a reused one
     *                                          that was only ever
     *                                          registered is accepted
     *                                          silently and both callers
     *                                          then share its sweep — pass
     *                                          a fresh watcher per model.
     */
    public function withPollingWatch(string $path, \Closure $reRender, ?PollingWatcher $watcher = null): self
    {
        $watcher ??= PollingWatcher::new();
        // The model consumes the watcher's coalesced CHANGE COUNT via
        // tick(); the callback stays a sink while the registration scopes
        // the watcher to exactly this path.
        $watcher->on($path, static function (string $changed, ?array $fingerprint): void {});
        $baseline = FileWatcher::snapshot($path) ?? [0, 0, 0, 0];

        return $this->mutate([
            'watchPath'  => $path,
            'reRender'   => $reRender,
            'watchDev'   => $baseline[0],
            'watchInode' => $baseline[1],
            'watchMtime' => $baseline[2],
            'watchSize'  => $baseline[3],
            'polling'    => $watcher,
        ]);
    }

    /** True when the watch rides the adaptive PollingWatcher cadence. */
    public function isAdaptiveWatch(): bool
    {
        return $this->polling !== null;
    }

    /**
     * Delay the next adaptive sweep generation waits, straight off the
     * watcher's bounded backoff ladder; null on a fixed or un-armed model.
     */
    public function watchDelaySeconds(): ?float
    {
        return $this->polling?->currentDelaySeconds();
    }

    /**
     * Arm the resize-reflow path (finding 014). The closure receives the
     * live column count on every geometry-changing WindowSizeMsg and returns
     * the fully re-rendered document text; the viewport re-clips scroll
     * offsets against it. Armed ONLY for an unpinned width — an explicit
     * --width is a user decision the resize leg must never override.
     *
     * @param \Closure(int):string $reflowAt
     */
    public function withReflow(\Closure $reflowAt): self
    {
        return $this->mutate(['reflowAt' => $reflowAt]);
    }

    /**
     * Replace the default chords for this model's own keys (the config
     * file's keymap door, finding 036). Overrides merge onto the current
     * map, so a partial keymap keeps every untouched binding; the Escape
     * and Ctrl+C quit legs are structural and stay whatever the map says.
     *
     * @param array<string,string> $overrides action => chord ("x", "ctrl-x", "alt-x")
     */
    public function withKeymap(array $overrides): self
    {
        $map = $this->keymap;
        foreach ($overrides as $action => $chord) {
            $map[$action] = $chord;
        }
        return $this->mutate(['keymap' => $map]);
    }

    /**
     * Does this keystroke play the configured chord? A bare rune means the
     * UNMODIFIED key (today's `q` law); `ctrl-`/`alt-` prefixes name the
     * deliberate modifier chords.
     */
    private static function chordMatches(KeyMsg $msg, string $chord): bool
    {
        if ($msg->type !== KeyType::Char) {
            return false;
        }
        if (str_starts_with($chord, 'ctrl-')) {
            return $msg->ctrl === true && $msg->alt === false && $msg->rune === substr($chord, 5);
        }
        if (str_starts_with($chord, 'alt-')) {
            return $msg->alt === true && $msg->ctrl === false && $msg->rune === substr($chord, 4);
        }
        return $msg->ctrl === false && $msg->alt === false && $msg->shift === false && $msg->rune === $chord;
    }

    public function init(): ?\Closure
    {
        return $this->watchPath === null ? null : $this->armReloadTick();
    }

    /**
     * @return array{0:Model, 1:?\Closure}
     */
    public function update(Msg $msg): array
    {
        if ($this->exited === true) {
            return [$this, null];
        }
        if ($msg instanceof WindowSizeMsg) {
            // The shared Viewport discards non-key messages, so geometry
            // repair must happen here, before the passthrough.
            // 1-row terminal (finding 038): the header reserves its row from
            // the REAL height, so at rows=1 the body gets zero rows — never
            // the old max(1, …) overshoot that painted 2 frame lines into a
            // 1-row alt screen and tore every later row (same corruption
            // class as the width leg).
            $height = max(0, $msg->rows - $this->chromeRows());
            if ($msg->cols === $this->viewport->width && $height === $this->viewport->height) {
                return [$this, null];
            }
            $viewport = $this->viewport->withSize($msg->cols, $height);
            if ($this->reflowAt !== null && $msg->cols !== $this->viewport->width) {
                // glow parity (finding 014): with --width omitted the document
                // REFLOWS at the live column count — the README has promised
                // this since day one while the code only ever moved the clip
                // window. With --width given, $reflowAt is null and reflow is
                // refused exactly as the user pinned it.
                $viewport = $viewport->setContent(($this->reflowAt)($msg->cols));
            }
            $viewport = self::withIndicator($viewport, $this->documentName);
            return [$this->mutate(['viewport' => $viewport]), null];
        }
        if ($msg instanceof ReloadTickMsg && $msg->id === ReloadTickMsg::ID && $this->watchPath !== null) {
            $next = $this->sweepForReload();
            // One chain, one re-arm per handled tick (Stopwatch pattern) —
            // re-arming on unrelated messages would fork parallel chains.
            return [$next, $next->armReloadTick()];
        }
        if ($msg instanceof KeyMsg) {
            if ($msg->type === KeyType::Escape
                || ($msg->ctrl && $msg->rune === 'c')
                || self::chordMatches($msg, $this->keymap['quit'])) {
                // Quitting ends the watch chain too: nothing may keep
                // sweeping a file the user has stopped reading. Disposing
                // the watcher (not just dropping the handle) releases any
                // CancellationSource registration, so a later cancel finds
                // no lingering handle; a fresh never-started watcher has
                // nothing armed and stop() is idempotent disposal.
                $this->polling?->stop();

                return [$this->mutate([
                    'exited'     => true,
                    'watchPath'  => null,
                    'reRender'   => null,
                    'watchDev'   => 0,
                    'watchInode' => 0,
                    'watchMtime' => 0,
                    'watchSize'  => 0,
                    'polling'    => null,
                ]), Cmd::quit()];
            }
            if (self::chordMatches($msg, $this->keymap['reload']) && $this->watchPath !== null) {
                // Force-reload (finding 044): an in-place overwrite of the
                // SAME inode preserving BOTH second-granularity mtime and
                // byte size stays invisible to the sweep, so `r` re-snapshots
                // the full (dev, inode, mtime, size) baseline against the
                // current bytes and queues the deferred apply — the same
                // no-park shape the sweep uses. The quit gate stays q/Esc/Ctrl+C.
                $now = FileWatcher::snapshot($this->watchPath)
                    ?? [$this->watchDev, $this->watchInode, $this->watchMtime, $this->watchSize];

                return [$this->mutate([
                    'watchDev'      => $now[0],
                    'watchInode'    => $now[1],
                    'watchMtime'    => $now[2],
                    'watchSize'     => $now[3],
                    'pendingReload' => true,
                ]), null];
            }
            if (self::chordMatches($msg, $this->keymap['help'])) {
                // The `?` strip (finding 079): toggling swaps the top body
                // row for the condensed key table — the frame keeps its
                // exact line count, so no height invariant is disturbed and
                // the strip is still skipped at zero body rows (finding 038).
                return [$this->mutate(['helpShown' => !$this->helpShown]), null];
            }
        }
        [$next, $cmd] = $this->viewport->update($msg);
        return [$this->mutate(['viewport' => $next]), $cmd];
    }

    /**
     * One non-blocking (dev, inode, mtime, size) sweep. Returns `$this` (identical
     * instance) when nothing moved, a baseline-consuming copy when the file
     * changed (the apply rides the FOLLOWING tick — finding 017), the
     * applied copy when a queued reload comes due, and a refused copy when
     * the queued bytes fail the document gate or the re-render throws.
     */
    private function sweepForReload(): self
    {
        if ($this->watchPath === null || $this->reRender === null) {
            return $this;
        }

        if ($this->pendingReload === true) {
            return $this->applyPendingReload($this->watchPath, $this->reRender);
        }

        if ($this->polling !== null) {
            // Adaptive arm: the watcher performs the sweep. A changed
            // generation queues the deferred read+re-render (the apply
            // leg is unchanged); a quiet generation is a pure pass — the
            // model takes NO stat of its own on an adaptive detect tick.
            return $this->polling->tick() > 0
                ? $this->mutate(['pendingReload' => true])
                : $this;
        }

        $changed = FileWatcher::pollTuple(
            $this->watchPath,
            $this->watchDev,
            $this->watchInode,
            $this->watchMtime,
            $this->watchSize,
        );
        if ($changed === null) {
            return $this;
        }

        // Detecting a change and applying it live on different ticks so the
        // loop never parks behind a parse while keys queue (finding 017).
        // The tuple is consumed NOW; further edits before the apply tick
        // only rewrite the baseline — the apply reads whatever bytes are
        // current, which coalesces a burst to its last save (drop-if-stale,
        // the (dev, inode, mtime, size) law already means last-write-wins).
        return $this->mutate([
            'watchDev'      => $changed[0],
            'watchInode'    => $changed[1],
            'watchMtime'    => $changed[2],
            'watchSize'     => $changed[3],
            'pendingReload' => true,
        ]);
    }

    /**
     * The follow-up tick's apply pass: read through the shared document
     * gate and swap the frame. A refused read (oversize, device swap,
     * binary — finding 003) or a throwing re-render (finding 019) keeps the
     * last good frame and marks the header `↻!`. Both consume the baseline
     * the detection tick snapshotted: refused or blowing-up bytes are never
     * re-read every 0.5 s, and the next real edit (or `r`) gets a fresh
     * attempt.
     *
     * @param \Closure(string):string $reRender
     */
    private function applyPendingReload(string $path, \Closure $reRender): self
    {
        // The baseline tracks whatever bytes THIS pass observed, newest
        // wins — including a rewrite that landed between detection and read.
        $seen = FileWatcher::snapshot($path)
            ?? [$this->watchDev, $this->watchInode, $this->watchMtime, $this->watchSize];

        try {
            $raw     = FrontMatter::strip(DocumentGate::readFile($path));
            $content = $reRender($raw);
        } catch (\InvalidArgumentException) {
            return $this->refusedReload($seen);
        } catch (\Throwable) {
            // sugar-markdown can throw on hostile-but-readable input. One
            // bad save must not kill the live pager mid-read; retrying the
            // SAME bytes would re-run the same deterministic throw, so the
            // tuple is consumed here too — a deliberate divergence from the
            // old "keep the baseline" wording, stated in this docblock.
            return $this->refusedReload($seen);
        }

        return $this->mutate([
            'viewport'      => self::withIndicator($this->viewport->setContent($content), $this->documentName),
            'watchDev'      => $seen[0],
            'watchInode'    => $seen[1],
            'watchMtime'    => $seen[2],
            'watchSize'     => $seen[3],
            'reloadCount'   => $this->reloadCount + 1,
            'reloadBlocked' => false,
            'pendingReload' => false,
        ]);
    }

    /**
     * @param array{0:int, 1:int, 2:int, 3:int} $seen
     */
    private function refusedReload(array $seen): self
    {
        return $this->mutate([
            'watchDev'      => $seen[0],
            'watchInode'    => $seen[1],
            'watchMtime'    => $seen[2],
            'watchSize'     => $seen[3],
            'pendingReload' => false,
            'reloadBlocked' => true,
        ]);
    }

    /** Re-arms the one-shot sweep timer; the chain continues per handled tick. */
    private function armReloadTick(): \Closure
    {
        return Cmd::tick(
            // Adaptive arm: the watcher's bounded ladder IS the cadence
            // (interval advice, never a request deadline). Fixed arm keeps
            // the documented 0.5 s constant byte-identically.
            $this->polling?->currentDelaySeconds() ?? self::RELOAD_POLL_SECONDS,
            static fn(): Msg => new ReloadTickMsg(),
        );
    }

    public function view(): string
    {
        $body = $this->viewport->view();
        // Horizontal-scroll right-clip (finding 001, mdview's defensive leg):
        // Viewport::view() left-shifts with Width::dropAnsi when xOffset > 0
        // and skips the right truncation, sugar-core's Renderer maps frame
        // lines 1:1 to rows with no clipping of its own and never disables
        // DECAWM — an over-viewport row wraps and smears every subsequent
        // row, tearing the alt screen in the DEFAULT mode (width 0 hands
        // paragraphs as single long lines to exactly this path). The
        // root fix belongs to sugar-forms (its xOffset branch); until that
        // leg lands, the consumer clips its own frame: every emitted line
        // is ANSI-aware truncated to the viewport width, so the frame
        // always satisfies Width::of(line) <= width.
        if ($this->viewport->xOffset > 0 && $this->viewport->width > 0) {
            $body = implode("\n", array_map(
                fn (string $line): string => Width::truncateAnsi($line, $this->viewport->width),
                explode("\n", $body),
            ));
        }
        if ($this->documentName === null) {
            return $this->helpShown === true && $this->viewport->height > 0
                ? $this->overlayHelp($body)
                : $body;
        }
        if ($this->viewport->height <= 0) {
            // Zero body rows (a 1-row terminal, finding 038): the header
            // ALONE is the frame — appending "\n" to it would paint a
            // second line the terminal cannot hold. An empty document at
            // a real height still gets its blank body row above.
            return $this->statusLine();
        }
        return $this->statusLine() . "\n"
            . ($this->helpShown === true ? $this->overlayHelp($body) : $body);
    }

    /**
     * Replace the TOP body row with the key strip: the same number of
     * lines leaves the frame (Viewport::view() hands over exactly
     * `height` rows, and sugar-core maps them 1:1 to terminal rows — any
     * growth would tear the alt screen), so the first scrolled line
     * yields to the help while it is shown.
     */
    private function overlayHelp(string $body): string
    {
        $rows = explode("\n", $body);
        array_shift($rows);
        array_unshift($rows, $this->helpRow());
        return implode("\n", $rows);
    }

    /**
     * The one-row key strip, padded to the viewport width. Clipping the full
     * table would amputate `? toggle` — the one chord that dismisses the
     * strip — first on any narrow box, so the row degrades through ever
     * shorter tiers (all ASCII, the last two always carrying the toggle) and
     * only clips when even `? toggle` cannot fit.
     */
    private function helpRow(): string
    {
        $width = $this->viewport->width;
        $tiers = [
            self::headerIsAsciiOnly() ? self::HELP_ROW_ASCII : self::HELP_ROW,
            self::HELP_ROW_COMPACT,
            self::HELP_ROW_MINIMAL,
            self::HELP_ROW_TOGGLE,
        ];
        $text = self::HELP_ROW_TOGGLE;
        foreach ($tiers as $tier) {
            if (Width::of($tier) <= $width) {
                $text = $tier;
                break;
            }
        }
        return Width::padRight(Width::truncate($text, max(0, $width)), $width);
    }

    /**
     * Status header: `name · 42%` plus a `↻N` reload marker only after the
     * first auto-reload. Symbols, not words, so the row needs no translation
     * and cannot overflow narrow boxes; it is clipped and padded to exactly
     * the viewport width. The glyphs themselves are Unicode — on a locale
     * that does not promise UTF-8 (C/POSIX, or an explicit non-UTF-8
     * charset) they would arrive as mojibake, so the row falls back to the
     * pure-ASCII shape `name 42% (r3)` instead. Unknown charset (no locale
     * variable at all) stays Unicode: the modern default.
     */
    private function statusLine(): string
    {
        $percent = (int) round($this->viewport->scrollPercent() * 100);
        $ascii   = self::headerIsAsciiOnly();
        $sep     = $ascii ? ' ' : ' · ';
        $line    = $this->documentName . $sep . $percent . '%';
        if ($this->reloadBlocked === true) {
            // A refused replacement reads louder than the success counter:
            // ↻N says "auto-reload is alive", ↻! says "the last change was
            // refused at the document door — the frame you see is stale".
            $line .= $ascii ? ' (r!)' : ' · ↻!';
        } elseif ($this->reloadCount > 0) {
            $line .= $ascii ? ' (r' . $this->reloadCount . ')' : ' · ↻' . $this->reloadCount;
        }
        $width = $this->viewport->width;
        return Width::padRight(Width::truncate($line, max(0, $width)), $width);
    }

    /**
     * Does the current locale environment forbid non-ASCII in the header?
     * `T::charset()` names any declared charset; its null answer is
     * ambiguous — unset locale (today's UTF-8-by-default world) versus the
     * C/POSIX locales, which it deliberately skips — so the tie is broken
     * with the same first-value-takes-position chain.
     */
    private static function headerIsAsciiOnly(): bool
    {
        $charset = T::charset();
        if ($charset !== null) {
            return preg_match('/^UTF-?8$/i', $charset) !== 1;
        }
        foreach (['LC_ALL', 'LC_MESSAGES', 'LANG'] as $var) {
            $raw = (string) ($_SERVER[$var] ?? getenv($var));
            if ($raw === '') {
                continue; // takes no position, exactly like T::charset()
            }
            return $raw === 'C' || $raw === 'POSIX';
        }
        return false;
    }

    /** Rows the status header reserves from the terminal height. */
    private function chromeRows(): int
    {
        return $this->documentName === null ? 0 : 1;
    }

    public function isExited(): bool { return $this->exited; }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}
