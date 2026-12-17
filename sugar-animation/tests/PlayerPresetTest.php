<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Frame;
use SugarCraft\Animation\Player;
use SugarCraft\Animation\Preset;
use SugarCraft\Animation\Renderer;
use SugarCraft\Animation\TickMsg;

/**
 * Construction-surface pins for sugar-animation-001/-015/-034/-046.
 *
 * Every pin here is base-red: at the parent the preset rode a free-form
 * string ('densiy' silently rendered solid), the six schedule seams were
 * publicly passable constructor parameters, `withPreset()` was private,
 * `TickMsg` was a zero-payload marker, and `Decoder::streamNeedsSnapshot`
 * sat public + `@internal`. The draft this finisher defends moves all of
 * that behind the Preset door, {@see Player::new()},
 * {@see Player::restoreForScheduleMemo()} and the private ctor — the pins
 * below are what keep it from drifting back.
 */
final class PlayerPresetTest extends TestCase
{
    /** The house fail-fast, quoted once so both preset doors pin the same voice. */
    private const HOUSE_MESSAGE = 'sugar-animation: unknown preset "densiy" (expected solid or density)';

    /** @return list<Frame> */
    private function frames(int $n, int $delayCs = 10): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = Frame::new([[$i, $i, $i]], $delayCs);
        }

        return $out;
    }

    public function testLoadedPresetIsThisCheckoutNotAPackagistCopy(): void
    {
        // Monorepo trap: a stale Packagist copy of sugar-animation would make
        // every door pin below green against bytes this lane never wrote.
        foreach ([Preset::class, Player::class] as $class) {
            $loaded = (new ReflectionClass($class))->getFileName();
            $this->assertNotFalse($loaded);
            $this->assertSame(
                realpath(\dirname(__DIR__) . '/src/' . substr($class, \strlen('SugarCraft\\Animation\\')) . '.php'),
                realpath((string) $loaded),
                $class . ' must load from this checkout',
            );
        }
    }

    public function testUnknownPresetThrowsTheHouseFailFastAtThePlayerDoor(): void
    {
        // sugar-animation-001(a): at the parent `preset: 'densiy'` constructed
        // happily and silently rendered solid — the pin is base-red there.
        try {
            Player::new($this->frames(2), preset: 'densiy');
            $this->fail('the Player preset door must refuse a typo at construction');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(self::HOUSE_MESSAGE, $e->getMessage());
        }
    }

    public function testUnknownPresetThrowsTheHouseFailFastAtTheRenderDoor(): void
    {
        // The same refusal at Renderer::render's coercion seam — the paint
        // path cannot be reached around the Player (at the parent this call
        // returned a solid render of a typo token, zero signal).
        try {
            Renderer::render($this->frames(1)[0], 'densiy');
            $this->fail('renderFrame must refuse an unknown preset token');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(self::HOUSE_MESSAGE, $e->getMessage());
        }
    }

    public function testPresetAcceptsBothSpellingsAtTheDoor(): void
    {
        // Boundary coercion: a Preset instance passes through untouched, a
        // valid string mints through the same door.
        $p = Player::new($this->frames(2), preset: Preset::new(Preset::DENSITY));
        $this->assertSame(Preset::DENSITY, $p->preset, 'the instance is stored by value');
        $q = $p->withPreset('solid');
        $this->assertSame(Preset::SOLID, $q->preset, 'the string spelling rides the same door');
        $inst = Preset::new(Preset::DENSITY);
        $this->assertSame($inst, Preset::normalize($inst), 'normalize is identity on an instance');
    }

    public function testWithPresetIsPublicAndFluent(): void
    {
        // sugar-animation-001(b): was private, reachable only through the
        // internal `d`-key toggle. At the parent this call is an Error.
        $this->assertTrue((new ReflectionMethod(Player::class, 'withPreset'))->isPublic());
        $p = Player::new($this->frames(2));
        $q = $p->withPreset(Preset::DENSITY);
        $this->assertNotSame($p, $q, 'fluent: a new instance, never $this');
        $this->assertSame(Preset::SOLID, $p->preset, 'the original is untouched');
        $this->assertSame(Preset::DENSITY, $q->preset);
    }

    public function testScheduleSeamsAreNoLongerPubliclyPassable(): void
    {
        // sugar-animation-015(d): the ctor is private — at the parent this
        // `now:` construction succeeded and the fake clock silently owned
        // the schedule.
        $this->assertTrue((new ReflectionClass(Player::class))->getConstructor()?->isPrivate(), 'the Player ctor left the public surface');
        $this->expectException(\Error::class);
        /** @phpstan-ignore-next-line intentionally unreachable: the point of the pin */
        new Player($this->frames(2), now: static fn (): float => 0.0);
    }

    public function testRestoreForScheduleMemoThreadsTheSeamClock(): void
    {
        // The seam still works — test doubles reach a whole fake clock
        // through restoreForScheduleMemo: the first tick anchors the epoch,
        // then the host advances the clock 0.2 s of virtual time, so the
        // second tick reads played = 0.3 >= 0.25 and quits with the shown
        // frame HELD at index 1. If the seam were not threaded the Player
        // would fall back to hrtime, where the real gap between two
        // synchronous ticks is ~1e-5 s: played stays just over 0.1 < 0.25,
        // the tick early-fires and index moves to 0 — the held-1 assertion
        // is what makes this pin discriminating. Base-red at the parent:
        // the method does not exist there.
        $clock = 500.0;
        $p = Player::restoreForScheduleMemo(
            Player::new($this->frames(2))->withMaxSeconds(0.25),
            now: static function () use (&$clock): float {
                return $clock;
            },
        );
        [$a, $cmdA] = $p->update(new TickMsg());
        $this->assertSame(1, $a->index, 'the first tick anchors the fake clock and lands frame 1');
        $this->assertNotNull($cmdA);
        $clock = 500.2;
        [$b, $cmdB] = $a->update(new TickMsg());
        $this->assertSame(1, $b->index, 'the advanced fake clock trips the bound — the frame is held, not early-fired to 0');
        $this->assertNotNull($cmdB, 'the bound fires the quit command');
    }

    public function testWatchIntervalCannotBypassValidationAtConstruction(): void
    {
        // sugar-animation-015(d): at the parent a negative `watchInterval:`
        // rode the ctor untouched — withWatch()'s validation was bypassable
        // by constructing around it. The door now refuses in the same voice.
        $this->expectException(InvalidArgumentException::class);
        Player::new($this->frames(1), watchInterval: -5.0);
    }

    public function testInjectedTickTimeDrivesTheSchedule(): void
    {
        // sugar-animation-015(f): a clock-driven host stamps the tick and the
        // stamp WINS over the Player's own clock (pinned at 500.0 through
        // the restore seam). Tick 1 anchors at 1000.0-0.1; tick 2 stamped
        // 0.3s later reads played = 0.4 >= 0.2 and quits with the index
        // held. An ignored stamp would early-fire to index 0 instead.
        // Base-red at the parent: TickMsg took no arguments.
        $p = Player::restoreForScheduleMemo(
            Player::new($this->frames(2))->withMaxSeconds(0.2),
            now: static fn (): float => 500.0,
        );
        [$a, $cmdA] = $p->update(new TickMsg(now: 1000.0));
        $this->assertSame(1, $a->index, 'the stamped first tick anchors on the stamp, not the fake clock');
        $this->assertNotNull($cmdA);
        [$b, ] = $a->update(new TickMsg(now: 1000.3));
        $this->assertSame(1, $b->index, 'the late stamp trips the duration bound with the shown frame held');
    }

    public function testUnstampedTickFallsBackToThePlayersOwnClock(): void
    {
        // The loop-armed default: a bare TickMsg() must keep working exactly
        // as before (armFromRel re-arms `new TickMsg()` with no arguments).
        $p = Player::new($this->frames(2));
        [$a, $cmd] = $p->update(new TickMsg());
        $this->assertSame(1, $a->index);
        $this->assertNotNull($cmd, 'the self-arming tick chain is untouched by the stamp');
    }

    public function testUnknownDepthTagRefusesAtThePickDoor(): void
    {
        // sugar-animation-001(c): the refusal still lands at the parent (the
        // check lived inside cascadePath), so a behavior pin cannot tell the
        // door from the deep walk. The source pin does: pick()'s body must
        // call requireDepthTag() BEFORE it touches cascadePath — an eager
        // door, not a discovery after the cascade is assembled.
        $pick = new ReflectionMethod(\SugarCraft\Animation\ArtLibrary::class, 'pick');
        $source = implode('', \array_slice(
            file($pick->getFileName()),
            $pick->getStartLine() - 1,
            $pick->getEndLine() - $pick->getStartLine() + 1,
        ));
        $doorPos  = \strpos($source, 'requireDepthTag');
        $cascPos  = \strpos($source, 'cascadePath');
        $this->assertNotFalse($doorPos, 'pick() must carry the eager depth-tag door');
        $this->assertNotFalse($cascPos);
        $this->assertLessThan($cascPos, $doorPos, 'the door runs before the cascade walk');

        // And the refusal itself, in the house voice, at the public entry.
        // The slug does not matter — the door must refuse before the index
        // walk is consulted at all.
        $empty = \sys_get_temp_dir() . '/artlib-door-' . \uniqid('t', true);
        \mkdir($empty, 0o700);
        try {
            \SugarCraft\Animation\ArtLibrary::fromDir($empty)->pick('x', 'bogus');
            $this->fail('pick() must refuse an unknown depth tag at the door');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("unknown depth tag 'bogus'", $e->getMessage());
        } finally {
            \rmdir($empty);
        }
    }

    public function testStreamNeedsSnapshotIsNotPubliclyReachable(): void
    {
        // sugar-animation-046(g): public + `@internal` was the seam-shape
        // smell; it is now private walk-internal and the budget pin drives
        // it through reflection (DecoderCapWiringTest).
        $method = new ReflectionMethod(Decoder::class, 'streamNeedsSnapshot');
        $this->assertTrue($method->isPrivate(), 'the pre-scan left the public surface');
        $this->assertFalse($method->isPublic());
    }
}
