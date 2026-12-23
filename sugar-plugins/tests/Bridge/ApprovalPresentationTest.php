<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use SugarCraft\Plugins\Host\AskExpiry;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeFace;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeServeClient;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeTextGuard;
use SugarCraft\Plugins\Tests\Bridge\Support\FixedChunkSplitter;
use SugarCraft\Plugins\Tests\Bridge\Support\MemorySessionStore;
use SugarCraft\Plugins\Tests\Bridge\Support\PlainRouter;
use SugarCraft\Plugins\Tests\Bridge\Support\RateLimited;
use SugarCraft\Plugins\Tests\Bridge\Support\RecordingLog;

/** How the router puts an ask into the chat, and what it takes for an answer to what was shown. */
final class ApprovalPresentationTest extends TestCase
{
    private const KEY = 'fake:acc:group-1';

    private const REF = ['conversationId' => 'c1'];

    private const ASK = [
        'askId' => 'a1', 'tool' => 'Bash', 'reason' => 'no rule', 'arguments' => ['command' => 'touch marker'],
        'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['tool' => 'Bash', 'pattern' => 'touch *'],
    ];

    private const TEXT = "approval.asks Bash\napproval.reason no rule\n\\`command: \"touch marker\"\\`\napproval.scope touch \\*\napprove.hint a1/once|always|deny";

    private FakeServeClient $serve;

    private FakeFace $face;

    private PlainRouter $router;

    private int $seq = 1;

    /** @var list<array{float, callable}> the timers the router set, which a test runs itself */
    private array $timers = [];

    /** @param array<string,mixed> $approvals */
    private function build(array $approvals = [], int $limit = 5000): void
    {
        $this->serve = new FakeServeClient();
        $this->face = new FakeFace('fake', $limit, 1000);
        $this->timers = [];
        $loop = $this->createStub(LoopInterface::class);
        $loop->method('addTimer')->willReturnCallback(function (int|float $seconds, callable $run): TimerInterface {
            $this->timers[] = [(float) $seconds, $run];

            return $this->createStub(TimerInterface::class);
        });
        $translate = static fn (string $key, array $params = []): string => $key . ($params === [] ? '' : ' ' . \implode('/', $params));
        $this->router = new PlainRouter($this->serve, new MemorySessionStore(), new RecordingLog(), new FakeTextGuard('hunter2'), new FixedChunkSplitter(), $loop, $translate, ['approvals' => $approvals + ['approvers' => ['boss']]]);
        $this->router->addChannel($this->face, 'acc');
        $this->router->inbound('fake', self::KEY, self::REF, 'hello', false);
        $this->face->delivered = [];
    }

    /** @param array<string,mixed> $more */
    private function ask(array $more = []): void
    {
        $this->serve->emit(['sessionId' => 's1', 'type' => 'permission.requested', 'durable' => true, 'seq' => ++$this->seq, 'data' => $more + self::ASK]);
    }

    /**
     * What the chat says to `/approve a1 $verdict`.
     *
     * @param array<string,mixed> $from
     */
    private function approve(string $verdict, array $from = self::REF): string
    {
        $this->face->delivered = [];
        $this->face->addresses = [];
        $this->router->runCommand('fake', self::KEY, $from + ['__actor' => ['userId' => 'boss', 'name' => 'Jane']], ['name' => 'approve', 'args' => ['a1', $verdict]]);

        return \implode('|', $this->face->delivered);
    }

    /** @return list<string> */
    private function replies(): array
    {
        return \array_column($this->serve->permissionAnswers, 'reply');
    }

    public function testACardGetsThePromptAndIsAnswered(): void
    {
        $this->build();
        $this->ask();

        self::assertSame('command: "touch marker"', $this->face->approvals[0]['prompt']->call);
        self::assertSame(['once', 'always', 'deny'], $this->face->approvals[0]['prompt']->words());
        self::assertSame([], $this->face->delivered);
        $this->router->answerApproval('s1', 'a1', 'always', ['userId' => 'boss'], $this->face->approvals[0]['nonce'], self::KEY, 'button');
        self::assertSame(['always'], $this->replies());
    }

