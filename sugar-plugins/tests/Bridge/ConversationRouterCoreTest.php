<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Plugins\Bridge\ConversationRouterCore;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeFace;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeServeClient;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeTextGuard;
use SugarCraft\Plugins\Tests\Bridge\Support\FixedChunkSplitter;
use SugarCraft\Plugins\Tests\Bridge\Support\MemorySessionStore;
use SugarCraft\Plugins\Tests\Bridge\Support\PlainRouter;
use SugarCraft\Plugins\Tests\Bridge\Support\RecordingLog;
use SugarCraft\Plugins\Tests\Bridge\Support\RecordingQueueGate;

/**
 * The platform-neutral router, driven through its contracts only: a scripted
 * serve client, a fake face, an in-memory store, a recording log, and a
 * translator that echoes its key so assertions name the catalog key used.
 */
final class ConversationRouterCoreTest extends TestCase
{
    private FakeServeClient $serve;

    private MemorySessionStore $store;

    private RecordingLog $log;

    private FakeFace $face;

    private ConversationRouterCore $router;

    private const KEY = 'fake:acc:group-1';

    private const REF = ['conversationId' => 'c1'];

    /** A call the chat is shown whole. */
    private const CALL = ['tool' => 'Bash', 'arguments' => ['command' => 'ls'], 'options' => ['once', 'reject']];

    /** @param array<string,mixed> $policy */
    private function build(int $limit = 1000, array $policy = []): void
    {
        $this->face = new FakeFace('fake', $limit);
        $this->router = new PlainRouter(...$this->ctorArgs($policy));
        $this->router->addChannel($this->face, 'acc');
    }

    /**
     * The constructor argument list, shared by the tests that subclass the core.
     *
     * @param array<string,mixed> $policy
     * @return list<mixed>
     */
    private function ctorArgs(array $policy = []): array
    {
        $this->serve = new FakeServeClient();
        $this->store = new MemorySessionStore();
        $this->log = new RecordingLog();
        $translate = static fn (string $key, array $params = []): string => '[' . $key . ($params === [] ? '' : ' ' . \json_encode($params, \JSON_UNESCAPED_SLASHES)) . ']';

        return [$this->serve, $this->store, $this->log, new FakeTextGuard(), new FixedChunkSplitter(), Loop::get(), $translate, $policy];
    }

    private function emitDurable(string $type, int $seq, array $data = [], string $sessionId = 's1'): void
    {
        $this->serve->emit(['sessionId' => $sessionId, 'type' => $type, 'durable' => true, 'seq' => $seq, 'data' => $data]);
    }

    /** Bind KEY to s1 with one idle text prompt, so later events have a conversation to ride. */
    private function bindWithPrompt(string $text = 'hello', ?string $inboundId = null): void
    {
        $this->router->inbound('fake', self::KEY, self::REF, $text, false, $inboundId);
    }

    public function testChannelForPrefersTheAccountFaceThenThePlatformAlias(): void
    {
        $this->build();
        $second = new FakeFace('fake');
        $this->router->addChannel($second, 'acc2');

        $this->assertSame($this->face, $this->router->channelFor('fake:acc:x'));
        $this->assertSame($second, $this->router->channelFor('fake:acc2:x'));
        // An account with no face of its own falls back to the first face registered for the platform.
        $this->assertSame($this->face, $this->router->channelFor('fake:gone:x'));
        $this->assertNull($this->router->channelFor('other:acc:x'));
    }

    /**
     * An in-process host settles a refused create at once. The memo must be set before that
     * settlement clears it, or the refused create poisons the conversation for good.
     */
    public function testASynchronouslyRefusedCreateDoesNotPoisonTheNextMessage(): void
    {
        $this->build();
        $this->serve->createRefusals = 1;

        $this->bindWithPrompt('first', 'm1');
        $this->assertNull($this->store->bindings[self::KEY] ?? null, 'a refused create leaves nothing bound');

        $this->bindWithPrompt('second', 'm2');

        $this->assertCount(2, $this->serve->createdNames, 'the next message creates again');
        $this->assertSame('s1', $this->store->bindings[self::KEY]);
    }

