<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Data;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Data\Binder;
use SugarCraft\Dashboard\Data\CallbackSource;
use SugarCraft\Dashboard\Data\ComputedSource;
use SugarCraft\Dashboard\Data\DataSource;
use SugarCraft\Dashboard\Data\ValueSource;

/**
 * Pins for the pull-based data family: each source answers when read, the
 * Binder maps names without caching, and derived folds see input order.
 */
final class BindingTest extends TestCase
{
    public function testValueSourceAnswersItsFrozenValueEveryRead(): void
    {
        $source = ValueSource::new(['cpu' => 0.42]);

        self::assertSame(['cpu' => 0.42], $source->fetch());
        self::assertSame(['cpu' => 0.42], $source->fetch());
        self::assertSame($source->value(), $source->fetch());
    }

    public function testCallbackSourceReReadsOnEveryFetch(): void
    {
        $ticks = 0;
        $source = CallbackSource::new(static function () use (&$ticks): int {
            return ++$ticks;
        });

        self::assertSame(1, $source->fetch());
        self::assertSame(2, $source->fetch(), 'A callback source is a reading, not a latch.');
    }

    public function testComputedSourceFoldsItsInputsInDeclarationOrder(): void
    {
        $source = ComputedSource::new(
            [ValueSource::new(2), ValueSource::new(3), ValueSource::new(10)],
            static fn (array $values): int => (int) round(array_sum($values) / max(1, count($values)))
        );

        self::assertSame(5, $source->fetch());
        self::assertCount(3, $source->sources());
    }

    public function testComputedSourceComposesOverComputedSources(): void
    {
        $inner = ComputedSource::new(
            [ValueSource::new(4), ValueSource::new(5)],
            static fn (array $values): int => array_sum($values)
        );
        $outer = ComputedSource::new([$inner], static fn (array $values): string => 'sum=' . $values[0]);

        self::assertSame('sum=9', $outer->fetch());
    }

    public function testBinderPullsEachBoundSourceOncePerValuesCall(): void
    {
        $reads = 0;
        $counter = CallbackSource::new(static function () use (&$reads): int {
            return ++$reads;
        });

        $binder = Binder::new()
            ->withBinding('ticks', $counter)
            ->withBinding('label', ValueSource::new('cpu'));

        self::assertSame(['ticks' => 1, 'label' => 'cpu'], $binder->values());
        self::assertSame(['ticks' => 2, 'label' => 'cpu'], $binder->values());
        self::assertSame(2, $reads, 'Two values() calls, one read per source each.');
    }

    public function testBinderIsImmutableAndReportsItsKeys(): void
    {
        $base = Binder::new()->withBinding('a', ValueSource::new(1));
        $withB = $base->withBinding('b', ValueSource::new(2));

        self::assertNotSame($base, $withB);
        self::assertSame(['a'], $base->keys(), 'Binding returned a new Binder; the old table stands.');
        self::assertSame(['a', 'b'], $withB->keys());
        self::assertTrue($withB->bound('b'));
        self::assertFalse($withB->bound('c'));
    }

    public function testWithoutBindingDropsOneNameAndRefusesUnknownOnes(): void
    {
        $binder = Binder::new()
            ->withBinding('a', ValueSource::new(1))
            ->withBinding('b', ValueSource::new(2))
            ->withoutBinding('a');

        self::assertSame(['b'], $binder->keys());
        self::assertSame(['b' => 2], $binder->values());

        $this->expectException(InvalidArgumentException::class);
        $binder->withoutBinding('a');
    }

    public function testMergeLetsTheArgumentWinOnNameCollisions(): void
    {
        $base = Binder::new()->withBinding('x', ValueSource::new('base'))->withBinding('y', ValueSource::new('base'));
        $override = Binder::new()->withBinding('x', ValueSource::new('override'));

        self::assertSame(
            ['x' => 'override', 'y' => 'base'],
            $base->merge($override)->values(),
            'Merging is "these win" — the argument takes collisions.'
        );
        self::assertSame(['x' => 'base', 'y' => 'base'], $base->values(), 'Merge never mutates the receiver.');
    }

    public function testEveryFamilyClassSharesTheDataSourceContract(): void
    {
        $sources = [
            ValueSource::new(1),
            CallbackSource::new(static fn (): int => 2),
            ComputedSource::new([ValueSource::new(3)], static fn (array $values): int => $values[0]),
        ];

        foreach ($sources as $source) {
            self::assertInstanceOf(DataSource::class, $source);
        }
    }
}
