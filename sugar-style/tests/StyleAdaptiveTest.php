<?php

declare(strict_types=1);

namespace SugarCraft\Style\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Style\AdaptiveColor;
use SugarCraft\Style\Renderer;
use SugarCraft\Style\Style;

/**
 * sugar-style-012 (st-S08): the adaptive axis gains an ergonomic collapse
 * door that takes ambient authority — {@see Style::withAdaptiveFrom()}
 * wires the pick through {@see Renderer::resolveAdaptive()} instead of
 * re-deriving the dark-bg bool at every call site. Pins the equivalence
 * against the BC arm `resolveAdaptive(bool $isDark)`, the explicit-slot
 * precedence, the store-vs-collapse twin split, and the render() throw
 * that stays until one of the doors runs.
 */
final class StyleAdaptiveTest extends TestCase
{
    private const LIGHT = '#ffffff';
    private const DARK = '#ff0000';

    private function style(): Style
    {
        return Style::new()
            ->colorProfile(ColorProfile::TrueColor)
            ->foregroundAdaptive(Color::hex(self::LIGHT), Color::hex(self::DARK));
    }

    public function testDarkRendererPicksDarkLeg(): void
    {
        $r = Renderer::new()->withHasDarkBackground(true);

        self::assertSame(
            "\x1b[38;2;255;0;0mhi\x1b[0m",
            $this->style()->withAdaptiveFrom($r)->render('hi'),
        );
    }

    public function testLightRendererPicksLightLeg(): void
    {
        $r = Renderer::new()->withHasDarkBackground(false);

        self::assertSame(
            "\x1b[38;2;255;255;255mhi\x1b[0m",
            $this->style()->withAdaptiveFrom($r)->render('hi'),
        );
    }

    /**
     * The wire, not a duplicate: whatever the renderer's ambient flag is,
     * withAdaptiveFrom must land on the same bytes as the BC arm handed
     * that same flag.
     */
    public function testBothSlotsCollapseIdenticallyToResolveAdaptive(): void
    {
        foreach ([true, false] as $isDark) {
            $r = Renderer::new()->withHasDarkBackground($isDark);
            $s = $this->style()->backgroundAdaptive(Color::hex(self::DARK), Color::hex(self::LIGHT));

            self::assertSame(
                $s->resolveAdaptive($isDark)->render('hi'),
                $s->withAdaptiveFrom($r)->render('hi'),
                'ambient collapse must equal the caller-supplied bool arm',
            );
        }
    }

    public function testExplicitConcreteSlotsWinOverAdaptivePairs(): void
    {
        $r = Renderer::new()->withHasDarkBackground(true);
        $green = Color::hex('#00ff00');

        $out = $this->style()
            ->backgroundAdaptive(Color::hex(self::LIGHT), Color::hex(self::DARK))
            ->foreground($green)
            ->background($green)
            ->withAdaptiveFrom($r)
            ->render('hi');

        self::assertSame("\x1b[38;2;0;255;0m\x1b[48;2;0;255;0mhi\x1b[0m", $out);
    }

    public function testNothingToCollapseReturnsIdenticalInstance(): void
    {
        $r = Renderer::new();
        $s = Style::new()->bold();

        self::assertSame($s, $s->withAdaptiveFrom($r));
    }

    public function testRenderThrowsWhileUncollapsedAndWitherCuresIt(): void
    {
        $s = $this->style();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('foregroundAdaptive');

        try {
            $s->render('hi');
        } finally {
            // The cure itself must render: assert outside the expected-throw.
            self::assertStringContainsString(
                "\x1b[38;2;255;0;0m",
                $s->withAdaptiveFrom(Renderer::new())->render('hi'),
            );
        }
    }

    public function testValueObjectTwinStorageFeedsTheSameCollapse(): void
    {
        $r = Renderer::new()->withHasDarkBackground(true);
        $pair = new AdaptiveColor(Color::hex(self::LIGHT), Color::hex(self::DARK));

        self::assertSame(
            $this->style()->withAdaptiveFrom($r)->render('hi'),
            Style::new()->colorProfile(ColorProfile::TrueColor)->withAdaptiveForeground($pair)->withAdaptiveFrom($r)->render('hi'),
        );
    }
}
