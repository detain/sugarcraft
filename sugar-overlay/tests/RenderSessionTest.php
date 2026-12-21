<?php

declare(strict_types=1);

namespace SugarCraft\Overlay\Tests;

use SugarCraft\CellBuffer\Buffer;
use SugarCraft\Overlay\DiffOutcome;
use SugarCraft\Overlay\DiffResult;
use SugarCraft\Overlay\RenderSession;
use PHPUnit\Framework\TestCase;

final class RenderSessionTest extends TestCase
{
    // ─── isFullPending (pure probe) ─────────────────────────────────────────

    public function testIsFullPendingIsTrueOnAFreshSession(): void
    {
        $this->assertTrue((new RenderSession())->isFullPending(80, 24));
    }

    public function testIsFullPendingIsFalseAfterRememberAtSameDimensions(): void
    {
        $session = new RenderSession();
        $session->rememberFull('output', 80, 24);

        $this->assertFalse($session->isFullPending(80, 24));
    }

    public function testIsFullPendingIsTrueWhenDimensionsChange(): void
    {
        $session = new RenderSession();
        $session->rememberFull('output', 80, 24);

        $this->assertTrue($session->isFullPending(100, 24));
        $this->assertTrue($session->isFullPending(80, 40));
    }

    /**
     * The ordering trap sugar-overlay-018 names: the old consuming predicate
     * made a second probe answer differently because the first call burned
     * the one-shot grant. The pure probe must never change the answer.
     */
    public function testIsFullPendingProbingTwiceReturnsTheSameAnswer(): void
    {
        // Fresh session: probe, probe — still fresh afterwards.
        $session = new RenderSession();
        $this->assertTrue($session->isFullPending(80, 24));
        $this->assertTrue($session->isFullPending(80, 24));
        $this->assertTrue($session->beginFullFrame(80, 24), 'the gate still answers the fresh-session truth');

        // Primed session: probe, probe — the gate still takes the same answer.
        $session = new RenderSession();
        $session->rememberFull('output', 80, 24);
        $this->assertFalse($session->isFullPending(80, 24));
        $this->assertFalse($session->isFullPending(80, 24));
        $this->assertFalse($session->beginFullFrame(80, 24));

        // Grant-armed session: probe, probe — the grant survives both probes.
        $session = new RenderSession();
        $factory = $this->plainFactory();
        $session->rememberFull('frame1', 10, 2);
        $session->diff('frame2', 10, 2, $factory);
        $session->rememberFull('frame3', 10, 2);
        $this->assertTrue($session->isFullPending(10, 2));
        $this->assertTrue($session->isFullPending(10, 2));
        $this->assertTrue($session->beginFullFrame(10, 2), 'a probe did not burn the grant');
        $this->assertFalse($session->beginFullFrame(10, 2), 'the gate consumed it exactly once');
    }

    // ─── beginFullFrame (consuming gate) ────────────────────────────────────

    public function testBeginFullFrameOnFirstCall(): void
    {
        $this->assertTrue((new RenderSession())->beginFullFrame(80, 24));
    }

    public function testBeginFullFrameReturnsFalseWhenSameDimensions(): void
    {
        $session = new RenderSession();
        $session->rememberFull('output', 80, 24);

        $this->assertFalse($session->beginFullFrame(80, 24));
    }

    public function testBeginFullFrameReturnsTrueWhenWidthChanges(): void
    {
        $session = new RenderSession();
        $session->rememberFull('output', 80, 24);

        $this->assertTrue($session->beginFullFrame(100, 24));
    }

    public function testBeginFullFrameReturnsTrueWhenHeightChanges(): void
    {
        $session = new RenderSession();
        $session->rememberFull('output', 80, 24);

        $this->assertTrue($session->beginFullFrame(80, 40));
    }

    // ─── shouldEmitFull (deprecated consuming alias) ────────────────────────

