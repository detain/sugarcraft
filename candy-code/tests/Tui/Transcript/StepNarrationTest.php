<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Transcript;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Message;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Transcript\StepNarration;

/**
 * The law for the model's prose between tool calls: which rows of a history
 * the person reads, shared by the painter, the activity runs, the row walk
 * and the export surfaces.
 *
 * @internal
 */
final class StepNarrationTest extends TestCase
{
    private static function step(string $prose, string $stepId, ?string $thought = null): Message
    {
        return Message::assistant($prose, null, $thought)
            ->withToolCalls([new ToolCall('Write', [], $stepId . '_call')])
            ->withStepId($stepId)
            ->withUserVisible(false);
    }

    private static function tool(string $id, ?string $stepId = null): Message
    {
        $row = Message::assistant('')->withToolResults([ToolResult::ok('Write', 'ok', $id)]);

        return $stepId === null ? $row : $row->withStepId($stepId);
    }

    public function testAHiddenStepRowWithProseIsPainted(): void
    {
        $row = self::step('First I will create the config file.', 's_x_1');

        self::assertTrue(StepNarration::isSettled($row));
        self::assertTrue(StepNarration::painted($row));
    }

    public function testRowsThatAreNotTheModelsStepProseStayHidden(): void
    {
        foreach ([
            'empty step row' => self::step('', 's_x_1'),
            'whitespace step row' => self::step("  \n", 's_x_1'),
            'compaction summary (no step id)' => Message::assistant('Summary of the earlier turns.')->withUserVisible(false),
            'hidden harness prompt' => Message::user('<turn-context>now</turn-context>')->withUserVisible(false),
            'hidden summary request' => Message::user('Summarize what you did.')->withUserVisible(false)->withStepId('s_x_2'),
            'error row' => self::step('boom', 's_x_1')->withError(),
            'hidden tool row' => self::tool('c1', 's_x_1')->withUserVisible(false),
        ] as $label => $row) {
            self::assertFalse(StepNarration::isSettled($row), $label);
            self::assertFalse(StepNarration::painted($row), $label);
        }
    }

    public function testACompactedStepRowIsStillPainted(): void
    {
        // Compaction marks the rows it condensed UI-only; the person still
        // reads the conversation as it happened.
        $row = self::step('Config written.', 's_x_2')->withUiOnly();

        self::assertTrue(StepNarration::isSettled($row));
    }

    public function testTheLiveRowIsDisplayOnlyAndRecognized(): void
    {
        $live = StepNarration::liveRow('Checking the clock. ');

        self::assertTrue(StepNarration::isLive($live));
        self::assertTrue($live->uiOnly, 'the model never reads it: its settled step row carries the words');
        self::assertTrue($live->userVisible);
        self::assertSame('Checking the clock. ', $live->content);
        self::assertFalse(StepNarration::isSettled($live));
        self::assertTrue(StepNarration::isModelWords($live));
        self::assertSame([], Message::agentVisible([$live]));
        self::assertFalse(StepNarration::isLive(Message::assistant('local reply')->withUiOnly()));
    }

    public function testModelWordsAreUiOnlyRowsCarryingAStepId(): void
    {
        self::assertTrue(StepNarration::isModelWords(Message::assistant('One more write.')->withUiOnly()->withStepId('s_x_3')));
        self::assertFalse(StepNarration::isModelWords(Message::assistant('/help output')->withUiOnly()), 'an app row carries no step id');
        self::assertFalse(StepNarration::isModelWords(Message::assistant('reply')->withStepId('s_x_3')), 'not UI-only: an ordinary reply');
        self::assertFalse(StepNarration::isModelWords(Message::assistant('boom')->withUiOnly()->withStepId('s_x_3')->withError()));
    }

    public function testWithLiveAddsARowOnlyForProse(): void
    {
        $history = [Message::user('go')];

        self::assertSame($history, StepNarration::withLive($history, " \n"));
        $with = StepNarration::withLive($history, 'Reading it.');
        self::assertCount(2, $with);
        self::assertTrue(StepNarration::isLive($with[1]));
    }

    public function testWithoutLiveDropsOnlyLiveRowsInTheWindow(): void
    {
        $older = StepNarration::liveRow('an older failed turn');
        $history = [
            $older,
            Message::user('go'),
            StepNarration::liveRow('one'),
            self::tool('c1'),
            Message::assistant('local')->withUiOnly(),
            StepNarration::liveRow('two'),
        ];

        $out = StepNarration::withoutLive($history, 2);

        self::assertSame([$older, $history[1], $history[3], $history[4]], $out);
    }

    public function testPaintedRowsKeepsNarrationAndDropsHarnessRows(): void
    {
        $history = [
            Message::user('write the files'),
            self::step('First I will create the config file.', 's_x_1'),
            self::tool('w1', 's_x_1'),
            Message::user('<turn-context>')->withUserVisible(false),
            self::step('Config written. Now the two sources.', 's_x_2'),
            self::tool('w2', 's_x_2'),
            Message::assistant('All three files are written.')->withStepId('s_x_3'),
        ];

        self::assertSame([0, 1, 2, 4, 5, 6], array_keys(StepNarration::paintedRows($history)));
    }

    public function testAStoppedTurnsReplyCopyPaintsTheLastStepsProseOnce(): void
    {
        foreach (['stamped' => 's_x_2', 'settled before the stamp' => null] as $label => $stamp) {
            $copy = Message::assistant('One more write.')->withUiOnly()->withStepId($stamp);
            $history = [
                Message::user('go'),
                self::step('Looking.', 's_x_1'),
                self::tool('w1', 's_x_1'),
                self::step('One more write.', 's_x_2'),
                self::tool('w2', 's_x_2'),
                $copy,
                Message::notice('Stopped at the step ceiling.'),
            ];

            self::assertSame([0, 1, 2, 4, 5, 6], array_keys(StepNarration::paintedRows($history)), $label);
        }
    }

