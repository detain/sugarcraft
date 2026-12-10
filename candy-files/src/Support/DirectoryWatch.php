<?php

declare(strict_types=1);

namespace SugarCraft\Files\Support;

use ArrayObject;
use SugarCraft\Async\PollingWatcher;

/**
 * One manual-mode directory-watch generation over a set of directories.
 *
 * No upstream — house pattern (candy-files P4-7, the G11 residual that
 * lands sugar-async's {@see PollingWatcher} primitive on its first
 * candy-files consumer, mirroring the candy-mdview P4-9d shape). The
 * watcher is NEVER started (`watch()` is not called): the owning model
 * pumps exactly one {@see self::sweep()} per tick, so the timer lives in
 * the program loop and the watcher object holds only fingerprints and a
 * backoff ladder.
 *
 * The first scan of every path is a BASELINE, never an event: arming a
 * watch cannot report changes that predate it. The accepted cost is that
 * an edit landing between arming and the first sweep is invisible until
 * the following one — the alternative (treating pre-existing drift as
 * change) would open every watched session with a false refresh.
 *
 * `stop()` is DISPOSAL, not pause: a stopped generation can never watch
 * again (the underlying PollingWatcher refuses further work once
 * stopped), which is why {@see self::over()} rebuilds instead of
 * reviving.
 */
final class DirectoryWatch
{
    private readonly PollingWatcher $watcher;

    /** @var ArrayObject<string,true> paths flagged changed since the last drain (path-keyed: a set) */
    private ArrayObject $sink;

    /** @var list<string> the directories this generation is registered on */
    public readonly array $paths;

    private bool $stopped = false;

    /**
     * @param list<string> $paths directories to watch (deduplicated)
     */
    private function __construct(
        public readonly float $minSeconds,
        public readonly float $maxSeconds,
        public readonly float $factor,
        array $paths,
    ) {
        $this->paths = array_values(array_unique($paths));
        $this->sink = new ArrayObject();
        // Manual mode: min/max/factor validate at this door (a bad ladder
        // throws before any state exists), and the callbacks register
        // while the watcher is still unstarted — LegalException would
        // fire if anything ever started this instance first.
        $this->watcher = PollingWatcher::new($minSeconds, $maxSeconds, $factor);
        $sink = $this->sink;
        foreach ($this->paths as $path) {
            $this->watcher->on($path, static function (string $changed, ?array $fingerprint) use ($sink): void {
                $sink->offsetSet($changed, true);
            });
        }
    }

    public static function new(float $minSeconds = 1.0, float $maxSeconds = 60.0, float $factor = 2.0, array $paths = []): self
    {
        return new self($minSeconds, $maxSeconds, $factor, $paths);
    }

    /**
     * Re-home this generation onto a (possibly drifted) path set.
     *
     * Same set while live → THIS object, so one continuous watch keeps
     * ONE backoff ladder. A different set (navigation) → a FRESH
     * generation: its first sweep re-baselines on the new directories
     * and the ladder restarts, because changing what is watched IS an
     * activity event — carrying stale quiet-grow onto a brand-new
     * directory would open it at the worst-possible cadence. A stopped
     * generation can never serve again, so it rebuilds even when the
     * paths match.
     *
     * @param list<string> $paths
     */
    public function over(array $paths): self
    {
        $paths = array_values(array_unique($paths));
        if (!$this->stopped && $paths === $this->paths) {
            return $this;
        }
        return new self($this->minSeconds, $this->maxSeconds, $this->factor, $paths);
    }

    /**
     * Pump one polling generation and drain its change report.
     *
     * The sink is drained IN PLACE (offsetUnset, never replacement):
     * the registered callbacks captured that one ArrayObject, and a
     * replaced property would silently orphan them.
     *
     * @return list<string> registered paths whose fingerprint moved
     */
    public function sweep(): array
    {
        if ($this->stopped) {
            return [];
        }
        $this->watcher->tick();
        $touched = $this->sink->getArrayCopy();
        foreach (array_keys($touched) as $seen) {
            $this->sink->offsetUnset($seen);
        }
        return array_keys($touched);
    }

    /** Seconds to wait before the next sweep (the backoff ladder's rung). */
    public function currentDelaySeconds(): float
    {
        return $this->watcher->currentDelaySeconds();
    }

    /** Dispose the generation; idempotent, irreversible. */
    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->watcher->stop();
    }

    public function isStopped(): bool
    {
        return $this->stopped;
    }
}
