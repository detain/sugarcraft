<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests\Render;

use PHPUnit\Framework\TestCase;
use SugarCraft\Markdown\Render\RenderMemo;

final class RenderMemoTest extends TestCase
{
    public function testAValueIsComputedOnce(): void
    {
        $memo = new RenderMemo();

        $this->assertSame('v', $memo->get('k', static fn (): string => 'v'));
        $this->assertSame('v', $memo->get('k', static fn (): string => 'other'));
        $this->assertSame(0, $memo->get('zero', static fn (): int => 0));
        $this->assertSame(0, $memo->get('zero', static fn (): int => 1));
        $this->assertSame(2, $memo->computed());
    }

    /** What a growing block leaves behind goes; what every frame still reads stays. */
    public function testAnEntryInUseOutlivesTheOnesThatAreNot(): void
    {
        $memo = new RenderMemo(1_000);
        for ($i = 0; $i < 100; $i++) {
            $memo->get('used', static fn (): string => 'kept');
            $memo->get("length $i", static fn (): string => 'x');
        }
        $this->assertSame(101, $memo->computed());

        $memo->get('length 0', static fn (): string => 'x');
        $this->assertSame(102, $memo->computed(), 'dropped, so computed again');
    }

    public function testAValueLargerThanTheBoundIsReturnedButNotKept(): void
    {
        $memo = new RenderMemo(1_000);
        $large = str_repeat('x', 2_000);

        $this->assertSame($large, $memo->get('k', static fn (): string => $large));
        $this->assertSame($large, $memo->get('k', static fn (): string => $large));
        $this->assertSame(2, $memo->computed());
    }
}
