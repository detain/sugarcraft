<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Layout;

use SugarCraft\Dashboard\Layout\FlexLayout;
use SugarCraft\Dashboard\Layout\JustifyContent;
use SugarCraft\Dashboard\Foundation\Item;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The JustifyContent enum's own contract.
 *
 * The two withJustify smokes started life inside FlexLayoutTest and moved
 * here (P3-12 row: the enum owns this coverage, the engine file keeps only
 * what it computes); the fill-out legs walk every case so a ninth spelling
 * added later cannot arrive with zero coverage.
 */
final class JustifyContentTest extends TestCase
{
    private function strItem(string $s): Item
    {
        return new class($s) implements Item {
            public function __construct(private readonly string $s) {}
            public function render(): string { return $this->s; }
        };
    }

    /**
     * @return array<string, array{0: JustifyContent}>
     */
    public static function allCases(): array
    {
        $cases = [];
        foreach (JustifyContent::cases() as $case) {
            $cases[$case->name] = [$case];
        }

        return $cases;
    }

    #[DataProvider('allCases')]
    public function testEachCaseRoundTripsThroughItsWireValue(JustifyContent $case): void
    {
        $this->assertSame($case, JustifyContent::from($case->value));
    }

    public function testAnUnknownValueIsNotJustified(): void
    {
        $this->assertNull(JustifyContent::tryFrom('space-everywhere'));
    }

    // ═══════════════════════════════════════════════════════════════
    // withJustify render smokes (moved from FlexLayoutTest)
    // ═══════════════════════════════════════════════════════════════

    public function testWithJustifyCenter(): void
    {
        $layout = FlexLayout::row([$this->strItem('A')])
            ->withJustify(JustifyContent::Center)
            ->setSize(20, 3);

        $rendered = $layout->render();
        $this->assertNotSame('', $rendered);
    }

    public function testWithJustifySpaceBetween(): void
    {
        $layout = FlexLayout::row([$this->strItem('A'), $this->strItem('B')])
            ->withJustify(JustifyContent::SpaceBetween)
            ->setSize(20, 1);

        $rendered = $layout->render();
        $this->assertNotSame('', $rendered);
    }

    #[DataProvider('allCases')]
    public function testEveryCaseJustifiesARowWithoutEmptyingIt(JustifyContent $case): void
    {
        $rendered = FlexLayout::row([$this->strItem('A'), $this->strItem('B')])
            ->withJustify($case)
            ->setSize(20, 3)
            ->render();

        $this->assertNotSame('', $rendered);
    }
}
