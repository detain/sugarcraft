<?php

declare(strict_types=1);

namespace SugarCraft\Testing;

use RuntimeException;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\ExecRequest;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\ColorProfileMsg;
use SugarCraft\Core\Msg\EnvMsg;
use SugarCraft\Core\Msg\InterruptMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Core\Msg\SuspendMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\PrintMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\RawMsg;
use SugarCraft\Core\SequenceMsg;
use SugarCraft\Core\TickHandle;
use SugarCraft\Core\TickRequest;
use SugarCraft\Core\WindowSizeRequest;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Testing\Clock\VirtualClock;

/**
 * Drives a {@see Program} (or bare Model) with scripted input, deterministically.
 *
 * ProgramSimulator wraps a Program and allows enqueuing messages via
 * {@see addMsgs()}, then drains the queue via {@see run()} which invokes
 * init(), update(), and view() in sequence — without touching real
 * stdin/stdout or installing signal handlers.
 *
 * Upstream-antecedented (charmbracelet/teatest Tester) but first-party
 * hardened — see docs/MATCHUPS.md.
 *
 * Control-layer parity: messages are routed through the interception
 * ladder {@see Program::dispatch()} uses for the control messages listed
 * below, so a model never sees what the runtime would have swallowed.
 * The mirror is partial: AsyncCmd and SubscriptionsMsg are
 * NOT intercepted here (they fall through to update(), where production
 * would never show them), the ScreenStackPushed/Popped root-model routing
 * and a wrapped Program's ProgramOptions::$filter are not applied at all,
 * and {@see SuspendMsg} is dropped outright rather than delivered as the
 * runtime delivers it. See the README "Simulation subset" section.
 *  - {@see BatchMsg} / {@see SequenceMsg} — their Cmd closures are executed
 *    (through the cmd-runner hooks, so they are captured like any cmd) and
 *    the messages they return are dispatched; the batch itself never reaches
 *    update(). The simulator runs both strictly in list order; production
 *    Batch schedules its cmds through the loop's tick queue, so if a model
 *    depends on Batch-vs-Sequence scheduling differences, test that on a
 *    real Program, not here.
 *  - {@see TickRequest} — under the DEFAULT arm (no clock set) its produce
 *    closure fires IMMEDIATELY: the requested delay is not simulated and
 *    nothing is armed on a loop. Arm a {@see VirtualClock} with
 *    {@see withVirtualClock()} and the delay IS simulated on virtual time:
 *    each request is scheduled at now+delay and the producers fire in
 *    due-instant order once the sent queue drains (ties break by schedule
 *    sequence). Repeated-tick stand-ins live in {@see ScriptedInput::ticks()}.
 *  - {@see RawMsg} / {@see PrintMsg} — appended verbatim to the output
 *    stream ({@see TestResult::$output}); the model is not updated and no
 *    frame is rendered for them, matching the runtime's side-channel.
 *  - {@see ExecRequest} — THROWS. Exec suspends the real terminal; the
 *    simulator has none to hand over. A test that exercises exec belongs at
 *    the ProcessExecutor/integration layer, not the TEA-unit layer.
 *  - {@see SuspendMsg} — DROPPED, a divergence from the runtime: real
 *    Program::dispatch() delivers it to update() and later emits ResumeMsg;
 *    the simulator emits neither, so Ctrl-Z-aware models cannot exercise
 *    suspend/resume under it.
 *  - {@see QuitMsg} / {@see InterruptMsg} — the drain STOPS, and these
 *    messages never reach the model (exactly what Program does); messages
 *    still queued behind the stop are dropped and counted in
 *    {@see TestResult::$droppedAfterStop}.
 *
 * The runtime's startup trio (WindowSizeMsg, EnvMsg, ColorProfileMsg, which
 * Program dispatches BEFORE init()) is NOT emitted by default. Opt in with
 * {@see withWindowSize()}, {@see withEnvironment()}, and
 * {@see withColorProfile()} to replay it — a model whose behavior depends
 * on those messages (palette, width veto) is only testable with them armed.
 *
 * The fake-cmd runner hook lets tests decide the message injected for each
 * command; to skip the commands' side effects entirely, also opt out of
 * execution with {@see withRealCmdRunner(false)}.
 *
 * Clone discipline (enforced): the with*() configuration setters CLONE and
 * must be called BEFORE any message is queued. addMsgs() MUTATES the handle
 * and marks it sent; a with*() call on a handle that has already sent throws
 * RuntimeException instead of silently cloning away the queued messages.
 * Configure first, then addMsgs — or addMsgs on a throwaway handle only if
 * you never reconfigure it (see tests/ControlParitySimulatorTest.php for
 * the pinned contract).
 *
 * @see Assertions::assertGoldenAnsi() for snapshot assertions
 */
