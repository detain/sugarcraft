<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Bridge;

use CandyCode\Bundles\MsTeams\Bridge\ConversationRouter;
use CandyCode\Bundles\MsTeams\Bridge\PlatformFace;
use CandyCode\Bundles\MsTeams\Lang;
use CandyCode\Bundles\MsTeams\Support\Keys;
use CandyCode\Bundles\MsTeams\Support\Log;
use CandyCode\Bundles\MsTeams\Support\OutboundChunker;
use CandyCode\Bundles\MsTeams\Support\QueueGate;
use CandyCode\Bundles\MsTeams\Support\SessionMap;
use CandyCode\Bundles\MsTeams\Support\TextSafety;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeRefusal;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeServe;
use CandyCode\Bundles\MsTeams\Tests\Support\Settle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;

use function React\Promise\resolve;

/** The router's channel face for tests: records everything, dials nothing. */
final class RecordingRouterFace implements PlatformFace
{
    /** @var list<string> */
    public array $delivered = [];

    /** @var list<array> */
    public array $prompted = [];

    /** @var array<string,string> askId → nonce the router minted (C-1 tests read it to forge/legit-submit) */
    public array $promptNonces = [];

    /** @var array<string,string> */
    public array $retired = [];

    public int $typingCount = 0;

    public function name(): string
    {
        return 'msteams';
    }

    public function textChunkLimit(): int
    {
        return 2000;
    }

    public function maxLinesPerMessage(): int
    {
        return 17;
    }

    public function deliver(array $ref, string $chunk): PromiseInterface
    {
        $this->delivered[] = $chunk;

        return resolve(null);
    }

    public function approvalFits(ApprovalPrompt $prompt): bool
    {
        return true;
    }

    public function promptApproval(array $ref, string $sessionId, array $ask, string $nonce, ApprovalPrompt $prompt): PromiseInterface
    {
        $this->prompted[] = $ask;
        $this->promptNonces[(string) ($ask['askId'] ?? '')] = $nonce;

        return resolve(null);
    }

    public function retireApproval(string $askId, string $line): void
    {
        $this->retired[$askId] = $line;
    }

    public function typing(array $ref): void
    {
        $this->typingCount++;
    }
}

/**
 * Behaviour pins for the router: delivery vocabulary, dedupe, the exec-approval
 * doors, the /model leg, and the media-refusal retry — all over the loopback
 * FakeServe with a temp-dir SessionMap. Each test boots its OWN router so the
 * policy under test is the only policy listening on the wire. No real network,
 * no model paths (E646 clean). The refs below are Teams conversationReferences
 * because the Bridge never reads them — that opaqueness IS the port's contract.
 */
final class ConversationRouterTest extends TestCase
{
    private LoopInterface $loop;

    private FakeServe $serve;

    private \SugarCraft\Plugins\Bridge\ServeClient $bridge;

    private SessionMap $map;

    private RecordingRouterFace $face;

    private ConversationRouter $router;

    private string $tempDir = '';

    private const DM_KEY = 'msteams:default:dm:peer-1';

    private const REF = ['conversationId' => '19:dm-9@thread.v2', 'serviceUrl' => 'https://s.test', 'activityId' => 'a-1'];

    protected function setUp(): void
    {
        $this->loop = new StreamSelectLoop();
        $this->serve = new FakeServe($this->loop);
        $this->bridge = $this->serve->client();

        $this->tempDir = sys_get_temp_dir() . '/p3-router-' . getmypid() . '-' . uniqid('', true);
        $this->map = new SessionMap($this->tempDir . '/map/map.sqlite');
        $this->face = new RecordingRouterFace();
    }

    protected function tearDown(): void
    {
        $this->serve->disconnect();
        if ($this->tempDir !== '') {
            $this->removeTree($this->tempDir);
        }
    }

    public function testTheFirstInboundQueuesAndDedupesById(): void
    {
        $this->boot();
        $this->inboundDm('hello serve', false, 'm-1');

        self::assertSame(1, $this->serve->sendSeen);
        self::assertSame('hello serve', $this->serve->seenText);
        self::assertSame('queue', $this->serve->lastDelivery);

        $this->inboundDm('a repeat', false, 'm-1');

        self::assertSame(1, $this->serve->sendSeen, 'a re-delivered inbound id must never double-prompt the session');
    }

