<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\ContextCompactor;
use SugarCraft\Code\Events\StepStarted;
use SugarCraft\Code\Events\UsageUpdated;
use SugarCraft\Code\Message;
use SugarCraft\Code\Usage;

/**
 * How the context figure every tier reads is tied to what the provider really
 * counted (report G, 2026-12-16). It used to be a history estimate scaled by
 * the settled turn's usage over the estimate taken at dispatch — but that usage
 * was the turn's SUM over every step, completion and reasoning included, so a
 * ten-step turn pinned the factor at its 3.0 ceiling and automatic compaction
 * fired at a third of the history the cap meant. Now a settled turn anchors the
 * figure on its LAST request's prompt, and only the rows since are estimated.
 *
 * Driven the way a user drives it — submit a draft, the turn's frames arrive,
 * settle the reply. Fixture arithmetic: the seeded `hello` estimates
 * ceil(5/4)+10 = 12; the submitted `x` is 1+10 = 11 and the reply `done` 1+10 =
 * 11, so a settled, unanchored history reads 12+11+11 = 34, and an anchored
 * one reads the anchor plus the reply's 11.
 */
final class TokenEstimateCalibrationTest extends TestCase
{
    /** The generation the first dispatch from a fresh Chat runs under. */
    private const FIRST_TURN = 1;

    /**
     * @param list<Message> $history
     * @param \ArrayObject<int, array{0: int, 1: object}>|null $inbox
     */
    private function chat(array $history, ?\ArrayObject $inbox = null): Chat
    {
        return new Chat(history: $history, backend: new EchoBackend(), liveToolEvents: $inbox ?? new \ArrayObject());
    }

