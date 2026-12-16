<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Context\ContextAnchor;
use SugarCraft\Code\Context\ContextWindow;
use SugarCraft\Code\Context\IdleCompactionPolicy;
use SugarCraft\Code\Host\ContextMeter;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Usage;
use SugarCraft\Code\Util\TokenEstimate;

/**
 * O-2c: {@see ContextMeter} is the context arithmetic `Chat` used to own —
 * the raw proxy, the wire, the anchored occupancy and the window —
 * lifted out so a headless host measures a session exactly as the TUI does.
 * These cases pin the arithmetic itself and that `Chat` reads the meter its
 * workspace registered rather than a private copy.
 */
final class ContextMeterTest extends TestCase
{
    public function testTheRawProxyIsScriptWeightedTextPlusTenPerSentMessage(): void
    {
        $history = [Message::user('hello world'), Message::assistant('a reply of some length')];

        $expected = TokenEstimate::ofText('hello world') + 10 + TokenEstimate::ofText('a reply of some length') + 10;

        self::assertSame($expected, ContextMeter::new()->rawTokens($history));
    }

    public function testAUiOnlyRowOccupiesNoneOfTheWindow(): void
    {
        $meter = ContextMeter::new();
        $sent = [Message::user('hello world')];

        self::assertSame(
            $meter->rawTokens($sent),
            $meter->rawTokens([...$sent, Message::assistant(str_repeat('x', 4000))->withUiOnly()]),
        );
    }

    public function testAttachmentsCountFilesByTextAndImagesAtTheFlatEstimate(): void
    {
        $meter = ContextMeter::new();
        $bare = Message::user('see attached');
        $file = $bare->attachFile('a.txt', str_repeat('word ', 200));
        $image = $bare->attachImage('a.png', 'PNGBYTES', 'image/png');
        $uncaptured = $bare->attachImage('b.png');

        self::assertSame($meter->rawTokens([$bare]) + TokenEstimate::ofText(str_repeat('word ', 200)), $meter->rawTokens([$file]));
        self::assertSame($meter->rawTokens([$bare]) + ContextMeter::IMAGE_ATTACHMENT_TOKEN_ESTIMATE, $meter->rawTokens([$image]));
        self::assertSame($meter->rawTokens([$bare]), $meter->rawTokens([$uncaptured]), 'an attachment whose bytes were not captured is not inlined');
    }

    public function testTheWireCountsToolArgumentsSkipsHiddenRowsAndDropsPrunes(): void
    {
        $meter = ContextMeter::new();
        $arguments = ['content' => str_repeat('x', 4_000)];
        $history = [
            Message::user('hi'),
            new Message(Role::Assistant, 'done', time(), toolCalls: [new ToolCall('Write', $arguments)]),
            Message::assistant(str_repeat('y', 40_000))->withUiOnly(true),
        ];
        $withArguments = $meter->rawTokens($history) + TokenEstimate::ofText((string) json_encode($arguments));

        self::assertSame($withArguments, $meter->wireTokens($history), 'content plus the argument JSON at script weight, the hidden giant contributing nothing (ISS-015)');
        self::assertSame($withArguments - 100, $meter->wireTokens($history, 100), 'what the ledger prunes is off the wire');
        self::assertSame(0, $meter->wireTokens($history, 1_000_000), 'never below zero');
    }

    public function testUnanchoredTheOccupancyIsTheOverheadPlusTheWire(): void
    {
        $meter = ContextMeter::new();
        $history = [Message::user(str_repeat('abcd', 100))];

        $occupancy = $meter->occupancy($history, null, 42_000);

        self::assertFalse($occupancy->measured);
        self::assertSame(42_000 + $meter->wireTokens($history), $occupancy->tokens);
        self::assertSame($meter->wireTokens($history), $meter->occupancy($history, null)->tokens, 'no measurement yet: the history alone');
    }

