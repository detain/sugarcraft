<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Bridge\ConversationRouterCore;
use SugarCraft\Plugins\Host\AuthorizesSessions;
use SugarCraft\Plugins\Tests\Bridge\Support\AccessBench;
use SugarCraft\Plugins\Tests\Bridge\Support\AccessRouter;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeFace;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeRefusedCall;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeTextGuard;
use SugarCraft\Plugins\Tests\Bridge\Support\FixedChunkSplitter;
use SugarCraft\Plugins\Tests\Bridge\Support\MemorySessionStore;
use SugarCraft\Plugins\Tests\Support\Scratch;

/**
 * The router of a bot with access control on: what it does is done for the sender, and what
 * it answers itself goes by the sender's policy. In the bench Alice is an admin, Bob only
 * reads, and Erin may answer the requests of their own turns.
 */
final class RouterAccessTest extends TestCase
{
    private const KEY = 'fake:acc:group-1';
    private const REF = ['conversationId' => 'c1'];

    private string $dir;
    private AccessBench $bench;
    private FakeFace $face;
    private MemorySessionStore $store;
    private ConversationRouterCore $router;

    protected function setUp(): void
    {
        $this->dir = Scratch::dir('router-access');
        $this->start();
    }

    protected function tearDown(): void
    {
        Scratch::remove($this->dir);
    }

    /** @param array<string, mixed> $policy */
    private function start(array $policy = []): void
    {
        $this->bench = new AccessBench($this->dir);
        $this->store = new MemorySessionStore();
        $this->store->bindings[self::KEY] = 's1';
        $this->store->conversations['s1'] = ['key' => self::KEY, 'ref' => self::REF];
        $this->router = new AccessRouter(
            $this->bench->people,
            $this->store,
            $this->bench->log,
            new FakeTextGuard(),
            new FixedChunkSplitter(),
            $this->bench->loop,
            static fn (string $key, array $params = []): string => $key,
            // The roster has no say with access control on, whoever it names.
            $policy + ['approvals' => ['approvers' => ['bob']]],
        );
        $this->face = new FakeFace(limit: 4000);
        $this->router->addChannel($this->face, 'acc');
    }

    private function say(string $who, string $text, bool $mention = false): void
    {
        $this->router->inbound('fake', self::KEY, self::REF, $text, $mention, actor: $this->bench->actor($who));
    }

    /** @param list<string> $args */
    private function command(string $who, string $name, array $args = []): void
    {
        $this->router->runCommand('fake', self::KEY, self::REF + ['__actor' => $this->bench->actor($who)], ['name' => $name, 'args' => $args]);
    }

    /** @return list<string> what was done for somebody, without the authorizations */
    private function done(): array
    {
        return \array_values(\array_filter(self::plain($this->bench->host->calls), static fn (string $call): bool => !\str_starts_with($call, 'authorize')));
    }

    /**
     * @param list<string> $calls
     *
     * @return list<string> without the fence around what somebody wrote
     */
    private static function plain(array $calls): array
    {
        return \str_replace(['<fenced>', '</fenced>'], '', $calls);
    }

    private function ask(string $askId, ?string $whose): void
    {
        $this->bench->host->push('s1', 'permission.requested', ['askId' => $askId, 'tool' => 'Bash', 'arguments' => ['command' => 'touch x'], 'options' => ['once', 'always', 'reject'], 'alwaysScope' => ['tool' => 'Bash', 'pattern' => 'touch *'], 'reason' => 'r', 'principalId' => $whose], $this->store->cursorForSession('s1') + 1);
    }

    public function testAMessageIsSentForItsSender(): void
    {
        $this->say('alice', 'hello');
        $this->say('bob', 'me too');

        self::assertSame(['send s1 queue hello for alice', 'send s1 queue me too for bob'], $this->done());
    }

    public function testNothingIsSentForSomebodyNobodyLetIn(): void
    {
        $this->router->inbound('fake', self::KEY, self::REF, 'hello', true, actor: ['userId' => 'alice', 'name' => 'Alice']);
        foreach (['new', 'stop', 'model', 'queue', 'approve', 'pair'] as $name) {
            $this->router->runCommand('fake', self::KEY, self::REF + ['__actor' => ['userId' => 'alice']], ['name' => $name, 'args' => ['x', 'once']]);
        }

        self::assertSame([], $this->bench->host->calls);
    }

