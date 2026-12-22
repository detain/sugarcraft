<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Forms\Spinner\Spinner;
use SugarCraft\Style\Style;

/**
 * The parent's live view of every delegated run this session has heard
 * about: run id → {@see AgentLiveState}, and the parent's Task tool-call id →
 * the runs hung under that row (Appendix P §4.5, step P-B2).
 *
 * DELIBERATELY MUTABLE, like the live tool-event inbox and the
 * {@see \SugarCraft\Code\Agents\AgentManager} that `Chat` already mutates
 * from its event arms: the frames arrive through `update()`, the renderer
 * reads them in `view()`, and a copy per `mutate()` clone would drop every
 * beat that landed on a clone the screen no longer shows. Only `update()`
 * paths write it ({@see apply()}, {@see advance()}); `view()` only reads.
 *
 * THE CLOCK IS STATE TOO. {@see advance()} reads the injected clock and
 * stores the result; {@see now()} and {@see spinnerFrame()} only return what
 * was stored. So a frame is a pure function of the registry's contents — the
 * render never reads a clock — and a test that injects its own clock pins
 * the spinner glyph and every elapsed figure.
 *
 * Finished runs stay (their line is part of the Task row) until there are
 * more than {@see MAX_FINISHED} of them, when the oldest finished ones go.
 *
 * WHAT A FRAME READ. The registry is shared by every tab of a workspace, so a
 * parked tab's pump tick advances the clock the foreground frame reads from.
 * Repainting the foreground on every such tick costs a full frame for nothing
 * when that frame showed nothing that moves with the clock. So the App
 * brackets its paint with {@see beginPaint()} and {@see endPaint()}, and the
 * reads in between note what the frame depended on: the run set (by
 * {@see $version}), and the clock's second. {@see paintedIsStale()}
 * then answers whether a later tick moved any of them. The spinner and the
 * elapsed figures that move by themselves are not notes of the frame:
 * {@see AnimatedCells} keeps those and repaints them alone.
 *
 * A frame's clock reads count only when they could have reached the screen:
 * when the registry held a run still going, or when the frame showed a turn
 * in progress (its figures run on this clock whether or not any agent is
 * delegated). A frame that showed only settled runs can
 * read {@see now()} freely (several renderers read
 * it before they know whether anything live is among their rows) without
 * turning every tick into a repaint. The strip's linger check uses
 * {@see passed()}, a threshold read that only goes stale when its answer
 * flips.
 */
final class AgentLiveRegistry
{
    /** Finished runs kept for their rows before the oldest are forgotten. */
    public const MAX_FINISHED = 256;

    /**
     * a11y-F5: the same spinner for a terminal negotiated down to the ASCII
     * colour profile — braille dots are not a glyph such a terminal is on-
     * record to draw, so there the frame cycle is the classic four-stroke
     * `|/-\`. Readers take the set through {@see spinnerGlyph()}, never by
     * indexing {@see brailleFrames()} directly.
     */
    public const SPINNER_ASCII = ['|', '/', '-', '\\'];

    /**
     * Milliseconds per spinner frame: the period of the one animation clock
     * ({@see \SugarCraft\Code\Chat\AnimationClock::TICK_SECONDS}), so every
     * tick turns the glyph by one step.
     */
    public const SPINNER_FRAME_MS = 100;

    /**
     * Reduced-motion switch (review rv-a11y-4): when on, {@see nextFrame()}
     * answers one static frame and the spinner glyph never advances, while
     * elapsed-seconds movement still repaints. Gated HERE rather than at the
     * readers because every surface that draws the spinner (the transcript
     * renderer, the activity line) takes its glyph from {@see spinnerGlyph()}
     * over {@see spinnerFrame()} — zeroing the index makes them all static at
     * once.
     *
     * THE LAUNCH WIRE-UP LANDED (rv1014 FX1): `Bootstrap::chat()` reads
     * `CANDY_CODE_REDUCED_MOTION` (values `1`, `true`, `yes`, like this app's
     * other truthy env reads) exactly once on the shared launch funnel and
     * calls {@see self::setStaticSpinner()} with the verdict — the same change
     * tabulated the variable in docs/ENVIRONMENT.md, as the env-roster drift
     * guard demands. The read stays OUT of this class: a library-state holder
     * that sniffed its own environment could not be driven from tests that
     * want a deterministic answer. The C-TUI-6.i screen-reader door is the
     * one settings read that DOES reach this gate — via
     * {@see self::staticSpinner()} over {@see ScreenReaderMode::enabled()},
     * never a sniff inside the frame maths — because the accessibility
     * setting is exactly a presentation fact about how this session draws.
     */
    private static bool $staticSpinner = false;

