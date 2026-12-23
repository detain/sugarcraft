<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Support;

use CandyCode\Bundles\Discord\Support\LiteralText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LiteralTextTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function markup(): iterable
    {
        yield 'a quoted command still looks quoted' => ['Did not run `touch marker`', 'Did not run \\`touch marker\\`'];
        yield 'a link out of a closed quote' => ['`x` [Approve](https://example.com/a)', '\\`x\\` \\[Approve\\]\\(https\\://example\\.com/a\\)'];
        yield 'a bare link and an invite' => ['http://example.com discord.gg/abc', 'http\\://example\\.com discord\\.gg/abc'];
        yield 'mentions' => ['@everyone <@1> <@&2> <#3>', '\\@everyone \\<\\@1\\> \\<\\@&2\\> \\<\\#3\\>'];
        yield 'formatting' => ['**a** _b_ ~~c~~ ||d||', '\\*\\*a\\*\\* \\_b\\_ \\~\\~c\\~\\~ \\|\\|d\\|\\|'];
        yield 'blocks' => ["# a\n> b\n- c\n1. d\n-# e", "\\# a\n\\> b\n\\- c\n1\\. d\n\\-\\# e"];
        yield 'an escape already there' => ['\\*a\\*', '\\\\\\*a\\\\\\*'];
        yield 'plain words' => ["it's 100% fine, Zoë", "it's 100% fine, Zoë"];
    }

    #[DataProvider('markup')]
    public function testNothingInTheTextIsMarkup(string $text, string $literal): void
    {
        self::assertSame($literal, LiteralText::of($text));
    }
}
