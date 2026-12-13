<?php

declare(strict_types=1);

namespace SugarCraft\Video\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Video\AudioPlayer;

/**
 * Pins for the AudioPlayer onExit seam (BO-L5 #29a): the natural-termination
 * notice an auto-advance UI needs, with the once-per-spawn contract the
 * SV-L49/049 sighting point now carries.
 *
 * The seam must fire EXACTLY ONCE per real spawn, ONLY for terminations the
 * child caused itself (the isPlaying() not-running sighting) — never for
 * parent-initiated pause()/stop() closes, never for children that were never
 * spawned, and never twice even when a throwing callback or repeated polls
 * knock on the same door again.
 *
 * @covers \SugarCraft\Video\AudioPlayer
 */
final class AudioPlayerExitCallbackTest extends TestCase
{
    /**
     * A player whose every spawn is a real /bin/sh child with a scripted
     * exit, wired to an optional notice sink. $argv can be re-pointed
     * between generations (the SV-L49/049 two-generation idiom).
     *
     * @param list<string> $argv
     */
    private function exitProber(array $argv, ?\Closure $notice): AudioPlayer
    {
        return new class('/tmp/video.mp4', $argv, $notice) extends AudioPlayer {
            /**
             * @param list<string> $argv
             */
            public function __construct(
                string $videoPath,
                public array $argv,
                ?\Closure $notice,
            ) {
                parent::__construct($videoPath, onExit: $notice);
            }

            /**
             * @return list<string>|null
             */
            protected function buildCommand(): ?array
            {
                return $this->argv;
            }
        };
    }

    /**
     * SV-M22/022: the suite's ready-poll idiom — AudioPlayerTeardownTest's
     * ready-file loop generalized to any predicate. Sleep in 10 ms steps until
     * the predicate holds or the ceiling elapses; returns whether it held.
     * Load-sensitive "must be up shortly after start()" asserts must measure
     * readiness, not the size of a blind settle window.
     */
    private function waitUntil(callable $ready, float $ceilingSeconds): bool
    {
        $deadline = microtime(true) + $ceilingSeconds;
        while (microtime(true) < $deadline) {
            if ($ready()) {
                return true;
            }
            usleep(10_000);
        }

        return (bool) $ready();
    }

    public function testANaturalExitNotifiesOnceWithTheChildCode(): void
    {
        $codes = [];
        $player = $this->exitProber(['sh', '-c', 'sleep 0.3; exit 7'], static function (int $code) use (&$codes): void {
            $codes[] = $code;
        });

        $player->start();
        $this->assertTrue($this->waitUntil(static fn (): bool => $player->isPlaying(), 2.0), 'the companion must be observably alive first');
        $this->assertSame([], $codes, 'a running child owes no notice');

        $this->assertTrue($this->waitUntil(static fn (): bool => !$player->isPlaying(), 6.0), 'the short-lived companion must end on its own');
        $this->assertSame([7], $codes, 'the natural sighting must deliver the child code exactly once');

        // Repeated polls knock on the same death arm again; the notice stays spent.
        $player->isPlaying();
        $player->isPlaying();
        $player->position();
        $this->assertSame([7], $codes, 'once per spawn means once — polls after the sighting are silent');
        $this->assertSame(7, $player->exitCode(), 'the accessor still answers the final code');
    }

    public function testAParentStopNeverNotifies(): void
    {
        $codes = [];
        $player = $this->exitProber(['sleep', '30'], static function (int $code) use (&$codes): void {
            $codes[] = $code;
        });

        $player->start();
        $this->assertTrue($this->waitUntil(static fn (): bool => $player->isPlaying(), 2.0), 'the companion must be observably alive');

        $player->stop();
        $this->assertSame([], $codes, 'a parent-initiated close is NOT a natural exit — the seam stays silent');

        // The post-stop polls see no live handle at all — still nothing to report.
        $player->isPlaying();
        $player->isPlaying();
        $this->assertSame([], $codes, 'teardown-closed children never borrow the notice');
    }

    public function testAPlayerThatNeverStartedNeverNotifies(): void
    {
        $codes = [];
        $player = $this->exitProber(['sh', '-c', 'exit 2'], static function (int $code) use (&$codes): void {
            $codes[] = $code;
        });

        $this->assertFalse($player->isPlaying(), 'an unstarted player is simply not playing');
        $this->assertNull($player->exitCode());
        $this->assertSame([], $codes, 'no spawn, no child, no notice');
    }

    public function testARespawnReArmsTheNotice(): void
    {
        $codes = [];
        $player = $this->exitProber(['sh', '-c', 'sleep 0.2; exit 3'], static function (int $code) use (&$codes): void {
            $codes[] = $code;
        });

        $player->start();
        $this->assertTrue($this->waitUntil(static fn (): bool => !$player->isPlaying(), 6.0), 'gen one ends on its own');
        $this->assertSame([3], $codes);

        $player->argv = ['sh', '-c', 'sleep 0.2; exit 5'];
        $player->resume();
        $this->assertTrue($this->waitUntil(static fn (): bool => $player->isPlaying(), 2.0), 'gen two must spawn');
        $this->assertTrue($this->waitUntil(static fn (): bool => !$player->isPlaying(), 6.0), 'gen two ends on its own');
        $this->assertSame([3, 5], $codes, 'every real spawn earns its own notice — the start() reset is load-bearing');
    }

    public function testAThrowingNoticeCannotFireTwice(): void
    {
        $throws = 0;
        $player = $this->exitProber(['sh', '-c', 'sleep 0.3; exit 4'], static function (int $code): void {
            throw new \RuntimeException('notice consumer blew up (code ' . $code . ')');
        });

        $player->start();
        $this->assertTrue($this->waitUntil(static fn (): bool => $player->isPlaying(), 2.0), 'the companion must be observably alive');

        try {
            $this->waitUntil(static fn (): bool => !$player->isPlaying(), 6.0);
            $this->fail('the throwing notice must surface on the observing poll');
        } catch (\RuntimeException $e) {
            $throws++;
            $this->assertStringContainsString('code 4', $e->getMessage(), 'the child code rides the throwing delivery');
        }

        // The death arm is still reachable — every later poll would re-deliver
        // without the mark-before-invoke guard.
        $player->isPlaying();
        $player->isPlaying();
        $player->position();
        $this->assertSame(1, $throws, 'marking BEFORE invoking means one throw, ever');
    }

    public function testAnUnarmedPlayerExitsQuietly(): void
    {
        // Regression sanity: the seam is purely opt-in — omitting onExit must
        // leave the old lifecycle byte-for-byte in behavior.
        $player = $this->exitProber(['sh', '-c', 'sleep 0.2; exit 6'], null);

        $player->start();
        $this->assertTrue($this->waitUntil(static fn (): bool => $player->isPlaying(), 2.0), 'the companion must be observably alive');
        $this->assertTrue($this->waitUntil(static fn (): bool => !$player->isPlaying(), 6.0), 'the companion ends on its own');
        $this->assertSame(6, $player->exitCode(), 'the accessor path is untouched by the new seam');
    }
}
