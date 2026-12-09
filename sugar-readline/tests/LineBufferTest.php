<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\LineBuffer;

/**
 * The line-editor law, pinned at its single home: every operation mirrors
 * what Readline/TextPrompt/EmacsMode/ViMode performed on raw buffer+cursor
 * pairs before the P2-11L consolidation, so the byte-identical-editing
 * requirement is testable directly instead of only through the prompts.
 */
final class LineBufferTest extends TestCase
{
    public function testEmptyIsAnEmptyLineAtHome(): void
    {
        $line = LineBuffer::empty();

        self::assertSame('', $line->text());
        self::assertSame(0, $line->caret());
        self::assertSame(0, $line->length());
        self::assertTrue($line->isEmpty());
    }

    public function testOfClampsTheCaretIntoTheLine(): void
    {
        self::assertSame(3, LineBuffer::of('abc', 3)->caret());
        self::assertSame(3, LineBuffer::of('abc', 99)->caret(), 'past the end parks at the end');
        self::assertSame(0, LineBuffer::of('abc', -4)->caret(), 'below home parks at home');
        self::assertSame(3, LineBuffer::of('abc')->caret(), 'a null caret means append: end of line');
        self::assertSame(5, LineBuffer::of('héllo')->caret(), 'clamping counts characters, not bytes');
    }

    public function testInsertSplicesAtTheCaretAndAdvances(): void
    {
        $line = LineBuffer::of('hllo', 1)->insert('e');

        self::assertSame('hello', $line->text());
        self::assertSame(2, $line->caret());
        self::assertSame('hello', LineBuffer::of('hello', 2)->insert('')->text(), 'inserting nothing is identity text');
    }

    public function testInsertCountsMultiByteCharactersNotBytes(): void
    {
        $line = LineBuffer::of('', 0)->insert('é')->insert('中');

        self::assertSame('é中', $line->text());
        self::assertSame(2, $line->caret());
        self::assertSame(2, $line->length());
    }

    public function testInsertTextIsThePasteAliasOfTheSameSplice(): void
    {
        $line = LineBuffer::of('ab', 1)->insertText('XY');

        self::assertSame('aXYb', $line->text());
        self::assertSame(3, $line->caret());
    }

    public function testBackspaceDeletesLeftAndNoOpsAtHome(): void
    {
        $line = LineBuffer::of('abc', 2)->backspace();
        self::assertSame('ac', $line->text());
        self::assertSame(1, $line->caret());

        $atHome = LineBuffer::of('abc', 0);
        self::assertSame($atHome, $atHome->backspace(), 'backspace at home returns the same value');
    }

    public function testBackspaceSplitsCombiningFreeCodepointsNotBytes(): void
    {
        $line = LineBuffer::of('aé', 2)->backspace();

        self::assertSame('a', $line->text(), 'a whole multi-byte character leaves at once');
    }

    public function testDeleteUnderRemovesTheCaretCharAndNoOpsAtEnd(): void
    {
        $line = LineBuffer::of('abc', 1)->deleteUnder();
        self::assertSame('ac', $line->text());
        self::assertSame(1, $line->caret());

        $atEnd = LineBuffer::of('abc', 3);
        self::assertSame($atEnd, $atEnd->deleteUnder(), 'delete at end-of-line returns the same value');
    }

    public function testKillBeforeTakesEverythingLeftOfTheCaret(): void
    {
        $line = LineBuffer::of('hello world', 5)->killBefore();

        self::assertSame(' world', $line->text());
        self::assertSame(0, $line->caret());

        $atHome = LineBuffer::of('abc', 0);
        self::assertSame($atHome, $atHome->killBefore(), 'killing nothing at home is identity');
    }

    public function testKillAfterTakesEverythingFromTheCaretOn(): void
    {
        $line = LineBuffer::of('hello world', 5)->killAfter();

        self::assertSame('hello', $line->text());
        self::assertSame(5, $line->caret());

        $atEnd = LineBuffer::of('abc', 3);
        self::assertSame($atEnd, $atEnd->killAfter(), 'killing past the end is identity');
    }

