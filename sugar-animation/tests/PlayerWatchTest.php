<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\Frame;
use SugarCraft\Animation\Player;
use SugarCraft\Animation\Renderer;
use SugarCraft\Animation\TickMsg;
use SugarCraft\Animation\WatchMsg;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\TickRequest;

/**
 * E-10: the watch seam of {@see Player} — poll chain, in-place rebind, and
 * the reload hygiene rules (empty/absent reloads never touch the display;
 * policy survives a swap; position and laps reset with the file).
 *
 * No real timers and no sleeping: every scenario dispatches WatchMsg by
 * hand, exactly like the fake clock drives the E-03 schedule, so the
 * WATCH_POLL_SECONDS cadence is pinned by value, never by wall time.
 */
final class PlayerWatchTest extends TestCase
{
    private float $fakeNow = 0.0;

    /**
     * @return list<Frame>
     */
    private function frames(int $delay, int $count): array
    {
        $frames = [];
        for ($i = 0; $i < $count; $i++) {
            $frames[] = Frame::new(cells: ['xx'], delay: $delay);
        }

        return $frames;
    }

    /**
     * @param list<Frame> $frames
     */
    private function player(array $frames): Player
    {
        return Player::restoreForScheduleMemo(Player::new($frames), now: fn (): float => $this->fakeNow);
    }

    /**
     * SA-P4 (audit 011, arm -throw): a throwing probe keeps the pump alive —
     * display untouched, chain re-armed, and the next poll runs again.
     */
    public function testThrowingProbeKeepsDisplayAndChain(): void
    {
        $calls = (object) ['n' => 0];
        $probe = static function () use ($calls): ?array {
            $calls->n++;
            throw new \RuntimeException('probe exploded');
        };
        $player = Player::restoreForScheduleMemo(Player::new($this->frames(10, 3)), now: fn (): float => $this->fakeNow, watch: $probe);

        [$next, $cmd] = $player->update(new WatchMsg());

        self::assertSame($player->frames, $next->frames, 'a throwing poll must not rebind anything');
        self::assertNotNull($cmd, 'the chain must re-arm despite the throw');
        self::assertSame(1, $calls->n);
        // sugar-animation-026: the throw arm now carries a climbing failure
        // counter, so the instance is a copy — the pin is that NOTHING ELSE
        // rebounded.
        self::assertSame(1, $next->watchFailures, 'the first throw is counted');

        // The pump survives to poll again.
        [$next2, ] = $next->update(new WatchMsg());
        self::assertSame(2, $calls->n, 'the watch chain continued past the throw');
        self::assertSame($next->frames, $next2->frames, 'still no rebind — the chain is pure re-arming');
        self::assertSame(2, $next2->watchFailures, 'the consecutive count climbs toward the budget');
    }

