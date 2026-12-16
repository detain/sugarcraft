<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context\Pruning;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\Pruning\HeadTailClip;
use SugarCraft\Code\Context\Pruning\ToolResultTrim;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tools\ToolCall;

/**
 * contextPruning.toolResult*: which old, large results the projection trims,
 * and how. The stored rows are never touched; only the request is.
 */
final class ToolResultTrimTest extends TestCase
{
    public function testTheDefaultsLeaveSmallSessionsAlone(): void
    {
        $trim = ToolResultTrim::new();

        $this->assertTrue($trim->enabled());
        $this->assertSame(10, $trim->keepUserTurns);
        $this->assertSame(4000, $trim->minChars);
        $this->assertSame(0, $trim->placeholderChars, 'the placeholder is off by default');
    }

    public function testZeroKeepTurnsTurnsTheTrimOff(): void
    {
        $trim = ToolResultTrim::new(keepUserTurns: 0);

        $this->assertFalse($trim->enabled());
        $this->assertSame([], $trim->eligible(self::conversation(5, 9000)));
    }

    public function testInvalidValuesAreRefused(): void
    {
        foreach ([
            [-1, 4000, 0],
            [10, 0, 0],
            [10, 4000, -1],
        ] as [$keep, $min, $placeholder]) {
            try {
                ToolResultTrim::new($keep, $min, $placeholder);
                $this->fail("expected refusal for {$keep}, {$min}, {$placeholder}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOnlyResultsOlderThanTheKeptTurnsAreEligible(): void
    {
        // Five turns; keep the last two whole. The first turn is protected and
        // the last two are within the window, so only turns 1 and 2 qualify.
        $rows = self::conversation(5, 9000);

        $eligible = ToolResultTrim::new(keepUserTurns: 2)->eligible($rows);

        $this->assertSame(['c1' => true, 'c2' => true], $eligible);
    }

    public function testTheLastThreeAssistantRowsAreNeverEligible(): void
    {
        // One long turn of five calls after the first prompt, then the active
        // prompt. The last three assistant rows are c4, c5 and the final answer,
        // so c4 and c5 stay whole; c1 to c3 are old enough and not protected.
        $rows = [new UserMessage('first'), new AssistantMessage('hi')];
        $rows[] = new UserMessage('work');
        for ($n = 1; $n <= 5; $n++) {
            $rows[] = new AssistantMessage("calling {$n}", [new ToolCall("c{$n}", 'Read', [])]);
            $rows[] = new ToolResultMessage("c{$n}", str_repeat('x', 9000));
        }
        $rows[] = new UserMessage('active');
        $rows[] = new AssistantMessage('done');

        $eligible = ToolResultTrim::new(keepUserTurns: 1)->eligible($rows);

        $this->assertSame(['c1' => true, 'c2' => true, 'c3' => true], $eligible);
    }

    public function testTheFirstTurnIsNeverEligible(): void
    {
        $rows = self::conversation(3, 9000);

        $eligible = ToolResultTrim::new(keepUserTurns: 1)->eligible($rows);

        $this->assertArrayNotHasKey('c0', $eligible, 'the first user message\'s turn stays whole');
    }

    public function testAResultWithNoRecordedCallIsNeverEligible(): void
    {
        // The orphan sits in an old turn that would otherwise qualify, so only
        // the missing call keeps it out.
        $rows = [
            new UserMessage('a'),
            new AssistantMessage('one'),
            new UserMessage('b'),
            new AssistantMessage('two'),
            new ToolResultMessage('orphan', str_repeat('x', 9000)),
            new UserMessage('c'),
            new AssistantMessage('three'),
            new AssistantMessage('four'),
            new UserMessage('d'),
            new AssistantMessage('five'),
        ];

        $this->assertSame([], ToolResultTrim::new(keepUserTurns: 1)->eligible($rows));
    }

    public function testAShortConversationHasNothingEligible(): void
    {
        $this->assertSame([], ToolResultTrim::new()->eligible(self::conversation(2, 9000)));
    }

    public function testAResultUnderTheMinimumIsLeftAsTheSameObject(): void
    {
        $result = new ToolResultMessage('c1', str_repeat('x', 4000));

        $this->assertSame($result, ToolResultTrim::new()->trimmed($result));
    }

    public function testALargeResultKeepsItsHeadAndTailAndCallId(): void
    {
        $content = str_repeat('a', 3000) . str_repeat('b', 3000);
        $result = new ToolResultMessage('c9', $content, true);

        $trimmed = ToolResultTrim::new()->trimmed($result, 'Read');

        $this->assertSame('c9', $trimmed->toolCallId());
        $this->assertTrue($trimmed->isError(), 'an error stays an error');
        $this->assertSame(
            HeadTailClip::apply($content, ToolResultTrim::HEAD_CHARS, ToolResultTrim::TAIL_CHARS),
            $trimmed->content(),
        );
        $this->assertStringStartsWith(str_repeat('a', ToolResultTrim::HEAD_CHARS), $trimmed->content());
        $this->assertStringEndsWith(str_repeat('b', ToolResultTrim::TAIL_CHARS), $trimmed->content());
        $this->assertStringContainsString('characters omitted', $trimmed->content());
    }

    public function testPastThePlaceholderThresholdTheResultBecomesOneNamedLine(): void
    {
        $result = new ToolResultMessage('c9', str_repeat('x', 5000));

        $trimmed = ToolResultTrim::new(placeholderChars: 3000)->trimmed($result, 'Bash');

        $this->assertSame('[Bash output of 5000 characters elided to save context]', $trimmed->content());
    }

    public function testAResultWithAnImageIsNeverTrimmed(): void
    {
        $result = new ToolResultMessage('c9', str_repeat('x', 9000), false, 'png-bytes', 'image/png');

        $this->assertSame($result, ToolResultTrim::new()->trimmed($result));
    }

    public function testTheTrimmedContentIsTheSameForTheSameRowsEveryTime(): void
    {
        $rows = self::conversation(5, 9000);
        $trim = ToolResultTrim::new(keepUserTurns: 2);

        $this->assertSame($trim->eligible($rows), $trim->eligible($rows));
        $this->assertSame(
            $trim->trimmed($rows[2])->content(),
            $trim->trimmed($rows[2])->content(),
        );
    }

    /** $turns turns: a prompt, a call, its result of $size characters, and an answer. */
    private static function conversation(int $turns, int $size): array
    {
        $rows = [];
        for ($t = 0; $t < $turns; $t++) {
            $rows[] = new UserMessage("prompt {$t}");
            $rows[] = new AssistantMessage("calling {$t}", [new ToolCall("c{$t}", 'Read', [])]);
            $rows[] = new ToolResultMessage("c{$t}", str_repeat('x', $size));
            $rows[] = new AssistantMessage("answer {$t}");
        }

        return $rows;
    }
}
