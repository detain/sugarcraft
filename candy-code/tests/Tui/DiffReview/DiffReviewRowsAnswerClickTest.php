<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\DiffReview;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Tui\DiffReview\DiffReview;

/**
 * D23 (plan :203): the diff review's file rows under the mouse, at the
 * model. A click lands on exactly the state a burst of ↑/↓ would —
 * clamped, never wrapping, body back to its top — and out-of-range or
 * same-row indexes select nothing. Paging, the base dial and closing
 * stay keys alone: selecting is ALL a click may answer.
 *
 * @see DiffReview::selectIndex()
 * @see tests/App/DiffReviewMouseTest.php
 */
final class DiffReviewRowsAnswerClickTest extends TestCase
{
    /** @param list<string> $paths */
    private static function review(array $paths, int $long = -1): DiffReview
    {
        $files = [];
        foreach ($paths as $index => $path) {
            $patch = $index === $long
                ? "diff --git a/{$path} b/{$path}\n" . implode("\n", array_map(
                    static fn (int $n): string => "+padded line {$n}",
                    range(1, 60),
                ))
                : "diff --git a/{$path} b/{$path}\nindex 1111111..2222222 100644\n--- a/{$path}\n+++ b/{$path}\n@@ -1 +1 @@\n-old\n+new\n";
            $files[] = ['status' => 'M', 'path' => $path, 'added' => 1, 'removed' => 0, 'patch' => $patch];
        }

        return DiffReview::open($files, 1, 2, false, 0);
    }

    public function testAClickMovesTheCursorToThatRowAndNothingElse(): void
    {
        $review = self::review(['first', 'second', 'third']);

        [$next, $action] = $review->selectIndex(2);

        self::assertNull($action, 'a click answers no action — selecting is all it does');
        self::assertSame(2, $next->selectedIndex());
        self::assertSame(0, $review->selectedIndex(), 'the clicked-from model is untouched');
        self::assertSame(1, $next->stepsBack(), 'the base dial stays where the keys left it');
    }

    public function testTheSameRowSelectsNothing(): void
    {
        $review = self::review(['first', 'second', 'third']);

        [$next, $action] = $review->selectIndex(0);

        self::assertSame($review, $next, 'a click on the row already under the cursor is inert');
        self::assertNull($action);
    }

    public function testIndexesOutsideTheFileListSelectNothing(): void
    {
        $review = self::review(['first', 'second', 'third']);

        foreach ([-1, 3, 99] as $index) {
            [$next, $action] = $review->selectIndex($index);
            self::assertSame($review, $next, "stale index {$index} must not move the cursor");
            self::assertNull($action);
        }
    }

    public function testTheClickPathAndTheArrowBurstLandOnTheSameState(): void
    {
        $clicked = self::review(['first', 'second', 'third'])->selectIndex(2)[0];

        $typed = self::review(['first', 'second', 'third']);
        foreach ([new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Down)] as $key) {
            [$typed] = $typed->update($key);
        }

        self::assertSame($typed->selectedIndex(), $clicked->selectedIndex());
        self::assertSame($typed->scroll(), $clicked->scroll(), 'both bodies sit at their top');
    }

    public function testTheClickReturnsTheBodyToItsTopLikeTheArrowsDo(): void
    {
        [$paged] = self::review(['first', 'second', 'third'], long: 2)->update(new KeyMsg(KeyType::PageDown));
        self::assertGreaterThan(0, $paged->scroll(), 'the long patch pages under the keys');

        [$next, $action] = $paged->selectIndex(1);

        self::assertSame(1, $next->selectedIndex());
        self::assertSame(0, $next->scroll(), 'a row click starts the fresh file at its top');
        self::assertNull($action);
    }

    public function testTheClickFromBelowStillClampsToTheLastFile(): void
    {
        [$atLast] = self::review(['first', 'second', 'third'])->selectIndex(2);
        [$next, $action] = $atLast->selectIndex(0);

        self::assertSame(0, $next->selectedIndex(), 'upward clicks move too — the burst is symmetric');
        self::assertNull($action);
    }
}