    /**
     * sugar-animation-026: a permanently failing probe cannot poll forever
     * silently — the throw that carries the consecutive count past
     * WATCH_FAILURE_BUDGET parks the watchdog: probe dropped, chain not
     * re-armed, and the count surfaced for the host to read.
     */
    public function testPermanentlyFailingProbeParksAndSurfaces(): void
    {
        $calls = (object) ['n' => 0];
        $probe = static function () use ($calls): ?array {
            $calls->n++;
            throw new \RuntimeException('probe exploded');
        };
        $player = Player::restoreForScheduleMemo(Player::new($this->frames(10, 3)), now: fn (): float => $this->fakeNow, watch: $probe);

        // The budget's worth of throws keeps the re-arm default.
        for ($i = 1; $i <= Player::WATCH_FAILURE_BUDGET; $i++) {
            [$player, $cmd] = $player->update(new WatchMsg());
            self::assertNotNull($cmd, "throw {$i} of the budget must still re-arm");
            self::assertSame($i, $player->watchFailures);
            self::assertFalse($player->watchParked());
            self::assertCount(3, $player->frames, 'the display is untouched by the throws');
        }

        // The budget+1'th throw parks: no re-arm, probe dropped, count
        // readable.
        [$parked, $cmd] = $player->update(new WatchMsg());
        self::assertNull($cmd, 'the parked watch must not re-arm');
        self::assertTrue($parked->watchParked());
        self::assertSame(Player::WATCH_FAILURE_BUDGET + 1, $parked->watchFailures);
        self::assertSame(Player::WATCH_FAILURE_BUDGET + 1, $calls->n);

        // A parked Player is inert under manual WatchMsgs — the dead
        // watchdog polls zero further times.
        [$held, $cmd2] = $parked->update(new WatchMsg());
        self::assertSame($parked, $held);
        self::assertNull($cmd2);
        self::assertSame(Player::WATCH_FAILURE_BUDGET + 1, $calls->n);

        // Playback survives the park: the last good stream keeps running,
        // only the watcher died.
        $this->fakeNow += 0.1;
        [, $tick] = $parked->update(new TickMsg());
        self::assertNotNull($tick, 'the frame schedule is untouched by the parked watch');

        // init() of a parked Player arms the schedule alone — no resurrected
        // poll chain.
        $armed = $parked->init();
        self::assertNotNull($armed);
        self::assertNotInstanceOf(BatchMsg::class, $armed(), 'a parked watch does not re-arm through init');
    }

    /**
     * sugar-animation-026: the budget counts CONSECUTIVE throws — an
     * answering poll (even a null "nothing changed") heals the counter, so
     * transient failures keep the re-arm default and a later unbroken run
     * needs a fresh full budget before parking.
     */
    public function testTransientThrowsHealTheFailureCounter(): void
    {
        $state = (object) ['fail' => true, 'n' => 0, 'answer' => null];
        $probe = static function () use ($state): ?array {
            $state->n++;
            if ($state->fail) {
                throw new \RuntimeException('transient');
            }

            return $state->answer;
        };
        $player = Player::restoreForScheduleMemo(Player::new($this->frames(10, 3)), now: fn (): float => $this->fakeNow, watch: $probe);

        [$player, $cmd] = $player->update(new WatchMsg());
        self::assertNotNull($cmd);
        self::assertSame(1, $player->watchFailures);

        // The heal rides EVERY answering arm — including a reload onto a
        // fresh stream, which must not inherit the old strikes.
        $state->fail = false;
        $state->answer = ['frames' => $this->frames(20, 4), 'loops' => null];
        [$healed, $cmd] = $player->update(new WatchMsg());
        self::assertSame(0, $healed->watchFailures, 'an answering probe resets the consecutive count');
        self::assertFalse($healed->watchParked());
        self::assertNotNull($cmd, 'the chain keeps polling after the heal');
        self::assertCount(4, $healed->frames, 'the reload landed and carried the healed counter');
        $state->answer = null;

        // A fresh full budget of throws is needed before the park: the
        // healed run did not inherit the old strike.
        $state->fail = true;
        for ($i = 1; $i <= Player::WATCH_FAILURE_BUDGET; $i++) {
            [$healed, $cmd] = $healed->update(new WatchMsg());
            self::assertNotNull($cmd, "a healed run re-arms through a fresh budget (strike {$i})");
        }
        [, $cmd] = $healed->update(new WatchMsg());
        self::assertNull($cmd, 'and parks at the same budget as a cold run');

        // Re-attaching through withWatch() clears the parked state.
        $revived = $healed->withWatch($probe);
        self::assertSame(0, $revived->watchFailures, 'attaching a probe starts the budget clean');
        self::assertFalse($revived->watchParked());
    }

