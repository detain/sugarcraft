<?php

declare(strict_types=1);

namespace SugarCraft\Core;

use SugarCraft\Core\Exception\ProgramException;
use SugarCraft\Core\Exception\TerminalException;
use SugarCraft\Core\Msg\ColorProfileMsg;
use SugarCraft\Core\Msg\EnvMsg;
use SugarCraft\Core\Msg\ExceptionMsg;
use SugarCraft\Core\Msg\ExecMsg;
use SugarCraft\Core\Msg\InterruptMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Core\Msg\ResumeMsg;
use SugarCraft\Core\Msg\ScreenStackPoppedMsg;
use SugarCraft\Core\Msg\ScreenStackPushedMsg;
use SugarCraft\Core\Msg\SubscriptionsMsg;
use SugarCraft\Core\Msg\SuspendMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Proc\ExecSurvivors;
use SugarCraft\Core\Util\Proc\WindowsPipes;
use SugarCraft\Core\Util\Tty;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use WeakReference;

/**
 * The Elm-architecture runtime: ties together input, model, render,
 * and the event loop.
 *
 * Lifecycle (handled internally):
 *
 *   1. Optionally enter alt screen + hide cursor + enable raw mode.
 *   2. Emit an initial WindowSizeMsg.
 *   3. Run model->init() and dispatch any returned Cmd.
 *   4. Watch the input stream; parse bytes into Msgs and feed update().
 *   5. Render the latest view() at the configured framerate.
 *   6. On QuitMsg / SIGINT / SIGTERM / SIGHUP / loop stop — and on any
 *      Throwable escaping the loop, via run()'s finally: cancel every timer
 *      and subscription it armed on the loop, hand the signals it took back
 *      to their previous handlers (and async delivery back to its previous
 *      mode), tear down the terminal, and return the model.
 */
final class Program
{
    /**
     * Running byte cap per capture stream in {@see drainCapturedPipes()}
     * (audit sugar-core-002). Overflow truncates with a marker and keeps
     * draining, so an oversized child still terminates cleanly instead of
     * growing the TUI's memory without bound.
     */
    private const MAX_EXEC_CAPTURE_BYTES = 1 << 20;

    /**
     * Wall-clock ceiling for the whole exec capture wait
     * ({@see drainCapturedPipes()}). A grandchild inheriting the pipe write
     * ends means the child's streams may never reach EOF — without this
     * bound the wait was unbounded and Ctrl-C could not end it (the input
     * reader is suspended during exec).
     */
    public const EXEC_WAIT_DEADLINE_SECONDS = 120.0;

    /** The ceiling in force. A property so a test need not wait two minutes. */
    private float $execWaitSeconds = self::EXEC_WAIT_DEADLINE_SECONDS;

    /**
     * Re-check interval, in seconds, while host-enabled async delivery stands
     * in for the signal pump ({@see armSignalPump()}). Slow enough that an idle
     * program does not wake at the framerate; it bounds how long a signal can
     * sit undispatched after the host turns async delivery off mid-run.
     */
    private const ASYNC_SIGNAL_WATCH_SECONDS = 1.0;

    /**
     * After a frame, the next one waits at least this many times the last
     * frame's duration ({@see nextFrameDelay()}). At 1.0 a slow view gets at
     * most half of the loop's time and input, timers and queued messages
     * get the rest. Views faster than half the frame interval never reach
     * it, so their framerate is unchanged.
     */
    public const FRAME_BACKOFF_FACTOR = 1.0;

    /**
     * The most the backoff ({@see FRAME_BACKOFF_FACTOR}) holds the next frame,
     * in seconds. Past a quarter second, holding longer no longer buys input
     * a fair share: it only doubles a lone spike. A 1.7 s frame (a terminal
     * resize refitting a long transcript) left the screen frozen for another
     * 1.7 s before the frame that showed the result of the input queued
     * behind it. Two slow frames in a row is not a spike: while frames keep
     * outlasting the cap itself the backoff stays proportional — see
     * {@see sustainedSlowFrame()}.
     */
    public const FRAME_BACKOFF_CAP_SECONDS = 0.25;

    private Model $model;
    private readonly LoopInterface $loop;
    /** @var resource */
    private $input;
    /** @var resource */
    private $output;
    private readonly InputReader $reader;
    private readonly Renderer $renderer;
    private readonly Writer $writer;
    private readonly Tty $tty;
    private bool $dirty = true;
    /** Pending one-shot render timer ({@see markDirty()}); null when no frame is due. */
    private ?TimerInterface $renderTimer = null;
    /**
     * hrtime() at the END of the last frame. Stamped after the paint, not
     * before it, so the pause {@see nextFrameDelay()} leaves for the loop is
     * counted from when the loop got control back: a start stamp let a frame
     * that outlasted the frame interval arm the next one at once, and a slow
     * view then painted back to back with one chained Msg handled between
     * frames.
     */
    private int $lastRenderAt = 0;
    /** hrtime() the pending render timer is due at, for {@see lastLoopLag()}. */
    private int $renderDueAt = 0;
    /** How late, in seconds, the last render timer fired; see {@see lastLoopLag()}. */
    private float $lastLoopLag = 0.0;
    /** Seconds the last frame's view() call took, out of {@see $lastFrameDuration}; see {@see lastViewDuration()}. */
    private float $lastViewDuration = 0.0;
    /** The view() seconds of the frame being rendered, published at its end. */
    private float $frameViewDuration = 0.0;
    /** Frames finished since construction; see {@see renderedFrames()}. */
    private int $renderedFrames = 0;
    /**
     * The slowest update() or Cmd the loop has run since the last frame timer
     * fired, and the record {@see lastBlockingWork()} reports — the one taken
     * when that timer fired, which is the work that made it late.
     *
     * @var array{kind: string, label: string, seconds: float}|null
     */
    private ?array $slowestWork = null;
    /** @var array{kind: string, label: string, seconds: float}|null */
    private ?array $frameWork = null;
    /** True only while run() owns the loop, so a stopped program arms no timers. */
    private bool $renderLive = false;
    private bool $escapeFlushPending = false;
    /**
     * The armed stale-paste timer, re-armed on every read that leaves the
     * reader inside a paste envelope ({@see schedulePasteIdleFlush()}).
     */
    private ?TimerInterface $pasteIdleTimer = null;
    private bool $running = false;

    /**
     * Windows console keyboard: the record reader polled in place of the
     * input stream ({@see windowsConsoleInput()}), its poll timer, and the
     * last size it reported. All null off a Windows console.
     */
    private ?Util\Tty\WindowsConsoleInput $consoleInput = null;
    private ?TimerInterface $consolePoll = null;
    /** @var array{cols:int, rows:int}|null */
    private ?array $consoleSize = null;
    private int $consolePolls = 0;

    /** The ctrl handler {@see installWindowsCtrlHandler()} set, for removal. */
    private ?\Closure $windowsCtrlHandler = null;

    /** How often the Windows console keyboard is polled (seconds). */
    private const CONSOLE_POLL_SECONDS = 0.015;
    /** @var list<Msg> */
    private array $pending = [];
    private ?string $lastWindowTitle = null;
    private ?Cursor $lastCursor = null;
    private bool $lastCursorHidden = false;
    private ?Progress $lastProgress = null;
    /** Signature of the image layer painted last frame, to skip redundant repaints. */
    private string $lastImageSignature = '';
    /** Screen rows covered by last frame's images, to surgically clear them on change. @var array<int, true> */
    private array $lastImageRows = [];
    /** The resolved body rendered last frame; `null` until the first render. */
    private ?string $lastRenderedBody = null;
    /**
     * The view() result memoized for a {@see RevisionCapable} model: the
     * revision it was produced under, the model class that produced it, and
     * the value view() returned. `null` when nothing is memoized.
     *
     * @var array{revision: int|string, model: class-string, rendered: string|View}|null
     */
    private ?array $viewMemo = null;
    /** Per-frame diff hook installed by withFrameDiffHook(); `null` when unset. */
    private ?\Closure $frameDiffHook = null;
    private ?Util\Color $lastForegroundColor = null;
    private ?Util\Color $lastBackgroundColor = null;
    private ?MouseMode $activeMouseMode = null;
    private ?bool $activeFocusReporting = null;
    private ?bool $activeBracketedPaste = null;
    /**
     * Kitty keyboard flag-stack mirror (M-14): true between a dispatched
     * `CSI > <flags> u` push and the matching pop. Teardown consults it so a
     * throwing exit pops exactly the layer this program pushed and a program
     * that never pushed emits no stray pop. One layer is the program
     * contract — {@see Cmd::pushKittyKeyboard()} rides init, the pairing pop
     * rides exit.
     */
    private bool $kittyKeyboardPushed = false;
    /** True while a saturated backlog has already surfaced its overflow ExceptionMsg. */
    private bool $outputOverflowReported = false;
    /**
     * True between a {@see setupTerminal()} that acquired the terminal and
     * the {@see teardownTerminal()} that releases it. Makes teardown
     * idempotent: run()'s finally must be able to call it blindly — after a
     * Throwable escaped the loop, after the normal path already tore down,
     * or after a caller's own releaseTerminal() — without emitting the
     * recovery bytes (cursor show, alt-screen leave, mode-offs) twice.
     */
    private bool $terminalAttached = false;
    /**
     * The signal number that asked this run to stop, or null when no
     * signal did. Written only by the SIGINT/SIGTERM/SIGHUP arms of
     * {@see installSignalHandlers()} routing through {@see stopProgram()};
     * read via {@see stopSignal()} so a bin can honour the shell's
     * 128+N exit convention instead of reporting a signal-killed session
     * as a clean 0. Reset at the top of every run().
     */
    private ?int $stopSignal = null;
    /**
     * One-shot latch for the shutdown-release hook armed by
     * {@see armTerminalReleaseHook()}. setupTerminal() runs again on every
     * suspend/resume and release/restore pairing, but a process may be
     * given only ONE shutdown hook per Program — re-registration would
     * multiply the release bytes on the stranded path.
     */
    private bool $terminalReleaseHookArmed = false;
    private ?Recorder $recorder = null;
    /**
     * Live subscription arms, keyed by id: [timer handle, Subscription,
     * signature]. The signature is stored beside the arm (sugar-core-017) so
     * the reconcile diff never recomputes the arm side, and re-uses it for a
     * wanted Subscription that is the identical object the arm was started
     * with — the "hold the Subscription stable" idiom then costs zero
     * ksort+json_encode per dispatched message. The tree re-walk itself is
     * NOT gated away: the per-identity memo dropped in commit 8093ee2d9 went
     * stale when a model changed what it wants without a new identity, so the
     * re-read stays the correctness choice and only the signature recompute is
     * cached.
     *
     * @var array<string, array{0: mixed, 1: Subscription, 2: non-empty-string}>
     */
    private array $activeSubscriptions = [];

    /**
     * Signal-subscription chains, keyed by signal number (sugar-core-017).
     * Each signo owns ONE dispatcher we install; `prev` is the handler the
     * dispatcher displaced (null = unobservable: cancel then refuses to
     * fabricate SIG_DFL, sugar-core-034 RUN-13), `subs` the live subscribers
     * it fans out to. One handler slot could not serve two subscribers:
     * installing the second deafened the first, and cancelling one sibling
     * restored the pre-first handler over the survivor's head.
     *
     * The `callable|int|string|array|null` shape is PHP's own signal()
     * displaced-handler union, not a user-facing key parameter — finding
     * sugar-core-039's R-19 "int|string key params unchecked" leg was
     * written against this union read as input (sc-26 census: no public
     * Program method takes an int|string key today).
     *
     * @var array<int, array{prev: callable|int|string|array|null, subs: list<Subscription>}>
     */
    private array $signalSubscriptions = [];
    /**
     * Handlers {@see installSignalHandlers()} displaced, keyed by signal
     * number, restored by {@see restoreSignalHandlers()} when run() ends.
     * Kept apart from {@see $signalSubscriptions}: a signal subscription on
     * SIGWINCH displaces OUR handler, and cancelling it must hand the signal
     * back to us, not to whatever predated the Program. Null VALUE = the
     * predecessor was unobservable; restore then refuses to guess
     * (sugar-core-034, RUN-13).
     *
     * @var array<int, callable|int|string|array|null>
     */
    private array $prevProgramSignalHandlers = [];
    /** pcntl_async_signals() as it was before installSignalHandlers() turned it on; null = untouched. */
    private ?bool $prevAsyncSignals = null;
    /** True once pcntl async signal delivery has been enabled (see installSignalHandlers()). */
    private bool $asyncSignals = false;
    /**
     * Fallback signal-dispatch pump, armed only while run() owns the loop and
     * a signal arm exists that async delivery does not cover (see
     * {@see armSignalPump()}). Null = not armed.
     */
    private mixed $signalPump = null;
    /** True while run() owns the loop; gates {@see armSignalPump()}. */
    private bool $signalPumpLive = false;
    /**
     * Sole-Resume latch (sugar-core-014): true from just before the real
     * SIGTSTP stop until the post-wake re-setup has completed, so a SIGCONT
     * arriving as part of this stop cycle is attributed to it.
     */
    private bool $suspendStopPending = false;
    /** Latch half two: a Resume has already been emitted for the current stop. */
    private bool $suspendResumeIssued = false;
    /**
     * One-shot loop timers armed on the model's behalf (TickRequest, the
     * lone-ESC flush, the stale-paste flush), keyed by spl_object_id. The
     * loop is usually the process-wide Loop::get(), so a timer still armed
     * when run() returns
     * would fire into a Program whose terminal is already restored — run()
     * cancels whatever is left here on the way out.
     *
     * @var array<int, TimerInterface>
     */
    private array $oneShotTimers = [];
    /**
     * Shared periodic tickers from `Cmd::every` (audit sugar-core-004):
     * exactly ONE wall-clock-aligned timer chain per distinct period,
     * fanned out to every registered producer. A producer returning null
     * steps down from its seat; the chain tears down with the last seat.
     * The chain rides oneShotTimers (each link is an addOneShotTimer), so
     * releaseRuntime() already cancels the live link — the registry map
     * itself is emptied there too.
     *
     * @var array<string, array{timer: ?TimerInterface, listeners: list<\Closure(\DateTimeImmutable): ?Msg>}>
     */
    private array $sharedPeriodics = [];
    /**
     * Bumped by {@see releaseRuntime()}. A `futureTick()` callback cannot be
     * cancelled the way a timer can, so every one this Program queues
     * captures the generation it was queued under and goes inert once that
     * generation has been released — on a shared loop that spins again after
     * run() returns, a queued Cmd, sequence step or send() never dispatches
     * into the finished Program (nor into a later run() of the same one).
     */
    private int $runtimeGeneration = 0;
    /** Whether {@see updateCycle()} (or the suspend's update()) is on the stack; see {@see dispatch()}. */
    private bool $inUpdateCycle = false;
    /** Whether {@see handleArrived()} is. */
    private bool $handlingArrived = false;
    /** @var list<array{0: Msg, 1: ?\Closure}> messages that arrived during an update cycle, not handled yet, each with the $onFailure of {@see dispatch()} */
    private array $arrived = [];
    /** @var \Closure(\Throwable, bool, ?Msg): void */
    private \Closure $exceptionHandler;
    /** Seconds the last renderFrame() took, view() plus paint; see {@see lastFrameDuration()}. */
    private float $lastFrameDuration = 0.0;
    /** Seconds the frame before the last one took; pairs with {@see $lastFrameDuration}. */
    private float $previousFrameDuration = 0.0;
    private ?object $logger = null;

    /**
     * Wrap a {@see Model} with runtime options.
     *
     * The default {@see ProgramOptions} hits sane defaults: STDIN /
     * STDOUT, alt-screen OFF (inline mode — pass `useAltScreen: true`
     * to enter it), raw mode on, mouse off, signal handlers
     * installed. Override per-field for custom streams,
     * or to wire a non-default {@see Loop}.
     */
    public function __construct(
        Model $initialModel,
        private readonly ProgramOptions $options = new ProgramOptions(),
    ) {
        $this->model = $initialModel;
        $this->loop  = $options->loop ?? Loop::get();
        $this->input  = $options->input  ?? STDIN;
        $this->output = $options->output ?? STDOUT;
        $this->exceptionHandler = static fn(\Throwable $t) => throw $t;
        // openTty: if requested AND we'd otherwise be reading from a
        // piped stdin, open /dev/tty directly so the program can still
        // see keys. Caller-supplied resources always win — the flag
        // only kicks in when no input/output were passed.
        if ($options->openTty && $options->input === null && $options->output === null) {
            $opened = Tty::openTty();
            if ($opened !== null) {
                [$this->input, $this->output] = $opened;
            } else {
                // sc-02 (finding sugar-core-051): this fallback used to be
                // SILENT — when the console refused to open the program just
                // plain-STDIN'd onward with no trace of the TTY it was asked
                // to bypass. Loud degradation now: one E_USER_NOTICE names
                // the failure (host-visible notice path, not a throw — the
                // program stays runnable on redirected pipes).
                @trigger_error(Lang::t('tty.open_failed'), E_USER_NOTICE);
            }
        }
        $this->reader = new InputReader($options->sanitizePaste);
        // One writer for every byte this program emits, so renderer frames
        // and program writes keep their order. Synchronous until run() attaches
        // the loop.
        $this->writer = new Writer($this->output);
        $this->renderer = new Renderer(
            $this->output,
            inline:   $options->inlineMode,
            cellDiff: $options->cellDiffRenderer,
            synchronized: $options->synchronizedOutput,
            writer: $this->writer,
        );
        $this->tty = new Tty($this->input, $options->termios);
    }

    /**
     * Tee the program's input bytes, output bytes, and lifecycle events
     * to the given {@see Recorder}. Pass null to detach.
     *
     * This is a SETTER, not a `with*()` builder, on purpose: the
     * with*-returns-new rule exists so fluent callers never mutate a
     * shared instance — but a recorder is a mutable, live sink wired BY
     * IDENTITY into the Renderer too ({@see Renderer::setRecorder()}).
     * Cloning the program would fork those two attachments: the clone's
     * loop and the original's renderer would tee into different object
     * graphs and the recording would silently desync. Mutation at
     * construction time is the honest shape here, hence void return —
     * call it as a statement: `$program->setRecorder($recorder);`
     *
     * Only one recorder per program — calling again replaces the previous
     * one (and does NOT close it; that's the caller's responsibility).
     * The recorder's {@see Recorder::close()} fires automatically when
     * the program loop ends, after a final {@see Recorder::recordQuit()}
     * if the program exited via QuitMsg.
     */
    public function setRecorder(?Recorder $recorder): void
    {
        $this->recorder = $recorder;
        $this->renderer->setRecorder($recorder);
    }

    /**
     * @deprecated Renamed to {@see setRecorder()} (sugar-core audit C4).
     *             Live call sites remain inside the monorepo, all in
     *             candy-vcr: tests/ProgramRecordingTest.php,
     *             tests/PlayerTest.php, tests/Assert/ScreenRoundTripTest.php
     *             and examples/record.php (plus doc cites in its
     *             src/Recorder.php and src/Cli/RecordCommand.php). candy-vcr's
     *             pump chains themselves ride sugar-pty's
     *             PumpOptions::withRecorder, a different class, and
     *             sugar-testing's ProgramSimulator never carried the name.
     *             The delegating shim therefore stays for those in-tree
     *             callers and for external consumers that track dev-master;
     *             new code must call setRecorder().
     */
    public function withRecorder(?Recorder $recorder): self
    {
        $this->setRecorder($recorder);

        return $this;
    }

    /**
     * Forward a lifecycle event to the attached logger, if any.
     *
     * The logger contract is duck-typed PSR-3 (an object exposing
     * info()/error()/warning()...); anything without the method is
     * silently skipped so a partial logger cannot crash the loop.
     */
    private function log(string $level, string $message): void
    {
        if ($this->logger !== null && \method_exists($this->logger, $level)) {
            $this->logger->{$level}($message);
        }
    }

