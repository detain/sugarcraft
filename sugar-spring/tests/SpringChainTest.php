<?php

declare(strict_types=1);

namespace SugarCraft\Spring\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Spring\ChainStage;
use SugarCraft\Spring\Spring;
use SugarCraft\Spring\SpringChain;

/**
 * Review-1102 M-D: tick() now returns the advanced chain directly
 * (`tick(): self`), not a 3-tuple whose element 0 was computed from the
 * PRE-update stages — the stale tuple let a renderer paint yesterday's
 * frame, and dropping its third element silently looped forever. Freshness
 * is pinned explicitly below: positions read off the RESULT of a tick must
 * have moved within that same call.
 */
final class SpringChainTest extends TestCase
{
    public function testEmptyChainIsComplete(): void
    {
        $chain = SpringChain::new([]);
        $this->assertTrue($chain->isComplete());
        $this->assertEquals([], $chain->currentPositions());
    }

    public function testSingleStageCompletesWhenSettled(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $chain = SpringChain::new([[$spring, 0.0, 0.0, 100.0]]);

        $this->assertFalse($chain->isComplete());
        $this->assertEquals(0, $chain->activeStage());

        // Advance until settled (immutable - each tick returns the new chain)
        for ($i = 0; $i < 600; $i++) {
            $chain = $chain->tick();
            if ($chain->isComplete()) {
                break;
            }
        }

        $this->assertTrue($chain->isComplete());
        $positions = $chain->currentPositions();
        $this->assertEqualsWithDelta(100.0, $positions[0], 0.01);
    }

    public function testSecondStageStartsAfterFirstSettles(): void
    {
        $spring1 = new Spring(1.0 / 60.0, 6.0, 1.0);
        $spring2 = new Spring(1.0 / 60.0, 6.0, 1.0);

        $chain = SpringChain::new([
            [$spring1, 0.0, 0.0, 100.0],
            [$spring2, 0.0, 0.0, 50.0],
        ]);

        // First stage is active
        $this->assertEquals(0, $chain->activeStage());

        // Advance first stage until settled (immutable - each tick returns the new chain)
        for ($i = 0; $i < 600; $i++) {
            $chain = $chain->tick();
            if ($chain->activeStage() > 0) {
                break;
            }
        }

        // Second stage should now be active
        $this->assertEquals(1, $chain->activeStage());

        // First stage position should be preserved at target
        $positions = $chain->currentPositions();
        $this->assertEqualsWithDelta(100.0, $positions[0], 0.01);
    }

    public function testChainCompletesAllStages(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);

        $chain = SpringChain::new([
            [$spring, 0.0, 0.0, 100.0],
            [$spring, 0.0, 0.0, 50.0],
            [$spring, 0.0, 0.0, 75.0],
        ]);

        for ($i = 0; $i < 2000 && !$chain->isComplete(); $i++) {
            $chain = $chain->tick();
        }