final class ProgramSimulator
{
    /** @var list<Msg> */
    private array $queue = [];

    /** @var list<\Closure> */
    private array $capturedCmds = [];

    /** @var string */
    private string $outputBytes = '';

    /** Safety bound on update-legs per drained message chain (see pump()). */
    private const MAX_CYCLES = 10_000;

    /**
     * Hard ceiling on pump() queue iterations (any message processed, not
     * just update legs) — see pump(): the Batch/Sequence/TickRequest legs
     * continue before the update-leg cycle counter, so a producer that
     * re-enqueues forever never touches MAX_CYCLES.
     */
    private const MAX_PUMP_ITERATIONS = 100_000;

    /**
     * Ceiling on ticks fired by one run()'s virtual-clock drain — a tick
     * whose produced message's update re-arms a zero-delay tick would
     * otherwise spin the drain with both pump bounds untouched (each fire
     * rides a fresh pump call). Mirrors MAX_CYCLES' "named throw, not a
     * hang" contract.
     */
    private const MAX_TICKS = 10_000;

    private ?\Closure $fakeCmdRunner = null;

    /** Set once a QuitMsg/InterruptMsg has been intercepted mid-drain. */
    private bool $stopped = false;

    /**
     * Armed virtual clock (null = the default immediate-fire TickRequest
     * arm). Owned by the caller: {@see run()} never resets it, so a test
     * that wants byte-reproducible time across two runs passes a FRESH
     * clock per run — the simulator only moves it forward as ticks fall due.
     */
    private ?VirtualClock $clock = null;

    /**
     * Ticks scheduled under an armed clock, pending their due instant.
     *
     * @var list<array{dueAt: float, seq: int, produce: \Closure, handle: ?TickHandle}>
     */
    private array $scheduledTicks = [];

    /** Tie-breaker for ticks sharing one dueAt; reset with each run(). */
    private int $tickSeq = 0;

    /** Ticks fired by the current run's drain (bounds the re-arming loop). */
    private int $ticksFired = 0;

    /** Messages skipped because the drain had already stopped. */
    private int $dropped = 0;

    /** Set by addMsgs(): with*() configuration must happen before it. */
    private bool $hasSent = false;

    /** When false, run() keeps only output bytes — no per-frame view() list. */
    private bool $captureFrames = true;

    /** Cap on TestResult::$frames (null = uncapped, every frame kept); armed via withFrameCap(). */
    private ?int $frameCap = null;

    /** Frames evicted by the cap on the current run — counted, never silently lost. Reset per run(). */
    private int $droppedFrames = 0;

    /**
     * When true, executes cmds and threads their returned messages through
     * update(). When false, captures cmds but does NOT execute them (safe
     * deterministic mode). Defaults to true (execute mode) for backward
     * compatibility with existing tests.
     */
    private bool $executeCmds = true;

    /** Startup-trio opt-ins (null = not armed; see class docblock). */
    private ?WindowSizeMsg $startupSize = null;

    private ?EnvMsg $startupEnv = null;

    private ?ColorProfileMsg $startupProfile = null;

    /**
     * @param Program $program The program under simulation.
     *
     * Note: PHP's readonly keyword prevents re-assignment of this property,
     * but does NOT prevent internal mutation of the Program or its model.
     * The model is safe to read but may be modified by update() calls
     * during run().
     */
    private function __construct(
        private readonly Program $program,
    ) {}