    /**
     * SA-P4 (audit 011, arm -loops): a non-positive loop count from a host
     * probe reads as forever — never handed raw to the throwing withLoops()
     * door, never silently rewritten to one play.
     */
    public function testNonPositiveLoopBoundFromProbeReadsAsForever(): void
    {
        $fresh = $this->frames(20, 5);
        $probe = static fn (): array => ['frames' => $fresh, 'loops' => 0];
        $player = Player::restoreForScheduleMemo(Player::new($this->frames(10, 3)), now: fn (): float => $this->fakeNow, watch: $probe);

        [$next, ] = $player->update(new WatchMsg());

        self::assertNull($next->loops, 'raw 0 means forever (Netscape law)');
        self::assertCount(5, $next->frames, 'the frame swap itself still lands');
    }

    /**
     * SA-P4 (audit 018): unchanged-poll coalescing — a memoised probe that
     * re-answers with the IDENTICAL stream re-arms without a rebind: index,
     * epoch and display carry on; only real change restarts playback.
     */
    public function testMemoisedUnchangedStreamDoesNotRebind(): void
    {
        $stream = $this->frames(10, 3);
        $probe = static fn (): array => ['frames' => $stream, 'loops' => null];
        $player = Player::restoreForScheduleMemo(Player::new($stream), now: fn (): float => $this->fakeNow, watch: $probe);

        // Walk onto frame 2 so a spurious rebind (index -> 0) is visible.
        $this->fakeNow += 0.1;
        [$walked, ] = $player->update(new TickMsg());
        self::assertSame(1, $walked->index, 'fixture walked');

        [$held, $cmd] = $walked->update(new WatchMsg());

        self::assertSame($walked, $held, 'an identical re-answer must not rebind');
        self::assertSame(1, $held->index, 'position survives the unchanged poll');
        self::assertNotNull($cmd, 'the 10 ms chain still re-arms (stat keeps running)');
    }

    /**
     * A probe replaying a script: each entry is returned in order, the last
     * one repeats forever. Counts invocations.
     *
     * @param list<array{frames: list<Frame>, loops: ?int}|null> $script
     *
     * @return array{0: \Closure():?(array{frames: list<Frame>, loops: ?int}), 1: \stdClass}
     */
    private function scriptedProbe(array $script): array
    {
        $calls = (object) ['n' => 0];
        $probe = static function () use ($script, $calls): ?array {
            $result = $script[min($calls->n, count($script) - 1)];
            $calls->n++;

            return $result;
        };

        return [$probe, $calls];
    }

    private function requestOf(?\Closure $cmd): ?TickRequest
    {
        if ($cmd === null) {
            return null;
        }
        $msg = $cmd();
        $this->assertInstanceOf(TickRequest::class, $msg);

        /** @var TickRequest $msg */
        return $msg;
    }

    public function testUnArmedPlayerIgnoresWatchMsg(): void
    {
        $player = $this->player($this->frames(25, 3));
        [$same, $cmd] = $player->update(new WatchMsg());
        $this->assertSame($player, $same, 'an unwatched Player must not even run the absent-probe path');
        $this->assertNull($cmd);
    }

    public function testInitWithoutWatchKeepsTheLegacySingleArm(): void
    {
        $player = $this->player($this->frames(25, 3));
        $request = $this->requestOf($player->init());
        $this->assertNotNull($request, 'a playing Player arms its schedule on init');
        $this->assertSame(0.25, $request->seconds);
    }

    public function testInitWithWatchBatchesScheduleAndPoll(): void
    {
        [$probe, ] = $this->scriptedProbe([null]);
        $player = $this->player($this->frames(25, 3))->withWatch($probe);
        $msg = $player->init();
        $this->assertNotNull($msg);
        $batch = $msg();
        $this->assertInstanceOf(BatchMsg::class, $batch);
        $this->assertCount(2, $batch->cmds, 'init arms exactly two chains: the frame schedule and the watch poll');

        $requests = [];
        foreach ($batch->cmds as $cmd) {
            $produced = $cmd();
            $this->assertInstanceOf(TickRequest::class, $produced);
            $requests[] = $produced;
        }
        $this->assertSame(0.25, $requests[0]->seconds, 'schedule arm unchanged by the watch');
        $this->assertSame(Player::WATCH_POLL_SECONDS, $requests[1]->seconds, 'the poll rides the chicle 10 ms cadence, armed not slept');
        $this->assertInstanceOf(WatchMsg::class, ($requests[1]->produce)());
    }

