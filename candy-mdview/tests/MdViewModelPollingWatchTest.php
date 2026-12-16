<?php

declare(strict_types=1);

namespace SugarCraft\MdView\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\PollingWatcher;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\TickRequest;
use SugarCraft\MdView\MdViewModel;
use SugarCraft\MdView\ReloadTickMsg;

/**
 * Adaptive file-watch: the pager's reload sweep consuming
 * SugarCraft\Async\PollingWatcher (D25, ASYNC-FW consumption half).
 *
 * Everything here is driven by dispatching {@see ReloadTickMsg} straight
 * into update() — the watcher runs in MANUAL mode, so no loop timer is
 * ever armed and no wall-clock is burned. Pins target the Watcher laws
 * the model inherits: the first tick baselines and is never an event; a
 * changed generation queues exactly one deferred apply; the [dev, inode,
 * mtime, size] fingerprint is shared by both arms, so the inode swap is
 * caught either way; the re-armed TickRequest's seconds ARE the watcher's
 * bounded ladder (min at start and after any change, doubling per quiet
 * generation up to max); quit drops the arm.
 *
 * @covers \SugarCraft\MdView\MdViewModel
 * @covers \SugarCraft\Async\PollingWatcher
 */
final class MdViewModelPollingWatchTest extends TestCase
{
    private const FLOOR_SECONDS = 0.5;
    private const CEILING_SECONDS = 8.0;

    private ?string $polledPath = null;

    protected function tearDown(): void
    {
        if ($this->polledPath !== null) {
            if (is_dir($this->polledPath)) {
                rmdir($this->polledPath);
            } elseif (is_file($this->polledPath)) {
                unlink($this->polledPath);
            }
        }
        $this->polledPath = null;

        parent::tearDown();
    }

    private function pollingTempFile(string $contents = 'v1'): string
    {
        $this->polledPath = tempnam(sys_get_temp_dir(), 'mdview-p9d-watch-');
        $this->assertIsString($this->polledPath);
        file_put_contents($this->polledPath, $contents);

        return $this->polledPath;
    }

    /** Identity re-render stand-in; distinct name from the fixed-arm suite. */
    private function markerPollingRender(): \Closure
    {
        return static fn(string $markdown): string => 'RENDERED<' . $markdown . '>';
    }

    private function ladderWatcher(): PollingWatcher
    {
        return PollingWatcher::new(self::FLOOR_SECONDS, self::CEILING_SECONDS, 2.0);
    }

    private function adaptiveArmed(string $contents = 'v1'): MdViewModel
    {
        $path = $this->pollingTempFile($contents);

        return MdViewModel::fromContent('RENDERED<' . $contents . '>', 40, 5)
            ->withPollingWatch($path, $this->markerPollingRender(), $this->ladderWatcher());
    }

    /** One manual generation: dispatch the reload tick, keep the model. */
    private function driveTick(MdViewModel $m): MdViewModel
    {
        [$next, ] = $m->update(new ReloadTickMsg());

        return $next;
    }

    public function testAdaptiveArmFlipsTheModeWhileFixedArmStaysByteCompatible(): void
    {
        $path = $this->pollingTempFile('v1');
        $fixed = MdViewModel::fromContent('RENDERED<v1>', 40, 5)
            ->withWatch($path, $this->markerPollingRender());

        self::assertTrue($fixed->isWatching());
        self::assertFalse($fixed->isAdaptiveWatch(), 'withWatch stays the fixed pump');
        self::assertNull($fixed->watchDelaySeconds());
        $fixedCmd = $fixed->init();
        self::assertNotNull($fixedCmd);
        self::assertSame(MdViewModel::RELOAD_POLL_SECONDS, $fixedCmd()->seconds);

        $adaptive = $this->adaptiveArmed();
        self::assertTrue($adaptive->isWatching());
        self::assertTrue($adaptive->isAdaptiveWatch());
        self::assertSame(self::FLOOR_SECONDS, $adaptive->watchDelaySeconds(), 'fresh watcher starts at the floor');
        $adaptiveCmd = $adaptive->init();
        self::assertNotNull($adaptiveCmd);
        self::assertSame(self::FLOOR_SECONDS, $adaptiveCmd()->seconds);
    }