    public function testShouldEmitFullEmitsADeprecationNotice(): void
    {
        $session = new RenderSession();
        $session->rememberFull('output', 80, 24);

        // Captured through a local error handler: the suite pins the notice
        // itself, not PHPUnit's version-dependent deprecation plumbing.
        $seen = null;
        set_error_handler(static function (int $errno, string $message) use (&$seen): bool {
            if ($errno !== E_USER_DEPRECATED) {
                return false;
            }
            $seen = $message;

            return true;
        });
        try {
            $answer = $session->shouldEmitFull(80, 24);
        } finally {
            restore_error_handler();
        }

        $this->assertFalse($answer, 'the alias keeps the gate\'s answer');
        $this->assertNotNull($seen, 'the alias must announce its deprecation');
        $this->assertStringContainsString('beginFullFrame', $seen);
        $this->assertStringContainsString('isFullPending', $seen);
    }

    public function testShouldEmitFullAliasStillConsumesTheGrant(): void
    {
        // The alias keeps the OLD law — consuming — so pre-SO-29 callers see
        // no behavior change; only the notice is new.
        $session = new RenderSession();
        $factory = $this->plainFactory();
        $session->rememberFull('frame1', 10, 2);
        $session->diff('frame2', 10, 2, $factory);
        $session->rememberFull('frame3', 10, 2);

        $this->assertTrue($session->shouldEmitFull(10, 2), 'armed: next same-size frame is full');
        $this->assertFalse($session->shouldEmitFull(10, 2), 'one-shot: the alias consumed the grant');
    }

    // ─── rememberFull ───────────────────────────────────────────────────────

    public function testRememberFullStoresState(): void
    {
        $session = new RenderSession();

        $session->rememberFull('frame1', 80, 24);

        $this->assertFalse($session->beginFullFrame(80, 24));
    }

    public function testRememberFullClearsPreviousFrame(): void
    {
        $session = new RenderSession();
        $factory = $this->plainFactory();

        // Trigger diff state (prime explicitly, then take a delta).
        $session->rememberFull('first', 80, 24);
        $session->diff('second', 80, 24, $factory);

        // rememberFull should clear the diff buffer
        $session->rememberFull('full', 80, 24);

        // Should emit full, not diff
        $this->assertTrue($session->beginFullFrame(80, 24));
    }

    public function testRememberFullAfterResize(): void
    {
        $session = new RenderSession();

        $session->rememberFull('output', 80, 24);
        $this->assertFalse($session->beginFullFrame(80, 24));

        $session->rememberFull('output', 100, 40);
        $this->assertFalse($session->beginFullFrame(100, 40));
    }

    // ─── diff (typed contract, sugar-overlay-018) ───────────────────────────

    public function testDiffOnFirstCallAnswersColdPrime(): void
    {
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $result = $session->diff('frame1', 80, 24, $factory);

        $this->assertInstanceOf(DiffResult::class, $result);
        $this->assertSame(DiffOutcome::ColdPrime, $result->outcome);
        $this->assertSame('', $result->bytes);
    }

    /**
     * The acceptance pin: a fresh session's diff() answers ColdPrime without
     * mutating priming state — the session is still fresh afterwards, so the
     * answer is idempotent and the gate still owes a full frame.
     */
    public function testColdPrimeDoesNotMutatePrimingState(): void
    {
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $this->assertSame(DiffOutcome::ColdPrime, $session->diff('cold-frame', 10, 2, $factory)->outcome);

        // Nothing remembered: the frame the call was given was NOT primed.
        $this->assertNull($session->lastFullFrame());
        // Still fresh: the pure probe and the gate both keep the fresh answer.
        $this->assertTrue($session->isFullPending(10, 2));
        // Idempotent: a second cold call answers ColdPrime again.
        $this->assertSame(DiffOutcome::ColdPrime, $session->diff('cold-frame', 10, 2, $factory)->outcome);
        $this->assertNull($session->lastFullFrame());
        // The grant machinery stayed untouched too: priming now arms nothing.
        $this->assertTrue($session->beginFullFrame(10, 2));
        $session->rememberFull('cold-frame', 10, 2);
        $this->assertFalse($session->isFullPending(10, 2));
    }