    /**
     * Attach a logger to receive program lifecycle events.
     * Returns a cloned program with the logger stored.
     *
     * sc-35 (sugar-core-037/DX-04): the CLONE is the point — a discarded
     * return is a silent no-op on the instance you threw away, and once
     * run() is live the loop keeps reading the fields of the instance it
     * was started on, so this builder must be applied BEFORE run(). The
     * three mutator shapes that coexist here (void setRecorder, deprecated
     * self-returning shim withRecorder, clone-and-return builders like
     * this one) are deliberate: the recorder is a live identity sink that
     * cannot fork (its rationale sits at {@see setRecorder()}), while the
     * logger and handler are pure configuration slots. Program is a
     * runtime, not a value object; nothing here is a fluent chain to
     * carry across a running loop.
     *
     * @param object $logger Object with PSR-3 style log methods (info, error, warning, etc.)
     */
    public function withLogger(object $logger): self
    {
        $clone = clone $this;
        $clone->logger = $logger;
        return $clone;
    }

    /**
     * Override the exception handler that receives any uncaught throwable
     * arising from user code during the loop: model init()/update()/view(),
     * the filter, every subscription/TickRequest produce closure, every
     * Cmd/Sequence callback, signal arms, and rejected AsyncCmd promises.
     * The default re-throws, so nothing is absorbed unless a program opts
     * in with a handler that returns.
     *
     * The second argument is true for a rejected AsyncCmd promise only. That
     * failure has already reached the model as an ExceptionMsg, and a rethrow
     * from there is swallowed, so a handler that ends the program after
     * repeated failures should leave it out of its count and stop the program
     * with {@see kill()} rather than rely on its rethrow.
     *
     * The third argument is the message whose update() threw, which the model
     * therefore never took in, and null for a failure anywhere else. A handler
     * that declares fewer parameters keeps working.
     *
     * @param \Closure(\Throwable, bool, ?Msg): void $handler
     */
    public function withExceptionHandler(\Closure $handler): self
    {
        $next = clone $this;
        $next->exceptionHandler = $handler;
        return $next;
    }

    /**
     * Install a per-frame diff hook. After every frame the renderer paints,
     * the hook receives the body the previous frame painted (`null` before
     * the first paint, and after a reset such as forceRepaint()) and the body
     * this frame painted. Both are the bodies after image markers are
     * resolved, so the hook sees what the text renderer diffed. Equal bodies
     * mean the text grid did not change; the cursor and the image layer are
     * not part of the body, so they can change the screen while the bodies
     * stay equal. The hook is not called in headless mode
     * (`ProgramOptions::withoutRenderer`). A throw from the hook goes to the
     * exception handler, like any other user-code seat.
     *
     * Apps use it to learn which lines changed without rebuilding the grid
     * themselves; it is a read-only observer and must not write to the
     * terminal.
     *
     * @param \Closure(?string $previous, string $current): void $hook
     */
    public function withFrameDiffHook(\Closure $hook): self
    {
        $next = clone $this;
        $next->frameDiffHook = $hook;
        return $next;
    }

    /**
     * Return the duration in seconds of the last rendered frame: the view()
     * call plus the paint. It is 0.0 before the first frame. A frame that
     * outlasts the frame interval pushes the next one back by
     * {@see FRAME_BACKOFF_FACTOR} times this duration, up to
     * {@see FRAME_BACKOFF_CAP_SECONDS} for a lone slow frame, so a slow view
     * leaves the loop time for input and queued messages between paints.
     */
    public function lastFrameDuration(): float
    {
        return $this->lastFrameDuration;
    }

    /**
     * Return how late, in seconds, the last frame timer fired after the time
     * it was armed for. Other work holding the event loop (a long update(),
     * a blocking callback, a burst of queued messages) shows up here, so
     * together with {@see lastFrameDuration()} it tells a slow view apart
     * from a busy loop. It is 0.0 before the first timed frame, and it is
     * only measured when a frame timer fires, so an idle program keeps the
     * last value. Never negative: a timer that fires early counts as on time.
     */
    public function lastLoopLag(): float
    {
        return $this->lastLoopLag;
    }

    /**
     * Return the duration in seconds of the last frame's view() call, the
     * part of {@see lastFrameDuration()} the model spent building the frame;
     * the rest went to painting it. 0.0 before the first frame, and for a
     * frame whose view() the revision memo skipped. Like the frame's
     * duration it is published when the frame ends, so a view() reading it
     * sees the frame before its own.
     */
    public function lastViewDuration(): float
    {
        return $this->lastViewDuration;
    }

    /**
     * Return how many frames this program has finished rendering. It moves
     * when {@see lastFrameDuration()} and the other frame figures do, so a
     * reader polling them can tell a new frame's figures from a second look
     * at the last one's.
     */
    public function renderedFrames(): int
    {
        return $this->renderedFrames;
    }

    /**
     * Return the slowest piece of work the loop ran between the two frame
     * timers before the last one fired: a model update() (`kind` `update`,
     * `label` the message's short class name) or a Cmd (`kind` `command`,
     * `label` what {@see Cmd::labelOf()} calls it, or empty).
     * With {@see lastLoopLag()} it names what held the loop when the frame
     * timer fired late; null when nothing ran in between.
     *
     * @return array{kind: string, label: string, seconds: float}|null
     */
    public function lastBlockingWork(): ?array
    {
        return $this->frameWork;
    }

    /**
     * Keep $seconds of $kind work as the slowest since the last frame timer
     * when it is. The label is worked out only then: naming a closure costs
     * a reflection, which the common fast callback never pays.
     *
     * @param \Closure(): string $label
     */
    private function noteWork(string $kind, \Closure $label, float $seconds): void
    {
        if ($this->slowestWork !== null && $this->slowestWork['seconds'] >= $seconds) {
            return;
        }
        $this->slowestWork = ['kind' => $kind, 'label' => $label(), 'seconds' => $seconds];
    }

    private static function shortName(string $class): string
    {
        $at = strrpos($class, '\\');

        return $at === false ? $class : substr($class, $at + 1);
    }

    /**
     * Force a full repaint on the next update cycle: reset the
     * renderer's diff state and drop the frame caches WITHOUT writing
     * any extra bytes, so the next frame re-emits the whole body even
     * though it is identical to the last one the runtime remembers.
     *
     * sc-35 (sugar-core-037/DX-05): this is the reachable half of the
     * {@see Cmd::raw()} contract — a caller that clobbers the painted
     * region with raw escape bytes restores diff correctness with
     * `$program->forceRepaint()` instead of the old un-actionable
     * instruction to "call Renderer::reset()" (no public path reached
     * the private renderer). Semantics match the PrintMsg dispatch arm
     * minus its newline write: reset + caches + dirty, applied when the
     * next update cycle renders. Safe on a stopped program — it merely
     * clears state that the next run() rebuilds anyway.
     */
    public function forceRepaint(): void
    {
        $this->renderer->reset();
        $this->lastRenderedBody = null;
        $this->lastImageSignature = '';
        $this->lastImageRows = [];
        $this->markDirty();
    }

    /**
     * Return the current model.
     *
     * Exposed for use by test utilities (e.g. ProgramSimulator) that need
     * to inspect or manipulate the model without using Reflection.
     */
    public function model(): Model
    {
        return $this->model;
    }

    /**
     * @deprecated since the bare-accessor naming sweep — use {@see model()}.
     *             Nothing in the monorepo calls this name any more
     *             (sugar-testing's ProgramSimulator moved to model(), and its
     *             DeprecatedCoreApiUsageTest keeps it there). The delegating
     *             alias stays for external consumers that track dev-master
     *             and may still call it; do not remove it.
     */
    public function getModel(): Model
    {
        return $this->model();
    }

    /**
     * Run the program loop until a QuitMsg is dispatched (or the loop is
     * stopped externally). Returns the final Model.
     *
     * ## Timer accuracy on a libuv-backed loop
     *
     * Where ext-uv is installed, `Loop::get()` autodetects and returns
     * `ExtUvLoop`. libuv does not read the OS clock when you arm a timer: it
     * computes the deadline against the loop's CACHED clock (`loop->time`).
     * That cache is refreshed once per loop iteration — the moment the poll
     * syscall returns, before any callback is dispatched. (`UV::RUN_DEFAULT`
     * additionally refreshes at the top of the pass, but `ExtUvLoop::run()`
     * only ever drives `RUN_ONCE` / `RUN_NOWAIT`, which do not.) **A timer's
     * error is the wall time between the last refresh and the arm.** Armed
     * from inside a callback, that is however long this iteration has already
     * spent in callbacks; armed while the loop is idle between `run()` bursts,
     * it is the idle time.
     *
     * So the rule is: keep callbacks short, and never arm a timer after a long
     * stretch of blocking work inside one. Note what the rule is NOT — it is
     * not "stay inside `uv_run()`". One `$loop->run()` is not one `uv_run()`:
     * `ExtUvLoop::run()` is itself a PHP `while` loop of short `uv_run()`
     * calls (`RUN_ONCE` / `RUN_NOWAIT`), and every one of them refreshes the
     * clock when its poll returns. Burst-running the loop is a hazard only
     * because of the idle *between* the bursts, which is a consequence of the
     * rule above rather than the mechanism behind it.
     *
     * Measured here (ext-uv 0.3.0, PHP 8.3), arming a 5s timer after N seconds
     * of synchronous work at five different sites. **This table is the single
     * canonical copy** — sugar-testing's `LoopPin` and its README point at it
     * rather than restating it, because the last time it was duplicated a wrong
     * row had to be wrong in three places at once:
     *
     *   arming site                            N=0      N=3      N=6
     *   inside a read-stream/timer callback    5.025s   2.010s   0.000s
     *   idle between two run() bursts          5.025s   2.009s   0.000s
     *   inside a futureTick, loop already run  5.024s   2.010s   0.000s
     *   before the loop's first run(), armed
     *     timer is the earliest deadline in
     *     the loop — the degenerate case       5.025s   5.025s   5.026s
     *   before the loop's first run(), with
     *     ANY other handle due sooner — what
     *     a real Program always looks like     4.999s   1.999s   0.016s
     *
     * {@see \React\EventLoop\StreamSelectLoop} is immune, though not for the
     * reason usually given: it caches a clock too (`Timers::$time`, from
     * `hrtime(true) * 1e-9`). What makes it safe is that `Timers::add()` calls
     * `Timers::updateTime()` at ARM time. The same probe returns 5.000s at
     * every N and every site.
     *
     * ## Which paths through this class are safe, and why
     *
     * **Safe: blocking inside `update()`.** Every Cmd this runtime executes is
     * deferred through `futureTick()` (see `scheduleCmd()`), and ExtUvLoop
     * drains that queue between `uv_run()` passes — a boundary that refreshes
     * the clock. So work in `update()` cannot poison the timer that the Cmd it
     * returns goes on to arm. Measured through this method: a `KeyMsg` whose
     * `update()` blocks N seconds and returns `Cmd::tick(5.0, …)` fires at
     * 5.001s / 5.001s / 5.000s for N = 0 / 3 / 6.
     *
     * **Exposed, despite appearances: timers armed before the loop's first
     * `run()`.** It is tempting to read the fourth row above as "pre-run arms
     * are immune". They are not, and the reason they sometimes look it is not
     * the reason usually given. A never-run loop DOES have a baseline:
     * `uv_loop_new()` sets `loop->time` and nothing moves it until an iteration
     * runs, so `uv_now()` on the loop's own handle shows the cache stale by the
     * FULL pre-run idle (6.001s after a 6s idle) at the instant of the arm —
     * exactly as in every other row. The deadline really is computed against a
     * stale clock, and it really is already in the past.
     *
     * What rescues the degenerate case is an arithmetic cancellation, not an
     * absent baseline. Under `RUN_ONCE` libuv sizes the poll BEFORE refreshing
     * the clock, so `uv__next_timeout()` subtracts the same stale value the
     * deadline was built from; the two errors cancel exactly and the poll
     * blocks for the full delay, measured from the arm. That cancellation
     * survives only while the armed timer is the earliest deadline in the loop
     * and nothing else ends that first poll. Add a handle that wakes sooner — a
     * periodic render tick, an earlier one-shot timer, a stream with bytes
     * already waiting — and the poll returns early, the post-poll
     * `uv__update_time()` reveals the true clock, and the overdue timer fires at
     * once, early by the whole pre-run idle like every other row.
     *
     * A real `Program` carries such handles: the stdin read watcher, the
     * one-shot render timer whenever a frame is due ({@see markDirty()}), and
     * the periodic signal pump where one is armed ({@see armSignalPump()}).
     * There is no standing framerate tick any more. Measured through this
     * method while it still had one, a bail-out timer armed
     * on a fresh loop before that loop is handed to `Program::run()` fires at
     * 5.001s / 1.999s / 0.022s for a 5s arm after N = 0 / 3 / 6 seconds of idle
     * — dead linear in `delay - idle`. So a test harness must not treat a
     * pre-run arm as a safe place to put a safety net; that is precisely the
     * flake these notes exist to prevent. For contrast, `uv_run(RUN_DEFAULT)`
     * does refresh up front and so exposes the staleness with no other handle
     * at all: the same 5s timer on a never-run raw libuv loop fires 2.010s
     * after arming at N = 3.
     *
     * The rule the fourth row really encodes is therefore about the handles
     * present at RUN time, not about the moment of the arm.
     *
     * **Exposed: blocking inside a Cmd that then arms.** `Cmd::tick()` returns
     * a `TickRequest`, and `dispatch()` arms it in the same futureTick drain
     * the Cmd ran in, so it loses whatever the Cmd blocked for: measured
     * 5.001s / 2.000s / 0.012s for N = 0 / 3 / 6.
     *
     * **Exposed: the timers this class arms synchronously inside a
     * callback.** The lone-ESC settling timer in `scheduleEscapeFlush()`, the
     * stale-paste timer in `schedulePasteIdleFlush()`, and the subscription
     * timers `startSubscription()` arms from the
     * `reconcileWantedSubscriptions()` call at the end of `dispatch()`. A model
     * that blocks for seconds inside `update()` shortens all of them. This is inherent
     * to libuv, not a bug sugar-core can fix from here; the cure is the general
     * rule — do not block in a callback.
     *
     * ## Consequence for test suites
     *
     * A PHPUnit process is the burst-and-idle shape by construction: seconds of
     * ordinary synchronous test code between short `run()` calls. A safety
     * timer armed to bound a wait is therefore already overdue and fires on the
     * first tick — the safety net fires instead of the work, and the test fails
     * having consumed no wall time. It presents as an unattributable flake.
     * Nothing needs to change in `src/`: a suite should pin a clock-fresh loop
     * instead of inheriting the autodetected one. sugar-testing ships
     * `SugarCraft\Testing\LoopPin::pinStableClock()` for a one-line
     * `tests/bootstrap.php` — named in prose rather than linked, since
     * sugar-core cannot depend on sugar-testing.
     */
    public function run(): Model
    {
        $this->log('info', 'program starting');
        $this->running = true;
        // A re-run must not carry the previous run's stop reason into
        // stopSignal(): reset before anything in this run can record one.
        $this->stopSignal = null;
        // sc-33 (ASYNC-RC-14): same discipline for the render DIFF cache.
        // A re-run deliberately keeps model and subscription-reconciliation
        // state, but lastRenderedBody across lives made the first frame of
        // run #2 diff against the CLOSED screen — a stale tail instead of a
        // fresh paint. Reset at the same door as stopSignal.
        $this->lastRenderedBody = null;
        // Bind the drain hook to the instance that is running. The writer is
        // shared with every clone (withExceptionHandler()/withLogger()), so a
        // hook captured in the constructor would drain into the original and
        // leave this instance's held frame and overflow flag stranded.
        $this->writer->onDrain(function (): void {
            $this->onOutputDrained();
        });
        $this->setupTerminal();
        $this->installSignalHandlers();

        // rv-tui-1 (crush-review-1014): every step below can raise — a model
        // whose update() throws on the pre-loop dispatches, a Cmd that blows
        // up, or any Throwable escaping a loop callback through loop->run().
        // Without this finally the process died with alt-screen still entered,
        // the cursor hidden and mouse/focus/paste capture left ON: the crash
        // stranded the user in a broken terminal instead of merely losing the
        // frame. The teardown calls moved here are byte-identical to the old
        // straight-line tail; teardownTerminal() is idempotent ($terminalAttached)
        // and releaseRuntime() clears the state it walks, so the normal return,
        // the early-quit return and the throw path share this single exit.
        $inputWatched = false;
        // M-14: the two `return $this->model;` sites below flip this before
        // the finally runs; a still-false flag means a Throwable is unwinding
        // past us — the one exit where the consumer's post-run pop line (and
        // the shutdown hook, whose latch this finally lowers) can never fire,
        // so teardown owes the kitty pairing pop.
        $normalReturn = false;
        try {
            // Inside the try so the finally detaches the writer even if a step below throws.
            $this->writer->attach($this->loop);
            // Initial size + env + colour-profile + init Cmd. Each
            // honours the matching ProgramOptions override when set —
            // unset falls back to the live tty / getenv() / detectTerminal(), so a
            // dumb TERM reaches the startup message as NoTty, not Ascii.
            $size = $this->options->windowSize ?? $this->tty->size();
            $this->dispatch(new WindowSizeMsg($size['cols'], $size['rows']));
            $this->dispatch(new EnvMsg($this->options->environment ?? $this->collectEnv()));
            $this->dispatch(new ColorProfileMsg($this->options->colorProfile ?? ColorProfile::detectTerminal()));

            try {
                $initCmd = $this->activeModel()->init();
            } catch (\Throwable $t) {
                $this->routeThrowable($t);
                $initCmd = null; // handler absorbed: boot without the init cmd
            }
            if ($initCmd !== null) {
                $this->scheduleCmd($initCmd);
            }

            // Drain any messages queued via send() before run().
            $this->drainPending();

            // Initial subscription reconciliation — start whatever the model wants.
            $this->reconcileWantedSubscriptions();

            // Pending dispatch may have already requested quit. Skip the loop.
            if (!$this->running) {
                $normalReturn = true;
                return $this->model;
            }

            // Stream watcher, or on a Windows console a record poll: a
            // console handle is signaled by focus and buffer-size records as
            // well as keys, so select() calls it readable and the fread()
            // that follows parks the whole loop (timers, frames, streamed
            // output) until the next real keystroke, while a resize is never
            // reported at all (no SIGWINCH). Measured on Windows 11.
            $this->consoleInput = $this->windowsConsoleInput();
            if ($this->consoleInput !== null) {
                $this->consoleSize = $size;
                $this->consolePolls = 0;
                $this->consolePoll = $this->loop->addPeriodicTimer(self::CONSOLE_POLL_SECONDS, function (): void {
                    $this->pollConsole();
                });
            } else {
                // The '@' is an admission, not decoration: on a Windows
                // pipe — redirected stdin, the one case that reaches this
                // branch there — stream_set_blocking() answers false and
                // the pipe stays blocking, and select() reports such a
                // pipe readable before it holds a byte, so the readInput()
                // fread() parks the loop until the feeder writes (measured;
                // Util\Proc\WindowsPipes carries the numbers). A POSIX
                // loop — either backend — watches this pipe for real.
                // All four watch legs are stated in the README's "Terminal
                // and platform capabilities".
                @stream_set_blocking($this->input, false);
                $this->loop->addReadStream($this->input, function ($stream): void {
                    $this->readInput($stream);
                });
                $inputWatched = true;
            }

            // Render scheduling. There is no 60 Hz poll: markDirty() arms a
            // one-shot timer, capped at one frame interval after the last frame,
            // so an idle program wakes for input and timers only (rank 16).
            // The periodic signal pump is the fallback for environments where
            // async signal delivery is unavailable, and only while a signal arm
            // actually needs it (see armSignalPump()).
            $this->signalPumpLive = true;
            $this->armSignalPump();
            $this->renderLive = true;

            // Paint the initial frame synchronously, before the loop starts, so the
            // first view is on screen immediately rather than one render-tick later.
            // This also makes startup deterministic: a program that quits almost
            // immediately (a fast init Cmd, or a short test timer) still emits its
            // first frame instead of racing the first periodic tick — previously a
            // too-early quit on a slow host could write only the setup/teardown
            // terminal escapes and no frame at all. ($this->running is guaranteed
            // true here — the early-return guard above already handled a quit during
            // the initial dispatches.)
            if ($this->dirty) {
                $this->renderFrame();
                $this->dirty = false;
            }

            // One run() for the life of the program. Not because the process must
            // stay inside uv_run() — ExtUvLoop::run() is itself a loop of short
            // uv_run() calls — but because the alternative shape, repeated
            // run()/stop() bursts, puts long synchronous stretches between the
            // clock refreshes libuv does per iteration, and every timer armed in
            // one of those gaps fires early by the gap. See the timer-accuracy
            // notes on this method.
            //
            // A stop requested DURING the initial frame above (a signal arm
            // fired while the first view() ran) is already recorded in
            // $running; loop->stop() before loop->run() is lost, so without
            // this guard the run would block until something else stopped it.
            if ($this->running) {
                $this->loop->run();
            }

            $normalReturn = true;
            return $this->model;
        } finally {
            $this->signalPumpLive = false;
            $this->cancelSignalPump();
            $this->cancelRenderTimer();
            if ($inputWatched) {
                $this->loop->removeReadStream($this->input);
            }
            if ($this->consolePoll !== null) {
                $this->loop->cancelTimer($this->consolePoll);
                $this->consolePoll = null;
            }
            $this->consoleInput = null;
            $this->releaseRuntime();
            $this->teardownTerminal(popKittyKeyboard: !$normalReturn);
            // The teardown bytes are the last thing this run puts on the wire, so
            // they must reach the terminal before the writer goes back to blocking
            // mode. The flush is bounded by the write deadline.
            $this->writer->detach(Writer::WRITE_WAIT_DEADLINE);
            $this->recorder?->close();
        }
    }

