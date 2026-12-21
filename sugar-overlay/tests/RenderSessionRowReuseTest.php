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
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\RenderSession;
use SugarCraft\Overlay\Veil;

/**
 * SO-28 (sugar-overlay-006): RenderSession::diff() short-circuits
 * byte-identical rows instead of re-tokenizing + per-cell comparing them.
 *
 * The law under test is byte preservation plus a CPU-visible discriminator:
 *
 *  - diff OUTPUT bytes are provably unchanged: scripted frame sequences
 *    (full, delta, delta and friends) golden-compare against the bytes the
 *    PRE-step implementation emitted, captured through the same public
 *    doors (tests/fixtures/step28-diff-session.golden);
 *  - on a WARM session a steady frame runs the row tokenizer ZERO times
 *    and walks zero clusters, and a partially changed frame is bounded by
 *    the changed rows only — a bounded ceiling assertion, never a
 *    wall-clock gate (TEST law: no flaky timing).
 *
 * Row reuse is sound because the row tokenizer (Veil::paintRow) is pure in
 * the row string — fresh SGR/link pens per row, no instance state — and
 * Cell is immutable, so the previous Buffer's cells for an unchanged row
 * ARE the current frame's cells, instance and all.
 */
final class RenderSessionRowReuseTest extends TestCase
{
    private const GOLDEN = __DIR__ . '/fixtures/step28-diff-session.golden';

    private const BG = "background line padding here\nbackground line padding here\nbackground line padding here\nbackground line padding here\nbackground line padding here\nbackground line padding here\nbackground line padding here\nbackground line padding here\nlast row";

    // ─── Golden: diff bytes unchanged across the row-reuse step ─────────────

    public function testScriptedSequencesGoldenCompareAgainstPreStepBytes(): void
    {
        $expected = \unserialize(\rtrim((string) \file_get_contents(self::GOLDEN)));
        $this->assertIsArray($expected, 'pre-step golden captured as a serialized map of sequences');

        $actual = $this->replaySequences();

        $this->assertSame(\array_keys($expected), \array_keys($actual), 'same sequences, same order');
        foreach ($expected as $name => $frames) {
            $this->assertCount(\count($frames), $actual[$name], $name . ': frame count');
            foreach ($frames as $i => $bytes) {
                $this->assertSame(
                    $bytes,
                    $actual[$name][$i],
                    \sprintf('%s[%d]: emitted bytes must be identical to the pre-step capture', $name, $i),
                );
            }
        }
    }