    public function testANarrationIsNotDroppedForDifferentWordsOrAnOrdinaryReply(): void
    {
        $history = [
            self::step('Looking.', 's_x_1'),
            self::tool('w1', 's_x_1'),
            Message::assistant('Something else.')->withUiOnly(),
            self::step('Done looking.', 's_x_2'),
            self::tool('w2', 's_x_2'),
            Message::assistant('Done looking.')->withStepId('s_x_3'),
        ];

        self::assertSame([0, 1, 2, 3, 4, 5], array_keys(StepNarration::paintedRows($history)));
    }

    public function testTheOverflowRescuesShortenedCopyIsNotPaintedBesideItsOriginal(): void
    {
        $original = self::step('The full narration of this step.', 's_x_1')->withUiOnly();
        $copy = self::step('The full… [shortened]', 's_x_1');

        self::assertSame([0, 2], array_keys(StepNarration::paintedRows([$original, $copy, self::tool('w1', 's_x_1')])));
    }

    public function testPaintedRowsIsIdempotent(): void
    {
        $history = [
            self::step('Looking.', 's_x_1'),
            self::tool('w1', 's_x_1'),
            Message::assistant('Looking.')->withUiOnly()->withStepId('s_x_1'),
        ];
        $once = StepNarration::paintedRows($history);

        self::assertSame($once, StepNarration::paintedRows($once));
    }

    public function testSettleReplacesTheTurnsLiveRowsWithItsStepRecords(): void
    {
        $live = StepNarration::liveRow('First the config.');
        $shown = self::tool('w1');
        $reply = Message::assistant('All done.')->withStepId('s_x_2')->withTurnTranscript([
            self::step('First the config.', 's_x_1'),
            self::tool('w1', 's_x_1'),
        ]);

        [$history, $settled] = StepNarration::settle([Message::user('go'), $live, $shown], $reply);

        self::assertSame([], array_filter($history, StepNarration::isLive(...)), 'no live row survives the settle');
        $painted = array_values(StepNarration::paintedRows([...$history, $settled]));
        self::assertSame(['go', 'First the config.', 'All done.'], array_values(array_filter(
            array_map(static fn(Message $m): string => $m->content, $painted),
            static fn(string $c): bool => $c !== '',
        )), 'the prose is painted exactly once, from the settled step row');
        self::assertFalse($settled->uiOnly);
        self::assertSame('s_x_2', $settled->stepId);
    }

    public function testSettleWithoutATranscriptKeepsTheLiveRows(): void
    {
        $live = StepNarration::liveRow('Checking the clock.');
        $failure = Message::assistant('[error: connection reset]')->withError();

        [$history, $settled] = StepNarration::settle([Message::user('go'), $live, self::tool('c1')], $failure);

        self::assertSame($live, $history[1], 'the only record of what the person read stays');
        self::assertSame($failure, $settled);
    }

    public function testSettleStampsAStoppedTurnsReplyCopyWithItsStep(): void
    {
        $reply = Message::assistant('One more write.')->withTurnTranscript([
            self::step('Looking.', 's_x_1'),
            self::tool('w1', 's_x_1'),
            self::step('One more write.', 's_x_2'),
            self::tool('w2', 's_x_2'),
        ]);

        [, $settled] = StepNarration::settle([Message::user('go')], $reply);

        self::assertTrue($settled->uiOnly, 'still never sent twice');
        self::assertSame('s_x_2', $settled->stepId);
        self::assertTrue(StepNarration::isModelWords($settled), 'it wears the model\'s label, not local');
    }

    public function testSettleLeavesACopyWhoseWordsDifferUnstamped(): void
    {
        $reply = Message::assistant('Something else.')->withTurnTranscript([
            self::step('', 's_x_1'),
            self::tool('w1', 's_x_1'),
        ]);

        [, $settled] = StepNarration::settle([Message::user('go')], $reply);

        self::assertTrue($settled->uiOnly);
        self::assertNull($settled->stepId);
    }

    /**
     * A transcript saved before {@see StepNarration::settle()} stamped a
     * stopped turn's reply copy holds that copy with no step id. It reads as
     * app-written - the shape an echo is written in by design - so it keeps
     * painting under `local` when it replays. That is the accepted compat,
     * stated where the law lives; this pins both sides so a future loader
     * cannot silently reinterpret stored bytes.
     */
    public function testACopySavedBeforeTheStampKeepsTheAppLabelOnReplay(): void
    {
        $saved = Message::assistant('I checked the tests first.')->withUiOnly();

        $revived = Message::fromArray(json_decode((string) json_encode($saved), true));
        self::assertNull($revived->stepId, 'the loaders must not mint a step id the save never carried');
        self::assertTrue($revived->uiOnly);
        self::assertTrue($revived->userVisible);
        self::assertFalse(StepNarration::isModelWords($revived));
        self::assertTrue($revived->uiOnly && !StepNarration::isModelWords($revived),
            'src/Renderer.php reads this expression as the `local` label - the stale copy wears it');

        $stamped = $revived->withStepId('s_x_1');
        self::assertTrue(StepNarration::isModelWords($stamped),
            'the same row with the mark a post-collapse settle would leave wears the assistant label');
    }
}