    /**
     * Mark the view dirty and make sure a frame is due. Called from every site
     * that changes what the screen should show. Arms a single one-shot timer,
     * never a poll, so a burst of changes inside one frame interval costs one
     * wakeup.
     */
    private function markDirty(): void
    {
        $this->dirty = true;
        if ($this->renderLive && $this->renderTimer === null) {
            $this->armRender();
        }
    }

    private function armRender(): void
    {
        $delay = $this->nextFrameDelay();
        $this->renderDueAt = hrtime(true) + (int) ($delay * 1e9);
        $this->renderTimer = $this->loop->addTimer($delay, function (): void {
            $this->renderTimer = null;
            $this->lastLoopLag = max(0.0, (hrtime(true) - $this->renderDueAt) / 1e9);
            $this->frameWork = $this->slowestWork;
            $this->slowestWork = null;
            $this->onRenderDue();
        });
    }

    /**
     * Seconds from now until the next frame may paint. Two floors, both
     * measured from the end of the last frame:
     *
     * - the framerate cap, `1/framerate - lastFrameDuration`, which puts the
     *   next frame one interval after the last one STARTED, so a view faster
     *   than the interval keeps exactly the cadence it always had;
     * - the backoff, `FRAME_BACKOFF_FACTOR * lastFrameDuration` up to
     *   {@see FRAME_BACKOFF_CAP_SECONDS} for a lone slow frame, so a frame
     *   slower than the interval is followed by loop time of its own. Without
     *   it a 3 s view painted back to back: each loop iteration handled one
     *   queued Msg and then repainted, and input and event backlogs grew
     *   faster than they drained. While frames keep outlasting the cap
     *   ({@see sustainedSlowFrame()}) the cap releases and the backoff stays
     *   proportional — capping a slow run would only thin it to a trickle.
     */
    private function nextFrameDelay(): float
    {
        $interval = 1.0 / max(1.0, $this->options->framerate);
        $backoff = self::FRAME_BACKOFF_FACTOR * $this->lastFrameDuration;
        if (!$this->sustainedSlowFrame()) {
            $backoff = min($backoff, self::FRAME_BACKOFF_CAP_SECONDS);
        }
        $wait = max($interval - $this->lastFrameDuration, $backoff);
        $sinceLastFrame = (hrtime(true) - $this->lastRenderAt) / 1e9;
        return max(0.0, $wait - $sinceLastFrame);
    }

    /**
     * True while two finished frames in a row each outlasted the cap
     * ({@see FRAME_BACKOFF_CAP_SECONDS}) — the view itself is slow, not just
     * the one spike. A lone slow frame is what the cap answers: waiting as
     * long again only doubles that one freeze. When slowness sustains, the
     * cap must let the backoff stay proportional or the loop never gets a
     * fair share between paints.
     *
     * The line is the cap, not the frame interval: a frame between the
     * interval and the cap is already fully backed off, so it says nothing
     * about the view being slow. Measured against the interval, an ordinary
     * 20–40 ms typing frame counted as "slow" and the width-change spike
     * right after a keystroke kept the full proportional freeze.
     */
    private function sustainedSlowFrame(): bool
    {
        return $this->lastFrameDuration > self::FRAME_BACKOFF_CAP_SECONDS
            && $this->previousFrameDuration > self::FRAME_BACKOFF_CAP_SECONDS;
    }

    /**
     * Frame timer fired. A saturated writer holds the frame: the dirty flag
     * stays set, and {@see onOutputDrained()} re-arms once the backlog clears.
     */
    private function onRenderDue(): void
    {
        if (!$this->dirty || $this->writer->isSaturated()) {
            return;
        }
        $this->renderFrame();
        $this->dirty = false;
    }

    private function onOutputDrained(): void
    {
        $this->outputOverflowReported = false;
        if ($this->dirty && $this->renderLive && $this->renderTimer === null) {
            $this->armRender();
        }
    }

    /**
     * Arm the fallback signal pump when pcntl signals need polling: no async
     * delivery, pcntl_signal_dispatch() available, and at least one program
     * handler or signal subscription installed. An idle program with signal
     * handling off (withoutSignalHandler / catchInterrupts false) therefore
     * never wakes at the framerate. Idempotent; a signal arm installed while
     * run() is live calls this again.
     *
     * When the host enabled async delivery before run() (pcntl_async_signals()
     * already true, asyncSignals false), handlers fire at the next safe VM
     * point and nothing is left pending, so a framerate pump would only wake
     * the loop for empty dispatches. The host still owns that switch and may
     * turn it off mid-run, which would strand every later signal with nothing
     * calling pcntl_signal_dispatch(). So a slow watch
     * ({@see ASYNC_SIGNAL_WATCH_SECONDS}) stands in: once it sees async
     * delivery off, it dispatches whatever is pending and swaps itself for
     * the framerate pump.
     */
    private function armSignalPump(): void
    {
        if (!$this->signalPumpLive
            || $this->signalPump !== null
            || $this->asyncSignals
            || !function_exists('pcntl_signal_dispatch')
            || ($this->prevProgramSignalHandlers === [] && $this->signalSubscriptions === [])
        ) {
            return;
        }
        $interval = 1.0 / max(1.0, $this->options->framerate);
        if (function_exists('pcntl_async_signals') && pcntl_async_signals()) {
            $this->signalPump = $this->loop->addPeriodicTimer(
                max($interval, self::ASYNC_SIGNAL_WATCH_SECONDS),
                function (): void {
                    if (pcntl_async_signals()) {
                        return;
                    }
                    $this->cancelSignalPump();
                    pcntl_signal_dispatch();
                    $this->armSignalPump();
                },
            );
            return;
        }
        $this->signalPump = $this->loop->addPeriodicTimer($interval, function (): void {
            pcntl_signal_dispatch();
        });
    }

    private function cancelSignalPump(): void
    {
        if ($this->signalPump !== null) {
            $this->loop->cancelTimer($this->signalPump);
            $this->signalPump = null;
        }
    }

    private function cancelRenderTimer(): void
    {
        $this->renderLive = false;
        if ($this->renderTimer !== null) {
            $this->loop->cancelTimer($this->renderTimer);
            $this->renderTimer = null;
        }
    }

    /**
     * Hand the output back to blocking mode before the terminal changes hands:
     * a child process, a suspend or an external release. O_NONBLOCK lives on
     * the shared open file description, so a child or the shell would inherit
     * it. Queued bytes go out first.
     *
     * This is the one deliberate exception to the Writer's "never blocks the
     * loop" contract: the flush waits synchronously for up to
     * Writer::WRITE_WAIT_DEADLINE when the terminal has stopped reading. The
     * child, the suspend or the release cannot take the terminal while those
     * bytes are still queued, so deferring the handover to onDrain would only
     * move the same wait past a point where the terminal is already in use.
     */
    private function detachOutput(): void
    {
        $this->writer->detach(Writer::WRITE_WAIT_DEADLINE);
    }

    /** Return the output to queued mode once the terminal is ours again. */
    private function attachOutput(): void
    {
        if ($this->renderLive) {
            $this->writer->attach($this->loop);
        }
    }

    /**
     * Queue a Msg for dispatch. If the loop is running it is delivered on the
     * next tick; otherwise it is buffered until run() drains pending messages.
     */
    public function send(Msg $msg): void
    {
        if (!$this->running) {
            $this->pending[] = $msg;
            return;
        }
        $this->deferTick(function () use ($msg): void {
            $this->dispatch($msg);
        });
    }

    /**
     * Cooperative shutdown — enqueues a {@see QuitMsg}. The next
     * `update()` cycle observes it; the model can react to QuitMsg
     * before the runtime tears down. Pair with {@see kill()} when
     * you need an immediate hard-stop with no model interaction.
     */
    public function quit(): void
    {
        $this->send(new QuitMsg());
    }

    /**
     * Hard-stop the program. Unlike {@see quit()} (which routes through
     * the message queue and lets the model react to {@see QuitMsg} on
     * its next update tick), {@see kill()} stops the loop synchronously
     * without notifying the model.
     *
     * sc-35 (sugar-core-037/DX-07): the previous claim that kill()
     * "tears down the terminal, and returns" was false in ordering —
     * the body only flips the flag and stops the loop; the terminal
     * teardown happens as run()'s finally unwinds. A kill() called
     * outside an in-flight run() (signal handler, test harness)
     * therefore touches no terminal state at all.
     */
    public function kill(): void
    {
        if (!$this->running) {
            return;
        }
        $this->running = false;
        $this->loop->stop();
    }

    /**
     * Report whether the loop has stopped. The body never blocks — in
     * PHP {@see run()} is itself the blocking call, so there is nothing
     * left to wait on: this is a pure status query returning true once
     * the program is no longer running.
     * Mirrors charmbracelet/bubbletea.Program.Wait (status arm).
     *
     * sugar-core-023: the opening line used to claim it parked the
     * caller until the loop stopped; the body never did.
     */
    public function wait(): bool
    {
        return !$this->running;
    }

    /**
     * Which signal asked the most recent {@see run()} to stop, or null
     * when none did.
     *
     * The loop can stop for reasons the program itself asked for — a
     * {@see QuitMsg} (via {@see quit()}), a {@see kill()}, or a model that
     * raised InterruptMsg from its own keymap — and those are cooperative
     * exits a well-behaved bin still answers with its conventional 0.
     * The accessor returns an int only when an OS signal (SIGINT, SIGTERM,
     * SIGHUP) asked for the stop, which is when the shell convention
     * belongs on the wire: the bin exits 128+N — 130 after a delivered
     * SIGINT, 143 after a plain `kill`, 129 after the controlling terminal
     * closed — so scripts and supervisors read the run the same way they
     * read any signal-terminated child. The FIRST signal wins; later ones
     * arrive into a loop already winding down.
     */
    public function stopSignal(): ?int
    {
        return $this->stopSignal;
    }

    /**
     * Release the terminal back to a cooked / line-buffered state so
     * the caller can shell out to `$EDITOR`-style external commands
     * without fighting the renderer for raw-mode keys. Pair with
     * {@see restoreTerminal()} once the external command exits.
     */
    public function releaseTerminal(): void
    {
        $this->teardownTerminal();
        $this->detachOutput();
    }

    /**
     * Re-acquire the terminal after a {@see releaseTerminal()} call:
     * re-enter alt screen / raw mode / mouse / paste / focus modes
     * exactly as run() did at startup, then trigger a full repaint on
     * the next tick.
     */
    public function restoreTerminal(): void
    {
        $this->attachOutput();
        $this->setupTerminal();
        $this->renderer->reset();
        $this->lastRenderedBody = null;
        $this->lastImageSignature = '';
        $this->lastImageRows = [];
        $this->markDirty();
    }

    /**
     * Print a single line above the program region. Equivalent to
     * sending `Cmd::println($text)()` directly through the message
     * queue, but reachable as an instance method for callers that hold
     * a {@see Program} reference (matches bubbletea's
     * `Program.Println(...)`).
     */
    public function println(string ...$parts): void
    {
        $this->send(new PrintMsg(implode(' ', $parts)));
    }

    /**
     * Queue a PrintMsg with a formatted string.
     *
     * Mirrors the existing `Cmd::printf($format, ...$args)()` factory but
     * reachable as an instance method for callers that hold a Program
     * reference (matches bubbletea's `Program.Printf(...)`).
     */
    public function printf(string $format, mixed ...$args): void
    {
        $this->send(new PrintMsg(sprintf($format, ...$args)));
    }

    /**
     *
     * @return array<string,string>
     */
    private function collectEnv(): array
    {
        $env = getenv();
        // getenv() returns array<string,string>|false; the false case
        // only exists on PHP < 8.1 which this project doesn't support.
        /** @var array<string,string> */
        return $env;
    }

    /**
     * Enable bracketed paste mode at runtime.
     *
     * Writes Ansi::bracketedPasteOn() to the output and sets
     * $activeBracketedPaste to true. This is the host-direct seam; the
     * canonical routes are {@see ProgramOptions::$bracketedPaste} for
     * the program's lifetime and the View side channel for per-frame
     * state, and model code reaches the mode through
     * {@see Cmd::enableBracketedPaste()} so the write stays ordered
     * behind the message queue (sugar-core-051 pointer).
     *
     * sc-35 (sugar-core-037/DX-12): the old bool return was vestigial —
     * the write path has no failure limb to report, so it returned hard
     * true forever. Void is the honest contract; no caller ever branched
     * on it (monorepo census: zero consumers of the return).
     */
    public function enableBracketedPaste(): void
    {
        $this->writeOutput(Ansi::bracketedPasteOn());
        $this->activeBracketedPaste = true;
    }

    /**
     * Disable bracketed paste mode at runtime.
     *
     * Writes Ansi::bracketedPasteOff() to the output and sets
     * $activeBracketedPaste to false. Void per the sc-35 DX-12 note on
     * {@see enableBracketedPaste()} (mirror leg of the same pair).
     */
    public function disableBracketedPaste(): void
    {
        $this->writeOutput(Ansi::bracketedPasteOff());
        $this->activeBracketedPaste = false;
    }

    /**
     * Return the model that should receive update/view calls.
     * If the root model exposes screens(), route to the active screen.
     */
    private function activeModel(): Model
    {
        if ($this->model instanceof ScreenStackCapable) {
            $screens = $this->model->screens();
            if (!$screens->isEmpty()) {
                return $screens->current()->model;
            }
        }
        return $this->model;
    }

    /**
     * Where each ScreenStackCapable root class expects its stack to be
     * written back: 'method' (a withScreens() clone route), 'property'
     * (a public writable $screens), or 'none' (refused, loudly).
     *
     * @var array<class-string, string>
     */
    private static array $screenStackRoutes = [];

    /**
     * Store a pushed screen's next model in the owning root's stack.
     *
     * The immutable law holds everywhere except the write channel: a
     * root either rebuilds itself via withScreens() or exposes a public
     * writable $screens property (the shipped RootModelWithScreenStack
     * and every in-tree pattern do the latter). A root with neither
     * cannot persist child state — say so at the first keystroke instead
     * of silently discarding updates (lib-reviews-1102 C6 named the
     * silence as the defect).
     */
    private function persistScreenModel(ScreenStackCapable $root, Model $nextModel): void
    {
        $class = $root::class;
        $route = self::$screenStackRoutes[$class] ?? $this->resolveScreenStackRoute($class);
        $nextStack = $root->screens()->replaceCurrentModel($nextModel);
        if ($route === 'method' && \method_exists($root, 'withScreens')) {
            // WHY re-check the memo: resolveScreenStackRoute proved this
            // shape once and cached it; re-deriving it at the call site
            // keeps the type narrowing honest, and a root whose shape
            // changed under a stale memo falls through to the remedy
            // LogicException below instead of a fatal call.
            $candidate = $root->withScreens($nextStack);
            if ($candidate instanceof Model) {
                $this->model = $candidate;
            }
            return;
        }
        if ($route === 'property' && \property_exists($root, 'screens')) {
            // Same re-check discipline as the 'method' route above.
            /** @psalm-suppress MixedPropertyAssignment */
            $root->screens = $nextStack;
            return;
        }
        throw new \LogicException(Lang::t('program.screen_stack_root_unwritable', ['class' => $class]));
    }

    /**
     * @param class-string $class
     */
    private function resolveScreenStackRoute(string $class): string
    {
        if (method_exists($class, 'withScreens')) {
            return self::$screenStackRoutes[$class] = 'method';
        }
        if (property_exists($class, 'screens')) {
            $property = new \ReflectionProperty($class, 'screens');
            if ($property->isPublic() && !$property->isReadOnly()) {
                return self::$screenStackRoutes[$class] = 'property';
            }
        }
        return self::$screenStackRoutes[$class] = 'none';
    }

    /**
     * Route a throwable escaping a user-code seat to the configured
     * exception handler (sugar-core-003). Returns normally when the handler
     * absorbs the failure — every caller then continues from its documented
     * recovery point. The default handler re-throws, so by-default behaviour
     * is unchanged: the program dies loudly with its terminal state torn
     * down by run()'s finally.
     */
    private function routeThrowable(\Throwable $t, ?Msg $lost = null): void
    {
        ($this->exceptionHandler)($t, false, $lost);
    }

    /**
     * User-code seat: model update (sugar-core-003). Returns null when the
     * handler absorbed a throw — callers keep the previous model untouched.
     *
     * The command slot is the bare `Closure(): ?Msg` that the {@see Cmd}
     * factories build — Model::update's declared contract — not a Cmd
     * instance (Cmd is a factory class, never a value that crosses here).
     *
     * @return array{0: Model, 1: ?\Closure}|null
     */
    private function userUpdate(Model $model, Msg $msg): ?array
    {
        $start = hrtime(true);
        try {
            return $model->update($msg);
        } catch (\Throwable $t) {
            $this->routeThrowable($t, $msg);
            return null;
        } finally {
            $this->noteWork('update', static fn (): string => self::shortName($msg::class), (hrtime(true) - $start) / 1e9);
        }
    }

    /**
     * User-code seat: model view (sugar-core-003). Returns null when the
     * handler absorbed a throw — the frame is skipped, previous paint stays.
     *
     * @return string|View|null
     */
    private function userView(Model $model): string|View|null
    {
        $start = hrtime(true);
        try {
            return $model->view();
        } catch (\Throwable $t) {
            $this->routeThrowable($t);
            return null;
        } finally {
            $this->frameViewDuration = (hrtime(true) - $start) / 1e9;
        }
    }

    /**
     * View seat with the revision memo (P1-16). When the model is a
     * {@see RevisionCapable} whose revision equals the one the memoized
     * frame was rendered under (same model class), view() is skipped and the
     * memoized value is returned, so the frame pipeline repaints the same
     * bytes a fresh view() would. A null revision always calls view().
     *
     * @return string|View|null
     */
    private function renderedFrame(Model $model): string|View|null
    {
        $revision = null;
        if ($model instanceof RevisionCapable) {
            try {
                $revision = $model->revision();
            } catch (\Throwable $t) {
                $this->routeThrowable($t);
                return null;
            }
        }
        $class = $model::class;
        if ($revision !== null && $this->viewMemo !== null
            && $this->viewMemo['revision'] === $revision
            && $this->viewMemo['model'] === $class) {
            return $this->viewMemo['rendered'];
        }
        $rendered = $this->userView($model);
        $this->viewMemo = ($revision !== null && $rendered !== null)
            ? ['revision' => $revision, 'model' => $class, 'rendered' => $rendered]
            : null;
        return $rendered;
    }

