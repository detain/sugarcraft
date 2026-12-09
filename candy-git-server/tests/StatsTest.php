<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\GitServer\Stats;

/**
 * Stats counters — plan item 7.6.
 *
 * @covers \SugarCraft\GitServer\Stats
 */
final class StatsTest extends TestCase
{
    protected function tearDown(): void
    {
        // Don't leak test counters into the shared instance other tests see.
        Stats::setInstance(new Stats());
        parent::tearDown();
    }

    public function testCountersStartAtZero(): void
    {
        $s = new Stats();

        $this->assertSame(0, $s->connections());
        $this->assertSame(0, $s->packUploads());
        $this->assertSame(0, $s->packDownloads());
        $this->assertSame(0, $s->lfsBatchRequests());
        $this->assertSame(0, $s->lfsObjectDownloads());
        $this->assertSame(0, $s->lfsObjectUploads());
    }

    public function testRecordingIncrementsEachCounter(): void
    {
        $s = new Stats();
        $s->recordConnection();
        $s->recordConnection();
        $s->recordPackUpload();
        $s->recordPackDownload();
        $s->recordPackDownload();
        $s->recordPackDownload();
        $s->recordLfsBatch();
        $s->recordLfsDownload();
        $s->recordLfsUpload();

        $this->assertSame(2, $s->connections());
        $this->assertSame(1, $s->packUploads());
        $this->assertSame(3, $s->packDownloads());
        $this->assertSame(1, $s->lfsBatchRequests());
        $this->assertSame(1, $s->lfsObjectDownloads());
        $this->assertSame(1, $s->lfsObjectUploads());
    }

    public function testSnapshotShape(): void
    {
        $s = new Stats();
        $s->recordConnection();

        $snap = $s->snapshot();

        $this->assertSame(
            ['uptime_seconds', 'connections', 'pack_uploads', 'pack_downloads',
             'lfs_batch_requests', 'lfs_object_downloads', 'lfs_object_uploads'],
            \array_keys($snap),
        );
        $this->assertSame(1, $snap['connections']);
        $this->assertGreaterThanOrEqual(0, $snap['uptime_seconds']);
    }

    public function testToJsonRoundTrips(): void
    {
        $s = new Stats();
        $s->recordLfsBatch();

        $decoded = \json_decode($s->toJson(), true);

        $this->assertIsArray($decoded);
        $this->assertSame(1, $decoded['lfs_batch_requests']);
    }

    public function testUptimeAdvances(): void
    {
        $s = new Stats();
        \usleep(2000);

        $this->assertGreaterThan(0.0, $s->uptimeSeconds());
    }

    public function testResetZerosCounters(): void
    {
        $s = new Stats();
        $s->recordConnection();
        $s->recordPackUpload();

        $s->reset();

        $this->assertSame(0, $s->connections());
        $this->assertSame(0, $s->packUploads());
    }

    public function testSharedInstanceIsInjectable(): void
    {
        $mine = new Stats();
        Stats::setInstance($mine);

        $this->assertSame($mine, Stats::instance());

        Stats::instance()->recordConnection();
        $this->assertSame(1, $mine->connections());
    }

    public function testThePrometheusPlaneCarriesEveryRecordedEvent(): void
    {
        $dir  = self::beginMetricsPlaneSandbox();
        $s    = new Stats(null, 60, $dir . '/stats.prom');
        $body = null;
        try {
            $s->recordConnection();
            $s->recordConnection();
            $s->recordConnection();
            $s->recordPackUpload();
            $s->recordLfsBatch();
            $body = $s->exposition()->content();
        } finally {
            self::endMetricsPlaneSandbox($dir, $s);
        }

        $this->assertStringContainsString('# TYPE gitserver_connections_total counter', $body);
        $this->assertStringContainsString('gitserver_connections_total 3', $body);
        $this->assertStringContainsString('gitserver_pack_uploads_total 1', $body);
        $this->assertStringContainsString('gitserver_lfs_batch_requests_total 1', $body);
        $this->assertStringNotContainsString("\ngitserver_pack_downloads_total ", $body);
        $this->assertStringNotContainsString("\ngitserver_lfs_object_downloads_total ", $body);
        $this->assertStringNotContainsString("\ngitserver_lfs_object_uploads_total ", $body);
    }