    public function testFirstTickIsABaselineAndStateAtBaselineTimeIsNeverAnEvent(): void
    {
        $path = $this->pollingTempFile('v1');
        $m = MdViewModel::fromContent('RENDERED<v1>', 40, 5)
            ->withPollingWatch($path, $this->markerPollingRender(), $this->ladderWatcher());

        // Edits between arming and the FIRST tick are invisible by law: the
        // first scan baselines whatever exists then, it is not an event.
        file_put_contents($path, 'v2-with-a-different-size');
        $m = $this->driveTick($m);
        self::assertFalse($m->pendingReload, 'baseline scan must not queue a reload');
        self::assertSame(0, $m->reloadCount);
        self::assertSame(self::FLOOR_SECONDS, $m->watchDelaySeconds(), 'a baseline-only watcher still waits the floor');

        // Still nothing on a quiet second generation: the v2 state is the
        // baseline now, not a pending change.
        $m = $this->driveTick($m);
        self::assertFalse($m->pendingReload);
        self::assertSame(0, $m->reloadCount);

        // A change AFTER the baseline is detected, then applied deferred.
        file_put_contents($path, 'v3');
        $m = $this->driveTick($m);
        self::assertTrue($m->pendingReload, 'changed generation queues the apply');
        self::assertStringContainsString('RENDERED<v1>', $m->view(), 'the frame holds until the deferred apply');
        $m = $this->driveTick($m);
        self::assertSame(1, $m->reloadCount);
        self::assertStringContainsString('RENDERED<v3>', $m->view());
    }

    public function testQuietGenerationsClimbTheLadderAndAChangeResetsIt(): void
    {
        $m = $this->adaptiveArmed();
        $m = $this->driveTick($m); // baseline only — costs the schedule nothing
        self::assertSame(self::FLOOR_SECONDS, $m->watchDelaySeconds());

        $m = $this->driveTick($m); // quiet 1
        self::assertSame(1.0, $m->watchDelaySeconds());
        $m = $this->driveTick($m); // quiet 2
        self::assertSame(2.0, $m->watchDelaySeconds());
        $m = $this->driveTick($m); // quiet 3
        self::assertSame(4.0, $m->watchDelaySeconds());
        $m = $this->driveTick($m); // quiet 4
        self::assertSame(self::CEILING_SECONDS, $m->watchDelaySeconds());
        $m = $this->driveTick($m); // quiet 5 — capped, never past max
        self::assertSame(self::CEILING_SECONDS, $m->watchDelaySeconds(), 'the ladder is bounded by the ceiling');

        $path = $this->polledPath;
        $this->assertIsString($path);
        file_put_contents($path, 'changed');
        $m = $this->driveTick($m);
        self::assertTrue($m->pendingReload);
        self::assertSame(self::FLOOR_SECONDS, $m->watchDelaySeconds(), 'a changed generation resets to the floor');

        $m = $this->driveTick($m); // apply
        self::assertSame(1, $m->reloadCount);
        $m = $this->driveTick($m); // quiet again — climbing restarts from the floor
        self::assertSame(1.0, $m->watchDelaySeconds());
    }

    public function testReArmedTickRequestSecondsMirrorTheWatchersLadder(): void
    {
        $m = $this->adaptiveArmed();
        $seen = [];
        for ($i = 0; $i < 4; $i++) {
            [$m, $cmd] = $m->update(new ReloadTickMsg());
            self::assertNotNull($cmd, 'each handled sweep re-arms the next tick');
            $request = $cmd();
            self::assertInstanceOf(TickRequest::class, $request);
            $seen[] = $request->seconds;
        }

        // The arm issued after the baseline still waits the floor; quiet
        // generations double; TickRequest consumers see exactly the ladder.
        self::assertSame([0.5, 1.0, 2.0, 4.0], $seen);
    }

