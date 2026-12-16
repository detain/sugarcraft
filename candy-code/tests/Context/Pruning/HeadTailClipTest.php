<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context\Pruning;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\Pruning\HeadTailClip;

/**
 * The head-and-tail cut shared by the overflow rescue and the per-request
 * soft-trim: it keeps both ends and names the gap in one line.
 */
final class HeadTailClipTest extends TestCase
{
    public function testAContentThatFitsHeadPlusTailIsReturnedUnchanged(): void
    {
        $this->assertSame('short', HeadTailClip::apply('short', 10, 10));
        $this->assertSame(str_repeat('x', 20), HeadTailClip::apply(str_repeat('x', 20), 10, 10), 'exactly head + tail');
    }

    public function testALongContentKeepsItsHeadAndTailAroundAMarkerNamingTheGap(): void
    {
        $content = str_repeat('a', 30) . str_repeat('m', 40) . str_repeat('z', 30);

        $clipped = HeadTailClip::apply($content, 10, 5);

        $this->assertSame(
            str_repeat('a', 10) . sprintf(HeadTailClip::MARKER, 85) . str_repeat('z', 5),
            $clipped,
        );
        $this->assertStringContainsString('85 characters omitted', $clipped);
    }

    public function testAZeroTailDoesNotRepeatTheWholeContent(): void
    {
        $content = str_repeat('q', 50);

        $clipped = HeadTailClip::apply($content, 5, 0);

        $this->assertSame(str_repeat('q', 5) . sprintf(HeadTailClip::MARKER, 45), $clipped);
    }

    public function testItCountsCharactersNotBytes(): void
    {
        $content = str_repeat('é', 12);

        $this->assertSame($content, HeadTailClip::apply($content, 6, 6), 'twelve characters fit six plus six');
        $this->assertStringStartsWith(str_repeat('é', 4), HeadTailClip::apply($content, 4, 2));
    }
}
