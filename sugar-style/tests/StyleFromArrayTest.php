<?php

declare(strict_types=1);

namespace SugarCraft\Style\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Style\Align;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;

/**
 * Pins {@see Style::fromArray()} — the shared parse seam for the
 * consumer-proven key vocabulary (finding sugar-style-011: candy-scriptui's
 * StyleOptions/StyleBuilder and candy-code's ThemeFile each hand-carried a
 * private copy of this door). The seam must resolve colour strings through
 * the widened st-S05 door, refuse unknown keys by naming the key and the
 * accepted set, keep the propsSet ledger honest (no mutate() bypass), and
 * round-trip a toArray-ish known set back to the identical style.
 */
final class StyleFromArrayTest extends TestCase
{
    public function testEmptyMapYieldsAFreshDefaultStyle(): void
    {
        $a = Style::fromArray([]);
        $b = Style::fromArray([]);

        self::assertInstanceOf(Style::class, $a);
        self::assertNotSame($a, $b, 'each call mints its own instance');
        self::assertSame(Style::new()->of('x')->render(), $a->of('x')->render());
    }

    public function testTraversableInputIsAccepted(): void
    {
        $style = Style::fromArray(new \ArrayIterator(['bold' => true, 'fg' => 'red']));

        self::assertTrue($style->isBold());
        self::assertEquals(Color::ansi(1), $style->getForeground());
    }

    public function testColourStringsRideTheWidenedNamedDoor(): void
    {
        $style = Style::fromArray(['fg' => 'white', 'bg' => '#0a0a0a']);

        self::assertEquals(Color::ansi(7), $style->getForeground(), 'names land as palette SLOTS, not baked RGB');
        self::assertEquals(Color::hex('#0a0a0a'), $style->getBackground());
        self::assertStringContainsString("\x1b[37m", $style->of('x')->render());
    }

    public function testTheOneColourStringPolicyRefusesWhatFgRefuses(): void
    {
        $viaArray = null;
        $viaChain = null;
        try {
            Style::fromArray(['fg' => 'navy']);
        } catch (\InvalidArgumentException $e) {
            $viaArray = $e->getMessage();
        }
        try {
            Style::new()->fg('navy');
        } catch (\InvalidArgumentException $e) {
            $viaChain = $e->getMessage();
        }

        self::assertNotNull($viaArray, 'fromArray must refuse a non-hex non-ANSI name');
        self::assertSame($viaChain, $viaArray, 'both doors give the same remedy, word for word');
    }

    public function testColourOperandsAcceptColorInstancesAndNullClears(): void
    {
        $style = Style::fromArray(['fg' => Color::hex('#ff0000')]);
        self::assertEquals(Color::hex('#ff0000'), $style->getForeground());

        $cleared = Style::fromArray(['bg' => null]);
        self::assertNull($cleared->getBackground());
        self::assertTrue($cleared->isSet('bg'), 'an explicit null still records the slot as set');
    }

    public function testForegroundAndBackgroundAreTheLongAliasLegs(): void
    {
        $short = Style::fromArray(['fg' => 'red', 'bg' => 'blue'])->of('x')->render();
        $long  = Style::fromArray(['foreground' => 'red', 'background' => 'blue'])->of('x')->render();

        self::assertSame($short, $long);
    }

    public function testLaterSpellingOfOneSlotWinsLikeAChain(): void
    {
        $style = Style::fromArray(['fg' => 'red', 'foreground' => 'blue']);

        self::assertEquals(Color::ansi(4), $style->getForeground());
    }

    public function testBooleanAttrsAcceptTrueAndFalse(): void
    {
        $style = Style::fromArray(['bold' => true, 'underline' => false]);

        self::assertTrue($style->isBold());
        self::assertFalse($style->isUnderline());
        self::assertTrue($style->isSet('bold'));
        self::assertTrue($style->isSet('underline'));
    }

    public function testBooleanAttrsRefuseNonBool(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\bbold\b/');

        Style::fromArray(['bold' => 'yes']);
    }

    public function testWidthAcceptsIntStringFormAndClearsOnNull(): void
    {
        self::assertSame(20, Style::fromArray(['width' => 20])->getWidth());
        self::assertSame(20, Style::fromArray(['width' => '20'])->getWidth());
        self::assertNull(Style::fromArray(['width' => null])->getWidth());
    }

