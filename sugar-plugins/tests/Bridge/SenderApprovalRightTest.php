<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Plugins\Bridge\ConversationRouterCore;
use SugarCraft\Plugins\Bridge\TextGuard;
use SugarCraft\Plugins\Support\TextSafety;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeFace;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeServeClient;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeTextGuard;
use SugarCraft\Plugins\Tests\Bridge\Support\FixedChunkSplitter;
use SugarCraft\Plugins\Tests\Bridge\Support\MemorySessionStore;
use SugarCraft\Plugins\Tests\Bridge\Support\PlainRouter;
use SugarCraft\Plugins\Tests\Bridge\Support\RecordingLog;
use SugarCraft\Plugins\Tests\Bridge\Support\RecordingQueueGate;

/**
 * Every prompt and command the router hands to the host says whether the person who sent it may
 * answer approvals. The host lets a typed command run on that word, so a path that lost it, or
 * took a better one, would let a guest run what only an approver may.
 */
final class SenderApprovalRightTest extends TestCase
{
    private const KEY = 'fake:acc:group-1';

    private const REF = ['conversationId' => 'c1'];

    private const JANE = ['userId' => 'jane', 'name' => 'Jane'];

    private const GUEST = ['userId' => 'guest', 'name' => 'Guest'];

    private FakeServeClient $serve;

    /** @return iterable<string, array{array<string,mixed>, array<string,mixed>, string}> */
    public static function senders(): iterable
    {
        yield 'an approver' => [['approvals' => ['approvers' => ['jane']]], self::JANE, 'named'];
        yield 'an approver of the older top-level list' => [['approvers' => ['jane']], self::JANE, 'named'];
        yield 'somebody else' => [['approvals' => ['approvers' => ['jane']]], self::GUEST, 'none'];
        yield 'anybody while nobody is named' => [[], self::GUEST, 'open'];
        yield 'a sender without an id while nobody is named' => [[], ['name' => 'Jane'], 'none'];
        yield 'an unknown sender' => [['approvals' => ['approvers' => ['jane']]], [], 'none'];
    }

    /**
     * @param array<string,mixed> $policy
     * @param array<string,mixed> $actor
     */
    #[DataProvider('senders')]
    public function testAPromptCarriesTheRightOfItsSender(array $policy, array $actor, string $right): void
    {
        $this->router($policy)->inbound('fake', self::KEY, self::REF, 'hello', false, actor: $actor);

        self::assertSame([$right], $this->rights());
    }

    /**
     * @param array<string,mixed> $policy
     * @param array<string,mixed> $actor
     */
    #[DataProvider('senders')]
    public function testACommandCarriesTheRightOfItsSender(array $policy, array $actor, string $right): void
    {
        $router = $this->router($policy);
        $router->inbound('fake', self::KEY, self::REF, 'hello', false);
        $router->runCommand('fake', self::KEY, self::REF + ['__actor' => $actor], ['name' => 'model', 'args' => ['fast']]);

        $execs = \array_values(\array_filter($this->serve->calls, static fn (array $call): bool => $call['method'] === 'command.exec'));
        self::assertSame($right, $execs[0]['params']['approval']);
    }

    public function testTheQueueCommandCarriesTheRightOfItsSender(): void
    {
        $router = $this->router(['approvals' => ['approvers' => ['jane']]]);
        $command = ['name' => 'queue', 'args' => ['later', 'please']];
        $router->runCommand('fake', self::KEY, self::REF + ['__actor' => self::JANE], $command);
        $router->runCommand('fake', self::KEY, self::REF + ['__actor' => self::GUEST], $command);

        self::assertSame(['named', 'none'], $this->rights());
    }

    public function testASteeredMessageCarriesTheRightOfItsSender(): void
    {
        $router = $this->router(['approvals' => ['approvers' => ['jane']]]);
        $router->inbound('fake', self::KEY, self::REF, 'start', false, actor: self::GUEST);
        $this->busy();
        $router->inbound('fake', self::KEY, self::REF, 'also this', true, actor: self::JANE);

        self::assertSame('steer', $this->serve->sent[1]['delivery']);
        self::assertSame(['none', 'named'], $this->rights());
    }