    /**
     * Factory — wrap a Program or a bare Model for testing.
     *
     * A bare {@see Model} is convenient for behavior tests that only
     * exercise init/update/view and don't need to configure runtime
     * {@see ProgramOptions}; it is wrapped in a default {@see Program}
     * (no I/O happens because the simulator never calls Program::run()).
     */
    public static function new(Model|Program $program): self
    {
        if ($program instanceof Model) {
            $program = new Program($program);
        }

        return new self($program);
    }

    /**
     * @deprecated use {@see new()} — mirrors the sugar-core factory spelling
     *             (AGENTS.md: factories are `::new()`, never `::for()`).
     */
    public static function for(Model|Program $program): self
    {
        return self::new($program);
    }

    /**
     * Enqueue messages for the {@see run()} cycle, mutating this handle.
     *
     * Mutates and returns $this: the queue lives on this instance, so the
     * handle you configured is the handle you run. The with*() configuration
     * setters CLONE — call them BEFORE the first addMsgs(), or reconfigure a
     * fresh handle (the class docblock states the enforced discipline).
     *
     * @return $this
     */
    public function addMsgs(Msg ...$msgs): self
    {
        foreach ($msgs as $msg) {
            $this->queue[] = $msg;
        }
        $this->hasSent = true;

        return $this;
    }

    /**
     * Guard for every with*() setter: configuration after sending is a named
     * throw, not a silent queue loss (see class docblock clone discipline).
     */
    private function assertConfigureBeforeSend(): void
    {
        if ($this->hasSent) {
            throw new \RuntimeException(Lang::t('simulator.configure_after_send'));
        }
    }

    /**
     * Install a fake runner that decides the message injected for each Cmd.
     *
     * The supplied closure receives each captured Cmd (\Closure) and may
     * return a Msg to inject, or null to skip. Naming caveat: the fake does
     * NOT stop execution by itself — the real Cmd closure still runs for
     * its side effects under the default execute mode. Pair with
     * {@see withRealCmdRunner(false)} for capture-without-executing
     * determinism.
     *
     * Clones — throws RuntimeException if this handle has already sent
     * (addMsgs): configure first, then queue.
     *
     * @param \Closure(\Closure): ?Msg $runner
     * @return self
     */
    public function withFakeCmdRunner(\Closure $runner): self
    {
        $this->assertConfigureBeforeSend();

        $sim = clone $this;
        $sim->fakeCmdRunner = $runner;
        return $sim;
    }

    /**
     * Opt-out of cmd execution for deterministic capture-only mode.
     *
     * By default (or when called with true), cmds are executed and their
     * returned messages are threaded through update(). When called with
     * false, cmds are captured but NOT executed — this is the safe,
     * deterministic mode that avoids side effects from sync cmds.
     * {@see captureCmds()} is the direct spelling of the false arm.
     *
     * Clones — throws RuntimeException on an already-sent handle; configure first.
     *
     * @param bool $execute Pass false to capture without executing
     * @return self
     */
    public function withRealCmdRunner(bool $execute): self
    {
        $this->assertConfigureBeforeSend();

        $sim = clone $this;
        $sim->executeCmds = $execute;
        return $sim;
    }

    /**
     * Capture-only arm in one call: every cmd emitted during the run lands
     * in the result's cmds list but nothing executes — the direct spelling
     * of withRealCmdRunner(false), side-effect-free by construction.
     *
     * Clones — throws RuntimeException on an already-sent handle; configure first.
     *
     * @return self
     */
    public function captureCmds(): self
    {
        $this->assertConfigureBeforeSend();

        $sim = clone $this;
        $sim->executeCmds = false;
        return $sim;
    }

    /**
     * Capture without executing AND substitute each cmd's result, in one
     * clone: the pair withFakeCmdRunner($onCmd) + withRealCmdRunner(false).
     * The closure receives the cmd — and only the cmd; it must not invoke
     * it, since nothing here executes — and returns the message to inject
     * in place of whatever the real cmd would have produced.
     *
     * Clones — throws RuntimeException on an already-sent handle; configure first.
     *
     * @param \Closure(\Closure): ?Msg $onCmd
     * @return self
     */
    public function withCmdCapture(\Closure $onCmd): self
    {
        $this->assertConfigureBeforeSend();

        $sim = clone $this;
        $sim->fakeCmdRunner = $onCmd;
        $sim->executeCmds   = false;
        return $sim;
    }

