<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

use SugarCraft\Core\Cmd;
use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Core\Util\Width;

/**
 * E-03: GIF player as a SugarCraft Model driven by an ABSOLUTE schedule.
 * Loads every frame up-front (the decoder caps at 256); frame k is due at
 * `anchor + C[k]` where C is the prefix sum of the frame periods (modulo one
 * cycle of total length T), and each TickMsg re-arms the loop for the NEXT
 * frame's deadline — `max(nextDue - now, MIN_TICK_CS)` — never a fresh copy
 * of the CURRENT frame's delay. While the elapsed position resolves to a
 * frame OTHER than the one on screen the table stays absolute from the
 * kickoff origin: an overrun costs lateness, not drift, and the tick skips
 * straight to its landing frame (the ArtLoop philosophy — on that path the
 * displayed frame is a total function of elapsed time). The table DOES
 * rescale at the wrap boundary, however: when the elapsed position lands
 * back inside the window of the frame already on screen — which every stall
 * of at least one full cycle does, as does a pump fired inside the current
 * window — the tick force-advances exactly ONE frame and re-anchors the
 * epoch to wall-clock now, so that frame holds a fresh full period. Post-
 * wrap the cadence (the per-lap sequence of holds) is therefore preserved
 * while the epoch is re-based, bounding the catch-up to one advance per
 * tick. The naive alternative — continuing the absolute table without re-
 * basing — was rejected because the force-advanced frame would survive only
 * the sliver of window left before its table deadline (arbitrarily short
 * partial holds at every stall boundary); the re-anchor is the shipped
 * choice and PlayerScheduleTest pins the resulting index/arm stream against
 * an independent walk. A manual step while playing re-arms the tick like the
 * resume leg and gates the tick inherited across the step (sa-S03,
 * sugar-animation-011): an early arrival inside the stepped-to frame's fresh
 * window is stale, and no-ops instead of truncating the manual hold. Before
 * E-03 the Player re-armed the current frame's full delay on every tick, so the
 * per-frame period was `delay + handling + render time` and playback
 * silently stretched under load — the docblock here used to promise
 * rate-stability the schedule did not deliver.
 *
 * E-09: rate controls are {@see withFixedFps()} (uniform 1/fps period
 * replacing the GIF delays on the same absolute schedule, mirroring chafa's
 * `anim_fps > 0 ? 1000/fps : delay` branch, tools/chafa/chafa.c:855-859) and
 * {@see withMaxSeconds()} (a final schedule deadline that quits playback;
 * bounded by the model's own clock comparison — no wall-clock timers, no
 * kill). The clock is injectable two ways (sugar-animation-015): a clock-
 * driven host stamps each tick with {@see TickMsg::$now}, and test doubles
 * drive a whole fake clock through the {@see self::restoreForScheduleMemo()}
 * entry; production reads `hrtime(true)` monotonic nanoseconds.
 *
 * E-10: a watching Player ({@see withWatch()}) re-runs its probe every
 * {@see WATCH_POLL_SECONDS} on the same self-arming tick-chain discipline
 * the schedule uses — chicle's `--watch` re-stat cycle
 * (tools/chafa/chafa.c:896-940) as an event-loop timer, never a sleep. A
 * probe that reports a new frame stream rebinds the Player in place via
 * {@see withFrames()}: index, lap counter and epoch reset with the file,
 * playback policy (preset, cadence, bounds, loops) survives — the
 * destroy-and-recreate parity chicle reaches by literally destroying the
 * media loader between files. An unbroken run of probe throws longer than
 * {@see WATCH_FAILURE_BUDGET} parks the watchdog instead of letting a
 * permanently failing probe poll forever silently (sugar-animation-026).
 *
 * sa-S04 (sugar-animation-010): a host can hand the autoplay decision to
 * the desktop reduced-motion conventions through
 * {@see self::withReducedMotionAutoplayPause()} — the ONE door that reads
 * the environment; `new()` and `init()` never do, so the library stays
 * config-free until a caller says otherwise.
 *
 * Keys: space — pause/resume.  ←/→ — manual step.  d — toggle preset.
 * q / Esc / Ctrl+C — quit (SA-P1, audit 047: the full bound set, mirroring
 * the README table — update() honors every row of it).
 */
final class Player implements Model
{
    use Mutable;

    /**
     * Floor for every scheduled tick arm, in centiseconds.  {@see Frame} is
     * public API and documents `delay 0` as "no delay specified" (the GIF
     * Graphic Control Extension's inherit-the-previous marker), so a host
     * may legitimately hand us 0 — and a 0-second arm fires as fast as the
     * loop can run: a busy-loop flood, not playback. Under E-03 the floor is
     * applied twice, both times at the scheduler: when building the period
     * table (`framePeriod()`, so zero-delay frames still get a real slot)
     * and when clamping a re-arm whose deadline already passed (so catch-up
     * skips forward at most one frame per MIN_TICK_CS slice rather than
     * spinning). sa-S09 (sugar-animation-018) moved the table leg into
     * {@see AnimationSchedule::DEFAULT_DELAY_CS} — the lib's ONE delay-0
     * policy, shared with sugar-dashboard's presenter — and this const now
     * holds the arm clamp alone, at the same value. Rejected alternative:
     * chafa's chicle loader rewrites every GIF zero to a fixed 50 ms
     * (tools/chafa/chicle-gif-loader.c:228-231) — that would fight the
     * Decoder's spec-honest inherit-previous policy.
     */
    private const MIN_TICK_CS = 1;

    /**
     * chicle's own ceiling for "--fps max" (CHICLE_ANIM_FPS_MAX,
     * chicle-options.h:60) — a cadence this fast is indistinguishable from
     * "burn frames without sleeping" behind the MIN_TICK_CS arm floor.
     */
    public const MAX_FPS = 100000.0;

    /**
     * E-10: how often a watching Player re-runs its probe, in seconds —
     * chicle's exact poll cadence for `--watch` (g_usleep(10000) at
     * tools/chafa/chafa.c:926, counted in the chafa clone @ 413b76e4d),
     * delivered here as an event-loop timer
     * instead of a sleep. Deviations from chicle, both deliberate: its
     * 250 ms backoff while the file is missing (:932) is not copied (the
     * probe owner decides what a failed stat costs; a stat(2) of a missing
     * path is cheap), and its re-decode of the file on EVERY poll because
     * "we can't rely on timestamps" (:915-916) is replaced by the host
     * probe's own change token — the recommended token is dev+ino+size+
     * mtime_ns, which catches renames-in-place and same-named rewrites a
     * coarse-mtime check would miss. The constant is only the DEFAULT:
     * since P4-3d a host may hand {@see self::withWatch()} a
     * \Closure(): float consulted at every re-arm, so a state-aware
     * schedule (candy-gifview rides the sugar-async PollingWatcher backoff
     * through it) can widen the cadence while the file stays quiet.
     */
    public const WATCH_POLL_SECONDS = 0.01;

    /**
     * sugar-animation-026: how many CONSECUTIVE probe throws a watching
     * Player tolerates before it parks the watchdog. The throw that
     * carries the count past this budget drops the probe, stops re-arming
     * the poll chain, and leaves the count on the instance for the host to
     * read ({@see self::watchParked()}) — a permanently failing probe
     * (missing file, bad closure contract, persistent DB error) is
     * otherwise indistinguishable from a quiet file and would poll at the
     * full cadence for the program's life with zero surfacing. The budget
     * counts CONSECUTIVE throws only: one answering poll heals the counter,
     * so the re-arm default for transient corruption stands untouched.
     */
    public const WATCH_FAILURE_BUDGET = 5;