    public function testTheFirstMessageOfAConversationMakesASessionForItsSender(): void
    {
        $this->store->bindings = [];
        $this->say('bob', 'hello');

        self::assertSame(['create', 'authorize s1 bob Read', 'send s1 queue hello for bob'], self::plain($this->bench->host->calls));
    }

    /** Alice wrote while the first session of the conversation was being made for Bob. */
    public function testSomebodyElsesRemovalDoesNotLoseAMessage(): void
    {
        $this->store->bindings = [];
        $this->bench->host->hold = true;
        $this->say('bob', 'one');
        $this->say('alice', 'two');
        $this->say('alice', 'three');
        $this->bench->people->withdraw(AccessBench::person('bob'));
        $this->bench->host->release();

        self::assertSame(['create', 'create', 'send s2 queue two for alice', 'send s2 queue three for alice'], $this->done());
        self::assertSame(['access ended'], $this->face->delivered, 'for Bob, and nobody else');
    }

    public function testWhoWroteLastIsNotStoredWithTheReplyAddress(): void
    {
        $this->command('alice', 'new');
        $this->command('alice', 'queue', ['later']);

        self::assertStringNotContainsString('alice@example.com', (string) \json_encode($this->store->conversations));
    }

    public function testInterruptingIsLeftToTheHostWhichKnowsWhoseTurnRuns(): void
    {
        $this->start(['queue' => ['mode' => 'interrupt']]);
        $this->bench->host->push('s1', 'session.status', ['status' => 'busy']);
        $this->say('bob', 'do this instead', true);

        self::assertSame(['send s1 interrupt do this instead for bob'], $this->done());
    }

    public function testCollectedMessagesAreMergedWithTheSendersOwnOnly(): void
    {
        $this->start(['queue' => ['mode' => 'collect']]);
        $gate = new \SugarCraft\Plugins\Support\QueueGate($this->bench->loop);
        $this->router->setQueueGate($gate);
        $this->say('bob', 'one');
        $this->say('alice', 'two');
        $this->say('bob', 'three');
        foreach ($this->bench->loop->timers as $timer) {
            ($timer->getCallback())($timer);
        }

        self::assertSame(["send s1 queue Messages sent together:\n\none\n\nthree for bob", 'send s1 queue two for alice'], $this->done());
    }

    /** @return iterable<string, array{string, string, list<string>, list<string>}> who, command, what is done, what is said */
    public static function commands(): iterable
    {
        yield 'new, listed' => ['alice', 'new', ['create'], ['session.new']];
        yield 'new, not listed' => ['bob', 'new', [], ['access command new']];
        yield 'model, listed' => ['alice', 'model', ['exec s1 model for alice'], ['turn.done']];
        yield 'model, not listed' => ['bob', 'model', [], ['access command model']];
        yield 'queue, listed' => ['bob', 'queue', ['send s1 queue x for bob'], []];
        yield 'stop, which the host judges' => ['bob', 'stop', ['cancel s1 for bob'], ['turn.cancelled']];
        yield 'pair, listed, and approving for all' => ['alice', 'pair', [], ['pair.not_wired']];
        yield 'pair, listed, but approving only their own' => ['erin', 'pair', [], ['access command pair']];
        yield 'pair, not listed' => ['bob', 'pair', [], ['access command pair']];
    }

    /**
     * @param list<string> $done
     * @param list<string> $said
     */
    #[DataProvider('commands')]
    public function testACommandGoesByThePolicyOfItsSender(string $who, string $name, array $done, array $said): void
    {
        $this->command($who, $name, ['x']);

        self::assertSame($done, $this->done());
        self::assertSame($said, $this->face->delivered);
    }

    public function testTheHostsOwnWordsReachWhoMayNotStopATurn(): void
    {
        $this->bench->host->refuses = new FakeRefusedCall(AuthorizesSessions::DENIED, 'That turn is not yours.');
        $this->command('bob', 'stop');

        self::assertSame(['That turn is not yours.'], $this->face->delivered);
    }