    public function testConcurrentFirstContactsShareOneSessionCreate(): void
    {
        $this->boot();

        // Both inbounds land in the SAME tick — the create RPC cannot
        // settle without a loop turn, so the second contact must ride the
        // first's in-flight promise (msteams-15 single-flight). inboundDm
        // is deliberately unused here: it pumps between calls, which is
        // exactly the serialization this pin refuses to fake.
        $ref = ['conversationId' => '19:dm-9@thread.v2', 'serviceUrl' => 'https://s.test'];
        $this->router->inbound('msteams', self::DM_KEY, $ref + ['activityId' => 'm-1'], 'first', false, 'm-1');
        $this->router->inbound('msteams', self::DM_KEY, $ref + ['activityId' => 'm-2'], 'second', false, 'm-2');
        self::runFor($this->loop, 300);

        self::assertSame(1, $this->serve->createSeen, 'a racing first-contact must not mint a second session');
        self::assertSame(2, $this->serve->sendSeen, 'both prompts still ride the one session');
        self::assertSame('second', $this->serve->seenText, 'the later prompt dispatches after the first on the shared session');
    }

    public function testAFailedSessionCreateLeavesNoMemoBehind(): void
    {
        $this->boot();
        $this->serve->createWithoutId = true;
        $this->inboundDm('poisoned', false, 'm-1');

        self::assertSame(1, $this->serve->createSeen);
        self::assertSame(0, $this->serve->sendSeen, 'a session that never materialized prompts nothing');
        self::assertNotEmpty($this->face->delivered, 'the open failure still answers in the chat (failWith arm)');

        $this->serve->createWithoutId = false;
        $this->inboundDm('retry', false, 'm-2');

        self::assertSame(2, $this->serve->createSeen, 'the next inbound mints a fresh attempt — a rejected promise is never memoized');
        self::assertSame(1, $this->serve->sendSeen);
        self::assertSame('retry', $this->serve->seenText);
    }

    /**
     * A session.create answered without an id reaches the chat as the catalog's copy, never as
     * the English exception message the router logs.
     */
    public function testANoIdSessionCreateAnswersFromTheCatalog(): void
    {
        $this->boot();
        $this->serve->createWithoutId = true;
        $this->inboundDm('poisoned', false, 'm-1');

        $expected = Lang::t('channels.msteams.session.could_not_open', [
            'error' => Lang::t('channels.msteams.session.no_id'),
        ]);
        $reply = \implode("\n", $this->face->delivered);
        self::assertStringContainsString($expected, \str_replace("\u{200B}", '', $reply));
        self::assertStringNotContainsString('returned no id', $reply, 'the English exception message must never reach the chat');
    }

    /**
     * A host that throws from session.create instead of rejecting must not strand the
     * single-flight memo: the next inbound has to mint a fresh attempt, not ride a promise
     * that nothing will ever settle.
     */
    public function testASynchronouslyThrownSessionCreateLeavesNoMemoBehind(): void
    {
        $this->boot();
        $this->serve->createThrows = true;
        $this->inboundDm('thrown', false, 'm-1');

        self::assertSame(1, $this->serve->createSeen);
        self::assertSame(0, $this->serve->sendSeen, 'a create that threw materialized nothing to prompt');
        self::assertNotEmpty($this->face->delivered, 'the thrown create still answers in the chat (failWith arm)');

        $this->serve->createThrows = false;
        $this->inboundDm('retry', false, 'm-2');

        self::assertSame(2, $this->serve->createSeen, 'the next inbound mints a fresh attempt after a synchronous throw');
        self::assertSame(1, $this->serve->sendSeen);
        self::assertSame('retry', $this->serve->seenText);
    }

    public function testAMentionWhileTheSessionIsBusySteers(): void
    {
        $this->boot();
        $this->inboundDm('start work', false, 'm-1');

        $this->pushSettled($this->envelope('session.status', 50, ['status' => 'busy']));
        $this->inboundDm('steer me', true, 'm-2');

        self::assertSame('steer', $this->serve->lastDelivery);
        self::assertSame(2, $this->serve->sendSeen);
    }

    public function testCollectModeCoalescesQuietPromptsIntoOneSend(): void
    {
        $this->boot(['queue' => ['mode' => 'collect']]);
        $this->router->setQueueGate(new QueueGate($this->loop, 40, 20));
        $this->inboundDm('bind me', false, 'm-0');
        self::assertSame(1, $this->serve->sendSeen);

        // Direct calls, NO settle in between: settling after the first push
        // would let the 40 ms gate flush 'one' alone — the coalescing law
        // needs both items in the window.
        $this->router->inbound('msteams', self::DM_KEY, self::REF, 'one', false, 'm-1');
        $this->router->inbound('msteams', self::DM_KEY, self::REF, 'two', false, 'm-2');
        self::runFor($this->loop, 500);

        self::assertSame(2, $this->serve->sendSeen, 'collect must flush both prompts as ONE send');
        self::assertSame("Messages sent together:\n\none\n\ntwo", $this->serve->seenText);
    }

    public function testInterruptModeCancelsThenQueuesTheMention(): void
    {
        $this->boot(['queue' => ['mode' => 'interrupt']]);
        $this->inboundDm('bind me', false, 'm-1');

        $this->pushSettled($this->envelope('session.status', 55, ['status' => 'busy']));
        $this->inboundDm('stop that', true, 'm-2');

        self::assertSame(1, $this->serve->cancelSeen);
        self::assertSame('queue', $this->serve->lastDelivery);
    }