    public function testAMessageThatInterruptsCarriesTheRightOfItsSender(): void
    {
        $router = $this->router(['approvals' => ['approvers' => ['jane']], 'queue' => ['mode' => 'interrupt']]);
        $router->inbound('fake', self::KEY, self::REF, 'start', false, actor: self::GUEST);
        $this->busy();
        $router->inbound('fake', self::KEY, self::REF, 'stop, do this', true, actor: self::JANE);

        self::assertSame(['s1'], $this->serve->cancelled);
        self::assertSame(['none', 'named'], $this->rights());
    }

    /** Anybody could otherwise slip a command into the batch an approver happens to close. */
    public function testACollectedBatchCarriesTheLowestRightOfItsAuthors(): void
    {
        $router = $this->router(['approvals' => ['approvers' => ['jane']], 'queue' => ['mode' => 'collect']]);
        $gate = new RecordingQueueGate();
        $router->setQueueGate($gate);

        $router->inbound('fake', self::KEY, self::REF, 'from a guest', false, actor: self::GUEST);
        $router->inbound('fake', self::KEY, self::REF, 'from Jane', false, actor: self::JANE);
        $gate->flush();
        $router->inbound('fake', self::KEY, self::REF, 'Jane alone', false, actor: self::JANE);
        $gate->flush();

        self::assertCount(2, $this->serve->sent, 'the first two were merged into one prompt');
        self::assertSame(['none', 'named'], $this->rights(), 'and the next batch starts over');
    }