    public function testACallThatDoesNotFitTheCardCannotBeAllowedFromTheChat(): void
    {
        $this->build();
        $this->face->cardLimit = 200;
        $this->ask(['arguments' => ['command' => 'echo ' . \str_repeat('a', 390) . '; touch marker']]);

        $prompt = $this->face->approvals[0]['prompt'];
        self::assertSame(['deny'], $prompt->words());
        self::assertStringContainsString('approval.cut ', $prompt->note);
        foreach (['once', 'always'] as $verdict) {
            self::assertSame('approval.not_shown_whole', $this->approve($verdict));
            $this->router->answerApproval('s1', 'a1', $verdict, ['userId' => 'boss'], $this->face->approvals[0]['nonce'], self::KEY, 'button');
        }
        self::assertSame([], $this->replies(), 'the ask stays open for the session itself');
        $this->approve('deny');
        self::assertSame(['reject'], $this->replies());
    }

    public function testAlwaysIsRefusedWhereItIsNotOnOffer(): void
    {
        $this->build();
        $this->ask(['options' => ['once', 'reject'], 'alwaysScope' => new \stdClass()]);

        self::assertSame('approval.no_always', $this->approve('always'));
        self::assertSame([], $this->replies());
        $this->approve('once');
        self::assertSame(['once'], $this->replies());
    }

    public function testAQuestionOfTheAgentOffersOnlyToDeclineIt(): void
    {
        $question = ['tool' => 'AskUser', 'source' => 'tool:AskUser', 'arguments' => ['question' => 'Which one?']];
        $this->build();
        $this->ask($question);
        self::assertSame(['deny'], $this->face->approvals[0]['prompt']->words());
        self::assertSame('approval.is_question', $this->face->approvals[0]['prompt']->note);

        $this->build(['enabled' => false]);
        $this->ask($question);
        self::assertStringEndsWith("\napproval.is_question\napprove.hint a1/deny", $this->face->delivered[0]);

        $this->ask(['askId' => 'a2', 'source' => 'hook'] + $question);
        self::assertStringEndsWith('approve.hint a2/once|always|deny', $this->face->delivered[1], 'a hook asks about the call');
    }

    public function testWithoutAnApproverAlwaysIsNotOnOffer(): void
    {
        $this->build(['approvers' => []]);
        $this->ask();

        self::assertSame(['once', 'deny'], $this->face->approvals[0]['prompt']->words());
        self::assertSame('', $this->face->approvals[0]['prompt']->scope);
    }

    public function testWhatTheHostDoesNotOfferIsRefusedInItsOwnWords(): void
    {
        $this->build();
        $this->ask(['options' => ['reject']]);

        self::assertSame('approval.not_on_offer', $this->approve('once'));
        self::assertSame([], $this->replies());
    }

    public function testWithoutCardsTheTextShowsTheSame(): void
    {
        $this->build(['enabled' => false]);
        $this->ask();

        self::assertSame([], $this->face->approvals);
        self::assertSame([self::TEXT], $this->face->delivered);
        $this->approve('always');
        self::assertSame(['always'], $this->replies());
    }

    public function testATextThatDoesNotFitOneMessageCannotBeAllowedEither(): void
    {
        $this->build(['enabled' => false], 400);
        $this->ask(['arguments' => ['command' => \str_repeat('`', 300) . '; touch marker']]);

        self::assertCount(1, $this->face->delivered);
        self::assertLessThanOrEqual(400, \strlen($this->face->delivered[0]));
        self::assertStringContainsString('approval.cut ', $this->face->delivered[0]);
        self::assertStringEndsWith('approve.hint a1/deny', $this->face->delivered[0]);
        self::assertSame('approval.not_shown_whole', $this->approve('once'));
        self::assertSame([], $this->replies());
    }

    public function testARefusedCardIsFollowedByTheText(): void
    {
        $this->build();
        $this->face->refuseCards = true;
        $this->ask();

        self::assertCount(1, $this->face->approvals);
        self::assertSame([self::TEXT], $this->face->delivered);
        $this->approve('once');
        self::assertSame(['once'], $this->replies());
    }

