<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Concerns;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Concerns\Mutable;

/**
 * Direct contract pins for {@see Mutable::mutate()}.
 *
 * WHY: the trait has zero in-lib consumers (sugar-core-039 census) — its
 * only job is serving downstream carriers (candy-code's Board/Teammate/
 * Chat/Context family), so an in-lib regression here fatals nothing in
 * sugar-core's own suite and would ship broken. These pins hold the
 * merge/immutability contract those consumers rely on against an
 * anonymous carrier, independent of any real one.
 */
final class MutableContractTest extends TestCase
{
    /**
     * Fresh anonymous carrier: promoted readonly publics plus a private
     * readonly, exercising the get_object_vars-from-class-scope read.
     *
     * @param array<string, mixed> $changes
     */
    private function carrier(string $name = 'alpha', int $size = 1, ?string $note = 'keep'): object
    {
        return new class($name, $size, $note) {
            use Mutable;

            public function __construct(
                public readonly string $name,
                public readonly int $size,
                private readonly ?string $note,
            ) {}

            /** @param array<string, mixed> $changes */
            public function change(array $changes): static
            {
                return $this->mutate($changes);
            }

            public function note(): ?string
            {
                return $this->note;
            }
        };
    }

    public function testMutateReturnsANewInstanceAndLeavesTheOriginalIntact(): void
    {
        $carrier = $this->carrier();
        $changed = $carrier->change(['name' => 'beta']);

        $this->assertNotSame($carrier, $changed);
        $this->assertSame('alpha', $carrier->name);
        $this->assertSame('beta', $changed->name);
    }

    public function testMutateCarriesUnchangedPublicAndPrivateProperties(): void
    {
        $changed = $this->carrier()->change(['name' => 'beta']);

        $this->assertSame(1, $changed->size);
        $this->assertSame('keep', $changed->note());
    }

    public function testMutateAppliesEveryChangeInOneCall(): void
    {
        $changed = $this->carrier()->change(['name' => 'gamma', 'size' => 7]);

        $this->assertSame('gamma', $changed->name);
        $this->assertSame(7, $changed->size);
    }

    public function testMutateMergesAnExplicitNullOverANonNullValue(): void
    {
        $changed = $this->carrier()->change(['note' => null]);

        $this->assertNull($changed->note());
    }

    public function testChainedMutationsAccumulateWithoutTouchingIntermediates(): void
    {
        $carrier = $this->carrier();
        $step = $carrier->change(['name' => 'x']);
        $final = $step->change(['size' => 2]);

        $this->assertSame('x', $final->name);
        $this->assertSame(2, $final->size);
        $this->assertSame(1, $step->size);
    }

    public function testMutateKeepsTheConcreteCarrierClass(): void
    {
        $carrier = $this->carrier();

        // `new static(...)` must hand back the carrier's own class, not a
        // generic parent — downstream with*() chains type on `static`.
        $this->assertInstanceOf($carrier::class, $carrier->change(['name' => 'beta']));
    }
}
