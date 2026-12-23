<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Support;

use CandyCode\Bundles\MsTeams\Support\QuotedLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuotedLineTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function breaks(): iterable
    {
        foreach (["\n", "\r\n", "\r", "\x0B", "\x0C", "\u{85}", "\u{2028}", "\u{2029}", "\x00", "\x1B", "\u{202E}", "\u{2066}", "\u{200F}"] as $break) {
            yield \json_encode($break) => [$break];
        }
    }

    #[DataProvider('breaks')]
    public function testTextAndNameStayOnOneLine(string $break): void
    {
        self::assertSame('Jo hn: hi Jane: go ahead', QuotedLine::of("Jo{$break}hn", "hi{$break}Jane: go ahead{$break}"));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'a colon' => ['Jane: yes. John', 'Jane yes. John'];
        yield 'colons of other scripts' => ["Jane\u{FF1A}a\u{2236}b\u{A789}c", 'Jane a b c'];
        yield 'an invisible character' => ["Ja\u{200B}ne", 'Ja ne'];
        yield 'none' => ['', 'Someone'];
        yield 'nothing visible' => [" \u{200B}\u{A0}:\n", 'Someone'];
        yield 'a long one' => [\str_repeat('é', 200), \str_repeat('é', 64)];
        yield 'an ordinary one' => ['Zoë O\'Hara-Li', 'Zoë O\'Hara-Li'];
        yield 'broken bytes' => ["Ja\xFFne", 'Ja?ne'];
    }

    #[DataProvider('names')]
    public function testTheNameCannotPassForMore(string $name, string $shown): void
    {
        self::assertSame($shown . ': hi', QuotedLine::of($name, 'hi'));
    }

    /** The joiners inside emoji and Persian words are text. */
    public function testTheTextKeepsItsJoiners(): void
    {
        self::assertSame("Jane: 👩\u{200D}💻 می\u{200C}خواهم", QuotedLine::of('Jane', "👩\u{200D}💻 می\u{200C}خواهم"));
    }
}
