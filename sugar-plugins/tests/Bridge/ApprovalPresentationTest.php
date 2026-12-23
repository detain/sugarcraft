<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeFace;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeServeClient;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeTextGuard;
use SugarCraft\Plugins\Tests\Bridge\Support\FixedChunkSplitter;
use SugarCraft\Plugins\Tests\Bridge\Support\MemorySessionStore;
use SugarCraft\Plugins\Tests\Bridge\Support\PlainRouter;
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

    /** @param array<string,mixed> $approvals */
    private function build(array $approvals = [], int $limit = 5000): void
    {
        $this->serve = new FakeServeClient();
        $this->face = new FakeFace('fake', $limit, 1000);
        $translate = static fn (string $key, array $params = []): string => $key . ($params === [] ? '' : ' ' . \implode('/', $params));
        $this->router = new PlainRouter($this->serve, new MemorySessionStore(), new RecordingLog(), new FakeTextGuard('hunter2'), new FixedChunkSplitter(), Loop::get(), $translate, ['approvals' => $approvals + ['approvers' => ['boss']]]);
        $this->router->addChannel($this->face, 'acc');
        $this->router->inbound('fake', self::KEY, self::REF, 'hello', false);
        $this->face->delivered = [];
    }

    /** @param array<string,mixed> $more */
    private function ask(array $more = []): void
    {
        $this->serve->emit(['sessionId' => 's1', 'type' => 'permission.requested', 'durable' => true, 'seq' => ++$this->seq, 'data' => $more + self::ASK]);
    }

    /** What the chat says to `/approve a1 $verdict`. */
    private function approve(string $verdict): string
    {
        $this->face->delivered = [];
        $this->router->runCommand('fake', self::KEY, self::REF + ['__actor' => ['userId' => 'boss', 'name' => 'Jane']], ['name' => 'approve', 'args' => ['a1', $verdict]]);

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