    public function testWidthRefusesNegativeAndNonNumeric(): void
    {
        try {
            Style::fromArray(['width' => -4]);
            self::fail('negative width must refuse');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('width must be >= 0', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        Style::fromArray(['width' => 'wide']);
    }

    public function testPaddingAndMarginAcceptEveryShorthandShape(): void
    {
        self::assertSame([1, 1, 1, 1], Style::fromArray(['padding' => 1])->getPadding());
        self::assertSame([1, 2, 1, 2], Style::fromArray(['padding' => '1,2'])->getPadding());
        self::assertSame([1, 2, 3, 4], Style::fromArray(['padding' => '1 2 3, 4'])->getPadding());
        self::assertSame([1, 2, 0, 2], Style::fromArray(['margin' => [1, 2, 0, 2]])->getMargin());
        self::assertSame([3, 3, 3, 3], Style::fromArray(['margin' => 3])->getMargin());
    }

    public function testSidesRefuseBadCountsTokensAndSigns(): void
    {
        try {
            Style::fromArray(['padding' => '1,2,3']);
            self::fail('3 sides must refuse');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('padding', $e->getMessage());
        }

        try {
            Style::fromArray(['margin' => '1,foo']);
            self::fail('non-numeric token must refuse');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        Style::fromArray(['padding' => -1]);
    }

    public function testAlignAcceptsEnumAndCaseInsensitiveNames(): void
    {
        self::assertSame(Align::Center, Style::fromArray(['align' => Align::Center])->getAlign());
        self::assertSame(Align::Center, Style::fromArray(['align' => 'center'])->getAlign());
        self::assertSame(Align::Right, Style::fromArray(['align' => 'RIGHT'])->getAlign());
    }

    public function testAlignRefusesUnknownChoicesAndSilentMiddle(): void
    {
        try {
            Style::fromArray(['align' => 'middle']);
            self::fail('middle must refuse, not no-op');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('align', $e->getMessage());
            self::assertStringContainsString('left, center, right', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        Style::fromArray(['align' => 1]);
    }

    public function testBorderAcceptsPresetsNumericSpellingsAndInstances(): void
    {
        self::assertEquals(Border::rounded(), Style::fromArray(['border' => 'rounded'])->getBorder());
        self::assertEquals(Border::normal(), Style::fromArray(['border' => 'normal'])->getBorder());
        self::assertEquals(Border::normal(), Style::fromArray(['border' => '1'])->getBorder());
        self::assertEquals(Border::double(), Style::fromArray(['border' => Border::double()])->getBorder());
        self::assertSame([true, true, true, true], Style::fromArray(['border' => 'thick'])->borderSides());
    }

    public function testBorderNoneSpellingsRemoveTheBorder(): void
    {
        foreach (['none', 'hidden', '0', null] as $spelling) {
            self::assertNull(Style::fromArray(['border' => $spelling])->getBorder());
        }
    }

    public function testBorderRefusesUnknownPresets(): void
    {
        try {
            Style::fromArray(['border' => 'wobbly']);
            self::fail('unknown border preset must refuse');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('border', $e->getMessage());
            self::assertStringContainsString('rounded', $e->getMessage());
        }
    }

    public function testUnknownKeyThrowsNamingTheKeyAndAcceptedSet(): void
    {
        try {
            Style::fromArray(['italc' => true]);
            self::fail('unknown key must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('italc', $e->getMessage());
            foreach (['fg', 'bg', 'bold', 'underline', 'width', 'padding', 'margin', 'align', 'border', 'foreground', 'background'] as $accepted) {
                self::assertStringContainsString($accepted, $e->getMessage(), "the refusal must list accepted key '{$accepted}'");
            }
        }
    }

    public function testNumericKeysRefuseAsUnknownProps(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/\b0\b/');

        Style::fromArray(['bold']);
    }

    public function testEveryLegRecordsItsSlotInThePropsSetLedger(): void
    {
        $style = Style::fromArray([
            'fg' => 'red', 'bg' => 'blue', 'bold' => true, 'underline' => true,
            'width' => 8, 'padding' => 1, 'margin' => 2, 'align' => 'center',
            'border' => 'rounded',
        ]);

        foreach (['fg', 'bg', 'bold', 'underline', 'width', 'padding', 'margin', 'alignH', 'border'] as $prop) {
            self::assertTrue($style->isSet($prop), "fromArray must record '{$prop}' as set, like the chain does");
        }

        $parent = Style::new()->italic()->fg('green');
        $merged = $style->inherit($parent);
        self::assertTrue($merged->isItalic(), 'inherit pulls the parent slot the child never set');
        self::assertEquals(Color::ansi(1), $merged->getForeground(), 'the child fg wins over the parent');
    }

    public function testRoundTripOfAToArrayishKnownSetRebuildsTheSameStyle(): void
    {
        $want = Style::new()->fg('#ff0000')->bg('blue')->bold()->underline(false)
            ->width(20)->padding(1, 2)->margin(3)->align(Align::Center)
            ->border(Border::rounded());

        $knownSet = [
            'fg'        => $want->getForeground(),
            'bg'        => $want->getBackground(),
            'bold'      => $want->isBold(),
            'underline' => $want->isUnderline(),
            'width'     => $want->getWidth(),
            'padding'   => $want->getPadding(),
            'margin'    => $want->getMargin(),
            'align'     => $want->getAlign(),
            'border'    => $want->getBorder(),
        ];

        $got = Style::fromArray($knownSet);

        self::assertSame($want->of('x')->render(), $got->of('x')->render(), 'the round trip is byte-identical');
        self::assertEquals($want->getForeground(), $got->getForeground());
        self::assertEquals($want->getBackground(), $got->getBackground());
        self::assertSame($want->getWidth(), $got->getWidth());
        self::assertSame($want->getPadding(), $got->getPadding());
        self::assertSame($want->getMargin(), $got->getMargin());
        self::assertSame($want->getAlign(), $got->getAlign());
        self::assertEquals($want->getBorder(), $got->getBorder());
    }

    public function testFactoryReadsTheAmbientDefaultProfileLikeNew(): void
    {
        $previous = Style::defaultProfile();
        Style::setDefaultProfile(ColorProfile::Ascii);
        try {
            self::assertSame(ColorProfile::Ascii, Style::fromArray(['bold' => true])->getColorProfile());
        } finally {
            Style::setDefaultProfile($previous);
        }
    }
}
