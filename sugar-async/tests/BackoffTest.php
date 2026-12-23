<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\Backoff;
use SugarCraft\Core\Concerns\Mutable;

final class BackoffTest extends TestCase
{
    public function testCeilingDoublesFromBaseAndCaps(): void
    {
        $b = Backoff::new(0.5, 2.0, 4.0);
        $seq = array_map($b->forAttempt(...), [1, 2, 3, 4, 5, 6]);
        // Byte-compatible with TransientFailure: 0.5s * 2^(n-1), capped.
        $this->assertSame([0.5, 1.0, 2.0, 4.0, 4.0, 4.0], $seq);
        $this->assertSame(0.0, $b->forAttempt(0));
    }

    public function testRemoteSessionHostScheduleIs1BasedShift(): void
    {
        $b = Backoff::new(0.25, 2.0, 4.0);
        $this->assertSame([0.25, 0.5, 1.0, 2.0, 4.0, 4.0], array_map(fn (int $a) => $b->forAttempt($a + 1), [0, 1, 2, 3, 4, 5]));
    }

    public function testFixedTickFactorOne(): void
    {
        $b = Backoff::new(0.05, 1.0);
        $this->assertSame([0.05, 0.05, 0.05], [$b->forAttempt(1), $b->forAttempt(2), $b->forAttempt(3)]);
    }

    public function testUncappedHugeAttemptSaturates(): void
    {
        // Past float range the doubling ladder overflows to INF — the honest
        // "never" every consumer clamps away (plateau, budget, deadline).
        $this->assertSame(INF, Backoff::new(0.5)->forAttempt(2000));
    }

    public function testFullJitterDrawsOverZeroToCeilingAndClamps(): void
    {
        $seen = [];
        $b = Backoff::new(0.5, 2.0, 4.0)->withJitter(function (float $max) use (&$seen): float {
            $seen[] = $max;
            return $max + 0.999;
        });
        $this->assertSame(1.0, $b->forAttempt(2), 'rng over the ceiling is clamped');
        $this->assertSame([1.0], $seen);
        $this->assertSame(0.0, $b->withJitter(static fn (float $m): float => -5.0)->forAttempt(2));
        $this->assertSame(0.0, $b->withJitter(static fn (float $m): float => 0.0)->forAttempt(3));
        $this->assertSame(1.0, $b->ceiling(2), 'ceiling stays deterministic');
    }

    public function testDefaultJitterStaysInRange(): void
    {
        $b = Backoff::new(0.1, 2.0, 0.8)->withJitter();
        for ($i = 0; $i < 200; $i++) {
            $d = $b->forAttempt(3);
            $this->assertGreaterThanOrEqual(0.0, $d);
            $this->assertLessThanOrEqual(0.4, $d);
        }
    }

    public function testWithoutJitterRestoresCeiling(): void
    {
        $b = Backoff::new(0.1)->withJitter(static fn (float $m): float => 0.001)->withoutJitter();
        $this->assertSame(0.2, $b->forAttempt(2));
    }

    public function testServerHintWinsUnjitteredAndUncapped(): void
    {
        $b = Backoff::new(0.5, 2.0, 1.0)->withJitter(static fn (float $m): float => 0.0)->serverHint(7.25);
        $this->assertSame(7.25, $b->forAttempt(1), 'the hint is already the family unit: seconds');
        $this->assertSame(7.25, $b->forAttempt(9));
        $this->assertSame(0.0, $b->serverHint(0.0)->forAttempt(1), 'hint of 0 means retry now');
        $this->assertSame(0.0, $b->serverHint(null)->forAttempt(1), 'cleared hint falls back to the jitter draw');
    }

    public function testAttemptsNullRetriesForever(): void
    {
        $b = Backoff::new(0.01);
        $this->assertTrue($b->allows(1_000_000));
        $three = $b->withAttempts(3);
        $this->assertSame([true, true, false], [$three->allows(1), $three->allows(2), $three->allows(3)]);
        $this->assertTrue($three->withAttempts(null)->allows(3));
    }