    public function testDiffReturnsTypedDelta(): void
    {
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $session->rememberFull('frame1', 80, 24);
        $result = $session->diff('frame2', 80, 24, $factory);

        $this->assertSame(DiffOutcome::Delta, $result->outcome);
        $this->assertNotSame('', $result->bytes, 'a changed frame must return a non-empty delta');
    }

    public function testDiffRemembersTheFrameBehindTheDelta(): void
    {
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $session->rememberFull('frame1', 80, 24);
        $session->diff('frame2', 80, 24, $factory);

        // The gate answer after a delta at the same dimensions is "not full"
        // — the delta path left the session primed for more deltas.
        $this->assertFalse($session->beginFullFrame(80, 24));
    }

    public function testDiffHonoursAnArmedGrantWithTheFullCase(): void
    {
        // A direct driver that interleaves rememberFull() and skips
        // beginFullFrame() still gets the grant's law: the whole frame,
        // remembered, typed as Full — never a delta into a cleared screen.
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $session->rememberFull('frame1', 10, 2);
        $session->diff('frame2', 10, 2, $factory);
        $session->rememberFull('frame3', 10, 2);

        $result = $session->diff('frame4', 10, 2, $factory);

        $this->assertSame(DiffOutcome::Full, $result->outcome);
        $this->assertSame('frame4', $result->bytes, 'the Full case carries the whole frame');
        $this->assertSame('frame4', $session->lastFullFrame(), 'the frame was remembered');
        $this->assertFalse($session->isFullPending(10, 2), 'the grant was consumed by the Full answer');
    }

    public function testFullCaseReprimesAtChangedDimensions(): void
    {
        // The grant-armed path also covers a dimension change: the old bytes
        // are never reinterpreted at the new shape (the lazy rebuild below
        // the grant check would otherwise do exactly that).
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $session->rememberFull('frame1', 10, 2);
        $session->diff('frame2', 10, 2, $factory);
        $session->rememberFull('frame3', 10, 2);

        $result = $session->diff("wide\nnew\nframe", 20, 3, $factory);

        $this->assertSame(DiffOutcome::Full, $result->outcome);
        $this->assertFalse($session->isFullPending(20, 3), 'remembered at the new dimensions');
    }

    // ─── reset ──────────────────────────────────────────────────────────────

    public function testResetClearsAllState(): void
    {
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $session->rememberFull('output', 80, 24);
        $session->diff('change', 80, 24, $factory);

        $session->reset();

        $this->assertTrue($session->beginFullFrame(80, 24));
        $this->assertTrue($session->beginFullFrame(100, 40));
    }

    public function testResetAfterRememberFull(): void
    {
        $session = new RenderSession();

        $session->rememberFull('frame1', 80, 24);
        $session->reset();

        $this->assertTrue($session->beginFullFrame(80, 24));
    }

    // ─── Constructor ────────────────────────────────────────────────────────

    public function testNewSessionHasNoPreviousOutput(): void
    {
        $this->assertTrue((new RenderSession())->beginFullFrame(80, 24));
    }

    // ─── justClearedFrame one-shot grant ────────────────────────────────────

    public function testRememberFullAfterDiffAtSameDimensionsForcesOneFullFrame(): void
    {
        // Veil::composite() never arms this grant (it only reaches
        // rememberFull() after beginFullFrame() said true, which already
        // cleared diffWasCalled), so drive the session directly.
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $session->rememberFull('frame1', 10, 2);
        $session->diff('frame2', 10, 2, $factory);
        $session->rememberFull('frame3', 10, 2);

        $this->assertTrue($session->beginFullFrame(10, 2), 'armed: next same-size frame is full');
        $this->assertFalse($session->beginFullFrame(10, 2), 'one-shot: the grant is consumed');
    }

