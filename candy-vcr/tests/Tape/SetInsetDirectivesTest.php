<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Tape;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Vcr\CassetteHeader;
use SugarCraft\Vcr\Tape\Compiler;
use SugarCraft\Vcr\Tape\Lexer;
use SugarCraft\Vcr\Tape\Parser;

/**
 * P4-9a: `Set Padding`, `Set Margin` and `Set MarginFill` moved from the
 * accepted-not-enforced roster to ENFORCED render knobs. This file pins the
 * compile side — the doors, the accessors, the silence ban; the pixels are
 * pinned by tests/Raster/CanvasInsetTest and the GIF dims by
 * tests/Encode/GifCanvasInsetTest.
 *
 * The values ride the shell()/outputPath() idiom: compile-resolved,
 * render-only, deliberately absent from the cassette header (the format
 * transports grid and palette, not visual framing).
 */
final class SetInsetDirectivesTest extends TestCase
{
    public function testPaddingAndMarginReachTheAccessors(): void
    {
        $compiler = $this->compileInto("Set Padding 8\nSet Margin 12\nType \"x\"\n");

        $this->assertSame(8, $compiler->padding());
        $this->assertSame(12, $compiler->margin());
        $this->assertNull($compiler->marginFill(), 'no MarginFill directive must read as none, never as a colour');
    }

    public function testTheThreeKeysNoLongerEmitTheNotEnforcedWarning(): void
    {
        $compiler = $this->compileInto("Set Padding 4\nSet Margin 6\nSet MarginFill \"#ff8800\"\nType \"x\"\n");

        $booked = false;
        foreach ($compiler->warnings() as $warning) {
            if (
                str_contains($warning, 'accepted, not enforced')
                && (str_contains($warning, 'Padding') || str_contains($warning, 'Margin'))
            ) {
                $booked = true;
            }
        }

        $this->assertFalse(
            $booked,
            'enforced knobs must never book themselves in the unenforced roster',
        );
    }

    public function testMarginFillAcceptsTheHexSpellingsTheInlineThemeHonours(): void
    {
        $threeDigit = $this->compileInto("Set MarginFill \"#f80\"\nType \"x\"\n");
        $this->assertSame(0xff8800, $threeDigit->marginFill(), 'three digits expand per character');

        $sixDigit = $this->compileInto("Set MarginFill \"#1e2030\"\nType \"x\"\n");
        $this->assertSame(0x1e2030, $sixDigit->marginFill());

        $bare = $this->compileInto("Set MarginFill f80\nType \"x\"\n");
        $this->assertSame(0xff8800, $bare->marginFill(), 'the leading # is optional both ways');
    }

    public function testGarbageBandNamesItselfAndKeepsThePreviousValue(): void
    {
        $compiler = $this->compileInto("Set Padding 5\nSet Padding banana\nType \"x\"\n");

        $this->assertSame(5, $compiler->padding());
        $this->assertTrue(
            $this->anyWarningContains($compiler, 'Unparseable Set Padding'),
            'the rejected band must be a loud diagnostic, never a silent drop',
        );
    }

    public function testUnparseableMarginFillFallsBackToTheThemeBackground(): void
    {
        $compiler = $this->compileInto("Set MarginFill \"hot pink\"\nType \"x\"\n");

        $this->assertNull($compiler->marginFill());
        $this->assertTrue($this->anyWarningContains($compiler, 'using the theme background'));
    }

    public function testStrictModeAbortsOnAnUnparseableBand(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unparseable Set Margin value');

        $this->compileInto("Set Margin nope\nType \"x\"\n", strict: true);
    }

    public function testOverCapBandThrowsInBothModes(): void
    {
        // Refusing the allocation is memory safety, not a tape-grammar opinion:
        // strictness must not buy an oversized canvas (parseDimension parity).
        // Caught explicitly — expectException would end the method at the
        // first mode and leave the second one unpinned.
        $over = (string) (CassetteHeader::MAX_DIM_PX + 1);

        foreach ([false, true] as $strict) {
            $compiler = new Compiler();
            $ast = (new Parser())->parse((new Lexer())->tokenize("Set Padding {$over}\nType \"x\"\n"));
            $caught = null;
            try {
                $compiler->compile($ast, '/inset-cap.tape', $strict);
            } catch (RuntimeException $e) {
                $caught = $e;
            }

            $this->assertNotNull($caught, "over-cap `Set Padding` must throw in strict=" . var_export($strict, true));
            $this->assertStringContainsString('refusing to allocate', $caught->getMessage());
        }
    }

    public function testZeroIsALegalBandAndNotClampedUpward(): void
    {
        // parseDimension's legacy 0-as-1px floor would INVENT a one-pixel
        // border here; the inset door must pass 0 through untouched.
        $compiler = $this->compileInto("Set Padding 0\nSet Margin 0\nType \"x\"\n");

        $this->assertSame(0, $compiler->padding());
        $this->assertSame(0, $compiler->margin());
        $this->assertSame([], $compiler->warnings());
    }

    public function testAccessorsResetBetweenCompiles(): void
    {
        $compiler = new Compiler();
        $ast = (new Parser())->parse((new Lexer())->tokenize("Set Padding 8\nSet MarginFill \"#010203\"\nType \"x\"\n"));
        $compiler->compile($ast, '/inset-one.tape');
        $this->assertSame(8, $compiler->padding());

        $quiet = (new Parser())->parse((new Lexer())->tokenize("Type \"y\"\n"));
        $compiler->compile($quiet, '/inset-two.tape');

        $this->assertSame(0, $compiler->padding(), 'the accessors reflect the MOST RECENT compile, never a leak');
        $this->assertSame(0, $compiler->margin());
        $this->assertNull($compiler->marginFill());
    }

    public function testLastOfSeveralSetsWins(): void
    {
        $compiler = $this->compileInto("Set Padding 3\nSet Padding 9\nType \"x\"\n");

        $this->assertSame(9, $compiler->padding());
    }

    private function compileInto(string $source, bool $strict = false): Compiler
    {
        $compiler = new Compiler();
        $ast = (new Parser())->parse((new Lexer())->tokenize($source));
        $compiler->compile($ast, '/inset-directives.tape', $strict);

        return $compiler;
    }

    private function anyWarningContains(Compiler $compiler, string $needle): bool
    {
        foreach ($compiler->warnings() as $warning) {
            if (str_contains($warning, $needle)) {
                return true;
            }
        }

        return false;
    }
}