    /** A message takes less than a card here, so what the refused card would have allowed no longer counts. */
    public function testTheTextAfterARefusedCardDecidesWhatMayBeAllowed(): void
    {
        $this->build(limit: 300);
        $this->face->refuseCards = true;
        $this->ask(['arguments' => ['command' => \str_repeat('a', 600)]]);

        self::assertSame(['once', 'always', 'deny'], $this->face->approvals[0]['prompt']->words());
        self::assertCount(1, $this->face->delivered);
        self::assertSame('approval.not_shown_whole', $this->approve('once'));
        self::assertSame([], $this->replies());
    }

    /** An ask from before a restart, or one a filter keeps out: whoever approves it has seen nothing of it here. */
    public function testAnAskTheChatHasNotSeenIsShownBeforeItIsAllowed(): void
    {
        $this->build(['agentFilter' => 'nothing like it']);
        $this->ask();
        self::assertSame([], $this->face->approvals);
        $this->serve->callReplies['permission.pending'] = ['items' => [self::ASK + ['sessionId' => 's1']]];

        self::assertSame(self::TEXT, $this->approve('once'));
        self::assertSame([], $this->replies());
        $this->approve('once');
        self::assertSame(['once'], $this->replies());
    }

    /** The host still lists the ask, and the messages before it failed. */
    private function listed(): void
    {
        $this->serve->callReplies['permission.pending'] = ['items' => [self::ASK + ['sessionId' => 's1']]];
    }

    public function testAnAskNoMessageBroughtCannotBeAllowed(): void
    {
        $this->build();
        $this->listed();
        $this->face->refuseMessages = \array_fill(0, 2, new \RuntimeException('gone'));

        self::assertSame('', $this->approve('once'));
        self::assertSame('', $this->approve('once'));
        self::assertSame([], $this->replies(), 'nobody has seen what it runs');
        self::assertSame(self::TEXT, $this->approve('once'));
        self::assertSame([], $this->replies());
        $this->approve('once');
        self::assertSame(['once'], $this->replies());
    }

    public function testAnAskWhoseCardAndTextFailedIsShownAgain(): void
    {
        $this->build();
        $this->listed();
        $this->face->refuseCards = true;
        $this->face->refuseMessages = [new \RuntimeException('gone')];
        $this->ask();

        self::assertSame(self::TEXT, $this->approve('once'));
        self::assertSame([], $this->replies());

        $this->build();
        $this->face->refuseCards = true;
        $this->face->refuseMessages = [new \RuntimeException('gone')];
        $this->ask();
        $this->face->refuseCards = false;
        $this->serve->followResult('s1', ['pendingAsks' => [self::ASK]]);
        self::assertCount(2, $this->face->approvals, 'the next follow brings the card');
        $this->router->answerApproval('s1', 'a1', 'once', ['userId' => 'boss'], $this->face->approvals[1]['nonce'], self::KEY, 'button');
        self::assertSame(['once'], $this->replies());
    }

    /** A second message right after a rate-limited one would meet the same limit. */
    public function testAfterARateLimitTheTextWaitsOnce(): void
    {
        $this->build();
        $this->listed();
        $this->face->refuseCards = true;
        $this->face->refusal = new RateLimited(2.5);
        $this->ask();

        self::assertSame([], $this->face->delivered);
        self::assertSame([2.5], \array_column($this->timers, 0));
        ($this->timers[0][1])();
        self::assertSame([self::TEXT], $this->face->delivered);
        $this->approve('once');
        self::assertSame(['once'], $this->replies());
    }

    public function testATextThatMeetsTheLimitIsSentOnceMore(): void
    {
        $this->build(['enabled' => false]);
        $this->listed();
        $this->face->refuseMessages = [new RateLimited(1.0), new RateLimited(1.0)];
        $this->ask();
        ($this->timers[0][1])();

        self::assertCount(1, $this->timers, 'once, not for ever');
        self::assertSame([], $this->face->delivered);
        self::assertSame(self::TEXT, $this->approve('once'));
        self::assertSame([], $this->replies());
    }

