<?php

declare(strict_types=1);

namespace SugarCraft\Overlay\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\Core\Util\Width;
use SugarCraft\Overlay\Cluster;
use SugarCraft\Overlay\DiffOutcome;
use SugarCraft\Overlay\OverlayDriver;
use SugarCraft\Overlay\RenderSession;
use SugarCraft\Overlay\SegmentMemo;
use SugarCraft\Overlay\Veil;

/**
 * SO-30 (sugar-overlay-005): the session-owning resident driver.
 *
 * The finding is that sugar-overlay's whole retention story — the SegmentMemo
 * tokenize memo and the RenderSession row-reuse of sugar-overlay-006 — is
 * worthless to a host that throws the veil away each frame, yet nothing made
 * "hold one veil" the easy shape. OverlayDriver is that shape: one Veil, and
 * through it one RenderSession + one SegmentMemo, kept across paints.
 *
 * These pins prove the ECONOMICS in a test, not prose:
 *
 *  - two sequential renders of the SAME content on one driver hit the memo
 *    path: the SegmentMemo re-segments the backdrop/foreground ZERO further
 *    times (a fresh veil per render would re-walk each — "a new instance
 *    re-tokenizes the world");
 *  - the SO-28 instrumented tokenization counter (per-cluster substr +
 *    Width::of, charged against the real Veil::bufferFromOutput/paintRow
 *    seams) stays at ZERO re-walks across the warm steady legs driven on the
 *    one session the driver owns;
 *  - resize() forces the next render() out full again, and
 *    lastScannableFrame() hands back the FULL frame (the one a scanner can
 *    read), never the empty delta render() returned.
 */
final class OverlayDriverTest extends TestCase
{
    private const BG = "background line padding here\nbackground line padding here\nbackground line padding here";

    private const FG = '[dialog]';

    public function testRenderEmitsFullThenEmptyDeltaForIdenticalContent(): void
    {
        $driver = OverlayDriver::new(Veil::new()->withBackdrop(50));

        $full  = $driver->render(self::FG, self::BG);
        $delta = $driver->render(self::FG, self::BG);

        $this->assertNotSame('', $full, 'the first render ships the whole frame');
        $this->assertSame('', $delta, 'an unchanged re-composite on one driver ships zero bytes (the MM03 empty op list)');
    }

    public function testTwoSequentialRendersOfSameContentHitTheMemoPath(): void
    {
        $driver = OverlayDriver::new(Veil::new()->withBackdrop(50));

        $driver->render(self::FG, self::BG);
        $driver->render(self::FG, self::BG);

        $memo = self::memoOf($driver->veil());
        // The retention the finding is about: the backdrop and the dialog were
        // segmented ONCE and reused on the second paint — the memo path, not a
        // fresh walk. Two renders, one memo hit each.
        $this->assertSame(1, $memo->misses('background'), 'the second render must NOT re-segment the backdrop');
        $this->assertSame(1, $memo->misses('foreground'), 'the second render must NOT re-segment the foreground');
    }

    public function testAFreshVeilPerRenderReTokenizesTheWorld(): void
    {
        // The contrast that gives the memo-path pin its meaning: mint a new
        // veil each paint (the demo habit) and every paint re-walks the same
        // backdrop — the world re-tokenized per instance.
        $first  = Veil::new()->withBackdrop(50);
        $second = Veil::new()->withBackdrop(50);

        $first->place(self::FG, self::BG);
        $second->place(self::FG, self::BG);

        $this->assertSame(1, self::memoOf($first)->misses('background'));
        $this->assertSame(1, self::memoOf($second)->misses('background'), 'a new instance carries a new memo and re-walks the backdrop');
    }

    public function testTheDriverSessionRewalksZeroRowsOnASteadyFrame(): void
    {
        // The SO-28 instrumented tokenization counter, run on the ONE session
        // the driver owns: after the remembered-frame bootstrap, a warm steady
        // frame adds zero rows and zero cluster walks.
        $session = self::sessionOf(OverlayDriver::new()->veil());

        $counts  = ['rows' => 0, 'clusters' => 0, 'frames' => 0];
        [$factory, $rowFactory] = $this->instrumentedFactories($counts);

        $frame = "alpha row one\nbeta row two\ngamma row three";

        // Cold prime: answers ColdPrime, runs no tokenizer, remembers nothing.
        $this->assertSame(DiffOutcome::ColdPrime, $session->diff($frame, 16, 3, $factory, $rowFactory)->outcome);
        $this->assertSame(['rows' => 0, 'clusters' => 0, 'frames' => 0], $counts, 'the cold prime re-walks nothing');

        // Prime the baseline, then the first delta bootstraps the previous
        // Buffer wholesale — that one walk is the remembered-frame bootstrap,
        // not per-frame work.
        $session->rememberFull($frame, 16, 3);
        $session->diff($frame, 16, 3, $factory, $rowFactory);
        $bootstrap = $counts;
        $this->assertGreaterThan(0, $bootstrap['clusters'], 'the bootstrap rebuild did walk the remembered frame');

        // Two more warm steady frames on the SAME driver session: zero re-walks.
        $session->diff($frame, 16, 3, $factory, $rowFactory);
        $session->diff($frame, 16, 3, $factory, $rowFactory);

        $this->assertSame($bootstrap['rows'], $counts['rows'], 'a warm steady frame on the held session must not tokenize a single row');
        $this->assertSame($bootstrap['clusters'], $counts['clusters'], 'a warm steady frame on the held session must not walk a single cluster');
    }