    /**
     * User-code seat: a subscription/TickRequest produce closure
     * (sugar-core-003). Returns null when the handler absorbed a throw —
     * that tick/signal is skipped, the subscription stays armed.
     */
    private function userProduce(\Closure $produce): ?Msg
    {
        try {
            return $produce();
        } catch (\Throwable $t) {
            $this->routeThrowable($t);
            return null;
        }
    }

    /**
     * Handle $msg now, unless an update cycle is running: user code in
     * update() can settle a promise the program waits for, and its message
     * then arrives in the middle. Handled there, it would change the model
     * under the running update(), whose own result would be lost while its Cmd
     * still ran. So it waits until that cycle has ended, with the model
     * stored, the Cmd scheduled and the subscriptions reconciled.
     *
     * @param (\Closure(\Throwable): Msg)|null $onFailure the {@see AsyncCmd::$onFailure} of the command $msg is the
     *        result of, for when $msg has to wait and then cannot be handled ({@see handleOneThatWaited()})
     */
    private function dispatch(Msg $msg, ?\Closure $onFailure = null): void
    {
        if ($this->inUpdateCycle || $this->arrived !== []) {
            // Behind what came before it.
            $this->arrived[] = [$msg, $onFailure];
            if (!$this->inUpdateCycle && !$this->handlingArrived) {
                $this->handleArrived();
            }

            return;
        }

        $handled = false;
        try {
            $this->handle($msg);
            $handled = true;
        } finally {
            if (!$handled) {
                $this->deferArrived();
            } elseif ($this->arrived !== [] && !$this->handlingArrived) {
                $this->handleArrived();
            }
        }
    }

    /**
     * Handle the messages that arrived during an update cycle, oldest first.
     * Those that arrive meanwhile wait for the next tick, so that a model
     * whose every update() brings another message cannot starve the loop.
     * A program that was stopped by one of them handles no more.
     */
    private function handleArrived(): void
    {
        $wasRunning = $this->running;
        $this->handlingArrived = true;
        try {
            for ($count = count($this->arrived); $count > 0; $count--) {
                if ($wasRunning && !$this->running) {
                    $this->arrived = [];

                    return;
                }
                $this->handleOneThatWaited(...array_shift($this->arrived));
            }
        } finally {
            $this->handlingArrived = false;
            $this->deferArrived();
        }
    }

    /**
     * What $msg throws here is its own failure. The cycle it waited for is
     * over, and whoever ran that one, such as the promise of another command,
     * would take the throw for its own. So it is told as a failed command's
     * is: by $onFailure, or as an ExceptionMsg.
     *
     * @param (\Closure(\Throwable): Msg)|null $onFailure
     */
    private function handleOneThatWaited(Msg $msg, ?\Closure $onFailure): void
    {
        try {
            $this->handle($msg);
        } catch (\Throwable $t) {
            $this->log('error', 'a message that waited for an update failed: ' . $t->getMessage());
            try {
                $this->handle($onFailure === null ? new ExceptionMsg($t) : $onFailure($t));
            } catch (\Throwable $again) {
                // The model cannot take the news either. The exception handler
                // was given both throws; telling of this one too would not end.
                $this->log('error', 'and so did the message that tells of it: ' . $again->getMessage());
            }
        }
    }

    /** Leave what has arrived to the next tick. */
    private function deferArrived(): void
    {
        if ($this->arrived === []) {
            return;
        }
        $this->deferTick(function (): void {
            // An earlier message of this tick may have taken them along.
            if ($this->arrived !== [] && !$this->inUpdateCycle && !$this->handlingArrived) {
                $this->handleArrived();
            }
        });
    }

    private function handle(Msg $msg): void
    {
        // sugar-core-003: every seat in this class that invokes USER code
        // (model init/update/view, filter, produce closures, signal arms)
        // routes a throw through routeThrowable() so withExceptionHandler()
        // keeps the promise its docblock makes. The default handler
        // re-throws — unhandled user code still crashes loudly.
        if ($msg instanceof BatchMsg) {
            foreach ($msg->cmds as $cmd) {
                $this->scheduleCmd($cmd);
            }
            return;
        }
        if ($msg instanceof SequenceMsg) {
            $this->scheduleSequence($msg->cmds);
            return;
        }
        if ($msg instanceof TickRequest) {
            // A tick cancelled before it reached the loop never arms, so its
            // produce closure cannot run (see TickHandle).
            if ($msg->handle?->isCancelled()) {
                return;
            }
            $timer = $this->addOneShotTimer($msg->seconds, function () use ($msg): void {
                try {
                    $produced = ($msg->produce)();
                } catch (\Throwable $t) {
                    $this->routeThrowable($t);
                    return; // handler absorbed it: skip this produced message
                }
                if ($produced !== null) {
                    $this->dispatch($produced);
                }
            });
            $msg->handle?->attach(fn () => $this->cancelOneShotTimer($timer));
            return;
        }
        if ($msg instanceof WindowSizeRequest) {
            $size = $this->options->windowSize ?? $this->tty->size();
            $this->dispatch(new WindowSizeMsg($size['cols'], $size['rows']));
            return;
        }
        if ($msg instanceof EveryRequest) {
            // sugar-core-004: the producer joins the SHARED periodic chain
            // for its interval instead of arming another private timer.
            $this->addSharedPeriodic($msg->period, $msg->produce);
            return;
        }
        if ($msg instanceof RawMsg) {
            // Side-channel: write bytes verbatim, no re-render, no model
            // notification. Caller is responsible for cursor-area effects.
            // M-14: a whole-string kitty push/pop is the one side-channel
            // shape with terminal state the teardown must account for — it
            // arms and disarms the pop mirror, so an escaping Throwable still
            // gets the pairing pop (see teardownTerminal()). The mirror follows
            // only bytes that were queued: a dropped push or pop leaves the
            // terminal in its old state, and the mirror must still match it.
            $queued = $this->writeNonFrameOutput($msg->bytes);
            if ($queued && preg_match('/\A\x1b\[([><])(\d+)u\z/', $msg->bytes, $m)) {
                $this->kittyKeyboardPushed = $m[1] === '>';
            }
            return;
        }
        if ($msg instanceof PrintMsg) {
            // Print above the program region. The renderer's diff state
            // is now stale, so reset it so the next render() repaints
            // every visible row.
            $this->writeNonFrameOutput($msg->text . "\n");
            $this->renderer->reset();
            $this->lastRenderedBody = null;
            $this->lastImageSignature = '';
            $this->lastImageRows = [];
            $this->markDirty();
            return;
        }
        if ($msg instanceof ExecRequest) {
            $this->runExec($msg);
            return;
        }
        if ($msg instanceof SuspendMsg) {
            $this->suspendProgram();
            return;
        }
        if ($msg instanceof InterruptMsg) {
            $this->running = false;
            $this->loop->stop();
            return;
        }
        if ($msg instanceof QuitMsg) {
            // Record the quit marker, but keep the recorder open so
            // teardownTerminal()'s output bytes (alt-screen leave, mode
            // resets, etc.) make it into the cassette. run() closes the
            // recorder once the loop exits and teardown is complete —
            // crucial for replay parity, since a fresh Program emits
            // those same bytes on its way out.
            $this->recorder?->recordQuit();
            $this->log('info', 'quit requested');
            $this->running = false;
            $this->loop->stop();
            return;
        }
        if ($msg instanceof WindowSizeMsg) {
            // Recorded for both the startup dispatch and SIGWINCH-driven
            // updates; the model still receives the Msg via update() below.
            $this->recorder?->recordResize($msg->cols, $msg->rows);
            // A resize invalidates the line-diff baseline: the terminal has
            // reflowed (or dropped) the rows the renderer thinks it painted,
            // and on a shrink diffLines() erases the vanished rows with
            // cursorTo(row > height), which the terminal clamps onto the new
            // LAST row — wiping the row it just painted there. Repaint from
            // scratch instead, as Bubble Tea's renderer does on resize.
            // Inline mode is exempt: it already repaints its whole region
            // (cursorRestore + eraseToEnd) on every change, and a reset
            // there would re-save the cursor BELOW the previous frame and
            // paint a duplicate copy of the UI on every resize.
            if (!$this->options->inlineMode) {
                $this->renderer->reset();
                $this->lastRenderedBody = null;
                $this->lastImageSignature = '';
                $this->lastImageRows = [];
                $this->markDirty();
            }
        }
        if ($msg instanceof AsyncCmd) {
            // Generation guard (mirrors the deferTick law): a promise may settle
            // AFTER releaseRuntime() has torn this runtime down — the loop is
            // gone, the terminal is restored, and dispatching would write bytes
            // onto a recovered screen and mutate a model nobody renders again.
            // releaseRuntime() bumps runtimeGeneration FIRST, so capturing the
            // generation at arm-time and refusing to act on a mismatch makes
            // post-teardown settlement a silent no-op.
            $generation = $this->runtimeGeneration;
            $promise = $msg->timeoutSeconds === null
                ? $msg->promise
                : $this->boundPromise($msg->promise, $msg->timeoutSeconds);
            $promise->then(function (?Msg $resolvedMsg) use ($generation, $msg): void {
                if ($generation !== $this->runtimeGeneration) {
                    return;
                }
                if ($resolvedMsg !== null) {
                    $this->dispatch($resolvedMsg, $msg->onFailure);
                }
            })->otherwise(function (\Throwable $e) use ($generation, $msg): void {
                if ($generation !== $this->runtimeGeneration) {
                    // Same law on the reject path: no log line, no ExceptionMsg,
                    // and crucially no user exception handler after teardown.
                    return;
                }
                if ($msg->onFailure !== null) {
                    // A producer that scopes its own failures (TabScope) owns the
                    // rejection, timeouts included: its Msg replaces the raw
                    // ExceptionMsg, and the user handler is skipped as it is for
                    // every other scoped result.
                    $this->log('error', 'async command failed: ' . $e->getMessage());
                    $this->dispatch(($msg->onFailure)($e));
                    return;
                }
                // Surface the async failure as an ExceptionMsg (models can react /
                // quit) and run the user-configured exception handler.
                $this->log('error', 'async command failed: ' . $e->getMessage());
                $this->dispatch(new ExceptionMsg($e));
                // The handler may rethrow — the DEFAULT one does (fail-fast). But
                // we're inside a promise callback, so a rethrow can't crash the
                // program; it would only resurface as a noisy "Unhandled promise
                // rejection". The error is already surfaced above, so swallow the
                // rethrow here to keep that contract without the noise.
                try {
                    ($this->exceptionHandler)($e, true, null);
                } catch (\Throwable) {
                    // Swallowed: the error is already surfaced via the
                    // ExceptionMsg dispatch above, so this rethrow is noise —
                    // the promise-callback rationale there explains the
                    // safety-net contract.
                }
            });
            return;
        }
        if ($msg instanceof SubscriptionsMsg) {
            $this->reconcileSubscriptions($msg->subscriptions);
            return;
        }

        $this->inUpdateCycle = true;
        try {
            $this->updateCycle($msg);
        } finally {
            $this->inUpdateCycle = false;
        }
    }

    /**
     * One message through the model: filter, update(), the next model stored,
     * its Cmd scheduled, subscriptions and component hooks reconciled.
     */
    private function updateCycle(Msg $msg): void
    {
        // WithFilter pre-processor.
        if ($this->options->filter !== null) {
            try {
                $filtered = ($this->options->filter)($this->model, $msg);
            } catch (\Throwable $t) {
                $this->routeThrowable($t);
                $filtered = $msg; // handler absorbed it: route the original message
            }
            if ($filtered === null) {
                return;
            }
            $msg = $filtered;
        }

        // ScreenStack infrastructure messages are always routed to the
        // root model (which owns the ScreenStack), not to the active screen.
        if ($msg instanceof ScreenStackPushedMsg || $msg instanceof ScreenStackPoppedMsg) {
            if ($this->model instanceof ScreenStackCapable) {
                $updated = $this->userUpdate($this->model, $msg);
                if ($updated === null) {
                    return; // handler absorbed the update() throw: stack unchanged
                }
                [$nextModel, $cmd] = $updated;
                $this->model = $nextModel;
                // A push or pop swaps the active screen, which can be the same
                // class at the same revision. The memo keys on neither the
                // instance nor the stack position, so it must not survive the
                // transition or the new screen would paint the old screen's view.
                $this->viewMemo = null;
                $this->markDirty();
                if ($cmd !== null) {
                    $this->scheduleCmd($cmd);
                }
                // A push or pop moves the active model, so the subscriptions
                // of the new top (pushed screen, or the base on pop) must be
                // reconciled now, not on the next unrelated Msg.
                $this->reconcileWantedSubscriptions();
                return;
            }
            // sugar-core-034 (RUN-9): a stack message reaching a root that does
            // not own a stack used to vanish — the whole push/pop was a no-op
            // with no trace. Named refusal instead, on the ExceptionMsg
            // channel (never RawMsg: Program writes an input RawMsg verbatim
            // to the terminal, and the user's exception handler stays wired
            // for absorb-or-die policy, InputReader's bounded-overflow
            // refusal is the cited precedent).
            $this->dispatch(new ExceptionMsg(new TerminalException(Lang::t(
                'program.screen_stack_unsupported',
                ['root' => $this->model::class, 'msg' => $msg::class],
            ))));
            return;
        }

        $active = $this->activeModel();
        $updated = $this->userUpdate($active, $msg);
        if ($updated === null) {
            // handler absorbed the update() throw: previous model stays,
            // no dirty flag, no cmd — the next message drives the next cycle.
            return;
        }
        [$nextModel, $cmd] = $updated;
        if ($active === $this->model) {
            // Active model is the root model (not a nested screen), so
            // its update() returned the updated root model.
            $this->model = $nextModel;
        } elseif ($this->model instanceof ScreenStackCapable) {
            // A pushed screen produced its next model — persist it into
            // the root's stack. Before lib-reviews-1102 C6 this result
            // was dropped on the floor: routed, updated, thrown away.
            $this->persistScreenModel($this->model, $nextModel);
        }
        $this->markDirty();
        if ($cmd !== null) {
            $this->scheduleCmd($cmd);
        }

        // Reconcile subscriptions after every update cycle.
        $this->reconcileWantedSubscriptions();

        // Reconcile component lifecycle hooks after every update cycle.
        // Composite models accumulate mount/unmount Cmds during update();
        // drain them here so onMount/onUnmount side-effects fire promptly.
        if ($this->model instanceof Composite) {
            $this->drainCompositePendingCmds();
        }
    }

    /**
     * Run the supplied Cmds one at a time — wait for each Cmd's Msg
     * to be dispatched (and processed by update()) before starting
     * the next. The wait is sync-only: an async-resolving Cmd returns
     * an {@see AsyncCmd} whose dispatch merely arms the promise, so the
     * next element starts on the following tick while the promise is
     * still pending.
     *
     * sugar-core-041: the promise's eventually-resolved Msg can land
     * out of sequence.
     *
     * @param list<\Closure> $cmds
     */
    private function scheduleSequence(array $cmds): void
    {
        if ($cmds === []) {
            return;
        }
        $remaining = $cmds;
        // sc-18 (PERF-05): drain with a cursor instead of array_shift.
        // A sequence can only shrink from the front, and array_shift
        // re-indexed the whole tail on every step — O(n^2) for an
        // n-Cmd sequence, paid on the tick path.
        $cursor = 0;
        $runNext = null;
        $runNext = function () use (&$remaining, &$cursor, &$runNext): void {
            if ($cursor >= count($remaining)) {
                return;
            }
            $cmd = $remaining[$cursor++];
            try {
                $msg = $cmd();
            } catch (\Throwable $t) {
                $this->routeThrowable($t);
                $this->deferTick($runNext); // handler absorbed: continue the sequence
                return;
            }
            if ($msg !== null) {
                $this->dispatch($msg);
            }
            // Schedule the next one on a future tick so any update()
            // triggered by $msg has a chance to run first.
            $this->deferTick($runNext);
        };
        $this->deferTick($runNext);
    }

    /**
     * Resolve one entry of a {@see proc_open()} descriptor array.
     *
     * Preference order: the program's own handle, then the process-wide
     * constant, then a file spec the child process opens for itself. The
     * third step is what makes this a fallback rather than a restatement of
     * the problem — see the block comment in {@see runExec()} and the
     * closed-descriptor-0 family on {@see Util\TtyDetect}.
     *
     * Both stream arguments are typed as nullable because the caller passes
     * a literal null for the error stream (there is no per-program stderr
     * handle) and because `$this->input`/`$this->output` are documented as
     * possibly-dead handles; `is_resource(null)` is false, which is the
     * answer this method wants for every one of those cases.
     *
     * @param  resource|null                     $preferred
     * @param  resource|null                     $fallback
     * @param  array{0:string,1:string,2:string} $lastResort
     * @return resource|array{0:string,1:string,2:string}
     */
    private static function childDescriptor($preferred, $fallback, array $lastResort)
    {
        if (is_resource($preferred)) {
            return $preferred;
        }
        if (is_resource($fallback)) {
            return $fallback;
        }

        return $lastResort;
    }