    /**
     * Control per-frame retention in TestResult::$frames.
     *
     * A run retains BOTH the accumulated output bytes and every view()
     * frame, so a ~10,000-message soak against a full-screen model holds
     * roughly twice the rendered bytes. withFrameCapture(false) keeps
     * output — and the final view — intact while the frames list stays
     * empty, for memory-bound soak runs that assert on output only.
     *
     * Clones — throws RuntimeException on an already-sent handle; configure first.
     *
     * @param bool $capture when false, run() leaves TestResult::$frames empty
     * @return self
     */
    public function withFrameCapture(bool $capture = true): self
    {
        $this->assertConfigureBeforeSend();

        $sim = clone $this;
        $sim->captureFrames = $capture;
        return $sim;
    }

    /**
     * Bound the frame list: keep at most the newest {maxFrames} rendered frames,
     * counted into TestResult::$droppedFrames as older ones are evicted.
     *
     * Unarmed (the default) every frame is kept — byte-identical to pre-cap runs.
     * This is the middle ground between captureFrames(true) holding the whole
     * history and captureFrames(false) holding none: a long soak can assert on
     * the last handful of frames without the array growing without bound, the
     * same bounded-accumulation law the graphics decoders enforce (see
     * DecodeLimits) and the reason droppedAfterStop counts rather than lets
     * messages vanish silently. Eviction keeps the NEWEST N because debugging
     * a soak reads the tail of a run, never its head.
     *
     * Evictions are counted, never silent: every frame dropped by the cap
     * raises droppedFrames on the result, so a pin that expects N frames and
     * silently receives the wrong ones stays red.
     *
     * @param int $maxFrames Frames retained after each append (>= 1).
     * @throws RuntimeException If the cap is below 1.
     * @return self
     */
    public function withFrameCap(int $maxFrames): self
    {
        $this->assertConfigureBeforeSend();

        if ($maxFrames < 1) {
            throw new RuntimeException(Lang::t('simulator.frame_cap_invalid', ['max' => $maxFrames]));
        }

        $sim = clone $this;
        $sim->frameCap = $maxFrames;

        return $sim;
    }

    /**
     * Arm a {@see VirtualClock} so {@see TickRequest} delays are simulated
     * instead of fired immediately.
     *
     * Disarmed (the default, and every pre-existing call site byte-for-byte)
     * the pump fires each tick's produce closure the moment the drain
     * reaches it. Armed, the request is scheduled at now+seconds and the
     * producers fire in due-instant order once the sent queue has drained —
     * the whole timeline advances without a single microsecond of wall time
     * (E646's enabler: animation-cadence tests never race the CI scheduler).
     * A tick whose {@see TickHandle} is cancelled — before scheduling or
     * between scheduling and its due instant — never runs its producer,
     * matching how Program::dispatch() drops cancelled armings and
     * disarms pending timers.
     *
     * The clock is caller-owned and never reset by run(); the drain only
     * ever moves it FORWARD, to the earliest pending dueAt.
     *
     * Clones — throws RuntimeException on an already-sent handle; configure first.
     */
    public function withVirtualClock(VirtualClock $clock): self
    {
        $this->assertConfigureBeforeSend();

        $sim = clone $this;
        $sim->clock = $clock;
        return $sim;
    }

    /**
     * Arm the startup WindowSizeMsg (dispatched before init(), like Program).
     *
     * Clones — throws RuntimeException on an already-sent handle; configure first.
     */
    public function withWindowSize(int $cols, int $rows): self
    {
        $this->assertConfigureBeforeSend();

        $sim = clone $this;
        $sim->startupSize = new WindowSizeMsg($cols, $rows);
        return $sim;
    }

    /**
     * Arm the startup EnvMsg (dispatched before init(), like Program).
     *
     * Clones — throws RuntimeException on an already-sent handle; configure first.
     */
    public function withEnvironment(array $vars): self
    {
        $this->assertConfigureBeforeSend();

        $sim = clone $this;
        $sim->startupEnv = new EnvMsg($vars);
        return $sim;
    }

