<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Support;

use CandyCode\Bundles\MsTeams\Support\LiteralText;
use PHPUnit\Framework\TestCase;

final class LiteralTextTest extends TestCase
{
    /** The plain format takes care of markup; what is left is what a client links by itself. */
    public function testNoAddressIsLeftToLink(): void
    {
        self::assertSame(
            "`x` [Approve](https:\u{200B}//example.\u{200B}com/a) www.\u{200B}example.\u{200B}com jane@example.\u{200B}com",
            LiteralText::of('`x` [Approve](https://example.com/a) www.example.com jane@example.com'),
        );
        self::assertSame('Did not run `ls -l 1.5`: a rule denies it. Ask.', LiteralText::of('Did not run `ls -l 1.5`: a rule denies it. Ask.'));
    }

    public function testTheMessageIsMarkedPlainAndKeepsItsAddress(): void
    {
        self::assertSame(['textFormat' => 'plain', 'conversationId' => 'c1'], LiteralText::address(['conversationId' => 'c1']));
    }
}