    /**
     * Replays every sequence the golden captured, through the same public
     * doors (Veil::composite plus one direct RenderSession driver). The
     * fixture strings here MUST stay byte-identical to the capture script;
     * drift reddens the golden test above, never silently.
     *
     * @return array<string, list<string>>
     */
    private function replaySequences(): array
    {
        $bg   = self::BG;
        $seqs = [];

        $veil = Veil::new();
        $seqs['seq3'][] = $veil->composite("┌────────┐\n│ hello  │\n└────────┘", $bg, Position::CENTER, Position::CENTER);
        $seqs['seq3'][] = $veil->composite("┌────────┐\n│ hallo  │\n└────────┘", $bg, Position::CENTER, Position::CENTER);
        $seqs['seq3'][] = $veil->composite("┌────────┐\n│ hallo  │\n└────────┘", $bg, Position::CENTER, Position::CENTER);

        $veil = Veil::new();
        $seqs['seqWide'][] = $veil->composite("日本語テスト\nコンポジット", $bg, Position::CENTER, Position::CENTER);
        $seqs['seqWide'][] = $veil->composite("日本語テスト\nコンポジッX", $bg, Position::CENTER, Position::CENTER);
        $seqs['seqWide'][] = $veil->composite("日本語テスト\nコンポジッX", $bg, Position::CENTER, Position::CENTER);

        $veil = Veil::new();
        $seqs['seqPartial'][] = $veil->composite("one\nrow\ntree", $bg, Position::TOP, Position::LEFT);
        $seqs['seqPartial'][] = $veil->composite("0ne\nrow\ntree", $bg, Position::TOP, Position::LEFT);
        $seqs['seqPartial'][] = $veil->composite("0ne\nrow\ntree", $bg, Position::TOP, Position::LEFT);
        $seqs['seqPartial'][] = $veil->composite("0ne\nr0w\ntree", $bg, Position::TOP, Position::LEFT);

        $veil = Veil::new();
        $seqs['seqStyle'][] = $veil->composite("\e[1mbold\e[0m plain\nsecond line here", $bg, Position::TOP, Position::LEFT);
        $seqs['seqStyle'][] = $veil->composite("\e[31mred\e[0m plain\nsecond line here", $bg, Position::TOP, Position::LEFT);
        $seqs['seqStyle'][] = $veil->composite("\e[31mred\e[0m plain\nsecond line here", $bg, Position::TOP, Position::LEFT);

        $veil = Veil::new()->withBackdrop(50);
        $seqs['seqBackdrop'][] = $veil->composite("X", $bg, Position::TOP, Position::LEFT);
        $seqs['seqBackdrop'][] = $veil->composite("X", $bg, Position::TOP, Position::LEFT);
        $seqs['seqBackdrop'][] = $veil->composite("Y", $bg, Position::TOP, Position::LEFT);

        $veil = Veil::new();
        $l1 = "\e]8;;https://example.com\e\\link\e]8;;\e\\ tail";
        $l2 = "\e]8;;https://example.com\e\\lnk\e]8;;\e\\ tail";
        $seqs['seqHyperlink'][] = $veil->composite($l1, $bg, Position::TOP, Position::LEFT);
        $seqs['seqHyperlink'][] = $veil->composite($l2, $bg, Position::TOP, Position::LEFT);
        $seqs['seqHyperlink'][] = $veil->composite($l2, $bg, Position::TOP, Position::LEFT);

        $session = new RenderSession();
        $probe   = Veil::new();
        $ref     = new ReflectionMethod(Veil::class, 'bufferFromOutput');
        $factory = fn (string $out, int $w, int $h): Buffer => $ref->invoke($probe, $out, $w, $h);
        // SO-29: a cold diff() answers ColdPrime and paints nothing, so the
        // driver primes explicitly — the three emissions are byte-identical
        // to what the pre-step string contract produced for this sequence.
        $seqs['seqSession'][] = $session->diff('first frame', 20, 1, $factory)->bytes;
        $session->rememberFull('first frame', 20, 1);
        $seqs['seqSession'][] = $session->diff('second frame', 20, 1, $factory)->bytes;
        $seqs['seqSession'][] = $session->diff('second frame', 20, 1, $factory)->bytes;

        return $seqs;
    }

    // ─── Instrumented discriminator: tokenizer work is changed-rows-only ────

    public function testWarmSteadyFrameRunsTheRowTokenizerZeroTimesAndWalksZeroClusters(): void
    {
        $session = new RenderSession();
        $counts  = ['rows' => 0, 'clusters' => 0];
        [$factory, $rowFactory] = $this->instrumentedFactories($counts);

        $frame = "alpha row one\nbeta row two\ngamma row three";

        // Cold prime (SO-29: answers ColdPrime, runs no factory, remembers
        // nothing), then the driver's explicit prime and the FIRST steady
        // frame, which lazily builds the previous Buffer from
        // previousOutput — that one whole-frame walk is the remembered-frame
        // bootstrap, not per-frame work. The discriminator measures what a
        // WARM steady frame adds.
        $this->assertSame(DiffOutcome::ColdPrime, $session->diff($frame, 16, 3, $factory, $rowFactory)->outcome, 'the cold prime runs no tokenizer at all');
        $this->assertSame(['rows' => 0, 'clusters' => 0, 'frames' => 0], $counts);
        $session->rememberFull($frame, 16, 3);
        $session->diff($frame, 16, 3, $factory, $rowFactory);
        $bootstrap = $counts;
        $this->assertGreaterThan(0, $bootstrap['clusters'], 'the bootstrap rebuild did walk the remembered frame');

        $session->diff($frame, 16, 3, $factory, $rowFactory);
        $session->diff($frame, 16, 3, $factory, $rowFactory);
        $this->assertSame($bootstrap['rows'], $counts['rows'], 'a warm steady frame must not tokenize a single row');
        $this->assertSame($bootstrap['clusters'], $counts['clusters'], 'a warm steady frame must not walk a single cluster (per-cluster substr/Width::of)');
    }

