<?php

declare(strict_types=1);

namespace SugarCraft\Overlay\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Mark;
use SugarCraft\Overlay\DimMode;
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Veil;

/**
 * `withOpaqueForeground()` makes a ragged overlay one solid block, and
 * `withColorProfile()` spells the scrim in colors the terminal has.
 */
final class OpaqueForegroundTest extends TestCase
{
    private static function canvas(int $cols, int $rows): string
    {
        return implode("\n", array_fill(0, $rows, str_repeat('#', $cols)));
    }

    public function testShortRowsAreFilledToTheBlock(): void
    {
        $veil = Veil::new()->withOpaqueForeground();

        $this->assertTrue($veil->opaqueForeground());
        $this->assertSame(
            "##########\n##abcdef##\n##日本  ##\n##e\u{301}     ##\n##      ##\n##z     ##\n##########",
            $veil->composite("abcdef\n日本\ne\u{301}\n\nz", self::canvas(10, 7), Position::CENTER, Position::CENTER),
        );
    }

    public function testTheDefaultStillLetsTheBackdropThrough(): void
    {
        $this->assertFalse(Veil::new()->opaqueForeground());
        $expected = "abcd##\nef####";
        $this->assertSame($expected, Veil::new()->composite("abcd\nef", self::canvas(6, 2), Position::TOP, Position::LEFT));
        $this->assertSame($expected, Veil::new()->withOpaqueForeground()->withOpaqueForeground(false)
            ->composite("abcd\nef", self::canvas(6, 2), Position::TOP, Position::LEFT));
    }

    /** Whatever a row leaves open, color or attribute, must not run into the fill. */
    public function testTheFillIsUnstyled(): void
    {
        foreach (["\x1b[41m", "\x1b[7m", "\x1b[1;4m"] as $sgr) {
            $this->assertSame(
                "{$sgr}ab\x1b[0m  ##\nabcd##",
                Veil::new()->withOpaqueForeground()->composite("{$sgr}ab\nabcd", self::canvas(6, 2), Position::TOP, Position::LEFT),
            );
        }
    }

    /** @return iterable<string, array{int, int}> */
    public static function offsets(): iterable
    {
        foreach ([-9, -3, 0, 4, 9] as $x) {
            foreach ([-2, 0, 2] as $y) {
                yield "x $x, y $y" => [$x, $y];
            }
        }
    }

    /** Whatever part of the block is on the canvas holds no backdrop cell, and the geometry doors agree. */
    #[DataProvider('offsets')]
    public function testTheVisiblePartOfTheBlockIsSolidWhereverItLands(int $x, int $y): void
    {
        $veil = Veil::new()->withOpaqueForeground();
        $fg = "wide row 日本\n\x1b[1mab\x1b[0m\n" . Mark::zone('z', 'zone') . "\n";
        $bg = self::canvas(20, 5);
        $rect = $veil->coveredCells($fg, $bg, Position::CENTER, Position::CENTER, $x, $y);
        $frame = Ansi::strip((string) preg_replace('/\x{E000}[^\x{E001}]*\x{E001}/u', '', $veil->composite($fg, $bg, Position::CENTER, Position::CENTER, $x, $y)));

        $this->assertNotNull($rect);
        $this->assertSame($rect, $veil->lastCompositeRect());
        foreach (explode("\n", $frame) as $i => $row) {
            $this->assertSame(20, Width::string($row));
            $inside = $i >= $rect['y'] && $i < $rect['y'] + $rect['h'];
            $this->assertSame($inside ? 20 - $rect['w'] : 20, substr_count($row, '#'), "row $i");
        }
    }

    public function testAnEmptyCanvasGetsTheSolidBlockToo(): void
    {
        $this->assertSame("abcd\nef  ", Veil::new()->withOpaqueForeground()->composite("abcd\nef", '', Position::CENTER, Position::CENTER));
    }

    /** @return iterable<string, array{ColorProfile, int, string}> */
    public static function pens(): iterable
    {
        yield 'true color' => [ColorProfile::TrueColor, 50, "\x1b[38;2;128;128;128m"];
        yield '256' => [ColorProfile::Ansi256, 50, "\x1b[38;5;244m"];
        yield '256, stronger' => [ColorProfile::Ansi256, 80, "\x1b[38;5;236m"];
        yield '16' => [ColorProfile::Ansi, 50, "\x1b[90m"];
        yield '16, lighter' => [ColorProfile::Ansi, 20, "\x1b[37m"];
    }

    #[DataProvider('pens')]
    public function testTheScrimIsWrittenInTheProfile(ColorProfile $profile, int $opacity, string $pen): void
    {
        $veil = Veil::new()->withBackdrop($opacity)->withColorProfile($profile);

        $this->assertSame($profile, $veil->colorProfile());
        $this->assertSame(
            "{$pen}ab\x1b[39m\nXY\n{$pen}ef\x1b[39m",
            $veil->composite('XY', "ab\ncd\nef", Position::CENTER, Position::CENTER),
        );
    }

    public function testAProfileWithoutColorWritesNoScrimInAnyMode(): void
    {
        foreach ([ColorProfile::Ascii, ColorProfile::NoTty] as $profile) {
            foreach (DimMode::cases() as $mode) {
                $this->assertSame(
                    "ab\nXY\nef",
                    Veil::new()->withBackdrop(50)->withBackdropMode($mode)->withColorProfile($profile)
                        ->composite('XY', "ab\ncd\nef", Position::CENTER, Position::CENTER),
                    $profile->name . ' ' . $mode->name,
                );
            }
        }
    }

    public function testTheDefaultProfileIsTrueColor(): void
    {
        $this->assertSame(ColorProfile::TrueColor, Veil::new()->colorProfile());
    }
}