    public function testResizeForcesTheNextRenderOutFullAgain(): void
    {
        $driver = OverlayDriver::new(Veil::new()->withBackdrop(50));

        $full  = $driver->render(self::FG, self::BG);
        $delta = $driver->render(self::FG, self::BG);
        $this->assertSame('', $delta, 'warm: identical content is a delta');

        $driver->resize();
        $afterResize = $driver->render(self::FG, self::BG);

        $this->assertSame($full, $afterResize, 'after resize the next render resynchronises with the same full frame');
    }

    public function testLastScannableFrameIsTheFullFrameNotTheDelta(): void
    {
        $driver = OverlayDriver::new(Veil::new()->withBackdrop(50));

        $full  = $driver->render(self::FG, self::BG);
        $delta = $driver->render(self::FG, self::BG);

        $scannable = $driver->lastScannableFrame();
        $this->assertSame($full, $scannable, 'the scannable frame is the remembered FULL frame');
        $this->assertNotSame($delta, $scannable, 'it is never the empty delta render() just returned');
        $this->assertStringContainsString(self::FG, (string) $scannable, 'the full frame carries the painted content a scanner reads');
    }

    public function testLastScannableFrameCarriesZoneMarkersTheDeltaDoesNot(): void
    {
        // The concrete reason the door exists: mark() envelopes live only in
        // the full frame, so hit-testing on the diffing path scans THIS.
        $veil   = Veil::new()->withClickOutsideDismiss();
        $driver = OverlayDriver::new($veil);

        $marked = $veil->mark('ok', '[ok]');
        $driver->render($marked, self::BG);
        $driver->render($marked, self::BG); // second paint -> delta, no envelopes

        $scanned = $driver->veil()->scan((string) $driver->lastScannableFrame());
        $this->assertNotNull($scanned->lastZoneRect('ok'), 'the full frame the driver hands back registers the zone');
    }

    public function testNewCarriesTheGivenVeilAndDefaultsToAFreshOne(): void
    {
        $given  = Veil::new()->withZIndex(7);
        $driver = OverlayDriver::new($given);
        $this->assertSame($given, $driver->veil(), 'the driver paints through the veil it was handed');

        $this->assertSame(0, OverlayDriver::new()->veil()->zIndex(), 'no veil given = a default Veil::new()');
    }

    public function testAppearanceCloneOffTheDriverVeilSharesTheSession(): void
    {
        // The docblock promise: a with*() clone keeps the retention, so an
        // appearance change mid-flight does not re-tokenize the world.
        $driver = OverlayDriver::new(Veil::new()->withBackdrop(10));
        $clone  = $driver->veil()->withBackdrop(90);

        $this->assertSame(
            self::sessionOf($driver->veil()),
            self::sessionOf($clone),
            'a derived veil rides the SAME RenderSession the driver owns',
        );
        $this->assertSame(
            self::memoOf($driver->veil()),
            self::memoOf($clone),
            'and the SAME SegmentMemo',
        );
    }

    // ─── helpers (mirror the SO-28 instrumented discriminator) ───────────────

    private static function memoOf(Veil $veil): SegmentMemo
    {
        $memo = (new ReflectionProperty(Veil::class, 'segments'))->getValue($veil);
        self::assertInstanceOf(SegmentMemo::class, $memo);

        return $memo;
    }

    private static function sessionOf(Veil $veil): RenderSession
    {
        $session = (new ReflectionProperty(Veil::class, 'session'))->getValue($veil);
        self::assertInstanceOf(RenderSession::class, $session);

        return $session;
    }

    /**
     * Whole-frame and row factories that charge their tokenizer cost: one
     * cluster walk (Cluster::next substr + Width::of per cluster) per row
     * tokenized. The cells still come from the REAL Veil seams — the walk
     * measures, it does not paint.
     *
     * @param array{rows:int,clusters:int,frames:int} $counts
     * @return array{0: callable, 1: callable}
     */
    private function instrumentedFactories(array &$counts): array
    {
        $counts   = ['rows' => 0, 'clusters' => 0, 'frames' => 0];
        $probe    = Veil::new();
        $frameRef = new ReflectionMethod(Veil::class, 'bufferFromOutput');
        $paintRef = new ReflectionMethod(Veil::class, 'paintRow');

        $factory = function (string $out, int $w, int $h) use ($probe, $frameRef, &$counts): Buffer {
            $counts['frames']++;
            foreach (\explode("\n", $out) as $line) {
                $this->countClusters($line, $counts);
            }

            return $frameRef->invoke($probe, $out, $w, $h);
        };

        $rowFactory = function (string $line, int $w) use ($probe, $paintRef, &$counts): array {
            $this->countClusters($line, $counts);
            $counts['rows']++;

            return $paintRef->invoke($probe, $line, $w);
        };

        return [$factory, $rowFactory];
    }

    /**
     * @param array{rows:int,clusters:int,frames:int} $counts
     */
    private function countClusters(string $line, array &$counts): void
    {
        $pos = 0;
        $len = \strlen($line);
        while ($pos < $len) {
            $cluster = Cluster::next($line, $pos);
            Width::of($cluster);
            $counts['clusters']++;
            $pos += \max(1, \strlen($cluster));
        }
    }
}
