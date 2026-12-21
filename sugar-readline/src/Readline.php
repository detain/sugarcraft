<?php

declare(strict_types=1);

namespace SugarCraft\Readline;

use SugarCraft\Input\InputDriver;
use SugarCraft\Input\Event;
use SugarCraft\Input\Event\KeyEvent;
use SugarCraft\Input\Event\MouseEvent;
use SugarCraft\Input\Event\FocusEvent;
use SugarCraft\Input\Event\PasteEvent;
use SugarCraft\Input\Event\ResizeEvent;
use SugarCraft\Input\KeyModifier;
use SugarCraft\Input\Driver\StreamInputDriver;
use SugarCraft\Core\Util\Tty;

/**
 * Run a sugar-readline prompt with real TTY input via sugar-input.
 *
 * Wiring:
 * 1. Construct with an InputDriver, or leave it null for a pump that owns
 *    php://stdin (that is also what fromStdin() builds).
 * 2. Register handlers via onKey(), onMouse(), onFocus(), onPaste().
 * 3. Call run() with a prompt that has a handleKey(string) method: omitting
 *    the output argument paints STDOUT, pass your own stream to paint
 *    elsewhere, an explicit null drives headless. For an interactive TTY run,
 *    prefer {@see Readline::interactive()} — it wraps run() with the same
 *    paint-by-default polarity plus the raw-mode flip and restore the loop
 *    needs.
 *
 * The decode loop reads bytes from the InputDriver, emits typed Events, and
 * routes KeyEvents to the symbolic key handler map. Key names reaching
 * handleKey() and the onKey() map are canonical symbolic names (see
 * {@see Key::normalize()}) — control bytes like "\x01" arrive as 'ctrl_a'.
 * Mouse / focus / paste events are dispatched to optional callbacks —
 * ignored when no handler is registered.
 *
 * Port-of-spirit (not literal) of erikgeiser/promptkit - the shared
 * run-loop plumbing behind its prompts, over sugar-input's decoder. The
 * declared antecedent family (composer description, docs/MATCHUPS.md upstream
 * row); the earlier bubbletea cite was a ghost - bubbletea is a different
 * ecosystem (charmbracelet's app framework) with no readline pump.
 */
final class Readline
{
    /** @var InputDriver|null */
    private ?InputDriver $input;

    /** @var array<string, callable(KeyEvent): void> Symbolic key → handler */
    private array $keyHandlers = [];

    /** @var callable(MouseEvent): void|null */
    private $mouseHandler = null;

    /**
     * Absolute terminal row (1-based) where the prompt's painted frame
     * begins, or null = pump routes mouse events to the prompt's own arms.
     * The pump cannot know where the host left the cursor, so a host that
     * wants list-prompt clicks sets this via withMouseFrameTop().
     *
     * @var int|null
     */
    private ?int $mouseFrameTop = null;

    /** @var callable(FocusEvent): void|null */
    private $focusHandler = null;

    /** @var callable(PasteEvent): void|null */
    private $pasteHandler = null;

    /** @var (callable(int): void)|null Idle-poll sleep seam (microseconds); null = usleep() */
    private $idleSleeper;

    /** Ceiling flag for the input pump — see stop(). Plain bool store, safe from a signal callback. */
    private bool $stopped = false;

    /** Rows painted by the previous repaint() — drives the multi-line erase sequence. */
    private int $lastPaintedRows = 0;

    /**
     * Bounds THIS run adopted from the environment (see fitPromptToWidth/
     * fitPromptToHeight), as opposed to bounds the caller set explicitly.
     * A resize may only overwrite adopted values: an explicit width is the
     * caller's promise to the renderer and nothing on the pump's authority
     * to break. Reset at every run() start, so a re-run re-adopts fresh.
     */
    private ?int $adoptedCols = null;
    private ?int $adoptedRows = null;

    /**
     * Escape-unsafe TTY class for the current run - see dumbTerminal().
     * Null outside run() and for every sink that needs no gating.
     */
    private ?string $dumbTerm = null;

    /**
     * The live run's paint state: the sink it is painting to and the prompt
     * object it repaints, plus the flag telling them apart from a finished
     * run's leftovers. printAbove() reads them to sequence a foreign write
     * against the frame instead of echoing over it; outside a run there is no
     * frame to protect. run()'s finally clears all three so a dead run never
     * keeps a stream or a prompt alive on the instance.
     *
     * @var mixed
     */
    private $paintSink = null;
    private ?object $activePrompt = null;
    private bool $inRun = false;

    /**
     * Sentinel default of {@see run()}: OMITTING the output argument now
     * paints to STDOUT (finding 039 — the safest-looking call was the
     * broken one: a fresh user typed blind). An explicit `null` keeps the
     * old headless driving contract exactly. Sentinel value is a string no
     * real stream handle can equal.
     */
    public const PAINT_DEFAULT = "\0readline-paint-default";

    /** One-time steering notice for the new omitted-default behavior. */
    private static bool $paintDefaultNoted = false;

    /**
     * The php://stdin handle this instance owns when constructed without an
     * injected driver. Created lazily inside the loop and closed when the
     * run ends (finding 071 — it used to outlive every run, one leaked fd
     * per reuse). Host-injected drivers are never touched: they belong to
     * the caller, and their decoder buffers live reads across submits.
     *
     * @var resource|null
     */
    private $ownedStream = null;

    /** The pump built over {@see $ownedStream}; owned and closed together. */
    private ?StreamInputDriver $ownedDriver = null;

    /**
     * Stream the idle wait parks on via stream_select() — the owned
     * php://stdin handle when this instance builds the pump, or any
     * caller-supplied selectable resource (tests drive a socket pair through
     * it). Null means there is no stream to wait on and the idle path falls
     * back to usleep(), which is what an externally injected driver without
     * a handle has always done.
     *
     * @var resource|null
     */
    private $idlePollStream = null;

    /**
     * Ladder delays (microseconds) actually spent waiting inside
     * stream_select() — an internal observation seam so the no-busy-wait
     * pin can prove the idle path parks in the kernel instead of spinning.
     *
     * Bounded ring: shift-on-append keeps at most the most recent
     * IDLE_WAIT_RING_SIZE rungs (audit-1213 G2-F3, 2026-12-13), so an
     * idle prompt cannot grow this array without limit for the process
     * lifetime. While fewer than the ring size have been recorded, index
     * order is the append order — the pins' sequence assertions still
     * hold from index 0.
     *
     * @var list<int>
     */
    private array $idleSelectWaits = [];

    /**
     * @param InputDriver|null $input       Null (default) opens a pump over
     *                                      php://stdin inside run(); that pump is
     *                                      EOF-aware (see run()) and stays owned by
     *                                      this instance across successive run() calls.
     * @param callable|null    $idleSleeper Test seam invoked with the computed idle-poll
     *                                      delay in microseconds; defaults to usleep().
     * @param resource|null    $idlePollStream Selectable stream for the idle wait
     *                                      (stream_select timeout). The owned pump
     *                                      sets its own; supply one only when driving
     *                                      an injected stream-backed driver from tests.
     */
    public function __construct(?InputDriver $input = null, ?callable $idleSleeper = null, $idlePollStream = null)
    {
        $this->input = $input;
        $this->idleSleeper = $idleSleeper;
        $this->idlePollStream = $idlePollStream;
    }

    /**
     * Factory: build a Readline that reads from STDIN.
     *
     * Identical to `new Readline()` — the loop opens php://stdin itself, which
     * is what makes the pump's true-EOF exit work (see run()).
     */
    public static function fromStdin(): self
    {
        return new self();
    }

    // -------------------------------------------------------------------------
    // Encapsulated raw mode (the quick-start entry)
    // -------------------------------------------------------------------------

    /**
     * Nesting depth of unrestored enterRawMode() calls — non-zero while this
     * process holds an unrestored raw-mode flip. The flip itself belongs to
     * the outermost frame; inner frames only count themselves in and out,
     * so an inner interactive() completing can never cook the outer one.
     *
     * @var int
     */
    private static int $rawOwned = 0;

    /**
     * The {@see Tty} that owns the live flip — present exactly while
     * {@see self::$rawOwned} is non-zero and a flip was established. This
     * replaces the old stty `-g`
     * snapshot string: the snapshot, its restore, and the fork guard all
     * ride sugar-core's in-process façade now, so there is no settings
     * string for this class to hand back.
     */
    private static ?Tty $rawTty = null;

    /** @var bool Whether the shutdown backstop is already registered. */
    private static bool $rawBackstopArmed = false;