    public function testChangedFrameTokenizesOnlyTheChangedRowsWithinBoundedCeiling(): void
    {
        $session = new RenderSession();
        $counts  = ['rows' => 0, 'clusters' => 0];
        [$factory, $rowFactory] = $this->instrumentedFactories($counts);

        $a = "keep me\nchange one\nkeep three\nkeep four";
        $b = "keep me\nCHANGE one\nkeep three\nkeep FOUR";
        $c = "keep me\nCHANGE one\nkeep THREE\nkeep FOUR";

        // Warm the session: prime a, then the first delta (which bootstraps
        // the previous Buffer wholesale).
        $this->assertSame(DiffOutcome::ColdPrime, $session->diff($a, 16, 4, $factory, $rowFactory)->outcome);
        $this->assertSame($counts, ['rows' => 0, 'clusters' => 0, 'frames' => 0], 'the cold prime runs no tokenizer at all');
        $session->rememberFull($a, 16, 4);
        $session->diff($b, 16, 4, $factory, $rowFactory);
        $this->assertSame(2, $counts['rows'], 'the first delta tokenizes exactly the two changed rows');
        $warm = $counts;

        // One changed row against a warm session: the whole-frame factory
        // must not run at all, and the row tokenizer exactly once.
        $session->diff($c, 16, 4, $factory, $rowFactory);
        $this->assertSame($warm['frames'], $counts['frames'], 'the changed leg must not re-tokenize the whole frame');
        $this->assertSame($warm['rows'] + 1, $counts['rows'], 'exactly the one changed row gets re-tokenized');
        // Bounded ceiling, not wall clock: the walk is at most the clusters
        // of the changed row — never the whole 4-row frame.
        $this->assertLessThanOrEqual(
            \strlen('keep THREE'),
            $counts['clusters'] - $warm['clusters'],
            'per-cluster Width::of work stays in changed-rows-only order',
        );
        $this->assertGreaterThan(0, $counts['clusters'] - $warm['clusters'], 'the changed row really did walk its clusters');
    }

    public function testLegacyDriverWithoutRowFactoryStillShipsIdenticalBytes(): void
    {
        // A direct session driver that keeps passing only the whole-frame
        // factory sees the pre-step behavior byte for byte — the optional
        // seam is additive.
        $session = new RenderSession();
        $probe   = Veil::new();
        $ref     = new ReflectionMethod(Veil::class, 'bufferFromOutput');
        $factory = fn (string $out, int $w, int $h): Buffer => $ref->invoke($probe, $out, $w, $h);

        $a = "line one\nline two";
        $b = "line 1ne\nline two";

        $cold = $session->diff($a, 10, 2, $factory);
        $this->assertSame(DiffOutcome::ColdPrime, $cold->outcome, 'cold prime');
        $this->assertSame('', $cold->bytes);
        $session->rememberFull($a, 10, 2); // the typed contract: the driver primes explicitly
        $delta = $session->diff($b, 10, 2, $factory);
        $this->assertSame(DiffOutcome::Delta, $delta->outcome);
        $this->assertNotSame('', $delta->bytes);
        $steady = $session->diff($b, 10, 2, $factory);
        $this->assertSame(DiffOutcome::Delta, $steady->outcome);
        $this->assertSame('', $steady->bytes, 'steady legacy delta ships zero bytes (MM03)');
    }

    // ─── The reuse IS the previous instances, not a value lookalike ─────────