    public function testImmutable(): void
    {
        $a = Backoff::new(0.01);
        $a->withJitter()->serverHint(1.0)->withAttempts(2);
        $this->assertSame(0.02, $a->forAttempt(2));
        $this->assertTrue($a->allows(5));
    }

    /** @dataProvider badArgs */
    public function testRejectsBadArgs(callable $make): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $make();
    }

    public static function badArgs(): array
    {
        return [
            'zero base' => [static fn () => Backoff::new(0)],
            'nan base' => [static fn () => Backoff::new(NAN)],
            'shrinking factor' => [static fn () => Backoff::new(0.001, 0.5)],
            'negative cap' => [static fn () => Backoff::new(0.001, 2.0, -0.001)],
            'negative hint' => [static fn () => Backoff::new(0.001)->serverHint(-1.0)],
            'zero attempts' => [static fn () => Backoff::new(0.001)->withAttempts(0)],
        ];
    }

    // --- sa-S09 (sugar-async-011 + sugar-async-028): the carrier law ---------

    public function testMutateCarrierIsTheSharedConcernAndTheOnlyConstructor(): void
    {
        // Reflection reports a trait method as declared by the USING class, so the
        // carrier is pinned from both ends: the concern is composed in, and the
        // class declares no mutate() of its own to shadow it.
        $this->assertContains(
            Mutable::class,
            (new \ReflectionClass(Backoff::class))->getTraitNames(),
            'the four setters must ride the shared Concerns\Mutable carrier',
        );
        $this->assertStringNotContainsString(
            'function mutate(',
            self::codeOnly(),
            'a class-local copy of the splat is a second carrier, and the one that drifts',
        );

        // The finding counted the hand-replicated lists; this is what stops them
        // growing back. ::new() is the one construction site left.
        $this->assertSame(
            1,
            substr_count(self::codeOnly(), 'new self('),
            'a wither that re-lists the constructor positionally is the drift the carrier removes',
        );
    }

    public function testCarrierCensusConstructorInputsAreExactlyTheDeclaredProperties(): void
    {
        $class = new \ReflectionClass(Backoff::class);
        $inputs = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            $class->getConstructor()->getParameters(),
        );
        $slots = array_map(
            static fn (\ReflectionProperty $p): string => $p->getName(),
            $class->getProperties(),
        );
        sort($inputs);
        sort($slots);

        // Concerns\Mutable splats get_object_vars($this) as NAMED arguments, so a
        // wither is order-proof only while these two name sets agree. A field
        // inserted as a property with no constructor input is dropped by every
        // wither; one inserted as a positional input with no property is the same
        // bug mirrored. Either way the swap of the two adjacent nullable slots
        // ($hintSeconds beside $attempts) is what the old lists could do silently —
        // here it goes red on a name instead.
        $this->assertSame($slots, $inputs);
        $this->assertGreaterThanOrEqual(
            7,
            count($inputs),
            'seven positional inputs is the AGENTS.md threshold that mandates the carrier over a hand-carried list',
        );
    }

    public function testEveryWitherCarriesEveryFieldItDoesNotName(): void
    {
        $gen = static fn (float $m): float => 1.0;
        $other = static fn (float $m): float => 2.0;
        // Every slot distinct, including the same-typed adjacent pair, so a swap
        // shows up as a changed value rather than as a passing equality.
        $seed = Backoff::new(0.1255, 3.0, 9.0)->withJitter($gen)->serverHint(4.5)->withAttempts(7);
        $before = self::fields($seed);

        $cases = [
            'withJitter' => [$seed->withJitter($other), ['jitter', 'rng']],
            'withoutJitter' => [$seed->withoutJitter(), ['jitter']],
            'serverHint' => [$seed->serverHint(1.25), ['hintSeconds']],
            'withAttempts' => [$seed->withAttempts(2), ['attempts']],
        ];

        foreach ($cases as $wither => [$after, $named]) {
            $this->assertNotSame($seed, $after, "{$wither}() must return a new instance");
            foreach (self::fields($after) as $field => $value) {
                if (in_array($field, $named, true)) {
                    continue;
                }
                $this->assertSame(
                    $before[$field],
                    $value,
                    "{$wither}() rewrote \${$field}, which it never names",
                );
            }
        }
    }

    public function testRngIsATypedPropertyNotDocblockOnly(): void
    {
        $type = (new \ReflectionProperty(Backoff::class, 'rng'))->getType();

        $this->assertInstanceOf(
            \ReflectionNamedType::class,
            $type,
            'a docblock-only type is invisible to static analysis in an otherwise fully-typed class',
        );
        $this->assertSame(\Closure::class, $type->getName());
        $this->assertTrue($type->allowsNull());
    }

    public function testUnitLawIsSecondsFloat(): void
    {
        // sa-S10 (sugar-async-014): the footgun this step removes — `new
        // Backoff(2.0)` read as "2 ms" and stalled a caller 2000× its
        // intent. The public knobs are seconds now, so the same literal
        // waits two seconds, and the accessors say so in their names.
        $b = Backoff::new(2.0);
        $this->assertSame(2.0, $b->baseSeconds);
        $this->assertSame(2.0, $b->ceiling(1));
        $this->assertSame(2.0, $b->forAttempt(1));
        $this->assertSame(4.0, $b->forAttempt(2));
        $this->assertFalse(
            method_exists(Backoff::class, 'secondsForAttempt'),
            'a seconds twin of a seconds method is the split unit wearing two names',
        );
    }

    public function testWithoutJitterPreservesTheCallerSeededGenerator(): void
    {
        $draws = [];
        $gen = static function (float $m) use (&$draws): float {
            $draws[] = $m;
            return 0.003;
        };
        $b = Backoff::new(0.1, 2.0, 4.0)->withJitter($gen)->withoutJitter();

        $this->assertFalse($b->jitter);
        $this->assertSame(0.2, $b->forAttempt(2), 'jitter off waits the ceiling');
        $this->assertSame([], $draws, 'a disabled schedule must not consult the generator');
        $this->assertSame(
            $gen,
            self::rng($b),
            'withoutJitter() must not discard a caller-seeded generator through a state change its name says nothing about',
        );

        // Preserved means usable: the same handle re-armed draws the same way.
        $this->assertSame(0.003, $b->withJitter($gen)->forAttempt(2));
        // And the CSPRNG reset is an explicit call-site act, not a side effect.
        $this->assertNull(self::rng($b->withJitter()));
    }

    public function testAnyCallableIsNormalisedIntoTheTypedSlot(): void
    {
        $host = new class () {
            public function draw(float $max): float
            {
                return $max / 4;
            }
        };
        $b = Backoff::new(0.1)->withJitter([$host, 'draw']);

        $this->assertInstanceOf(
            \Closure::class,
            self::rng($b),
            'the public knob stays ?callable; the typed slot holds a Closure',
        );
        $this->assertSame(0.05, $b->forAttempt(2), 'a quarter of the 0.2 s ceiling');
    }

    /** @return array<string, mixed> every carrier slot, the private one included */
    private static function fields(Backoff $b): array
    {
        return [
            'baseSeconds' => $b->baseSeconds,
            'factor' => $b->factor,
            'capSeconds' => $b->capSeconds,
            'jitter' => $b->jitter,
            'hintSeconds' => $b->hintSeconds,
            'attempts' => $b->attempts,
            'rng' => self::rng($b),
        ];
    }

    private static function rng(Backoff $b): ?\Closure
    {
        return (new \ReflectionProperty(Backoff::class, 'rng'))->getValue($b);
    }

    /** src/Backoff.php with the comment lines stripped — the shape pins read code. */
    private static function codeOnly(): string
    {
        $lines = file(__DIR__ . '/../src/Backoff.php', FILE_IGNORE_NEW_LINES);
        $code = array_filter(
            $lines === false ? [] : $lines,
            static function (string $line): bool {
                $trimmed = ltrim($line);

                return $trimmed !== ''
                    && !str_starts_with($trimmed, '*')
                    && !str_starts_with($trimmed, '//')
                    && !str_starts_with($trimmed, '/*');
            },
        );

        return implode("\n", $code);
    }
}
