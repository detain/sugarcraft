<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\PollingWatcher;
use SugarCraft\Async\SynchronousLoop;

/**
 * Behavioral pins for the ASYNC-FW stat-polling watcher: baseline polarity,
 * burst coalescing, appearance/disappearance edges, inode-leg detection,
 * disposal laws, and the manual-mode seam. Every test drives deterministic
 * generations through tick() or a SynchronousLoop — never a sleeping real
 * loop — and lives entirely inside a per-test unique temp directory.
 */
final class PollingWatcherTest extends TestCase
{
    private ?string $behaviorTempBase = null;

    protected function tearDown(): void
    {
        if ($this->behaviorTempBase !== null && is_dir($this->behaviorTempBase)) {
            foreach (scandir($this->behaviorTempBase) ?: [] as $leftover) {
                if ($leftover !== '.' && $leftover !== '..' && is_file($this->behaviorTempBase . '/' . $leftover)) {
                    unlink($this->behaviorTempBase . '/' . $leftover);
                }
            }
            @rmdir($this->behaviorTempBase);
        }

        $this->behaviorTempBase = null;
        parent::tearDown();
    }

    public function testFirstBaselineScanIsNeverAnEvent(): void
    {
        $path = $this->behaviorFile('serve.json', '{"first":true}');
        $seen = [];
        $watcher = $this->behaviorWatcher();
        $watcher->on($path, static function (string $p, ?array $sig) use (&$seen): void {
            $seen[] = [$p, $sig];
        });

        self::assertSame(0, $watcher->tick(), 'the first scan baselines silently');
        self::assertSame([], $seen);
        self::assertSame(0, $watcher->tick(), 'an unchanged file is not a generation of note');
    }

    public function testBurstBetweenTwoGenerationsCoalescesToOneCall(): void
    {
        $path = $this->behaviorFile('config.json', 'a=1');
        $calls = 0;
        $latestSig = null;
        $watcher = $this->behaviorWatcher();
        $watcher->on($path, static function (string $p, ?array $sig) use (&$calls, &$latestSig): void {
            $calls++;
            $latestSig = $sig;
        });
        $watcher->watch();

        foreach (['b', 'c', 'd', 'e', 'f'] as $extra) {
            file_put_contents($path, $extra, FILE_APPEND);
        }

        self::assertSame(1, $watcher->tick());
        self::assertSame(1, $calls, 'five writes, one callback — the newest state only');
        self::assertIsArray($latestSig);
        self::assertSame(8, $latestSig[3], 'coalescing never invents an intermediate size');

        file_put_contents($path, 'g', FILE_APPEND);
        self::assertSame(1, $watcher->tick());
        self::assertSame(2, $calls);
        self::assertSame(0, $watcher->tick());
        self::assertSame(2, $calls, 'a quiet generation must not re-fire');
    }

    public function testCreationAndDeletionAreBothChangesSignalledWithPostChangeState(): void
    {
        $path = $this->behaviorTempBase() . '/later.conf';
        $events = [];
        $watcher = $this->behaviorWatcher();
        $watcher->on($path, static function (string $p, ?array $sig) use (&$events): void {
            $events[] = $sig === null ? 'gone' : 'present';
        });
        $watcher->watch();

        self::assertSame(0, $watcher->tick(), 'pre-existing absence is the baseline, not an event');

        file_put_contents($path, 'born');
        self::assertSame(1, $watcher->tick());
        self::assertSame(['present'], $events);

        unlink($path);
        self::assertSame(1, $watcher->tick());
        self::assertSame(['present', 'gone'], $events);
        self::assertSame(0, $watcher->tick(), 'still-absent must not keep firing');
    }

    public function testSameSizeSameSecondReplaceIsDetectedByTheInodeLeg(): void
    {
        $body = str_repeat('x', 64);
        $path = $this->behaviorFile('republished.txt', $body);
        $sibling = $this->behaviorTempBase() . '/sibling.txt';
        $calls = 0;
        $firstInode = null;

        $watcher = $this->behaviorWatcher();
        $watcher->on($path, static function (string $p, ?array $sig) use (&$calls, &$firstInode): void {
            $calls++;
            $firstInode = $sig[1] ?? null;
        });
        $watcher->watch();

        // A rename-onto-target replace can carry an identical mtime second
        // and byte length; only device+inode distinguish the new file.
        file_put_contents($sibling, $body);
        $watchedBefore = stat($path);
        rename($sibling, $path);
        $watchedAfter = stat($path);

        self::assertSame($watchedBefore['size'], $watchedAfter['size']);
        self::assertNotSame($watchedBefore['ino'], $watchedAfter['ino'], 'fixture must exercise the inode leg');
        self::assertSame(1, $watcher->tick());
        self::assertSame(1, $calls);
        self::assertSame($watchedAfter['ino'], $firstInode);
    }