    /**
     * A ServeClient that throws from createSession instead of rejecting must not strand the
     * single-flight memo: the next message for the conversation has to create again.
     */
    public function testASynchronouslyThrownCreateDoesNotPoisonTheNextMessage(): void
    {
        $this->build();
        $this->serve->createThrows = 1;

        $this->bindWithPrompt('first', 'm1');
        $this->assertNull($this->store->bindings[self::KEY] ?? null, 'a thrown create leaves nothing bound');

        $this->bindWithPrompt('second', 'm2');

        $this->assertCount(2, $this->serve->createdNames, 'the next message creates again after a synchronous throw');
        $this->assertSame('s1', $this->store->bindings[self::KEY]);
        $this->assertSame(['<fenced>second</fenced>'], \array_column($this->serve->sent, 'text'));
    }

    public function testIdleInboundMintsASessionNamedByTheGrammarAndSendsAFencedQueuedPrompt(): void
    {
        $this->build();
        $this->bindWithPrompt('hello', 'm1');

        $this->assertSame(['agent:main:fake:group:group-1'], $this->serve->createdNames);
        $this->assertSame('s1', $this->store->bindings[self::KEY]);
        $this->assertSame('s1', $this->serve->sent[0]['sessionId']);
        $this->assertSame('<fenced>hello</fenced>', $this->serve->sent[0]['text']);
        $this->assertSame('queue', $this->serve->sent[0]['delivery']);
        $this->assertSame(1, $this->face->typingCalls);
        $this->assertContains('follow', \array_column($this->serve->calls, 'method'));
    }

    /** The host gives the line to a shell, which would read an escape as another command. */
    public function testAShellLineReachesTheHostAsItWasTyped(): void
    {
        $this->build();
        $this->bindWithPrompt('!cat <env.txt', 'm1');
        $this->bindWithPrompt("!cat <env.txt\nand explain", 'm2');
        // The guard deletes such a character, so the host would see the line without it.
        $this->bindWithPrompt("\u{E0041}!cat <env.txt", 'm3');
        // The host deletes this one itself, and says so.
        $this->bindWithPrompt("\u{200B}!cat <env.txt", 'm4');

        $this->assertSame(
            ['!cat <env.txt', "<fenced>!cat <env.txt\nand explain</fenced>", '!cat <env.txt', "\u{200B}!cat <env.txt"],
            \array_column($this->serve->sent, 'text'),
        );
    }

    public function testDirectMessageSessionNamesFollowTheDmLadder(): void
    {
        $this->build();
        $this->router->inbound('fake', 'fake:acc:dm:main', self::REF, 'a', false);
        $this->router->inbound('fake', 'fake:acc:dm:chan:peer9', self::REF, 'b', false);

        $this->assertSame(
            ['agent:main:fake:channel:main', 'agent:main:fake:dm:peer9'],
            $this->serve->createdNames,
        );
    }

    public function testADuplicateInboundIdIsSuppressed(): void
    {
        $this->build();
        $this->bindWithPrompt('hello', 'm1');
        $this->bindWithPrompt('hello', 'm1');

        $this->assertCount(1, $this->serve->sent);
        $this->assertContains('inbound_duplicate', $this->log->events());
    }

    public function testABusyMentionSteersTheRunningTurn(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->emitDurable('session.status', 1, ['status' => 'running']);
        $this->router->inbound('fake', self::KEY, self::REF, 'more', true);

        $this->assertSame('steer', $this->serve->sent[1]['delivery']);
    }

    public function testInterruptModeCancelsTheTurnThenSendsAQueuedPrompt(): void
    {
        $this->build(1000, ['queue' => ['mode' => 'interrupt']]);
        $this->bindWithPrompt();
        $this->emitDurable('session.status', 1, ['status' => 'running']);
        $this->router->inbound('fake', self::KEY, self::REF, 'stop that', true);

        $this->assertSame(['s1'], $this->serve->cancelled);
        $this->assertSame('queue', \end($this->serve->sent)['delivery']);
    }