    /**
     * Arm the startup ColorProfileMsg (dispatched before init(), like
     * Program) — the message candy-top's color veto keys off.
     *
     * Clones — throws RuntimeException on an already-sent handle; configure first.
     */
    public function withColorProfile(ColorProfile $profile): self
    {
        $this->assertConfigureBeforeSend();

        $sim = clone $this;
        $sim->startupProfile = new ColorProfileMsg($profile);
        return $sim;
    }

    /**
     * Drain the message queue, running init/update/view in sequence.
     *
     * The program loop is not used — we call the Model's methods directly
     * so tests remain deterministic and side-effect-free. Routing matches
     * {@see Program::dispatch()}: control messages (Batch, Sequence,
     * TickRequest, Raw, Print, Suspend, Quit, Interrupt) are intercepted
     * and never reach the model; Quit/Interrupt end the drain early.
     * ExecRequest throws (see class docblock).
     *
     * Subscriptions stand in for the runtime's timers as clock-free
     * producers:
     * each one fires once after init() and once after every {@see addMsgs()}
     * message, and what it produces is delivered right then, before the next
     * sent message — the runtime delivers every subscription message it
     * produces, so none may be dropped here either. Messages a subscription
     * produces do not themselves fire subscriptions again: a subscription
     * that produces on every call would otherwise never let run() return,
     * where the runtime spaces those fires out by its interval.
     *
     * run() is repeatable: every call replays init() and the sent messages
     * from the Program's model, and nothing a previous run produced leaks
     * into the next. An armed virtual clock is the one caller-owned piece
     * of state that keeps moving — pass a fresh {@see VirtualClock} per run
     * for byte-reproducible timelines.
     *
     * Memory shape: a run retains every view() frame AND the concatenated
     * output bytes — worst case roughly twice the rendered bytes on a
     * full-screen soak; {@see withFrameCapture()} trades the frame list
     * away and keeps only the output, while {@see withFrameCap()} is the
     * bounded middle: the newest N frames, every eviction counted into
     * TestResult::$droppedFrames.
     *
     * @return TestResult
     */
    public function run(): TestResult
    {
        $this->capturedCmds = [];
        $this->outputBytes  = '';
        $this->stopped      = false;
        $this->dropped      = 0;
        $this->scheduledTicks = [];
        $this->tickSeq        = 0;
        $this->ticksFired     = 0;
        $this->droppedFrames  = 0;
        $frames             = [];

        // We use a simplified approach: just call init/update/view directly.
        $model = $this->getModelFromProgram();

        // Startup trio, before init() — exactly what Program::run() dispatches
        // first, but only when armed (default: nothing, historical behavior).
        foreach ([$this->startupSize, $this->startupEnv, $this->startupProfile] as $startupMsg) {
            if ($startupMsg === null) {
                continue;
            }

            $model = $this->pump($model, $startupMsg, $frames);
        }

        // Call init() once at startup and thread any produced message.
        $initCmd = $model->init();
        $initMsg = $this->runCmd($initCmd);
        if ($initMsg !== null) {
            $model = $this->pump($model, $initMsg, $frames);
        }

        // Fire subscriptions once after init to collect startup messages.
        $model = $this->fireSubscriptions($model, $frames);

        // Process the sent messages in order; subscriptions fire after each.
        foreach ($this->queue as $msg) {
            if ($this->stopped) {
                $this->dropped++;
                continue;
            }

            $model = $this->pump($model, $msg, $frames);
            if (!$this->stopped) {
                $model = $this->fireSubscriptions($model, $frames);
            }
        }

        // Fire everything the armed clock scheduled, in due-instant order.
        // Disarmed this is a no-op: the TickRequest leg never enqueues.
        $model = $this->drainScheduledTicks($model, $frames);

        // Final view call.
        $finalView = '';
        if ($model instanceof Model) {
            $finalViewResult = $model->view();
            $finalView = is_string($finalViewResult) ? $finalViewResult : '';
            $this->recordFrame($frames, $finalView);
        }

        return new TestResult(
            model: $model,
            view: $finalView,
            cmds: $this->capturedCmds,
            output: $this->outputBytes,
            frames: $frames,
            droppedAfterStop: $this->dropped,
            droppedFrames: $this->droppedFrames,
        );
    }

