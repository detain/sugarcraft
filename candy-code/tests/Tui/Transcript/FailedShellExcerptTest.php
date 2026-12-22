<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Transcript;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tui\Transcript\FailedShellExcerpt;
use SugarCraft\Core\Util\Width;

final class FailedShellExcerptTest extends TestCase
{
    public function testOutputWithinBothBudgetsHasNoExcerpt(): void
    {
        self::assertNull(FailedShellExcerpt::of("a\nb\nc", 3, 100));
        self::assertNull(FailedShellExcerpt::of("a\nb\nc\n\n", 3, 100), 'blank lines at the end are not content');
        self::assertNull(FailedShellExcerpt::of('', 3, 100));
    }

    public function testTheHeadKeepsTwoLinesAndTheTailTheRestOfTheBudget(): void
    {
        $excerpt = FailedShellExcerpt::of(implode("\n", range(1, 100)), 10, 2000);

        self::assertNotNull($excerpt);
        self::assertSame("1\n2", $excerpt->head);
        self::assertSame(implode("\n", range(93, 100)), $excerpt->tail);
        self::assertSame(90, $excerpt->hidden);
    }

    /** @return iterable<string, array{int, string, string, int}> */
    public static function smallBudgets(): iterable
    {
        yield 'one line' => [1, '', '9', 8];
        yield 'two lines' => [2, '1', '9', 7];
        yield 'three lines' => [3, '1', "8\n9", 6];
        yield 'four lines' => [4, "1\n2", "8\n9", 5];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('smallBudgets')]
    public function testASmallBudgetGoesToTheTailFirst(int $lines, string $head, string $tail, int $hidden): void
    {
        $excerpt = FailedShellExcerpt::of(implode("\n", range(1, 9)), $lines, 2000);

        self::assertNotNull($excerpt);
        self::assertSame([$head, $tail, $hidden], [$excerpt->head, $excerpt->tail, $excerpt->hidden]);
    }

    public function testOneHugeLineKeepsBothItsEnds(): void
    {
        $excerpt = FailedShellExcerpt::of('start ' . str_repeat('日本', 5000) . ' the error', 10, 100);

        self::assertNotNull($excerpt);
        self::assertStringStartsWith('start ', $excerpt->head);
        self::assertStringEndsWith(' the error', $excerpt->tail);
        self::assertSame(0, $excerpt->hidden, 'no whole line was left out');
        self::assertLessThanOrEqual(100, Width::of($excerpt->head) + Width::of($excerpt->tail));
    }

    public function testAHugeLineBeforeTheErrorDoesNotPushTheErrorOut(): void
    {
        $excerpt = FailedShellExcerpt::of(str_repeat('x', 5000) . "\n" . "y\n" . str_repeat('z', 5000) . "\nboom\n[exit status 3]", 10, 100);

        self::assertNotNull($excerpt);
        self::assertStringEndsWith("z\nboom\n[exit status 3]", $excerpt->tail);
        self::assertLessThanOrEqual(100, Width::of(str_replace("\n", '', $excerpt->head . $excerpt->tail)));
    }

    public function testOnlyCommandToolsAreCovered(): void
    {
        self::assertTrue(FailedShellExcerpt::covers('Bash'));
        self::assertTrue(FailedShellExcerpt::covers('bash'));
        self::assertTrue(FailedShellExcerpt::covers('PtyRun'));
        self::assertFalse(FailedShellExcerpt::covers('Grep'));
    }
}
