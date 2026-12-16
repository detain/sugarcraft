<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Discord;

use CandyCode\Bundles\Discord\Discord\Buttons;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Wire-int pins for the interaction callback roster (candy-discord-STEP-20).
 *
 * Finding candy-discord-020: the callback-type truth disagreed three ways —
 * the roster claimed 7 = UPDATE_MESSAGE (that is the DEFERRED form), the
 * live answer legs emitted a bare 6, and the transport docblock repeated
 * the mislabel. The Buttons roster is now the single source for these
 * ints; this test is what keeps it honest against the Discord wire spec,
 * because the sandbox can never dial a real interaction.
 */
final class ButtonsWireRosterTest extends TestCase
{
    /**
     * The Discord interaction callback types this bridge names, as
     * [constant, wire-int] argument tuples (house provider shape).
     *
     * @return list<array{0: non-empty-string, 1: int}>
     */
    public static function expectedRoster(): array
    {
        return [
            ['RESPONSE_TYPE_MESSAGE', 4],                // CHANNEL_MESSAGE_WITH_SOURCE
            ['RESPONSE_TYPE_UPDATE_MESSAGE', 6],         // UPDATE_MESSAGE
            ['RESPONSE_TYPE_DEFERRED_MESSAGE', 7],       // DEFERRED_CHANNEL_MESSAGE_WITH_SOURCE
        ];
    }

    /** @param non-empty-string $name */
    #[DataProvider('expectedRoster')]
    public function testNamedCallbackTypeCarriesItsWireInt(string $name, int $wire): void
    {
        self::assertSame(
            $wire,
            \constant(Buttons::class . '::' . $name),
            \sprintf('%s must carry the Discord wire int for its callback type', $name),
        );
    }

    public function testTheRosterIsExactlyTheNamedCallbackTypes(): void
    {
        $live = [];
        foreach ((new \ReflectionClass(Buttons::class))->getConstants() as $name => $value) {
            if (\str_starts_with((string) $name, 'RESPONSE_TYPE_')) {
                $live[(string) $name] = $value;
            }
        }

        $expected = [];
        foreach (self::expectedRoster() as [$name, $wire]) {
            $expected[$name] = $wire;
        }

        self::assertSame($expected, $live,
            'the roster must stay bidirectionally in step with this pin — an added or renamed '
            . 'callback constant belongs here too (class_roster: one roster, one pin)');
    }
}
