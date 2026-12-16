<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context\Pruning;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\Pruning\CompressionBlock;
use SugarCraft\Code\Context\Pruning\HistoryTurnLimiter;
use SugarCraft\Code\Context\Pruning\PruneAuthor;
use SugarCraft\Code\Context\TurnContextBlock;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tools\ToolCall;

/**
 * history.maxUserTurns: the request carries at most `limit` user turns once
 * the history passes ceil(limit * 1.5), cut in batches so the cut point holds
 * between batches. The rows are a projection; the stored transcript is never
 * touched.
 */
final class HistoryTurnLimiterTest extends TestCase
{
    public function testZeroMeansNoCap(): void
    {
        $rows = self::turns(40);
        $limiter = HistoryTurnLimiter::new();

        $this->assertFalse($limiter->enabled());
        $this->assertSame($rows, $limiter->project($rows));
        $this->assertSame(0, $limiter->dropCount(400));
    }

    public function testANegativeCapIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        HistoryTurnLimiter::new(-1);
    }

    public function testTheThresholdIsCeilingOfOneAndAHalfTimesTheLimit(): void
    {
        $this->assertSame(2, HistoryTurnLimiter::new(1)->threshold());
        $this->assertSame(3, HistoryTurnLimiter::new(2)->threshold());
        $this->assertSame(5, HistoryTurnLimiter::new(3)->threshold());
        $this->assertSame(15, HistoryTurnLimiter::new(10)->threshold());
    }

    public function testNothingIsCutUntilTheThreshold(): void
    {
        $limiter = HistoryTurnLimiter::new(10);

        foreach ([1, 9, 10, 14, 15] as $turns) {
            $this->assertSame(0, $limiter->dropCount($turns), "{$turns} turns stays whole");
        }
    }

    public function testTheFirstCutLandsTheHistoryAtTheLimit(): void
    {
        $limiter = HistoryTurnLimiter::new(10);

        $this->assertSame(6, $limiter->dropCount(16), '16 - 6 = the 10-turn limit');
        $this->assertSame(10, 16 - $limiter->dropCount(16));
    }

    public function testTheCutHoldsAcrossABatchAndMovesOnlyAtTheNextOne(): void
    {
        $limiter = HistoryTurnLimiter::new(10);

        // Every count from 16 to 21 shares one cut, so the prefix stays put.
        foreach (range(16, 21) as $turns) {
            $this->assertSame(6, $limiter->dropCount($turns), "{$turns} turns keeps the same cut");
        }
        $this->assertSame(12, $limiter->dropCount(22), 'the next batch moves the cut');
        $this->assertSame(10, 22 - $limiter->dropCount(22));
    }

    public function testASmallLimitHoldsItsCutToo(): void
    {
        $limiter = HistoryTurnLimiter::new(1);

        $this->assertSame(0, $limiter->dropCount(2));
        $this->assertSame(2, $limiter->dropCount(3));
        $this->assertSame(2, $limiter->dropCount(4));
        $this->assertSame(4, $limiter->dropCount(5));
        $this->assertSame(1, 5 - $limiter->dropCount(5));
    }

    public function testTheProjectionKeepsTheLastLimitTurnsWhole(): void
    {
        $rows = self::turns(16);

        $projected = HistoryTurnLimiter::new(10)->project($rows);

        $this->assertCount(10 * 2, $projected, 'ten turns of two rows each');
        $this->assertSame($rows[12], $projected[0], 'the first kept row is the 7th turn prompt');
        $this->assertSame($rows[31], $projected[19], 'the active turn is kept whole');
    }

    public function testTheProjectionNeverModifiesTheRowsItWasGiven(): void
    {
        $rows = self::turns(16);
        $copy = $rows;

        HistoryTurnLimiter::new(10)->project($rows);

        $this->assertSame($copy, $rows);
    }

    public function testAnUncutHistoryComesBackUnchanged(): void
    {
        $rows = self::turns(12);

        $this->assertSame($rows, HistoryTurnLimiter::new(10)->project($rows));
    }

    public function testAToolCallIsNeverSeparatedFromItsResult(): void
    {
        $rows = [];
        for ($turn = 0; $turn < 16; $turn++) {
            $rows[] = new UserMessage("prompt {$turn}");
            $rows[] = new AssistantMessage("calling {$turn}", [new ToolCall("c{$turn}", 'Bash', [])]);
            $rows[] = new ToolResultMessage("c{$turn}", "output {$turn}");
            $rows[] = new AssistantMessage("done {$turn}");
        }

        $projected = HistoryTurnLimiter::new(10)->project($rows);

        foreach ($projected as $index => $row) {
            if ($row instanceof AssistantMessage && $row->toolCalls() !== null) {
                $this->assertInstanceOf(ToolResultMessage::class, $projected[$index + 1], 'the result follows its call');
            }
        }
        $this->assertInstanceOf(UserMessage::class, $projected[0], 'the request opens on a prompt');
    }

    public function testThePreludeBeforeTheFirstPromptIsKept(): void
    {
        $prelude = [new AssistantMessage('session note')];
        $rows = [...$prelude, ...self::turns(16)];

        $projected = HistoryTurnLimiter::new(10)->project($rows);

        $this->assertSame($prelude[0], $projected[0]);
        $this->assertCount(1 + 10 * 2, $projected);
    }

    public function testAConversationSummaryIsPinnedAndDoesNotCountAsATurn(): void
    {
        $block = new CompressionBlock(
            id: 1,
            keepFromToolCallId: 'c0',
            summary: 'earlier work',
            compressedTokens: 100,
            summaryTokens: 10,
            by: PruneAuthor::Model,
        );
        $summary = $block->summaryRow();
        $rows = [$summary, ...self::turns(16)];

        $projected = HistoryTurnLimiter::new(10)->project($rows);

        $this->assertSame($summary, $projected[0], 'the summary stands in for dropped rows and stays');
        $this->assertCount(1 + 10 * 2, $projected, 'ten turns kept, not nine');
    }

    public function testATurnContextRowBelongsToItsTurnAndIsNotATurnStart(): void
    {
        $rows = [];
        foreach (self::turns(16) as $row) {
            $rows[] = $row;
            if ($row instanceof AssistantMessage) {
                $rows[] = new UserMessage(TurnContextBlock::FENCE . "\nstate\n" . TurnContextBlock::FENCE);
            }
        }

        $projected = HistoryTurnLimiter::new(10)->project($rows);
        $turnStarts = array_filter(
            $projected,
            static fn (TypedMessage $m): bool => $m instanceof UserMessage && !TurnContextBlock::isTurnContext($m),
        );

        $this->assertCount(10, $turnStarts, 'exactly the limit of real prompts survive');
    }

    /** @return list<TypedMessage> $count turns of a prompt and one answer */
    private static function turns(int $count): array
    {
        $rows = [];
        for ($turn = 0; $turn < $count; $turn++) {
            $rows[] = new UserMessage("prompt {$turn}");
            $rows[] = new AssistantMessage("answer {$turn}");
        }

        return $rows;
    }
}
