<?php

declare(strict_types=1);

namespace SugarCraft\GitServer;

use SugarCraft\GitServer\Support\AtomicWriter;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\Descriptor;
use SugarCraft\Metrics\HttpExposition;
use SugarCraft\Metrics\Instrument\Counter;
use SugarCraft\Metrics\Registry;

/**
 * In-process counters for the stats collection server.
 *
 * A tiny mutable collector — the one deliberately non-immutable service
 * next to {@see AccessControl}, and it follows the same
 * instance()/setInstance() pattern: transports record into the shared
 * instance by default, and hosts/tests inject their own via
 * `setInstance()` (or the per-object `setStats()` on GitDaemon and the
 * HTTP server).
 *
 * Every recorded event rides TWO planes that are kept true to each other:
 * a JSON snapshot ({@see snapshot()}/{@see toJson()}, served by
 * {@see StatsServer} on `/stats` and `/stats.json`) and a sugar-metrics
 * Prometheus exposition ({@see exposition()}, served on `/metrics`) over a
 * {@see PrometheusFileBackend} whose textfile a node collector can also
 * pick up. This is the parity with charmbracelet/soft-serve (which exposes
 * Prometheus metrics on `stats.listen_addr`) that the JSON-only era could
 * only cite as intent.
 *
 * Persistence (108) is OFF by default: a plain `new Stats()` keeps the
 * volatile semantics every existing test depends on. Pass a path (the
 * bin arms this from `stats.persist_path`) and the counters become
 * durable through a MONOTONIC merge: each flush re-reads the file, lets
 * the higher value win on every counter, pulls the in-process counters
 * up to the merged truth, and writes through the S24 AtomicWriter
 * discipline — so neither a restart nor a concurrent worker flusher can
 * move operational history backwards. Uptime stays per-process truth:
 * the clock restarts because the listener did. The Prometheus plane
 * follows the merged truth by DELTA (`inc(merged - already-reported)`),
 * so the exposition carries the full recorded history — not merely this
 * process's lifetime — and never contradicts the JSON snapshot.
 *
 * The exposition path defaults beside the persist path (`<persist>.prom`)
 * or, when persistence is off, at one bounded temp file per process — the
 * sugar-metrics scrape renders in memory, so a volatile server never
 * needs the file for anything but the textfile-collector contract.
 */
final class Stats
{
    private static ?self $instance = null;

    /**
     * The six counters, in one table: JSON snapshot key => [metric name, HELP prose].
     * Descriptors and instruments are minted from this list, so the JSON
     * plane and the Prometheus plane can never disagree on membership.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const METRICS = [
        'connections'          => ['gitserver_connections_total', 'Total connections handled by the git server transports.'],
        'pack_uploads'         => ['gitserver_pack_uploads_total', 'Total git pack uploads received (git-receive-pack / push).'],
        'pack_downloads'       => ['gitserver_pack_downloads_total', 'Total git pack downloads sent (git-upload-pack / clone, fetch).'],
        'lfs_batch_requests'   => ['gitserver_lfs_batch_requests_total', 'Total LFS batch API requests served.'],
        'lfs_object_downloads' => ['gitserver_lfs_object_downloads_total', 'Total LFS object downloads served.'],
        'lfs_object_uploads'   => ['gitserver_lfs_object_uploads_total', 'Total LFS object uploads accepted.'],
    ];

    private int $connections = 0;
    private int $packUploads = 0;
    private int $packDownloads = 0;
    private int $lfsBatchRequests = 0;
    private int $lfsObjectDownloads = 0;
    private int $lfsObjectUploads = 0;
    private float $startedAt;

    private ?string $persistPath;

    private int $flushIntervalSeconds;

    /** Cadence anchor: boot counts as "just written" so the first real flush waits a full interval. */
    private float $lastFlushAt = 0.0;

    private string $promPath;

    private PrometheusFileBackend $promBackend;

    private Registry $registry;

    private HttpExposition $exposition;

    /** @var array<string, Counter> keyed by snapshot key */
    private array $instruments = [];

    /** @var array<string, int> per key, the value already reported onto the instrument plane */
    private array $reported = [];