    /**
     * SA-P1 (audit 013): the separator between the status core and the
     * key-hint tail. Three cells — a real gap, not a word boundary, so the
     * tail can be dropped without the core reading cramped.
     */
    private const STATUS_GAP = '   ';

    /**
     * SA-P1 (audit 013): column floor at or above which the status line
     * keeps its U+2190/U+2192 arrows. Those arrows — like the U+00B7
     * separators — are East-Asian-Ambiguous: sugar-core Width counts each
     * as one cell, but a wide-ambiguous terminal renders it as two, so the
     * English line measured ~76 cells here can reach 82 rendered. Below the
     * floor the hint tail swaps to pure-ASCII arrows (width 1 on every
     * honest terminal) before any abbreviation rung is taken — the
     * advertised 82+ "best at" width from the README.
     */
    private const STATUS_UNICODE_FLOOR = 82;

    /**
     * sa-S04 (sugar-animation-010): the explicit-negative spellings of a
     * reduced-motion preference — a carrying variable whose value is one
     * of these (case-insensitive) means "not reduced". Same vocabulary the
     * sugar-colorprofile reduced-motion polarity owns (cp-S17), mirrored
     * here so the two fleet answers cannot drift on the spellings.
     */
    private const MOTION_NEGATIVES = ['0', 'false', 'no', 'off'];

    /**
     * sa-S04: bound for one desktop-config probe read. settings.ini and
     * kdeglobals are small human-edited files; anything larger is
     * distrusted and skipped exactly like an absent one — the same cap
     * discipline as ArtLibrary::mergeManifest (no unbounded slurp).
     */
    private const MAX_CONFIG_BYTES = 65536;

    /**
     * Caller vocabulary — the whole public construction surface of the
     * Player (sugar-animation-015/-034). The six schedule-memo seams
     * (`now`, `anchor`, `lapsCarried`, `watch`, `elapsedCarried`,
     * `epochBasePos`) are NOT parameters here: they are internal wiring
     * (test clock, schedule anchoring, lap carry across a reload, watch
     * rebind, played-time carry across a re-anchor, the live epoch's
     * establishment position) and reach an instance only through
     * {@see self::restoreForScheduleMemo()} or the fluent setters, which
     * thread them via mutate(). Hosts build Players via {@see self::new()}
     * and the fluent setters. The watch-failure counter (`watchFailures`,
     * sugar-animation-026) is derived state in the same spirit: it rides
     * the `watch` seam through mutate() and starts clean at every door
     * that attaches a probe. The step tick-gate (`tickGate`, sa-S03 /
     * sugar-animation-011) is derived state in the same spirit: it rides
     * mutate() and is set only by a playing step's re-arm. The
     * playback schedule (`schedule`, an {@see AnimationSchedule}, sa-S19 /
     * sugar-animation-069, minted public by sa-S09 / sugar-animation-018)
     * is derived state in the same spirit: a pure function of (frames,
     * fixedFps) built once at the door, carried through mutate() so an
     * arrival never rebuilds it, and dropped by the two setters that move
     * those inputs.
     *
     * @param list<Frame> $frames
     * @param Preset|string $preset sugar-animation-001: the paint preset,
     *        validated AT THE DOOR — an unknown token throws the house
     *        fail-fast instead of silently rendering solid.
     * @param ?float $fixedFps E-09 uniform cadence, frames per second; null = follow GIF delays.
     * @param ?float $maxSeconds E-09 total play-time bound; playback quits at the final deadline.
     * @param ?int $loops E-02 total playthroughs allowed: null (default) plays
     *        forever — the unauthored-GIF policy of browsers and chicle, and
     *        the shape {@see Decoder::loopCount()} answers for a stream with
     *        no NETSCAPE extension; N >= 1 plays exactly N times and then
     *        quits on the tick that completes the Nth lap (libnsgif
     *        animation_complete semantics, namzug16/libnsgif gif.c:1854).
     * @param float|\Closure|null $watchInterval P3-2c/P4-3d: a positive
     *        finite float fixes the cadence; a \Closure(): float is
     *        consulted at every re-arm (its result validated AT ARM) so a
     *        state-aware schedule — a PollingWatcher backoff — rides the
     *        same seam; null keeps the chicle-parity
     *        {@see self::WATCH_POLL_SECONDS} default. Normally set through
     *        {@see self::withWatch()}'s second argument; validated here too,
     *        so the door cannot be bypassed by constructing with it.
     */
    public static function new(
        array $frames,
        int $index = 0,
        bool $paused = false,
        Preset|string $preset = Preset::SOLID,
        ?Renderer $renderer = null,
        ?float $fixedFps = null,
        ?float $maxSeconds = null,
        ?int $loops = null,
        float|\Closure|null $watchInterval = null,
    ): self {
        return new self(
            frames: $frames,
            index: $index,
            paused: $paused,
            preset: Preset::normalize($preset)->value,
            renderer: $renderer,
            fixedFps: $fixedFps,
            maxSeconds: $maxSeconds,
            loops: $loops,
            watchInterval: $watchInterval,
        );
    }

    /**
     * @internal Schedule-memo restore entry (sugar-animation-015): the one
     *             way the six derived seams reach a Player from outside the
     *             class's own reload paths. Test doubles drive a whole fake
     *             clock through it — `Player::restoreForScheduleMemo(Player::new($frames), now: ...)`
     *             — and hosts that persist a mid-flight schedule across a
     *             process boundary rehydrate it here. The caller fields ride
     *             `$base`; the seam arguments REPLACE the base's seams (this
     *             mints a memo-restored copy, it does not patch `$base`,
     *             which stays an untouched immutable value). Watch cadence
     *             validation cannot be laundered through this door: the
     *             interval rides `$base`, where {@see self::new()} or
     *             {@see self::withWatch()} already refused a bad one.
     *             The schedule table is no exception to the ride: it is
     *             derived from `$base`'s (frames, fixedFps), so the memo
     *             crosses the door unchanged (sa-S19, sugar-animation-069).
     *
     * @param ?\Closure():float $now E-09/E-03 clock seam: monotonic seconds;
     *        null (production) reads `hrtime(true) / 1e9`.
     * @param ?float $anchor E-03 absolute-schedule zero point in clock units.
     *        Derived state — the Player sets it on the first tick, on
     *        pause/resume, and on manual steps via {@see anchored()}.
     * @param int $lapsCarried E-02 playthroughs already completed before the
     *        one the schedule is inside. Derived state — only ever moved by
     *        {@see advanceSchedule()}.
     * @param ?\Closure():?array{frames: list<Frame>, loops: ?int} $watch
     *        E-10 watch seam: the probe re-run every poll; null means
     *        "nothing changed", a frame list means "reload onto it".
     * @param float $elapsedCarried SA-P6 (audit 008): play time carried
     *        across every schedule re-anchor — derived, threaded by mutate().
     * @param ?float $epochBasePos SA-P6 (audit 008): the schedule position
     *        (C[k]) the live epoch was established at — derived, threaded by
     *        mutate().
     */
    public static function restoreForScheduleMemo(
        self $base,
        ?\Closure $now = null,
        ?float $anchor = null,
        int $lapsCarried = 0,
        ?\Closure $watch = null,
        float $elapsedCarried = 0.0,
        ?float $epochBasePos = null,
    ): self {
        return new self(
            frames: $base->frames,
            index: $base->index,
            paused: $base->paused,
            preset: $base->preset,
            renderer: $base->renderer,
            fixedFps: $base->fixedFps,
            maxSeconds: $base->maxSeconds,
            loops: $base->loops,
            watchInterval: $base->watchInterval,
            fixedFpsClampedFrom: $base->fixedFpsClampedFrom,
            now: $now,
            anchor: $anchor,
            lapsCarried: $lapsCarried,
            watch: $watch,
            elapsedCarried: $elapsedCarried,
            epochBasePos: $epochBasePos,
            // sa-S19 (sugar-animation-069): the table rides the base's
            // (frames, fixedFps) — same identity, same memo. sa-S09
            // (sugar-animation-018): the memo is the public VO.
            schedule: $base->schedule,
            // sugar-animation-026: the watch seam is fully specified by
            // the `watch` argument, and its failure history with it — a
            // restored probe starts on a fresh budget.
            watchFailures: 0,
        );
    }