    /**
     * Run a prompt interactively: flip the terminal into raw mode for the
     * duration of run(), then restore whatever settings it had.
     *
     * run() deliberately never touches termios — a repaint loop must not
     * rewrite the host's terminal behind its back — but that leaves the
     * raw-mode ritual to the caller, and skipping it is the adoption cliff:
     * on a cooked TTY the discipline consumes Ctrl+C as SIGINT (killing the
     * process before any restore can run) and Ctrl+S as XOFF (freezing
     * output). interactive() carries the README's recipe so the simplest
     * possible program gets working chords on day one:
     *
     *     $prompt = Readline::interactive(TextPrompt::new('> '));
     *
     * The recipe, and why each part is load-bearing — all of it now lives
     * behind sugar-core's {@see Tty} façade, the in-process termios flip
     * that replaced this class's old stty shell-out:
     *  - `stream_isatty(STDIN)` guard: piped or CI input never touches a
     *    device — bytes arrive as written there;
     *  - Tty snapshots the terminal's current settings BEFORE the flip and
     *    restores exactly that snapshot on the way out — never `stty sane`,
     *    which would overwrite the host's own settings with a generic guess;
     *  - the flip clears signals (ISIG), so Ctrl+C arrives as an ordinary
     *    byte the prompt aborts on, instead of raising SIGINT and stranding
     *    the shell with echo off; it clears IXON so Ctrl+S opens forward
     *    search instead of XOFF-freezing the terminal until Ctrl+Q;
     *  - a shutdown backstop for hard exits (exit() or a fatal inside a
     *    handler): the snapshot is restored on the way out regardless.
     *
     * Nesting is safe: only the outermost call owns the flip. Windows
     * consoles ride the same façade — the kernel32 backend flips console
     * mode in-process — so interactive() delivers working chords there too;
     * the cooked-mode dead corner an earlier revision warned about (finding
     * 094) is closed.
     *
     * @param object    $prompt   Object with a handleKey(string): object method.
     * @param resource|null $output Paint stream (e.g. STDOUT). Omitting it now
     *                            paints to STDOUT — the same
     *                            {@see self::PAINT_DEFAULT} sentinel, one-time
     *                            steering notice and headless-escape-hatch
     *                            polarity as run() (finding 002: the two entry
     *                            points used to invert the meaning of an
     *                            omitted argument); an explicit null paints
     *                            nothing.
     * @param self|null $readline Optional configured pump — pass an instance
     *                            carrying onKey()/onPaste() handlers, or reuse
     *                            one across a host loop so the owned STDIN pump
     *                            (and its already-decoded trailing bytes, see
     *                            run()) survives between iterations. Null
     *                            builds a fromStdin().
     * @return ReadlineResult The final outcome, exactly as run() returns it.
     */
    public static function interactive(object $prompt, $output = self::PAINT_DEFAULT, ?self $readline = null): ReadlineResult
    {
        self::enterRawMode();
        try {
            return ($readline ?? new self())->run($prompt, $output);
        } finally {
            self::exitRawMode();
        }
    }

    /**
     * Flip STDIN's terminal to raw through sugar-core's {@see Tty} façade,
     * keeping the flip's owner for exitRawMode(). Guarded no-op off a TTY.
     *
     * Tty::enableRawMode() carries the whole ritual in-process: it snapshots
     * the live settings before the flip, applies raw, and marks the stream
     * non-blocking. The snapshot and its fork-safe restore live inside the
     * façade, which is why this class no longer holds an `stty -g` string.
     */
    private static function enterRawMode(): void
    {
        ++self::$rawOwned;
        if (self::$rawOwned > 1) {
            return; // Outer call owns the flip; never snapshot an already-raw device.
        }
        if (!stream_isatty(STDIN)) {
            return; // Piped or CI host: no device to flip, EOF rules the loop.
        }
        $tty = new Tty(STDIN);
        try {
            $tty->enableRawMode();
        } catch (\Throwable) {
            // No flip means no snapshot to restore: leave it cooked and say so.
            fwrite(STDERR, 'sugar-readline: ' . Lang::t('tty.notice_raw_flip_failed') . "\n");
            return;
        }
        self::$rawTty = $tty;
        if (!self::$rawBackstopArmed) {
            self::$rawBackstopArmed = true;
            $installPid = getmypid();
            register_shutdown_function(static function () use ($installPid): void {
                self::restoreAtShutdown($installPid);
            });
        }
    }

    /**
     * Shutdown body of the raw-mode backstop. A forked child inherits the
     * shutdown queue, and restoring the parent's snapshot from there would
     * switch the shared tty back to cooked mode under the live parent.
     */
    private static function restoreAtShutdown(int $installPid): void
    {
        if (getmypid() !== $installPid) {
            return;
        }
        // A hard exit can land mid-nesting, where one exitRawMode() pass
        // would only unwind a single frame and strand the device raw:
        // collapse the depth so the shutdown pass reaches the 1→0 give-back.
        if (self::$rawOwned > 1) {
            self::$rawOwned = 1;
        }
        self::exitRawMode();
    }

    /** Hand STDIN's terminal back whatever enterRawMode() captured. */
    private static function exitRawMode(): void
    {
        if (self::$rawOwned === 0) {
            return; // Idempotent unwind: nothing was ever held (or already given back).
        }
        --self::$rawOwned;
        if (self::$rawOwned > 0) {
            return; // Inner frame exited; only the 1→0 transition hands the device back.
        }
        $tty = self::$rawTty;
        self::$rawTty = null;
        if ($tty === null) {
            return;
        }
        try {
            $tty->restore();
        } catch (\Throwable) {
            fwrite(STDERR, 'sugar-readline: ' . Lang::t('tty.notice_raw_restore_failed', ['cmd' => self::rawRemediation()]) . "\n");
        }
    }

    /**
     * The remediation the restore notice hands the human. `stty` is a POSIX
     * binary, and naming it as the only cure on exactly the OS where a
     * botched console-mode restore leaves the terminal weird was finding
     * 021 — so the phrase is picked per platform here and rides the catalog
     * as a non-translatable `{cmd}` token: locales place it, they never
     * re-word it. This is the pump's one surviving platform branch, and it
     * is copy, not behavior — the flip itself still routes through the
     * façade on both.
     */
    private static function rawRemediation(): string
    {
        return \PHP_OS_FAMILY === 'Windows' ? 'restart your shell' : 'stty sane';
    }

    // -------------------------------------------------------------------------
    // Handler registration
    // -------------------------------------------------------------------------

    /**
     * Register a handler for a symbolic key name.
     *
     * The name is canonicalised through {@see Key::normalize()} at
     * registration, so 'escape' and the ESC byte register under the same
     * canonical 'esc' the dispatch loop produces. Symbolic names:
     *  - Navigation: 'up', 'down', 'left', 'right', 'home', 'end', 'pageup', 'pagedown'
     *  - Editing: 'tab', 'enter', 'backspace', 'delete', 'space', 'undo', 'redo'
     *  - Control: 'ctrl_a'–'ctrl_z' (notably 'ctrl_c', 'ctrl_d', 'ctrl_u',
     *    'ctrl_k', 'ctrl_w')
     *  - Meta: 'esc', and 'alt_<key>' for Alt-chords reported with the ALT
     *    modifier (kitty keyboard protocol)
     *  - Plain chars: 'a'–'z', 'A'–'Z', '0'–'9', etc.
     *  - Function: 'f1'–'f12'
     *
     * Handlers ADD to the prompt's own dispatch — they run before it and do
     * not replace it.
     *
     * @param string $key      Symbolic key name (normalized)
     * @param callable(KeyEvent): void $handler
     */
    public function onKey(string $key, callable $handler): self
    {
        $clone = clone $this;
        $clone->keyHandlers[Key::normalize($key)] = $handler;
        return $clone;
    }

    /**
     * Register a handler for mouse events.
     *
     * @param callable(MouseEvent): void $handler
     */
    public function onMouse(callable $handler): self
    {
        $clone = clone $this;
        $clone->mouseHandler = $handler;
        return $clone;
    }

    /**
     * Opt the prompt's own mouse arms into pump routing by declaring where
     * the frame starts: pass the absolute 1-based terminal row the prompt's
     * first painted row occupies (or null — the default — to leave routing
     * off, which is the byte-for-byte pre-existing behavior: the pump only
     * hands MouseEvent to the {@see self::onMouse()} handler). Hosts embed
     * the pump in surfaces whose geometry they own; the pump never guesses.
     *
     * When set and the prompt carries the list-prompt arms
     * (handleMouseRow()/handleMouseScroll()), a left-press routes to the
     * choice row under the click and a wheel step moves the cursor; other
     * mouse shapes (release, drag, right/middle, horizontal wheel) stay
     * informational. The user handler registered via onMouse() still runs
     * first — handlers ADD, they do not replace.
     */
    public function withMouseFrameTop(?int $row): self
    {
        $clone = clone $this;
        $clone->mouseFrameTop = $row;
        return $clone;
    }

