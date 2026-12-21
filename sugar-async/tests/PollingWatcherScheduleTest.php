<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\PollingWatcher;
use SugarCraft\Async\SynchronousLoop;

/**
 * Schedule pins for the stat-polling watcher: the bounded [min, max] growth,
 * the reset-on-change law, and the constructor edges. The load-bearing
 * pins drive the REAL loop-arming path through SynchronousLoop with a
 * recording sleeper — the observed interval walk IS the backoff contract,
 * and removing the reset law visibly corrupts it.
 */
final class PollingWatcherScheduleTest extends TestCase
{
    private ?string $scheduleTempBase = null;

    protected function tearDown(): void
    {
        if ($this->scheduleTempBase !== null && is_dir($this->scheduleTempBase)) {
            foreach (scandir($this->scheduleTempBase) ?: [] as $leftover) {
                if ($leftover !== '.' && $leftover !== '..' && is_file($this->scheduleTempBase . '/' . $leftover)) {
                    unlink($this->scheduleTempBase . '/' . $leftover);
                }
            }
            @rmdir($this->scheduleTempBase);
        }

        $this->scheduleTempBase = null;
        parent::tearDown();
    }

    public function testQuietGrowthWalksFromMinToTheHeldCap(): void
    {
        $path = $this->scheduleFile('quiet.conf', 'v1');
        $watcher = $this->scheduleWatcher(min: 0.01, max: 0.08, factor: 2.0);
        $watcher->on($path, static function (string $p, ?array $sig): void {
        });

        self::assertSame(0.01, $watcher->currentDelaySeconds(), 'the first poll waits the minimum');
        self::assertSame(0, $watcher->tick(), 'baseline is not a generation');
        self::assertSame(0.01, $watcher->currentDelaySeconds(), 'a pure baseline scan costs the schedule nothing');
        self::assertSame(0, $watcher->tick(), 'first quiet generation');
        self::assertSame(0.02, $watcher->currentDelaySeconds());
        self::assertSame(0, $watcher->tick());
        self::assertSame(0.04, $watcher->currentDelaySeconds());
        self::assertSame(0, $watcher->tick());
        self::assertSame(0.08, $watcher->currentDelaySeconds());
        self::assertSame(0, $watcher->tick());
        self::assertSame(0.08, $watcher->currentDelaySeconds(), 'max is a held ceiling, not a suggestion');
        self::assertSame(0, $watcher->tick());
        self::assertSame(0.08, $watcher->currentDelaySeconds());
    }

    public function testAChangedGenerationResetsTheQuietStreakToMin(): void
    {
        $path = $this->scheduleFile('reset.conf', 'v1');
        $watcher = $this->scheduleWatcher(min: 0.01, max: 0.08, factor: 2.0);
        $watcher->on($path, static function (string $p, ?array $sig): void {
        });

        self::assertSame(0, $watcher->tick(), 'baseline');
        self::assertSame(0, $watcher->tick(), 'quiet');
        self::assertSame(0, $watcher->tick(), 'quiet');
        self::assertSame(0.04, $watcher->currentDelaySeconds());

        file_put_contents($path, 'v2-with-a-different-length');
        self::assertSame(1, $watcher->tick());
        self::assertSame(0.01, $watcher->currentDelaySeconds(), 'reset-on-change: a watcher that just saw activity polls promptly');
    }

    public function testTheIntervalWalkRunsThroughTheRealLoopArms(): void
    {
        $path = $this->scheduleFile('walked.json', 'start');
        $observed = [];
        $fired = 0;

        $loop = SynchronousLoop::new(function (float $seconds) use (&$observed, &$loop, $path): void {
            $observed[] = $seconds;

            if (count($observed) === 4) {
                file_put_contents($path, 'changed-mid-sleep', FILE_APPEND);
            }

            if (count($observed) >= 6) {
                $loop->stop();
            }
        });

        $watcher = PollingWatcher::new(minSeconds: 0.01, maxSeconds: 0.08, factor: 2.0, loop: $loop);
        $watcher->on($path, static function (string $p, ?array $sig) use (&$fired): void {
            $fired++;
        });
        $watcher->watch();
        $loop->run();

        self::assertSame([0.01, 0.02, 0.04, 0.08, 0.01, 0.02], $observed, 'growth then reset then growth — through the timer path');
        self::assertSame(0.04, $watcher->currentDelaySeconds(), 'two quiet generations have re-grown by run() end');
        self::assertSame(1, $fired);
        $watcher->stop();
    }

    public function testConstructorEdgesRefuse(): void
    {
        $refusals = 0;
        $loop = SynchronousLoop::new(static function (float $seconds): void {
        });

        foreach ([
            [0.0, 10.0, 2.0],
            [-1.0, 10.0, 2.0],
            [5.0, 1.0, 2.0],
            [1.0, 10.0, 0.5],
        ] as [$min, $max, $factor]) {
            try {
                PollingWatcher::new(minSeconds: $min, maxSeconds: $max, factor: $factor, loop: $loop);
            } catch (\InvalidArgumentException $why) {
                $refusals++;
            }
        }

        try {
            PollingWatcher::new(minSeconds: INF, loop: $loop);
        } catch (\InvalidArgumentException $why) {
            $refusals++;
        }

        self::assertSame(5, $refusals, 'every schedule edge must fail fast');
    }

    private function scheduleWatcher(float $min, float $max, float $factor): PollingWatcher
    {
        return PollingWatcher::new(
            minSeconds: $min,
            maxSeconds: $max,
            factor: $factor,
            loop: SynchronousLoop::new(static function (float $seconds): void {
            }),
        );
    }

    private function scheduleFile(string $name, string $body): string
    {
        $path = $this->scheduleTempBase() . '/' . $name;
        file_put_contents($path, $body);

        return $path;
    }

    private function scheduleTempBase(): string
    {
        if ($this->scheduleTempBase === null) {
            $this->scheduleTempBase = sys_get_temp_dir() . '/sugar-async-fw-schedule-' . getmypid() . '-' . uniqid('', true);
            self::assertTrue(mkdir($this->scheduleTempBase, 0700));
        }

        return $this->scheduleTempBase;
    }
}