    public function testWatchWithoutRegistrationsRefuses(): void
    {
        $watcher = $this->behaviorWatcher();

        $this->expectException(\LogicException::class);
        $watcher->watch();
    }

    public function testLateRegistrationRefusedOnceStarted(): void
    {
        $path = $this->behaviorFile('locked.json', 'x');
        $watcher = $this->behaviorWatcher();
        $watcher->on($path, static function (string $p, ?array $sig): void {
        });
        $watcher->watch();

        $this->expectException(\LogicException::class);
        $watcher->on($path . 'b', static function (string $p, ?array $sig): void {
        });
    }

    public function testStopIsIdempotentAndDisposesHard(): void
    {
        $path = $this->behaviorFile('dead.json', 'x');
        $watcher = $this->behaviorWatcher();
        $watcher->on($path, static function (string $p, ?array $sig): void {
        });
        $watcher->watch();
        $watcher->stop();
        $watcher->stop();

        self::assertFalse($watcher->isWatching());
        file_put_contents($path, 'more', FILE_APPEND);

        try {
            $watcher->tick();
            self::fail('a stopped watcher must refuse polling, not swallow it');
        } catch (\LogicException $why) {
            self::assertStringContainsString('stopped', $why->getMessage());
        }

        $this->expectException(\LogicException::class);
        $watcher->watch();
    }

    public function testTwoPathsFireOnceEachPerGeneration(): void
    {
        $alpha = $this->behaviorFile('alpha', 'a');
        $omega = $this->behaviorFile('omega', 'o');
        $touched = [];
        $watcher = $this->behaviorWatcher();
        $watcher->on($alpha, static function (string $p, ?array $sig) use (&$touched): void {
            $touched[] = basename($p);
        });
        $watcher->on($omega, static function (string $p, ?array $sig) use (&$touched): void {
            $touched[] = basename($p);
        });
        $watcher->watch();

        file_put_contents($alpha, 'a2');
        file_put_contents($omega, 'o2');

        self::assertSame(2, $watcher->tick());
        self::assertSame(['alpha', 'omega'], $touched);
    }

    public function testReRegisteringAPathReplacesTheLiveMind(): void
    {
        $path = $this->behaviorFile('switch.json', 'one');
        $old = 0;
        $new = 0;
        $watcher = $this->behaviorWatcher();
        $watcher->on($path, static function (string $p, ?array $sig) use (&$old): void {
            $old++;
        });
        $watcher->on($path, static function (string $p, ?array $sig) use (&$new): void {
            $new++;
        });
        $watcher->watch();

        file_put_contents($path, 'grown');
        self::assertSame(1, $watcher->tick());
        self::assertSame(0, $old, 'one path, one live mind');
        self::assertSame(1, $new);
    }

    public function testCancelledSourceStopsTheWatcher(): void
    {
        $path = $this->behaviorFile('sourced.json', 'x');
        $source = new CancellationSource();
        $watcher = $this->behaviorWatcher($source);
        $watcher->on($path, static function (string $p, ?array $sig): void {
        });
        $watcher->watch();
        $source->cancel();

        self::assertFalse($watcher->isWatching());
        $this->expectException(\LogicException::class);
        $watcher->tick();
    }

    public function testManualModeNeverTouchesTheLoop(): void
    {
        $path = $this->behaviorFile('frame.json', 'tickless');
        $loop = SynchronousLoop::new(static function (float $seconds): void {
            throw new \LogicException('manual mode must not arm a sleeper');
        });
        $watcher = PollingWatcher::new(minSeconds: 0.25, loop: $loop);
        $fired = 0;
        $watcher->on($path, static function (string $p, ?array $sig) use (&$fired): void {
            $fired++;
        });

        self::assertSame(0, $watcher->tick(), 'baseline costs nothing');
        file_put_contents($path, 'changed');
        self::assertSame(1, $watcher->tick());
        self::assertSame(1, $fired);
    }

    private function behaviorWatcher(?CancellationSource $source = null): PollingWatcher
    {
        return PollingWatcher::new(
            minSeconds: 0.01,
            maxSeconds: 8.0,
            factor: 2.0,
            loop: SynchronousLoop::new(static function (float $seconds): void {
            }),
            source: $source,
        );
    }

    private function behaviorFile(string $name, string $body): string
    {
        $path = $this->behaviorTempBase() . '/' . $name;
        file_put_contents($path, $body);

        return $path;
    }

    private function behaviorTempBase(): string
    {
        if ($this->behaviorTempBase === null) {
            $this->behaviorTempBase = sys_get_temp_dir() . '/sugar-async-fw-' . getmypid() . '-' . uniqid('', true);
            self::assertTrue(mkdir($this->behaviorTempBase, 0700));
        }

        return $this->behaviorTempBase;
    }
}