    public function testBurstsCoalesceToOneReloadPerGeneration(): void
    {
        $m = $this->adaptiveArmed();
        $path = $this->polledPath;
        $this->assertIsString($path);
        $m = $this->driveTick($m); // baseline

        // Several writes land inside ONE inter-generation window (manual
        // mode: nothing ticks between them) — one changed generation, one
        // queued apply, one reload that converges on the latest bytes.
        file_put_contents($path, 'burst-a');
        file_put_contents($path, 'burst-b-longer');
        $m = $this->driveTick($m);
        self::assertTrue($m->pendingReload);
        $m = $this->driveTick($m);
        self::assertSame(1, $m->reloadCount, 'the burst must pay exactly one reload');
        self::assertStringContainsString('RENDERED<burst-b-longer>', $m->view());
    }

    public function testInodeSwapWithIdenticalTupleIsCaughtByBothArms(): void
    {
        $path = $this->pollingTempFile('AAAA');
        $baseline = filemtime($path);
        $this->assertIsInt($baseline);

        $fixed = MdViewModel::fromContent('RENDERED<AAAA>', 40, 5)->withWatch($path, $this->markerPollingRender());
        $adaptive = MdViewModel::fromContent('RENDERED<AAAA>', 40, 5)
            ->withPollingWatch($path, $this->markerPollingRender(), $this->ladderWatcher());
        $adaptive = $this->driveTick($adaptive); // watcher baselines [dev,ino,mtime,size]

        // Same size, same mtime, DIFFERENT inode: rename a prepared twin over
        // the watched path. Both arms now read the same (dev, inode, mtime,
        // size) fingerprint, so either catches the swap.
        $twin = tempnam(sys_get_temp_dir(), 'mdview-p9d-twin-');
        $this->assertIsString($twin);
        file_put_contents($twin, 'BBBB');
        touch($twin, $baseline);
        self::assertTrue(rename($twin, $path));

        $fixedSwept = $this->driveTick($fixed);
        self::assertTrue($fixedSwept->pendingReload, 'the widened fixed tuple catches the inode swap');
        $fixedApplied = $this->driveTick($fixedSwept);
        self::assertSame(1, $fixedApplied->reloadCount);
        self::assertStringContainsString('RENDERED<BBBB>', $fixedApplied->view());

        $adaptiveSwept = $this->driveTick($adaptive);
        self::assertTrue($adaptiveSwept->pendingReload, 'the 4-field fingerprint catches the inode swap');
        $applied = $this->driveTick($adaptiveSwept);
        self::assertSame(1, $applied->reloadCount);
        self::assertStringContainsString('RENDERED<BBBB>', $applied->view());
    }

    public function testForceReloadQueuesTheApplyOnTheAdaptiveArmWithoutAWatcherChange(): void
    {
        $m = $this->adaptiveArmed();
        $path = $this->polledPath;
        $this->assertIsString($path);
        $m = $this->driveTick($m); // baseline

        file_put_contents($path, 'forced');
        [$forced, ] = $m->update(new KeyMsg(KeyType::Char, 'r'));
        self::assertTrue($forced->pendingReload, 'r forces the apply even with no queued change');

        $applied = $this->driveTick($forced); // pendingReload short-circuits the sweep
        self::assertSame(1, $applied->reloadCount);
        self::assertStringContainsString('RENDERED<forced>', $applied->view());
    }