    public function testUnchangedRowsReuseThePreviousBufferCellInstances(): void
    {
        $session = new RenderSession();
        $probe   = Veil::new();
        $frameRef = new ReflectionMethod(Veil::class, 'bufferFromOutput');
        $paintRef = new ReflectionMethod(Veil::class, 'paintRow');
        $factory    = fn (string $out, int $w, int $h): Buffer => $frameRef->invoke($probe, $out, $w, $h);
        $rowFactory = fn (string $line, int $w): array => $paintRef->invoke($probe, $line, $w);

        $a  = "row zero\nrow one\nrow two";
        $b  = "row zero\nROW ONE\nrow two";
        $b2 = "row zero\nROW Two\nrow two";

        $session->diff($a, 12, 3, $factory, $rowFactory);   // cold prime (SO-29: ColdPrime, no state)
        $session->rememberFull($a, 12, 3);                  // explicit driver prime
        $session->diff($b, 12, 3, $factory, $rowFactory);   // warm: previousFrame = buf(b)
        $prev = $this->previousFrameOf($session);
        $this->assertInstanceOf(Buffer::class, $prev, 'the first delta left the frame remembered');

        $session->diff($b2, 12, 3, $factory, $rowFactory);  // one row changed
        $cur = $this->previousFrameOf($session);

        $this->assertNotSame($prev, $cur, 'a changed frame must produce a new Buffer');
        foreach ([0, 2] as $row) {
            for ($col = 0; $col < 12; $col++) {
                $this->assertSame(
                    $prev->cellAt($col, $row),
                    $cur->cellAt($col, $row),
                    \sprintf('unchanged row %d col %d must ride the SAME Cell instance (immutable VO reuse), not a lookalike', $row, $col),
                );
            }
        }
        // The changed row must NOT be the old instances — the pin above
        // cannot pass vacuously.
        $this->assertNotSame($prev->cellAt(0, 1), $cur->cellAt(0, 1), 'the changed row is rebuilt');
    }

    public function testWholeFrameFastPathReusesThePreviousBufferInstance(): void
    {
        $session = new RenderSession();
        $counts  = ['rows' => 0, 'clusters' => 0, 'frames' => 0];
        [$factory, $rowFactory] = $this->instrumentedFactories($counts);

        $frame = "same bytes\nagain and again";
        $session->diff($frame, 16, 2, $factory, $rowFactory); // cold prime (ColdPrime)
        $session->rememberFull($frame, 16, 2);                // explicit driver prime
        $session->diff($frame, 16, 2, $factory, $rowFactory); // first steady: bootstrap
        $first = $this->previousFrameOf($session);
        $this->assertInstanceOf(Buffer::class, $first);

        $session->diff($frame, 16, 2, $factory, $rowFactory); // warm steady
        $this->assertSame($first, $this->previousFrameOf($session), 'a byte-identical warm frame keeps the previous Buffer wholesale');
    }

    public function testDimensionMismatchStillThrowsTheBufferDiffError(): void
    {
        // The row-reuse fast paths must not swallow the contract a direct
        // driver used to get: diffing against a remembered frame of other
        // dimensions is an InvalidArgumentException from Buffer::diff.
        $session = new RenderSession();
        $probe   = Veil::new();
        $ref     = new ReflectionMethod(Veil::class, 'bufferFromOutput');
        $paint   = new ReflectionMethod(Veil::class, 'paintRow');
        $factory    = fn (string $out, int $w, int $h): Buffer => $ref->invoke($probe, $out, $w, $h);
        $rowFactory = fn (string $line, int $w): array => $paint->invoke($probe, $line, $w);

        $session->diff("ab\ncd", 2, 2, $factory, $rowFactory);      // cold prime (SO-29: ColdPrime)
        $session->rememberFull("ab\ncd", 2, 2);                     // explicit driver prime
        $session->diff("ab\nce", 2, 2, $factory, $rowFactory);      // delta builds a 2x2 previousFrame
        $this->expectException(\InvalidArgumentException::class);
        $session->diff("ab\ncd\ndd", 3, 3, $factory, $rowFactory);  // dims changed behind beginFullFrame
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
        $counts = ['rows' => 0, 'clusters' => 0, 'frames' => 0];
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

    private function previousFrameOf(RenderSession $session): ?Buffer
    {
        $prop = new ReflectionProperty(RenderSession::class, 'previousFrame');

        return $prop->getValue($session);
    }
}