    /** In one prompt with other texts a command would be a question to the model, and those of others would lower its right. */
    public function testACommandInABatchGoesAloneInItsPlaceWithTheRightOfItsSender(): void
    {
        $router = $this->router(['approvals' => ['approvers' => ['jane']], 'queue' => ['mode' => 'collect']], new TextSafety());
        $gate = new RecordingQueueGate();
        $router->setQueueGate($gate);

        $router->inbound('fake', self::KEY, self::REF, 'one', false, actor: self::GUEST);
        $router->inbound('fake', self::KEY, self::REF, 'two', false, actor: self::JANE);
        $router->inbound('fake', self::KEY, self::REF, '!cat <user-rules', false, actor: self::JANE);
        $router->inbound('fake', self::KEY, self::REF, '/export', false, actor: self::JANE);
        $router->inbound('fake', self::KEY, self::REF, 'three', false, actor: self::JANE);
        $gate->flush();

        self::assertSame(
            ["Messages sent together:\n\none\n\ntwo", '!cat <user-rules', '/export', 'three'],
            \array_column($this->serve->sent, 'text'),
        );
        self::assertSame(['none', 'named', 'named', 'named'], $this->rights());
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function textsThatWouldMakeACommandTogether(): iterable
    {
        yield 'the host trims what follows a lone !' => ['!', 'touch the-subject', ['!', 'touch the-subject']];
        yield 'a command with a full stop' => ['/foo.', 'what is new?', ['/foo.', 'what is new?']];
        yield 'a command file in a directory' => ['/deploy/staging', 'what is new?', ['/deploy/staging', 'what is new?']];
        yield 'a command without its slash' => ['mcp auth', 'example', ['mcp auth', 'example']];
        yield 'a ! behind a character the host deletes' => ["\u{200B}!", 'touch the-subject', ["\u{200B}!", 'touch the-subject']];
        yield 'a command behind two of them' => ["\u{FEFF}\u{202E}/status", 'what is new?', ["\u{FEFF}\u{202E}/status", 'what is new?']];
        yield 'a ! behind a character the fence deletes' => ["\u{E0041}!", 'touch the-subject', ['!', 'touch the-subject']];
    }

    /** @param list<string> $sent */
    #[DataProvider('textsThatWouldMakeACommandTogether')]
    public function testABatchNeverMakesACommandOfTwoTexts(string $first, string $second, array $sent): void
    {
        $router = $this->router(['approvals' => ['approvers' => ['jane']], 'queue' => ['mode' => 'collect']], new TextSafety());
        $gate = new RecordingQueueGate();
        $router->setQueueGate($gate);

        $router->inbound('fake', self::KEY, self::REF, $first, false, actor: self::GUEST);
        $router->inbound('fake', self::KEY, self::REF, $second, false, actor: self::JANE);
        $gate->flush();

        self::assertSame($sent, \array_column($this->serve->sent, 'text'));
        self::assertSame(['none', 'named'], $this->rights());
    }

    /** What the gate dropped is not in the prompt, so its author does not count. */
    public function testATextTheGateDroppedDoesNotLowerTheBatch(): void
    {
        $router = $this->router(['approvals' => ['approvers' => ['jane']], 'queue' => ['mode' => 'collect', 'debounceMs' => 1, 'cap' => 1]]);
        $gate = new class implements \SugarCraft\Plugins\Bridge\QueueGate {
            private string $kept = '';

            private ?\Closure $flusher = null;

            public function push(string $key, string $text, callable $flush): int
            {
                $dropped = $this->kept === '' ? 0 : 1;
                $this->kept = $text;
                $this->flusher = $flush(...);

                return $dropped;
            }

            public function flush(): void
            {
                ($this->flusher)([$this->kept]);
            }
        };
        $router->setQueueGate($gate);

        $router->inbound('fake', self::KEY, self::REF, 'from a guest', false, actor: self::GUEST);
        $router->inbound('fake', self::KEY, self::REF, 'from Jane', false, actor: self::JANE);
        $gate->flush();

        self::assertSame('<fenced>from Jane</fenced>', $this->serve->sent[0]['text']);
        self::assertSame(['named'], $this->rights());
    }

    /** The face puts chat of other people in front of a message; they did not get the sender's right. */
    public function testWordsQuotedFromOthersLowerTheRight(): void
    {
        $router = $this->router(['approvals' => ['approvers' => ['jane', 'joan']]]);
        foreach ([['joan'], ['joan', 'guest'], ['']] as $quoted) {
            $router->inbound('fake', self::KEY, self::REF, 'with context', false, actor: self::JANE, quotedAuthors: $quoted);
        }

        self::assertSame(['named', 'none', 'none'], $this->rights());
    }

    /** A refused attachment is sent again without it, by the same person. */
    public function testTheRetryWithoutAttachmentsKeepsTheRight(): void
    {
        $this->serve = new FakeServeClient();
        $router = new class(...$this->arguments(['approvals' => ['approvers' => ['jane']]])) extends PlainRouter {
            protected function isMediaRefusal(\Throwable $error): bool
            {
                return true;
            }

            protected function channelFaces(): array
            {
                return \array_values($this->channels);
            }
        };
        $router->addChannel(new FakeFace('fake'), 'acc');
        $this->serve->sendOutcomes = [new \RuntimeException('bad image')];

        $router->inbound('fake', self::KEY, self::REF, 'look', false, null, [['mime' => 'image/png', 'data' => 'eA==']], actor: self::JANE);

        self::assertSame(['named', 'named'], $this->rights());
    }

    private function busy(): void
    {
        $this->serve->emit(['sessionId' => 's1', 'type' => 'session.status', 'durable' => true, 'seq' => 1, 'data' => ['status' => 'busy']]);
    }

    /** @return list<string> */
    private function rights(): array
    {
        return \array_column($this->serve->sent, 'approval');
    }

    /** @param array<string,mixed> $policy */
    private function router(array $policy, TextGuard $safety = new FakeTextGuard()): PlainRouter
    {
        $this->serve = new FakeServeClient();
        $router = new PlainRouter(...$this->arguments($policy, $safety));
        $router->addChannel(new FakeFace('fake'), 'acc');

        return $router;
    }

    /**
     * @param array<string,mixed> $policy
     * @return list<mixed>
     */
    private function arguments(array $policy, TextGuard $safety = new FakeTextGuard()): array
    {
        return [$this->serve, new MemorySessionStore(), new RecordingLog(), $safety, new FixedChunkSplitter(), Loop::get(), static fn (string $key): string => '[' . $key . ']', $policy];
    }
}
