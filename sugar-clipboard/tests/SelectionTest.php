<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Selection;

final class SelectionTest extends TestCase
{
    public function testSingleLetterSelectionsNormalizeVerbatim(): void
    {
        self::assertSame('c', Selection::normalize('c'));
        self::assertSame('p', Selection::normalize('p'));
        self::assertSame('s', Selection::normalize('s'));
    }

    public function testNumericCutBuffersNormalizeVerbatim(): void
    {
        foreach (range(0, 7) as $digit) {
            self::assertSame((string) $digit, Selection::normalize((string) $digit));
        }
    }

    public function testCommaListsAreAcceptedVerbatim(): void
    {
        self::assertSame('c,p', Selection::normalize('c,p'));
        self::assertSame('1,2,3', Selection::normalize('1,2,3'));
    }

    public function testEmptySelectionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selection::normalize('');
    }

    public function testUppercaseIsRefusedBecauseWireIsCaseSensitive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selection::normalize('C');
    }

    public function testTrailingWhitespaceIsRefusedNotTrimmed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selection::normalize('c ');
    }

    public function testTrailingNewlineCannotSneakPastTheAnchors(): void
    {
        // The grammar uses \A...\z, not ^...$: a trailing newline would pass $-anchored
        // regexes and smuggle a control byte into the escape sequence.
        $this->expectException(InvalidArgumentException::class);
        Selection::normalize("c\n");
    }

    public function testForgedReplySeparatorIsRefused(): void
    {
        // 'c;?' would forge a read-marker into a write frame.
        $this->expectException(InvalidArgumentException::class);
        Selection::normalize("c;?\x07");
    }

    public function testRepeatedLettersAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selection::normalize('cc');
    }

    public function testEmptyListSegmentIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Selection::normalize('c,,p');
    }

    public function testIsValidMirrorsNormalizeDecisions(): void
    {
        self::assertTrue(Selection::isValid('c'));
        self::assertTrue(Selection::isValid('c,p'));
        self::assertFalse(Selection::isValid(''));
        self::assertFalse(Selection::isValid('C'));
        self::assertFalse(Selection::isValid("c\n"));
        self::assertFalse(Selection::isValid("c;?\x07"));
    }

    public function testConstantsMatchTheWireLetters(): void
    {
        self::assertSame('c', Selection::CLIPBOARD);
        self::assertSame('p', Selection::PRIMARY);
        self::assertSame('s', Selection::SECONDARY);
    }
}