    /**
     * Fire every subscription the model currently wants and deliver what
     * they produce through the dispatch pump, in subscription order.
     *
     * The set is read once, from the model as it stands now; the produced
     * messages are then applied in turn. They are applied here rather than
     * appended to the addMsgs() queue: a fixed-length drain of that queue left
     * them unprocessed, and the queue outlived run(), so the next run()
     * replayed them on top of its own.
     *
     * @param list<string> $frames
     */
    private function fireSubscriptions(Model $model, array &$frames): Model
    {
        foreach ($this->pumpSubscriptions($model) as $msg) {
            if ($this->stopped) {
                $this->dropped++;
                continue;
            }

            $model = $this->pump($model, $msg, $frames);
        }

        return $model;
    }

    /**
     * Invoke each subscription's produce closure once and collect the
     * messages they return.
     *
     * A throwing produce() aborts the whole run — per-subscription isolation
     * (one bad producer must not poison its siblings) is deliberately NOT
     * mirrored from any runtime behavior: the simulator has no production
     * precedent for swallowing producer faults, and a loud abort beats a
     * silently partial subscription round.
     *
     * @param Model $model
     * @return list<Msg>
     */
    private function pumpSubscriptions(Model $model): array
    {
        $subs = $model->subscriptions();
        if ($subs === null) {
            return [];
        }

        $produced = [];
        foreach ($subs->all() as $subscription) {
            $msg = ($subscription->produce)();
            if ($msg !== null) {
                $produced[] = $msg;
            }
        }

        return $produced;
    }

