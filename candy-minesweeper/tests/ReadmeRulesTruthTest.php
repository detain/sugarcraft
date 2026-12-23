<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Minesweeper\Board;
use SugarCraft\Minesweeper\Cell;

/**
 * candy-minesweeper-STEP-17 clause (020): the how-to-play section gained the
 * two rules that live only in Board's law — revealing a mine ends the game,
 * and a flagged cell never opens. The seat's verification line asked for that
 * rules-vs-Board pin (doc sentence -> test name mapping) in the README-truth
 * guard style of ReadmeInvocationTruthTest and CampaignJargonCensusTest's
 * roster leg; the landing shipped the README half only, so either sentence
 * could rot against src/Board.php without a test noticing.
 *
 * Each rule is pinned from both ends: the sentence must still read the same in
 * README.md, and the law must still hold when re-derived from Board here (so
 * the mapping can never go hollow — a renamed test leaves the behavior
 * pinned, and a changed behavior reddens the doc pointer). The mapping leg
 * then asserts the named shipped tests still exist, which is what makes the
 * doc sentence -> test name link a guard rather than a comment.
 */
final class ReadmeRulesTruthTest extends TestCase
{
    /**
     * Each rule: the README fragments that state it, and the shipped tests
     * that carry it. Fragments are substrings of the how-to-play bold
     * sentences, quoted without the trailing clause so a reworded aside cannot
     * break the pin while a dropped rule always does.
     *
     * @var array<string, array{sentences: list<string>, pins: list<string>}>
     */
    private const RULES = [
        'mine reveal loses' => [
            'sentences' => [
                '**Lose**: revealing a mine ends the game on the spot',
            ],
            'pins' => [
                BoardTest::class . '::testRevealingMineExplodes',
                GameTest::class . '::testUpdateRecordsLossTransition',
                // "the board is graded" — the post-mortem half of the sentence.
                LossBoardGlyphTest::class . '::testLostBoardGradesFlagsAndMissedMines',
            ],
        ],
        'flagged cells block reveal' => [
            'sentences' => [
                '**Flags block reveal**: a flagged cell never opens',
                'and a cascade stops in front of it too',
            ],
            'pins' => [
                BoardTest::class . '::testFlaggedCellCannotReveal',
                GameTest::class . '::testRevealOnFlaggedCellDoesNotArmClock',
            ],
        ],
    ];

    private function readme(): string
    {
        return (string) file_get_contents(__DIR__ . '/../README.md');
    }

    /** The board never draws here, but reveal() still demands a PRNG. */
    private static function rand(): \Closure
    {
        return static fn(int $max): int => 0;
    }

    /**
     * A 4x4 grid whose single mine sits at (3,3): the three cells touching it
     * carry adj=1, the remaining twelve are a zero-adjacent pocket, so a
     * reveal at (0,0) floods the board the way the README's cascade sentence
     * describes.
     *
     * @param list<array{int, int}> $flagged cells to plant a flag on
     */
    private static function pocket(array $flagged = []): Board
    {
        $marks = [];
        foreach ($flagged as [$fx, $fy]) {
            $marks["$fx,$fy"] = true;
        }

        $rows = [];
        for ($y = 0; $y < 4; $y++) {
            $row = [];
            for ($x = 0; $x < 4; $x++) {
                $mine = $x === 3 && $y === 3;
                $adjacent = !$mine && $x >= 2 && $y >= 2 ? 1 : 0;
                $row[] = new Cell($mine, false, isset($marks["$x,$y"]), $adjacent);
            }
            $rows[] = $row;
        }

        return Board::fromRows(4, 4, 1, $rows, true, false, 0, count($flagged));
    }

    public function testBothRulesAreStillSpelledOutInTheReadme(): void
    {
        $readme = $this->readme();
        foreach (self::RULES as $rule => $spec) {
            foreach ($spec['sentences'] as $sentence) {
                self::assertStringContainsString(
                    $sentence,
                    $readme,
                    "the how-to-play rule '{$rule}' left the README — the doc and this Board pin move together"
                );
            }
        }
    }

    public function testEachRuleSentencePointsAtTestsThatStillExist(): void
    {
        foreach (self::RULES as $rule => $spec) {
            foreach ($spec['pins'] as $pin) {
                [$class, $method] = \explode('::', $pin);
                self::assertTrue(
                    \method_exists($class, $method),
                    "the README rule '{$rule}' is mapped to {$pin}, which no longer exists — re-point the sentence"
                );
            }
        }
    }

    public function testRevealingAMineEndsTheBoard(): void
    {
        $safe = self::pocket()->reveal(0, 0, self::rand());
        self::assertFalse($safe->exploded, 'sanity: the pocket flood must not detonate the far mine');

        $boom = self::pocket()->reveal(3, 3, self::rand());
        self::assertTrue($boom->exploded, 'README: "revealing a mine ends the game on the spot"');
    }

    public function testAFlaggedCellNeverOpens(): void
    {
        $board = self::pocket([[0, 0]]);
        $pressed = $board->reveal(0, 0, self::rand());
        self::assertFalse($pressed->cell(0, 0)->revealed, 'README: "a flagged cell never opens"');
        self::assertSame(
            $board,
            $pressed,
            'the press is a no-op on board identity, not a re-marked board'
        );
    }

    public function testACascadeStopsInFrontOfAFlag(): void
    {
        $open = self::pocket()->reveal(0, 0, self::rand());
        self::assertTrue($open->cell(1, 0)->revealed, 'sanity: with no marker the flood reaches (1,0)');
        self::assertTrue($open->cell(0, 2)->revealed, 'sanity: the flood is transitive, not one cell deep');

        $held = self::pocket([[1, 0]])->reveal(0, 0, self::rand());
        self::assertFalse($held->cell(1, 0)->revealed, 'README: "a cascade stops in front of it too"');
        self::assertTrue($held->cell(1, 0)->flagged, 'the held cell keeps its flag through the flood');
        self::assertTrue($held->cell(0, 1)->revealed, 'the flood goes around the held cell');
        self::assertSame(
            $open->revealedCount - 1,
            $held->revealedCount,
            'one flag holds exactly one cell — it does not dam the pocket behind it'
        );
    }
}