    public function testInitWhilePausedWithWatchArmsOnlyThePoll(): void
    {
        [$probe, ] = $this->scriptedProbe([null]);
        $player = $this->player($this->frames(25, 3))->withWatch($probe);
        [$paused] = $player->update(new KeyMsg(KeyType::Space, ' '));
        $msg = $paused->init();
        $this->assertNotNull($msg, 'a paused watcher still polls — a new file must still land');
        $this->assertInstanceOf(TickRequest::class, $msg());
    }

    public function testNoChangePollKeepsPlayerAndReArms(): void
    {
        [$probe, $calls] = $this->scriptedProbe([null]);
        $player = $this->player($this->frames(25, 3))->withWatch($probe);

        [$same, $cmd] = $player->update(new WatchMsg());
        $this->assertSame($player, $same);
        $request = $this->requestOf($cmd);
        $this->assertNotNull($request);
        $this->assertSame(Player::WATCH_POLL_SECONDS, $request->seconds);
        $this->assertSame(1, $calls->n, 'one poll, one probe run');

        [$same2, $cmd2] = $same->update(new WatchMsg());
        $this->assertSame($player, $same2, 'the chain must be pure re-arming, never an accidental rebuild');
        $this->assertNotNull($cmd2);
        $this->assertSame(2, $calls->n);
    }

    public function testHostIntervalOverridesTheCadenceOnEveryArm(): void
    {
        [$probe, ] = $this->scriptedProbe([null, null]);
        $player = $this->player($this->frames(25, 3))->withWatch($probe, 0.25);

        $msg = $player->init();
        $this->assertNotNull($msg);
        $batch = $msg();
        $this->assertInstanceOf(BatchMsg::class, $batch);
        $this->assertCount(2, $batch->cmds);
        $poll = ($batch->cmds[1])();
        $this->assertInstanceOf(TickRequest::class, $poll);
        $this->assertSame(0.25, $poll->seconds, 'init arms the poll at the host override');
        $this->assertInstanceOf(WatchMsg::class, ($poll->produce)());

        [, $cmd] = $player->update(new WatchMsg());
        $request = $this->requestOf($cmd);
        $this->assertNotNull($request);
        $this->assertSame(0.25, $request->seconds, 'the re-arm keeps the override — it rides the seam');
    }

    public function testNullIntervalMeansTheConstantDefault(): void
    {
        [$probe, ] = $this->scriptedProbe([null]);
        $player = $this->player($this->frames(25, 3))->withWatch($probe, null);
        $this->assertNull($player->watchInterval);

        [, $cmd] = $player->update(new WatchMsg());
        $request = $this->requestOf($cmd);
        $this->assertNotNull($request);
        $this->assertSame(Player::WATCH_POLL_SECONDS, $request->seconds, 'explicit null is the default, not a reset hole');
    }

    public function testRefusesANonPositiveOrNonFiniteInterval(): void
    {
        [$probe, ] = $this->scriptedProbe([null]);
        $player = $this->player($this->frames(25, 3));
        foreach ([0.0, -0.5, \INF, -\INF, \NAN] as $junk) {
            try {
                $player->withWatch($probe, $junk);
                $this->fail('interval ' . var_export($junk, true) . ' must refuse');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringStartsWith('sugar-animation: Player::withWatch()', $e->getMessage());
            }
        }
    }