    private function dispatchDraft(Chat $chat, string $draft): Chat
    {
        foreach (mb_str_split($draft) as $char) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, $char));
        }
        [$next] = $chat->update(new KeyMsg(KeyType::Enter, ''));

        return $next;
    }

    private function settle(Chat $chat, ?Usage $usage): Chat
    {
        [$next] = $chat->update(new AssistantMsg(Message::assistant('done')->withUsage($usage)));

        return $next;
    }

    /**
     * Feed one engine step's frames through the live pump.
     *
     * @param \ArrayObject<int, array{0: int, 1: object}> $inbox
     */
    private function step(Chat $chat, \ArrayObject $inbox, int $step, Usage $usage, int $generation = self::FIRST_TURN): Chat
    {
        $inbox[] = [$generation, new StepStarted($step, 50)];
        $inbox[] = [$generation, new UsageUpdated($step, $usage, null)];
        for ($i = 0; $i < 2; $i++) {
            [$chat] = $chat->update(new ToolEventPumpMsg());
        }

        return $chat;
    }

    /** One step's usage on an OpenAI-shaped (sglang) wire: no cache-creation bucket. */
    private static function sglangStep(int $fresh, int $cached, int $completion): Usage
    {
        return Usage::new($fresh + $cached + $completion, 0.0, inputTokens: $fresh, outputTokens: $completion, cacheReadTokens: $cached);
    }

    public function testTheFigureIsTheEstimateUntilSomethingIsMeasured(): void
    {
        self::assertSame(12, $this->chat([Message::user('hello')])->contextTokens());
    }

    public function testAOneRequestTurnAnchorsOnItsPromptNotItsTotal(): void
    {
        $chat = $this->dispatchDraft($this->chat([Message::user('hello')]), 'x');
        // total 36, prompt 4 + 20 + 0 = 24: the completion is never prompt.
        $chat = $this->settle($chat, Usage::new(36, 0.002, inputTokens: 4, outputTokens: 12, cacheReadTokens: 20, cacheCreationTokens: 0));

        self::assertSame(24 + 11, $chat->contextTokens(), 'the counted prompt plus the reply the next request adds');
    }

    public function testABareTotalAnchorsNothing(): void
    {
        $chat = $this->settle($this->dispatchDraft($this->chat([Message::user('hello')]), 'x'), Usage::new(1200, 0.5));

        self::assertSame(34, $chat->contextTokens(), 'a total with no split names no prompt — the estimate stands, never 1200 or a scaled 102');
    }

    /** Report G test 1: sglang never reports cache creation; input + cached read is its prompt. */
    public function testAnSglangShapedTurnAnchorsOnInputPlusCachedRead(): void
    {
        $chat = $this->settle($this->dispatchDraft($this->chat([Message::user('hello')]), 'x'), self::sglangStep(4, 20, 3_000));

        self::assertSame(24 + 11, $chat->contextTokens());
    }

    /**
     * Report G test 2: a ten-step turn measures exactly like a one-step turn
     * whose request had the same final size — the reply's summed usage (ten
     * prompts and ten completions) is never the measurement.
     */
    public function testATenStepTurnAnchorsOnItsLastStepNotTheSum(): void
    {
        $inbox = new \ArrayObject();
        $chat = $this->dispatchDraft($this->chat([Message::user('hello')], $inbox), 'x');
        $steps = [];
        for ($n = 1; $n <= 10; $n++) {
            $steps[] = $usage = self::sglangStep(1_000, 59_000, 3_000);
            $chat = $this->step($chat, $inbox, $n, $usage);
        }
        $chat = $this->settle($chat, Usage::sum($steps));

        self::assertSame(60_000 + 11, $chat->contextTokens(), 'the last request\'s 60,000 — not 630,000, and not a 3x scale');
    }

    /**
     * Report G test 4 (regression): a 744.5K window, about 60K of history and
     * a ten-step sglang turn must not compact. Before, the summed usage pinned
     * the scale at 3.0 and 60K read as 180K, over the 150K cap.
     */
    public function testATenStepTurnOverSixtyThousandTokensDoesNotCompactOnALargeWindow(): void
    {
        $inbox = new \ArrayObject();
        $history = [];
        for ($i = 0; $i < 30; $i++) {
            $history[] = Message::user(str_repeat('u', 4_000));
            $history[] = Message::assistant(str_repeat('a', 4_000));
        }
        $chat = $this->dispatchDraft($this->chat($history, $inbox), 'x');
        $steps = [];
        for ($n = 1; $n <= 10; $n++) {
            $steps[] = $usage = self::sglangStep(2_000, 98_000, 4_000);
            $chat = $this->step($chat, $inbox, $n, $usage);
        }
        $chat = $this->settle($chat, Usage::sum($steps));

        self::assertSame(100_011, $chat->contextTokens(), 'system, tools and ~60K of history as the provider counted them');
        $compactor = new ContextCompactor(CompactorConfig::new());
        self::assertFalse($compactor->shouldCompact(\SugarCraft\Code\Host\CompactionService::compactionWire($chat->history), 744_500, $chat->contextTokens()));
    }

    public function testASilentSettlementKeepsTheAnchorAndAddsItsRows(): void
    {
        $chat = $this->settle($this->dispatchDraft($this->chat([Message::user('hello')]), 'x'), self::sglangStep(4, 20, 3));
        self::assertSame(35, $chat->contextTokens());

        // Second turn, the provider reports nothing: the anchor stands and
        // the new prompt `y` (11) and reply (11) are estimated on top.
        $chat = $this->settle($this->dispatchDraft($chat, 'y'), null);

        self::assertSame(35 + 22, $chat->contextTokens());
    }

    public function testTheAnchorSurvivesOrdinaryKeystrokes(): void
    {
        $chat = $this->settle($this->dispatchDraft($this->chat([Message::user('hello')]), 'x'), self::sglangStep(4, 20, 3));

        [$idle] = $chat->update(new KeyMsg(KeyType::Char, 'a'));

        self::assertSame(35, $idle->contextTokens(), 'the anchor is mutate-carried model state');
    }

    public function testWhileATurnRunsTheFigureIsTheEnginesOwnStepMeasurement(): void
    {
        $inbox = new \ArrayObject();
        $chat = $this->dispatchDraft($this->chat([Message::user('hello')], $inbox), 'x');
        $chat = $this->step($chat, $inbox, 1, self::sglangStep(500, 41_500, 900));

        self::assertSame(42_000, $chat->contextTokens(), 'the step the provider just billed, not the host\'s lagging history');
    }
}
