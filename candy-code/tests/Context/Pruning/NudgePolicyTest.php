<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context\Pruning;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Context\Pruning\ContextProjector;
use SugarCraft\Code\Context\Pruning\LedgerDelta;
use SugarCraft\Code\Context\Pruning\NudgePolicy;
use SugarCraft\Code\Context\Pruning\PruneAuthor;
use SugarCraft\Code\Context\Pruning\PruneEntry;
use SugarCraft\Code\Context\Pruning\PruneKind;
use SugarCraft\Code\Context\Pruning\PruneReason;
use SugarCraft\Code\Context\Pruning\PruningPolicy;
use SugarCraft\Code\Context\Pruning\PruningMode;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tools\ToolCall;

/**
 * Roadmap 3.B-4 (DCP §13.2 E / §4.7): the context-management reminder is
 * ANCHORED on one tool result or prompt and re-rendered there — never on an
 * assistant row, never moving along the tail — added only in `auto`, past the
 * minimum, spaced by the frequency, and cleared after the model managed its
 * context (the cooldown).
 */
final class NudgePolicyTest extends TestCase
{
    public function testNothingIsDueBelowTheMinimumOrOutsideAuto(): void
    {
        $rows = self::steps(3);

        $this->assertTrue(NudgePolicy::new()->decide(NudgePolicy::new()->minContextTokens, $rows, self::auto())->isEmpty());
        $this->assertTrue(NudgePolicy::new()->decide(200_000, $rows, self::auto()->withMode(PruningMode::Manual))->isEmpty(), 'manual: the person manages');
        $this->assertTrue(NudgePolicy::new()->decide(200_000, $rows, ContextLedger::new())->isEmpty(), 'a ledger no host keeps');
    }

    public function testATurnsPromptGetsTheTurnNudge(): void
    {
        $rows = [...self::steps(3), new UserMessage('next task')];

        $delta = NudgePolicy::new()->decide(150_000, $rows, self::auto());

        $this->assertSame([ContextLedger::userRowKey('next task', 1) => NudgePolicy::KIND_TURN], $delta->nudges);
    }

    public function testALongRunGetsTheIterationNudgeOnItsNewestResult(): void
    {
        $this->assertTrue(NudgePolicy::new()->decide(150_000, self::steps(9), self::auto())->isEmpty(), 'nine results is not yet a long run');

        $delta = NudgePolicy::new()->decide(150_000, self::steps(10), self::auto());
        $this->assertSame(['c10' => NudgePolicy::KIND_ITERATION], $delta->nudges);
    }

    public function testPastTheMaximumTheNewestRowGetsTheLimitNudge(): void
    {
        $delta = NudgePolicy::new()->decide(NudgePolicy::new()->maxContextTokens + 1, self::steps(2), self::auto());

        $this->assertSame(['c2' => NudgePolicy::KIND_LIMIT], $delta->nudges);
    }

    public function testAnchorsAreSpacedByTheFrequency(): void
    {
        $ledger = self::auto()->withNudge('c8', NudgePolicy::KIND_ITERATION);

        $this->assertTrue(NudgePolicy::new()->decide(200_000, self::steps(12), $ledger)->isEmpty(), 'four rows since the last anchor');
        $this->assertSame(['c13' => NudgePolicy::KIND_LIMIT], NudgePolicy::new()->decide(200_000, self::steps(13), $ledger)->nudges, 'five');
    }

    public function testASuccessfulPruneStartsTheCooldown(): void
    {
        $ledger = self::auto()->withNudge('c1', NudgePolicy::KIND_ITERATION);
        $managed = [
            ...self::steps(12),
            new AssistantMessage('', [new ToolCall('p1', 'Prune', ['targets' => []])]),
            new ToolResultMessage('p1', 'Pruned 3 outputs'),
        ];

        $delta = NudgePolicy::new()->decide(200_000, $managed, $ledger);
        $this->assertTrue($delta->clearNudges);
        $this->assertSame([], $delta->nudges);
        $this->assertSame([], $ledger->apply($delta)->nudges);

        $failed = [...\array_slice($managed, 0, -1), new ToolResultMessage('p1', 'Error: nothing was pruned.', true)];
        $this->assertFalse(NudgePolicy::new()->decide(200_000, $failed, $ledger)->clearNudges, 'a refused call managed nothing');
    }