    /** @var \WeakMap<object, self>|null */
    private static ?\WeakMap $owned = null;

    /** Whether a paint is in progress, so reads are noted ({@see beginPaint()}). */
    private static bool $painting = false;

    /** Counts paints; a registry's notes belong to the paint whose number they carry. */
    private static int $paintNumber = 0;

    /** Whether the paint showed a turn in progress, which makes every clock read it made visible. */
    private static bool $paintedTurn = false;

    /**
     * The registries the last paint read, each holding its own notes.
     *
     * @var \WeakMap<self, true>|null
     */
    private static ?\WeakMap $paintedRegistries = null;

    /**
     * Bumped by every fold that changes the run set or a run's state, so a
     * paint can tell whether the runs it drew are still the runs held.
     */
    private int $version = 0;

    /** The paint the notes below belong to ({@see $paintNumber}). */
    private int $notesPaint = 0;

    /** {@see $version} as the paint read the runs, or null when it did not read them. */
    private ?int $paintedVersion = null;

    /** {@see now()} as the paint read it, or null when it did not. */
    private ?float $paintedNow = null;

    /** Whether a run was still going when the paint ended, so its clock reads were visible. */
    private bool $paintedLive = false;

    /** The earliest {@see passed()} deadline the paint saw as not yet passed. */
    private ?float $paintedPending = null;

    /** The latest {@see passed()} deadline the paint saw as passed. */
    private ?float $paintedPassed = null;

    /** @var array<string, AgentLiveState> run id → state, oldest first */
    private array $states = [];

    /** @var array<string, list<string>> parent call id → run ids, in arrival order */
    private array $byCall = [];

    /**
     * Run id → the clock as of that run's last ACCEPTED fold (stamped where
     * {@see apply()} writes a state, so stale and no-move frames refresh
     * nothing). Recorded state, never a clock read: this is what
     * {@see \SugarCraft\Code\Agents\Live\RunLiveness::idleSeconds()} measures
     * against {@see now()} without a timer of its own (A1).
     *
     * @var array<string, float>
     */
    private array $lastBeatAt = [];

    /**
     * The workspace's preset-colour resolver (P-AGENT.a): a run name → the
     * colour word its preset declares, or null when the name is off-roster
     * or declares none. Seeded once at build time
     * ({@see setColorResolver()}); {@see apply()} threads it into every
     * fold so a run carries its colour from the first frame seen.
     *
     * @var (\Closure(string): ?string)|null
     */
    private ?\Closure $colorResolver = null;

    private float $now;

    private int $spinnerFrame = 0;

    /** The clock when the spinner last stepped. */
    private float $steppedAt;

    /**
     * @param \Closure(): float $clock seconds
     */
    private function __construct(private readonly \Closure $clock)
    {
        $this->now = ($clock)();
        $this->steppedAt = $this->now;
    }

    /**
     * @param (\Closure(): float)|null $clock seconds; null is microtime(true)
     */
    public static function new(?\Closure $clock = null): self
    {
        return new self($clock ?? static fn (): float => microtime(true));
    }

    /**
     * The registry belonging to $owner, made on first ask and gone with it.
     *
     * How a `Chat` with no workspace-registered registry keeps one without a
     * constructor slot of its own: it asks with an object every one of its
     * `mutate()` clones shares by identity (its live tool-event inbox), so
     * every clone reads the same registry and a new session's Chat a fresh
     * one. $clock applies only when the registry is made here.
     *
     * @param (\Closure(): float)|null $clock
     */
    public static function of(object $owner, ?\Closure $clock = null): self
    {
        self::$owned ??= new \WeakMap();

        return self::$owned[$owner] ??= self::new($clock);
    }

    /**
     * Seed the preset-colour resolver (P-AGENT.a). Build-time only, like the
     * clock in {@see new()}: this writes the one field that never moves after
     * the workspace is made, so it returns $this for the seeding chain in
     * {@see \SugarCraft\Code\Cli\Bootstrap::workspace()}, which is why it is a `set*`, not a `with*()` (S-X06).
     *
     * @param (\Closure(string): ?string)|null $resolver name → declared colour word
     */
    public function setColorResolver(?\Closure $resolver): self
    {
        $this->colorResolver = $resolver;

        return $this;
    }