    /** @return iterable<string, array{string, ?string, string, ?string, list<string>}> who, whose ask, verdict, sent as, said */
    public static function answers(): iterable
    {
        yield 'an admin allows somebody else' => ['alice', 'erin', 'once', 'once', []];
        yield 'an admin allows for good' => ['alice', 'erin', 'always', 'always', []];
        yield 'their own' => ['erin', 'erin', 'once', 'once', []];
        yield 'their own, for good' => ['erin', 'erin', 'always', null, ['approval.no_always']];
        yield 'their own, denied' => ['erin', 'erin', 'deny', 'reject', []];
        yield 'somebody else\'s' => ['erin', 'alice', 'once', null, ['approval.not_yours']];
        yield 'denying somebody else\'s' => ['erin', 'alice', 'deny', null, ['approval.not_yours']];
        yield 'nobody knows whose, so the host decides' => ['erin', null, 'once', 'once', []];
        yield 'somebody on the roster without the right' => ['bob', 'bob', 'once', null, ['approval.not_yours']];
    }

    /** @param list<string> $said */
    #[DataProvider('answers')]
    public function testAnAnswerCountsByTheLevelOfWhoGivesIt(string $who, ?string $whose, string $verdict, ?string $reply, array $said): void
    {
        $this->ask('a1', $whose);
        self::assertTrue($this->face->approvals[0]['prompt']->allows('always'), 'it is offered, since somebody may');
        $this->command($who, 'approve', ['a1', $verdict]);

        self::assertSame($reply === null ? [] : ["respond s1 a1 {$reply} for {$who}"], $this->done());
        self::assertSame($said, $this->face->delivered);
    }

    #[DataProvider('answers')]
    public function testAButtonIsJudgedLikeAnAnswerInWords(string $who, ?string $whose, string $verdict, ?string $reply): void
    {
        $this->ask('a1', $whose);
        $this->router->answerByAskId('a1', ConversationRouterCore::VERDICTS[$verdict], $this->bench->actor($who), $this->face->approvals[0]['nonce'], self::KEY, 'button', self::REF);

        self::assertSame($reply === null ? [] : ["respond s1 a1 {$reply} for {$who}"], $this->done());
    }

    public function testTheHostsRefusalOfAnAnswerIsSaid(): void
    {
        $this->ask('a1', null);
        $this->bench->host->refuses = new FakeRefusedCall(AuthorizesSessions::DENIED, 'That request came up for somebody else.');
        $this->command('erin', 'approve', ['a1', 'once']);

        self::assertSame(['That request came up for somebody else.'], $this->face->delivered);
    }

    public function testATurnThatEndedBecauseOfARemovalSaysSo(): void
    {
        $this->say('alice', 'work');
        $this->bench->host->push('s1', 'session.status', ['status' => 'busy'], 1);
        $this->bench->people->withdraw(AccessBench::person('alice'));
        $this->bench->host->push('s1', 'turn.completed', ['stopReason' => 'cancelled'], 2);
        $this->bench->host->push('s1', 'turn.completed', ['stopReason' => 'cancelled'], 3);

        self::assertSame(['access stopped'], $this->face->delivered);
    }

    public function testATurnSomebodyStoppedDoesNotSpeakOfAccess(): void
    {
        $this->say('alice', 'work');
        $this->bench->host->push('s1', 'session.status', ['status' => 'busy'], 1);
        $this->bench->people->withdraw(AccessBench::person('alice'));
        // It ran for somebody else and went on; the next one is stopped by hand.
        $this->bench->host->push('s1', 'turn.started', [], 2);
        $this->bench->host->push('s1', 'turn.completed', ['stopReason' => 'cancelled'], 3);

        self::assertSame([], $this->face->delivered);
    }

    public function testASenderWhoLostTheirAccessMeanwhileIsToldSo(): void
    {
        $actor = $this->bench->actor('bob');
        $this->bench->people->withdraw(AccessBench::person('bob'), Place::Room);
        $this->router->inbound('fake', self::KEY, self::REF, 'late', false, actor: $actor);
        $this->store->bindings = [];
        $this->router->inbound('fake', self::KEY, self::REF, 'late', false, actor: $actor);

        self::assertSame([], $this->bench->host->calls);
        self::assertSame(['access ended', 'access ended'], $this->face->delivered);
    }
}