    /**
     * The dispatch() ladder, simulator edition: intercept the control
     * messages enumerated in the class docblock, as {@see Program::dispatch()}
     * does for those, and run ordinary messages through update() — draining
     * whatever the update's cmd (or a batch member) produces, iteratively,
     * through this same pump. The mirror is partial: see the class docblock
     * and the README "Simulation subset" section for what is NOT intercepted.
     *
     * Two bounds guard the drain, both fixed throws naming themselves: the
     * update-leg cycle counter (self::MAX_CYCLES = 10,000) catches models
     * that produce a cmd on every update; a queue-iteration ceiling
     * (self::MAX_PUMP_ITERATIONS = 100,000) catches legs that never reach
     * an update at all — a Batch/Sequence member or TickRequest producer
     * whose result re-enqueues forever would otherwise spin the loop with
     * the cycle counter untouched.
     *
     * @param list<string> $frames view() outputs collected across the run
     */
    private function pump(Model $model, Msg $msg, array &$frames): Model
    {
        $pending    = [$msg];
        $cycles     = 0;
        $iterations = 0;

        while ($pending !== []) {
            if (++$iterations > self::MAX_PUMP_ITERATIONS) {
                throw new RuntimeException(
                    Lang::t('simulator.pump_overflow', ['max' => self::MAX_PUMP_ITERATIONS])
                );
            }

            if ($this->stopped) {
                $this->dropped += count($pending);
                break;
            }

            $msg = array_shift($pending);

            if ($msg instanceof BatchMsg || $msg instanceof SequenceMsg) {
                // The runtime never feeds a batch to the model: its members
                // are scheduled as cmds. Run them through the same cmd hooks
                // so capture/execute semantics apply, threading results.
                foreach ($msg->cmds as $cmd) {
                    if (!$cmd instanceof \Closure) {
                        throw new RuntimeException(Lang::t('simulator.batch_member_not_closure', [
                            'class' => $msg::class,
                            'type' => get_debug_type($cmd),
                        ]));
                    }

                    $produced = $this->runCmd($cmd);
                    if ($produced !== null) {
                        $pending[] = $produced;
                    }
                }

                continue;
            }

            if ($msg instanceof TickRequest) {
                // A tick cancelled before it reached the loop never arms, so
                // its produce closure never runs (Program::dispatch does the same).
                if ($msg->handle?->isCancelled()) {
                    continue;
                }

                if ($this->clock === null) {
                    // Disarmed (the default, pre-clock byte-identical): the
                    // request fires immediately and its result dispatches
                    // like any message (Program::dispatch recurses the same
                    // way from inside its one-shot timer).
                    $produced = ($msg->produce)();
                    if ($produced !== null) {
                        $pending[] = $produced;
                    }

                    continue;
                }

                // Armed: the delay is simulated — schedule at now+seconds,
                // fire in due order from run()'s drain. A non-finite or
                // negative delay cannot be placed on the timeline, so it
                // throws by name; the disarmed arm never reads seconds, so
                // pre-existing scripts keep their byte-identical behavior.
                if (!is_finite($msg->seconds) || $msg->seconds < 0.0) {
                    throw new RuntimeException(Lang::t('simulator.tick_delay_invalid', [
                        'seconds' => var_export($msg->seconds, true),
                    ]));
                }

                $this->scheduledTicks[] = [
                    'dueAt'   => $this->clock->now() + $msg->seconds,
                    'seq'     => $this->tickSeq++,
                    'produce' => $msg->produce,
                    'handle'  => $msg->handle,
                ];
                continue;
            }

            if ($msg instanceof WindowSizeRequest) {
                // Cmd::windowSize() is resolved by Program against its own
                // size; the simulator's size is the armed startup size. Without
                // one there is no size to report, so refuse by name instead of
                // handing the sentinel to update().
                if ($this->startupSize === null) {
                    throw new RuntimeException(Lang::t('simulator.window_size_unarmed'));
                }
                $pending[] = $this->startupSize;
                continue;
            }

            if ($msg instanceof RawMsg) {
                // Side-channel: bytes verbatim, no model touch, no frame.
                $this->outputBytes .= $msg->bytes;
                continue;
            }

            if ($msg instanceof PrintMsg) {
                $this->outputBytes .= $msg->text . "\n";
                continue;
            }

            if ($msg instanceof ExecRequest) {
                throw new RuntimeException(Lang::t('simulator.exec_unsupported'));
            }

            if ($msg instanceof SuspendMsg) {
                // DIVERGENCE from the runtime, not parity: Program delivers
                // SuspendMsg to update() and later emits ResumeMsg. The
                // simulator has no terminal to hand over and no signal
                // plumbing, so it drops the message and emits neither.
                continue;
            }

            if ($msg instanceof QuitMsg || $msg instanceof InterruptMsg) {
                $this->stopped = true;
                $this->dropped += count($pending);
                break;
            }

            // Ordinary message: the update leg.
            if ($cycles++ > self::MAX_CYCLES) {
                throw new RuntimeException(
                    Lang::t('simulator.cmd_loop_overflow', ['max' => self::MAX_CYCLES])
                );
            }

            [$model, $cmd] = $model->update($msg);

            // Capture view output after each update.
            $viewOutput = $model->view();
            if (is_string($viewOutput)) {
                $this->outputBytes .= $viewOutput;
                $this->recordFrame($frames, $viewOutput);
            }

            $producedMsg = $this->runCmd($cmd);
            if ($producedMsg !== null) {
                $pending[] = $producedMsg;
            }
        }

        return $model;
    }

    /**
     * Sole frame recorder: every append to TestResult::$frames routes here,
     * so capture (all-or-nothing) and cap (newest N) compose in one place.
     *
     * With a cap armed, the oldest overflow frames are spliced off the front
     * and counted into droppedFrames — eviction is observable, never a silent
     * loss (the droppedAfterStop discipline, applied to frames). The raw
     * output bytes stay complete regardless: the cap bounds only the frame
     * list, so output-based pins are untouched by arming it.
     */
    private function recordFrame(array &$frames, string $view): void
    {
        if (!$this->captureFrames) {
            return;
        }

        $frames[] = $view;

        $cap = $this->frameCap;
        if ($cap !== null && count($frames) > $cap) {
            $evicted = count($frames) - $cap;
            array_splice($frames, 0, $evicted);
            $this->droppedFrames += $evicted;
        }
    }