    public function testTheSixMetricFamiliesAreNamedInHelpAndReadyToCarryValues(): void
    {
        $dir  = self::beginMetricsPlaneSandbox();
        $s    = new Stats(null, 60, $dir . '/stats.prom');
        $body = null;
        try {
            $body = $s->exposition()->content();
        } finally {
            self::endMetricsPlaneSandbox($dir, $s);
        }

        foreach ([
            'gitserver_connections_total',
            'gitserver_pack_uploads_total',
            'gitserver_pack_downloads_total',
            'gitserver_lfs_batch_requests_total',
            'gitserver_lfs_object_downloads_total',
            'gitserver_lfs_object_uploads_total',
        ] as $name) {
            $this->assertStringContainsString('# HELP ' . $name . ' ', $body);
            $this->assertStringContainsString('# TYPE ' . $name . ' counter', $body);
        }
    }

    public function testHydrationPullsTheInstrumentPlaneToThePersistedFloor(): void
    {
        $dir     = self::beginMetricsPlaneSandbox();
        $persist = $dir . '/persist.json';
        \file_put_contents($persist, \json_encode([
            'connections'          => 7,
            'pack_uploads'         => 0,
            'pack_downloads'       => 0,
            'lfs_batch_requests'   => 0,
            'lfs_object_downloads' => 0,
            'lfs_object_uploads'   => 0,
        ]));
        $s    = new Stats($persist, 60, $dir . '/stats.prom');
        $body = null;
        try {
            $body = $s->exposition()->content();
            $this->assertStringContainsString('gitserver_connections_total 7', $body);

            $s->recordConnection();
            $body = $s->exposition()->content();
            $this->assertStringContainsString('gitserver_connections_total 8', $body);
        } finally {
            self::endMetricsPlaneSandbox($dir, $s);
        }
    }

    public function testResetZeroesBothPlanesTogether(): void
    {
        $dir  = self::beginMetricsPlaneSandbox();
        $s    = new Stats(null, 60, $dir . '/stats.prom');
        $body = null;
        try {
            for ($i = 0; $i < 5; $i++) {
                $s->recordConnection();
            }
            $s->reset();
            $s->recordConnection();

            $body = $s->exposition()->content();
            $this->assertStringContainsString('gitserver_connections_total 1', $body);
            $this->assertStringNotContainsString('gitserver_connections_total 6', $body);
            $this->assertSame(1, $s->snapshot()['connections']);
        } finally {
            self::endMetricsPlaneSandbox($dir, $s);
        }
    }

    /**
     * Reviewer MAJOR-1 cure, pinned on disk: flushNow() must refresh the
     * `<persist>.prom` textfile sibling IN THE SAME CYCLE as the JSON, so
     * a textfile collector never sees pre-shutdown bytes. Removing the
     * promBackend flush from flushNow() reddens the first read (the file
     * never materialises mid-run).
     */
    public function testFlushNowRefreshesThePrometheusTextfileSibling(): void
    {
        $dir = self::beginMetricsPlaneSandbox();
        $s   = new Stats($dir . '/stats.json', 3600, $dir . '/stats.prom');
        try {
            $s->recordConnection();
            $this->assertTrue($s->flushNow());
            $this->assertFileExists($dir . '/stats.prom');
            $first = (string) \file_get_contents($dir . '/stats.prom');
            $this->assertStringContainsString('gitserver_connections_total 1', $first);

            $s->recordConnection();
            $s->recordConnection();
            $this->assertTrue($s->flushNow());
            \clearstatcache();
            $second = (string) \file_get_contents($dir . '/stats.prom');
            $this->assertStringContainsString('gitserver_connections_total 3', $second);
            $this->assertStringNotContainsString('gitserver_connections_total 1', $second);
        } finally {
            self::endMetricsPlaneSandbox($dir, $s);
        }
    }

    /**
     * One sandbox per test (uniqid, never a glob-shaped literal): the
     * metrics plane touches exactly two files, the .prom exposition and
     * the optional persist JSON, both returned for cleanup.
     */
    private static function beginMetricsPlaneSandbox(): string
    {
        $dir = \sys_get_temp_dir() . '/candy-git-server-stats-' . \uniqid('p36c', true);
        \mkdir($dir, 0777, true);

        return $dir;
    }

    private static function endMetricsPlaneSandbox(string $dir, Stats $s): void
    {
        // Drop the textfile surface BEFORE unlinking, so the backend's
        // at-shutdown flush cannot re-create the file behind our back.
        self::silentlyRemove($s->promPath());
        foreach (\scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::silentlyRemove($dir . '/' . $entry);
            }
        }
        @\rmdir($dir);
    }

    private static function silentlyRemove(string $path): void
    {
        if (\is_file($path)) {
            @\unlink($path);
        }
    }
}