    /**
     * @param list<Frame> $frames
     */
    private function __construct(
        public readonly array $frames,
        public readonly int $index = 0,
        public readonly bool $paused = false,
        public readonly string $preset = Preset::SOLID,
        public readonly ?Renderer $renderer = null,
        public readonly ?float $fixedFps = null,
        public readonly ?float $maxSeconds = null,
        public readonly ?int $loops = null,
        // P3-2c/P4-3d: caller-supplied watch cadence — see the new() doc.
        // Threaded through reload paths by mutate() like any seam state.
        public readonly float|\Closure|null $watchInterval = null,
        // sugar-animation-055: announcement companion of $fixedFps — the
        // rejected request whenever the last withFixedFps() call was clamped
        // to MAX_FPS, null when the current cadence is the caller own number.
        public readonly ?float $fixedFpsClampedFrom = null,
        // The derived seams below: internal wiring, reachable only via
        // restoreForScheduleMemo()/mutate() — see the new() docblock.
        private readonly ?\Closure $now = null,
        private readonly ?float $anchor = null,
        private readonly int $lapsCarried = 0,
        private readonly ?\Closure $watch = null,
        private readonly float $elapsedCarried = 0.0,
        private readonly ?float $epochBasePos = null,
        // sa-S03 (sugar-animation-011): the arrival instant before which an
        // early tick was armed under a pre-step epoch — set by a playing
        // step to the stepped-to frame's own deadline, inert once passed.
        // Derived state, threaded by mutate(); null = ungated.
        private readonly ?float $tickGate = null,
        // sa-S19 (sugar-animation-069): the prefix-sum schedule table,
        // derived from (frames, fixedFps) alone. Unpromoted: the body
        // initializes it from the carried value or mints it once. sa-S09
        // (sugar-animation-018): the table IS the public AnimationSchedule VO.
        ?AnimationSchedule $schedule = null,
        // sugar-animation-026: consecutive probe throws at the last poll.
        // Public because a parked watchdog is worth nothing to a host that
        // cannot see WHY the polling stopped; the probe itself stays the
        // private seam state above.
        public readonly int $watchFailures = 0,
    ) {
        // sugar-animation-001: the preset door. A Player that cannot name
        // its paint preset is a wiring bug at construction time — refuse
        // the typo here instead of letting renderFrame's not-density-equals-
        // solid reading silently paint solid.
        Preset::new($this->preset);
        // sugar-animation-015: the cadence door, so `watch:` + a poisoned
        // watchInterval can no longer bypass withWatch()'s validation by
        // constructing around it. Same contract, same refusal voice.
        if (!$this->watchInterval instanceof \Closure && $this->watchInterval !== null && (!\is_finite($this->watchInterval) || $this->watchInterval <= 0.0)) {
            throw new \InvalidArgumentException('sugar-animation: Player::new() requires a positive finite poll interval (seconds) or null, got ' . $this->watchInterval . '.');
        }
        // Fail fast: a Player that cannot display its start frame is a wiring
        // bug at construction time, not a state to carry into update()/view().
        // Empty frames with index 0 stay legal — init()/view() handle them.
        $inRange = $this->frames === [] ? $this->index === 0 : ($this->index >= 0 && $this->index < count($this->frames));
        if ($inRange === false) {
            throw new \InvalidArgumentException(
                'sugar-animation: Player start index ' . $this->index . ' out of range for ' . count($this->frames) . ' frame(s)',
            );
        }
        // sa-S19 (sugar-animation-069): the table is a pure function of
        // (frames, fixedFps) — carried by mutate() it survives every
        // arrival; a null is a fresh identity or a door that moved the
        // inputs, so it is minted here, once.
        $this->schedule = $schedule ?? AnimationSchedule::fromFrames($this->frames, $this->fixedFps);
    }