    /**
     * Register a handler for focus events (terminal gained/lost focus).
     *
     * @param callable(FocusEvent): void $handler
     */
    public function onFocus(callable $handler): self
    {
        $clone = clone $this;
        $clone->focusHandler = $handler;
        return $clone;
    }

    /**
     * Register a handler for bracketed paste events.
     *
     * @param callable(PasteEvent): void $handler
     */
    public function onPaste(callable $handler): self
    {
        $clone = clone $this;
        $clone->pasteHandler = $handler;
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Run loop
    // -------------------------------------------------------------------------

    /**
     * Sleep for the first empty (no-data) read; doubles per consecutive empty
     * read until capped at IDLE_POLL_MAX_MICROSECONDS.
     */
    public const IDLE_POLL_MIN_MICROSECONDS = 1_000;

    /** Idle-poll cap: a fully idle pump costs at most 50 wake-ups per second. */
    public const IDLE_POLL_MAX_MICROSECONDS = 20_000;

    /**
     * Ring size for {@see $idleSelectWaits} — audit-1213 G2-F3 (2026-12-13).
     *
     * The backoff ladder plateaus at IDLE_POLL_MAX_MICROSECONDS after five
     * doublings, so the rungs past the cap are all the same 20_000; the
     * observation seam's law-verification value lives in the recent history
     * (floor, doubling prefix, ceiling, plateau), and a window of 128 rungs
     * holds about 2.5 seconds of fully idle history at the 50 wake-ups/s
     * ceiling — orders of magnitude past the longest window any pin drives.
     * Before this bound the array grew with every stream_select park for the
     * process lifetime: an interactive host idling at the prompt appended
     * ~50 entries/s forever (≈300 MB/day worst case per the audit) with only
     * ever a test reading it.
     */
    public const IDLE_WAIT_RING_SIZE = 128;

    /**
     * Request the input pump to cease on its next loop pass.
     *
     * sugar-readline arms no signal handlers of its own (a deliberate lib
     * posture — prompts own their ctrl_c/esc aborts via isAborted()). This
     * method is the cancel ceiling for everything else: a caller wiring
     * SIGINT through pcntl_async_signals(), a watchdog timer, or another
     * part of the same process. Its only work is a bool store, which is
     * safe to perform from a signal callback.
     *
     * Affects the instance whose run() is executing — the loop reads the
     * flag off $this, so hold on to the object passed to run(), not to a
     * pre-onKey() clone (the registration methods clone; the flag lives on
     * whichever instance is running).
     *
     * The flag LATCHES: stop() is one-shot per instance — a stopped
     * instance never polls again, and there is no resume. Construct a
     * fresh Readline to restart prompting. The latch is visible rather
     * than folklore (finding 081): every run() after stop() returns a
     * ReadlineResult with stopped=true and reads no input.
     */
    public function stop(): void
    {
        $this->stopped = true;
    }

    /** Whether stop() has been requested for this instance. */
    public function isStopped(): bool
    {
        return $this->stopped;
    }

    /**
     * Sleep duration in microseconds for the Nth consecutive empty read:
     * 1ms floor, doubling per pass, 20ms cap (idle backoff ladder).
     *
     * Pure and static so the ladder is pinned without wall-clock timing.
     * Counts below 1 coerce to the floor; absurd counts stay capped — the
     * shift is clamped before it could overflow into garbage.
     *
     * @param int $consecutiveEmptyReads 1 = first empty read since last activity
     */
    public static function idlePollDelayMicroseconds(int $consecutiveEmptyReads): int
    {
        if ($consecutiveEmptyReads <= 1) {
            return self::IDLE_POLL_MIN_MICROSECONDS;
        }

        $shift = min($consecutiveEmptyReads - 1, 16);
        $doubled = self::IDLE_POLL_MIN_MICROSECONDS << $shift;

        return min($doubled, self::IDLE_POLL_MAX_MICROSECONDS);
    }

    /**
     * Run the readline loop over a prompt object.
     *
     * Reads events from the InputDriver and routes them to registered
     * handlers. For KeyEvents, dispatches to the symbolic key handler (by
     * canonical key name — see {@see Key::normalize()}) and also invokes the
     * prompt's handleChar() for printable keys or handleKey() otherwise.
     *
     * Painting: omit $output and frames paint to STDOUT; pass your own
     * stream handle to paint elsewhere; pass an explicit null for headless
     * driving (state advances, NOTHING is written). The omitted default is
     * {@see self::PAINT_DEFAULT} — a sentinel, so 'not passed' and 'passed
     * null' are distinguishable. The loop repaints after each state change
     * whenever the prompt exposes a view() method.
     *
     * Terminal mode contract: run() does not touch termios. The ritual and
     * each flag's WHY are documented once, in README.md ("Terminal mode
     * (raw vs cooked)") and in {@see self::interactive()}, which flips the
     * terminal through sugar-core's {@see Tty} facade (stream_isatty guard,
     * snapshot captured inside the backend, finally-restore, shutdown
     * backstop). A host driving run() over a real TTY must do the
     * same steps itself:
     *  1. `new Tty(STDIN)` and `enableRawMode()` before the loop;
     *     `restore()` in a finally block (the facade also self-restores
     *     when the instance is destroyed). Raw deliberately clears
     *     ICANON/ECHO/ISIG/IXON: left on, Ctrl+C dies as SIGINT before
     *     any restore runs and Ctrl+S freezes output as XOFF, so those
     *     chords never reach the prompt — signals off is this library's
     *     long-standing reading, ctrl_c arrives as the in-band abort key
     *     and ctrl_s reaches forward search (full mechanics in the README
     *     section cited above).
     *  2. Full raw also clears OPOST, so nothing expands a bare LF at the
     *     device any more — the painter emits its own CR before every line
     *     feed on TTY sinks, byte-identical to the old cooked wire (see
     *     repaint()).
     * Piped or socket input (tests, scripted drives) needs no such setup:
     * there is no line discipline to fight. The guarded example of this
     * contract is {@see self::interactive()} itself;
     * examples/interactive.php now simply calls it.
     *
     * While running, bracketed paste mode (DEC private mode 2004) is enabled
     * on the output terminal so pastes arrive as a single PasteEvent instead
     * of a keystroke storm; it is restored on every exit path. The kitty
     * keyboard protocol (disambiguate flag) is likewise pushed for the
     * duration, so terminals that honor it report Shift+Enter and Ctrl+J as
     * distinct chords instead of bare Enter bytes; the pop runs on every exit
     * path. Both emissions are gated to a real output TTY, so tests and piped
     * output are unaffected.
     *
     * Poll contract: this is the interactive input pump — by design it waits
     * for input rather than returning on a schedule. Its idle cost and
     * lifetime are nevertheless bounded. Empty reads back off exponentially
     * from IDLE_POLL_MIN_MICROSECONDS (1ms) doubling per consecutive empty
     * read up to the IDLE_POLL_MAX_MICROSECONDS cap (20ms), and snap back to
     * the floor on any activity; a fully idle pump costs at most 50 wake-ups
     * per second. On the owned pump every idle wait parks in stream_select()
     * at the ladder's timeout — a pending byte wakes the next pass
     * immediately, so stop() lands within one idle poll and a quiet stream
     * costs at most the ladder rate; a driver injected without a selectable
     * stream keeps the same ladder through usleep(). The wait is bounded by
     * stop(): the loop checks the ceiling flag on every pass, and when
     * the loop ends via stop() the current prompt state is returned untouched
     * — neither
     * submitted nor aborted; inspect isSubmitted()/isAborted() to learn how
     * the exchange ended. Note this is an input-side idle bound, not a
     * wall-clock timeout on any operation.
     *
     * EOF: when the pump owns its stream (input null / fromStdin()), a
     * true end-of-file — STDIN redirected from a finished pipe or
     * /dev/null — ends the loop the same way: run() returns the current
     * prompt state, neither submitted nor aborted, instead of spinning on
     * the idle ladder forever. The owned pump is per-INSTANCE, not per-run:
     * a submit leaves already-decoded trailing events queued in the driver
     * and a successive run() on the same Readline continues draining them
     * (this is what makes `printf 'a\nb\n' | php app.php` feed both prompts);
     * once EOF has been observed, later run() calls see it immediately.
     * A null from an INJECTED driver, by contrast, cannot be told apart
     * from a merely quiet read: the sugar-input InputDriver contract
     * reports null both for a true end-of-file and for a live stream that
     * has no bytes right now, so an injected stream at EOF keeps the pump
     * idling until stop() or an abort key. Pass a driver you control (one
     * whose EOF you can signal by other means), or call stop() from the
     * producer side.
     *
     * Resize handling: when the driver yields a sugar-input ResizeEvent
     * (any host or composite driver that turns SIGWINCH into events —
     * sugar-input's SignalResizeDriver detects them but carries no key
     * bytes, so it must be merged with a byte driver, never swapped in
     * alone), the pump re-fits the environment-ADOPTED bounds to the new
     * frame, preserves explicit ones, and force-repaints from a cleared
     * display — the old frame's row maths is worthless across a geometry
     * change. A plain StreamInputDriver only ever reports bytes.
     *
     * @param object        $prompt Object with handleKey(string): object method
     * @param resource|null $output Output stream for repainting; omitting it
     *                              paints to STDOUT, an explicit null paints
     *                              nothing (headless driving).
     * @return ReadlineResult The typed outcome (finding 081): submitted,
     *                        aborted, the stop() latch, the answer value and
     *                        the final prompt state.
     */
    public function run(object $prompt, mixed $output = self::PAINT_DEFAULT): ReadlineResult
    {
        // Frame contract (finding 080): each run() starts its frame series
        // from row 0 — a host that wrote to the same stream between submits
        // would otherwise be stomped by a climb over its output. The owned
        // stdin pump is deliberately NOT reset here: the pump-reuse law (see
        // $ownedStream) keeps its decoder buffer across runs on one instance.
        $this->lastPaintedRows = 0;

        if ($output === self::PAINT_DEFAULT) {
            // Paint-by-default (finding 039): stdout is the interactive
            // answer; headless drivers pass an explicit null.
            $output = self::stdoutHandle();
            if (!self::$paintDefaultNoted) {
                self::$paintDefaultNoted = true;
                \error_log('sugar-readline: run() paints to STDOUT when the output'
                    . ' argument is omitted; pass an explicit null to keep headless driving.');
            }
        }

        // Boundary check (finding 038): the pump used to duck-type every
        // call, so a partial prompt object failed silently — no view()
        // never painted, no handleKey() dropped controls, no
        // isSubmitted()/isAborted() left the loop idling forever on an
        // injected driver. Require the four driven methods up front and
        // name whatever is missing. Optional surfaces (handleChar,
        // insertPastedText, SizingInterface) keep their is_callable
        // seams — those are honest feature probes, not failure masks.
        $missing = [];
        foreach (['view', 'handleKey', 'isSubmitted', 'isAborted'] as $required) {
            if (!\method_exists($prompt, $required)) {
                $missing[] = $required;
            }
        }
        if ($missing !== []) {
            throw new \InvalidArgumentException(
                'SugarCraft\\Readline\\Readline::run(): prompt must provide '
                . 'view(), handleKey(), isSubmitted(), isAborted() (' . PromptInterface::class . ');'
                . ' missing: ' . implode(', ', $missing)
                . ' — a partial prompt would otherwise fail silently inside the loop.'
            );
        }

        $this->adoptedCols = null;
        $this->adoptedRows = null;
        $this->dumbTerm = self::dumbTerminal($output);
        $this->paintSink = $output;
        $this->inRun = true;
        $prompt = $this->fitPromptToWidth($prompt, $output);
        $prompt = $this->fitPromptToHeight($prompt, $output);
        $bracketedPaste = $this->enableBracketedPaste($output, $this->dumbTerm);
        $kittyKeyboard = $this->enableKittyKeyboard($output, $this->dumbTerm);
        try {
            return ReadlineResult::fromPrompt($this->runLoop($prompt, $output), $this->stopped);
        } finally {
            // LIFO teardown: the kitty flag was the last layer pushed, so it
            // pops first — same exit-path discipline as the paste restore.
            if ($kittyKeyboard) {
                fwrite($output, "\x1b[<u");
            }
            if ($bracketedPaste) {
                fwrite($output, "\x1b[?2004l");
            }
            // Release the lazily-owned stdin pump once the stream is at EOF
            // (finding 071): a dead pump must not hold its descriptor past
            // the run that drained it. An UN-drained owned pump stays alive
            // on purpose — the pump-reuse law needs its decoder buffer for
            // the next run(); __destruct is its final backstop.
            if (\is_resource($this->ownedStream) && feof($this->ownedStream)) {
                $this->closeOwnedPump();
            }
            $this->inRun = false;
            $this->paintSink = null;
            $this->activePrompt = null;
        }
    }

    /**
     * Write a host notice ABOVE the frame the pump is painting, without
     * stomping it (finding 027).
     *
     * A bare echo from an onKey()/onPaste()/onFocus() handler lands BELOW the
     * current frame, and the pump's next repaint() climbs `lastPaintedRows`
     * from wherever that echo left the cursor — so the frame is redrawn on
     * top of the notice, one row lower than before. This channel sequences the
     * write instead: climb to the top of the frame, erase it, write the
     * notice, then repaint the frame directly below. The notice stays legible,
     * the frame keeps its seat, and both hold the moment this returns rather
     * than only after the next repaint — which is what the abort path needs,
     * since the loop exits there without one.
     *
     * Call it on the instance that is running the prompt (the object handed to
     * run() or interactive(), not an earlier clone off the fluent chain): the
     * frame bookkeeping it clamps lives on the running object.
     *
     * Outside a run there is nothing to protect, so the message goes plain to
     * STDOUT; a headless run (explicit null output) has no screen and is a
     * no-op, the same polarity run() documents. Text is sanitized at write
     * time under the HasNotice law for foreign strings — TAB and LF survive,
     * every other control byte (ESC above all) drops, so host data cannot
     * move the pump's cursor. A message with nothing left to announce writes
     * nothing at all.
     */
    public function printAbove(string $message): void
    {
        $body = Ansi::sanitize($message);
        if ($body === '') {
            return;
        }

        $output = $this->inRun ? $this->paintSink : self::stdoutHandle();
        if (!\is_resource($output)) {
            return;
        }

        // The run's own classification inside a run; outside one, judge the
        // handle this call is about to write to.
        $dumb = ($this->inRun ? $this->dumbTerm : self::dumbTerminal($output)) !== null;
        if ($dumb) {
            // Same class as the repaint gate (finding 023): a terminal that
            // cannot act on CSIs gets the notice as a plain line.
            \fwrite($output, $body . "\n");

            return;
        }

        // Only a LIVE frame may be climbed over: a previous run's row count is
        // worthless against whatever the host wrote after it (the finding-080
        // frame contract resets it at run() start for the same reason).
        $rows = $this->inRun ? $this->lastPaintedRows : 0;
        // repaint()'s newline discipline: a TTY with OPOST cleared needs the
        // CR+LF pair from the writer, a log sink takes the bare LF it wrote.
        $newline = stream_isatty($output) ? "\r\n" : "\n";
        $sequence = "\r";
        if ($rows > 0) {
            $sequence .= "\x1b[" . $rows . "A\x1b[0J";
        }
        $this->lastPaintedRows = 0;
        \fwrite($output, $sequence . $body . $newline);

        if ($this->inRun && $this->activePrompt !== null) {
            // Redraw the frame under the notice immediately — the prompt must
            // not blink out between the notice and the next keystroke.
            $this->repaint($this->activePrompt, $output);
        }
    }

    /**
     * Free the lazily-owned stdin descriptor when the instance dies
     * (finding 071): the fd is released at end of object life no matter how
     * individual runs ended.
     */
    public function __destruct()
    {
        $this->closeOwnedPump();
    }

    /**
     * Release the lazily-owned php://stdin pair. Idempotent; never touches a
     * host-injected driver, whose lifetime belongs to the caller.
     */
    private function closeOwnedPump(): void
    {
        $this->ownedDriver = null;
        if (\is_resource($this->ownedStream)) {
            @\fclose($this->ownedStream);
        }
        $this->ownedStream = null;
    }

    /**
     * Resolve the terminal column count for width auto-adoption.
     *
     * Precedence (documented at the README auto-fit block):
     *  1. `$columnsOverride` — the test/resolution seam a caller (S-02's
     *     resize re-probe) injects to pin a deterministic width;
     *  2. `getenv('COLUMNS')` when it parses to a positive integer — keeps
     *     headless/CI harnesses steering the layout explicitly;
     *  3. a `TIOCGWINSZ` probe of the output stream via sugar-core
     *     {@see Tty}, but only when that stream is a real TTY — the common
     *     interactive case where `COLUMNS` was never exported (bash does
     *     not export it by default);
     *  4. `0` — no bound discovered, so the prompt renders unbounded and
     *     `fitPromptToWidth()` leaves a still-null width untouched.
     *
     * A probe failure (unsupported platform, closed handle) is not an error
     * the user should feel: it falls through to `0` exactly like the
     * old env-only path that simply found no value.
     *
     * @param resource|null $output     Output stream to probe when non-null
     *                                  and a TTY.
     * @param int|null      $columnsOverride  Test seam; null = normal resolution.
     */
    private function resolveColumns($output, ?int $columnsOverride = null): int
    {
        if ($columnsOverride !== null) {
            return $columnsOverride;
        }

        $env = getenv('COLUMNS');
        if ($env !== false && $env !== '' && preg_match('/^\d+$/', $env) === 1) {
            $columns = (int) $env;
            if ($columns > 0) {
                return $columns;
            }
        }

        if (is_resource($output) && stream_isatty($output)) {
            try {
                $size = (new Tty($output))->size();
                if (isset($size['cols']) && $size['cols'] > 0) {
                    return (int) $size['cols'];
                }
            } catch (\Throwable $e) {
                // Fall through to the unbounded default.
            }
        }

        return 0;
    }

    /**
     * Give width-aware prompts a display viewport when the caller has not
     * chosen one and the environment reports a terminal width. This is what
     * keeps a long single-line buffer from wrapping the repaint into a
     * staircase (see repaint()); an explicit withDisplayWidth() value
     * always wins — a non-zero bound clips and an explicit 0 renders
     * unbounded — and only the unset state (null) is eligible for
     * adoption, so custom prompt shapes pass their width through as given.
     * All five shipped prompts implement the pair (S-03); the is_callable
     * guard remains as the BC seam for foreign prompt objects.
     *
     * The adopted value comes from {@see resolveColumns()}: `COLUMNS`
     * precedence first (headless/CI control), then a TTY `TIOCGWINSZ` probe
     * (the usual interactive case where bash never exported COLUMNS).
     */
    private function fitPromptToWidth(object $prompt, $output = null, ?int $columnsOverride = null): object
    {
        if (!is_callable([$prompt, 'withDisplayWidth'])
            || !is_callable([$prompt, 'displayWidth'])
            || $prompt->displayWidth() !== null) {
            return $prompt;
        }

        $columns = $this->resolveColumns($output, $columnsOverride);
        if ($columns <= 0) {
            return $prompt;
        }
        $this->adoptedCols = $columns;

        return $prompt->withDisplayWidth($columns);
    }

    /**
     * Resolve the terminal row count for height clamping — the vertical
     * twin of {@see resolveColumns()}.
     *
     * Precedence: `$rowsOverride` (test/resize seam) > strict positive
     * `LINES` env > `TIOCGWINSZ` probe of a TTY output > `0` (unknown,
     * render unbounded). A short terminal must never receive more painted
     * rows than it has: `CSI nA` can only climb visible rows, so a frame
     * taller than the screen scrolls and every later erase maths desyncs
     * into residue.
     *
     * @param resource|null $output        Stream to probe when non-TTY-less.
     * @param int|null      $rowsOverride  Test seam; null = normal resolution.
     */
    private function resolveRows($output, ?int $rowsOverride = null): int
    {
        if ($rowsOverride !== null) {
            return $rowsOverride;
        }

        $env = getenv('LINES');
        if ($env !== false && $env !== '' && preg_match('/^\d+$/', $env) === 1) {
            $rows = (int) $env;
            if ($rows > 0) {
                return $rows;
            }
        }

        if (is_resource($output) && stream_isatty($output)) {
            try {
                $size = (new Tty($output))->size();
                if (isset($size['rows']) && $size['rows'] > 0) {
                    return (int) $size['rows'];
                }
            } catch (\Throwable $e) {
                // Fall through to the unbounded default.
            }
        }

        return 0;
    }

    /**
     * Give height-aware prompts the terminal's row budget when they have
     * not chosen one (see each prompt's withViewportRows() for the derived
     * clamp). All three list/text prompts implement the pair; the
     * is_callable guard stays the BC seam for foreign prompt objects.
     */
    private function fitPromptToHeight(object $prompt, $output = null, ?int $rowsOverride = null): object
    {
        if (!is_callable([$prompt, 'withViewportRows'])
            || !is_callable([$prompt, 'viewportRows'])
            || $prompt->viewportRows() !== null) {
            return $prompt;
        }

        $rows = $this->resolveRows($output, $rowsOverride);
        if ($rows <= 0) {
            return $prompt;
        }
        $this->adoptedRows = $rows;

        return $prompt->withViewportRows($rows);
    }

    /**
     * @param object        $prompt
     * @param resource|null $output
     */
    private function runLoop(object $prompt, $output): object
    {
        if ($this->input === null) {
            // Open the STDIN pump once per instance — see $ownedDriver.
            if ($this->ownedDriver === null) {
                $this->ownedStream = fopen('php://stdin', 'r');
                $this->ownedDriver = new StreamInputDriver($this->ownedStream);
                $this->idlePollStream = $this->ownedStream;
            }
            $driver = $this->ownedDriver;
        } else {
            $driver = $this->input;
        }

        // Initial frame: repaint before entering the loop
        $this->activePrompt = $prompt;
        $this->repaint($prompt, $output);

        $consecutiveEmptyReads = 0;

        while (true) {
            // Keep the prompt printAbove() repaints in step with the loop's
            // own $prompt: every arm below reassigns it and the next pass
            // picks the new object up here, before any handler can run.
            $this->activePrompt = $prompt;

            if ($this->stopped) {
                // Cancel ceiling: stop() from a signal handler, watchdog, or
                // this process. Last prompt state, untouched.
                return $prompt;
            }

            $event = $driver->read();

            if ($event === null) {
                // True EOF on the stream we own: exit with the current state
                // rather than idling forever. The drain-on-EOF contract means
                // a null after a delivered EOF is final — no data can follow.
                // An injected driver reports null for EOF and live-empty
                // alike, so it cannot be judged here.
                // EOF honesty (finding 070): the guarantee rides feof alone.
                // The old owned-EOF latch could never become true — its
                // set-site sat unreachable behind this very return — so the
                // dead flag and its dead assignment are gone. A stream
                // handed to the constructor is judged the same way: naming
                // a selectable stream is the caller claiming pump duty, so
                // its EOF must end the loop — a closed peer reports
                // readable to stream_select() forever, which would
                // otherwise livelock the pump past every promise.
                if (($this->ownedStream !== null && feof($this->ownedStream))
                    || ($this->idlePollStream !== null && feof($this->idlePollStream))
                ) {
                    return $prompt;
                }

                // No data this pass. Back off along the idle ladder instead
                // of a fixed 20ms spin; the wait parks in stream_select() on
                // the pump's stream (a pending byte wakes it immediately),
                // the sleeper seam lets tests pin the schedule without
                // wall-clock time, and usleep() remains only for streams
                // that cannot be selected on.
                $consecutiveEmptyReads++;
                $this->sleepIdlePoll(self::idlePollDelayMicroseconds($consecutiveEmptyReads));
                continue;
            }

            // Any activity snaps the ladder back to the 1ms floor.
            $consecutiveEmptyReads = 0;

            if ($event instanceof KeyEvent) {
                $keyName = $this->symbolicKey($event);
                if ($keyName === Key::CtrlL) {
                    // Ctrl+L is the display's reset (README binding table):
                    // wipe the screen, home the cursor, and forget how many
                    // rows the previous frame painted so the next repaint
                    // cannot scroll-erase above ground truth.
                    $this->clearDisplay($output);
                }
                $result = $this->dispatchKey($event, $keyName, $prompt);
                if ($result['stop']) {
                    return $result['prompt'];
                }
                $prompt = $result['prompt'];
                $this->repaint($prompt, $output);
                continue;
            }

            if ($event instanceof MouseEvent) {
                if ($this->mouseHandler !== null) {
                    ($this->mouseHandler)($event);
                }
                // List-prompt row routing (BO #18): only once the host has
                // declared where the frame starts (withMouseFrameTop());
                // without it this arm is the pre-existing handler-only
                // behavior, byte for byte. A left-press commits/toggles the
                // row under the click and a wheel step moves the cursor —
                // the prompt's own arms decide the surface delta; other
                // mouse shapes (release, drag, right/middle, horizontal
                // wheel, chrome clicks) stay informational.
                if ($this->mouseFrameTop !== null && $event->y >= $this->mouseFrameTop) {
                    $next = null;
                    if ($event->action === MouseEvent::ACTION_PRESS
                        && $event->button === MouseEvent::BUTTON_LEFT
                        && is_callable([$prompt, 'handleMouseRow'])) {
                        $next = $prompt->handleMouseRow($event->y - $this->mouseFrameTop);
                    } elseif ($event->isScroll()
                        && is_callable([$prompt, 'handleMouseScroll'])) {
                        $next = match ($event->button) {
                            96     => $prompt->handleMouseScroll(-1),
                            97     => $prompt->handleMouseScroll(1),
                            default => $prompt,
                        };
                    }
                    if ($next !== null && $next !== $prompt) {
                        if (is_callable([$next, 'isSubmitted']) && $next->isSubmitted()) {
                            return $next;
                        }
                        if (is_callable([$next, 'isAborted']) && $next->isAborted()) {
                            return $next;
                        }
                        $prompt = $next;
                        $this->repaint($prompt, $output);
                    }
                }
                continue;
            }

            if ($event instanceof FocusEvent) {
                if ($this->focusHandler !== null) {
                    ($this->focusHandler)($event);
                }
                continue;
            }

            if ($event instanceof PasteEvent) {
                if ($this->pasteHandler !== null) {
                    ($this->pasteHandler)($event);
                }
                // Feed pasted text into the prompt when it accepts text. The
                // dedicated insertPastedText() seam is REQUIRED, not char-by-
                // char handleChar(): replaying controls one at a time let a
                // pasted "\n" forge a submit (multi-command injection) and a
                // vi-normal mode treat every pasted letter as a command.
                if ($event->content !== '' && is_callable([$prompt, 'insertPastedText'])) {
                    $next = $prompt->insertPastedText($event->content);
                    if (is_callable([$next, 'isSubmitted']) && $next->isSubmitted()) {
                        return $next;
                    }
                    if (is_callable([$next, 'isAborted']) && $next->isAborted()) {
                        return $next;
                    }
                    $prompt = $next;
                    $this->repaint($prompt, $output);
                } elseif ($event->content !== '' && is_callable([$prompt, 'handleChar'])) {
                    // Prompts without the seam (custom callers): insert the
                    // pasted run as plain text, never as keystrokes —
                    // control bytes stripped so the paste cannot forge keys.
                    $sanitized = Ansi::sanitize($event->content);
                    foreach (mb_str_split($sanitized, 1, 'UTF-8') as $char) {
                        $next = $prompt->handleChar($char);
                        if (is_callable([$next, 'isSubmitted']) && $next->isSubmitted()) {
                            return $next;
                        }
                        if (is_callable([$next, 'isAborted']) && $next->isAborted()) {
                            return $next;
                        }
                        $prompt = $next;
                    }
                    $this->repaint($prompt, $output);
                }
                continue;
            }

            if ($event instanceof ResizeEvent) {
                // Geometry changed under us: the previous frame's row maths
                // describes a window that no longer exists. Re-fit the
                // adopted bounds, wipe the slate (clearDisplay resets the
                // climb counter), and paint the whole next frame fresh.
                $prompt = $this->refitAfterResize($prompt, $event);
                $this->clearDisplay($output);
                $this->repaint($prompt, $output);
                continue;
            }

            // Unknown event — ignore
        }
    }

    /**
     * Re-adopt display bounds after a ResizeEvent.
     *
     * Only bounds this run ADOPTED (or that were never set) follow the
     * window: a width or height the caller pinned explicitly survives a
     * resize untouched — that was the original S-01 promise ("an explicit
     * width always survives"), extended through time. The event's own
     * dimensions are authoritative here; SignalResizeDriver re-probes them
     * at delivery, so no second ioctl is needed.
     */
    private function refitAfterResize(object $prompt, ResizeEvent $event): object
    {
        if (is_callable([$prompt, 'withDisplayWidth']) && is_callable([$prompt, 'displayWidth'])) {
            $current = $prompt->displayWidth();
            if ($current === null || $current === $this->adoptedCols) {
                if ($current !== $event->cols) {
                    $prompt = $prompt->withDisplayWidth($event->cols);
                    $this->adoptedCols = $event->cols;
                }
            }
        }

        if (is_callable([$prompt, 'withViewportRows']) && is_callable([$prompt, 'viewportRows'])) {
            $current = $prompt->viewportRows();
            if ($current === null || $current === $this->adoptedRows) {
                if ($current !== $event->rows) {
                    $prompt = $prompt->withViewportRows($event->rows);
                    $this->adoptedRows = $event->rows;
                }
            }
        }

        return $prompt;
    }

    /**
     * Perform one idle-poll wait. A selectable pump stream wins: the wait
     * parks in stream_select() at the ladder's timeout, so a pending byte
     * wakes the next pass immediately and a quiet pipe costs exactly one
     * rung. With no selectable stream (a driver injected without one) the
     * wait goes through the injected seam when present — tests pin the
     * ladder schedule without wall-clock time — and otherwise falls back
     * to usleep(); a failed select lands on the same seam-or-usleep path.
     * Never called while events are flowing.
     */
    private function sleepIdlePoll(int $microseconds): void
    {
        $stream = $this->idlePollStream;
        if ($stream !== null) {
            $read = [$stream];
            $write = null;
            $except = null;
            $ready = @stream_select(
                $read,
                $write,
                $except,
                intdiv($microseconds, 1_000_000),
                $microseconds % 1_000_000,
            );
            if ($ready !== false) {
                $this->idleSelectWaits[] = $microseconds;
                // audit-1213 G2-F3: ring the observation seam — only the
                // most recent IDLE_WAIT_RING_SIZE rungs are kept.
                if (count($this->idleSelectWaits) > self::IDLE_WAIT_RING_SIZE) {
                    array_shift($this->idleSelectWaits);
                }
                return;
            }
        }

        $sleeper = $this->idleSleeper;
        if ($sleeper !== null) {
            $sleeper($microseconds);
            return;
        }

        usleep($microseconds);
    }

    /**
     * Console hosts that attest to a real terminal through their own
     * environment (finding 020).
     *
     * Stock PHP has no TERM on Windows - conhost, Windows Terminal, cmd
     * and PowerShell all leave it unset - so the host's variables are the
     * only evidence available there. They are consulted only in the
     * TERM-unset branch, and only as `getenv`: the pump keeps exactly one
     * platform branch (rawRemediation()), per the ReadlineInteractiveTest
     * structural pin, so the classifier asks the environment and never
     * the OS family.
     */
    private const CAPABLE_ENV_SIGNALS = ['WT_SESSION', 'ConEmuTermName', 'TERM_PROGRAM'];

    /**
     * TERM families whose emulators act on CSI private modes - the
     * allow-list escape traffic is gated behind (findings 051, 054).
     *
     * Substring match, except for simple terminal: its `st` spelling is
     * two characters wide and used to trust any TERM containing "st"
     * ('notusethis', 'test'), which is the over-trust direction the
     * finding-023 gate exists to close. `st` is matched by equality or the
     * anchored `st-` prefix instead (see below).
     *
     * `ansi` is deliberately NOT in the list, whatever the TERM
     * convention once promised: a baseline ECMA-48 interpreter - the
     * historical ANSI.SYS-style loader `TERM=ansi` denotes, and in
     * practice `screen -T ansi`, a misconfigured SSH SetEnv, or a minimal
     * VM console - defines no DEC private modes, so `ESC[?2004h` and
     * `ESC[>1u` come back as printed garbage on the prompt. It classifies
     * 'unknown' and rides the plain frames.
     */
    private const CAPABLE_TERM_FAMILIES = [
        'xterm',
        'screen',
        'tmux',
        'vt100',
        'vt220',
        'linux',
        'rxvt',
        'konsole',
        'alacritty',
        'kitty',
        'foot',
        'wezterm',
        'contour',
        'iterm',
        'msterm',
    ];

    /**
     * Classify the output sink for escape-sequence safety (finding 023).
     *
     * A TTY whose TERM is 'dumb', or which names no known
     * escape-consuming family, cannot be trusted to act on CSIs - the
     * pump skips mode pushes and paints plain line frames there instead
     * of filling the screen with noise. An unset TERM is that same
     * judgement, *after* the Windows console hosts in
     * {@see self::CAPABLE_ENV_SIGNALS} get their chance (finding 020:
     * bracketed paste off is a multi-line-paste-fires-submit footgun, not
     * a cosmetic loss, and modern Windows consoles are fully VT-capable).
     * Non-TTY sinks deliberately
     * return null: their repaint frames ARE the log artifact (that is
     * how hosts assert on them); only the whole-scene clear is
     * re-classed for them, at clearDisplay(). The 'dumb' vs 'unknown'
     * label exists only for the one-time STDERR warning.
     */
    private static function dumbTerminal($output): ?string
    {
        if (!\is_resource($output) || !stream_isatty($output)) {
            return null;
        }

        $term = \getenv('TERM');
        $term = $term === false ? '' : trim($term);

        // An explicit `dumb` is the operator's own verdict and outranks
        // every host signal below it.
        if (strtolower($term) === 'dumb') {
            return 'dumb';
        }

        if ($term === '') {
            foreach (self::CAPABLE_ENV_SIGNALS as $signal) {
                $attest = \getenv($signal);
                if ($attest !== false && \trim($attest) !== '') {
                    return null;
                }
            }

            return 'dumb';
        }

        $term = strtolower($term);
        foreach (self::CAPABLE_TERM_FAMILIES as $family) {
            if (str_contains($term, $family)) {
                return null;
            }
        }
        if ($term === 'st' || str_starts_with($term, 'st-')) {
            return null;
        }

        return 'unknown';
    }

    /**
     * The view with every SGR/CSI sequence stripped - the dumb-terminal
     * frame body (finding 023). Lone escape prefixes and OSC payloads
     * drop too; there is no smart reflow, just escape hygiene.
     */
    private static function plainView(string $view): string
    {
        $pattern = '/\x1b\][^\x07]*(?:\x07|\x1b\\\\)|\x1b\[[0-9;?]*[ -\/]*[@-~]|\x1b[=>\(][^\x1b]?|\x1b/';

        return (string) preg_replace($pattern, '', $view);
    }

    /**
     * Emit `CSI ?2004h` (mirrors sugar-core Ansi::bracketedPasteOn()) so the
     * terminal wraps pastes in ESC[200~ / ESC[201~ markers that sugar-input's
     * decoder turns into PasteEvents.
     *
     * Guarded to real TTYs only: tests write to memory streams and pipes,
     * which must not receive stray control sequences. The gate consults the
     * OUTPUT stream (the only one this class writes to); the terminal that
     * honors `?2004h` is the one the input arrives from, so a session with
     * piped STDIN behind a TTY stdout may still deliver pastes as plain
     * keystrokes — they take the ordinary handleChar path, where a CR or LF
     * in the paste submits exactly as if typed (the literal-text guarantee
     * of insertPastedText() belongs to the bracketed path alone).
     *
     * @return bool True when the mode was enabled (caller must disable on exit).
     */
    private function enableBracketedPaste(mixed $output, ?string $dumb = null): bool
    {
        // A dumb/unknown TTY cannot be trusted with DEC-private mode
        // pushes; the pops stay equally unwritten (flags remain false).
        if ($dumb !== null) {
            return false;
        }
        if (!\is_resource($output) || !stream_isatty($output)) {
            return false;
        }
        fwrite($output, "\x1b[?2004h");
        return true;
    }

    /**
     * Emit `CSI >1u` — push the kitty keyboard protocol's disambiguate flag
     * for the duration of the pump. Terminals that honor it report modified
     * keys as distinct CSI-u frames, which is what lets the textarea's
     * Shift+Enter/Ctrl+J breaks arrive as chords; non-supporting terminals
     * ignore the sequence and the chords stay legacy Enter bytes (the shape
     * ReadlineWireChordTest pins on both sides of that line).
     *
     * Guarded to real TTYs exactly like enableBracketedPaste(): tests write
     * to memory streams and pipes, which must not receive stray control
     * sequences. The pop (`CSI <u`) runs in run()'s finally, LIFO to the push.
     *
     * @return bool True when the flag was pushed (caller must pop on exit).
     */
    private function enableKittyKeyboard(mixed $output, ?string $dumb = null): bool
    {
        // A dumb/unknown TTY cannot be trusted with DEC-private mode
        // pushes; the pops stay equally unwritten (flags remain false).
        if ($dumb !== null) {
            return false;
        }
        if (!\is_resource($output) || !stream_isatty($output)) {
            return false;
        }
        fwrite($output, "\x1b[>1u");
        return true;
    }

    /** Resolved paint target for the omitted-default path (STDOUT where defined). */
    private static function stdoutHandle(): mixed
    {
        if (\defined('STDOUT')) {
            return \STDOUT;
        }
        $h = @\fopen('php://stdout', 'w');
        return $h === false ? null : $h;
    }

    /**
     * Write a redraw sequence to the output stream if provided and the prompt
     * exposes a view() method.
     *
     * Each frame erases what the previous frame painted — the cursor is
     * moved back up by the prior frame's row count and `CSI 0J` clears from
     * cursor to end of screen — so multi-row views (suggestions, search
     * rows) refresh in place instead of leaving a staircase. The view is
     * assumed to fit the terminal width; wrapping rows would confuse any
     * row-count-based repaint, so long single-line buffers must be bounded
     * with TextPrompt::withDisplayWidth() (which clips the visible window
     * instead of letting the row wrap).
     */
    private function repaint(object $prompt, mixed $output): void
    {
        if ($output === null) {
            return;
        }
        if (!is_callable([$prompt, 'view'])) {
            return;
        }
        $view = $prompt->view();
        if ($view === '') {
            // Empty view: the paint is EXPLICITLY PRESERVED (finding 031
            // asymmetry decision). Nothing new was drawn, so there is
            // nothing to erase; lastPaintedRows keeps counting the stale
            // frame because it is still on screen. Zeroing it here would
            // strand that frame — the next repaint would climb past it and
            // scroll a staircase. Foreign prompts may flash '' between
            // frames; the climb arithmetic survives it.
            return;
        }
        // The Tty raw flip (interactive(), and hosts following the terminal
        // mode contract) clears OPOST, so the device no longer expands a
        // bare LF into CR+LF. On a TTY sink the painter emits the pair
        // itself — the resulting wire is byte-identical to the old cooked
        // ONLCR regime. Non-TTY sinks (log files, test capture streams)
        // keep the bare LF exactly as before: what the code wrote is what
        // the sink receives.
        $newline = (is_resource($output) && stream_isatty($output)) ? "\r\n" : "\n";
        if ($this->dumbTerm !== null) {
            // Plain-text frames (finding 023): strip every SGR/CSI the
            // view carries and paint on fresh lines - no \r, no climb,
            // no clear-below. A dumb terminal cannot act on those, and
            // emitting them is precisely the pile-up noise.
            $this->lastPaintedRows = 0;
            \fwrite($output, self::plainView($view) . $newline);
            return;
        }
        $sequence = "\r";
        if ($this->lastPaintedRows > 0) {
            $sequence .= "\x1b[" . $this->lastPaintedRows . "A";
        }
        $paint = $newline === "\n" ? $view : str_replace("\n", "\r\n", $view);
        $sequence .= "\x1b[0J" . $paint . $newline;
        $this->lastPaintedRows = substr_count($view, "\n") + 1;
        fwrite($output, $sequence);
    }

    /**
     * Wipe the screen and home the cursor (Ctrl+L), then forget the painted
     * row count so the next repaint() positions from the true top of the
     * frame buffer rather than scrolling up into cleared history.
     */
    private function clearDisplay(mixed $output): void
    {
        $this->lastPaintedRows = 0;
        if (!\is_resource($output)) {
            return;
        }
        if ($this->dumbTerm !== null) {
            // Same class as the repaint gate: a scene clear is exactly
            // the escape a dumb terminal cannot act on (finding 023).
            return;
        }
        if (!stream_isatty($output)) {
            // Finding 093: a log sink (php://memory, a file) is not a
            // screen - a whole-scene wipe mid-stream is junk bytes in
            // the artifact. Clear-below keeps the erased-below
            // semantics without the home jump.
            \fwrite($output, "\x1b[0J");
            return;
        }
        fwrite($output, "\x1b[2J\x1b[H");
    }

    /**
     * Dispatch a KeyEvent to registered key handlers and the prompt.
     *
     * For printable single-character keys (no Ctrl/Alt modifier), prefers
     * calling handleChar() when the prompt exposes it (TextPrompt, TextareaPrompt).
     * Falls back to handleKey() for non-printable keys and prompts that only
     * implement handleKey (SelectionPrompt, MultiSelect, Confirmation).
     *
     * @return array{stop: bool, prompt: object}
     */
    private function dispatchKey(KeyEvent $event, string $keyName, object $prompt): array
    {
        // Always route to registered symbolic handler if present
        if (isset($this->keyHandlers[$keyName])) {
            ($this->keyHandlers[$keyName])($event);
        }

        // Prefer handleChar() for printable keys when the prompt exposes it
        if ($this->isPrintable($event, $keyName) && is_callable([$prompt, 'handleChar'])) {
            $next = $prompt->handleChar($event->key);
            // Check if the prompt considers itself done
            if (is_callable([$next, 'isSubmitted'])) {
                if ($next->isSubmitted()) {
                    return ['stop' => true, 'prompt' => $next];
                }
            }
            if (is_callable([$next, 'isAborted'])) {
                if ($next->isAborted()) {
                    return ['stop' => true, 'prompt' => $next];
                }
            }
            $prompt = $next;
            return ['stop' => false, 'prompt' => $prompt];
        }

        // Delegate to the prompt's handleKey method if it has one
        if (is_callable([$prompt, 'handleKey'])) {
            $next = $prompt->handleKey($keyName);
            // Check if the prompt considers itself done
            if (is_callable([$next, 'isSubmitted'])) {
                if ($next->isSubmitted()) {
                    return ['stop' => true, 'prompt' => $next];
                }
            }
            if (is_callable([$next, 'isAborted'])) {
                if ($next->isAborted()) {
                    return ['stop' => true, 'prompt' => $next];
                }
            }
            $prompt = $next;
        }

        return ['stop' => false, 'prompt' => $prompt];
    }

    /**
     * Determine if a KeyEvent represents a printable character that should
     * be routed through handleChar() instead of handleKey().
     *
     * A printable key has:
     * - No Ctrl or Alt modifier
     * - A key that is a single multibyte character
     * - A symbolic name that is NOT a reserved word (space, tab, enter, etc.)
     */
    private function isPrintable(KeyEvent $event, string $keyName): bool
    {
        // Must be a single character
        if (mb_strlen($event->key, 'UTF-8') !== 1) {
            return false;
        }

        // No Ctrl or Alt modifier
        $mod = $event->modifiers;
        if ($mod->includes(\SugarCraft\Input\KeyModifier::CTRL) || $mod->includes(\SugarCraft\Input\KeyModifier::ALT)) {
            return false;
        }

        // Symbolic name must not be a reserved non-printable key
        static $reserved = ['space', 'tab', 'enter', 'backspace', 'delete',
                            'up', 'down', 'left', 'right', 'home', 'end',
                            'pageup', 'pagedown', 'escape', 'esc', 'f1', 'f2', 'f3',
                            'f4', 'f5', 'f6', 'f7', 'f8', 'f9', 'f10', 'f11', 'f12',
                            Key::CtrlC, Key::CtrlU, Key::CtrlK, Key::CtrlW, 'undo', 'redo'];
        if (in_array($keyName, $reserved, true)) {
            return false;
        }

        return true;
    }

    // -------------------------------------------------------------------------
    // Key name mapping
    // -------------------------------------------------------------------------

    /**
     * Convert a KeyEvent into a sugar-readline symbolic key name.
     *
     * Maps EscapeDecoder output (ArrowUp, ArrowDown, Enter, etc.)
     * to sugar-readline Key constants (up, down, enter, etc.).
     * Handles Ctrl modifier: Ctrl+C → Key::CtrlC spelling, Ctrl+letter →
     * 'ctrl_<letter>' (the byte table in {@see Key::normalize()} produces
     * the identical strings).
     * Handles Alt modifier: Alt+X → 'alt_x', Alt+é → 'alt_é'. The one Alt
     * family named from the wire instead of the key is ESC + a C0 byte the
     * decoder's ASCII law renamed: it answers with the bare byte's ctrl
     * name, so the Meta+Ctrl+C abort chord survives (sugar-input-STEP-03).
     * Handles Shift modifier: Shift+ArrowUp → 'shift_up'; the legacy
     * uppercase byte 'A' and the kitty shift+letter form share the single
     * canonical name 'shift_a' (finding 095).
     * Handles plain printable chars: 'a'–'z', 'A'–'Z', '0'–'9'.
     */
    private function symbolicKey(KeyEvent $event): string
    {
        $key = $event->key;
        $mod = $event->modifiers;

        // Ctrl modifier — map to 'ctrl_<letter>' symbolic name
        if ($mod->includes(KeyModifier::CTRL)) {
            // Ctrl letters come through as lowercase 'a'-'z' from EscapeDecoder
            $letter = mb_strtolower($key, 'UTF-8');
            // Ctrl+A = ord 1, so ctrl+letter name maps as ctrl_a, ctrl_b, etc.
            // For Ctrl+C specifically, EscapeDecoder gives key='c' with Ctrl modifier
            if (strlen($letter) === 1 && ctype_alpha($letter)) {
                return 'ctrl_' . $letter;
            }
            // If key is a special name like 'Escape' with Ctrl, map specially.
            // Ctrl+[ is the GNU antecedent for ESC itself (0x1B), and Ctrl+ESC
            // decodes to the same byte — both are 'esc', never the abort of
            // Ctrl+C.
            $ctrlMap = [
                'Escape' => 'esc',
                '[' => 'esc',
            ];
            return $ctrlMap[$key] ?? 'ctrl_' . $letter;
        }

        // Alt modifier — map to 'alt_<key>'. One shape for every key the
        // decoder names, ASCII or multibyte (finding 095): stripPrefix is a
        // no-op on plain letters, so 'alt_é' and 'alt_up' fall out of the
        // same line. The old byte-length guard sent multibyte keys down a
        // different road than they arrived from.
        // ESC + C0 is the one Alt family whose chord is not carried by its
        // name. sugar-input-STEP-03 gave the ESC-prefixed leg the bare wire's
        // roster names, so ESC+0x03 now reports key='c' exactly as ESC+'c'
        // does and the two share 'alt_c' — which vi reads as the change
        // operator, taking the Meta+Ctrl+C abort away from normal mode
        // (Mode/ViMode.php's alt_ expansion). The raw wire is the only field
        // left that still distinguishes them, so when it is ESC followed by a
        // byte the +0x60 law renamed, re-derive the name from the byte: the
        // same table Key::normalize() uses for the bare wire, giving
        // 'ctrl_c'. Guarded on the key being that law's letter, so the bytes
        // the decoder names with a word keep their alt_ spelling — 0x08 stays
        // the SI-21 Alt+Backspace lineage and 0x09/0x0a/0x0d keep finding
        // 083's Alt+Tab / Alt+Enter.
        if ($mod->includes(KeyModifier::ALT)) {
            if (\preg_match('/^\x1b([\x01-\x1a])$/', $event->raw, $m) === 1
                && $key === \chr(\ord($m[1]) + 0x60)) {
                return Key::normalize($m[1]);
            }

            return 'alt_' . mb_strtolower($this->stripPrefix($key, 'Arrow'), 'UTF-8');
        }

        // Shift modifier — ONE canonical spelling per shifted key
        // (finding 095): the legacy uppercase byte and the kitty
        // shift+letter report both name as shift_<lowercase-letter>, so a
        // host binds 'shift_a' once and either wire form fires it. Plain
        // insertion is untouched: printable dispatch reads the raw event
        // character (Readline::dispatchKey), not this name.
        if ($mod->includes(KeyModifier::SHIFT)) {
            return 'shift_' . mb_strtolower($this->stripPrefix($key, 'Arrow'), 'UTF-8');
        }

        // Plain key — map EscapeDecoder names to sugar-readline Key constants
        return $this->mapPlainKey($key);
    }

    /**
     * Map a plain (no modifiers) EscapeDecoder key name to sugar-readline Key constant.
     */
    private function mapPlainKey(string $key): string
    {
        // Arrow keys
        static $arrowMap = [
            'ArrowUp'    => 'up',
            'ArrowDown'  => 'down',
            'ArrowLeft'  => 'left',
            'ArrowRight' => 'right',
        ];
        if (isset($arrowMap[$key])) {
            return $arrowMap[$key];
        }

        // Function keys F1–F12
        if (preg_match('/^F(\d+)$/', $key, $m)) {
            return 'f' . $m[1];
        }

        // Standard Edit/Navigation keys
        static $keyMap = [
            'Home'       => 'home',
            'End'        => 'end',
            'PageUp'     => 'pageup',
            'PageDown'   => 'pagedown',
            'Insert'     => 'insert',
            'Delete'     => 'delete',
            'Tab'        => 'tab',
            'Enter'      => 'enter',
            'Escape'     => 'esc',
            'Backspace' => 'backspace',
            'Space'      => 'space',
        ];
        if (isset($keyMap[$key])) {
            return $keyMap[$key];
        }

        // Ctrl+letters come through EscapeDecoder as lowercase letters
        // with no modifier flag — these are plain 'a'-'z' from type-to.
        // Check if it's a control letter (EscapeDecoder doesn't flag ctrl
        // for lowercase letters unless the Ctrl modifier was actually set).
        // Handle Ctrl+C (0x03) which arrives as key='c' with modifiers=ctrl
        // — that case is handled above. Here we just return the lowercase char.
        if (strlen($key) === 1) {
            return $key;
        }

        // Fallback: lowercase the key name
        return mb_strtolower($key, 'UTF-8');
    }

    /**
     * Strip a prefix from a string if it matches (case-sensitive).
     */
    private function stripPrefix(string $value, string $prefix): string
    {
        if (str_starts_with($value, $prefix)) {
            return substr($value, strlen($prefix));
        }
        return $value;
    }
}