    public function __construct(?string $persistPath = null, int $flushIntervalSeconds = 60, ?string $promPath = null)
    {
        $this->startedAt            = \microtime(true);
        $this->lastFlushAt          = $this->startedAt;
        $this->persistPath          = ($persistPath !== null && $persistPath !== '') ? $persistPath : null;
        $this->flushIntervalSeconds = \max(0, $flushIntervalSeconds);
        $this->promPath             = ($promPath !== null && $promPath !== '')
            ? $promPath
            : ($this->persistPath !== null
                ? $this->persistPath . '.prom'
                : \sys_get_temp_dir() . '/candy-git-server-stats-' . \getmypid() . '.prom');
        $this->buildPlane();
        if ($this->persistPath !== null) {
            // Hydrate from the persisted floor before any transport can
            // record: the process starts where history left off.
            $this->adopt($this->mergeWithFile());
        }
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public static function setInstance(self $stats): void
    {
        self::$instance = $stats;
    }

    // -------------------------------------------------------------------------
    // Recording
    // -------------------------------------------------------------------------

    /** A transport (git daemon or HTTP) handled a connection/request. */
    public function recordConnection(): void
    {
        $this->bump($this->connections, 'connections');
    }

    /** A pack was received from a client (git-receive-pack / push). */
    public function recordPackUpload(): void
    {
        $this->bump($this->packUploads, 'pack_uploads');
    }

    /** A pack was sent to a client (git-upload-pack / clone, fetch). */
    public function recordPackDownload(): void
    {
        $this->bump($this->packDownloads, 'pack_downloads');
    }

    public function recordLfsBatch(): void
    {
        $this->bump($this->lfsBatchRequests, 'lfs_batch_requests');
    }

    public function recordLfsDownload(): void
    {
        $this->bump($this->lfsObjectDownloads, 'lfs_object_downloads');
    }

    public function recordLfsUpload(): void
    {
        $this->bump($this->lfsObjectUploads, 'lfs_object_uploads');
    }

    // -------------------------------------------------------------------------
    // Queries
    // -------------------------------------------------------------------------

    public function connections(): int
    {
        return $this->connections;
    }

    public function packUploads(): int
    {
        return $this->packUploads;
    }

    public function packDownloads(): int
    {
        return $this->packDownloads;
    }

    public function lfsBatchRequests(): int
    {
        return $this->lfsBatchRequests;
    }

    public function lfsObjectDownloads(): int
    {
        return $this->lfsObjectDownloads;
    }

    public function lfsObjectUploads(): int
    {
        return $this->lfsObjectUploads;
    }

    public function uptimeSeconds(): float
    {
        return \microtime(true) - $this->startedAt;
    }

    /** @return array<string, int|float> */
    public function snapshot(): array
    {
        return [
            'uptime_seconds'       => \round($this->uptimeSeconds(), 3),
            'connections'          => $this->connections,
            'pack_uploads'         => $this->packUploads,
            'pack_downloads'       => $this->packDownloads,
            'lfs_batch_requests'   => $this->lfsBatchRequests,
            'lfs_object_downloads' => $this->lfsObjectDownloads,
            'lfs_object_uploads'   => $this->lfsObjectUploads,
        ];
    }

    public function toJson(): string
    {
        return \json_encode($this->snapshot(), \JSON_UNESCAPED_SLASHES) ?: '{}';
    }

    /**
     * The shared metrics registry behind the exposition. Hosts that want
     * to register their own instruments on the same scrape surface use
     * this; the six git-server counters ride it already.
     */
    public function registry(): Registry
    {
        return $this->registry;
    }

    /**
     * The Prometheus exposition builder over this instance's backend.
     * {@see StatsServer} serves `GET /metrics` from
     * `$stats->exposition()->content()`; the bytes are code-fixed metric
     * names and integers — nothing an attacker controls reaches them.
     */
    public function exposition(): HttpExposition
    {
        return $this->exposition;
    }

    /** Where the textfile surface lives (operator-visible, test-pinned). */
    public function promPath(): string
    {
        return $this->promPath;
    }

    /**
     * Zero every counter and restart the uptime clock (test isolation).
     * On a PERSISTING instance this is still a live-plane reset, but the
     * merge discipline means the next flush pulls the file's higher
     * counters back up — history never un-happens; use a fresh volatile
     * instance for test isolation. The Prometheus plane is rebuilt in
     * lockstep so the two planes never disagree about what happened.
     */
    public function reset(): void
    {
        $this->connections = 0;
        $this->packUploads = 0;
        $this->packDownloads = 0;
        $this->lfsBatchRequests = 0;
        $this->lfsObjectDownloads = 0;
        $this->lfsObjectUploads = 0;
        $this->startedAt = \microtime(true);
        $this->buildPlane();
    }

    /**
     * Force a merge-and-write of both persisted surfaces — the JSON
     * history and its `<persist>.prom` textfile sibling — regardless of
     * the cadence (stop path, tests).
     */
    public function flushNow(): bool
    {
        if ($this->persistPath === null) {
            return false;
        }
        $this->adopt($this->mergeWithFile());
        try {
            AtomicWriter::write($this->persistPath, \json_encode($this->counters(), \JSON_PRETTY_PRINT) . "\n");
        } catch (\RuntimeException) {
            // Operational history is a nice-to-have: a failed flush must
            // never crash a live server. The counters stay correct
            // in-process and the next tick retries the merge.
            return false;
        }
        // The textfile sibling rides the same cadence as the JSON, so a
        // node_exporter collector never reads a stale pre-shutdown file.
        // The backend's flush is dirty-gated (an idle cycle rewrites
        // nothing) and a vanished file self-heals on the next dirty
        // publish. A failed publish is dropped rather than crashing the
        // server — the live scrape plane renders from memory and is
        // unaffected by this file either way.
        try {
            $this->promBackend->flush();
        } catch (\Throwable) {
            // Dropped, never fatal; the next flush retries.
        }
        $this->lastFlushAt = \microtime(true);

        return true;
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    private function bump(int &$counter, string $key): void
    {
        $counter++;
        $this->instruments[$key]->inc();
        $this->reported[$key] = ($this->reported[$key] ?? 0) + 1;
        $this->maybeFlush();
    }

    private function maybeFlush(): void
    {
        if ($this->persistPath === null) {
            return;
        }
        if (\microtime(true) - $this->lastFlushAt < $this->flushIntervalSeconds) {
            return;
        }
        $this->flushNow();
    }

    /**
     * (Re)build the Prometheus plane: a fresh backend over the resolved
     * path, its six descriptors, one instrument per counter, and a new
     * exposition builder. Called at boot and on reset; the previous
     * backend for the same path is replaced, never clobbered, because
     * minting the new one and writing at its own cadence is what keeps
     * the textfile surface honest.
     */
    private function buildPlane(): void
    {
        $this->promBackend = new PrometheusFileBackend($this->promPath);
        $this->registry    = Registry::new($this->promBackend);
        $this->instruments = [];
        $this->reported    = [];
        foreach (self::METRICS as $key => [$name, $help]) {
            $this->promBackend->describe(Descriptor::new($name, $help, 'counter'));
            $this->instruments[$key] = $this->registry->newCounter($name);
            $this->reported[$key]    = 0;
        }
        $this->exposition = HttpExposition::new($this->promBackend);
    }

    /** Per-counter max(live, file) — the merge that keeps history monotonic. */
    private function mergeWithFile(): array
    {
        $live   = $this->counters();
        $stored = self::readCounters((string) $this->persistPath);
        foreach ($live as $key => $value) {
            $live[$key] = \max($value, $stored[$key] ?? 0);
        }

        return $live;
    }

    /** @param array<string, int> $counters */
    private function adopt(array $counters): void
    {
        $this->connections          = $counters['connections'];
        $this->packUploads          = $counters['pack_uploads'];
        $this->packDownloads        = $counters['pack_downloads'];
        $this->lfsBatchRequests     = $counters['lfs_batch_requests'];
        $this->lfsObjectDownloads   = $counters['lfs_object_downloads'];
        $this->lfsObjectUploads     = $counters['lfs_object_uploads'];
        // The instrument plane follows the merged truth by delta: a
        // Prometheus counter may only go forward, so we report exactly
        // what this instance has not reported yet — never a regress,
        // never a double-count.
        foreach ($this->instruments as $key => $instrument) {
            $target = $counters[$key];
            $known  = $this->reported[$key];
            if ($target > $known) {
                $instrument->inc((float) ($target - $known));
                $this->reported[$key] = $target;
            }
        }
    }

    /** @return array<string, int> */
    private function counters(): array
    {
        return [
            'connections'          => $this->connections,
            'pack_uploads'         => $this->packUploads,
            'pack_downloads'       => $this->packDownloads,
            'lfs_batch_requests'   => $this->lfsBatchRequests,
            'lfs_object_downloads' => $this->lfsObjectDownloads,
            'lfs_object_uploads'   => $this->lfsObjectUploads,
        ];
    }

    /**
     * Read the persisted counters; a missing, unreadable, or corrupt file
     * is history-not-yet, not an error — every counter floors at zero.
     * Non-integer values are ignored the same way (only whole counts
     * count).
     *
     * @return array<string, int>
     */
    private static function readCounters(string $path): array
    {
        $raw = @\file_get_contents($path);
        if ($raw === false) {
            return [];
        }
        $decoded = \json_decode($raw, true);
        if (!\is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            if (\is_int($value) && $value >= 0) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }
}