    public function init(): ?\Closure
    {
        $schedule = ($this->frames === [] || $this->paused)
            ? null
            : Cmd::tick($this->framePeriod($this->index), static fn (): Msg => new TickMsg());
        if ($this->watch === null) {
            return $schedule;
        }

        return $schedule === null ? $this->armWatch() : Cmd::batch($schedule, $this->armWatch());
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg) {
            if ($msg->type === KeyType::Escape
                || ($msg->type === KeyType::Char && $msg->rune === 'q')
                || ($msg->ctrl && $msg->rune === 'c')) {
                return [$this, Cmd::quit()];
            }
            if ($msg->type === KeyType::Space) {
                if ($this->paused === false) {
                    // SA-P6 (audit 008): pausing freezes the played total
                    // into the carry and drops the epoch — everything the
                    // schedule accrued while playing survives the re-anchor,
                    // and everything after this instant is paused wall time,
                    // which the resume re-anchor folds nothing for.
                    return [$this->mutate([
                        'paused'         => true,
                        'elapsedCarried' => $this->playSeconds($this->clockNow()) ?? 0.0,
                        'anchor'         => null,
                        'epochBasePos'   => null,
                    ]), null];
                }
                // E-03: resume re-anchors the schedule so the frame shown
                // when we paused gets a FRESH full period — paused wall time
                // never accrues (the anchor is index-derived).
                $next = $this->anchored($this->index, $this->clockNow())->mutate(['paused' => false]);

                return [$next, Cmd::tick($next->framePeriod($next->index), static fn (): Msg => new TickMsg())];
            }
            if ($msg->type === KeyType::Right) {
                $n = count($this->frames);
                if ($n === 0) {
                    return [$this, null];
                }

                return $this->manualStep(($this->index + 1) % $n);
            }
            if ($msg->type === KeyType::Left) {
                $n = count($this->frames);
                if ($n === 0) {
                    return [$this, null];
                }

                return $this->manualStep(($this->index - 1 + $n) % $n);
            }
            // sugar-animation-025: the density toggle owns BARE 'd' only.
            // Kitty-decoded Ctrl+D/Alt+D arrive as Char 'd' with the modifier
            // flag set, and those presses belong to the host vocabulary.
            // (Legacy terminals encode Ctrl+D as 0x04 — a different rune that
            // never reached this arm, which is why the collision stayed
            // invisible until kitty input.)
            if ($msg->type === KeyType::Char && $msg->rune === 'd' && !$msg->ctrl && !$msg->alt) {
                return [$this->withPreset(
                    $this->preset === Preset::SOLID
                        ? Preset::DENSITY
                        : Preset::SOLID,
                ), null];
            }
        }
        if ($msg instanceof TickMsg && $this->paused === false && $this->frames !== []) {
            // sugar-animation-015(f): a clock-driven host stamps the tick with
            // its own monotonic reading; the Player's clock (the ctor seam or
            // hrtime) is only the fallback for ticks the loop armed itself.
            $now = $msg->now ?? $this->clockNow();
            // E-09: the duration bound is a position on the schedule, not a
            // wall-clock timer: no timer is armed, so a stalled loop cannot
            // overshoot silently either. SA-P6 (audit 008): the position is
            // the TOTAL played time — carried segments re-anchored away plus
            // the current one — so pausing and stepping periodically no
            // longer launder the bound; time spent paused never accrues
            // (the pause froze the carry at the pause instant).
            $played = $this->playSeconds($now);
            if ($this->maxSeconds !== null && $played !== null && $played >= $this->maxSeconds) {
                return [$this, Cmd::quit()];
            }
            return $this->advanceSchedule($now);
        }
        if ($msg instanceof WatchMsg) {
            // E-10: the poll runs while paused too — a changed file while
            // paused shows frame 0 of the NEW file on the still-paused
            // screen, which is what a watching user came here to see.
            return $this->onWatch();
        }
        if ($msg instanceof WindowSizeMsg) {
            // Re-clamp renderer to new window size, reserving one row for the
            // status line. Floor at 0: a 0-row WindowSizeMsg during a terminal
            // tear-down would otherwise feed withSize a negative row
            // limit, which it now rejects outright.
            $renderer = Renderer::new()->withSize(max(0, $msg->rows - 1), $msg->cols);
            return [$this->mutate(['renderer' => $renderer]), null];
        }
        return [$this, null];
    }

    public function view(): string
    {
        // SA-P2 (audit 034): no renderer yet means no WindowSizeMsg has ever
        // landed — the pre-fix fallback rendered the frame at its NATIVE
        // height into a terminal that cannot show it, so the first real size
        // message rearranged the whole screen (finding 019's layout jump).
        // Seed the classic conservative box instead: 80 columns, 24 rows
        // minus the status line — the same documented budget as
        // Renderer::FALLBACK_ROWS/FALLBACK_COLS. Hosts with true adaptivity
        // pass a renderer (Renderer::adaptiveSize(reservedRows: 1)) or
        // receive the WindowSizeMsg itself; either way this default only
        // shrinks, never outgrows, a real terminal.
        $renderer = $this->renderer ?? Renderer::new()->withSize(Renderer::FALLBACK_ROWS, Renderer::FALLBACK_COLS);
        $budget   = $renderer->cols();
        if ($this->frames === []) {
            // SA-P1 (audit 020): the empty state rides the same Lang voice
            // and the same clamp, composed WITH its quit-hint tail — space
            // and step do nothing without frames, so only the way out is
            // advertised.
            return $this->fitTail(
                Lang::t('player.no_frames'),
                Lang::t('player.quit_hint'),
                $budget,
            ) . "\n";
        }
        $frame = $this->frames[$this->index];
        $pic   = $renderer->renderFrame($frame, $this->preset);

        if ($pic === '') {
            // sugar-animation-051: a picture with no rows must not mint a
            // separator row. The unconditional glue above put a leading
            // blank line over the status and pushed it off a one-row window.
            return $this->statusLine($budget) . "\n";
        }

        return $pic . "\n" . $this->statusLine($budget) . "\n";
    }

    /**
     * SA-P1 (audits 009/013): the one-line status overlay — counter,
     * preset, playback state, key hints — built from Lang keys and clamped
     * against the renderer's column budget. Narrow terminals take
     * progressive abbreviation, not mid-word cuts: at or above the unicode
     * floor the full arrowed hint; then the ASCII-arrow hint; then the
     * hint tail dropped entirely; truncation only as the last resort.
     *
     * @param ?int $budget columns available, null = unconstrained host.
     */
    private function statusLine(?int $budget): string
    {
        $core = Lang::t('player.status', [
            'current' => $this->index + 1,
            'total'   => count($this->frames),
            // The ctor door (sugar-animation-001) admits only the two named
            // presets, so this ternary spells the whole reachable set: the
            // non-density branch is solid, always.
            'preset'  => Lang::t($this->preset === Preset::DENSITY ? 'player.preset.density' : 'player.preset.solid'),
            'state'   => Lang::t($this->paused ? 'player.paused' : 'player.playing'),
        ]);
        $unicode = $core . self::STATUS_GAP . Lang::t('player.hint', ['arrows' => '←/→']);
        if ($budget === null || ($budget >= self::STATUS_UNICODE_FLOOR && Width::string($unicode) <= $budget)) {
            return $unicode;
        }
        $ascii = $core . self::STATUS_GAP . Lang::t('player.hint', ['arrows' => '<->']);
        if (Width::string($ascii) <= $budget) {
            return $ascii;
        }
        if (Width::string($core) <= $budget) {
            return $core;
        }

        return Width::truncate($core, $budget);
    }

    /**
     * SA-P1 (audit 020): head plus an optional tail, dropped or truncated
     * to the budget the same progressive way the status line is built.
     *
     * @param ?int $budget columns available, null = unconstrained host.
     */
    private function fitTail(string $head, string $tail, ?int $budget): string
    {
        $full = $head . self::STATUS_GAP . $tail;
        if ($budget === null || Width::string($full) <= $budget) {
            return $full;
        }
        if (Width::string($head) <= $budget) {
            return $head;
        }

        return Width::truncate($head, $budget);
    }

    /**
     * E-09: override the per-frame GIF delays with a uniform cadence of
     * $fps frames per second on the same absolute schedule. Immutable.
     * Re-anchors the schedule to the currently shown frame so a mid-play
     * switch never triggers an instant catch-up jump. Rates above
     * {@see self::MAX_FPS} clamp to that advertised ceiling (chicle's
     * CHICLE_ANIM_FPS_MAX): past the MIN_TICK_CS arm floor a faster request
     * is indistinguishable from the ceiling, so the ceiling is made real
     * rather than left a doc promise. The clamp is ANNOUNCED, not silent
     * (sugar-animation-055): the rejected request stays readable on
     * `$fixedFpsClampedFrom` until a later call lands inside the ceiling.
     */
    public function withFixedFps(float $fps): self
    {
        if (!is_finite($fps) || $fps <= 0.0) {
            throw new \InvalidArgumentException(
                'sugar-animation: Player::withFixedFps() requires a positive finite fps, got ' . var_export($fps, true),
            );
        }
        $clampedFrom = $fps > self::MAX_FPS ? $fps : null;
        if ($clampedFrom !== null) {
            $fps = self::MAX_FPS;
        }
        // sa-S19: the cadence is a schedule input — drop the carried table.
        $next = $this->mutate(['fixedFps' => $fps, 'fixedFpsClampedFrom' => $clampedFrom, 'schedule' => null]);
        if ($next->anchor === null) {
            return $next;
        }
        return $next->anchored($next->index, $next->clockNow());
    }

    /**
     * E-09: stop playback once the schedule position (total play time; time
     * spent paused never accrues) reaches $seconds. The bound makes
     * the "total" literal: every re-anchor — pause/resume, manual step, the
     * early-fire force-advance, a cadence swap — folds its played segment
     * into the elapsed carry the check compares (playSeconds()), so the
     * bound can no longer be laundered by interacting with it. The bound
     * lives in the model and is checked on each tick — no wall-clock timer
     * is armed for it, so a stalled loop cannot overshoot silently either.
     */
    public function withMaxSeconds(float $seconds): self
    {
        if (!is_finite($seconds) || $seconds <= 0.0) {
            throw new \InvalidArgumentException(
                'sugar-animation: Player::withMaxSeconds() requires a positive finite number of seconds, got ' . var_export($seconds, true),
            );
        }
        return $this->mutate(['maxSeconds' => $seconds]);
    }

    /**
     * E-02: cap playback at $plays total playthroughs (null = forever, the
     * default). The stop happens INSIDE the schedule — on the tick whose
     * position crosses the final lap boundary the Player returns
     * {@see Cmd::quit()} while still displaying the last shown frame — so no
     * wall-clock timer is armed for the bound (same E-09 law as
     * {@see withMaxSeconds()}): a stalled loop cannot overshoot silently.
     */
    public function withLoops(?int $plays): self
    {
        if ($plays !== null && $plays < 1) {
            throw new \InvalidArgumentException(
                'sugar-animation: Player::withLoops() requires null or a play count >= 1, got ' . $plays,
            );
        }

        return $this->mutate(['loops' => $plays]);
    }

    /**
     * E-02: play the frame stream exactly once and quit. This is the honest
     * counterpart of libnsgif's remark that "the only way to play the
     * animation once is not to have this extension at all" (namzug16/libnsgif gif.c:862-871):
     * because an unauthored stream reports infinite from
     * {@see Decoder::loopCount()}, a host that wants one pass must ask the
     * Player for it, not read it off the bytes.
     */
    public function playOnce(): self
    {
        return $this->withLoops(1);
    }

    /**
     * sa-S04 (sugar-animation-010): hand the autoplay decision to the
     * reduced-motion conventions. When {@see self::reducedMotionRequested()}
     * answers yes, the Player starts paused — frame 0 on screen, nothing
     * moving until `Space`, whose existing hint is the resume affordance.
     * `false` is the explicit opt-out: the environment is not consulted at
     * all. The trailing hermetic overrides ride the house env-map grammar
     * ([] = ambient) so the door can be pinned without touching the real
     * environment.
     *
     * This is the library's ONLY environment read and it happens here, at
     * the door: `new()` and `init()` never consult it, so a Player nobody
     * armed plays exactly as before (the config-free default — auto-pausing
     * every consumer when the env is set is the owner-ruling-gated branch
     * and is deliberately NOT shipped).
     *
     * A call on a Player already mid-run folds the live segment like the
     * Space-pause leg of {@see self::update()} (SA-P6): the played time
     * rides the elapsed carry and the epoch drops, so arming the policy
     * cannot launder a maxSeconds bound. An already-paused Player keeps its
     * state (no fold, no read).
     */
    public function withReducedMotionAutoplayPause(
        bool $enabled = true,
        array $env = [],
        ?string $configDir = null,
    ): self {
        if (!$enabled || $this->paused || !self::reducedMotionRequested($env, $configDir)) {
            return $this->mutate([]);
        }

        return $this->mutate([
            'paused'         => true,
            'elapsedCarried' => $this->playSeconds($this->clockNow()) ?? 0.0,
            'anchor'         => null,
            'epochBasePos'   => null,
        ]);
    }

    /**
     * sa-S04 (sugar-animation-010): the ONE reduced-motion probe — every
     * convention read in the library lives here. Grammar, in resolution
     * order:
     *
     *  - `REDUCE_MOTION`, then `PREFERS_REDUCED_MOTION`: the first name
     *    carrying a non-empty value answers. Any value except the explicit
     *    negatives ({@see self::MOTION_NEGATIVES}) answers YES; an explicit
     *    negative answers NO and outranks the file legs — a shell override
     *    is the more specific, session-scoped signal.
     *  - Fully silent env → desktop config: GNOME/GTK `[Settings]
     *    gtk-enable-animations` false-ish in `<configDir>/gtk-3.0/
     *    settings.ini` answers YES; KDE `[KDE] AnimationDurationFactor`
     *    <= 0 or `[KDE] animate` false-ish in `<configDir>/kdeglobals`
     *    answers YES.
     *
     * Absent, unreadable, oversized or unparseable files are no-answers,
     * never refusals: an optional preference probe is not a load-bearing
     * dependency.
     *
     * @param array<array-key, string|null> $env hermetic override map — a
     *        NON-EMPTY map REPLACES the ambient environment (the house
     *        env-resolution grammar); [] = ambient.
     * @param ?string $configDir hermetic config-directory override; null
     *        resolves `$XDG_CONFIG_HOME`, then `$HOME/.config`, from the
     *        same map; neither known → the file legs stay silent.
     */
    public static function reducedMotionRequested(array $env = [], ?string $configDir = null): bool
    {
        $resolved = $env !== [] ? $env : self::ambientEnv();

        $carried = false;
        foreach (['REDUCE_MOTION', 'PREFERS_REDUCED_MOTION'] as $name) {
            $value = $resolved[$name] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $carried = true;
            if (!in_array(strtolower(trim($value)), self::MOTION_NEGATIVES, true)) {
                return true;
            }
        }
        if ($carried) {
            return false;
        }

        $dir = $configDir ?? self::ambientConfigDir($resolved);
        if ($dir === null) {
            return false;
        }

        $gtk = self::iniValue($dir . '/gtk-3.0/settings.ini', 'Settings', 'gtk-enable-animations');
        if ($gtk !== null && in_array(strtolower($gtk), self::MOTION_NEGATIVES, true)) {
            return true;
        }

        $kde = $dir . '/kdeglobals';
        $factor = self::iniValue($kde, 'KDE', 'AnimationDurationFactor');
        if ($factor !== null && is_numeric($factor) && (float) $factor <= 0.0) {
            return true;
        }
        $animate = self::iniValue($kde, 'KDE', 'animate');

        return $animate !== null && in_array(strtolower($animate), self::MOTION_NEGATIVES, true);
    }

    /**
     * E-10: attach a watch probe. The closure is re-run every
     * {@see WATCH_POLL_SECONDS} (see the constant's docblock for the chicle
     * parity and the disclosed deviations); null = "no change", a frame
     * list = "reload onto it now". Returns a new Player — the seam is
     * state, not mutation. The optional poll interval is the host's
     * cadence choice (P3-2c: what candy-gifview's --watch-interval rides;
     * P4-3d: a \Closure(): float is consulted at every re-arm, so a
     * PollingWatcher backoff — widening the wait while the watched file
     * stays quiet, snapping back on change — rides the same seam). Null
     * keeps the chicle 10 ms parity default.
     *
     * @param \Closure():?array{frames: list<Frame>, loops: ?int} $probe
     * @param float|\Closure|null $pollSeconds positive finite seconds
     *        between polls, a \Closure(): float consulted (and its result
     *        validated AT ARM) at every re-arm, or null for
     *        {@see WATCH_POLL_SECONDS}
     *
     * Attaching a probe (re)starts the failure budget clean:
     * {@see self::WATCH_FAILURE_BUDGET} consecutive throws park the
     * watchdog — the chain stops and {@see self::watchParked()} tells the
     * host (sugar-animation-026).
     */
    public function withWatch(\Closure $probe, float|\Closure|null $pollSeconds = null): self
    {
        if (!$pollSeconds instanceof \Closure && $pollSeconds !== null && (!\is_finite($pollSeconds) || $pollSeconds <= 0.0)) {
            throw new \InvalidArgumentException("sugar-animation: Player::withWatch() requires a positive finite poll interval (seconds) or null, got {$pollSeconds}.");
        }

        return $this->mutate(['watch' => $probe, 'watchInterval' => $pollSeconds, 'watchFailures' => 0]);
    }

    /**
     * sugar-animation-026: whether the watch parked — the probe threw
     * {@see self::WATCH_FAILURE_BUDGET} consecutive times and the poll
     * chain stopped without one final re-arm. The counter that surfaced it
     * rides {@see self::$watchFailures}; a new probe through
     * {@see self::withWatch()} clears both and restarts polling.
     */
    public function watchParked(): bool
    {
        return $this->watch === null && $this->watchFailures > self::WATCH_FAILURE_BUDGET;
    }

    /**
     * E-10: rebind the playback to a different frame stream IN PLACE — the
     * reload half of the watch cycle, exposed publicly so hosts can swap
     * frames without rebuilding the Player. The position restarts (index 0,
     * carried laps 0, epoch unanchored so the first tick of the new stream
     * anchors by the E-03 next-arrival law); playback policy — preset,
     * renderer, cadence, duration bound, loop bound, and the watch seam
     * itself — survives. A caller that wants the loop bound re-derived from
     * the new bytes chains {@see withLoops()} onto the result. The asymmetry
     * is the contract: the manual swap keeps the caller's bound because only
     * the caller knows its intent, while the WatchMsg reload in
     * {@see self::update()} re-derives the bound from the fresh bytes on
     * purpose, so a file whose loop extension changed mid-session gets its
     * new bound without the caller lifting a finger (pinned by
     * PlayerWatchTest). The duration bound rides this
     * survive-list as a carried total too — the live segment folds into the
     * elapsed carry before the epoch drops, so swapping streams mid-run is
     * not a budget reset either.
     *
     * @param list<Frame> $frames
     */
    public function withFrames(array $frames): self
    {
        // SA-P6 (audit 008): fold the live segment first — a position
        // restart must not launder the maxSeconds bound.
        $carried = $this->playSeconds($this->clockNow()) ?? 0.0;

        return $this->mutate([
            'frames' => array_values($frames),
            'index' => 0,
            'lapsCarried' => 0,
            'anchor' => null,
            'elapsedCarried' => $carried,
            'epochBasePos' => null,
            // sa-S19: the frame stream is a schedule input — rebuild.
            'schedule' => null,
        ]);
    }

    public function subscriptions(): ?Subscriptions
    {
        return null;
    }

    /**
     * E-09: the duration bound measured so far ON THE CURRENT SCHEDULE
     * (null before the schedule is anchored, i.e. before the first tick) —
     * the raw epoch position the E-03 cadence pins observe. The maxSeconds
     * BOUND proper measures total play time across re-anchors — see
     * {@see self::playSeconds()}; the carry applies to that bound, not this
     * accessor.
     */
    public function playedSeconds(): ?float
    {
        if ($this->anchor === null) {
            return null;
        }

        return max(0.0, $this->clockNow() - $this->anchor);
    }

    /**
     * SA-P6 (audit 008): the total-play-time reading at $now — carried
     * segments folded at every re-anchor plus the live epoch segment; null
     * for a schedule that never anchored and carries nothing. This is what
     * {@see withMaxSeconds()} bounds: paused wall time never accrues (the
     * pause froze the carry at the pause instant), and periodic pausing or
     * stepping no longer launders the bound.
     */
    private function playSeconds(float $now): ?float
    {
        if ($this->anchor === null) {
            return $this->elapsedCarried > 0.0 ? $this->elapsedCarried : null;
        }

        return $this->elapsedCarried + max(0.0, ($now - $this->anchor) - ($this->epochBasePos ?? 0.0));
    }

    /**
     * E-02/SA-R1 (sugar-animation-001): choose the paint preset — public and
     * fluent (was private, reachable only through the internal `d`-key
     * toggle, so hosts had to rebuild through the ctor to change it). The
     * new instance carries the position and playback policy untouched; the
     * token is validated at the door, so a typo throws here instead of
     * silently rendering solid.
     */
    public function withPreset(Preset|string $preset): self
    {
        return $this->mutate(['preset' => Preset::normalize($preset)->value]);
    }

    /**
     * sa-S03 (sugar-animation-011): one manual ←/→ press. The step always
     * re-anchors so the stepped-to frame starts a fresh full window; while
     * PLAYING it additionally re-arms the tick like the resume leg and
     * gates the tick already in flight from the pre-step epoch. That stale
     * one fires at its OLD deadline — inside the new frame's window — and
     * ungated, {@see self::advanceSchedule()} would read it as an early
     * pump and force-advance, truncating or skipping the very frame the
     * user stepped to. The gate is the re-arm's own deadline: the seat's
     * `notBefore = anchor + cumulative[showing + 1]`, taken in its
     * arm-consistent form `now + framePeriod(showing)` so the fresh tick
     * can never fall under it to a float misround. While PAUSED the press
     * stays the pure scrub it always was: re-anchor, no arm, and nothing
     * to inherit (the paused tick leg no-ops).
     *
     * @return array{Player, ?\Closure}
     */
    private function manualStep(int $showing): array
    {
        $now = $this->clockNow();
        $next = $this->anchored($showing, $now);
        if ($this->paused) {
            return [$next, null];
        }

        $period = $this->framePeriod($showing);

        return [
            $next->mutate(['tickGate' => $now + $period]),
            Cmd::tick($period, static fn (): Msg => new TickMsg()),
        ];
    }

    /**
     * Return a copy whose schedule is anchored so frame $showing is exactly
     * due at clock time $now: the first tick, every manual step, and every
     * resume pass through here, which is what keeps the deadline
     * index-derived (E-03 pause/resume safety).
     *
     * SA-P6 (audit 008): a re-anchor moves the epoch, so the segment it
     * replaces is folded into the elapsed carry first — the schedule
     * position restarts, the total play time the bound measures does not.
     * The fold is exactly what makes "cycle-monotonic while unpaused" true
     * across re-anchors again: manual steps and the early-fire force-advance
     * no longer zero out progress toward maxSeconds.
     */
    private function anchored(int $showing, float $now): self
    {
        $cumulative = $this->cumulative();
        // SA-P6 (audit 008): fold the REAL play time of the epoch being
        // replaced — its schedule position (now - anchor) minus the
        // position the epoch was established at. A re-anchor gives the
        // shown frame a fresh full window; that virtual head-start must
        // not count as play.
        $carried = $this->elapsedCarried + ($this->anchor === null
            ? 0.0
            : max(0.0, ($now - $this->anchor) - ($this->epochBasePos ?? 0.0)));

        return $this->mutate([
            'index'          => $showing,
            'anchor'         => $now - $cumulative[$showing],
            'elapsedCarried' => $carried,
            'epochBasePos'   => $cumulative[$showing],
        ]);
    }

    /**
     * Period (seconds) the frame at $i is scheduled to hold — a read of the
     * {@see AnimationSchedule} VO (sa-S09, sugar-animation-018): uniform
     * 1/fps under E-09's fixed cadence, otherwise the GIF centisecond delay
     * floored at the VO's ONE delay-0 default. Same expression, same value
     * as the day this method owned the maths.
     */
    private function framePeriod(int $i): float
    {
        return $this->schedule->periodAt($i);
    }

    /**
     * SA-P6 (audit 059) / sa-S19 (sugar-animation-069): the prefix-sum
     * schedule memo. A Player is an immutable value and the table is a
     * pure function of (frames, fixedFps) alone — so it is built once at
     * the door and carried through mutate() like anchor. The instance-
     * keyed WeakMap this replaces paid "once per instance", but every
     * automatic arrival mints a fresh instance, so the memo was cold on
     * every tick; the force-advance leg, which reads the table from both
     * advanceSchedule and anchored, now reads the same carried value.
     * The table still dies with its Player chain — the value object owns
     * it and the two doors that move (frames, fixedFps) drop it — so
     * nothing pins a superseded schedule past its lifetime, the -059
     * law the WeakMap was chosen to honour. sa-S09 (sugar-animation-018)
     * moved the table itself into the public {@see AnimationSchedule} VO;
     * this property is that VO.
     */
    private readonly AnimationSchedule $schedule;

    /**
     * sa-S19 (sugar-animation-069) test seam: total prefix-sum table
     * builds since process start. The rebuild law is per (frames,
     * fixedFps) identity, so a caller measures the DELTA across the
     * sequence it pins. sa-S09: the counter rides the schedule VO that
     * now owns the table; this is its Player-side reading.
     *
     * @internal
     */
    public static function scheduleTableBuildCount(): int
    {
        return AnimationSchedule::buildCount();
    }

    /**
     * Prefix sums C[0..n] of the frame periods; C[n] is one full cycle.
     * A read of the {@see AnimationSchedule} VO (sa-S09,
     * sugar-animation-018) — the same list every schedule pin walks.
     *
     * @return list<float>
     */
    private function cumulative(): array
    {
        return $this->schedule->cumulative();
    }

    /**
     * E-03 core: resolve the schedule position at $now. The first tick of a
     * segment anchors so the NEXT frame's arrival is "now" (init()'s arm has
     * just elapsed); from then on the index is a pure function of elapsed
     * time — late ticks skip ahead (catch-up), while a tick that fires
     * inside the current frame's window (the loop answered early, or tests
     * pumping ticks faster than the schedule) still advances one frame for
     * liveness, re-anchoring so the forced frame gets a fresh full period.
     *
     * @return array{Player, \Closure}
     */
    private function advanceSchedule(float $now): array
    {
        $n = count($this->frames);
        $cumulative = $this->cumulative();
        $total = $cumulative[$n];
        $unanchored = $this->anchor === null;
        $anchor = $unanchored ? $now - $cumulative[($this->index + 1) % $n] : $this->anchor;
        // The first tick of an un-anchored Player lands "exactly now" by
        // contract, so its schedule position IS the table offset — reading it
        // from the table instead of round-tripping $now - ($now - offset)
        // takes the clock out of the expression. The subtraction misrounds by
        // up to half an ulp of $now, which scales with uptime: on a freshly
        // booted CI runner (~1e1-1e2 s of hrtime) the shifted position both
        // flips the branch lottery below and leaks ~1e-14 into the arm, so a
        // pinned 30cs delay arrived as 0.2999999999999949 (E-04 parity pin,
        // red on one 8.3 leg, green on an 8.4 twin of the same commit).
        $pos = $unanchored ? $cumulative[($this->index + 1) % $n] : max(0.0, $now - $anchor);
        $cycle = (int) floor($pos / $total);
        $within = $pos - $cycle * $total;

        // E-02 schedule-driven stop: while the epoch is stable, `cycle` IS the
        // count of laps completed since it, so a lap bound is checked straight
        // off it — before any landing work, keeping the last shown frame on
        // screen exactly as libnsgif's animation_complete stops at the
        // boundary (namzug16/libnsgif gif.c:1854).
        if ($this->loops !== null && $this->lapsCarried + $cycle >= $this->loops) {
            return [$this, Cmd::quit()];
        }

        // SA-P6 (audit 059): binary search for the landing frame — the table
        // is strictly increasing (every period >= the VO's delay-0 floor), so the
        // largest k with C[k] <= within resolves in log2(n) probes; the
        // result is identical to the old linear reverse scan, frame for
        // frame (the catch-up corpus re-proved it unmoved at landing).
        $lo = 0;
        $hi = $n - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2) + 1;
            if ($cumulative[$mid] <= $within) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        $landing = $lo;
        if ($landing !== $this->index) {
            // Schedule-driven arrival: catch-up may have skipped frames.
            $changes = ['index' => $landing];
            if ($unanchored) {
                $changes['anchor'] = $anchor;
                // SA-P6 (audit 008): the first tick establishes the SCHEDULE
                // ORIGIN, not a re-anchor — the epoch starts at position 0 and
                // frame 0's window counts as real play time (this is exactly
                // what the E-09 quit-on-tie bound measures: total play = raw
                // schedule position on a clean stream). So the live segment's
                // real play time is the full (now - anchor): basePos 0.
                $changes['epochBasePos'] = 0.0;
            }
            $next = $this->mutate($changes);

            // Arm from schedule-relative values: round-tripping through the
            // absolute anchor would cancel away the nanoseconds a real
            // hrtime() carries (ulp at ~1e9 s exceeds a centisecond). On the
            // un-anchored first tick the landing frame is due exactly now, so
            // its next deadline IS the landing frame's own period — taken
            // straight from the schedule instead of the prefix-sum difference
            // (C[2] - C[1] is not framePeriod(1) bit-for-bit in binary float,
            // e.g. 0.31 - 0.0100000000000051 ≠ 0.3).
            if ($unanchored) {
                return [$next, $this->armFromRel($this->framePeriod($landing))];
            }
            $nextDueRel = $cycle * $total + ($landing + 1 < $n ? $cumulative[$landing + 1] : $total);

            return [$next, $this->armFromRel($nextDueRel - $pos)];
        }

        // Early fire: force-advance one frame and make its hold start
        // now — except for a tick inherited across a playing step
        // (sa-S03, sugar-animation-011): it lands inside the stepped-to
        // frame's fresh window, before the gate the step set to that
        // frame's own deadline, and the step's re-arm is already in
        // flight for it. The stale tick no-ops; the live deadline stays
        // untouched.
        if ($this->tickGate !== null && $now < $this->tickGate) {
            return [$this, null];
        }

        $landing = ($this->index + 1) % $n;
        // E-02: the re-anchor below resets the epoch, which zeroes `cycle` —
        // so if this forced advance itself steps over the lap boundary
        // (index was the final frame) the lap it completed must be carried
        // explicitly, or the epoch rebasing would erase it from the count.
        $carried = $this->lapsCarried + ($this->index === $n - 1 ? 1 : 0);
        if ($this->loops !== null && $carried >= $this->loops) {
            return [$this, Cmd::quit()];
        }

        return [$this->anchored($landing, $now)->mutate(['lapsCarried' => $carried]), $this->armFromRel($this->framePeriod($landing))];
    }

    /**
     * E-10: one watch poll. A probe failure or an empty reload never swaps
     * the display (chicle's `if (media_loader)` guard: a file mid-rewrite
     * keeps playing the last good stream rather than flashing "no frames");
     * the chain re-arms in every outcome except an un-armed Player, so the
     * watch outlives transient corruption exactly as the CLI loop did.
     * sugar-animation-026 bounds that leniency: an unbroken run of throws
     * past {@see self::WATCH_FAILURE_BUDGET} parks the watchdog — probe
     * dropped, chain stopped, count surfaced via {@see self::watchParked()}
     * — instead of polling forever silently.
     *
     * @return array{Player, ?\Closure}
     */
    private function onWatch(): array
    {
        $probe = $this->watch;
        if ($probe === null) {
            return [$this, null];
        }
        // SA-P4 (audit 011): a throwing probe must not brick the pump — the
        // display stays, the chain re-arms, and the next poll gets its
        // chance (the same shape as the null "nothing changed" answer).
        // sugar-animation-026: the leniency is BOUNDED — the throw that
        // carries the consecutive count past the budget parks the watch
        // (probe dropped, no re-arm, count surfaced) rather than letting a
        // permanently failing probe poll silently for the program's life.
        try {
            $reload = $probe();
        } catch (\Throwable) {
            $fails = $this->watchFailures + 1;
            if ($fails > self::WATCH_FAILURE_BUDGET) {
                return [$this->mutate(['watch' => null, 'watchFailures' => $fails]), null];
            }

            return [$this->mutate(['watchFailures' => $fails]), $this->armWatch()];
        }
        // sugar-animation-026: a probe that answered — even "nothing
        // changed" — heals the consecutive counter; only an unbroken run
        // of throws counts toward the budget.
        $healed = $this->watchFailures === 0 ? $this : $this->mutate(['watchFailures' => 0]);
        if ($reload === null || $reload['frames'] === []) {
            return [$healed, $this->armWatch()];
        }
        // SA-P4 (audit 011): a non-positive loop count from a host probe is
        // read as forever, not handed raw to the withLoops() door (which
        // throws) — bricking a watch reload over an ambiguous 0 would be the
        // second bug. Netscape's own semantics spell 0 = forever; negatives
        // are host confusion and get the same lenient reading.
        $plays = $reload['loops'] !== null && $reload['loops'] < 1 ? null : $reload['loops'];
        // SA-P4 (audit 018): unchanged-poll coalescing. A probe that re-arms
        // with the IDENTICAL stream (element-identity frames from a memoised
        // host probe, same loop bound) re-arms WITHOUT a rebind — index,
        // epoch and display carry on. Only a real change restarts playback.
        // chicle re-decodes every 10 ms and rebinds every time; a host that
        // wants the coalescing memoises its probe (the identity test is
        // reference-honest by design, not content-equality churn).
        if ($reload['frames'] === $this->frames && $plays === $this->loops) {
            return [$healed, $this->armWatch()];
        }
        $next = $healed->withFrames($reload['frames'])->withLoops($plays);

        return [$next, $this->armWatch()];
    }

    private function armWatch(): \Closure
    {
        // P4-3d: a closure cadence is consulted PER RE-ARM, so a
        // state-aware schedule (the sugar-async PollingWatcher backoff)
        // widens the wait while the watched file stays quiet and snaps
        // back on change. The result is validated here, fail-loud.
        $cadence = $this->watchInterval;
        if ($cadence instanceof \Closure) {
            $seconds = $cadence();
            if (!\is_float($seconds) || !\is_finite($seconds) || $seconds <= 0.0) {
                throw new \InvalidArgumentException('sugar-animation: Player::withWatch() requires a positive finite poll interval (seconds) or null; the delay closure returned ' . \var_export($seconds, true) . '.');
            }

            return Cmd::tick($seconds, static fn (): Msg => new WatchMsg());
        }

        return Cmd::tick($cadence ?? self::WATCH_POLL_SECONDS, static fn (): Msg => new WatchMsg());
    }

    /**
     * Arm the next tick $distance seconds ahead, floored at MIN_TICK_CS so
     * a late fire still spins the schedule forward without flooding the
     * loop (the floor doubles as the catch-up rate limiter).
     */
    private function armFromRel(float $distance): \Closure
    {
        return Cmd::tick(max($distance, self::MIN_TICK_CS / 100.0), static fn (): Msg => new TickMsg());
    }

    private function clockNow(): float
    {
        $now = $this->now;

        return $now !== null ? (float) $now() : hrtime(true) / 1e9;
    }

    /**
     * sa-S04: the ambient environment snapshot — the one house rule:
     * `array_merge($_ENV, getenv())` with the getenv() side winning, so a
     * putenv() after process start overrides the $_ENV copy of the key.
     *
     * @return array<string, string|null>
     */
    private static function ambientEnv(): array
    {
        /** @var array<string, string|null> $env */
        $env = array_merge($_ENV ?? [], getenv() ?: []);

        return $env;
    }

    /**
     * sa-S04: `$XDG_CONFIG_HOME` when it carries a non-empty value, then
     * `$HOME/.config`; null when neither is known — a bare environment has
     * no desktop config to consult.
     *
     * @param array<array-key, string|null> $env
     */
    private static function ambientConfigDir(array $env): ?string
    {
        $xdg = $env['XDG_CONFIG_HOME'] ?? null;
        if ($xdg !== null && trim($xdg) !== '') {
            return rtrim($xdg, '/');
        }
        $home = $env['HOME'] ?? null;
        if ($home !== null && trim($home) !== '') {
            return rtrim($home, '/') . '/.config';
        }

        return null;
    }

    /**
     * sa-S04: tolerant bounded INI probe — the LAST occurrence of `key`
     * inside `section` (both matched case-insensitively, GKeyFile's own
     * casing rule), `#`/`;` comment lines skipped, surrounding double
     * quotes stripped. Every failure to answer — missing, unreadable,
     * oversized past MAX_CONFIG_BYTES, unparseable — is null, never a
     * throw.
     */
    private static function iniValue(string $path, string $section, string $key): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $raw = fread($handle, self::MAX_CONFIG_BYTES + 1);
        fclose($handle);
        if ($raw === false || strlen($raw) > self::MAX_CONFIG_BYTES) {
            return null;
        }

        $answer = null;
        $inSection = false;
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            if (str_starts_with($line, '[') && str_ends_with($line, ']')) {
                $inSection = strcasecmp(substr($line, 1, -1), $section) === 0;
                continue;
            }
            if (!$inSection) {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            if (strcasecmp(trim(substr($line, 0, $eq)), $key) !== 0) {
                continue;
            }
            $value = trim(substr($line, $eq + 1));
            if (strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
                $value = trim(substr($value, 1, -1));
            }
            $answer = $value;
        }

        return $answer === '' ? null : $answer;
    }
}
