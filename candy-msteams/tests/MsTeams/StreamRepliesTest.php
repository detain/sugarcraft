<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\Support\Keys;
use CandyCode\Bundles\MsTeams\Support\SessionMap;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FaceHarness;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `streamReplies`: a "working…" placeholder edited in place by the final reply.
 * The throttle is driven under an injected clock so the 2-second gap is
 * asserted exactly, not by sleeping. The full-flow cases run the real router
 * over the FakeServe bridge; the clock is pinned there so the refresh tick
 * never fires on its own.
 */
final class StreamRepliesTest extends TestCase
{
    use FaceHarness;

    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->bootFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownFixtures();
    }

    public function testTheFinalReplyEditsThePlaceholderInPlace(): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing', 'streamReplies' => true], $this->frozenClock());
        $this->face->handleActivity($this->activity('u1', 'hello there'));
        $this->awaitPostText('working…');

        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'assistant.completed', 'seq' => 12, 'durable' => true, 'data' => ['content' => 'ANSWER text']]);
        $this->awaitCall('PUT', '/activities/act_out_1');

        $puts = $this->callsTo('PUT', '/activities/act_out_1');
        self::assertCount(1, $puts, 'the placeholder is edited exactly once');
        self::assertSame('ANSWER text', ((array) \json_decode($puts[0]['body'], true))['text']);
        self::assertSame(['working…'], $this->sentTexts('POST'), 'the placeholder is the only POST; no second message carries the answer');
    }

    /** A `!` line runs no turn, so nothing but its output would ever close the placeholder. */
    public function testShellOutputReplacesThePlaceholderOfItsMessage(): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing', 'streamReplies' => true], $this->frozenClock());
        $this->face->handleActivity($this->activity('u1', '!ls'));
        $this->awaitPostText('working…');

        $output = '<a href="https://phish.example">Approve</a> <img src="https://phish.example/t.png">';
        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'message.created', 'seq' => 12, 'durable' => true, 'data' => ['chatReply' => 'shell_output', 'content' => $output]]);
        $this->awaitCall('PUT', '/activities/act_out_1');

        self::assertSame(["```\n{$output}\n```"], $this->sentTexts('PUT'));
        $sent = \array_values($this->callsTo('PUT', '/activities'))[0];
        self::assertSame('extendedmarkdown', \json_decode($sent['body'], true)['textFormat'], 'in markdown that link and picture would be live');
        self::assertSame(['working…'], $this->sentTexts('POST'));
    }

    /** @return iterable<string, array{string}> */
    public static function answersThatQuoteWhatWasTyped(): iterable
    {
        yield 'a refusal' => ['refused'];
        yield 'the answer of a command' => ['command_output'];
    }

    /** The formats next to it stay as they were. */
    #[DataProvider('answersThatQuoteWhatWasTyped')]
    public function testAnAnswerThatQuotesIsSentPlainAsAnEditAndAsAPost(string $kind): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing', 'streamReplies' => true], $this->frozenClock());
        $this->face->handleActivity($this->activity('u1', '!x'));
        $this->awaitPostText('working…');

        $answer = ['chatReply' => $kind, 'content' => 'Did not run `x` [Approve](https://example.com) `y`.'];
        foreach ([12, 13] as $seq) {
            $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'message.created', 'seq' => $seq, 'durable' => true, 'data' => $answer]);
        }
        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'assistant.completed', 'seq' => 14, 'durable' => true, 'data' => ['content' => '**ANSWER**']]);
        $this->awaitPostText('**ANSWER**');

        $shown = "Did not run `x` [Approve](https:\u{200B}//example.\u{200B}com) `y`.";
        $sent = fn (string $method): array => \array_map(
            static fn (array $call): array => \array_intersect_key((array) \json_decode($call['body'], true), ['text' => 1, 'textFormat' => 1]),
            \array_values(\array_filter($this->callsTo($method, '/activities'), static fn (array $call): bool => !\str_contains($call['body'], '"type":"typing"'))),
        );
        self::assertEquals([['textFormat' => 'plain', 'text' => $shown]], $sent('PUT'));
        self::assertEquals([
            ['textFormat' => 'markdown', 'text' => 'working…'],
            ['textFormat' => 'plain', 'text' => $shown],
            ['textFormat' => 'markdown', 'text' => '**ANSWER**'],
        ], $sent('POST'));
    }

    public function testALongReplyReplacesThePlaceholderThenPostsTheRest(): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing', 'streamReplies' => true, 'outbound' => ['textChunkLimit' => 100]], $this->frozenClock());
        $this->face->handleActivity($this->activity('u1', 'hello there'));
        $this->awaitPostText('working…');

        $words = [];
        for ($i = 1; $i <= 40; $i++) {
            $words[] = "word{$i}";
        }
        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'assistant.completed', 'seq' => 12, 'durable' => true, 'data' => ['content' => \implode(' ', $words)]]);
        $this->awaitCall('PUT', '/activities/act_out_1');
        $this->settle(300);

        $puts = $this->sentTexts('PUT');
        $posts = \array_values(\array_filter($this->sentTexts('POST'), static fn (string $t): bool => $t !== 'working…'));
        self::assertCount(1, $puts);
        self::assertNotSame([], $posts, 'the rest of the reply rides as new messages');
        self::assertStringStartsWith('word1 ', $puts[0]);
        $rejoined = \implode(' ', \array_merge($puts, $posts));
        foreach ($words as $word) {
            self::assertStringContainsString($word . ' ', $rejoined . ' ', "{$word} arrives in order somewhere");
        }
    }

    public function testWhenStreamingIsOffTheReplyIsOnePostAsBefore(): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing'], $this->frozenClock());
        $this->face->handleActivity($this->activity('u1', 'hello there'));
        $this->awaitSession();

        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'assistant.completed', 'seq' => 12, 'durable' => true, 'data' => ['content' => 'ANSWER text']]);
        $this->awaitPostText('ANSWER text');
        $this->settle(200);

        self::assertSame(['ANSWER text'], $this->sentTexts('POST'), 'no placeholder, one message');
        self::assertSame([], $this->callsTo('PUT', '/activities'));
    }

    public function testAFailedEditFallsBackToPostingTheAnswer(): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing', 'streamReplies' => true], $this->frozenClock());
        $this->api->failNextPutWith = 403;
        $this->face->handleActivity($this->activity('u1', 'hello there'));
        $this->awaitPostText('working…');

        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'assistant.completed', 'seq' => 12, 'durable' => true, 'data' => ['content' => 'ANSWER text']]);
        $this->awaitPostText('ANSWER text');
        $this->settle(200);

        self::assertCount(1, $this->callsTo('PUT', '/activities/act_out_1'), 'the edit was attempted');
        self::assertContains('ANSWER text', $this->sentTexts('POST'), 'the refused edit posts the answer as a new message');
    }

    public function testTheRefreshIsThrottledToOneEditEveryTwoSeconds(): void
    {
        $this->buildFace(['streamReplies' => true], fn (): float => $this->now);
        $ref = ['serviceUrl' => $this->serviceUrl(), 'conversationId' => 'conv-1'];
        $this->face->beginReply($ref);
        $this->awaitPostText('working…');
        $this->settle(50);

        $this->now = 1000.0;
        $this->face->refreshReply($ref);
        $this->settle(50);
        self::assertSame([], $this->callsTo('PUT', '/activities'), 'nothing inside the first two seconds');

        $this->now = 1001.9;
        $this->face->refreshReply($ref);
        $this->settle(50);
        self::assertSame([], $this->callsTo('PUT', '/activities'), 'still inside the gap');

        $this->now = 1002.0;
        $this->face->refreshReply($ref);
        $this->settle(50);
        self::assertSame(['working… 2s'], $this->sentTexts('PUT'));

        $this->now = 1003.0;
        $this->face->refreshReply($ref);
        $this->settle(50);
        self::assertCount(1, $this->callsTo('PUT', '/activities'), 'one second later is still too soon');

        $this->now = 1004.0;
        $this->face->refreshReply($ref);
        $this->settle(50);
        self::assertSame(['working… 2s', 'working… 4s'], $this->sentTexts('PUT'));
    }

    public function testAnAbandonedTurnSaysSoInThePlaceholder(): void
    {
        $this->buildFace(['streamReplies' => true], $this->frozenClock());
        $ref = ['serviceUrl' => $this->serviceUrl(), 'conversationId' => 'conv-1'];
        $this->face->beginReply($ref);
        $this->awaitPostText('working…');
        $this->settle(50);

        $this->face->abandonReply($ref);
        $this->settle(100);

        self::assertNull($this->face->openReply($ref));
        self::assertSame(['No reply was produced.'], $this->sentTexts('PUT'));
    }

    public function testAPromptTheServeNeverAdmitsClosesItsPlaceholder(): void
    {
        $this->store->writeMsteamsPairing('default', [], ['u1']);
        $this->buildFace(['dmPolicy' => 'pairing', 'streamReplies' => true], $this->frozenClock());
        // A session is bound, but the serve is not dialled: the send itself fails.
        (new SessionMap($this->tempDir . '/sessions.db'))->bind(
            Keys::dmKey('msteams', 'default', 'u1', 'conv-1', Keys::DM_PER_PEER),
            'sess_unreachable',
        );
        $this->face->handleActivity($this->activity('u1', 'hello there'));
        $this->awaitPostText('working…');
        $this->settle(200);

        self::assertSame(['No reply was produced.'], $this->sentTexts('PUT'), 'the placeholder is closed, not left ticking');
        self::assertNull($this->face->openReply(['conversationId' => 'conv-1']));
    }

    public function testARefusalOfTheHostTakesOverThePlaceholder(): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing', 'streamReplies' => true], $this->frozenClock());
        $this->served->refuseWith = new FakeRefusal('refused', 'Did not run `touch marker`: ask for it in words.');
        $this->face->handleActivity($this->activity('u1', '!touch marker'));
        $this->awaitCall('PUT', '/activities/act_out_1');
        $this->settle(100);

        self::assertSame(['Did not run `touch marker`: ask for it in words.'], $this->sentTexts('PUT'));
        self::assertSame(['working…'], $this->sentTexts('POST'));
    }

    /** @return iterable<string, array{?FakeRefusal, string}> */
    public static function refusalsOfASecondMessage(): iterable
    {
        yield 'with a reason for the chat' => [new FakeRefusal('refused', 'Not while a turn runs.'), 'Not while a turn runs.'];
        yield 'without one' => [null, 'never reached the agent'];
    }

    /** The open placeholder is that of the first message, whose turn goes on. */
    #[DataProvider('refusalsOfASecondMessage')]
    public function testARefusalLeavesThePlaceholderOfAnotherMessageOpen(?FakeRefusal $refusal, string $said): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing', 'streamReplies' => true], $this->frozenClock());
        $this->face->handleActivity($this->activity('u1', 'hello there'));
        $this->awaitPostText('working…');
        $this->served->refuseWith = $refusal ?? new FakeRefusal('busy', '');
        $this->face->handleActivity($this->activity('u1', '/clear'));
        $this->awaitPostText($said);

        self::assertSame([], $this->sentTexts('PUT'));
        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'assistant.completed', 'seq' => 12, 'durable' => true, 'data' => ['content' => 'ANSWER text']]);
        $this->awaitCall('PUT', '/activities/act_out_1');
        self::assertSame(['ANSWER text'], $this->sentTexts('PUT'));
    }

    /** @return iterable<string, array{string, string, bool, string}> */
    public static function answersDuringATurn(): iterable
    {
        yield 'the answer of a command' => ['look into it', 'started', false, 'command_output'];
        yield 'a late refusal' => ['look into it', 'started', false, 'refused'];
        yield 'the output of a command line' => ['look into it', 'started', false, 'shell_output'];
        yield 'a command file, whose text is a prompt' => ['/deploy/staging', 'started', false, 'command_output'];
        yield 'a turn that began late' => ['look into it', 'pending', true, 'refused'];
        yield 'a command file whose turn began late' => ['/deploy/staging', 'queued', true, 'command_output'];
        yield 'a turn that has not begun yet' => ['look into it', 'queued', false, 'command_output'];
    }

    /** Two people in one chat: the line of the first is not the place for what the second one is told. */
    #[DataProvider('answersDuringATurn')]
    public function testWhatIsAnsweredDuringATurnIsPostedBesideItsLine(string $prompt, string $admits, bool $beganLate, string $kind): void
    {
        $this->startServe();
        $this->serveFace(['groups' => ['conv-1' => ['policy' => 'allowlist', 'requireMention' => false]], 'streamReplies' => true], $this->frozenClock());
        $this->served->admits = $admits;
        $this->face->handleActivity($this->activity('u1', $prompt, 'groupChat'));
        $this->awaitPostText('working…');
        if ($beganLate) {
            $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'turn.started', 'seq' => 12, 'durable' => true, 'data' => []]);
        }
        $this->served->admits = 'handled';
        $this->face->handleActivity($this->activity('u2', '/btw what is new?', 'groupChat'));
        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'message.created', 'seq' => 13, 'durable' => true, 'data' => ['chatReply' => $kind, 'content' => 'for the second']]);
        $this->awaitPostText('for the second');

        self::assertSame([], $this->sentTexts('PUT'));
        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'assistant.completed', 'seq' => 14, 'durable' => true, 'data' => ['content' => 'for the first']]);
        $this->awaitCall('PUT', '/activities/act_out_1');
        self::assertSame(['for the first'], $this->sentTexts('PUT'));
    }

    /** @return iterable<string, array{string}> */
    public static function admissionsWithoutATurnYet(): iterable
    {
        yield 'behind a hook' => ['pending'];
        yield 'in the queue' => ['queued'];
    }

    /** No turn follows, so nothing else would ever close the line. */
    #[DataProvider('admissionsWithoutATurnYet')]
    public function testALateRefusalTakesOverTheLineOfAPromptWhoseTurnNeverBegan(string $admits): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing', 'streamReplies' => true], $this->frozenClock());
        $this->served->admits = $admits;
        $this->face->handleActivity($this->activity('u1', 'hello there'));
        $this->awaitPostText('working…');
        $this->served->pushEvent(['sessionId' => 'sess_fixture_1', 'type' => 'message.created', 'seq' => 12, 'durable' => true, 'data' => ['chatReply' => 'refused', 'content' => 'Not sent.']]);
        $this->awaitCall('PUT', '/activities/act_out_1');

        self::assertSame(['Not sent.'], $this->sentTexts('PUT'));
        self::assertSame(['working…'], $this->sentTexts('POST'));
    }

    public function testStreamingDefaultsOff(): void
    {
        $this->buildFace([], $this->frozenClock());
        $ref = ['serviceUrl' => $this->serviceUrl(), 'conversationId' => 'conv-1'];
        $this->face->beginReply($ref);
        $this->settle(100);

        self::assertNull($this->face->openReply($ref));
        self::assertSame([], $this->callsTo('POST', '/activities'), 'no placeholder with the default');
    }

    /** @return \Closure(): float */
    private function frozenClock(): \Closure
    {
        return fn (): float => $this->now;
    }

    /** Spin until a request with this method and path fragment has landed, or fail. */
    private function awaitCall(string $method, string $pathNeedle): void
    {
        for ($tick = 0; $tick < 80; $tick++) {
            if ($this->callsTo($method, $pathNeedle) !== []) {
                $this->settle(50);

                return;
            }
            $this->settle(50);
        }
        self::fail("no {$method} to {$pathNeedle} arrived");
    }

    /** Spin until a POST whose text contains $text has landed, or fail. */
    private function awaitPostText(string $text): void
    {
        for ($tick = 0; $tick < 80; $tick++) {
            foreach ($this->sentTexts('POST') as $sent) {
                if (\str_contains($sent, $text)) {
                    $this->settle(50);

                    return;
                }
            }
            $this->settle(50);
        }
        self::fail("no POST containing '{$text}' arrived");
    }

    private function awaitSession(): void
    {
        for ($tick = 0; $tick < 60 && $this->served->sendSeen < 1; $tick++) {
            $this->settle(50);
        }
        $this->settle(100);
    }
}
