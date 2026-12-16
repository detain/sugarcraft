<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context\Pruning;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Context\Pruning\ContextProjector;
use SugarCraft\Code\Context\Pruning\PruneAuthor;
use SugarCraft\Code\Context\Pruning\PruneEntry;
use SugarCraft\Code\Context\Pruning\PruneKind;
use SugarCraft\Code\Context\Pruning\PruneReason;
use SugarCraft\Code\Context\Pruning\ToolResultTrim;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tools\ToolCall;

/**
 * The trim as a projector step: an old, large result in the request is
 * trimmed, the rows the projector was given are not, a ledger prune outranks
 * a trim, and no trim means no change.
 */
final class ContextProjectorToolResultTrimTest extends TestCase
{
    public function testAnOldLargeResultIsTrimmedAndTheProtectedOnesAreNot(): void
    {
        $rows = self::conversation();
        $before = $rows;

        $projected = ContextProjector::new()
            ->withToolResultTrim(ToolResultTrim::new(keepUserTurns: 1))
            ->project($rows, ContextLedger::new())
            ->messages;

        $this->assertCount(count($rows), $projected, 'no row is removed');
        foreach (['c1', 'c2', 'c3'] as $id) {
            $row = $projected[self::indexOf($projected, $id)];
            $this->assertStringContainsString('characters omitted', $row->content(), "{$id} is trimmed");
        }
        $this->assertSame($rows[10], $projected[10], 'c4 is one of the last three assistant rows\' calls: whole');
        $this->assertSame($rows[12], $projected[12], 'c5 is protected: whole');
        $this->assertSame($before, $rows, 'the rows the projector was given are not rewritten');
    }

    public function testATrimKeepsEveryCallPairedWithItsResult(): void
    {
        $projected = ContextProjector::new()
            ->withToolResultTrim(ToolResultTrim::new(keepUserTurns: 1))
            ->project(self::conversation(), ContextLedger::new())
            ->messages;

        foreach ($projected as $index => $row) {
            if ($row instanceof AssistantMessage && $row->toolCalls() !== null) {
                $this->assertInstanceOf(ToolResultMessage::class, $projected[$index + 1]);
                $this->assertSame($row->toolCalls()[0]->id(), $projected[$index + 1]->toolCallId());
            }
        }
    }

    public function testALedgerPruneOutranksATrim(): void
    {
        $rows = self::conversation();
        $ledger = ContextLedger::new()->withPrune(new PruneEntry('c1', PruneKind::Output, PruneReason::Aged, PruneAuthor::Strategy, 100));

        $projected = ContextProjector::new()
            ->withToolResultTrim(ToolResultTrim::new(keepUserTurns: 1))
            ->project($rows, $ledger)
            ->messages;

        $content = $projected[self::indexOf($projected, 'c1')]->content();
        $this->assertStringContainsString('pruned to save context', $content, 'the ledger placeholder stands');
        $this->assertStringNotContainsString('characters omitted', $content, 'and is not trimmed on top');
    }

    public function testWithoutATrimTheRowsProjectUnchanged(): void
    {
        $rows = self::conversation();

        $this->assertSame($rows, ContextProjector::new()->withToolResultTrim(null)->project($rows, ContextLedger::new())->messages);
    }

    /**
     * Turns: P0 A(hi) | P1 then five call/result pairs of 5000 characters, then
     * the answer | P2 A(done). Keeping one turn whole, the results of calls 1
     * to 3 are old enough and not protected; 4 and 5 are within the last three
     * assistant rows, and the first turn is untouched.
     *
     * @return list<\SugarCraft\Code\Messages\Message>
     */
    private static function conversation(): array
    {
        $rows = [new UserMessage('first'), new AssistantMessage('hi'), new UserMessage('work')];
        for ($n = 1; $n <= 5; $n++) {
            $rows[] = new AssistantMessage("calling {$n}", [new ToolCall("c{$n}", 'Read', [])]);
            $rows[] = new ToolResultMessage("c{$n}", str_repeat('x', 5000));
        }
        $rows[] = new UserMessage('active');
        $rows[] = new AssistantMessage('done');

        return $rows;
    }

    /** @param list<\SugarCraft\Code\Messages\Message> $rows */
    private static function indexOf(array $rows, string $callId): int
    {
        foreach ($rows as $index => $row) {
            if ($row instanceof ToolResultMessage && $row->toolCallId() === $callId) {
                return $index;
            }
        }
        self::fail("no result for {$callId}");
    }
}