    /**
     * Report G, test 4: the anchor is the step's own prompt — on an
     * OpenAI-shaped wire (sglang) the fresh input plus the cached part, with
     * no cache-creation bucket — and the figure grows by the estimate of only
     * what was added since.
     */
    public function testTheAnchoredOccupancyIsTheStepsPromptPlusTheDeltaSince(): void
    {
        $meter = ContextMeter::new();
        $sent = [Message::user('first'), Message::assistant('reply')];
        $sglangStep = Usage::new(63_000, inputTokens: 10_000, outputTokens: 3_000, cacheReadTokens: 50_000);

        $anchor = $meter->anchor($sglangStep, $sent);
        self::assertNotNull($anchor);
        self::assertSame(60_000, $anchor->promptTokens, 'input + cached read, never the total with its completion');

        self::assertSame(60_000, $meter->occupancy($sent, $anchor, 42_000)->tokens, 'measured: the overhead is inside the provider count, never added again');
        $grown = [...$sent, Message::user(str_repeat('z', 400))];
        $occupancy = $meter->occupancy($grown, $anchor, 42_000);
        self::assertTrue($occupancy->measured);
        self::assertSame(60_000 + $meter->wireTokens([$grown[2]]), $occupancy->tokens);
    }

    /**
     * Report G, test 2: ten steps settle to the same anchor as one step whose
     * request had the same final size — nothing is summed across steps — and
     * test 3: the fixed overhead is additive, so doubling the history adds
     * only the history.
     */
    public function testATenStepTurnMeasuresLikeOneStepAndTheOverheadDoesNotScale(): void
    {
        $meter = ContextMeter::new();
        $sent = [Message::user(str_repeat('h', 4_000))];
        $last = Usage::new(63_000, inputTokens: 10_000, outputTokens: 3_000, cacheReadTokens: 50_000);
        $sum = Usage::sum(array_fill(0, 10, $last));

        self::assertSame(60_000, $meter->anchor($last, $sent)?->promptTokens);
        self::assertNotSame($meter->anchor($sum, $sent)?->promptTokens, $meter->anchor($last, $sent)?->promptTokens, 'fixture: the sum is not the step');

        $anchor = $meter->anchor($last, $sent);
        $doubled = [...$sent, Message::user(str_repeat('h', 4_000))];
        self::assertSame(60_000 + $meter->wireTokens([$doubled[1]]), $meter->occupancy($doubled, $anchor)->tokens, 'not 120,000: the 42K of system and tools stays 42K');
    }

    /**
     * Report G, test 5: a history the anchor no longer covers — a compaction
     * hid its newest row, a `/rewind` removed it, another session — falls
     * back to the estimate rather than adding a delta to a count of other rows.
     */
    public function testAHistoryTheAnchorNoLongerCoversFallsBackToTheEstimate(): void
    {
        $meter = ContextMeter::new();
        $sent = [Message::user('first'), Message::assistant('reply')];
        $anchor = $meter->anchor(Usage::new(1, inputTokens: 9_000, cacheReadTokens: 0, cacheCreationTokens: 0), $sent);

        $rewound = [$sent[0]];
        self::assertFalse($meter->occupancy($rewound, $anchor)->measured);
        $hidden = [$sent[0], $sent[1]->withUiOnly(true)];
        self::assertFalse($meter->occupancy($hidden, $anchor)->measured);
        self::assertNull($meter->anchor(Usage::new(500), $sent), 'a bare total names no prompt — no anchor, never the total');
        self::assertNull($meter->anchor(null, $sent));
    }

    public function testTheAnchorNamesTheLastVisibleRowAndCoversOnlyItsContinuations(): void
    {
        $sent = [Message::user('ask'), Message::assistant('answer'), Message::assistant('note')->withUiOnly(true)];
        $usage = Usage::new(1, inputTokens: 4_000, cacheReadTokens: 0, cacheCreationTokens: 0);

        $anchor = ContextAnchor::of($usage, $sent, 120);
        self::assertNotNull($anchor);
        self::assertSame(4_000, $anchor->promptTokens);
        self::assertSame(120, $anchor->wireTokens);
        self::assertSame($sent[1], $anchor->lastRow, 'a UI-only row was never sent, so it is never the anchored row');

        self::assertTrue($anchor->covers($sent));
        self::assertTrue($anchor->covers([...$sent, Message::user('next')]), 'a continuation is covered');
        self::assertFalse($anchor->covers([Message::user('ask'), Message::assistant('answer')]), 'equal text is not the same row');
        self::assertFalse($anchor->covers([]));

        self::assertNull(ContextAnchor::of($usage, [], 0), 'nothing sent, nothing anchored');
        self::assertNull(ContextAnchor::of(Usage::new(1, inputTokens: 0, cacheReadTokens: 0, cacheCreationTokens: 0), $sent, 120), 'a zero prompt names nothing');
    }