    public function testRememberFullAtNewDimensionsDoesNotArmTheGrant(): void
    {
        // The arming check must compare against the PREVIOUS dimensions; it
        // used to compare after overwriting them, so it was always true and a
        // resize-time rememberFull() forced a redundant second full frame.
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $session->rememberFull('frame1', 10, 2);
        $session->diff('frame2', 10, 2, $factory);
        $session->rememberFull('resized', 20, 4);

        $this->assertFalse($session->beginFullFrame(20, 4));
    }

    public function testRememberFullWithoutPriorDiffDoesNotArmTheGrant(): void
    {
        $session = new RenderSession();
        $session->rememberFull('frame1', 10, 2);
        $session->rememberFull('frame2', 10, 2);

        $this->assertFalse($session->beginFullFrame(10, 2));
    }

    public function testResetDisarmsThePendingGrant(): void
    {
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $session->rememberFull('frame1', 10, 2);
        $session->diff('frame2', 10, 2, $factory);
        $session->rememberFull('frame3', 10, 2);
        $session->reset();
        $session->rememberFull('frame4', 10, 2);

        $this->assertFalse($session->beginFullFrame(10, 2));
    }

    // ─── lastFullFrame (M5, lib-fixes-1103) ─────────────────────────────────

    public function testLastFullFrameIsNullOnAColdSession(): void
    {
        $this->assertNull((new RenderSession())->lastFullFrame());
    }

    public function testRememberFullRecordsTheFullFrame(): void
    {
        $session = new RenderSession();
        $session->rememberFull('the-frame', 80, 24);
        $this->assertSame('the-frame', $session->lastFullFrame());
    }

    public function testDiffKeepsTheFullFrameBehindTheDelta(): void
    {
        $session = new RenderSession();
        $factory = $this->plainFactory();
        $session->rememberFull('first', 10, 2);

        $result = $session->diff('second', 10, 2, $factory);

        $this->assertSame(DiffOutcome::Delta, $result->outcome);
        $this->assertNotSame('', $result->bytes, 'changed frames must return a non-empty delta');
        $this->assertSame('second', $session->lastFullFrame(), 'lastFullFrame() names the FULL frame the delta was derived from, even when the delta textually coincides with it');
    }

    public function testSecondColdDeltaErasesCellsTheFirstFramePainted(): void
    {
        // SO-01 (sugar-overlay-001) under the typed contract (SO-29): the
        // driver primes explicitly, so frame one is a remembered REALITY, and
        // the frame-2 delta must carry the erase — cells frame 1 painted and
        // frame 2 left blank diff blank over them, never ghost.
        $session = new RenderSession();
        $factory = $this->plainFactory();

        $session->rememberFull('A', 10, 2);
        $delta = $session->diff('', 10, 2, $factory);

        $this->assertSame(DiffOutcome::Delta, $delta->outcome);
        $this->assertNotSame('', $delta->bytes, 'frame 1 must be rebuilt from previousOutput so its painted cell is erased, not ghosted');
        $this->assertStringContainsString(' ', $delta->bytes, 'the erase is a blank written over the ghosted cell');
        $this->assertSame('', $session->diff('', 10, 2, $factory)->bytes, 'two genuinely blank frames ship zero bytes (sugar-cellbuffer DiffEncoder MM03: the empty op list encodes to \'\'; the home-CUP anchor rides non-empty streams only)');
    }

    public function testResetClearsTheFullFrame(): void
    {
        $session = new RenderSession();
        $session->rememberFull('x', 80, 24);
        $session->reset();
        $this->assertNull($session->lastFullFrame());
    }

    /**
     * @return callable(string,int,int): Buffer
     */
    private function plainFactory(): callable
    {
        return static fn (string $out, int $w, int $h): Buffer => Buffer::fromString($out, $w, $h);
    }
}