    public function testAnAskShownDuringTheWaitIsNotShownAgain(): void
    {
        $this->build();
        $this->listed();
        $this->face->refuseCards = true;
        $this->face->refusal = new RateLimited(2.0);
        $this->ask();
        self::assertSame(self::TEXT, $this->approve('once'));
        ($this->timers[0][1])();

        self::assertSame([self::TEXT], $this->face->delivered);
    }

    public function testAPlaceWaitsForAnAskOnceAtATime(): void
    {
        $this->build();
        $this->listed();
        $this->face->refuseCards = true;
        $this->face->refusal = new RateLimited(2.0);
        $this->face->refuseMessages = [new RateLimited(2.0), new RateLimited(2.0), new RateLimited(2.0)];
        $this->ask();
        $this->approve('once');
        self::assertCount(1, $this->timers, 'the card and the text wait together');
        $this->approve('once', ['conversationId' => 'c2']);
        self::assertCount(2, $this->timers, 'another place has a wait of its own');

        ($this->timers[0][1])();
        $this->approve('once');
        self::assertSame([self::TEXT], $this->face->delivered, 'after the wait it can be shown again');
    }

    public function testNothingIsShownOfAnAskThatWasAnsweredMeanwhile(): void
    {
        $this->build();
        $this->face->refuseCards = true;
        $this->face->refusal = new RateLimited(5.0);
        $this->ask();
        $this->serve->emit(['sessionId' => 's1', 'type' => 'permission.resolved', 'durable' => true, 'seq' => ++$this->seq, 'data' => ['askId' => 'a1', 'reply' => 'once']]);
        ($this->timers[0][1])();

        self::assertSame([], $this->face->delivered);
    }

    public function testAWaitLongerThanTheAskIsNoWait(): void
    {
        $this->build();
        $this->face->refuseCards = true;
        $this->face->refusal = new RateLimited(AskExpiry::ASK_EXPIRY_SECONDS + 1.0);
        $this->ask();

        self::assertSame([], $this->timers);
        self::assertSame([self::TEXT], $this->face->delivered);
    }

    /** Everybody who writes to the bot may share one session: who approves has to have seen it. */
    public function testAnAskShownToSomebodyElseIsShownToWhoeverApprovesIt(): void
    {
        $other = ['conversationId' => 'c2'];
        foreach ([[], ['agentFilter' => 'nothing like it'], ['enabled' => false]] as $approvals) {
            $this->build($approvals);
            $this->listed();
            $this->ask();

            self::assertSame(self::TEXT, $this->approve('once', $other));
            self::assertSame('c2', $this->face->addresses[0]['conversationId']);
            self::assertSame([], $this->replies());
            $this->approve('once', $other);
            self::assertSame(['once'], $this->replies());
        }
    }

    public function testARefusalIsSaidWhereTheAnswerCameFrom(): void
    {
        $this->build(limit: 200);
        $this->serve->callReplies['permission.pending'] = ['items' => [['sessionId' => 's1', 'arguments' => ['command' => \str_repeat('a', 500)]] + self::ASK]];
        $other = ['conversationId' => 'c2'];
        $this->approve('once', $other);

        self::assertSame('approval.not_shown_whole', $this->approve('once', $other));
        self::assertSame('c2', $this->face->addresses[0]['conversationId']);
    }

    public function testDenyingNeedsNoLook(): void
    {
        $this->build();
        $this->approve('deny');

        self::assertSame(['reject'], $this->replies());
    }

    public function testASecretIsInNoForm(): void
    {
        foreach ([true, false] as $enabled) {
            $this->build(['enabled' => $enabled]);
            $this->ask(['tool' => 'hunter2', 'reason' => 'because hunter2', 'arguments' => ['command' => 'login hunter2']]);

            $shown = $enabled ? $this->face->approvals[0]['prompt']->text() : $this->face->delivered[0];
            self::assertStringNotContainsString('hunter2', $shown);
            self::assertStringContainsString('approval.inexact', $shown);
            self::assertSame('approval.not_shown_whole', $this->approve('once'));
        }
    }
}