    public function testReloadRebindsResetsPositionAndReDerivesLoops(): void
    {
        $second = $this->frames(50, 5);
        [$probe, ] = $this->scriptedProbe([
            null,
            ['frames' => $second, 'loops' => 2],
        ]);
        $player = $this->player($this->frames(25, 3))
            ->withLoops(7)
            ->withFixedFps(4.0)
            ->withMaxSeconds(30.0)
            ->withWatch($probe);

        // One poll at index 0 (no change), then the change lands.
        [$player, $cmd] = $player->update(new WatchMsg());
        $this->assertNotNull($cmd);

        // Step by hand so the swap demonstrably resets the index too.
        [$player, ] = $player->update(new KeyMsg(KeyType::Right, ''));
        $this->assertSame(1, $player->index);

        [$next, $cmd] = $player->update(new WatchMsg());
        $request = $this->requestOf($cmd);
        $this->assertNotNull($request, 'the chain survives the reload for the next change');
        $this->assertSame(Player::WATCH_POLL_SECONDS, $request->seconds);

        $this->assertNotSame($player, $next);
        $this->assertCount(5, $next->frames, 'the new stream is in place');
        $this->assertSame(0, $next->index, 'position restarts with the file');
        $this->assertSame(2, $next->loops, 'the loop bound re-derives from the reload, it is not carried policy');
        $this->assertSame(4.0, $next->fixedFps, 'cadence survives the swap');
        $this->assertSame(30.0, $next->maxSeconds, 'duration bound survives the swap');

        // The epoch re-anchored with the null anchor: the first tick after
        // the reload anchors the new stream by the E-03 next-arrival law
        // (fixedFps 4 -> 0.25 s period), and playback walks the NEW frames.
        $this->fakeNow += 0.25;
        [$after, ] = $next->update(new TickMsg());
        $this->assertSame(1, $after->index, 'the reloaded stream plays');
        $this->assertCount(5, $after->frames);
    }

    public function testEmptyReloadNeverTouchesTheDisplay(): void
    {
        // chicle's failed-load guard: a GIF caught mid-rewrite decodes to
        // nothing; the watcher must keep the last good stream playing, not
        // flash "(no frames)" and not clobber the loop bound.
        [$probe, ] = $this->scriptedProbe([['frames' => [], 'loops' => 5]]);
        $player = $this->player($this->frames(25, 3))->withWatch($probe);
        [$same, $cmd] = $player->update(new WatchMsg());
        $this->assertSame($player, $same);
        $this->assertSame(3, count($same->frames));
        $this->assertNull($same->loops, 'loops only change when a stream actually lands');
        $request = $this->requestOf($cmd);
        $this->assertNotNull($request);
        $this->assertSame(Player::WATCH_POLL_SECONDS, $request->seconds, 'a bad file keeps being watched — the write may still be landing');
    }

    public function testWatchSurvivesReloadAndWithFramesKeepsLoopsWithoutProbe(): void
    {
        $probeCount = (object) ['n' => 0];
        $probe = static function () use ($probeCount): ?array {
            $probeCount->n++;

            return null;
        };
        $player = $this->player($this->frames(25, 3))->withLoops(4)->withWatch($probe);

        $publicSwap = $player->withFrames($this->frames(75, 2));
        $this->assertSame(4, $publicSwap->loops, 'a bare withFrames() keeps the loop bound — only a watch reload re-derives it from bytes');
        $this->assertCount(2, $publicSwap->frames);
        $this->assertSame(0, $publicSwap->index);

        [$after, $cmd] = $player->update(new WatchMsg());
        $this->assertNotNull($cmd, 'the seam rides the mutate copy — reloads never lose the watcher');
        $this->assertSame(1, $probeCount->n);
    }

    public function testPausedWatcherStillSwapsFrames(): void
    {
        [$probe, ] = $this->scriptedProbe([['frames' => $this->frames(50, 6), 'loops' => null]]);
        $player = $this->player($this->frames(25, 3))->withWatch($probe);
        [$paused, ] = $player->update(new KeyMsg(KeyType::Space, ' '));
        [$next, $cmd] = $paused->update(new WatchMsg());
        $this->assertTrue($next->paused, 'a reload must not silently resume a hand-paused player');
        $this->assertCount(6, $next->frames);
        $this->assertNull($next->loops);
        $this->assertNotNull($cmd);
    }

