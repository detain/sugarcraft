<?php

declare(strict_types=1);

namespace SugarCraft\Async;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

/**
 * A stat-polling file watcher with a BOUNDED exponential backoff that
 * resets on change — the ASYNC-FW primitive of the CONCURRENCY-PLAN.
 *
 * The plan authorizes "stat or inotify with backoff" as an OR; sugar-async
 * carries no FFI (sugar-core owns that layer) and no inotify binding exists
 * in this repo today, so the polling leg ships and the inotify leg is the
 * documented seam in {@see Watcher}. The polling schedule REUSES this
 * library's own {@see Backoff} law rather than re-minting arithmetic: the
 * delay before the NEXT generation is the ceiling at
 * `quietTicks + 1`, where `quietTicks` counts consecutive generations that
 * changed nothing; any generation that fires resets it to zero. min and
 * max are therefore hard, documented bounds (min at the first poll, max as
 * the sleepiest quiet interval), and quiet growth between them is
 * exponential by the shared factor.
 *
 * Cadence is an OPT-IN per watcher — never a global timer, never a
 * wall-clock deadline on a consumer path (the timeout ban governs model-serving
 * paths; a filesystem poll ceiling is the bounded-cadence class this lib
 * already ships in {@see Poll} and {@see Backoff}).
 *
 * The per-path fingerprint is [device, inode, mtime, size], read under a
 * SCOPED clearstatcache() drop for the one path being polled (finding 091
 * law: a hot poll must never pay a global cache flush). The inode/device
 * legs matter because an atomic rename-onto-target replace keeps mtime and
 * size identical in the same clock tick — stat alone would miss the exact
 * write class a config re-publish produces. Absence fingerprints as null:
 * creation and deletion are both changes, and watching a path that does
 * not exist yet is watching for its creation, not reporting absence.
 *
 * Two drive modes share ONE law through the same tick() core:
 * - Loop mode: watch() arms a single one-shot timer and each generation
 *   re-arms at the current backoff delay. One pending timer at any instant
 *   — compatible with {@see SynchronousLoop}'s one-timer rule, so tests
 *   never sleep real time.
 * - Manual mode: a host that already owns a cadence (a frame clock, a
 *   scheduler tick) calls tick() itself and never arms the loop. The first
 *   scan of a path is a BASELINE and never an event — this primitive only
 *   ever reports changes it witnessed, per the Watcher contract.
 *
 * Not a port: there is no charmbracelet upstream for this class; the
 * vocabulary follows Debounced/Poll/Backoff in this namespace.
 */
final class PollingWatcher implements Watcher
{
    /** @var array<string, array{cb: callable(string, array{0:int,1:int,2:int,3:int}|null): void, sig: array{0:int,1:int,2:int,3:int}|null, base: bool}> */
    private array $records = [];

    /** @var TimerInterface|null */
    private ?TimerInterface $timer = null;

    private ?Subscription $sourceRegistration = null;

    private int $quietTicks = 0;

    private bool $started = false;

    private bool $stopped = false;

    private function __construct(
        private readonly Backoff $schedule,
        private readonly LoopInterface $loop,
        private readonly ?CancellationSource $source,
    ) {
    }

    /**
     * NOTE (sugar-async-040): the parameter-order rule governs the
     * {@see AsyncOps} statics — no static there takes the loop first, and
     * retry() now carries the loop at the tail. This factory keeps its
     * shipped (schedule..., loop, source) order: the three timing args are
     * the builder-shaped core, and $source is the dispose extension appended
     * by the CancellationSource pattern — the same loop-before-source shape
     * {@see AsyncOps::debounce()} carries. No fleet caller passes $loop or
     * $source positionally (they bind `loop:` and `source:`), so the order
     * carries no load-bearing meaning past the timing trio.
     *
     * @param float $minSeconds  Delay before the FIRST and post-change generation; > 0
     * @param float $maxSeconds  Sleepiest quiet interval; >= $minSeconds
     * @param float $factor      Growth per quiet generation; >= 1 (1.0 is a fixed tick)
     */
    public static function new(
        float $minSeconds = 1.0,
        float $maxSeconds = 60.0,
        float $factor = 2.0,
        ?LoopInterface $loop = null,
        ?CancellationSource $source = null,
    ): self {
        if ($minSeconds <= 0.0 || !is_finite($minSeconds)) {
            throw new \InvalidArgumentException('Minimum interval must be a positive finite number of seconds');
        }
        if (!is_finite($maxSeconds) || $maxSeconds < $minSeconds) {
            throw new \InvalidArgumentException('Maximum interval must be finite and >= the minimum');
        }
        if ($factor < 1.0 || !is_finite($factor)) {
            throw new \InvalidArgumentException('Backoff factor must be a finite number >= 1');
        }

        $watcher = new self(
            Backoff::new($minSeconds * 1000.0, $factor, (int) round($maxSeconds * 1000)),
            $loop ?? Loop::get(),
            $source,
        );

        if ($source !== null) {
            $watcher->sourceRegistration = $source->onCancel(static function () use ($watcher): void {
                $watcher->stop();
            });
        }

        return $watcher;
    }