    public function testTheProjectionRendersAnAnchorOnItsRowOnlyAndStripsAnEcho(): void
    {
        $rows = [...self::steps(2), new AssistantMessage('Noted. ' . NudgePolicy::text(NudgePolicy::KIND_TURN))];
        $ledger = self::auto()->withNudge('c1', NudgePolicy::KIND_ITERATION);

        $projected = ContextProjector::new()->withRefTags()->project($rows, $ledger)->messages;
        $again = ContextProjector::new()->withRefTags()->project([...$rows, new UserMessage('more')], $ledger)->messages;

        $this->assertStringEndsWith(NudgePolicy::text(NudgePolicy::KIND_ITERATION), $projected[2]->content(), 'on the anchored result');
        $this->assertStringNotContainsString(NudgePolicy::OPEN, $projected[4]->content(), 'not on the next one');
        $this->assertSame('Noted. ', $projected[5]->content(), 'an echoed reminder is stripped from the model\'s own text');
        $this->assertSame(serialize($projected), serialize(\array_slice($again, 0, 6)), 'the anchored bytes do not move');
    }

    public function testAnchorsSurviveTheStoreAndTheFrame(): void
    {
        $ledger = self::auto()->withNudge('c1', NudgePolicy::KIND_LIMIT);
        $this->assertSame(['c1' => 'limit'], ContextLedger::fromArray(json_decode((string) json_encode($ledger->toArray()), true))->nudges);
        $this->assertSame([], ContextLedger::fromArray(['nudges' => ['c1' => 'bogus']])->nudges, 'an unknown kind is dropped');

        $delta = LedgerDelta::fromArray(LedgerDelta::new()->withNudgesCleared()->withNudge('c2', 'turn')->toArray());
        $this->assertTrue($delta->clearNudges);
        $this->assertSame(['c2' => 'turn'], $ledger->apply($delta)->nudges);
        $this->assertSame([], ContextLedger::new()->toArray()['nudges'] ?? [], 'a ledger without anchors keeps its stored shape');
    }

    public function testTheTextsAreFixedAndWrapped(): void
    {
        foreach ([NudgePolicy::KIND_TURN, NudgePolicy::KIND_ITERATION, NudgePolicy::KIND_LIMIT] as $kind) {
            $this->assertTrue(NudgePolicy::isKind($kind));
            $this->assertStringStartsWith(NudgePolicy::OPEN . "\n", NudgePolicy::text($kind));
            $this->assertStringEndsWith("\n" . NudgePolicy::CLOSE, NudgePolicy::text($kind));
            $this->assertStringContainsString('Prune', NudgePolicy::text($kind));
        }
        $this->assertSame('', NudgePolicy::text('nope'));
        $this->assertSame('x', NudgePolicy::appendTo('x', 'nope'));
    }

    /**
     * The limits are a share of the point where automatic compaction fires, not
     * fixed figures: at the default 200K cap the strong reminder comes past
     * 180K, just before compaction, where the old fixed 120K put it on every
     * anchor of the last 80K tokens.
     */
    public function testTheLimitsAreAShareOfTheCompactionPoint(): void
    {
        $policy = NudgePolicy::forCompactionAt(200_000);
        $this->assertSame([120_000, 180_000], [$policy->minContextTokens, $policy->maxContextTokens]);
        $this->assertEquals($policy, NudgePolicy::new(), 'the default policy is the default compaction point\'s');
        $this->assertSame(CompactorConfig::DEFAULT_COMPACTION_TOKENS, 200_000, 'fixture: the default cap');

        $this->assertSame(
            [NudgePolicy::KIND_TURN],
            array_values(NudgePolicy::new()->decide(150_000, [...self::steps(3), new UserMessage('next task')], self::auto())->nudges),
            'at 150K a prompt gets the soft reminder, not the "manage it NOW" one',
        );

        $raised = CompactorConfig::fromSettings(['compaction.autoTokens' => 400_000])->nudgePolicy();
        $this->assertSame([240_000, 360_000], [$raised->minContextTokens, $raised->maxContextTokens], 'they move with compaction.autoTokens');

        $window = CompactorConfig::new()->nudgePolicy(128_000);
        $this->assertSame(108_800, CompactorConfig::new()->backgroundCompactionTokenThreshold(128_000), 'fixture: 85% of a small window is below the cap');
        $this->assertSame([65_280, 97_920], [$window->minContextTokens, $window->maxContextTokens], 'on a small window the percentage tier is the point');

        $uncapped = CompactorConfig::fromSettings(['compaction.autoTokens' => 0])->nudgePolicy();
        $this->assertEquals(NudgePolicy::new(), $uncapped, 'no cap and no window: the default point');
    }