    public function testAnAskPresentsApprovalButtons(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $this->pushSettled($this->envelope('permission.requested', 80, ['askId' => 'ask_9', 'tool' => 'Bash', 'arguments' => ['cmd' => 'ls'], 'options' => ['once', 'reject']]));

        self::assertCount(1, $this->face->prompted);
        self::assertSame('ask_9', $this->face->prompted[0]['askId'] ?? null);
    }

    public function testDisabledApprovalsFallBackToSameChatText(): void
    {
        $this->boot(['approvals' => ['enabled' => false]]);
        $this->inboundDm('bind me', false, 'm-1');

        $this->pushSettled($this->envelope('permission.requested', 80, ['askId' => 'ask_9', 'tool' => 'Bash', 'arguments' => [], 'options' => ['once', 'reject']]));

        self::assertSame([], $this->face->prompted, 'cards must not render when approvals are disabled');
        self::assertSame(['candy-code is asking to run Bash.' . "\n`{}`\n" . '/approve ask_9 once|deny'], \array_slice($this->face->delivered, -1));
    }

    public function testTheTargetDoorKeepsChannelAsksQuietWhenDmOnly(): void
    {
        $this->boot(['approvals' => ['target' => 'dm']]);
        $channelKey = Keys::channelKey('msteams', 'default', '19:team-9@thread.tacv2');
        $this->router->inbound('msteams', $channelKey, ['conversationId' => '19:team-9@thread.tacv2', 'serviceUrl' => 'https://s.test'], 'bind on channel', false, 'm-1');

        $this->pushSettled($this->envelope('permission.requested', 80, ['askId' => 'ask_9', 'tool' => 'Bash', 'arguments' => [], 'options' => ['once', 'reject']]));

        self::assertSame([], $this->face->prompted, 'a dm-only target must keep channel-conversation asks unrendered');
        self::assertSame([], $this->face->delivered);
    }

    /** What the host wrote for the person has something to act on; a general error has not. */
    public function testTheChatSeesWhatTheHostSaidWhenItRefuses(): void
    {
        $rows = [];
        $this->boot([], null, new Log(static function (string $line) use (&$rows): void {
            $rows[] = $line;
        }));
        $this->inboundDm('bind me', false, 'm-1');
        $this->face->delivered = [];

        $this->serve->refuseWith = new FakeRefusal('refused', 'Did not run `touch marker`: ask for it in words.');
        $this->inboundDm('!touch marker', false, 'm-2');
        $this->serve->refuseWith = new FakeRefusal('command_refused', '/model fast needs a named approver.');
        $this->router->runCommand('msteams', self::DM_KEY, ['conversationId' => 'conv-1'], ['name' => 'model', 'args' => ['fast']]);
        self::runFor($this->loop, 300);

        self::assertSame(['Did not run `touch marker`: ask for it in words.', '/model fast needs a named approver.'], $this->face->delivered);
        $log = \implode("\n", $rows);
        self::assertStringContainsString('"kind":"command_refused"', $log);
        self::assertStringNotContainsString('touch marker', $log, 'the sentence quotes the message, so the log only names the kind');
    }

    /** Answers that come after the message was taken ride the transcript row the host marks. */
    public function testLateAnswersOfTheHostReachTheWholeConversation(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');
        $this->face->delivered = [];

        $this->pushSettled($this->envelope('message.created', 90, ['chatReply' => 'shell_output', 'content' => "Exit code: 0\n```\n@everyone <at>Jane</at>"]));
        $this->pushSettled($this->envelope('message.created', 91, ['chatReply' => 'command_output', 'content' => 'Context cleared.']));
        $this->pushSettled($this->envelope('message.created', 92, ['chatReply' => 'refused', 'content' => 'Did not run `touch marker`.']));
        $this->pushSettled($this->envelope('message.created', 93, ['content' => 'typed in the terminal']));

        self::assertSame([
            "```\nExit code: 0\n`\u{200B}``\n@everyone <at>Jane</at>\n```",
            'Context cleared.',
            'Did not run `touch marker`.',
        ], $this->face->delivered);
    }

    public function testLongShellOutputIsCutAndEveryPieceIsAClosedBlock(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');
        $this->face->delivered = [];

        $this->pushSettled($this->envelope('message.created', 90, ['chatReply' => 'shell_output', 'content' => \str_repeat("```\nline of output\n", 400)]));

        self::assertGreaterThan(1, \count($this->face->delivered));
        self::assertLessThan(6, \count($this->face->delivered), 'the room is not flooded');
        foreach ($this->face->delivered as $chunk) {
            self::assertStringStartsWith('```', $chunk);
            self::assertSame(2, \substr_count($chunk, '```'), 'each message opens and closes its own block');
        }
        $last = $this->face->delivered[\array_key_last($this->face->delivered)];
        self::assertMatchesRegularExpression('/\n```\n… cut: \d+ of \d+ characters shown\. The rest is in the session\.$/', $last);
    }