    /** {@inheritDoc} */
    public function on(string $path, callable $onChange): void
    {
        if ($this->started || $this->stopped) {
            throw new \LogicException('A watcher accepts registrations only before it starts');
        }

        $this->records[$path] = ['cb' => $onChange, 'sig' => null, 'base' => false];
    }

    /**
     * Baseline every registered path NOW, then run the schedule from the
     * loop. Idempotent; refuses an empty watcher and a stopped one.
     */
    public function watch(): void
    {
        if ($this->stopped) {
            throw new \LogicException('A stopped watcher cannot be restarted; build a new one');
        }

        if ($this->started) {
            return;
        }

        if ($this->records === []) {
            throw new \LogicException('watch() needs at least one registered path; call on() first');
        }

        foreach ($this->records as $path => $record) {
            if (! $record['base']) {
                $this->records[$path] = ['cb' => $record['cb'], 'sig' => $this->signature($path), 'base' => true];
            }
        }

        $this->started = true;
        $this->arm();
    }

    /**
     * One polling generation: scan every path, coalesce each path's whole
     * burst into one callback, advance the backoff schedule, and return the
     * number of paths that changed.
     *
     * A first-time baseline scan is not a generation: it costs the schedule
     * nothing (a watcher that has only ever established baselines still
     * waits $minSeconds before its next poll). Any changed generation
     * resets the quiet streak; a quiet generation grows it, bounded by max.
     */
    public function tick(): int
    {
        if ($this->stopped) {
            throw new \LogicException('A stopped watcher cannot poll; build a new one');
        }

        $changed = 0;
        $baselined = 0;

        foreach ($this->records as $path => $record) {
            $after = $this->signature($path);

            if (! $record['base']) {
                $this->records[$path] = ['cb' => $record['cb'], 'sig' => $after, 'base' => true];
                $baselined++;

                continue;
            }

            if ($after !== $record['sig']) {
                $this->records[$path] = ['cb' => $record['cb'], 'sig' => $after, 'base' => true];
                $changed++;
                ($record['cb'])($path, $after);
            }
        }

        if ($changed > 0) {
            $this->quietTicks = 0;
        } elseif ($baselined < count($this->records)) {
            $this->quietTicks++;
        }

        return $changed;
    }

    /** The delay the next generation will wait: bounded by [min, max]. */
    public function currentDelaySeconds(): float
    {
        return $this->schedule->secondsForAttempt($this->quietTicks + 1);
    }

    /**
     * Idle and dispose. Idempotent — the second call changes nothing.
     * After stop(), tick() and watch() both refuse: this is disposal, not
     * pause. A CancellationSource registration is dropped here so a later
     * cancel of the source finds no lingering handle.
     */
    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }

        $this->stopped = true;

        if ($this->timer !== null) {
            $this->loop->cancelTimer($this->timer);
            $this->timer = null;
        }

        if ($this->sourceRegistration !== null) {
            $this->sourceRegistration->unsubscribe();
            $this->sourceRegistration = null;
        }
    }

    /** Whether watch() has taken its baseline and has not been stopped. */
    public function isWatching(): bool
    {
        return $this->started && ! $this->stopped;
    }

    private function arm(): void
    {
        $this->timer = $this->loop->addTimer($this->currentDelaySeconds(), function (): void {
            $this->timer = null;

            if ($this->stopped) {
                return;
            }

            $this->tick();

            if ($this->stopped) {
                return;
            }

            $this->arm();
        });
    }

    /**
     * [device, inode, mtime, size] for a present file, null for anything
     * stat cannot see (absent, unreadable, non-regular). The cache drop is
     * SCOPED to this path — the finding 091 law.
     *
     * @return array{0:int,1:int,2:int,3:int}|null
     */
    private function signature(string $path): ?array
    {
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return null;
        }

        $stat = @stat($path);

        if ($stat === false) {
            return null;
        }

        return [(int) $stat['dev'], (int) $stat['ino'], (int) $stat['mtime'], (int) $stat['size']];
    }
}