    /**
     * Run() tail for an armed clock: fire every scheduled tick in
     * due-instant order, jumping virtual time to each earliest dueAt, and
     * pump what each producer returns exactly like any other message.
     *
     * Ordering mirrors the runtime, not the queue: Program::dispatch arms a
     * loop timer per request and the loop decides firing by deadline; here
     * the deadline IS the clock, so two ticks scheduled 10s-then-1s apart
     * fire 1s-then-10s — the list-order-vs-due-order asymmetry a test pins.
     * Ticks sharing a dueAt fire in schedule order (seq tie-break; PHP 8
     * sorts are stable). A handle cancelled between scheduling and the drain
     * is dropped at the top of the next round — the disarm-a-pending-timer
     * half of {@see TickHandle}'s contract, mirrored the way the pre-schedule
     * check mirrors the never-arm half — and it never pulls virtual time to
     * its abandoned due instant.
     *
     * Produced messages pump (and may schedule further ticks, which join
     * this same drain); they do NOT re-fire subscriptions — the roster
     * fires per sent message only (see run()), matching what cmd-produced
     * messages already do. When a Quit/Interrupt has stopped the drain,
     * ticks still pending are counted into droppedAfterStop rather than
     * vanishing silently, matching the queued-message law.
     *
     * @param list<string> $frames
     */
    private function drainScheduledTicks(Model $model, array &$frames): Model
    {
        while (true) {
            // Disarm pending cancelled ticks first (the runtime's loop-timer
            // cancellation): a cancelled tick must not drag virtual time to
            // its due instant just to be dropped there.
            $this->scheduledTicks = array_values(array_filter(
                $this->scheduledTicks,
                static fn (array $tick): bool => $tick['handle']?->isCancelled() !== true,
            ));

            if ($this->scheduledTicks === []) {
                break;
            }

            if ($this->stopped) {
                $this->dropped += count($this->scheduledTicks);
                $this->scheduledTicks = [];
                break;
            }

            usort(
                $this->scheduledTicks,
                static fn (array $a, array $b): int => [$a['dueAt'], $a['seq']] <=> [$b['dueAt'], $b['seq']],
            );

            $earliest = $this->scheduledTicks[0]['dueAt'];
            $this->clock?->advanceTo($earliest);
            $now = $this->clock?->now() ?? $earliest;

            $due  = [];
            $rest = [];
            foreach ($this->scheduledTicks as $tick) {
                if ($tick['dueAt'] <= $now) {
                    $due[] = $tick;
                } else {
                    $rest[] = $tick;
                }
            }
            $this->scheduledTicks = $rest;

            foreach ($due as $tick) {
                if (++$this->ticksFired > self::MAX_TICKS) {
                    throw new RuntimeException(
                        Lang::t('simulator.tick_overflow', ['max' => self::MAX_TICKS])
                    );
                }

                $produced = ($tick['produce'])();
                if ($produced !== null) {
                    $model = $this->pump($model, $produced, $frames);
                }
            }
        }

        return $model;
    }

    /**
     * Extract the model from a Program instance.
     *
     * Uses the Program's public {@see Program::model()} accessor rather than
     * Reflection. Not `getModel()`: that is a deprecated delegating alias
     * sugar-core keeps only for external callers, and the harness must not be
     * the reason it lingers (guarded by tests/DeprecatedCoreApiUsageTest.php).
     *
     * @return Model
     */
    private function getModelFromProgram(): Model
    {
        return $this->program->model();
    }

    /**
     * Run a Cmd (closure) and return any produced message.
     *
     * @param \Closure|null $cmd
     * @return ?Msg The message produced by the cmd, or null
     */
    private function runCmd(?\Closure $cmd): ?Msg
    {
        if ($cmd === null) {
            return null;
        }

        if ($this->fakeCmdRunner !== null) {
            $this->capturedCmds[] = $cmd;
            // Execute the cmd for side effects, then let fakeRunner inject a msg.
            if ($this->executeCmds === true) {
                $cmd();
            }
            return ($this->fakeCmdRunner)($cmd);
        }

        // Capture the cmd (for inspection) and optionally execute.
        $this->capturedCmds[] = $cmd;

        if ($this->executeCmds === false) {
            // Capture-only mode: don't execute side-effecting cmds.
            return null;
        }

        // Execute the cmd and return any produced message.
        return $cmd();
    }
}