    /** A configured limit wins, and one half set alone never cancels the reminders. */
    public function testAConfiguredLimitWinsAndOneHalfAloneStaysOrdered(): void
    {
        $both = CompactorConfig::fromSettings(['contextPruning.minContextTokens' => 40_000, 'contextPruning.maxContextTokens' => 90_000])->nudgePolicy(1_000_000);
        $this->assertSame([40_000, 90_000], [$both->minContextTokens, $both->maxContextTokens]);

        $lowMax = CompactorConfig::fromSettings(['contextPruning.maxContextTokens' => 50_000])->nudgePolicy();
        $this->assertSame([50_000, 50_000], [$lowMax->minContextTokens, $lowMax->maxContextTokens], 'the derived minimum comes down to the configured maximum');

        $highMin = CompactorConfig::fromSettings(['contextPruning.minContextTokens' => 190_000])->nudgePolicy();
        $this->assertSame([190_000, 190_000], [$highMin->minContextTokens, $highMin->maxContextTokens], 'the derived maximum goes up to the configured minimum');
    }

    /**
     * A reminder the model cannot act on only buys refused `Prune` calls. With
     * every output small, protected or already pruned there is nothing worth a
     * prune, so nothing is added however full the context is.
     */
    public function testNothingIsDueWhenNothingIsLeftWorthPruning(): void
    {
        $over = NudgePolicy::new()->maxContextTokens + 1;

        $this->assertTrue(NudgePolicy::new()->decide($over, self::steps(12, 400), self::auto())->isEmpty(), 'twelve small outputs are not worth a prune');
        $this->assertTrue(NudgePolicy::new()->decide($over, self::steps(12, 100_000, 'Edit'), self::auto())->isEmpty(), 'protected outputs cannot be pruned');
        $this->assertTrue(NudgePolicy::new()->decide($over, self::steps(12, 100_000, 'Prune'), self::auto())->isEmpty(), 'nor can Prune\'s own');

        $pruned = self::auto();
        for ($i = 1; $i <= 12; $i++) {
            $pruned = $pruned->withPrune(new PruneEntry("c{$i}", PruneKind::Output, PruneReason::Done, PruneAuthor::Model, 25_000));
        }
        $this->assertTrue(NudgePolicy::new()->decide($over, self::steps(12), $pruned)->isEmpty(), 'already pruned outputs do not count');

        $this->assertSame(['c12' => NudgePolicy::KIND_LIMIT], NudgePolicy::new()->decide($over, self::steps(12), self::auto())->nudges, 'control: the same steps unpruned are nudged');
        $this->assertSame(
            PruningPolicy::MIN_FREED_TOKENS,
            20_000,
            'fixture: one 100,000-byte output is over the bar, and twelve 400-byte ones are under it',
        );
    }

    /**
     * After a refused `Prune` (the measured session's "nothing was pruned"),
     * the reminder waits for new output to arrive before it asks again.
     */
    public function testAFailedPruneHoldsTheReminderUntilNewOutputArrives(): void
    {
        $over = NudgePolicy::new()->maxContextTokens + 1;
        $refused = [
            ...self::steps(12),
            new AssistantMessage('', [new ToolCall('p1', 'Prune', ['targets' => [['ref' => 'r1']]])]),
            new ToolResultMessage('p1', 'Error: nothing was pruned. Skipped: r1 (protected: Edit)', true),
        ];
        $this->assertTrue(NudgePolicy::new()->decide($over, $refused, self::auto())->isEmpty());

        $more = $refused;
        for ($i = 13; $i <= 12 + NudgePolicy::ITERATION_THRESHOLD; $i++) {
            $more[] = new AssistantMessage('', [new ToolCall("c{$i}", 'Read', ['file_path' => "{$i}.php"])]);
            $more[] = new ToolResultMessage("c{$i}", str_repeat('y', 4_000));
            $held = NudgePolicy::new()->decide($over, $more, self::auto());
            if ($i < 12 + NudgePolicy::ITERATION_THRESHOLD) {
                $this->assertTrue($held->isEmpty(), "held after {$i}");
            }
        }
        $this->assertSame([NudgePolicy::KIND_LIMIT], array_values($held->nudges), 'enough new output: the reminder is due again');
    }

    private static function auto(): ContextLedger
    {
        return ContextLedger::new()->withDefaultMode(PruningMode::Auto);
    }

    /**
     * A prompt and then $results one-call `Read` steps, c1…cN, each result
     * $bytes long — by default one is already enough to be worth pruning
     * ({@see PruningPolicy::MIN_FREED_TOKENS}).
     *
     * @return list<TypedMessage>
     */
    private static function steps(int $results, int $bytes = 100_000, string $tool = 'Read'): array
    {
        $rows = [new UserMessage('go')];
        for ($i = 1; $i <= $results; $i++) {
            $rows[] = new AssistantMessage('', [new ToolCall("c{$i}", $tool, ['file_path' => "{$i}.php"])]);
            $rows[] = new ToolResultMessage("c{$i}", "contents {$i}\n" . str_repeat('x', $bytes));
        }

        return $rows;
    }
}