    public function testRefusedApplyUnderTheAdaptiveArmBlocksThenConverges(): void
    {
        $m = $this->adaptiveArmed('original');
        $path = $this->polledPath;
        $this->assertIsString($path);
        $m = $this->driveTick($m); // baseline

        unlink($path);
        mkdir($path); // deletion is a change; the apply pass then cannot read a directory
        $m = $this->driveTick($m);
        self::assertTrue($m->pendingReload);
        $blocked = $this->driveTick($m);
        self::assertSame(0, $blocked->reloadCount, 'a refused apply never re-renders');
        self::assertTrue($blocked->reloadBlocked, 'the header carries the ↻! blocked marker');
        self::assertStringContainsString('RENDERED<original>', $blocked->view(), 'the refusal keeps the last good frame');

        rmdir($path);
        file_put_contents($path, 'back'); // recreation is a change again
        $m = $this->driveTick($blocked);
        self::assertTrue($m->pendingReload, 'a refused state must not stop watching');
        $m = $this->driveTick($m);
        self::assertSame(1, $m->reloadCount);
        self::assertFalse($m->reloadBlocked, 'the next accepted reload clears the flag');
        self::assertStringContainsString('RENDERED<back>', $m->view());
    }

    public function testQuitDropsTheAdaptiveArm(): void
    {
        $m = $this->adaptiveArmed();
        [$exited, $quitCmd] = $m->update(new KeyMsg(KeyType::Char, 'q'));

        self::assertTrue($exited->exited);
        self::assertNull($exited->watchPath);
        self::assertFalse($exited->isAdaptiveWatch());
        self::assertNull($exited->watchDelaySeconds());
        self::assertNotNull($quitCmd);
    }

    public function testQuitDisposesTheDroppedWatcherAndNotMerelyTheHandle(): void
    {
        $path = $this->pollingTempFile('v1');
        $watcher = $this->ladderWatcher();
        $m = MdViewModel::fromContent('RENDERED<v1>', 40, 5)
            ->withPollingWatch($path, $this->markerPollingRender(), $watcher);

        // Before quit the caller's handle is still live: a manual tick
        // baselines and answers with an int generation count (never an
        // event), so a red post-quit refusal below cannot be a vacuous
        // "was always stopped" artifact.
        self::assertIsInt($watcher->tick());

        [$exited, ] = $m->update(new KeyMsg(KeyType::Char, 'q'));
        self::assertTrue($exited->exited);

        // The dropped watcher is disposed, not just forgotten: stop() ran
        // on the quit path, so tick() now refuses with the same law that
        // releases a CancellationSource registration. Removing the quit
        // path's stop() reddens exactly this leg.
        $this->expectException(\LogicException::class);
        $watcher->tick();
    }

    public function testStoppedWatcherIsRefusedAtRegistrationPerTheStartContract(): void
    {
        $path = $this->pollingTempFile('v1');
        $dead = $this->ladderWatcher();
        $dead->stop();

        $this->expectException(\LogicException::class);
        MdViewModel::fromContent('RENDERED<v1>', 40, 5)
            ->withPollingWatch($path, $this->markerPollingRender(), $dead);
    }

    public function testForeignTickIdNeverConsumesAGeneration(): void
    {
        $m = $this->adaptiveArmed();
        [$same, ] = $m->update(new ReloadTickMsg('other.tick'));

        self::assertFalse($same->pendingReload, 'a foreign id must not sweep');
        self::assertSame(0, $same->reloadCount);
        self::assertSame(self::FLOOR_SECONDS, $same->watchDelaySeconds(), 'no tick means no ladder movement');
    }

    public function testModelUsesWatcherSweepDirectlyAndKeepsTupleBookkeepingForApply(): void
    {
        // Structural: the adaptive detect path delegates the stat to the
        // watcher — the source routes through tick() and never re-spells a
        // polling loop of its own (no second pump per session).
        $src = (string) file_get_contents(\dirname(__DIR__) . '/src/MdViewModel.php');
        self::assertStringContainsString('$this->polling->tick() > 0', $src);
        self::assertStringNotContainsString('usleep(', $src);
        self::assertLessThan(3, substr_count($src, 'new self('), 'state derivation stays single-mutate plus genesis');
    }
}