    /**
     * Read two capture pipes concurrently until both reach EOF, honoring a
     * running byte cap and a wall-clock deadline.
     *
     * WHY NOT SEQUENTIALLY: each kernel pipe holds ~64 KiB. Reading stdout to
     * EOF first deadlocks the moment the child also overflows stderr — stdout
     * never sees EOF because the child is parked writing stderr, and stderr
     * is never drained because the parent is parked reading stdout (audit
     * 2026-09-30). Interleaving through stream_select keeps both buffers
     * moving regardless of how much either stream carries.
     *
     * sugar-core-002 consolidation (cap + deadline + interrupt retry in ONE
     * loop shape, not per-cause patches): the old shape treated a
     * `stream_select() === false` return — a signal-dispatch race, not a
     * dead pipe — as permission to stop waiting, and runExec then handed
     * the half-drained handles to an unconditional blocking `proc_close()`.
     * A grandchild holding the inherited pipe write ends froze the whole
     * TUI there with Ctrl-C dead. The loop now retries transient select
     * failures inside the deadline, and returns `timedOut` so the caller
     * can kill and bound-reap the child instead of freezing.
     *
     * sugar-core-011 (Windows leg): that interleaved wait is impossible
     * where stream_select() cannot watch the pipes, so the capture refuses
     * to degrade silently there — see {@see streamSelectUnsupported()} for
     * the platform fact and {@see blockingReadCapped()} for the loud
     * fallback. Given a `$running` probe on a real Windows runtime the leg
     * is not degraded at all: {@see WindowsPipes::drainUntilExit()} polls
     * both pipes through fstat-sized reads, interleaved and under the same
     * deadline and cap, so neither the stderr-overflow deadlock nor a
     * never-ending child can park the caller. Without a probe (or with the
     * `$onWindows` override off Windows, where fstat cannot size a pipe) the
     * blocking fallback stands.
     *
     * @param  resource|null $stdoutPipe
     * @param  resource|null $stderrPipe
     * @param  float         $deadlineSeconds wall ceiling for the whole wait
     * @param  int           $capBytes        running cap per captured stream
     * @param  bool|null     $onWindows       platform override (tests exercise
     *                                        the Windows leg on any OS)
     * @param  (\Closure(): bool)|null $running is the child still running;
     *                                        enables the polled Windows drain
     * @return array{0: string, 1: string, 2: bool} captured [stdout, stderr, timedOut]
     */
    private static function drainCapturedPipes(
        $stdoutPipe,
        $stderrPipe,
        float $deadlineSeconds = self::EXEC_WAIT_DEADLINE_SECONDS,
        int $capBytes = self::MAX_EXEC_CAPTURE_BYTES,
        ?bool $onWindows = null,
        ?\Closure $running = null,
    ): array {
        if (self::streamSelectUnsupported($stdoutPipe, $stderrPipe, $onWindows)) {
            if ($running !== null && WindowsPipes::runtimeNeedsIt()) {
                return self::pollCappedOnWindows($stdoutPipe, $stderrPipe, $running, $deadlineSeconds, $capBytes);
            }
            // Loud degradation, never empty-without-a-word (sugar-core-011):
            // the old Windows shape watched the very first select fail,
            // abandoned the drain with zero bytes, and the blocking
            // proc_close() handed the model an empty stdout as if the child
            // had produced none. Only while STDERR is still open: a host that
            // closed descriptor 2 turns fwrite() into a TypeError, and the
            // notice is never worth failing the exec over.
            if (\is_resource(STDERR)) {
                fwrite(STDERR, Lang::t('program.exec_select_unsupported') . "\n");
            }
            $stdout = self::blockingReadCapped($stdoutPipe, $capBytes);
            $stderr = self::blockingReadCapped($stderrPipe, $capBytes);
            return [$stdout, $stderr, false];
        }

        $stdout = '';
        $stderr = '';
        $stdoutTruncated = false;
        $stderrTruncated = false;
        $marker = self::truncationMarker($capBytes);

        /** @var array<int, resource> $open */
        $open = [];
        foreach ([$stdoutPipe, $stderrPipe] as $pipe) {
            if (is_resource($pipe)) {
                @stream_set_blocking($pipe, false);
                $open[(int) $pipe] = $pipe; // resource ids are unique among live streams
            }
        }

        $start = hrtime(true);
        $timedOut = false;
        while ($open !== []) {
            if ((hrtime(true) - $start) / 1e9 >= $deadlineSeconds) {
                $timedOut = true;
                break;
            }
            $read = $open;
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) === false) {
                // sugar-core-002: a transient select failure must not
                // abandon the drain — retry inside the deadline instead of
                // falling through to the blocking reap.
                usleep(2000);
                continue;
            }
            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);
                if ($chunk !== false && $chunk !== '') {
                    if ($stream === $stdoutPipe) {
                        if ($stdoutTruncated) {
                            continue; // over cap — keep draining, discard bytes
                        }
                        $room = $capBytes - strlen($stdout);
                        if (strlen($chunk) > $room) {
                            $stdout .= substr($chunk, 0, $room) . $marker;
                            $stdoutTruncated = true;
                        } else {
                            $stdout .= $chunk;
                        }
                    } else {
                        if ($stderrTruncated) {
                            continue;
                        }
                        $room = $capBytes - strlen($stderr);
                        if (strlen($chunk) > $room) {
                            $stderr .= substr($chunk, 0, $room) . $marker;
                            $stderrTruncated = true;
                        } else {
                            $stderr .= $chunk;
                        }
                    }
                    continue;
                }
                if (feof($stream)) {
                    unset($open[(int) $stream]);
                }
            }
        }

        // After a timeout the pipes stay open for the caller: they are how the
        // processes that still hold them are found.
        foreach ($timedOut ? [] : [$stdoutPipe, $stderrPipe] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        return [$stdout, $stderr, $timedOut];
    }

    /**
     * The Windows capture drain: both pipes polled through
     * {@see WindowsPipes::drainUntilExit()} until the child exits or the
     * deadline passes. Each buffer keeps one byte past the cap, which is how
     * a stream that overran is told apart from one that filled it exactly;
     * the overrun is cut to the cap and marked like the POSIX loop's.
     *
     * @param resource|null $stdoutPipe
     * @param resource|null $stderrPipe
     * @param \Closure(): bool $running
     * @return array{0: string, 1: string, 2: bool}
     */
    private static function pollCappedOnWindows($stdoutPipe, $stderrPipe, \Closure $running, float $deadlineSeconds, int $capBytes): array
    {
        $pipes = array_filter([1 => $stdoutPipe, 2 => $stderrPipe], is_resource(...));
        $drained = WindowsPipes::drainUntilExit($pipes, $running, microtime(true) + $deadlineSeconds, $capBytes + 1);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        $captured = [];
        foreach ([1, 2] as $slot) {
            $bytes = $drained['buffers'][$slot] ?? '';
            $captured[$slot] = strlen($bytes) > $capBytes
                ? substr($bytes, 0, $capBytes) . self::truncationMarker($capBytes)
                : $bytes;
        }

        return [$captured[1], $captured[2], $drained['timedOut']];
    }

    /**
     * ASCII truncation marker injected once per captured stream past the
     * byte cap. Data-stream text, deliberately NOT Lang::t(): it rides
     * inside captured child output (ExecMsg), where a localized string
     * would corrupt machine-parsed payloads. Documented in the README.
     */
    private static function truncationMarker(int $capBytes): string
    {
        return "\n...[capture truncated at {$capBytes} bytes]";
    }

    /**
     * Can stream_select() watch these capture pipes at all?
     *
     * Platform fact, not a runtime probe (php.net stream_select: on
     * Windows, select works only over socket streams — proc_open() pipes
     * are CRT handles and cannot join the read set). The runtime
     * "probe" IS the bug being cured: the old code let the first failed
     * select silently abandon the drain. Guarding on the platform keeps
     * the POSIX path identical and lets tests drive the Windows leg on
     * any OS through the $onWindows override.
     */
    private static function streamSelectUnsupported($stdoutPipe, $stderrPipe, ?bool $onWindows = null): bool
    {
        $onWindows ??= DIRECTORY_SEPARATOR === '\\';
        return $onWindows && (is_resource($stdoutPipe) || is_resource($stderrPipe));
    }

    /**
     * Read one capture stream to EOF with the running byte cap,
     * truncate-with-marker identical to the select loop (drain continues
     * past the cap so the child never parks on a full pipe while this
     * stream is being read). Blocking by design — the Windows fallback
     * leg where select is impossible; the wall deadline cannot preempt a
     * blocking CRT read, which is the documented Windows survivor caveat
     * in the README. stdout-before-stderr order: a child overflowing the
     * ~64 KiB unread stderr buffer while stdout is being read to EOF is
     * the deadlock the interleaved POSIX loop exists to avoid, stated
     * plainly rather than pretended away.
     *
     * @param resource|null $pipe
     */
    private static function blockingReadCapped($pipe, int $capBytes): string
    {
        if (!is_resource($pipe)) {
            return '';
        }
        $out       = '';
        $truncated = false;
        while (($chunk = fread($pipe, 65536)) !== false && $chunk !== '') {
            if ($truncated) {
                continue; // over cap — keep draining to EOF, discard bytes
            }
            $room = $capBytes - strlen($out);
            if (strlen($chunk) > $room) {
                $out .= substr($chunk, 0, $room) . self::truncationMarker($capBytes);
                $truncated = true;
            } else {
                $out .= $chunk;
            }
        }
        fclose($pipe);
        return $out;
    }

    /**
     * Name an exec command for a failure message without reproducing it
     * (sugar-core-038): program basename + argument count, length-capped.
     * The full command line can carry inline credentials, and these
     * messages travel into ExecMsg->error — logs, crash transcripts, the
     * screen a model paints from it — so the raw line must never be
     * interpolated.
     *
     * @param string|list<string> $command
     */
    private static function execFailureLabel(string|array $command): string
    {
        $argv = is_array($command)
            ? $command
            : (preg_split('/\s+/', trim($command), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $program = basename(str_replace('\\', '/', (string) ($argv[0] ?? '')));
        $args    = max(0, count($argv) - 1);
        $label   = match (true) {
            $program === '' => '<empty command>',
            $args === 0     => $program,
            default         => $program . ' (+' . $args . ' args)',
        };
        return strlen($label) > 80 ? substr($label, 0, 80) . '...' : $label;
    }

    /**
     * Run an exec child with the terminal handed over (sugar-core-007,
     * -010, -038).
     *
     * TRUST: an argv-list command never reaches a shell; a string command
     * line is run by proc_open through `/bin/sh -c`. The named entry
     * points record the provenance — {@see Cmd::execArgv()} is the arm for
     * anything carrying a token from outside, {@see Cmd::execShell()} is
     * for program-authored lines only.
     *
     * REDACTION: the proc_open_failed / exec_deadline_exceeded messages
     * name the child via {@see execFailureLabel()} only, never the full
     * line, so an inline credential cannot leak into logs or transcripts.
     *
     * ROUTING: the default ExecMsg dispatches unconditionally; a throwing
     * user $onComplete is surfaced as an ExceptionMsg and handed to
     * routeThrowable() (the TickRequest seat law in dispatch()) instead of
     * swallowing the result the model is owed.
     */
    private function runExec(ExecRequest $req): void
    {
        $this->teardownTerminal();
        // The child takes the terminal next: nothing queued may land after it starts.
        $this->detachOutput();
        $err = null;
        $exit = -1;
        $stdout = '';
        $stderr = '';

        try {
            // Use the program's configured input/output where possible.
            //
            // WHAT THIS COMMENT USED TO SAY: "only fall back to
            // STDIN/STDOUT/STDERR when those resources are gone (e.g. tests
            // that closed the streams). Mirrors upstream bubbletea PR #1680 —
            // avoid a panic when the program was started with a null/closed
            // input handle."
            //
            // WHAT IS TRUE NOW: falling back to the CONSTANTS is not a
            // fallback at all once the process has closed descriptor 0.
            // `defined('STDIN')` stays true after the handle is closed while
            // `is_resource()` goes false, and the constructor already seeds
            // `$this->input` from `$options->input ?? STDIN` — so for any
            // program built without an explicit input, BOTH arms of the old
            // ternary were the same dead handle, and the guard's fallback was
            // the very thing it was guarding against. MEASURED, PHP 8.3.6:
            // `proc_open()` with a closed resource in the descriptor array
            // throws `TypeError: proc_open(): supplied resource is not a valid
            // stream resource`, which the `@` below cannot suppress because it
            // is thrown rather than raised. The surrounding try/catch turns
            // that into `$err` plus exit -1, so the shape degrades by
            // exception — the opposite of the guard's stated intent.
            //
            // WHY THE GUARD STILL EARNS ITS PLACE: the upstream intent (never
            // fail merely because the input handle is gone) is right, and the
            // constants are still the correct SECOND choice — they are live in
            // every ordinary run. Only the last resort changed: a `/dev/null`
            // file spec, which `proc_open()` opens for itself and which
            // therefore cannot be closed out from under this call. See the
            // closed-descriptor-0 family on {@see Util\TtyDetect}.
            $nul      = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
            $childIn  = self::childDescriptor($this->input, STDIN, ['file', $nul, 'r']);
            $childOut = self::childDescriptor($this->output, STDOUT, ['file', $nul, 'w']);
            $childErr = self::childDescriptor(null, STDERR, ['file', $nul, 'w']);
            $descriptors = $req->captureOutput
                ? [0 => $childIn, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']]
                : [0 => $childIn, 1 => $childOut, 2 => $childErr];
            $cmd = is_array($req->command) ? $req->command : (string) $req->command;
            // Only a captured exec has a deadline, and needs to be found again.
            $mark = $req->captureOutput ? ExecSurvivors::mark() : '';
            try {
                $proc = @proc_open($cmd, $descriptors, $pipes);
            } finally {
                ExecSurvivors::unmark($mark);
            }
            if (!is_resource($proc)) {
                // sc-22 (sugar-core-023): named taxonomy type, same key and
                // message as the bare \RuntimeException it replaces; the
                // class extends \RuntimeException so existing catches at
                // this site keep their meaning.
                // sugar-core-038: the label names the child without
                // reproducing its command line — an inline credential in
                // $cmd must not ride this message into a log or transcript.
                throw ProgramException::fromKey('program.proc_open_failed', [
                    'cmd' => self::execFailureLabel($cmd),
                ]);
            }
            if ($req->captureOutput === true) {
                [$stdout, $stderr, $timedOut] = self::drainCapturedPipes(
                    $pipes[1] ?? null,
                    $pipes[2] ?? null,
                    $this->execWaitSeconds,
                    running: WindowsPipes::runningProbe($proc),
                );
                if ($timedOut) {
                    // sugar-core-002: the capture window expired with pipes
                    // still open (a grandchild holding the write ends is the
                    // classic shape). Kill both, reap inside a bounded window,
                    // and surface a structured failure — the old flow fell
                    // through to an unconditional blocking proc_close() that
                    // froze the TUI with the input reader suspended.
                    $bytes = strlen($stdout) + strlen($stderr);
                    self::terminateAndReap($proc, 2.0, $pipes, $mark);
                    foreach ($pipes as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    // sugar-core-038: redacted label, same law as the
                    // proc_open_failed arm above.
                    throw new \RuntimeException(Lang::t('program.exec_deadline_exceeded', [
                        'cmd'     => self::execFailureLabel($cmd),
                        'seconds' => $this->execWaitSeconds,
                        'bytes'   => $bytes,
                    ]));
                }
            }
            $exit = proc_close($proc);
        } catch (\Throwable $t) {
            $err = $t;
        }
        $this->setupTerminal();
        $this->attachOutput();
        $this->renderer->reset();
        $this->lastRenderedBody = null;
        $this->lastImageSignature = '';
        $this->lastImageRows = [];
        $this->markDirty();

        // sugar-core-007: the default ExecMsg is what the model is OWED for
        // every exec, so it dispatches before the optional user closure
        // runs — a throwing $onComplete can no longer swallow the child's
        // exit/output. The closure itself is a user-code seat: its throw is
        // surfaced as an ExceptionMsg and routed through routeThrowable()
        // (the AsyncCmd reject-path law), so withExceptionHandler() keeps
        // its promise and the default handler still crashes loudly.
        $this->dispatch(new ExecMsg($exit, $err, $stdout, $stderr));
        if ($req->onComplete !== null) {
            try {
                $produced = ($req->onComplete)($exit, $stdout, $stderr, $err);
            } catch (\Throwable $t) {
                $this->dispatch(new ExceptionMsg($t));
                $this->routeThrowable($t);
                return;
            }
            if ($produced !== null) {
                $this->dispatch($produced);
            }
        }
    }

    /**
     * Kill a runaway exec child and wait a bounded time for the kernel to
     * reap it (audit sugar-core-002, called from the deadline arm of
     * runExec()). SIGTERM first, SIGKILL escalation once the bound passes
     * — and if even that leaves the handle unreapable, the caller proceeds
     * WITHOUT a blocking close: PHP releases the handle at shutdown, which
     * is strictly better than freezing the live TUI on someone else's
     * grandchild.
     *
     * What the child started ends the same way, where {@see ExecSurvivors} can
     * find it: a signal to a shell never reaches the command it runs.
     *
     * @param resource                $proc
     * @param array<array-key, mixed> $pipes the child's capture pipes, still open
     * @param string                  $mark  the child's {@see ExecSurvivors::mark()}
     */
    private static function terminateAndReap($proc, float $boundSeconds, array $pipes = [], string $mark = ''): bool
    {
        $status = proc_get_status($proc);
        $survivors = new ExecSurvivors($status['pid'], $pipes, $mark);
        // Before the child: once it is gone, its children no longer point to it.
        $survivors->signal(15, childReaped: !$status['running']);
        proc_terminate($proc);
        $start = hrtime(true);
        while (true) {
            $reaped = !proc_get_status($proc)['running'];
            if ($reaped && $survivors->find(childReaped: true) === []) {
                proc_close($proc);
                return true;
            }
            if ((hrtime(true) - $start) / 1e9 >= $boundSeconds) {
                $survivors->kill(childReaped: $reaped);
                if (!$reaped) {
                    proc_terminate($proc, 9);
                }
                return self::graceReap($proc);
            }
            usleep(5000);
        }
    }

    /**
     * One grace tick after the SIGKILL escalation, then give up on the
     * reap — the structured exec failure is already propagating through
     * the caller's exception path.
     *
     * Its own scope, not an in-place repeat: terminateAndReap has
     * already read this child's status once and PHPStan caches a pure
     * read across the call (WorkerPool::allExited's fresh-snapshot
     * comment is the cited doctrine). The whole point here is that the
     * answer changed, so the read has to live somewhere un-narrowed.
     *
     * @param resource $proc
     */
    private static function graceReap($proc): bool
    {
        $grace = hrtime(true);
        while ((hrtime(true) - $grace) / 1e9 < 0.25) {
            if (!proc_get_status($proc)['running']) {
                proc_close($proc);
                return true;
            }
            usleep(5000);
        }
        return false;
    }

    /**
     * Implement Ctrl-Z semantics: deliver the SuspendMsg stash to the
     * model, tear down, raise SIGTSTP on this process with the default
     * handler so the process actually stops, then on wake restore
     * terminal state and dispatch exactly one ResumeMsg (sugar-core-014).
     *
     * Without the full process-control surface the stop can never happen,
     * so the whole cycle is refused loudly and up front — on the
     * ExceptionMsg channel the model can name — instead of quietly:
     * pcntl alone is not enough, the stop itself is raised with
     * posix_getpid()/posix_kill() below, and running half of the cycle
     * (stash, teardown, then an immediate Resume for a suspend that never
     * happened) told the model a lie. sugar-core-012 gate: the guard
     * checks the same extension set the stop uses.
     */
    private function suspendProgram(): void
    {
        if (!function_exists('pcntl_signal') || !defined('SIGTSTP') || !defined('SIGCONT')
            || !function_exists('posix_getpid') || !function_exists('posix_kill')) {
            $this->dispatch(new ExceptionMsg(new TerminalException(Lang::t('program.suspend_unavailable'))));

            return;
        }

        // Notify the model first so it can stash any state it cares about.
        // Runtime bookkeeping, not a filtered key event: the stash reaches
        // the model whether or not WithFilter is installed — the old
        // `filter === null` gate meant a filtered app never learned it was
        // being suspended.
        // An update cycle like any other: what arrives in it comes after it.
        $this->inUpdateCycle = true;
        try {
            $updated = $this->userUpdate($this->model, new SuspendMsg());
            if ($updated !== null) { // handler-absorbed throw: suspend without the stash
                [$nextModel, $cmd] = $updated;
                $this->model = $nextModel;
                if ($cmd !== null) {
                    $this->scheduleCmd($cmd);
                }
            }
        } finally {
            $this->inUpdateCycle = false;
        }

        $this->teardownTerminal();
        // Reset SIGTSTP to default and re-raise it on this process. Remember
        // what was installed so the resume puts THAT back: with
        // withoutSignalHandler/catchInterrupts off nothing of ours was there,
        // and unconditionally installing a closure here leaked a handler that
        // no teardown knew to remove.
        $prevTstp = function_exists('pcntl_signal_get_handler')
            ? pcntl_signal_get_handler(SIGTSTP)
            : null;
        pcntl_signal(SIGTSTP, SIG_DFL);
        // Arm the sole-Resume latch before the stop: every wake path —
        // the SIGCONT handler racing the post-kill code below — checks
        // it, so one stop emits at most one ResumeMsg however many
        // CONTs the shell or a stray kill -CONT delivers.
        $this->suspendStopPending = true;
        $this->suspendResumeIssued = false;
        $this->detachOutput();
        if (function_exists('posix_getpid')) {
            posix_kill(posix_getpid(), SIGTSTP);
        }
        // When the process resumes (SIGCONT) it picks back up here.
        // Reinstall handlers + terminal state.
        pcntl_signal(SIGTSTP, $prevTstp ?? function (): void {
            $this->send(new SuspendMsg());
        });
        $this->setupTerminal();
        $this->attachOutput();
        $this->renderer->reset();
        $this->lastRenderedBody = null;
        $this->lastImageSignature = '';
        $this->lastImageRows = [];
        $this->markDirty();
        if (!$this->suspendResumeIssued) {
            $this->suspendResumeIssued = true;
            $this->dispatch(new ResumeMsg());
        }
        $this->suspendStopPending = false;
    }

    /**
     * Promote a buffered lone-ESC byte to a {@see \SugarCraft\Core\Msg\KeyMsg} after a short
     * settling window. If a follow-up byte arrives in time and resolves
     * the buffer (e.g. a CSI sequence), {@see InputReader::flushPending()}
     * returns null and nothing is dispatched.
     */
    private function scheduleEscapeFlush(): void
    {
        if ($this->escapeFlushPending) {
            return;
        }
        $this->escapeFlushPending = true;
        $generation = $this->runtimeGeneration;
        $this->addOneShotTimer($this->options->escapeDelay, function () use ($generation): void {
            $this->escapeFlushPending = false;
            // Teardown law (crush_libs.md sugar-core #3, pinned by
            // ProgramRuntimeTeardownTest): a flush must never promote into a
            // torn-down Program. releaseRuntime() bumps runtimeGeneration
            // FIRST, so a generation captured at arm time distinguishes a
            // stale callback — the same idiom deferTick() guards with. On
            // the macOS runner the loop can deliver one more stream callback
            // inside the stop window, arming this timer after the quit was
            // requested; this check closes that window from the fire side.
            // A generation match is not sufficient on its own: when a lone ESC
            // and the quit land in the SAME StreamSelectLoop tick, loop->run()
            // cannot return (and releaseRuntime() cannot bump) until the tick
            // has run every due timer — the flush fires with a VALID generation
            // into a Program that has already stopped. running is the signal
            // that a stop was requested; readInput() honours it between the
            // messages of one chunk, and the flush must judge the same
            // predicate, or a keystroke nobody waited for dispatches into a
            // model that has already returned.
            if ($generation !== $this->runtimeGeneration || !$this->running) {
                return;
            }
            $msg = $this->reader->flushPending();
            if ($msg !== null) {
                $this->dispatch($msg);
            }
        });
    }

    /**
     * The Windows console record reader for this program's keyboard, or null
     * to watch the input stream as usual: off Windows, for a stream that is
     * neither stdin nor the console Tty::openTty() opened, for a piped or
     * mintty stdin (not a console), and without FFI. A caller may pass either
     * of the two itself: a program that keeps its stdout for data opens the
     * terminal and hands its input side over.
     */
    private function windowsConsoleInput(): ?Util\Tty\WindowsConsoleInput
    {
        $opened = Util\Tty\WindowsBackend::consoleInputFor($this->input);
        if ($opened !== null) {
            return $opened;
        }
        if (\PHP_OS_FAMILY !== 'Windows' || $this->input !== STDIN) {
            return null;
        }

        return Util\Tty\WindowsConsoleInput::forStdin();
    }

    /**
     * Reads the run flag through a call. readInput() can dispatch a quit that
     * clears it, and a direct property read after the guard above would be
     * narrowed to the earlier value by static analysis.
     */
    private function stillRunning(): bool
    {
        return $this->running;
    }

    /**
     * One Windows console poll: queued keys into the model, then a size
     * check, immediately after a buffer-size record and every 16th poll
     * otherwise (a ConPTY host does not always queue one).
     */
    private function pollConsole(): void
    {
        if (!$this->running) {
            return;
        }
        $this->readInput($this->input);
        if (!$this->stillRunning() || $this->consoleInput === null || $this->options->windowSize !== null) {
            return;
        }
        $resized = $this->consoleInput->takeResized();
        if (!$resized && ++$this->consolePolls % 16 !== 0) {
            return;
        }
        $size = $this->tty->size();
        if ($size !== $this->consoleSize) {
            $this->consoleSize = $size;
            $this->dispatch(new WindowSizeMsg($size['cols'], $size['rows']));
        }
    }

    /**
     * Drain one read's worth of input into the model.
     *
     * @param resource $stream
     * @return bool true when bytes were read (false on EOF / nothing ready)
     */
    private function readInput($stream): bool
    {
        if ($this->consoleInput !== null) {
            // Never blocks: only the records already queued are read.
            $bytes = $this->consoleInput->read();
            if ($bytes === '') {
                return false;
            }
        } else {
            $bytes = @fread($stream, 4096);
        }
        if ($bytes === false || $bytes === '') {
            // Real EOF: drop the watcher so the loop doesn't spin
            // delivering readable notifications for a closed pipe — and
            // then QUIT through the cooperative path (sugar-core-006).
            // Removing the watcher alone strands the program: the render
            // tick timer keeps the loop alive forever, so `echo | app`
            // (or any closed stdin pipe) hangs instead of ending — a
            // killed-by-timeout rc=137 in every scripted runner. send()
            // is the same vocabulary quit()/SIGINT use: recorder gets
            // its quit marker, teardown runs, the loop stops through the
            // normal arm — never a raw loop->stop().
            if (feof($stream)) {
                $this->loop->removeReadStream($stream);
                if ($this->options->exitOnStdinEof) {
                    $this->send(new QuitMsg());
                }
            }
            return false;
        }
        return $this->feedInput($bytes);
    }

    /** Dispatch what $bytes decode to. */
    private function feedInput(string $bytes): bool
    {
        $this->recorder?->recordInputBytes($bytes);
        foreach ($this->reader->parse($bytes) as $msg) {
            $this->dispatch($msg);
            if (!$this->running) {
                return true;
            }
        }
        // A lone ESC byte is buffered for disambiguation (could be a
        // CSI / Alt-key prefix). Promote it to a standalone Escape
        // after a brief delay if no follow-up arrives. Bytes that
        // arrive AFTER the stop request must arm nothing: the loop
        // can still call this callback once inside the stop window,
        // and a timer armed then races releaseRuntime()'s sweep
        // (ProgramRuntimeTeardownTest, macOS runner shape). The
        // buffered prefix survives for the next run()'s first read.
        if ($this->running) {
            if ($this->reader->hasPendingEscape()) {
                $this->scheduleEscapeFlush();
            }
            // An open paste envelope whose end marker never arrives would
            // swallow every later keystroke. Each read inside a paste pushes
            // the deadline out; silence past it closes the paste.
            if ($this->reader->isPasting()) {
                $this->schedulePasteIdleFlush();
            } else {
                $this->cancelPasteIdleFlush();
            }
        }
        return true;
    }

    /**
     * (Re-)arm the stale-paste recovery: once input has been silent for
     * {@see InputReader::PASTE_IDLE_TIMEOUT} with a paste envelope still
     * open, its end marker is presumed lost and the reader is told to close
     * it, which hands the keyboard back. A real paste is one burst, so every
     * read while pasting restarts the window rather than letting an earlier
     * deadline cut a still-arriving paste short.
     */
    private function schedulePasteIdleFlush(float $seconds = InputReader::PASTE_IDLE_TIMEOUT): void
    {
        $this->cancelPasteIdleFlush();
        $armedAt = hrtime(true);
        $generation = $this->runtimeGeneration;
        $this->pasteIdleTimer = $this->addOneShotTimer($seconds, function () use ($armedAt, $seconds, $generation): void {
            // Drop the handle first: whatever happens below, this timer has
            // fired and its handle is spent. A torn-down runtime (generation
            // bumped in releaseRuntime()) or a Program already stopped but not
            // yet released — the coalesced-tick window the lone-ESC flush
            // documents above — must never let this callback READ input further
            // down and dispatch into a finished model. running is judged at fire
            // time exactly as readInput() judges it between the messages of one
            // chunk; bytes arriving after a stop serve the NEXT run, never this
            // one (stale-callback class deferTick() guards; teardown law,
            // ProgramRuntimeTeardownTest).
            $this->pasteIdleTimer = null;
            if ($generation !== $this->runtimeGeneration || !$this->running) {
                return;
            }
            if (!$this->reader->isPasting()) {
                return;
            }
            // Judge staleness on the real clock, not the loop's: under
            // ext-uv a timer armed after a blocking update() is computed
            // against a stale cached clock and can fire at once — cutting a
            // live paste in half and turning its newlines into Enter.
            $elapsed = (hrtime(true) - $armedAt) / 1e9;
            if ($elapsed < $seconds) {
                $this->schedulePasteIdleFlush($seconds - $elapsed);
                return;
            }
            // Bytes can sit unread behind a slow loop iteration even after
            // a real-time second; that is a paste still arriving, not one
            // that stopped. Feed them through the normal path, which re-arms
            // (or cancels, if they closed the envelope).
            if ($this->readInput($this->input)) {
                return;
            }
            foreach ($this->reader->flushStalePaste() as $msg) {
                $this->dispatch($msg);
                if (!$this->running) {
                    return;
                }
            }
        });
    }

    private function cancelPasteIdleFlush(): void
    {
        if ($this->pasteIdleTimer !== null) {
            $this->cancelOneShotTimer($this->pasteIdleTimer);
            $this->pasteIdleTimer = null;
        }
    }

    /**
     * Arm a one-shot timer that {@see releaseRuntime()} can still cancel:
     * tracked until it fires, forgotten the moment it does.
     */
    /**
     * Attach a producer to the shared periodic chain for $period, arming
     * the chain when it is the first consumer for that interval
     * (audit sugar-core-004 — the old `Cmd::every` armed an independent
     * one-shot re-arm per subscription; the docblock's "share a single
     * tick" claim is now the implementation).
     *
     * Re-registering the same produce closure replaces its existing seat
     * rather than stacking a duplicate delivery per tick.
     *
     * @param \Closure(\DateTimeImmutable): ?Msg $produce
     */
    private function addSharedPeriodic(float $period, \Closure $produce): void
    {
        $period = max(1e-3, $period);
        $key    = sprintf('%.6F', $period);
        if (isset($this->sharedPeriodics[$key])) {
            $id = spl_object_id($produce);
            foreach ($this->sharedPeriodics[$key]['listeners'] as $i => $existing) {
                if (spl_object_id($existing) === $id) {
                    $this->sharedPeriodics[$key]['listeners'][$i] = $produce;
                    return; // same seat, latest version — no stacking
                }
            }
            $this->sharedPeriodics[$key]['listeners'][] = $produce;
            return;
        }
        $this->sharedPeriodics[$key] = ['timer' => null, 'listeners' => [$produce]];
        $this->armSharedPeriodic($key, $period);
    }

    /**
     * Arm (or re-arm) the single timer chain for $key aligned to the next
     * wall-clock multiple of $period. On each fire every seated producer
     * gets the tick; `null` returns step the producer down, and when the
     * last seat leaves the chain tears itself down (no timer is re-armed).
     */
    private function armSharedPeriodic(string $key, float $period): void
    {
        $now   = microtime(true);
        $delay = max(0.0, ceil($now / $period) * $period - $now);
        $this->sharedPeriodics[$key]['timer'] = $this->addOneShotTimer($delay, function () use ($key, $period): void {
            if (!isset($this->sharedPeriodics[$key])) {
                return; // torn down (releaseRuntime) between links
            }
            $stamp = (new \DateTimeImmutable())->setTimestamp((int) microtime(true));
            $seats     = [];
            $delivered = [];
            foreach ($this->sharedPeriodics[$key]['listeners'] as $produce) {
                try {
                    $msg = $produce($stamp);
                } catch (\Throwable $t) {
                    $this->routeThrowable($t);
                    $seats[] = $produce; // absorbed: the consumer keeps its seat
                    continue;
                }
                if ($msg === null) {
                    continue; // stepped down: this ticker is done (tea.Every nil)
                }
                $seats[]     = $produce;
                $delivered[] = $msg;
            }
            if ($seats === []) {
                unset($this->sharedPeriodics[$key]); // last seat left: tear down
                return;
            }
            $this->sharedPeriodics[$key]['listeners'] = $seats;
            $this->armSharedPeriodic($key, $period); // re-align to the NEXT multiple (no skew)
            foreach ($delivered as $msg) {
                $this->dispatch($msg);
            }
        });
    }

    /**
     * Settle $promise with its own outcome, or reject with a timeout error
     * once $seconds pass, whichever comes first. The timer lives on the
     * Program's loop, so teardown cancels it like any other one-shot.
     */
    private function boundPromise(PromiseInterface $promise, float $seconds): PromiseInterface
    {
        $deferred = new Deferred();
        $settled = false;
        $timer = $this->addOneShotTimer($seconds, function () use ($deferred, &$settled, $seconds): void {
            if ($settled) {
                return;
            }
            $settled = true;
            $deferred->reject(new \RuntimeException(Lang::t('program.async_timeout', ['seconds' => (string) $seconds])));
        });
        $promise->then(
            function (mixed $value) use ($deferred, &$settled, $timer): void {
                if ($settled) {
                    return;
                }
                $settled = true;
                $this->cancelOneShotTimer($timer);
                $deferred->resolve($value);
            },
            function (\Throwable $error) use ($deferred, &$settled, $timer): void {
                if ($settled) {
                    return;
                }
                $settled = true;
                $this->cancelOneShotTimer($timer);
                $deferred->reject($error);
            },
        );
        return $deferred->promise();
    }

    private function addOneShotTimer(float $seconds, \Closure $callback): TimerInterface
    {
        // WHY the by-ref capture: addTimer() needs the callback before the
        // Timer object exists, so the callback cannot close over $timer by
        // value. By reference, $timer IS bound by the time any real loop
        // can fire the callback (assignment is synchronous right below).
        // The fire-time key is derived from the object itself — the exact
        // expression cancelOneShotTimer() uses — so the registry has one
        // source of truth for its keys instead of a second id variable.
        $timer = $this->loop->addTimer($seconds, function () use (&$timer, $callback): void {
            if ($timer instanceof TimerInterface) {
                unset($this->oneShotTimers[spl_object_id($timer)]);
            }
            $callback();
        });
        $this->oneShotTimers[spl_object_id($timer)] = $timer;
        return $timer;
    }

    private function cancelOneShotTimer(TimerInterface $timer): void
    {
        $this->loop->cancelTimer($timer);
        unset($this->oneShotTimers[spl_object_id($timer)]);
    }

    /**
     * Undo everything run() armed on process-wide state — the shared loop
     * and the pcntl signal table — so that nothing of this Program outlives
     * it: no timer fires into a torn-down terminal, and no handler closure
     * keeps the Program graph reachable or answers a second Program's signals.
     * Subscriptions go first so a subscription that displaced one of our
     * signal handlers hands the signal back to us before we hand it back to
     * whatever predated the Program.
     */
    private function releaseRuntime(): void
    {
        $this->runtimeGeneration++;
        $this->cancelAllSubscriptions();
        foreach ($this->oneShotTimers as $timer) {
            $this->loop->cancelTimer($timer);
        }
        $this->oneShotTimers = [];
        // Shared periodic chains ride oneShotTimers (cancelled above);
        // drop the registry so a later run() starts from zero seats.
        $this->sharedPeriodics = [];
        // They belong to this run, as its queued ticks do.
        $this->arrived = [];
        $this->escapeFlushPending = false;
        $this->pasteIdleTimer = null;
        $this->restoreSignalHandlers();
    }

    private function scheduleCmd(\Closure $cmd): void
    {
        $this->deferTick(function () use ($cmd): void {
            $start = hrtime(true);
            try {
                $msg = $cmd();
            } catch (\Throwable $t) {
                $this->routeThrowable($t);
                return; // handler absorbed: this cmd produced no message
            } finally {
                $this->noteWork('command', static fn (): string => Cmd::labelOf($cmd), (hrtime(true) - $start) / 1e9);
            }
            if ($msg !== null) {
                $this->dispatch($msg);
            }
        });
    }

    /**
     * Queue `$callback` on the loop's next tick, bound to the current run:
     * if {@see releaseRuntime()} has run by the time the tick comes round,
     * the callback is dropped instead of reaching a torn-down Program.
     */
    private function deferTick(\Closure $callback): void
    {
        $generation = $this->runtimeGeneration;
        $this->loop->futureTick(function () use ($generation, $callback): void {
            if ($generation !== $this->runtimeGeneration) {
                return;
            }
            $callback();
        });
    }

    private function drainPending(): void
    {
        $queue = $this->pending;
        $this->pending = [];
        foreach ($queue as $msg) {
            $this->dispatch($msg);
            if (!$this->running) {
                return;
            }
        }
    }

    private function setupTerminal(): void
    {
        // X-CORE1-FIX (reviews-1103 MAJOR-1): the latch arms at entry, before
        // the first write. setupTerminal() runs outside run()'s try, so a hard
        // fatal or a throw from enableRawMode()'s TermiosFactory chain after
        // the alt-screen is entered escapes with no finally to lean on — only
        // the shutdown backstop can restore, and it gates on this latch. The
        // tail-of-setup version left every throw inside attach unguarded and
        // stranded the user in the alt screen; teardown is mirror- and
        // options-gated, so an early arm costs nothing when nothing happened.
        $this->terminalAttached = true;
        if ($this->options->useAltScreen) {
            $this->writeOutput(Ansi::altScreenEnter());
        }
        if ($this->options->hideCursor === true) {
            $this->writeOutput(Ansi::cursorHide());
            // sugar-core-034 (RUN-11): seed the visibility mirror from the
            // state we just observed on the wire. Unseeded, the first
            // cursor-less frame re-emitted a redundant cursorHide, and any
            // reader trusting the flag (teardown symmetry) saw "visible" on
            // a terminal we had explicitly hidden.
            $this->lastCursorHidden = true;
        }
        // Bubble Tea v2 enables grapheme-cluster mode (DEC 2027) by
        // default to fix long-standing emoji-width drift. We follow.
        if ($this->options->unicodeMode) {
            $this->writeOutput(Ansi::unicodeOn());
        }
        match ($this->options->mouseMode) {
            MouseMode::CellMotion => $this->writeOutput(Ansi::mouseCellMotionOn()),
            MouseMode::AllMotion  => $this->writeOutput(Ansi::mouseAllMotionOn()),
            MouseMode::Off        => null,
        };
        $this->activeMouseMode = $this->options->mouseMode;
        if ($this->options->reportFocus) {
            $this->writeOutput(Ansi::focusReportingOn());
        }
        $this->activeFocusReporting = $this->options->reportFocus;
        if ($this->options->bracketedPaste) {
            $this->writeOutput(Ansi::bracketedPasteOn());
        }
        $this->activeBracketedPaste = $this->options->bracketedPaste;
        $this->tty->enableRawMode();
        $typedAhead = $this->takeTypeAhead();
        if ($typedAhead !== '') {
            $this->deferTick(function () use ($typedAhead): void {
                if ($this->running) {
                    $this->feedInput($typedAhead);
                }
            });
        }
        // The attach latch was armed at the top of this method, so a throw
        // from any emission or from enableRawMode() above finds it UP and the
        // backstop restores. Registration itself is one-shot, so arming here
        // only matters for a Program that never reaches attach at all.
        // Gated on catchPanics (lib-reviews-1102 M1): the knob was
        // documented as the WithoutCatchPanics mirror but never read, so
        // the backstop registered regardless. Default true keeps every
        // existing behavior; only an explicit `catchPanics: false` (or a
        // debugger owner that does its own state capture) opts out.
        if ($this->options->catchPanics) {
            $this->armTerminalReleaseHook();
        }
    }

    /**
     * What was typed before raw mode was on, or before it was on again after an
     * exec or a suspend. It is taken right after the switch, because later reads
     * cannot tell its Enter keys from Ctrl+J ({@see InputReader::typedAhead()}).
     */
    private function takeTypeAhead(): string
    {
        if (\DIRECTORY_SEPARATOR === '\\' || !\is_resource($this->input) || !@stream_isatty($this->input)) {
            return '';
        }

        $bytes = '';
        do {
            $read = [$this->input];
            $none = null;
            $chunk = @stream_select($read, $none, $none, 0) === 1 ? @fread($this->input, 4096) : '';
            $bytes .= (string) $chunk;
        } while ($chunk !== '' && $chunk !== false && \strlen($bytes) < 65536);

        return InputReader::typedAhead($bytes);
    }

    /**
     * Hand the terminal back. Idempotent by the {@see $terminalAttached}
     * latch: run()'s finally calls this blindly on every exit — normal,
     * early-quit and Throwable — and a double invocation must be a byte-safe
     * no-op rather than re-emitting cursor-show / alt-screen-leave over the
     * caller's own terminal. The runExec and Ctrl-Z suspend paths pair this
     * with setupTerminal(), which re-arms the latch, so their re-entry
     * emission counts are unchanged.
     *
     * `$popKittyKeyboard` is set only by run()'s finally on the Throwable
     * unwind (M-14): that exit reaches neither the consumer's post-run pop
     * line nor the shutdown backstop (this method lowers the latch it gates
     * on), so the pairing pop can ride nowhere else. It is honored only when
     * the mirror says this program pushed, and it rides BEFORE the alt-screen
     * leave — the byte-safe ordering documented on releaseTerminalForShutdown
     * (the pop must reach the app screen the user returns to, not the shell's
     * restored one). The re-entry and hook paths pass the default false: the
     * first must leave the flags armed for the resumed run, the second pops
     * itself just before calling this method.
     */
    private function teardownTerminal(bool $popKittyKeyboard = false): void
    {
        if (!$this->terminalAttached) {
            return;
        }
        $this->terminalAttached = false;
        try {
            $this->tty->restore();
        } catch (\Throwable) {
            // A dead input stream must not skip the byte restores below.
        }
        if ($this->activeBracketedPaste) {
            $this->writeOutput(Ansi::bracketedPasteOff());
        }
        if ($this->activeFocusReporting) {
            $this->writeOutput(Ansi::focusReportingOff());
        }
        match ($this->activeMouseMode) {
            MouseMode::CellMotion => $this->writeOutput(Ansi::mouseCellMotionOff()),
            MouseMode::AllMotion  => $this->writeOutput(Ansi::mouseAllMotionOff()),
            MouseMode::Off, null  => null,
        };
        if ($this->options->unicodeMode) {
            $this->writeOutput(Ansi::unicodeOff());
        }
        if ($this->options->hideCursor === true) {
            $this->writeOutput(Ansi::cursorShow());
        }
        if ($this->lastWindowTitle !== null) {
            // CTSP-F-1 (X-CORE1): a titled session must not leak its title
            // past the process. This wire set carries no DECTRA query-and-
            // restore, so the honest pop is the OSC empty-string push — the
            // terminal falls back to its own default. Riding BEFORE the
            // alt-screen leave puts the clean title on the frame the user
            // returns to.
            $this->writeOutput(Ansi::setWindowTitle(''));
            $this->lastWindowTitle = null;
        }
        if ($popKittyKeyboard && $this->kittyKeyboardPushed) {
            $this->writeOutput(Ansi::popKittyKeyboard());
            $this->kittyKeyboardPushed = false;
        }
        if ($this->options->useAltScreen) {
            $this->writeOutput(Ansi::altScreenLeave());
        }
        // The mirrors describe what the TERMINAL currently has enabled; after
        // this method nothing is. Clearing them only AFTER the emissions above
        // (which diff against the mirrors) keeps applyViewSideEffects()'s
        // transition logic honest if a frame ever renders while detached.
        $this->activeMouseMode = MouseMode::Off;
        $this->activeFocusReporting = false;
        $this->activeBracketedPaste = false;
    }

    /**
     * Arm the process-shutdown backstop exactly once per Program.
     *
     * run()'s finally restores the terminal for every path it sees — the
     * clean return, the early quit, and a Throwable escaping the loop.
     * What it cannot see is an `exit()`/`die()` (or a zend bailout that
     * skips finally blocks) landing between setupTerminal() and that
     * finally. Pending finally blocks do NOT run on those exits, but
     * registered shutdown functions DO — and without this backstop every
     * sugar-core consumer would have to re-invent a bytes-only shutdown
     * guard to keep from stranding the user's terminal mid-raw-mode (the
     * hazard that grew candy-code's two hand-rolled guards until X-CORE1
     * retired them). With it, the library that entered the alt screen is
     * the library that leaves it. Consumers that need the window to open
     * BEFORE run() use the public {@see armTerminalRelease()} seam.
     *
     * The closure holds a WeakReference, not $this: a finished Program —
     * every one this process will ever run, in a long test suite or a
     * relaunching server — must not be pinned alive by the shutdown queue,
     * and a collected Program by definition can no longer own the streams
     * the hook would write to. The pid is captured at registration and
     * compared at fire time: a forked child copies the shutdown queue, and
     * the child exiting must not vomit the release bytes into the parent's
     * terminal (the install-pid discipline X-CORE1 retired from candy-code's
     * hand-rolled guards — it lives here now, shared by every consumer).
     */
    private function armTerminalReleaseHook(): void
    {
        if ($this->terminalReleaseHookArmed) {
            return;
        }
        $this->terminalReleaseHookArmed = true;
        $program = WeakReference::create($this);
        $installPid = getmypid();
        register_shutdown_function(static function () use ($program, $installPid): void {
            $target = $program->get();
            if ($target !== null) {
                $target->releaseTerminalForShutdown($installPid);
            }
        });
    }

    /**
     * Public seam: arm the shutdown backstop before run() is ever entered.
     *
     * X-CORE1 (reviews-1103, owner ruling OD-17): candy-code carried two
     * hand-rolled last-ditch terminal guards (bin/candy-code and
     * Cli\Attach) whose only genuine content over this library's own
     * release path was the wider arming window — registered before the
     * run() call, so a fatal inside setup itself was still covered. That
     * window is now the seam: a consumer builds the Program, calls this,
     * and the SAME WeakReference + install-pid + mode-conditional teardown
     * machinery owns the release. The hook is one-shot
     * ({@see armTerminalReleaseHook()}), so this pre-arm plus
     * setupTerminal()'s own arming registers exactly once between them.
     *
     * Deliberately NOT gated on catchPanics: that knob declines the
     * library's AUTOMATIC arming (the debugger-owner case); an explicit
     * call to this method IS a considered opt-in and is honored either way.
     */
    public function armTerminalRelease(): void
    {
        $this->armTerminalReleaseHook();
    }

    /**
     * The shutdown hook's body: release a terminal this Program still
     * holds, if and only if this process is still the one that held it.
     *
     * Every gate before the bytes is what makes firing on EVERY process
     * exit safe: a run that already unwound through teardown (latch down),
     * a forked child (pid mismatch — the parent owns this terminal), or a
     * closed output resource have nothing to release. The one state left —
     * attached at shutdown — is precisely the stranded terminal.
     *
     * The kitty pop travels unconditionally: an unbalanced `CSI < 1 u` is
     * ignored by a terminal that never took the push, and a stranded run
     * cannot ask which of them it hit — the byte-set reasoning that once
     * lived duplicated in candy-code's bin guard (X-CORE1 retired those
     * copies in favor of this one). teardownTerminal() after it is the
     * latch-gated, mode-conditional remainder (termios restore included —
     * the job a bytes-only guard can never do).
     *
     * Invoked from the closure registered in {@see armTerminalReleaseHook()};
     * the recovery pins drive it directly because a test suite may not
     * fork-and-exit inside the runner.
     */
    private function releaseTerminalForShutdown(int $installPid): void
    {
        if (!$this->terminalAttached) {
            return;
        }
        if ($installPid !== getmypid()) {
            return;
        }
        if (!is_resource($this->output)) {
            return;
        }
        $this->writeOutput(Ansi::popKittyKeyboard());
        $this->kittyKeyboardPushed = false; // the backstop's unconditional pop settles the mirror too
        $this->teardownTerminal();
        $this->detachOutput();
    }

    /**
     * Render one frame. If the model returned a {@see View}, emit
     * any side-effect escapes (window title, cursor shape) that
     * differ from the previously-emitted set, then paint the body.
     */
    private function renderFrame(): void
    {
        $frameStart = hrtime(true);
        $this->frameViewDuration = 0.0;
        try {
            $this->paintFrame();
        } finally {
            // Stamped on every exit, a throwing view() included, so the
            // pacing in nextFrameDelay() always sees the frame that just ran.
            // Oldest first: the frame giving way steps down one place.
            $this->previousFrameDuration = $this->lastFrameDuration;
            $this->lastRenderAt = hrtime(true);
            $this->lastFrameDuration = ($this->lastRenderAt - $frameStart) / 1e9;
            // Published with the frame's duration, so a reader inside the
            // next view() sees both figures of the same frame.
            $this->lastViewDuration = $this->frameViewDuration;
            $this->renderedFrames++;
        }
    }

    /** The body of {@see renderFrame()}, which owns the frame timing. */
    private function paintFrame(): void
    {
        if ($this->options->withoutRenderer) {
            // Headless mode: still run the view seat so the model's
            // computation runs (and any errors surface) but skip
            // emitting any output. The revision memo applies here too:
            // no paint is needed, so an unchanged revision skips view().
            $this->renderedFrame($this->activeModel());
            return;
        }
        $rendered = $this->renderedFrame($this->activeModel());
        if ($rendered === null) {
            // handler absorbed the view() throw: skip this frame. The
            // caller clears dirty for this pass, so the screen keeps the
            // previous paint until the next update() marks it dirty again.
            return;
        }
        $images = [];
        $cursorView = null;
        if ($rendered instanceof View) {
            // Mode side effects (mouse, focus, paste, title, progress, cursor
            // visibility) go on the wire BEFORE the frame. The cursor
            // POSITION command is deferred until after it — the frame
            // repaints the screen and a position move emitted mid-paint lands
            // where the next diff will overwrite it, not where the user aims.
            $this->applyViewSideEffects($rendered);
            $cursorView = $rendered;
            $body = $rendered->body;
            $images = $rendered->images;
        } else {
            $body = $rendered;
        }

        // Resolved on every frame, not only when images are registered: a
        // marker is a zero-width escape plus one cell, and a frame that
        // carries one with an empty image layer (the layer was released, the
        // last image scrolled off) must still lose the escape before it
        // reaches the terminal. Bare Private-Use text — Nerd Font and
        // Powerline glyphs in tool output — is never touched (audit 15b-17),
        // and a frame with no marker escape takes resolve()'s fast path.
        [$body, $paints] = ImageOverlay::resolve($body, $images);
        $signature = ImageOverlay::signature($paints);
        $imagesChanged = $signature !== $this->lastImageSignature;
        $bodyChanged = $body !== $this->lastRenderedBody;

        // Paint the text frame first (a normal diff — repaints only changed lines).
        $previousBody = $this->lastRenderedBody;
        $this->renderer->render($body);

        // Pixel-graphics images (sixel/kitty/iTerm2) stay on screen until the
        // cells under them are repainted, and the text diff skips the blank cells
        // an image's marker block leaves behind — so when the image layer changes
        // (a scroll moves the posters, a screen push/pop swaps them), old images
        // linger as ghosts. Rather than wipe the whole screen, surgically clear
        // just the rows the OLD images covered (re-render those text lines, which
        // clears the graphics on them), then repaint the current images on top.
        if ($imagesChanged && $this->lastImageRows !== []) {
            $this->writeOutput($this->clearImageRows($this->lastImageRows, explode("\n", $body)));
        }
        if (($imagesChanged || $bodyChanged) && $paints !== []) {
            $this->writeOutput(ImageOverlay::paint($paints));
        }

        // Cursor shape + position land last, on top of the painted frame.
        if ($cursorView !== null) {
            $this->applyCursorPlacement($cursorView);
        }

        $this->lastRenderedBody = $body;
        $this->lastImageSignature = $signature;
        $this->lastImageRows = ImageOverlay::coveredRows($paints);

        if ($this->frameDiffHook !== null) {
            try {
                ($this->frameDiffHook)($previousBody, $body);
            } catch (\Throwable $t) {
                $this->routeThrowable($t);
            }
        }
    }

    /**
     * Clear the cells previously occupied by graphics images by re-rendering
     * their text rows from the current clean frame. Erasing + rewriting each row
     * removes any graphics lingering on it without touching the rest of the
     * screen (no full-screen wipe / flicker).
     *
     * @param array<int, true> $rows        1-based row indices to repaint
     * @param list<string>     $cleanLines  the current frame's lines (markers blanked)
     */
    private function clearImageRows(array $rows, array $cleanLines): string
    {
        $out = '';
        foreach (array_keys($rows) as $row) {
            $out .= Ansi::cursorTo($row, 1) . Ansi::eraseLine() . ($cleanLines[$row - 1] ?? '');
        }

        return $out;
    }

    private function applyViewSideEffects(View $view): void
    {
        if ($view->mouseMode !== null && $view->mouseMode !== $this->activeMouseMode) {
            // Turn the previous mode off, then the new one on. Both
            // pairs happily no-op when fed back to themselves.
            match ($this->activeMouseMode) {
                MouseMode::CellMotion => $this->writeOutput(Ansi::mouseCellMotionOff()),
                MouseMode::AllMotion  => $this->writeOutput(Ansi::mouseAllMotionOff()),
                MouseMode::Off, null  => null,
            };
            match ($view->mouseMode) {
                MouseMode::CellMotion => $this->writeOutput(Ansi::mouseCellMotionOn()),
                MouseMode::AllMotion  => $this->writeOutput(Ansi::mouseAllMotionOn()),
                MouseMode::Off        => null,
            };
            $this->activeMouseMode = $view->mouseMode;
        }

        if ($view->reportFocus !== null && $view->reportFocus !== $this->activeFocusReporting) {
            $this->writeOutput($view->reportFocus
                ? Ansi::focusReportingOn()
                : Ansi::focusReportingOff());
            $this->activeFocusReporting = $view->reportFocus;
        }

        if ($view->bracketedPaste !== null && $view->bracketedPaste !== $this->activeBracketedPaste) {
            $this->writeOutput($view->bracketedPaste
                ? Ansi::bracketedPasteOn()
                : Ansi::bracketedPasteOff());
            $this->activeBracketedPaste = $view->bracketedPaste;
        }

        if ($view->windowTitle !== null && $view->windowTitle !== $this->lastWindowTitle) {
            $this->writeOutput(Ansi::setWindowTitle($view->windowTitle));
            $this->lastWindowTitle = $view->windowTitle;
        }

        if ($view->progressBar !== null && !$this->progressEquals($view->progressBar, $this->lastProgress)) {
            $this->writeOutput(Ansi::setProgressBar($view->progressBar->state, $view->progressBar->percent));
            $this->lastProgress = $view->progressBar;
        }

        if ($view->foregroundColor !== null && !$this->colorEquals($view->foregroundColor, $this->lastForegroundColor)) {
            $c = $view->foregroundColor;
            $this->writeOutput(Ansi::setForegroundColor($c->r, $c->g, $c->b));
            $this->lastForegroundColor = $c;
        }

        if ($view->backgroundColor !== null && !$this->colorEquals($view->backgroundColor, $this->lastBackgroundColor)) {
            $c = $view->backgroundColor;
            $this->writeOutput(Ansi::setBackgroundColor($c->r, $c->g, $c->b));
            $this->lastBackgroundColor = $c;
        }

        if ($view->cursor === null && !$this->lastCursorHidden) {
            // null cursor → hide (the visibility flip is a mode, so it
            // belongs before the frame; shape + position wait for
            // applyCursorPlacement() after it).
            $this->writeOutput(Ansi::cursorHide());
            $this->lastCursorHidden = true;
        }
    }

    /**
     * Emit the View's cursor shape and position, deferred until the frame
     * (text diff + image paints) has been written — see renderFrame(). The
     * show/hide toggle itself already happened in applyViewSideEffects().
     */
    private function applyCursorPlacement(View $view): void
    {
        $cur = $view->cursor;
        if ($cur === null) {
            return;
        }

        // Show cursor if it was hidden.
        if ($this->lastCursorHidden) {
            $this->writeOutput(Ansi::cursorShow());
            $this->lastCursorHidden = false;
        }

        $prev = $this->lastCursor;
        if ($prev === null
            || $prev->shape !== $cur->shape
            || $prev->blink !== $cur->blink) {
            $this->writeOutput(Ansi::cursorShape($cur->shape, $cur->blink));
        }
        if ($cur->row !== null && $cur->col !== null) {
            $this->writeOutput(Ansi::cursorTo($cur->row, $cur->col));
        }
        $this->lastCursor = $cur;
    }

    /**
     * Write a chunk to the program's output through the shared {@see Writer}.
     * Every byte that leaves the runtime — renderer frames, RawMsg / PrintMsg,
     * terminal-mode bytes, cursor / title / progress emitters — flows through
     * here, so the writer's recorder tee sees exactly what reached the stream
     * and cassettes reflect what the user actually saw.
     *
     * While run() owns the loop the write is queued and never blocks the loop;
     * outside run() it is synchronous, bounded by $deadline.
     *
     * @param float $deadline writability ceiling for a synchronous write (tests
     *                        pass short bounds; production callers take the default)
     */
    private function writeOutput(string $bytes, float $deadline = Renderer::WRITE_WAIT_DEADLINE): void
    {
        $this->writer->write($bytes, $deadline);
    }

    /**
     * Write RawMsg / PrintMsg bytes. Frames are held by the saturation gate in
     * {@see onRenderDue()}, but these producers are not, so they get a hard cap
     * instead: once the backlog reaches the writer's threshold the bytes are
     * dropped and one ExceptionMsg is surfaced per saturation episode. Without
     * the cap a stalled reader grows the backlog with output volume until
     * PHP's memory_limit fatals the process. Bytes already queued still drain,
     * and {@see onOutputDrained()} re-arms the report once the backlog clears.
     *
     * Returns true only when the bytes were queued; callers whose bookkeeping
     * mirrors terminal state must not record a dropped write.
     */
    private function writeNonFrameOutput(string $bytes): bool
    {
        if (!$this->writer->isSaturated()) {
            $this->writeOutput($bytes);
            return true;
        }
        if ($this->outputOverflowReported) {
            return false;
        }
        $this->outputOverflowReported = true;
        $this->log('error', Lang::t('program.output_backlog_full'));
        $this->send(new ExceptionMsg(new \RuntimeException(Lang::t('program.output_backlog_full'))));
        return false;
    }

    /**
     * Compare two progress states for equality.
     *
     * Null-asymmetry contract: both must be non-null to be considered
     * equal. When a view returns null progress (field not set), the
     * comparison returns false so no update is emitted — preserving
     * whatever the terminal last rendered.
     */
    private function progressEquals(?Progress $a, ?Progress $b): bool
    {
        return $a !== null && $b !== null
            && $a->state === $b->state
            && $a->percent === $b->percent;
    }

    /**
     * Compare two color values for equality.
     *
     * Null-asymmetry contract: both must be non-null to be considered
     * equal. When a view returns null color (field not set), the
     * comparison returns false so no update is emitted — preserving
     * whatever the terminal last rendered.
     */
    private function colorEquals(?Util\Color $a, ?Util\Color $b): bool
    {
        return $a !== null && $b !== null
            && $a->r === $b->r && $a->g === $b->g && $a->b === $b->b;
    }

    /**
     * Cooperative loop stop shared by the SIGINT/SIGTERM/SIGHUP arms: mark
     * the run finished and unblock the loop so run() unwinds into its
     * finally, which performs the full terminal teardown. The optional
     * signal argument is recorded — first one wins — for
     * {@see stopSignal()}; every non-signal stop path (QuitMsg, kill(),
     * model-raised InterruptMsg) never passes it and leaves the run clean.
     */
    private function stopProgram(?int $signal = null): void
    {
        if ($signal !== null && $this->stopSignal === null) {
            $this->stopSignal = $signal;
        }
        $this->running = false;
        $this->loop->stop();
    }

    private function installSignalHandlers(): void
    {
        if ($this->options->withoutSignalHandler || !$this->options->catchInterrupts) {
            return;
        }
        if (!function_exists('pcntl_signal')) {
            $this->installWindowsCtrlHandler();
            return;
        }
        // Deliver signals asynchronously — PHP dispatches the handler at the
        // next safe VM point — rather than only when the render tick calls
        // pcntl_signal_dispatch(). Without this, signal latency is bounded by
        // the framerate: a 1fps program could sit on a SIGINT/SIGWINCH for up
        // to a second. Once enabled nothing is left pending, so the (now
        // fallback) timer-driven dispatch can't double-fire. Guarded for
        // builds without this pcntl function.
        if (function_exists('pcntl_async_signals')) {
            $wasAsync = pcntl_async_signals(true);
            $this->prevAsyncSignals ??= $wasAsync;
            $this->asyncSignals = true;
        }
        $this->installProgramSignal(SIGINT, function (): void {
            $this->stopProgram(SIGINT);
        });
        // rv-tui-1 (crush-review-1014): a plain `kill <pid>` (SIGTERM) and a
        // closed terminal (SIGHUP) used to die default-style mid-frame — the
        // exact stranded-terminal class the try/finally in run() heals for
        // Throwables, just signal-shaped. Route them through the same stop
        // path as SIGINT so the loop unwinds and run()'s finally restores the
        // terminal. Same defined() guards as the existing arms: builds without
        // these constants (Windows) simply never arm them, and
        // restoreSignalHandlers() hands each signal back via the prev map.
        if (defined('SIGTERM')) {
            $this->installProgramSignal(SIGTERM, function (): void {
                $this->stopProgram(SIGTERM);
            });
        }
        if (defined('SIGHUP')) {
            $this->installProgramSignal(SIGHUP, function (): void {
                $this->stopProgram(SIGHUP);
            });
        }
        if (defined('SIGWINCH')) {
            $this->installProgramSignal(SIGWINCH, function (): void {
                $size = $this->tty->size();
                $this->send(new WindowSizeMsg($size['cols'], $size['rows']));
            });
        }
        // Ctrl-Z (SIGTSTP) → emit SuspendMsg via send() so the
        // dispatcher runs the actual suspend/resume cycle inside the
        // event loop.
        if (defined('SIGTSTP')) {
            $this->installProgramSignal(SIGTSTP, function (): void {
                $this->send(new SuspendMsg());
            });
        }
        // SIGCONT can fire spuriously (kill -CONT $$) — turn it into a
        // ResumeMsg so models that care can re-emit state. While a real
        // stop is in flight it belongs to that cycle instead: the latch
        // lets at most one Resume through per suspend (sugar-core-014),
        // whichever wake path — this handler or the re-setup code below
        // — gets there first, because the stop already tore the terminal
        // down and re-raised it, so an extra Resume here would either
        // duplicate the code path's or beat it with an unsynced one.
        if (defined('SIGCONT') === true) {
            $this->installProgramSignal(SIGCONT, function (): void {
                if ($this->suspendStopPending && $this->suspendResumeIssued) {
                    return; // this stop's single Resume already went out
                }
                if ($this->suspendStopPending) {
                    $this->suspendResumeIssued = true;
                }
                $this->send(new ResumeMsg());
            });
        }
    }

    /**
     * Install one of the Program's own handlers, remembering the handler it
     * displaces (the FIRST one, if run() ever installs twice) so
     * {@see restoreSignalHandlers()} can put it back.
     */
    private function installProgramSignal(int $signo, \Closure $handler): void
    {
        if (!array_key_exists($signo, $this->prevProgramSignalHandlers)) {
            // sugar-core-034 (RUN-13): an unknown predecessor is recorded as
            // null, never guessed as SIG_DFL — restoring SIG_DFL over a host
            // handler we never saw (and could not read) clobbers someone
            // else's signal answer. restoreSignalHandlers() leaves our
            // handler in place when the predecessor is unknown: a retained
            // handler on ancient pcntl builds beats a fabricated default.
            $this->prevProgramSignalHandlers[$signo] = function_exists('pcntl_signal_get_handler')
                ? pcntl_signal_get_handler($signo)
                : null;
        }
        pcntl_signal($signo, $handler);
        $this->armSignalPump();
    }

    /**
     * Counterpart of {@see installSignalHandlers()}: hand every signal back
     * to the handler it had before run(), and put async delivery back the
     * way it was. Without this the handler closures (bound to `$this`) kept
     * the whole Program reachable after run() returned, and a second Program
     * in the same process inherited the first one's SIGINT/SIGWINCH answers.
     */
    /**
     * Windows has no pcntl: Ctrl+C outside raw mode and Ctrl+Break killed
     * php.exe outright, skipping restore() and leaving the console in VT
     * input, no echo, UTF-8 code page. PHP 8's CLI ctrl handler runs the
     * callback on the main thread at the next VM safe point, so it can take
     * the same cooperative stop path SIGINT uses. (Raw mode delivers Ctrl+C
     * as the 0x03 key, so inside the TUI this is the Ctrl+Break arm.)
     */
    private function installWindowsCtrlHandler(): void
    {
        if (\PHP_OS_FAMILY !== 'Windows' || !\function_exists('sapi_windows_set_ctrl_handler')) {
            return;
        }
        $handler = function (int $event): void {
            $this->stopProgram();
        };
        if (@\sapi_windows_set_ctrl_handler($handler, true)) {
            $this->windowsCtrlHandler = $handler;
        }
    }

    private function restoreSignalHandlers(): void
    {
        if ($this->windowsCtrlHandler !== null) {
            @\sapi_windows_set_ctrl_handler($this->windowsCtrlHandler, false);
            $this->windowsCtrlHandler = null;
        }
        if ($this->prevProgramSignalHandlers !== [] && function_exists('pcntl_signal')) {
            foreach ($this->prevProgramSignalHandlers as $signo => $prev) {
                if ($prev === null) {
                    // Unknown predecessor (sugar-core-034 RUN-13): refuse to
                    // guess — leaving our handler installed is the honest
                    // no-op; SIG_DFL here would clobber an unreadable host one.
                    continue;
                }
                pcntl_signal($signo, $prev);
            }
        }
        $this->prevProgramSignalHandlers = [];
        if ($this->prevAsyncSignals !== null && function_exists('pcntl_async_signals')) {
            pcntl_async_signals($this->prevAsyncSignals);
        }
        $this->prevAsyncSignals = null;
        $this->asyncSignals = false;
    }

    /**
     * Resolve the subscription set the model currently wants.
     *
     * An explicit `subscriptions:` closure on ProgramOptions wins (it can wrap
     * or override the model's own declaration). Otherwise we honor the model
     * directly — {@see Model::subscriptions()} is a required interface method,
     * so a model that declares a tick must get it started without every
     * consumer having to hand-wire the closure. Models that don't subscribe
     * use the {@see SubscriptionCapable} trait and return null → empty set.
     */
    /**
     * Not cached per model identity: the set is re-walked on every update
     * cycle. A cache keyed on identity served stale subscriptions when a
     * model's children changed without a new identity (commit 8093ee2d9, after
     * a Codex P2 review), so the re-read is the correctness choice and the
     * planned cache is dropped. The walk is O(nodes) per message; the per-node
     * SIGNATURE recompute (ksort+json_encode) that used to ride along on every
     * dispatch is now what sugar-core-017 caches beside the arm — see
     * {@see reconcileSubscriptions()} — so a steady subscription recomputes
     * nothing while the tree re-read (the correctness choice) stays intact.
     */
    private function wantedSubscriptions(): ?Subscriptions
    {
        // The ProgramOptions closure (when set) sees the ROOT — it is an
        // app-level override. The model route follows the ACTIVE model:
        // a pushed screen's subscriptions are consulted while it is on
        // top, and the base layer's resume when it is popped
        // (lib-reviews-1102 M11 — root-only consultation made nested
        // subscription declarations structurally dead).
        return $this->options->subscriptions !== null
            ? ($this->options->subscriptions)($this->model)
            : $this->collectSubscriptions($this->activeModel());
    }

    /**
     * Gather subscriptions declared anywhere in the active model tree
     * (sugar-core-015): the model itself plus, for a {@see Composite},
     * every child (recursively — children may themselves compose), and for
     * a {@see Panes} root, every pane's model. Before the fix the reconcile
     * walk consulted the ROOT only, so `SubscriptionCapable` on a non-root
     * model was structurally dead: the child's tick could never arm.
     * Ids are unique across the whole tree — a collision is the named
     * duplicate refusal in {@see reconcileSubscriptions()}.
     */
    private function collectSubscriptions(Model $model): ?Subscriptions
    {
        $list = [];
        $collect = function (Model $node) use (&$collect, &$list): void {
            $subs = $node->subscriptions();
            if ($subs !== null) {
                foreach ($subs->all() as $sub) {
                    $list[] = $sub;
                }
            }
            if ($node instanceof Composite) {
                foreach ($node->children() as $child) {
                    $collect($child);
                }
            } elseif ($node instanceof Panes) {
                foreach ($node->panes() as $pane) {
                    $collect($pane->model);
                }
            } elseif ($node instanceof RootModelWithScreenStack
                && $node->screens()->isEmpty()
                && $node->currentModel !== null
            ) {
                // With no screen pushed the root is the active model, and its
                // base layer is the live one: walk it, or its subscriptions
                // never start (the root itself declares none).
                $collect($node->currentModel);
            }
        };
        $collect($model);
        return $list === [] ? null : new Subscriptions($list);
    }

    /**
     * Re-evaluate the model's wanted subscriptions and reconcile against the
     * active set. Called every update cycle, so the hot path — a model that
     * wants no subscriptions and has none active — must stay allocation-free:
     * skip entirely rather than building an empty {@see Subscriptions} just to
     * diff it against nothing.
     */
    private function reconcileWantedSubscriptions(): void
    {
        $wanted = $this->wantedSubscriptions();
        if ($wanted === null && $this->activeSubscriptions === []) {
            return;
        }
        $this->reconcileSubscriptions($wanted ?? new Subscriptions());
    }

    /**
     * Diff the currently-active subscriptions against the wanted set
     * and reconcile: cancel any not in $wanted, start any new ones.
     * Re-registration under the same id reconciles by signature, not by
     * blind skip (sugar-core-009): kind+params+producer identical keeps the
     * live arm untouched; any difference stops the old arm and arms the new
     * one, so a model can retune an interval or swap a producer without an
     * explicit unregister. A model that rebuilds fresh closures on every
     * update cycle therefore re-arms every cycle (its timer restarts) — hold
     * the Subscription stable when a steady cadence matters. Each arm stores
     * the signature it was started with (sugar-core-017): the arm side of the
     * diff is read from that store, and a wanted Subscription that IS the
     * stored object re-uses it, so the stable idiom recomputes no signature per
     * dispatched message. Two live ids in one batch are a named refusal, not a
     * silent dead arm.
     */
    private function reconcileSubscriptions(Subscriptions $wanted): void
    {
        /** @var array<string, string> $signatures */
        $signatures = [];
        foreach ($wanted->all() as $sub) {
            if (isset($signatures[$sub->id])) {
                throw new \InvalidArgumentException(Lang::t('program.subscription_duplicate_id', ['id' => $sub->id]));
            }
            $arm = $this->activeSubscriptions[$sub->id] ?? null;
            // sugar-core-017: the "hold the Subscription stable" idiom
            // re-declares the SAME object every cycle. Subscription is fully
            // readonly, so identity already means the signature is unchanged —
            // re-use the arm's stored signature and skip ksort+json_encode
            // entirely. An immutable Msg dispatch over a steady subscription
            // therefore recomputes nothing on either side of the diff.
            if ($arm !== null && $arm[1] === $sub) {
                $signatures[$sub->id] = $arm[2];
                continue; // same id, same object: the live arm stays put
            }
            $signature = $this->subscriptionSignature($sub);
            $signatures[$sub->id] = $signature;
            // Arm side read from the store (never recomputed): a rebuilt object
            // with an identical signature still keeps the live arm untouched.
            if ($arm !== null && $arm[2] === $signature) {
                continue; // same id, same signature: the live arm stays put
            }
            if ($arm !== null) {
                $this->cancelSubscriptionArm($arm); // retune: stop-old, then arm-new
                // sugar-core-034: drop the record BEFORE arming. A throwing
                // startSubscription must not leave the cancelled dead arm in
                // the store, where a later reconcile of the same subscription
                // would mistake its cached signature for a live one.
                unset($this->activeSubscriptions[$sub->id]);
            }
            $this->activeSubscriptions[$sub->id] = [$this->startSubscription($sub), $sub, $signature];
        }
        // Cancel subscriptions that are no longer wanted.
        foreach ($this->activeSubscriptions as $id => $arm) {
            if (!isset($signatures[$id])) {
                $this->cancelSubscriptionArm($arm);
                unset($this->activeSubscriptions[$id]);
            }
        }
    }

    /**
     * Tear down one live arm from {@see $activeSubscriptions} — signal
     * subscriptions restore their displaced handler, timers get cancelled.
     *
     * @param array{0: mixed, 1: Subscription, 2: non-empty-string} $arm
     */
    private function cancelSubscriptionArm(array $arm): void
    {
        [$timer, $sub] = $arm;
        if ($sub->kind === Kind::Signal) {
            $this->cancelSignalSubscription($sub);
        } else {
            $this->loop->cancelTimer($timer);
        }
    }

    /**
     * Reconcile identity for sugar-core-009: kind + params digest +
     * producer object id. Closures carry no value equality, so a rebuilt
     * producer is (correctly) a different subscription by design.
     *
     * @return non-empty-string
     */
    private function subscriptionSignature(Subscription $sub): string
    {
        $params = $sub->params;
        ksort($params);
        $encoded = json_encode($params);
        if ($encoded === false) {
            $encoded = serialize(array_map(
                static fn ($v) => is_scalar($v) || $v === null ? $v : gettype($v),
                $params,
            ));
        }
        return $sub->kind->name . '|' . $encoded . '|' . spl_object_id($sub->produce);
    }

    /**
     * Start a subscription and return its timer handle.
     *
     * @return \React\EventLoop\TimerInterface
     */
    private function startSubscription(Subscription $sub): mixed
    {
        return match ($sub->kind) {
            Kind::Tick => $this->loop->addPeriodicTimer(
                $this->periodicInterval($sub, 'seconds', null),
                function () use ($sub): void {
                    $msg = $this->userProduce($sub->produce);
                    if ($msg !== null) {
                        $this->dispatch($msg);
                    }
                },
            ),
            Kind::Key => $this->loop->addPeriodicTimer(
                $this->periodicInterval($sub, 'interval', 0.1),
                function () use ($sub): void {
                    $msg = $this->userProduce($sub->produce);
                    if ($msg !== null) {
                        $this->dispatch($msg);
                    }
                },
            ),
            Kind::Signal => $this->installSignalSubscription($sub),
            Kind::Custom => $this->loop->addPeriodicTimer(
                $this->periodicInterval($sub, 'interval', 1.0),
                function () use ($sub): void {
                    $msg = $this->userProduce($sub->produce);
                    if ($msg !== null) {
                        $this->dispatch($msg);
                    }
                },
            ),
        };
    }

    /**
     * Validate a periodic-interval parameter before arming (sugar-core-009).
     * A missing key yields the kind's documented default; a present-but-bad
     * value (non-numeric, zero, negative) is a named refusal — before the
     * fix a zero/negative `seconds` produced a busy-spin the user could not
     * switch off, and a hand-built Tick without `seconds` only surfaced as
     * an undefined-index notice feeding addPeriodicTimer(null).
     */
    private function periodicInterval(Subscription $sub, string $key, ?float $default): float
    {
        $value = $sub->params[$key] ?? null;
        if ($value === null && !array_key_exists($key, $sub->params)) {
            if ($default !== null) {
                return $default;
            }
            throw new \InvalidArgumentException(Lang::t('program.subscription_interval_invalid', [
                'id'    => $sub->id,
                'param' => $key,
            ]));
        }
        if (!is_numeric($value) || (float) $value <= 0) {
            throw new \InvalidArgumentException(Lang::t('program.subscription_interval_invalid', [
                'id'    => $sub->id,
                'param' => $key,
            ]));
        }
        return (float) $value;
    }

    /**
     * Install a signal handler for the given subscription.
     *
     * Signal subscriptions have no loop timer — they fire via `pcntl_signal`.
     * One dispatcher per signo fans out to every live subscriber
     * (sugar-core-017): a second subscriber previously displaced the first,
     * and the first's cancel hand then restored the pre-first handler over
     * the survivor. The dispatcher records the real predecessor at install
     * time; {@see cancelSignalSubscription()} hands it back only when the
     * LAST subscriber cancels. A missing/absurd signo is a named
     * InvalidArgumentException (the old `?? 0` arm silently subscribed to
     * signal 0 — kill -0 delivers nothing, so the subscription was dead on
     * arrival with no trace); a build without pcntl refuses the WHOLE install
     * — registering a subscriber the dispatcher could never reach would fake
     * a signal source, the same honesty sc-02/sc-10 established for suspend.
     *
     * @return null (there is no timer handle to cancel; cancellation is by Subscription identity)
     */
    private function installSignalSubscription(Subscription $sub): mixed
    {
        $signo = $sub->params['signo'] ?? null;
        if (!\is_int($signo) || $signo < 1) {
            throw new \InvalidArgumentException(Lang::t('program.signal_signo_missing', ['id' => $sub->id]));
        }
        if (!function_exists('pcntl_signal')) {
            return null; // named whole-install refusal (sugar-core-017, sc-02/10 posture)
        }
        if (!isset($this->signalSubscriptions[$signo])) {
            // The dispatcher displaces whatever is installed NOW — record
            // exactly that, or null when it cannot be read (RUN-13).
            $prev = function_exists('pcntl_signal_get_handler')
                ? pcntl_signal_get_handler($signo)
                : null;
            $this->signalSubscriptions[$signo] = ['prev' => $prev, 'subs' => []];
            pcntl_signal($signo, function (int $delivered): void {
                foreach ($this->signalSubscriptions[$delivered]['subs'] ?? [] as $subscriber) {
                    $msg = $this->userProduce($subscriber->produce);
                    if ($msg !== null) {
                        $this->dispatch($msg);
                    }
                }
            });
        }
        $this->signalSubscriptions[$signo]['subs'][] = $sub;
        $this->armSignalPump();
        return null;
    }

    /**
     * Cancel a signal subscription: drop it from the signo's live set. While
     * any sibling remains, the dispatcher stays installed and keeps firing
     * for them (sugar-core-017); only the last cancel restores the recorded
     * predecessor — and an unrecordable predecessor is never guessed at
     * (sugar-core-034 RUN-13).
     */
    private function cancelSignalSubscription(Subscription $sub): void
    {
        $signo = $sub->params['signo'] ?? null;
        if (!\is_int($signo) || !isset($this->signalSubscriptions[$signo])) {
            // Nothing installed through us (or an un-installable signo that
            // could never have been installed) — no-op.
            return;
        }
        $entry = $this->signalSubscriptions[$signo];
        $rest  = array_values(array_filter(
            $entry['subs'],
            static fn (Subscription $s): bool => $s !== $sub,
        ));
        if ($rest !== []) {
            $this->signalSubscriptions[$signo] = ['prev' => $entry['prev'], 'subs' => $rest];
            return; // a sibling still answers this signo — leave the dispatcher up
        }
        unset($this->signalSubscriptions[$signo]);
        if ($entry['prev'] === null) {
            return; // unknown predecessor: refuse to fabricate SIG_DFL
        }
        if (function_exists('pcntl_signal')) {
            pcntl_signal($signo, $entry['prev']);
        }
    }

    /**
     * Cancel all active subscriptions. Called during teardown.
     */
    private function cancelAllSubscriptions(): void
    {
        foreach ($this->activeSubscriptions as [$timer, $activeSub]) {
            if ($activeSub->kind === Kind::Signal) {
                $this->cancelSignalSubscription($activeSub);
            } else {
                $this->loop->cancelTimer($timer);
            }
        }
        $this->activeSubscriptions = [];
    }

    /**
     * Drain and execute the lifecycle Cmds queued anywhere in the
     * current model tree, then clear them for the next cycle.
     *
     * The walk itself lives on {@see Composite::drainPendingCmds()} —
     * one home, whole tree: a nested subtree's mount Cmd::quit(),
     * exec, or worker runs exactly like a root-level one.
     */
    private function drainCompositePendingCmds(): void
    {
        if (!$this->model instanceof Composite) {
            return;
        }
        [$cleared, $cmds] = $this->model->drainPendingCmds();
        if ($cmds === []) {
            return;
        }
        $this->model = $cleared;
        foreach ($cmds as $cmd) {
            $this->scheduleCmd($cmd);
        }
    }
}