    public function testDeleteRangeClampsAndLandsTheCaretAtTheStart(): void
    {
        $line = LineBuffer::of('hello world', 0)->deleteRange(5, 11);
        self::assertSame('hello', $line->text());
        self::assertSame(5, $line->caret());

        $clamped = LineBuffer::of('abc', 0)->deleteRange(-2, 99);
        self::assertSame('', $clamped->text());
        self::assertSame(0, $clamped->caret());

        $base = LineBuffer::of('abc', 1);
        self::assertSame($base, $base->deleteRange(2, 2), 'an empty range returns the same value');
        self::assertSame($base, $base->deleteRange(3, 1), 'an inverted range returns the same value');
    }

    public function testCaretToClampsAndStaysHomeWhenUnmoved(): void
    {
        $line = LineBuffer::of('hello', 2);
        self::assertSame($line, $line->caretTo(2), 'a caret that does not move returns the same value');
        self::assertSame(0, $line->caretTo(-5)->caret());
        self::assertSame(5, $line->caretTo(50)->caret());
        self::assertSame(4, $line->move(2)->caret());
        self::assertSame(0, $line->move(-99)->caret());
    }

    public function testWordForwardWalksTokenThenDelimiters(): void
    {
        self::assertSame(6, LineBuffer::wordForwardTargetFrom('hello world', 0));
        self::assertSame(11, LineBuffer::wordForwardTargetFrom('hello world', 6));
        self::assertSame(3, LineBuffer::wordForwardTargetFrom('a  b', 0), 'delimiter runs are crossed to the next token');
        self::assertSame(5, LineBuffer::wordForwardTargetFrom('ab   ', 0), 'a trailing delimiter run lands on the length');
        self::assertSame(1, LineBuffer::wordForwardTargetFrom(' hi', 0));
        self::assertSame(5, LineBuffer::wordForwardTargetFrom('hello', 5), 'at end-of-line the target is unchanged');
    }

    public function testWordBackwardWalksToThePreviousTokenStart(): void
    {
        self::assertSame(6, LineBuffer::wordBackwardTargetFrom('hello world', 11));
        self::assertSame(6, LineBuffer::wordBackwardTargetFrom('hello world', 8));
        self::assertSame(0, LineBuffer::wordBackwardTargetFrom('hello world', 6));
        self::assertSame(0, LineBuffer::wordBackwardTargetFrom('hello world', 0));
        self::assertSame(0, LineBuffer::wordBackwardTargetFrom('ab   ', 5));
    }

    public function testKillWordStartMatchesTheCtrlWBoundary(): void
    {
        // readline's C-w on 'hello world' with the caret at end kills 'world'.
        $line = LineBuffer::of('hello world', 11);
        $start = $line->killWordStart();

        self::assertSame(6, $start);
        self::assertSame('hello ', $line->deleteRange($start, $line->caret())->text());

        // With the caret on the delimiter run, the kill takes the whole word too.
        $afterWord = LineBuffer::of('hello world', 6);
        self::assertSame(0, $afterWord->killWordStart());
    }

    public function testWordForwardEndIsTheAltDEndBound(): void
    {
        $line = LineBuffer::of('hello world again', 6);

        self::assertSame(12, $line->wordForwardEnd());
        self::assertSame('hello again', $line->deleteRange($line->caret(), $line->wordForwardEnd())->text());
    }

    public function testIsWordCharFollowsTheAsciiPlusUnicodeLetterLaw(): void
    {
        foreach (['a', 'Z', 'q', '5', '_', 'é', '中'] as $wordChar) {
            self::assertTrue(LineBuffer::isWordChar($wordChar, 0), "'{$wordChar}' is a word character");
        }
        foreach ([' ', '-', '.', '!', '…'] as $nonWord) {
            self::assertFalse(LineBuffer::isWordChar('x' . $nonWord, 1), "'{$nonWord}' is not a word character");
        }
        self::assertFalse(LineBuffer::isWordChar('abc', 9), 'out-of-range positions are not word characters');
    }

    public function testOperationsNeverMutateTheReceiver(): void
    {
        $original = LineBuffer::of('hello', 2);
        $original->insert('XY')->backspace()->killAfter()->caretTo(0);

        self::assertSame('hello', $original->text());
        self::assertSame(2, $original->caret());
    }
}