        $this->assertTrue($chain->isComplete());
        $finalPositions = $chain->currentPositions();
        $this->assertEqualsWithDelta(100.0, $finalPositions[0], 0.01);
        $this->assertEqualsWithDelta(50.0, $finalPositions[1], 0.01);
        $this->assertEqualsWithDelta(75.0, $finalPositions[2], 0.01);
    }

    public function testWithStageAddsNewStage(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $chain = SpringChain::new([
            [$spring, 0.0, 0.0, 100.0],
        ])->withStage($spring, 0.0, 0.0, 50.0);

        $this->assertCount(2, $chain->currentPositions());
    }

    /**
     * SPR-15 (finding 059, shipped ruling: DOCUMENT + PIN, not change):
     * withStage() is building-time sugar — its return carries no
     * activeIndex, so appending to an ALREADY-TICKED chain deliberately
     * rewinds the run to stage 0. The docblock has always said so; this
     * pins the words against the behaviour so a silent "preserve the
     * index" drift (or any refactor of the rebuild) is a disclosed
     * contract change. The rewound chain must still COMPLETE — settled
     * stages hand off again on their own tick, so the restart re-runs
     * cheaply rather than hanging — and live joins/retargets mid-flight
     * remain SpringCollection's job.
     */
    public function testWithStageOnATickedChainDeliberatelyRewindsToStageZero(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        // A chain handally parked at stage 1 with stage 0 already settled —
        // the exact "mid-run" state an append is being tested against.
        $running = new SpringChain(
            [
                [$spring, 100.0, 0.0, 100.0], // settled stage
                [$spring, 0.0, 0.0, 50.0],    // active stage
            ],
            1,
        );

        $extended = $running->withStage($spring, 0.0, 0.0, 25.0);

        $this->assertCount(3, $extended->currentPositions(), 'the append must add the stage');
        $this->assertSame(0, $extended->activeStage(), 'appending to a ticked chain rewinds to stage 0 (documented building-time-only contract)');
        $this->assertSame(1, $running->activeStage(), 'the original chain is untouched (copy-on-write)');

        $ticks = 0;
        while (!$extended->isComplete() && $ticks < 2000) {
            $extended = $extended->tick();
            $ticks++;
        }
        $this->assertTrue($extended->isComplete(), 'a rewound chain still completes — settled stages re-hand-off, not re-animate');
        $this->assertLessThan(400, $ticks, 'the settled stage re-hand-offs on its own tick, it does NOT re-animate (a measured fresh three-stage run of these same springs costs 487 ticks)');
    }

    /**
     * SPR-15 (finding 060): SpringChain::SETTLING_THRESHOLD used to be a
     * consultable constant with NO observable consequence anywhere in the
     * suite. This drives a real three-stage chain to completion and checks
     * the contract the README quotes: every stage lands within the 5e-4
     * hand-off tolerance of its target — "visibly done", not exact. Tighten
     * the constant without telling anyone and this test reddens on a real
     * frame, not on an assertSame of a number to itself.
     */
    public function testThreeStageDriveLandsEveryStageWithinHandoffTolerance(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $targets = [100.0, 50.0, 25.0];
        $chain = SpringChain::new([
            [$spring, 0.0, 0.0, $targets[0]],
            [$spring, 0.0, 0.0, $targets[1]],
            [$spring, 0.0, 0.0, $targets[2]],
        ]);

        // Observable consequence of WHICH band is in force (finding 060,
        // second leg): the hand-off boundaries of the candidate thresholds
        // are measured — the chain's 5e-4 band hands stage 0 off at tick
        // 170, a looser 1e-3 would already be at stage 1 by tick 162, and a
        // stale lone-spring 1e-4 would wait until 187. Two boundary frames
        // pin the constant to its observable behaviour: at tick 165 the run
        // must still be in stage 0 (looser bands are red), and at tick 178
        // it must be in stage 1 with stage 1 still far from any settle band
        // (tighter bands are red).
        $probe = $chain;
        for ($i = 0; $i < 165; $i++) {
            $probe = $probe->tick();
        }
        $this->assertSame(0, $probe->activeStage(), 'tick 165: the 5e-4 hand-off has not fired yet (a 1e-3 band would have fired at 162)');

        for ($i = 165; $i < 178; $i++) {
            $probe = $probe->tick();
        }
        $this->assertSame(1, $probe->activeStage(), 'tick 178: the 5e-4 hand-off has fired (a stale 1e-4 band would not fire until 187)');
        $this->assertGreaterThan(
            1.0,
            abs($probe->currentPositions()[1] - $targets[1]),
            'stage 1 is only just starting — nowhere near any settle band',
        );

        $ticks = 0;
        while (!$chain->isComplete() && $ticks < 6000) {
            $chain = $chain->tick();
            $ticks++;
        }

        $this->assertTrue($chain->isComplete(), 'a plain three-stage chain must complete within the tick bound');
        $positions = $chain->currentPositions();
        $this->assertCount(3, $positions);
        foreach ($targets as $index => $target) {
            $this->assertLessThan(
                SpringChain::SETTLING_THRESHOLD,
                abs($positions[$index] - $target),
                "stage {$index} must land inside the documented 5e-4 hand-off band (got {$positions[$index]} vs {$target})",
            );
        }
    }

    /**
     * M-D discriminator: a single tick must move the ACTIVE stage's position
     * within the same call — a renderer reading currentPositions() off the
     * returned chain sees this frame, not yesterday's. (The old tuple's
     * element 0 was computed before the update ran.)
     */
    public function testTickPositionsAreFreshNotOneFrameStale(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $chain = SpringChain::new([[$spring, 0.0, 0.0, 100.0]]);

        $this->assertSame([0.0], $chain->currentPositions());

        $advanced = $chain->tick();

        $this->assertNotSame($chain, $advanced, 'tick must be copy-on-write');
        $positions = $advanced->currentPositions();
        $this->assertGreaterThan(
            0.0,
            $positions[0],
            'the frame a tick returns must already contain the advanced position (no one-frame staleness)',
        );
        // And the pre-tick chain is untouched (immutability).
        $this->assertSame([0.0], $chain->currentPositions());
    }

    public function testTickIsCopyOnWriteAndReturnsChain(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $chain = SpringChain::new([[$spring, 0.0, 0.0, 100.0]]);

        $newChain = $chain->tick();

        $this->assertInstanceOf(SpringChain::class, $newChain);
        $this->assertFalse($newChain->isComplete());
    }

    /**
     * SPR-14 (finding 010): tick()'s rebuild must ride the private parsed
     * door — the constructor's arity/instanceof/coercion sweep belongs at
     * the boundary, not once per stage per frame. Source-level pin: a
     * future "simplify" back to `new self(...)` inside tick() reddens here
     * even though every behavioural test stays green.
     */
    public function testTickRebuildsThroughTheParsedDoorNotTheConstructorSweep(): void
    {
        $tick = new \ReflectionMethod(SpringChain::class, 'tick');
        $lines = array_slice(
            file($tick->getFileName()),
            $tick->getStartLine() - 1,
            $tick->getEndLine() - $tick->getStartLine() + 1,
        );
        $body = implode('', $lines);

        $this->assertStringNotContainsString('new self(', $body);
        $this->assertStringNotContainsString('new SpringChain(', $body);
        $this->assertStringContainsString('self::fromParsed(', $body);
    }

    /**
     * SP-06 (carrier-convention alignment): withStage() is a with*() and must
     * return a NEW instance through the private parsed door — the appended
     * tuple is already the parsed shape (the signature enforces Spring/float
     * under strict_types), so re-entering the validating constructor would
     * re-sweep bytes the call itself just produced. Source-level pin, the
     * same shape as the tick() door test above: a future "simplify" back to
     * `new self(...)` inside withStage() reddens here even though every
     * behavioural test stays green.
     */
    public function testWithStageRoutesThroughTheParsedDoor(): void
    {
        $withStage = new \ReflectionMethod(SpringChain::class, 'withStage');
        $lines = array_slice(
            file($withStage->getFileName()),
            $withStage->getStartLine() - 1,
            $withStage->getEndLine() - $withStage->getStartLine() + 1,
        );
        $body = implode('', $lines);

        $this->assertStringNotContainsString('new self(', $body);
        $this->assertStringNotContainsString('new SpringChain(', $body);
        $this->assertStringContainsString('self::fromParsed(', $body);
    }

    /**
     * Copy-on-write parity: a single tick must advance ONLY the active stage
     * and leave every later stage at its initial position. This is what the
     * clone-once refactor (replace one index instead of rebuilding the array)
     * must preserve.
     */
    public function testTickAdvancesOnlyActiveStage(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $chain = SpringChain::new([
            [$spring, 0.0, 0.0, 100.0],
            [$spring, 0.0, 0.0, 50.0],
        ]);

        $advanced = $chain->tick();
        $positions = $advanced->currentPositions();

        $this->assertGreaterThan(0.0, $positions[0], 'active stage must advance');
        $this->assertSame(0.0, $positions[1], 'inactive stage must stay at its initial position');
    }

    /**
     * Parity: identical tick sequence yields identical positions run to run
     * (guards the clone-once refactor against silent behavioural drift).
     */
    public function testTickIsDeterministic(): void
    {
        $build = static fn(): SpringChain => SpringChain::new([
            [new Spring(1.0 / 60.0, 6.0, 1.0), 0.0, 0.0, 100.0],
            [new Spring(1.0 / 60.0, 6.0, 1.0), 0.0, 0.0, 50.0],
        ]);

        $runOne = $build();
        $runTwo = $build();
        for ($i = 0; $i < 200; $i++) {
            $runOne = $runOne->tick();
            $runTwo = $runTwo->tick();
        }

        $this->assertSame($runOne->currentPositions(), $runTwo->currentPositions());
        $this->assertSame($runOne->activeStage(), $runTwo->activeStage());
    }

    public function testTickOnCompletedChainIsIdempotent(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $chain = SpringChain::new([[$spring, 0.0, 0.0, 100.0]]);

        // Advance until complete
        for ($i = 0; $i < 600 && !$chain->isComplete(); $i++) {
            $chain = $chain->tick();
        }
        $this->assertTrue($chain->isComplete());

        // Ticking an already-complete chain is a no-op: same state, positions
        // and stage unchanged (the loop-terminates predicate stays stable).
        $after = $chain->tick();
        $this->assertTrue($after->isComplete());
        $this->assertSame($chain->currentPositions(), $after->currentPositions());
        $this->assertSame($chain->activeStage(), $after->activeStage());
    }

    // ---- stage parsing guards (M-A/parse-don't-validate family) ----

    public function testStageWithTooFewElementsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SpringChain stage 0 must be [Spring, float, float, float]');

        SpringChain::new([[new Spring(1.0 / 60.0, 6.0, 1.0), 0.0, 0.0]]);
    }

    public function testStageWithNonSpringFirstElementIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SpringChain stage 1 must be [Spring, float, float, float]');

        SpringChain::new([
            [new Spring(1.0 / 60.0, 6.0, 1.0), 0.0, 0.0, 100.0],
            ['not-a-spring', 0.0, 0.0, 50.0],
        ]);
    }

    public function testStageWithNonNumericPositionIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SpringChain stage 0 must be [Spring, float, float, float]');

        SpringChain::new([[new Spring(1.0 / 60.0, 6.0, 1.0), 'ocean', 0.0, 100.0]]);
    }

    public function testActiveIndexBeyondStageCountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SpringChain activeIndex must be between 0 and the stage count; got 5 with 1 stages');

        new SpringChain(
            [[new Spring(1.0 / 60.0, 6.0, 1.0), 0.0, 0.0, 100.0]],
            5,
        );
    }

    public function testNegativeActiveIndexIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SpringChain activeIndex must be between 0 and the stage count; got -1 with 1 stages');

        new SpringChain(
            [[new Spring(1.0 / 60.0, 6.0, 1.0), 0.0, 0.0, 100.0]],
            -1,
        );
    }

    public function testSettlingThresholdIsPubliclyConsultable(): void
    {
        // The README quotes this constant as the hand-off tolerance; it used
        // to be private, so the quote was unbackable.
        $this->assertSame(0.0005, SpringChain::SETTLING_THRESHOLD);
    }

    // ── Step 32 (docs-fix-1104): reduced-motion tick contract ───────────────
    //
    // Under REDUCE_MOTION every stage snaps in one tick, but the hand-off
    // still costs its own tick: final positions after 2n-1 ticks,
    // isComplete() on tick 2n. Shape coverage for 1 and 3 stages alongside
    // the 2-stage case ReducedMotionTest tightens. REDUCE_MOTION is snapshotted
    // and restored in the same method (the GoldenRenderTest pattern — SP-02
    // struck the old delete-form "restore", which destroyed the ambient signal
    // instead of handing it back); this file has no env setUp/tearDown of its
    // own.

    /**
     * @group parallel-unsafe
     *
     * Mutates the process environment (REDUCE_MOTION) and the probe memo —
     * cannot run in parallel; same rationale as ReducedMotionTest (SPR-16).
     */
    public function testReducedMotionChainCompletesOnTickTwoNWithPositionsAtTwoNMinusOne(): void
    {
        $savedReduceMotion = getenv('REDUCE_MOTION');
        putenv('REDUCE_MOTION=1');
        Spring::resetReducedMotionProbe(); // SPR-09: the verdict is memoized, the seam re-reads

        try {
            foreach ([[100.0], [100.0, 50.0, 75.0]] as $targets) {
                $chain = SpringChain::new(array_map(
                    static fn (float $target): array => [new Spring(1.0 / 60.0, 6.0, 1.0), 0.0, 0.0, $target],
                    $targets,
                ));

                $ticks   = 0;
                $halfway = null;
                while (!$chain->isComplete() && $ticks < 20) {
                    $chain = $chain->tick();
                    $ticks++;
                    if ($ticks === 2 * count($targets) - 1) {
                        $halfway = $chain->currentPositions();
                    }
                }

                $this->assertSame(
                    2 * count($targets),
                    $ticks,
                    count($targets) . ' reduced-motion stages complete on tick 2n',
                );
                $this->assertSame($targets, $halfway, 'final positions land on tick 2n-1');
            }
        } finally {
            putenv($savedReduceMotion === false ? 'REDUCE_MOTION' : "REDUCE_MOTION={$savedReduceMotion}");
            Spring::resetReducedMotionProbe(); // do not leak the snap verdict into sibling tests
        }
    }

    // ── SP-07 (finding 019): named stage arm, field-named refusals, active-state access ──

    /**
     * The named arm is an ADDITION, not a migration: a stage written as a
     * {@see ChainStage} and a stage written as the legacy tuple must drive the
     * identical frame sequence. Byte-parity over 200 ticks is the pin — a door
     * that normalized the two arms differently (or coerced a field) reddens
     * here, not in a value test that happens to look right.
     */
    public function testChainStageArmAndTupleArmDriveTheSameFrames(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);

        $viaTuples = SpringChain::new([
            [$spring, 0.0, 0.0, 100.0],
            [$spring, 0.0, 0.0, 50.0],
        ]);
        // Mixed on purpose: one door, both arms, same run.
        $viaStages = SpringChain::new([
            ChainStage::of(spring: $spring, position: 0.0, velocity: 0.0, target: 100.0),
            [$spring, 0.0, 0.0, 50.0],
        ]);

        for ($i = 0; $i < 200; $i++) {
            $viaTuples = $viaTuples->tick();
            $viaStages = $viaStages->tick();
        }

        $this->assertSame(
            $viaTuples->currentPositions(),
            $viaStages->currentPositions(),
            'the named arm must not shift a single frame',
        );
        $this->assertSame($viaTuples->activeStage(), $viaStages->activeStage());
    }

    /**
     * Positional construction keeps the tuple's slot order, so converting a
     * legacy list into value objects is mechanical — the whole point of naming
     * the fields is that nothing else about the stage changes.
     */
    public function testChainStageFieldOrderMirrorsTheTuple(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $stage = new ChainStage($spring, 0.0, 1.0, 2.0);

        $this->assertSame([$spring, 0.0, 1.0, 2.0], [$stage->spring, $stage->position, $stage->velocity, $stage->target]);
        $this->assertSame(
            ['position' => 0.0, 'velocity' => 1.0, 'target' => 2.0],
            $stage->state(),
            'state() is keyed by field name, in the order the accessor reads',
        );

        $reflection = new \ReflectionClass(ChainStage::class);
        foreach (['spring', 'position', 'velocity', 'target'] as $field) {
            $property = $reflection->getProperty($field);
            $this->assertTrue($property->isPublic(), "{$field} is readable off the stage");
            $this->assertTrue($property->isReadOnly(), "{$field} is immutable — a stage cannot be retargeted behind its chain");
        }
    }

    /**
     * The defect the value object exists to refuse: velocity and target are
     * both floats, so a transposed pair used to compile, pass every guard and
     * animate the wrong thing. At the named door a value that is not velocity
     * cannot land in velocity, and the refusal names the parameter.
     */
    public function testTransposedVelocityTargetIsRefusedByParameterName(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);

        try {
            ChainStage::of(spring: $spring, position: 0.0, velocity: 'target', target: 100.0);
            $this->fail('a non-float velocity must be refused at the named door');
        } catch (\TypeError $e) {
            $this->assertStringContainsString('ChainStage::of', $e->getMessage(), $e->getMessage());
            $this->assertStringContainsString('$velocity', $e->getMessage(), 'the refusal must name the field it refused');
        }
    }

    /**
     * @return array<string, array{0: int, 1: string}> slot => the field it holds
     */
    public static function stageSlotProvider(): array
    {
        return [
            'spring' => [0, 'spring'],
            'position' => [1, 'position'],
            'velocity' => [2, 'velocity'],
            'target' => [3, 'target'],
        ];
    }

    /**
     * SP-07 (finding 019): the old refusal said only "stage 1" — with three
     * float slots that is no help at all. Each slot now says WHICH field broke.
     * The legacy sentence stays as the leading clause, so every guard written
     * before this change still matches its message (zero migration).
     *
     * @dataProvider stageSlotProvider
     */
    public function testMalformedStageFieldIsNamedInTheRefusal(int $slot, string $field): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $stage = [$spring, 0.0, 0.0, 100.0];
        $stage[$slot] = $slot === 0 ? 'not-a-spring' : new \stdClass();

        try {
            SpringChain::new([$stage]);
            $this->fail("stage slot {$slot} ({$field}) must be refused");
        } catch (\InvalidArgumentException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString(
                $field . ' must be ',
                $message,
                "the refusal must name the field '{$field}': {$message}",
            );
            $this->assertStringContainsString('stage 0', $message, 'the index is still named too');
            $this->assertStringContainsString(
                'SpringChain stage 0 must be [Spring, float, float, float]',
                $message,
                "the legacy shape sentence must survive verbatim: {$message}",
            );
        }
    }

    /**
     * (b) of the finding: nothing reachable the ACTIVE stage's velocity or
     * target — currentPositions() is positions-by-index. activeState() is the
     * three-field read, and it follows the cursor, not slot 0.
     */
    public function testActiveStateReturnsPositionVelocityAndTargetOfTheActiveStage(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $chain = SpringChain::new([
            [$spring, 0.0, 0.0, 100.0],
            ChainStage::of(spring: $spring, position: 1.5, velocity: -2.5, target: 50.0),
        ]);

        $this->assertSame(['position' => 0.0, 'velocity' => 0.0, 'target' => 100.0], $chain->activeState());

        $advanced = $chain->tick();
        $state = $advanced->activeState();
        $this->assertIsArray($state);
        $this->assertArrayHasKey('velocity', $state, 'velocity is reachable, which it never was through currentPositions()');
        $this->assertSame(100.0, $state['target'], 'the target is not the position: it survives the frame untouched');
        $this->assertGreaterThan(0.0, $state['position'], 'the frame read back is the fresh one');
        $this->assertNotSame($chain->activeState(), $state);
        $this->assertSame(
            ['position' => 0.0, 'velocity' => 0.0, 'target' => 100.0],
            $chain->activeState(),
            'reading state() is not an update — the receiver is untouched',
        );

        // Parked mid-chain through the internal ctor arm: the accessor tracks
        // the cursor, so it is the ACTIVE stage's state, not stage 0's.
        $midChain = new SpringChain(
            [
                [$spring, 100.0, 0.0, 100.0],
                [$spring, 1.5, -2.5, 50.0],
            ],
            1,
        );
        $this->assertSame(['position' => 1.5, 'velocity' => -2.5, 'target' => 50.0], $midChain->activeState());
    }

    /**
     * The other arm the finding offered: hand back the active Stage itself, so
     * the spring is reachable too. Whichever door a stage came in by, it reads
     * back as a ChainStage.
     */
    public function testActiveChainStageExposesTheSpringAndItsState(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $chain = SpringChain::new([[$spring, 0.0, 3.0, 100.0]]);

        $stage = $chain->activeChainStage();

        $this->assertInstanceOf(ChainStage::class, $stage);
        $this->assertSame($spring, $stage->spring, 'the very spring instance, not a copy');
        $this->assertSame(['position' => 0.0, 'velocity' => 3.0, 'target' => 100.0], $stage->state());
        $this->assertSame($stage->state(), $chain->activeState(), 'the two accessors agree');
    }

    public function testActiveStateAndStageAreNullOnceTheChainIsComplete(): void
    {
        $spring = new Spring(1.0 / 60.0, 6.0, 1.0);
        $chain = SpringChain::new([[$spring, 0.0, 0.0, 100.0]]);

        for ($i = 0; $i < 600 && !$chain->isComplete(); $i++) {
            $chain = $chain->tick();
        }

        $this->assertTrue($chain->isComplete());
        $this->assertSame(1, $chain->activeStage(), 'the cursor sits one past the last stage');
        $this->assertNull($chain->activeState(), 'a completed chain has no active stage to report');
        $this->assertNull($chain->activeChainStage());
        $positions = $chain->currentPositions();
        $this->assertCount(1, $positions, 'positions still read back after completion');
        // "Visibly done", not exact: a handed-off stage keeps its last pre-handoff
        // position, up to SETTLING_THRESHOLD short of the target.
        $this->assertEqualsWithDelta(100.0, $positions[0], SpringChain::SETTLING_THRESHOLD);
    }

    /**
     * (c) of the finding: the cursor used to sit on the public door, so
     * `new SpringChain($stages, 2)` could start a chain mid-run. Reflection is
     * what pins an ABSENCE — no parameter to pass it through, and the seam that
     * remains says so in its own docblock.
     */
    public function testThePublicFactoryCannotStartAChainMidRun(): void
    {
        $new = new \ReflectionMethod(SpringChain::class, 'new');
        $this->assertCount(1, $new->getParameters(), 'new() takes the stage list and nothing else');
        $this->assertSame('stages', $new->getParameters()[0]->getName());
        foreach ($new->getParameters() as $parameter) {
            $this->assertNotSame('activeIndex', $parameter->getName());
        }

        $ctor = new \ReflectionMethod(SpringChain::class, '__construct');
        $index = $ctor->getParameters()[1];
        $this->assertSame('activeIndex', $index->getName());
        $this->assertTrue($index->isDefaultValueAvailable(), 'the arm is opt-in');
        $this->assertSame(0, $index->getDefaultValue());

        $doc = (string) $ctor->getDocComment();
        $this->assertStringContainsString(
            'Internal seam',
            $doc,
            'the remaining arm must say out loud that it is the internal seam',
        );
    }
}