    public function testPresetSurvivesTheSwap(): void
    {
        [$probe, ] = $this->scriptedProbe([['frames' => $this->frames(25, 2), 'loops' => null]]);
        $player = $this->player($this->frames(25, 3))
            ->withWatch($probe)
            ->update(new KeyMsg(KeyType::Char, 'd'))[0];
        $this->assertSame(Renderer::PRESET_DENSITY, $player->preset);
        [$next, ] = $player->update(new WatchMsg());
        $this->assertSame(Renderer::PRESET_DENSITY, $next->preset, 'display choice is session policy, not file state');
    }

    public function testDelayClosureIsConsultedOnEveryReArm(): void
    {
        // P4-3d: a \Closure cadence is consulted at EVERY arm, so a
        // state-aware schedule (the sugar-async PollingWatcher backoff)
        // widens the wait generation by generation while the file stays
        // quiet — one consult per armed poll, never a captured number.
        $ticks = (object) ['n' => 0];
        $delay = static function () use ($ticks): float {
            $ticks->n++;

            return 0.01 * (2 ** ($ticks->n - 1));
        };

        [$probe, ] = $this->scriptedProbe([null]);
        $player = $this->player($this->frames(25, 3))->withWatch($probe, $delay);

        $batch = ($player->init())();
        $this->assertInstanceOf(BatchMsg::class, $batch);
        $request = ($batch->cmds[1])();
        $this->assertInstanceOf(TickRequest::class, $request);
        $this->assertSame(0.01, $request->seconds, 'the first arm asks the closure');

        [$next, $cmd] = $player->update(new WatchMsg());
        $this->assertSame($player, $next, 'a silent poll never rebinds');
        $this->assertSame(0.02, $this->requestOf($cmd)?->seconds, 'the re-arm re-consults — the schedule grew');

        [, $cmd] = $next->update(new WatchMsg());
        $this->assertSame(0.04, $this->requestOf($cmd)?->seconds, 'and again: backoff rides one seam');
        $this->assertSame(3, $ticks->n, 'exactly one consult per armed poll');
    }

    public function testDelayClosureResultIsValidatedAtArmNotAtTheSetter(): void
    {
        [$probe, ] = $this->scriptedProbe([null]);

        // The seam CANNOT vet a future number: 0.0 passes at attach time.
        $player = $this->player($this->frames(25, 3))->withWatch($probe, static fn (): float => 0.0);
        $this->assertInstanceOf(Player::class, $player);

        try {
            $player->update(new WatchMsg());
            $this->fail('a zero delay closure result must be refused at arm time');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringStartsWith('sugar-animation: Player::withWatch()', $e->getMessage());
            $this->assertStringContainsString('the delay closure returned', $e->getMessage());
        }

        // Cmd::tick() wants a float; an int return is a host bug — fail loud.
        $strict = $this->player($this->frames(25, 3))->withWatch($probe, static fn (): int => 5);
        try {
            $strict->update(new WatchMsg());
            $this->fail('a non-float delay closure result must be refused at arm time');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('the delay closure returned 5', $e->getMessage());
        }
    }

    public function testCadenceVocabularyRidesTheSeamUntouched(): void
    {
        [$probe, ] = $this->scriptedProbe([null]);
        $player = $this->player($this->frames(25, 3));

        $this->assertSame(0.25, $player->withWatch($probe, 0.25)->watchInterval, 'a float stays a float');

        $closure = static fn (): float => 0.02;
        $this->assertSame($closure, $player->withWatch($probe, $closure)->watchInterval, 'the closure rides the seam by identity');

        $this->assertNull($player->withWatch($probe, null)->watchInterval, 'null still means the constant default');
    }
}