    public function testTheRosterRefusesStrangers(): void
    {
        $this->boot(['approvals' => ['approvers' => ['boss']]]);
        $this->inboundDm('bind me', false, 'm-1');

        $this->router->answerApproval('sess_fixture_1', 'ask_9', 'once', ['userId' => 'rando', 'name' => 'R']);
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'the ask stays open for an approver');
    }

    public function testAlwaysNeedsANamedApproverWhenTheRosterIsEmpty(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $this->router->answerApproval('sess_fixture_1', 'ask_9', 'always', ['userId' => 'rando', 'name' => 'R'], '', self::DM_KEY, 'text');
        self::runFor($this->loop, 300);

        self::assertSame(0, $this->serve->respondSeen, 'a persistent grant must not be answered by an open roster');
    }

    public function testAnEmptyRosterStillAnswersOnceAndDeny(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');
        $this->pushSettled($this->envelope('permission.requested', 80, ['askId' => 'ask_9', 'tool' => 'Bash', 'arguments' => [], 'options' => ['once', 'reject']]));

        $this->router->answerApproval('sess_fixture_1', 'ask_9', 'once', ['userId' => 'rando', 'name' => 'R'], '', self::DM_KEY, 'text');
        self::runFor($this->loop, 300);
        self::assertSame(1, $this->serve->respondSeen);
        self::assertSame('once', $this->serve->lastReply);

        $this->router->answerApproval('sess_fixture_1', 'ask_10', 'reject', ['userId' => 'rando', 'name' => 'R'], '', self::DM_KEY, 'text');
        self::runFor($this->loop, 300);
        self::assertSame(2, $this->serve->respondSeen);
        self::assertSame('reject', $this->serve->lastReply);
    }

    public function testAReplysChunksGoOutInOrderOneAtATime(): void
    {
        $face = $this->deferredFace();
        $this->boot([], $face);
        $this->inboundDm('bind me', false, 'm-1');

        $content = \str_repeat('A', 150) . "\n\n" . \str_repeat('B', 150) . "\n\n" . \str_repeat('C', 150);
        $total = \count(OutboundChunker::split($content, 200, 100));
        self::assertGreaterThanOrEqual(2, $total, 'the reply must split into several chunks for the order to mean anything');
        $this->pushSettled($this->envelope('assistant.completed', 90, ['content' => $content]));
        self::assertCount(1, $face->started, 'the second chunk must wait for the first to settle');

        for ($i = 0; $i < $total - 1; $i++) {
            $face->pending[$i]->resolve(null);
            self::runFor($this->loop, 50);
            self::assertCount($i + 2, $face->started, 'chunk ' . ($i + 2) . ' starts only after chunk ' . ($i + 1) . ' settled');
        }
        $joined = \implode('|', $face->started);
        self::assertLessThan(\strpos($joined, 'B'), \strpos($joined, 'A'), 'chunks go out in reply order');
        self::assertLessThan(\strrpos($joined, 'C'), \strrpos($joined, 'B'), 'chunks go out in reply order');
    }

    public function testAFailedChunkDoesNotStopTheRest(): void
    {
        $face = $this->deferredFace();
        $this->boot([], $face);
        $this->inboundDm('bind me', false, 'm-1');

        $this->pushSettled($this->envelope('assistant.completed', 90, ['content' => \str_repeat('A', 150) . "\n\n" . \str_repeat('B', 150)]));
        $face->pending[0]->reject(new \RuntimeException('429 after retries'));
        self::runFor($this->loop, 50);

        self::assertCount(2, $face->started, 'a refused chunk is logged, and the next chunk still goes out');
    }

    public function testTheApproveCommandMapsTheVerdictVocabulary(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $this->router->runCommand('msteams', self::DM_KEY, self::REF + ['__actor' => ['userId' => 'boss', 'name' => 'B']], ['name' => 'approve', 'args' => ['ask_9', 'deny']]);
        self::runFor($this->loop, 300);

        self::assertSame(1, $this->serve->respondSeen);
        self::assertSame('reject', $this->serve->lastReply, '/approve deny must answer the serve side with reject');
    }

    public function testTheModelArmRunsTheBuiltInAndDeliversItsRows(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $this->router->runCommand('msteams', self::DM_KEY, self::REF, ['name' => 'model', 'args' => ['sonnet']]);
        self::runFor($this->loop, 300);

        self::assertSame(1, $this->serve->execSeen);
        self::assertSame('switched', $this->face->delivered[count($this->face->delivered) - 1]);
    }

    public function testTheModelArmSaysWhatWentWrongAndThatACommandWaits(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');
        $this->face->delivered = [];

        foreach ([
            ['rows' => [
                ['role' => 'user', 'content' => '/model x', 'uiOnly' => true],
                ['role' => 'assistant', 'content' => 'No provider named [Approve](https://phish.example)', 'uiOnly' => true],
            ], 'effects' => []],
            ['rows' => [], 'effects' => [], 'admitted' => 'queued', 'queuePosition' => 1, 'queueId' => 'q1'],
            ['rows' => [], 'effects' => []],
        ] as $result) {
            $this->serve->commandResult = $result;
            $this->router->runCommand('msteams', self::DM_KEY, self::REF, ['name' => 'model', 'args' => ['x']]);
            self::runFor($this->loop, 100);
        }

        self::assertSame([
            "No provider named [Approve](https:\u{200B}//phish.\u{200B}example)",
            '⏳ The command waits until the running turn ends.',
            'Done.',
        ], $this->face->delivered);
    }

    public function testAChannelConversationIsCreatedUnderTheGroupGrammar(): void
    {
        $this->boot();
        $this->inboundOn('msteams:default:19:team-42@thread.v2', 'hello channel');

        self::assertSame(1, $this->serve->createSeen);
        self::assertSame('agent:main:msteams:group:19%3Ateam-42@thread.v2', $this->serve->createName, 'M-5: the Teams conversation id rides colon-encoded so the name stays inside the five-segment policy grammar (an embedded colon would push it into refusingAll)');
    }

    public function testAPerPeerDmIsCreatedUnderTheDmGrammarWithThePeerTail(): void
    {
        $this->boot();
        $this->inboundOn('msteams:default:dm:peer-1', 'hello dms');

        self::assertSame('agent:main:msteams:dm:peer-1', $this->serve->createName);
    }

    public function testTheAccountChannelPeerShapeStillEndsInItsPeer(): void
    {
        $this->boot();
        $this->inboundOn('msteams:default:dm:acc:chan-9:peer-7', 'wide dm');

        self::assertSame('agent:main:msteams:dm:peer-7', $this->serve->createName, 'the widest DM ladder shape resolves to the human it addresses');
    }

    public function testTheAggregateDmIsHonestlyCreatedAsAChannelSession(): void
    {
        $this->boot();
        $this->inboundOn('msteams:default:dm:main', 'aggregate hello');

        self::assertSame('agent:main:msteams:channel:main', $this->serve->createName, 'a folded multi-sender session names no sender — policy falls to the channel level');
    }

    /**
     * STEP-21 (candy-msteams-008): one encoding scheme, both forms pinned. A
     * channels.json policy entry spells the session name EXACTLY as minted
     * here, so these equality pins ARE the policy-name matching pins: DM rungs
     * keep the raw peer tail (the single encodeSegment() pass cannot alter a
     * colon-free tail, so names minted before the unification keep resolving
     * with zero migration), group ids keep the '%3A' form byte-for-byte, and
     * the aggregate stays a channel name. Any drift on either leg reddens the
     * matching case first.
     */
    #[DataProvider('sessionNameForms')]
    public function testEverySessionFormResolvesThroughTheOneEncodingScheme(string $key, string $expected): void
    {
        $this->boot();
        $this->inboundOn($key, 'grammar pin');

        self::assertSame(1, $this->serve->createSeen, 'the fixture key must mint exactly one session');
        self::assertSame($expected, $this->serve->createName);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function sessionNameForms(): array
    {
        return [
            'per-peer dm keeps the raw peer tail' => ['msteams:default:dm:peer-1', 'agent:main:msteams:dm:peer-1'],
            'per-channel dm collapses to the sender' => ['msteams:default:dm:chan-3:peer-2', 'agent:main:msteams:dm:peer-2'],
            'account-channel-peer dm collapses to the sender' => ['msteams:default:dm:acc:chan-9:peer-7', 'agent:main:msteams:dm:peer-7'],
            'aggregate dm names the channel not a sender' => ['msteams:default:dm:main', 'agent:main:msteams:channel:main'],
            'group thread id rides the encoded colon' => ['msteams:default:19:team-42@thread.v2', 'agent:main:msteams:group:19%3Ateam-42@thread.v2'],
            'deeper group id stack encodes every colon' => ['msteams:default:19:topic:deep@thread.v2', 'agent:main:msteams:group:19%3Atopic%3Adeep@thread.v2'],
        ];
    }

    public function testExistingDmBindingsKeepResolvingUnderTheUnifiedScheme(): void
    {
        // Store-key compatibility: a wide-ladder DM mints under the raw peer
        // tail its old name had, and the follow-up inbound reuses THAT binding
        // instead of minting a renamed second session — old encoded/raw names
        // keep resolving after the STEP-21 unification, no migration needed.
        $this->boot();
        $this->inboundOn('msteams:default:dm:chan-3:peer-2', 'first');

        self::assertSame(1, $this->serve->createSeen);
        self::assertSame('agent:main:msteams:dm:peer-2', $this->serve->createName);

        $this->inboundOn('msteams:default:dm:chan-3:peer-2', 'second');

        self::assertSame(1, $this->serve->createSeen, 'the bound session is reused — the unified pass must not re-name a live DM');
        self::assertSame('agent:main:msteams:dm:peer-2', $this->serve->createName);
    }

    public function testNewKeepsTheChannelPolicyGrammarOnTheReplacementSession(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $this->router->runCommand('msteams', self::DM_KEY, self::REF, ['name' => 'new', 'args' => ['agent:squatter:victim']]);
        self::runFor($this->loop, 300);

        self::assertSame(2, $this->serve->createSeen, '/new must mint its own session, not reuse the bound one');
        self::assertSame('agent:main:msteams:dm:peer-1', $this->serve->createName, 'M-4 twin: the grammar survives the /new turn, and a chat-typed title can never become the name');
        self::assertStringContainsString('New session', $this->face->delivered[count($this->face->delivered) - 1]);
    }

    public function testAMediaRefusalRetriesOnceWithoutAttachments(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $this->serve->refuseMediaOnce = true;
        $before = $this->serve->sendSeen;
        $this->router->inbound(
            'msteams',
            self::DM_KEY,
            self::REF,
            'with file',
            false,
            'm-2',
            [['name' => 'a.png', 'mime' => 'image/png', 'data' => 'AA==']],
            [],
        );
        self::runFor($this->loop, 400);

        self::assertSame($before + 2, $this->serve->sendSeen, 'refused media must be retried exactly once without attachments');
        self::assertContains('Attachments refused by the server — sent without them.', $this->face->delivered);
        self::assertFalse($this->serve->lastHasMedia);
    }

    public function testAResolvedAskRetiresWithItsOutcomeLine(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $this->pushSettled($this->envelope('permission.requested', 80, ['askId' => 'ask_9', 'tool' => 'Bash', 'arguments' => [], 'options' => ['once', 'reject']]));
        self::assertCount(1, $this->face->prompted);

        $this->pushSettled($this->envelope('permission.resolved', 81, ['askId' => 'ask_9', 'reply' => 'once']));

        self::assertArrayHasKey('ask_9', $this->face->retired);
        self::assertStringContainsString('Approved', $this->face->retired['ask_9']);
    }

    public function testAssistantOutputChunksStayWithinTheFaceBudget(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $blob = str_repeat("line of output\n", 400);
        $this->pushSettled($this->envelope('assistant.completed', 90, ['content' => $blob]));

        self::assertGreaterThan(1, count($this->face->delivered), 'a fat reply must arrive chunked');
        foreach ($this->face->delivered as $chunk) {
            self::assertLessThanOrEqual(2000, OutboundChunker::len($chunk));
        }
    }

    /**
     * M-8: the core never re-feeds a RESET snapshot as frames (the subscriber
     * stream pins at throughSeq and goes live strictly above it). A bridge
     * holding a mid-log cursor must ACCOUNT for the un-replayed window
     * before absorbing it: one disclosure naming the gap and the discarded
     * row count, and only then does the cursor advance. Field law: never
     * cursor-skip on RESET.
     */
    public function testAResetWithAGapIsAccountedAndDisclosed(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        // The bridge believes the log through seq 10; the snapshot only
        // reaches seq 40 and the frames in between are gone for good.
        $this->map->noteSeqForSession('sess_fixture_1', 10);
        $before = \count($this->face->delivered);
        $this->serve->resetOnSubscribe = true;

        $this->router->adoptBindings();
        self::runFor($this->loop, 300);

        $chunks = \array_slice($this->face->delivered, $before);
        self::assertCount(1, $chunks, 'the skipped window is disclosed exactly once');
        self::assertStringContainsString('seq 11–40', $chunks[0]);
        self::assertStringContainsString('2 snapshot row(s) were discarded', $chunks[0]);
        self::assertSame(40, $this->map->cursorForSession('sess_fixture_1'), 'accounted, THEN absorbed');
    }

    /**
     * A first open (cursor 0) has claimed nothing, so a reset carries no
     * un-replayed gap: no alarm, and the cursor is not pre-advanced — it
     * starts empty and lives rise frame by frame. This pins that the M-8
     * accounting never fabricates a false disclosure on a fresh binding.
     */
    public function testAFirstOpenResetAbsorbsQuietly(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $before = \count($this->face->delivered);
        $this->serve->resetOnSubscribe = true;

        $this->router->adoptBindings();
        self::runFor($this->loop, 300);

        self::assertCount(0, \array_slice($this->face->delivered, $before));
        self::assertSame(0, $this->map->cursorForSession('sess_fixture_1'));
    }

    /**
     * The worst carrier-loss shape: a reset answer with no snapshot key at
     * all. The disclosure must still name the gap and report zero rows the
     * bridge could even point at, and only then absorb the cursor (M-8).
     */
    public function testTheFeedCanArriveWithoutAnySnapshotCarrier(): void
    {
        $this->boot();
        $this->inboundDm('bind me', false, 'm-1');

        $this->map->noteSeqForSession('sess_fixture_1', 10);
        $before = \count($this->face->delivered);
        $this->serve->resetOnSubscribe = true;
        $this->serve->discardOnly = true;

        $this->router->adoptBindings();
        self::runFor($this->loop, 300);

        $chunks = \array_slice($this->face->delivered, $before);
        self::assertCount(1, $chunks);
        self::assertStringContainsString('seq 11–40', $chunks[0]);
        self::assertStringContainsString('0 snapshot row(s) were discarded', $chunks[0]);
        self::assertSame(40, $this->map->cursorForSession('sess_fixture_1'));
    }

    /**
     * msteams-14: a prompt the serve refuses (here: bridge stopped, so
     * send rejects not_connected) must answer the chat, not swallow it.
     * Before this pin the rejection only logged — the user typed and got
     * silence out of a live-seeming channel.
     */
    public function testARefusedPromptAnswersInTheChatNotOnlyTheLog(): void
    {
        $this->boot();
        $this->serve->disconnect();
        self::runFor($this->loop, 50);

        $sendPrompt = new \ReflectionMethod(ConversationRouter::class, 'sendPrompt');
        $sendPrompt->setAccessible(true);
        $before = count($this->face->delivered);
        $sendPrompt->invoke($this->router, $this->face, self::REF, 'sess_ghost', 'hello fenced', 'immediate');
        self::runFor($this->loop, 250);

        $chunks = \array_slice($this->face->delivered, $before);
        self::assertGreaterThanOrEqual(1, count($chunks), 'a refused prompt must deliver a visible line');
        self::assertStringContainsString('never reached the agent', $chunks[0] ?? '');
        self::assertStringNotContainsString('not_connected', $chunks[0] ?? '', 'wire text stays log-only');
    }

    /**
     * msteams-25: the end-to-end claim law. First delivery enqueues and
     * confirms; a redelivery of the same activity id stays suppressed while
     * the claim is fresh, a CRASHED (unconfirmed, past-grace) claim lets the
     * redelivery back in exactly once, and the re-confirmed row is silent
     * again after that.
     */
    public function testClaimStatesDecideWhetherARedeliveryDispatches(): void
    {
        $this->boot();
        $this->inboundDm('crash probe', false, 'm-claim-1');
        self::assertSame(1, $this->serve->sendSeen);

        $this->inboundDm('crash probe', false, 'm-claim-1');
        self::assertSame(1, $this->serve->sendSeen, 'a fresh duplicate must not double-enqueue');

        // The row is CONFIRMED by the enqueue (msteams-25): aging it out of
        // the grace window alone must not re-open it.
        $db = new \PDO('sqlite:' . $this->map->path);
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('UPDATE seen_inbound SET seen_at = seen_at - ' . (SessionMap::CLAIM_GRACE_SECONDS + 60) . " WHERE inbound_id = 'default:m-claim-1'");
        $this->inboundDm('crash probe', false, 'm-claim-1');
        self::assertSame(1, $this->serve->sendSeen, 'a confirmed claim stays closed past the grace window');

        // Simulate the kill-between-claim-and-enqueue: unconfirm (the crash
        // arm) + already backdated.
        $db->exec('UPDATE seen_inbound SET confirmed_at = NULL WHERE inbound_id = ' . "'default:m-claim-1'");
        $db = null;

        $this->inboundDm('crash probe', false, 'm-claim-1');
        self::assertSame(2, $this->serve->sendSeen, 'the redelivery of a dead claim must reprocess');

        $this->inboundDm('crash probe', false, 'm-claim-1');
        self::assertSame(2, $this->serve->sendSeen, 'and the re-confirmed row stays closed');
    }

    /**
     * msteams-19 (021): a durable event whose session maps to a face that no
     * longer exists gets its cursor advanced and the payload dropped — the
     * -22 ladder and the two-state claim make that ledger load-bearing, so
     * the drop must name itself instead of vanishing.
     */
    public function testADurableEventWithoutAFaceNamesItsDrop(): void
    {
        $lines = [];
        $router = new ConversationRouter(
            $this->bridge,
            $this->map,
            new \CandyCode\Bundles\MsTeams\Support\Log(static function (string $line) use (&$lines): void {
                $lines[] = $line;
            }, 'debug'),
            new TextSafety(),
            $this->loop,
            [],
        );
        $this->map->rememberConversation('sess_noface', 'msteams:ghost:dm:p', [
            'conversationId' => '19:x@thread.v2',
            'serviceUrl' => 'https://s.test',
        ]);

        $handle = new \ReflectionMethod(ConversationRouter::class, 'handleEvent');
        $handle->setAccessible(true);
        $handle->invoke($router, [
            'sessionId' => 'sess_noface',
            'type' => 'assistant.completed',
            'durable' => true,
            'seq' => 7,
            'data' => [],
        ]);

        $hits = \array_values(\array_filter(
            $lines,
            static fn (string $l): bool => \str_contains($l, 'durable_event_dropped_no_channel'),
        ));
        self::assertCount(1, $hits, 'the counted-but-unseen drop must say its name once');
    }

    /** @param array<string,mixed> $policy */
    private function boot(array $policy = [], ?PlatformFace $face = null, ?Log $log = null): void
    {
        $this->router = new ConversationRouter($this->bridge, $this->map, $log ?? Log::silent(), new TextSafety(), $this->loop, $policy);
        $this->router->addChannel($face ?? $this->face, 'default');

        $started = false;
        $this->serve->connect()->then(static function () use (&$started): void {
            $started = true;
        });
        // msteams-27: handshake admission awaited at 5 ms granularity instead
        // of a 100 ms × 20 fixed poll — success returns the moment the promise
        // settles, the 2 s ceiling is unchanged. (Reference capture: an arrow
        // fn would snapshot $started=false at definition.)
        if (!Settle::await($this->loop, 2000, function () use (&$started): bool {
            return $started;
        })) {
            self::fail('serve handshake never admitted');
        }
    }

    /** A face whose deliveries stay open until the test settles them. */
    private function deferredFace(): PlatformFace
    {
        return new class implements PlatformFace {
            /** @var list<string> */
            public array $started = [];

            /** @var list<Deferred> */
            public array $pending = [];

            public function name(): string
            {
                return 'msteams';
            }

            public function textChunkLimit(): int
            {
                return 200;
            }

            public function maxLinesPerMessage(): int
            {
                return 100;
            }

            public function deliver(array $ref, string $chunk): PromiseInterface
            {
                $this->started[] = $chunk;
                $deferred = new Deferred();
                $this->pending[] = $deferred;

                return $deferred->promise();
            }

            public function approvalFits(ApprovalPrompt $prompt): bool
            {
                return true;
            }

            public function promptApproval(array $ref, string $sessionId, array $ask, string $nonce, ApprovalPrompt $prompt): PromiseInterface
            {
                return resolve(null);
            }

            public function retireApproval(string $askId, string $line): void
            {
            }

            public function typing(array $ref): void
            {
            }
        };
    }

    /** @param array<string,mixed> $data */
    private function envelope(string $type, ?int $seq, array $data): array
    {
        return [
            'sessionId' => 'sess_fixture_1',
            'seq' => $seq,
            'type' => $type,
            'ts' => 1,
            'durable' => $seq !== null,
            'data' => $data,
        ];
    }

    /** Push an event and settle the loop until the router has processed it. */
    private function pushSettled(array $envelope): void
    {
        // msteams-27 note: kept as a bounded window — an inbound envelope may
        // legitimately move no serve-side counter (silent/reset arms), so the
        // legacy 250 ms ceiling is the honest settle here.
        $this->serve->pushEvent($envelope);
        self::runFor($this->loop, 250);
    }

    private function inboundDm(string $text, bool $isMention, string $inboundId): void
    {
        // msteams-27: deliberately NOT an early-return await — the dispatch
        // leg is multi-tick (session create, then send, then exec) and a
        // counter-move predicate returns between legs (the collect-mode test
        // pins this). The 300 ms ceiling is the honest settle.
        $this->router->inbound('msteams', self::DM_KEY, ['conversationId' => '19:dm-9@thread.v2', 'serviceUrl' => 'https://s.test', 'activityId' => $inboundId], $text, $isMention, $inboundId);
        self::runFor($this->loop, 300);
    }

    /** Drive one inbound message on an arbitrary docs/SPEC.md §9.1 conversation key. */
    private function inboundOn(string $key, string $text, bool $isMention = false): void
    {
        $conversationId = '19:' . \substr(\md5($key), 0, 8) . '@thread.v2';
        $inboundId = 'm-' . \substr(\md5($key . $text), 0, 8);
        $this->router->inbound('msteams', $key, ['conversationId' => $conversationId, 'serviceUrl' => 'https://s.test', 'activityId' => $inboundId], $text, $isMention, $inboundId);
        self::runFor($this->loop, 300);
    }

    private static function runFor(LoopInterface $loop, int $ms): void
    {
        $timer = $loop->addTimer($ms / 1000.0, static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
        $loop->cancelTimer($timer);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
