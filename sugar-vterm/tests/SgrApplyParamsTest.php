<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Handler\SgrHandler;
use SugarCraft\Vterm\Sgr\Sgr;
use SugarCraft\Vterm\Sgr\UnderlineStyle;

/**
 * Sgr::applyParams — the canonical shared walk. The old handler entry
 * point is a thin delegate, and the walk covers the colon and semicolon
 * extended-colour forms plus the 4 subparameter styles.
 */
final class SgrApplyParamsTest extends TestCase
{
    public function testEmptyResetAndSimpleAttributes(): void
    {
        $bold = Sgr::applyParams([1], Sgr::empty());
        self::assertTrue($bold->bold);

        $reset = Sgr::applyParams([], $bold);
        self::assertTrue($reset->equals(Sgr::empty()), 'no params means SGR default, matching the [m behaviour');

        $explicit = Sgr::applyParams([0], $bold);
        self::assertTrue($explicit->equals(Sgr::empty()));
    }

    public function testNullCurrentStartsFromDefaultPen(): void
    {
        self::assertTrue(
            Sgr::applyParams([1, 4])->equals(Sgr::empty()->withBold(true)->withUnderlineStyle(UnderlineStyle::Single))
        );
    }

    public function testIndexedTrueColorAndColonForms(): void
    {
        $fg = Sgr::applyParams([38, 5, 197]);
        self::assertTrue(Color::equalsOrBothNull(Color::indexed256(197), $fg->foreground));

        $rgb = Sgr::applyParams([38, 2, 1, 2, 3]);
        self::assertTrue(Color::equalsOrBothNull(Color::truecolor(1, 2, 3), $rgb->foreground));

        $colon = Sgr::applyParams([38, 2, 1, 2, 3], null, [false, true, false, false, false]);
        self::assertTrue(Color::equalsOrBothNull(Color::truecolor(1, 2, 3), $colon->foreground));

        $bgColon = Sgr::applyParams([48, 5, 7], null, [false, true]);
        self::assertTrue(Color::equalsOrBothNull(Color::indexed256(7), $bgColon->background));
    }

    public function testDefaultsClearColours(): void
    {
        $painted = Sgr::applyParams([31, 42]);
        self::assertNotNull($painted->foreground);
        self::assertNotNull($painted->background);
        $fg39 = Sgr::applyParams([39], $painted);
        self::assertTrue(Color::equalsOrBothNull(Color::default(), $fg39->foreground), '39 resets to the default colour');
        self::assertTrue(Color::equalsOrBothNull($painted->background, $fg39->background), '39 clears only the foreground');
        $bg49 = Sgr::applyParams([49], $painted);
        self::assertTrue(Color::equalsOrBothNull(Color::default(), $bg49->background));
    }

    public function testUnderlineSubparamStyles(): void
    {
        $expect = [
            0 => UnderlineStyle::None,
            1 => UnderlineStyle::Single,
            2 => UnderlineStyle::Double,
            3 => UnderlineStyle::Curly,
            4 => UnderlineStyle::Dotted,
            5 => UnderlineStyle::Dashed,
        ];
        foreach ($expect as $code => $style) {
            $got = Sgr::applyParams([4, $code], null, [true, true]);
            self::assertSame($style, $got->underlineStyle, "4:$code maps to the style");
        }
        $bare = Sgr::applyParams([4]);
        self::assertSame(UnderlineStyle::Single, $bare->underlineStyle);
    }

    public function testHandlerDelegateStillAgreesWithCanonical(): void
    {
        $handler = new SgrHandler();
        $current = Sgr::empty()->withBold(true);
        foreach ([[1, 31], [38, 5, 9], [4, 3], [0], [], [39, 49]] as $vector) {
            self::assertTrue(
                $handler->apply($vector, $current)->equals(Sgr::applyParams($vector, $current)),
                'SgrHandler::apply delegates to the canonical walk: ' . implode(';', $vector)
            );
        }
    }
}