    /**
     * Fold one frame into its run. A queued member's placeholder is replaced
     * by the run's own state the moment a non-queued frame for the same Task
     * call arrives.
     */
    public function apply(SubAgentActivity $activity): void
    {
        $current = $this->states[$activity->id] ?? null;
        $next = $current === null
            ? AgentLiveState::fromActivity($activity, $this->now, $this->colorResolver)
            : $current->apply($activity, $this->now, $this->colorResolver);
        if ($next === $current) {
            return;
        }

        $this->states[$activity->id] = $next;
        $this->lastBeatAt[$activity->id] = $this->now;
        $this->version++;
        if ($next->parentCallId !== '') {
            $ids = $this->byCall[$next->parentCallId] ?? [];
            // A Task call runs one delegation. A NEW run under a call whose
            // runs have all finished means the provider reused the call id
            // (some number their calls per turn), and the old runs are not
            // this row's story.
            if ($current === null && $ids !== [] && $this->allFinished($ids)) {
                $ids = [];
            }
            if (!in_array($activity->id, $ids, true)) {
                $ids[] = $activity->id;
            }
            if ($activity->op !== SubAgentActivity::OP_QUEUED) {
                $queued = SubAgentActivity::queuedId($next->parentCallId);
                if ($queued !== $activity->id && isset($this->states[$queued])) {
                    unset($this->states[$queued]);
                    unset($this->lastBeatAt[$queued]);
                    $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== $queued));
                }
            }
            $this->byCall[$next->parentCallId] = $ids;
        }

        if ($next->isFinished()) {
            $this->evictFinished();
        }
    }

    /**
     * Replace how finished run $finished->id ended with the end $finished
     * reports, keeping WHEN it ended, so its linger does not restart. For a
     * run whose end was synthesized because its own `finished` frame had not
     * come ({@see OrphanedRuns}), when that frame turns up after all; a run
     * not finished, or unknown, is left alone.
     */
    public function amendEnd(SubAgentActivity $finished): void
    {
        $current = $this->states[$finished->id] ?? null;
        if ($current === null) {
            return;
        }
        $next = $current->withEnd($finished);
        if ($next === $current) {
            return;
        }

        $this->states[$finished->id] = $next;
        $this->version++;
    }

    /**
     * Note whether the process behind background run $id has stopped giving
     * signs of life. Only the poll that reads its session knows, and a run
     * nobody can vouch for must not keep the animation clock going for good.
     */
    public function noteStalled(string $id, bool $stalled): void
    {
        $current = $this->states[$id] ?? null;
        $next = $current?->withStalled($stalled);
        if ($next !== $current && $next !== null) {
            $this->states[$id] = $next;
            $this->version++;
        }
    }

    /**
     * Fold a run of frames — what one pump tick drained — in order.
     *
     * @param iterable<SubAgentActivity> $activities
     */
    public function applyBatch(iterable $activities): void
    {
        foreach ($activities as $activity) {
            $this->apply($activity);
        }
    }

    /**
     * The runs hung under one Task row, in the order they first reported.
     *
     * @return list<AgentLiveState>
     */
    public function forCall(string $parentCallId): array
    {
        $this->noteRunsRead();
        $states = [];
        foreach ($this->byCall[$parentCallId] ?? [] as $id) {
            if (isset($this->states[$id])) {
                $states[] = $this->states[$id];
            }
        }

        return $states;
    }

    public function get(string $id): ?AgentLiveState
    {
        $this->noteRunsRead();

        return $this->states[$id] ?? null;
    }

    /** @return list<AgentLiveState> every run known, oldest first */
    public function all(): array
    {
        $this->noteRunsRead();

        return array_values($this->states);
    }

    /**
     * The runs belonging to one parent session (P-AGENT.a). A null
     * $sessionId is the unscoped answer — every run, exactly {@see all()} —
     * which is what the server host and every not-yet-scoped reader pass, so
     * the web agent tree never sees a filter. A real id answers only runs
     * whose frames carried that `parentSessionId`: a legacy run that carried
     * none stays invisible to a scoped view and visible to the unscoped one.
     *
     * @return list<AgentLiveState>
     */
    public function forSession(?string $sessionId): array
    {
        if ($sessionId === null) {
            return $this->all();
        }

        $this->noteRunsRead();
        $states = [];
        foreach ($this->states as $state) {
            if ($state->parentSessionId === $sessionId) {
                $states[] = $state;
            }
        }

        return $states;
    }

    /**
     * Read the clock: the next frame's elapsed figures and spinner glyph.
     * Called from `update()` on the live pump's tick, never from `view()`.
     *
     * @return bool whether anything a frame shows moved
     */
    public function advance(): bool
    {
        $now = ($this->clock)();
        $frame = $this->nextFrame($now);
        $moved = $frame !== $this->spinnerFrame || (int) $now !== (int) $this->now;
        $this->now = $now;
        $this->spinnerFrame = $frame;

        return $moved;
    }

    /** The clock as of the last {@see advance()}, seconds. */
    public function now(): float
    {
        if (self::$painting) {
            $this->notesForThisPaint()->paintedNow = $this->now;
        }

        return $this->now;
    }

    /**
     * Whether the clock, as of the last {@see advance()}, is past $deadline.
     *
     * The threshold form of {@see now()} for a reader that only compares the
     * clock with a fixed moment, such as the strip's linger check. During a
     * paint it notes the answer rather than the clock, so the frame goes
     * stale only when the answer flips ({@see paintedIsStale()}), not on
     * every tick.
     */
    public function passed(float $deadline): bool
    {
        $passed = $this->now > $deadline;
        if (self::$painting) {
            $notes = $this->notesForThisPaint();
            if ($passed) {
                $notes->paintedPassed = max($notes->paintedPassed ?? $deadline, $deadline);
            } else {
                $notes->paintedPending = min($notes->paintedPending ?? $deadline, $deadline);
            }
        }

        return $passed;
    }

    /**
     * The clock as of the run's last ACCEPTED fold — the stamp
     * {@see \SugarCraft\Code\Agents\Live\RunLiveness::idleSeconds()} measures
     * against — or null for an unknown or evicted run. A stale or replayed
     * frame does NOT refresh it: the fold that writes no state records no
     * beat, exactly the semantics the state map already keeps.
     */
    public function lastBeatAt(string $id): ?float
    {
        $this->noteRunsRead();

        return $this->lastBeatAt[$id] ?? null;
    }

    /** Index into {@see brailleFrames()} as of the last {@see advance()}. */
    public function spinnerFrame(): int
    {
        return $this->spinnerFrame;
    }

    /**
     * The stored clock for a reader whose figure moves by itself
     * ({@see AnimatedCells}): unlike {@see now()} it does not tie the whole
     * frame to the clock.
     */
    public function animatedNow(): float
    {
        return $this->now;
    }

    /**
     * Start noting what the frame about to be rendered reads from every
     * registry. Called by the App right before it renders; the notes of the
     * previous paint are dropped, because the new frame replaces that one.
     *
     * @param bool $turnShown whether the frame shows a turn in progress, whose
     *        spinner and elapsed figures read the clock with no run going
     */
    public static function beginPaint(bool $turnShown = false): void
    {
        self::$painting = true;
        self::$paintNumber++;
        self::$paintedTurn = $turnShown;
        self::$paintedRegistries = new \WeakMap();
    }

    /**
     * Stop noting reads. Records, per registry whose clock the frame read,
     * whether a run was still going: outside a turn in progress, only then
     * could a clock value have reached the screen.
     */
    public static function endPaint(): void
    {
        self::$painting = false;
        foreach (self::$paintedRegistries ?? [] as $registry => $_) {
            if ($registry->paintedNow !== null) {
                $registry->paintedLive = $registry->hasRunGoing();
            }
        }
    }

    /**
     * Whether something the last paint read from a registry has moved since:
     * the run set it drew, a {@see passed()} answer, or, when the frame could
     * show the clock (a run still going, or a turn in progress), the clock
     * value or spinner frame it used. False when nothing was painted yet.
     */
    public static function paintedIsStale(): bool
    {
        foreach (self::$paintedRegistries ?? [] as $registry => $_) {
            if ($registry->movedSincePaint()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The frame set the ambient color profile can draw: the ASCII cycle under
     * {@see ColorProfile::Ascii}, the braille dots otherwise (a11y-F5).
     *
     * This is NOT an environment sniff inside the registry — the profile is
     * latched process-wide at launch by `Tui\Renderer::applyAmbientColorProfile()`
     * and is null on pipes and in golden runs, so the default answer stays
     * braille and existing capture pins are byte-identical. A test drives both
     * profiles by calling `Style::setDefaultProfile()` directly, the same
     * contract that keeps the reduced-motion env read out of this class.
     *
     * @return list<string>
     */
    public static function spinnerFrames(): array
    {
        return Style::getDefaultProfile() === ColorProfile::Ascii ? self::SPINNER_ASCII : self::brailleFrames();
    }

    /**
     * The braille "dots" cycle, in order. S-U09 (R15): the frame vocabulary is
     * defined once, by sugar-forms' default {@see Spinner} style; only the
     * ASCII fallback and the cadence ({@see SPINNER_FRAME_MS}) are this app's own.
     *
     * @return list<string>
     */
    public static function brailleFrames(): array
    {
        return Spinner::frames();
    }

    /**
     * The glyph for spinner index $frame in the active frame set. The stored
     * index is a mod over {@see brailleFrames()}; the ASCII set is shorter and wraps
     * on its own count, so every reader must take the glyph through here
     * rather than index a const directly. While the App paints, the answer is
     * the placeholder {@see AnimatedCells} turns into the current glyph.
     */
    public static function spinnerGlyph(int $frame): string
    {
        return AnimatedCells::spinner() ?? self::glyphAt($frame);
    }

    /** The glyph itself, also during a paint ({@see AnimatedCells::resolve()} puts it in). */
    public static function glyphAt(int $frame): string
    {
        $frames = self::spinnerFrames();
        $count = count($frames);

        return $frames[((($frame % $count) + $count) % $count)];
    }

    /** During a paint, note the run set the frame is drawn from. */
    private function noteRunsRead(): void
    {
        if (self::$painting) {
            $this->notesForThisPaint()->paintedVersion = $this->version;
        }
    }

    /** This registry, with its notes reset when they belong to an earlier paint. */
    private function notesForThisPaint(): self
    {
        if ($this->notesPaint !== self::$paintNumber) {
            $this->notesPaint = self::$paintNumber;
            $this->paintedVersion = null;
            $this->paintedNow = null;
            $this->paintedLive = false;
            $this->paintedPending = null;
            $this->paintedPassed = null;
            self::$paintedRegistries ??= new \WeakMap();
            self::$paintedRegistries[$this] = true;
        }

        return $this;
    }

    private function movedSincePaint(): bool
    {
        if ($this->paintedVersion !== null && $this->paintedVersion !== $this->version) {
            return true;
        }
        if (($this->paintedPending !== null && $this->now > $this->paintedPending)
            || ($this->paintedPassed !== null && $this->now <= $this->paintedPassed)) {
            return true;
        }
        if (!$this->paintedLive && !self::$paintedTurn) {
            return false;
        }

        // Whole seconds: every figure drawn from the clock prints them.
        return $this->paintedNow !== null && (int) $this->paintedNow !== (int) $this->now;
    }

    /** Whether any run is queued or running, and shows signs of life. */
    public function hasRunGoing(): bool
    {
        foreach ($this->states as $state) {
            if ($state->isGoing()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $ids
     */
    private function allFinished(array $ids): bool
    {
        foreach ($ids as $id) {
            if (isset($this->states[$id]) && !$this->states[$id]->isFinished()) {
                return false;
            }
        }

        return true;
    }

    /**
     * One step on when a frame's time has gone by since the last one. Counted
     * per step and not read off the clock: a tick comes every frame's time
     * give or take a few milliseconds, and a glyph taken from the time of day
     * would stand still on one tick and skip a step on the next. The quarter
     * off lets such a tick count, and still holds a second tab's pump, which
     * moves the same clock in between, to the one cadence.
     */
    private function nextFrame(float $now): int
    {
        if (self::staticSpinner()) {
            return 0;
        }
        if (abs($now - $this->steppedAt) * 1000 < self::SPINNER_FRAME_MS * 0.75) {
            return $this->spinnerFrame;
        }
        $this->steppedAt = $now;

        return ($this->spinnerFrame + 1) % count(self::brailleFrames());
    }

    /**
     * Turn the static spinner on or off ({@see $staticSpinner} for why and for
     * the launch wire-up this waits on). Process-wide: the spinner is one
     * presentation fact about the terminal, not per-run state.
     */
    public static function setStaticSpinner(bool $static): void
    {
        self::$staticSpinner = $static;
    }

    /**
     * Whether the spinner is pinned to its first frame (see
     * {@see setStaticSpinner()}): on when the launch switch was set OR the
     * `screenReader` setting is on — the door is {@see ScreenReaderMode},
     * whose settings memo makes this cheap on the per-frame path
     * (C-TUI-6.i).
     */
    public static function staticSpinner(): bool
    {
        return self::$staticSpinner || ScreenReaderMode::enabled();
    }

    private function evictFinished(): void
    {
        $finished = array_keys(array_filter($this->states, static fn (AgentLiveState $s): bool => $s->isFinished()));
        $excess = count($finished) - self::MAX_FINISHED;
        for ($i = 0; $i < $excess; $i++) {
            $id = $finished[$i];
            $call = $this->states[$id]->parentCallId;
            unset($this->states[$id]);
            unset($this->lastBeatAt[$id]);
            if (isset($this->byCall[$call])) {
                $left = array_values(array_filter($this->byCall[$call], static fn (string $other): bool => $other !== $id));
                if ($left === []) {
                    unset($this->byCall[$call]);
                } else {
                    $this->byCall[$call] = $left;
                }
            }
        }
    }
}