    public function testCollectModeCoalescesPlainTextThroughTheGate(): void
    {
        $this->build(1000, ['queue' => ['mode' => 'collect']]);
        $gate = new RecordingQueueGate(dropped: 2);
        $this->router->setQueueGate($gate);
        $this->bindWithPrompt('first');
        $this->router->inbound('fake', self::KEY, self::REF, 'second', false);

        $this->assertSame(['<fenced>first</fenced>', '<fenced>second</fenced>'], $gate->pushedText);
        $this->assertSame([], $this->serve->sent);
        $this->assertContains('[router.dropped_queued {"count":"2"}]', $this->face->delivered);

        $gate->flush();
        $this->assertCount(1, $this->serve->sent);
        $this->assertSame("Messages sent together:\n\n<fenced>first</fenced>\n\n<fenced>second</fenced>", $this->serve->sent[0]['text']);
    }

    public function testStopCancelsTheBoundSessionAndSaysSo(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'stop', 'args' => []]);

        $this->assertSame(['s1'], $this->serve->cancelled);
        $this->assertContains('[turn.cancelled]', $this->face->delivered);
    }

    public function testStopWithNoBindingSaysNothingIsRunning(): void
    {
        $this->build();
        $this->router->runCommand('fake', 'fake:acc:group-9', self::REF, ['name' => 'stop', 'args' => []]);

        $this->assertSame([], $this->serve->cancelled);
        $this->assertContains('[turn.nothing_running]', $this->face->delivered);
    }

    /** @return array<string,mixed> the params of the one command.exec the router sent */
    private function commandExecParams(): array
    {
        $execs = \array_values(\array_filter($this->serve->calls, static fn (array $c): bool => $c['method'] === 'command.exec'));
        self::assertCount(1, $execs, 'exactly one command.exec call');

        return $execs[0]['params'];
    }

    public function testAnArgumentlessModelCommandSendsNoArgsKey(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->serve->callReplies['command.exec'] = ['rows' => [], 'effects' => []];
        $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'model', 'args' => []]);

        $params = $this->commandExecParams();
        self::assertSame(['sessionId' => 's1', 'name' => 'model', 'approval' => 'none'], $params);
        self::assertArrayNotHasKey('args', $params);
    }

    public function testAModelCommandWithArgumentsStillSendsThemJoined(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->serve->callReplies['command.exec'] = ['rows' => [], 'effects' => []];
        $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'model', 'args' => ['claude', 'sonnet']]);

        self::assertSame(
            ['sessionId' => 's1', 'name' => 'model', 'approval' => 'none', 'args' => 'claude sonnet'],
            $this->commandExecParams(),
        );
    }

    public function testNewRebindsTheConversationToAFreshSession(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->serve->nextSessionId = 's2';
        $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'new', 'args' => []]);

        $this->assertSame('s2', $this->store->bindings[self::KEY]);
        $this->assertSame('agent:main:fake:group:group-1', \end($this->serve->createdNames));
        $this->assertContains('[session.new {"sessionId":"s2"}]', $this->face->delivered);
    }

    public function testAnUnlistedCommandIsLoggedAndNotAnswered(): void
    {
        $this->build();
        $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'bogus', 'args' => []]);

        $this->assertSame([], $this->face->delivered);
        $this->assertContains('command_unhandled', $this->log->events());
    }

    public function testPairWithoutAHandlerSaysItIsNotWiredAndWithOneHandsOver(): void
    {
        $this->build();
        $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'pair', 'args' => ['x']]);
        $this->assertContains('[pair.not_wired]', $this->face->delivered);

        $seen = [];
        $this->router->setPairHandler(static function (string $key, array $ref, array $args) use (&$seen): void {
            $seen = [$key, $args];
        });
        $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'pair', 'args' => ['code']]);
        $this->assertSame([self::KEY, ['code']], $seen);
    }

    public function testApproveWithoutAnAskAndVerdictSaysTheUsage(): void
    {
        $this->build();
        $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'approve', 'args' => []]);

        $this->assertContains('[approve.usage]', $this->face->delivered);
    }

    public function testAssistantReplyIsChunkedInOrder(): void
    {
        $this->build(4);
        $this->bindWithPrompt();
        $this->emitDurable('assistant.completed', 2, ['content' => 'abcdefghij']);

        $this->assertSame(['abcd', 'efgh', 'ij'], $this->face->delivered);
    }

    public function testTheFirstFailedChunkStopsTheWalkWithOneDeliverFailedRow(): void
    {
        $this->build(4);
        $this->bindWithPrompt();
        $this->face->failAt = [1];
        $this->emitDurable('assistant.completed', 2, ['content' => 'abcdefghij']);

        $this->assertSame(['abcd'], $this->face->delivered);
        $fields = $this->log->fieldsOf('deliver_failed');
        $this->assertNotNull($fields);
        $this->assertSame(2, $fields['chunk']);
        $this->assertSame(3, $fields['of']);
        $this->assertTrue($fields['stopped']);
    }

    public function testADurableEventAtOrBelowTheCursorIsNotReapplied(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->emitDurable('assistant.completed', 2, ['content' => 'once']);
        $this->emitDurable('assistant.completed', 2, ['content' => 'once']);
        $this->emitDurable('assistant.completed', 1, ['content' => 'older']);

        $this->assertSame(['once'], $this->face->delivered);
    }

    public function testAnEphemeralEventWithoutASeqIsIgnored(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->serve->emit(['sessionId' => 's1', 'type' => 'assistant.completed', 'durable' => false, 'data' => ['content' => 'ghost']]);

        $this->assertSame([], $this->face->delivered);
    }

    public function testAMediaRefusalWithoutAMediaRuleFailsTheTurnWithoutARetry(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->serve->sendOutcomes = [new \RuntimeException('images_not_a_list')];
        $this->router->inbound('fake', self::KEY, self::REF, 'look', false, null, [['mime' => 'image/png', 'data' => 'x']]);

        $this->assertCount(2, $this->serve->sent);
        $this->assertContains('\[prompt.failed {"error":"images_not_a_list"}\]', $this->face->delivered);
    }

    public function testAClassifiedMediaRefusalRetriesOnceWithoutAttachments(): void
    {
        $args = $this->ctorArgs();
        $this->face = new FakeFace('fake', 1000);
        $this->router = new class(...$args) extends PlainRouter {
            protected function isMediaRefusal(\Throwable $error): bool
            {
                return $error->getMessage() === 'images_not_a_list';
            }
        };
        $this->router->addChannel($this->face, 'acc');
        $this->bindWithPrompt();
        $this->serve->sendOutcomes = [new \RuntimeException('images_not_a_list')];
        $this->router->inbound('fake', self::KEY, self::REF, 'look', false, null, [['mime' => 'image/png', 'data' => 'x']]);

        $this->assertCount(3, $this->serve->sent);
        $this->assertSame([], $this->serve->sent[2]['images']);
        $this->assertSame('<fenced>look</fenced>', $this->serve->sent[2]['text']);
        $this->assertContains('[media.refused]', $this->face->delivered);
    }

    public function testAnApprovalIsPresentedAndAnsweredWithItsBoundNonce(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);
        $nonce = $this->face->approvals[0]['nonce'];
        $this->assertNotSame('', $nonce);

        $this->router->answerApproval('s1', 'a1', 'once', ['userId' => 'u1'], $nonce, self::KEY, 'button');

        $this->assertSame([['sessionId' => 's1', 'askId' => 'a1', 'reply' => 'once', 'note' => 'u1']], $this->serve->permissionAnswers);
    }

    public function testAButtonAnswerWithTheWrongNonceIsRefusedBeforeTheWire(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);

        $this->router->answerApproval('s1', 'a1', 'once', ['userId' => 'u1'], 'forged', self::KEY, 'button');

        $this->assertSame([], $this->serve->permissionAnswers);
        $this->assertContains('[approval.refused]', $this->face->delivered);
        $this->assertContains('approval_answer_unbound', $this->log->events());
    }

    public function testAnAnswerFromAnotherConversationIsRefusedEvenWithTheRightNonce(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);
        $nonce = $this->face->approvals[0]['nonce'];

        $this->router->answerApproval('s1', 'a1', 'once', ['userId' => 'u1'], $nonce, 'fake:acc:group-2', 'button');

        $this->assertSame([], $this->serve->permissionAnswers);
    }

    /**
     * Sent to the host as a refusal, it would let anybody in the chat end what an approver is
     * about to allow.
     */
    public function testAnAnswerFromOutsideTheRosterIsIgnoredAndTheAskStaysOpen(): void
    {
        $this->build(1000, ['approvals' => ['approvers' => ['u1']]]);
        $this->bindWithPrompt();
        $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);
        $nonce = $this->face->approvals[0]['nonce'];

        foreach (['once', 'always', 'reject'] as $verdict) {
            $this->router->answerByAskId('a1', $verdict, ['userId' => 'u2'], $nonce, self::KEY, 'button', self::REF);
            $this->router->answerApproval('s1', 'a1', $verdict, ['userId' => 'u2'], $nonce, self::KEY, 'button', self::REF);
        }

        $this->assertSame([], $this->serve->permissionAnswers, 'the host hears of none of it');
        $this->assertSame([], $this->face->retired);
        $this->assertSame(1, $this->timesTold(), 'the person is told once, not once per click');

        $this->router->answerByAskId('a1', 'once', ['userId' => 'u1'], $nonce, self::KEY, 'button');
        $this->assertSame(['once'], \array_column($this->serve->permissionAnswers, 'reply'), 'the approver can still answer');
    }

    public function testEachPersonIsToldOncePerAsk(): void
    {
        $this->build(1000, ['approvals' => ['approvers' => ['u1']]]);
        $this->bindWithPrompt();
        foreach (['a1', 'a2'] as $seq => $askId) {
            $this->emitDurable('permission.requested', $seq + 2, ['askId' => $askId, ...self::CALL]);
            foreach (['u2', 'u3', 'u2'] as $user) {
                $this->router->answerByAskId($askId, 'once', ['userId' => $user], '', self::KEY, 'button', self::REF);
            }
        }

        $this->assertSame(4, $this->timesTold());
    }

    /** They may have answered from another conversation than the one the ask was shown in. */
    public function testThePersonIsToldWhereTheyAnswered(): void
    {
        $this->build(1000, ['approvals' => ['approvers' => ['u1']]]);
        $other = new FakeFace('fake', 1000);
        $this->router->addChannel($other, 'acc2');
        $this->bindWithPrompt();
        $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);

        $this->router->runCommand('fake', 'fake:acc2:group-2', ['conversationId' => 'c2', '__actor' => ['userId' => 'u2']], ['name' => 'approve', 'args' => ['a1', 'deny']]);

        $this->assertSame([], $this->serve->permissionAnswers);
        $this->assertSame(['[approval.not_yours]'], $other->delivered);
        $this->assertSame(0, $this->timesTold());
    }

    /** An ask this process never showed is not looked up for them either. */
    public function testAnUnknownAskIsNotLookedUpForAPersonOutsideTheRoster(): void
    {
        $this->build(1000, ['approvals' => ['approvers' => ['u1']]]);
        $this->router->answerByAskId('a9', 'once', ['userId' => 'u2'], '', self::KEY, 'text', self::REF);

        $this->assertNotContains('permission.pending', \array_column($this->serve->calls, 'method'));
        $this->assertSame(1, $this->timesTold());
    }

    /** An open roster lets everybody answer, but somebody has to be there; a blank entry names nobody. */
    public function testAnAnswerWithoutAPersonIsNobodysOnAnyRoster(): void
    {
        foreach ([[], ['u1'], ['', 'text-fallback']] as $approvers) {
            $this->build(1000, ['approvals' => ['approvers' => $approvers]]);
            $this->bindWithPrompt();
            $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);
            $nonce = $this->face->approvals[0]['nonce'];

            foreach (['once', 'always', 'reject'] as $verdict) {
                foreach ([[], ['userId' => ''], ['name' => 'Jane']] as $actor) {
                    $this->router->answerApproval('s1', 'a1', $verdict, $actor, $nonce, self::KEY, 'button', self::REF);
                    $this->router->answerByAskId('a1', $verdict, $actor, $nonce, self::KEY, 'button', self::REF);
                }
                $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'approve', 'args' => ['a1', $verdict]]);
            }

            $this->assertSame([], $this->serve->permissionAnswers, \implode(',', $approvers));
            $this->assertSame(1, $this->timesTold());
        }
    }

    private function timesTold(): int
    {
        return \count(\array_keys($this->face->delivered, '[approval.not_yours]', true));
    }

    /** The agent reads the note as the reason of the refusal, so a bare name says too little, and the name is as untrusted as a message. */
    public function testAnApproversRefusalSaysWhoRefused(): void
    {
        foreach ([[['userId' => 'u1', 'name' => 'Bob'], 'refused by <fenced>Bob</fenced>'], [['userId' => 'u1'], 'refused by <fenced>u1</fenced>'], [['userId' => 'u1', 'name' => ''], 'refused by an approver in the channel']] as [$actor, $note]) {
            $this->build(1000, ['approvals' => ['approvers' => ['u1']]]);
            $this->bindWithPrompt();
            $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);

            $this->router->answerApproval('s1', 'a1', 'reject', $actor, $this->face->approvals[0]['nonce'], self::KEY, 'button');

            $this->assertSame([['sessionId' => 's1', 'askId' => 'a1', 'reply' => 'reject', 'note' => $note]], $this->serve->permissionAnswers);
        }
    }

    public function testAlwaysWithAnOpenRosterStaysOpenAndSaysWhyItIsRefused(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);
        $nonce = $this->face->approvals[0]['nonce'];

        $this->router->answerApproval('s1', 'a1', 'always', ['userId' => 'u1'], $nonce, self::KEY, 'button');

        $this->assertSame([], $this->serve->permissionAnswers);
        $this->assertContains('[approval.always_needs_approver]', $this->face->delivered);
    }

    /** Passed on, the approver's name (or a plain yes) would reach the agent as what the user answered. */
    public function testApprovingAQuestionOfTheAgentsAnswersNothingAndLeavesItOpen(): void
    {
        foreach (['once', 'always'] as $verdict) {
            $this->build(1000, ['approvals' => ['approvers' => ['u1']]]);
            $this->bindWithPrompt();
            $this->emitDurable('permission.requested', 2, ['askId' => 'a1', 'tool' => 'AskUser', 'source' => 'tool:AskUser', 'arguments' => ['question' => 'Which store?', 'options' => ['SQLite', 'Postgres']]]);
            $nonce = $this->face->approvals[0]['nonce'];

            $this->router->answerApproval('s1', 'a1', $verdict, ['userId' => 'u1', 'name' => 'Bob'], $nonce, self::KEY, 'button');
            $this->assertSame([], $this->serve->permissionAnswers, $verdict);
            $this->assertContains('[approval.is_question]', $this->face->delivered);

            $this->router->answerApproval('s1', 'a1', 'reject', ['userId' => 'u1', 'name' => 'Bob'], $nonce, self::KEY, 'button');
            $this->assertSame([['sessionId' => 's1', 'askId' => 'a1', 'reply' => 'reject', 'note' => 'refused by <fenced>Bob</fenced>']], $this->serve->permissionAnswers);
        }
    }

    /** A hook that asks about the call puts an approval like any other. */
    public function testAHooksQuestionAboutAnAskUserCallIsApproved(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->emitDurable('permission.requested', 2, ['askId' => 'a1', 'tool' => 'AskUser', 'source' => 'hook:confirm', 'arguments' => ['question' => 'Which store?'], 'options' => ['once', 'reject']]);

        $this->router->answerApproval('s1', 'a1', 'once', ['userId' => 'u1'], $this->face->approvals[0]['nonce'], self::KEY, 'button');

        $this->assertSame('once', $this->serve->permissionAnswers[0]['reply'] ?? null);
    }

    /** `/approve` after a restart: what the ask is comes from the host, and an ask it does not list is not approved. */
    public function testATextApprovalOfAnAskNeverPresentedHereLooksUpWhatItIs(): void
    {
        $asks = [
            'one of another conversation' => [[...self::CALL, 'sessionId' => 's2'], '[approval.refused]'],
            'a question' => [['tool' => 'AskUser', 'source' => 'tool:AskUser'], '[approval.is_question]'],
            'none' => [null, '[approval.refused]'],
        ];
        foreach ($asks as $name => [$ask, $said]) {
            $this->build();
            $this->bindWithPrompt();
            $this->serve->callReplies['permission.pending'] = ['items' => $ask === null ? [] : [['askId' => 'a9', 'sessionId' => 's1', ...$ask]]];

            $this->router->runCommand('fake', self::KEY, [...self::REF, '__actor' => ['userId' => 'u1']], ['name' => 'approve', 'args' => ['a9', 'once']]);

            $this->assertSame([], $this->serve->permissionAnswers, $name);
            $this->assertSame([$said], $this->face->delivered, $name);
        }
    }

    public function testAResolvedApprovalIsRetiredOnEveryFace(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);
        $this->emitDurable('permission.resolved', 3, ['askId' => 'a1', 'reply' => 'once']);

        $this->assertCount(1, $this->face->retired);
        $this->assertSame('a1', $this->face->retired[0]['askId']);
        $this->assertSame('[approve.resolved_once {"who":""}]', $this->face->retired[0]['line']);
    }

    public function testATextAnswerForAnAskTheProcessNeverPresentedAsksTheServeForIt(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->serve->callReplies['permission.pending'] = ['pending' => [['askId' => 'a9', 'sessionId' => 's1', ...self::CALL]]];

        $this->router->answerByAskId('a9', 'once', ['userId' => 'u1'], '', self::KEY, 'text');

        $this->assertContains('permission.pending', \array_column($this->serve->calls, 'method'));
        $this->assertSame([], $this->serve->permissionAnswers, 'nobody here has seen what it would run');
        $this->assertStringContainsString('command: "ls"', \implode('', $this->face->delivered));

        $this->router->answerByAskId('a9', 'once', ['userId' => 'u1'], '', self::KEY, 'text');
        $this->assertSame([['sessionId' => 's1', 'askId' => 'a9', 'reply' => 'once', 'note' => 'u1']], $this->serve->permissionAnswers);
    }

    public function testAPresentedAskIsAnsweredThroughTheSessionItsEventNamedWithoutThePrimaryPoll(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->emitDurable('permission.requested', 2, ['askId' => 'a1', ...self::CALL]);
        $this->serve->callReplies['permission.pending'] = ['pending' => []];

        $this->router->answerByAskId('a1', 'once', ['userId' => 'u1'], '', self::KEY, 'text');

        $this->assertNotContains('permission.pending', \array_column($this->serve->calls, 'method'), 'the event recorded the ask\'s session, so no fallback poll runs');
        $this->assertSame([['sessionId' => 's1', 'askId' => 'a1', 'reply' => 'once', 'note' => 'u1']], $this->serve->permissionAnswers);
    }

    /**
     * Design 5.2 and Q11: a routed ask no event presented is only reachable through the primary-only
     * fallback poll. When that poll is empty the ask stays unanswered, and the gap is pinned here.
     */
    public function testARoutedAskNoEventPresentedStaysUnansweredWhenThePrimaryPollIsEmpty(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->serve->callReplies['permission.pending'] = ['pending' => []];

        $this->router->answerByAskId('a8', 'once', ['userId' => 'u1'], '', self::KEY, 'text');

        $this->assertContains('permission.pending', \array_column($this->serve->calls, 'method'), 'the fallback poll runs for an ask no event presented');
        $this->assertSame([], $this->serve->permissionAnswers, 'an empty primary poll answers nothing for a routed ask');
    }

    public function testAReplayGapIsDisclosedAndTheCursorAdvancesToThroughSeq(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->store->noteSeqForSession('s1', 1);
        $this->serve->followResult('s1', [
            'reset' => true,
            'throughSeq' => 4,
            'snapshot' => ['messages' => [['role' => 'user'], ['role' => 'assistant']]],
        ]);

        $fields = $this->log->fieldsOf('reset_snapshot_discarded');
        $this->assertNotNull($fields);
        $this->assertSame(2, $fields['snapshotDropped']);
        $this->assertContains('[replay.gap {"from":"2","to":"4","count":"2"}]', $this->face->delivered);
        $this->assertSame(4, $this->store->cursorForSession('s1'));
    }

    public function testTheDefaultConfirmsAnInboundAfterItsDispatch(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->store->ops = [];
        $this->bindWithPrompt('hello', 'm1');

        $this->assertSame(['remember', 'confirm'], $this->store->ops);
    }

    public function testAnOverrideCanConfirmAnInboundBeforeItsDispatch(): void
    {
        $args = $this->ctorArgs();
        $this->router = new class(...$args) extends PlainRouter {
            protected function confirmsInboundFirst(): bool
            {
                return true;
            }
        };
        $this->face = new FakeFace('fake', 1000);
        $this->router->addChannel($this->face, 'acc');
        $this->bindWithPrompt();
        $this->store->ops = [];
        $this->bindWithPrompt('hello', 'm1');

        $this->assertSame(['confirm', 'remember'], $this->store->ops);
    }

    public function testAnOverrideSuppliesTheSessionGrammar(): void
    {
        $args = $this->ctorArgs();
        $this->router = new class(...$args) extends PlainRouter {
            protected function sessionName(string $key): string
            {
                return 'custom:' . $key;
            }
        };
        $this->face = new FakeFace('fake', 1000);
        $this->router->addChannel($this->face, 'acc');
        $this->bindWithPrompt();

        $this->assertSame(['custom:fake:acc:group-1'], $this->serve->createdNames);
    }

    public function testChannelLooksUpByExactNameAndTheFirstFaceServesThePlatformAlias(): void
    {
        $this->build();
        $second = new FakeFace('fake');
        $this->router->addChannel($second, 'acc2');

        $this->assertSame($this->face, $this->router->channel('fake:acc'));
        $this->assertSame($second, $this->router->channel('fake:acc2'));
        // The bare platform name is the alias kept for the first face registered.
        $this->assertSame($this->face, $this->router->channel('fake'));
        $this->assertNull($this->router->channel('fake:gone'));
        $this->assertNull($this->router->channel('other'));
    }

    public function testAllChannelsListsEveryRegisteredFace(): void
    {
        $this->build();
        $this->assertSame([$this->face], $this->distinctFaces($this->router->allChannels()));

        $second = new FakeFace('fake');
        $this->router->addChannel($second, 'acc2');
        $faces = $this->distinctFaces($this->router->allChannels());

        $this->assertSame([$this->face, $second], $faces);
    }

    /**
     * Identity dedupe: two FakeFace instances can compare equal by value, so
     * array_unique(SORT_REGULAR) would merge distinct faces.
     *
     * @param list<\SugarCraft\Plugins\Bridge\PlatformFace> $faces
     * @return list<\SugarCraft\Plugins\Bridge\PlatformFace>
     */
    private function distinctFaces(array $faces): array
    {
        $seen = [];
        foreach ($faces as $face) {
            $seen[\spl_object_id($face)] = $face;
        }

        return \array_values($seen);
    }

    public function testClaimInboundAcceptsTheFirstDeliveryOnly(): void
    {
        $this->build();

        $this->assertTrue($this->router->claimInbound('fake', 'acc', 'm1'));
        $this->assertFalse($this->router->claimInbound('fake', 'acc', 'm1'));
        $this->assertTrue($this->router->claimInbound('fake', 'acc', 'm2'));
        $this->assertTrue($this->router->claimInbound('fake', 'other', 'm1'), 'another account in the same room answers for itself');
    }

    public function testConfirmInboundForwardsToTheStore(): void
    {
        $this->build();
        $this->store->ops = [];

        $this->router->confirmInbound('fake', 'acc', 'm1');

        $this->assertSame(['confirm'], $this->store->ops);
    }

    public function testReleaseBindingForgetsTheConversationBinding(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->assertSame('s1', $this->store->bindings[self::KEY]);

        $this->router->releaseBinding(self::KEY);

        $this->assertArrayNotHasKey(self::KEY, $this->store->bindings);
    }

    public function testAdoptBindingsResubscribesEveryBoundConversationFromItsCursor(): void
    {
        $this->build();
        $this->bindWithPrompt();
        $this->store->bind('fake:acc:other', 's2');
        $this->store->noteSeqForSession('s2', 5);
        $this->serve->calls = [];

        $this->router->adoptBindings();

        $follows = \array_values(\array_filter($this->serve->calls, static fn (array $c): bool => $c['method'] === 'follow'));
        $this->assertSame(
            [
                ['sessionId' => 's1', 'afterSeq' => null],
                ['sessionId' => 's2', 'afterSeq' => 5],
            ],
            \array_column($follows, 'params'),
        );
    }

    public function testAdoptBindingsWithNoBindingsSubscribesNothing(): void
    {
        $this->build();
        $this->serve->calls = [];

        $this->router->adoptBindings();

        $this->assertSame([], $this->serve->calls);
    }

    public function testTheCoreHasNoImportOfAnyBundleNamespace(): void
    {
        $dir = \dirname(__DIR__, 2) . '/src/Bridge';
        $files = \glob($dir . '/*.php');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertStringNotContainsString('CandyCode\\Bundles\\', (string) \file_get_contents($file), $file);
        }
    }
}