    public function testAPruneSinceTheAnchorShrinksTheFigureInTheSameUnit(): void
    {
        $meter = ContextMeter::new();
        $sent = [Message::user(str_repeat('p', 8_000)), Message::assistant('ok')];
        $anchor = $meter->anchor(Usage::new(1, inputTokens: 30_000, cacheReadTokens: 0, cacheCreationTokens: 0), $sent);

        self::assertSame(30_000 - 1_500, $meter->occupancy($sent, $anchor, 0, 1_500)->tokens);
    }

    public function testTheLiveReadingPrefersTheNewestStepFigure(): void
    {
        $pressure = new \SugarCraft\Code\Context\ContextPressure(70_000, 65_000, 5_000, 72_000, 9_000, 30_000, 200_000, 744_500);
        $step3 = new \SugarCraft\Code\Events\StepStarted(3, 200, $pressure);
        $billed3 = new \SugarCraft\Code\Events\UsageUpdated(3, Usage::new(80_000, inputTokens: 6_000, outputTokens: 2_000, cacheReadTokens: 66_000), null);
        $billed2 = new \SugarCraft\Code\Events\UsageUpdated(2, Usage::new(70_000, inputTokens: 1_000, outputTokens: 4_000, cacheReadTokens: 64_000), null);

        self::assertNull(ContextMeter::liveOccupancy(null, null));
        self::assertSame(70_000, ContextMeter::liveOccupancy($step3, $billed2)?->tokens, 'step 3 was measured after step 2 was billed');
        self::assertSame(72_000, ContextMeter::liveOccupancy($step3, $billed3)?->tokens, 'step 3\'s own prompt, once billed');
    }

    public function testTheLimitIsTheBackendsWindowOrTheFallback(): void
    {
        self::assertSame(ContextWindow::FALLBACK_TOKENS, ContextMeter::new()->limit(new EchoBackend()));
    }

    public function testTheIdleQuestionIsThePolicysAnswer(): void
    {
        $meter = ContextMeter::new();
        $idle = new \DateTimeImmutable('-' . (IdleCompactionPolicy::IDLE_SECONDS + 60) . ' seconds');

        self::assertSame(
            IdleCompactionPolicy::shouldPrompt(5000, $idle, 1000),
            $meter->shouldPromptIdleCompaction(5000, $idle, 1000),
        );
        self::assertFalse($meter->shouldPromptIdleCompaction(5000, null, 1000), 'idleness unknown never prompts');
    }

    public function testChatReadsTheMeterItsWorkspaceRegistered(): void
    {
        $meter = ContextMeter::new();
        $chat = new Chat(workspace: WorkspaceContext::new()->withService(ContextMeter::class, $meter));

        self::assertSame($meter, (new \ReflectionMethod(Chat::class, 'contextMeter'))->invoke($chat));
    }

    public function testChatWithoutAWorkspaceMeasuresExactlyAsTheMeterDoes(): void
    {
        $history = [
            Message::user(str_repeat('数据', 50)),
            Message::user('fine')->attachImage('a.png', 'PNG', 'image/png'),
        ];
        $chat = new Chat(history: $history, backend: new EchoBackend());
        $meter = ContextMeter::new();

        self::assertSame($meter->occupancy($history, null)->tokens, $chat->contextTokens());
        self::assertSame($meter->limit(new EchoBackend()), $chat->contextTokenLimit());
        self::assertSame($meter->occupancy($history, null)->tokens / $meter->limit(new EchoBackend()), $chat->contextUsagePercent());
    }
}
