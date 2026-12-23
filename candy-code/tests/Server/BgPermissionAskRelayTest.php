<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionRunner;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Tests\Sessions\StoppableDaemonFixtureTrait;
use SugarCraft\Code\Tests\Support\HostProc;

use function json_encode;

/**
 * ISS-004: a permission ask inside a spawned background daemon is relayed to
 * the server's clients as a server-scope `permission.asked` named by the
 * background id, answerable with `permission.respond`, listed by
 * `permission.pending`, and cancelled when the session settles unanswered.
 *
 * The live daemon of each planted record is this very process, so adoption
 * keeps the session running while the test answers; the settle-cancel test
 * moves the in-memory status by hand, which is exactly what a reaped dead
 * daemon would do.
 */
final class BgPermissionAskRelayTest extends TestCase
{
    use StoppableDaemonFixtureTrait;

    private string $tempRoot = '';

    private ?ProtocolFixture $fixture = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!\function_exists('posix_getuid')) {
            self::markTestSkipped('the session index is named by uid and needs ext-posix');
        }
        $this->tempRoot = \sys_get_temp_dir() . '/rp' . \bin2hex(\random_bytes(4));
        \mkdir($this->tempRoot, 0o700);
    }

    protected function tearDown(): void
    {
        $this->fixture?->tearDown();
        if ($this->fixtureHome !== '') {
            $this->tearDownDaemonFixture();
        }
        ProtocolFixture::removeTree($this->tempRoot);

        parent::tearDown();
    }

    public function testARelayedAskIsAnnouncedAsAServerScopePermissionAskedEvent(): void
    {
        [$fixture, $id] = $this->serveWithAskedQuestion('sess_20261017000000_aaaa0001', $this->askRow('a1b2c3d4e5f60718', 'Bash'));
        $client = $fixture->client();
        $events = $fixture->context->background();
        self::assertNotNull($events);
        $events->poll();

        self::assertContains('permission.asked', $client->eventTypes());
        $asked = $client->events('permission.asked')[0]['data'];
        self::assertSame($id, $asked['sessionId'], 'the background id wears the sessionId name');
        self::assertSame($id, $asked['bgId']);
        self::assertSame('a1b2c3d4e5f60718', $asked['askId']);
        self::assertSame('Bash', $asked['tool']);
        self::assertSame(['command' => 'make -j4'], $asked['arguments']);
        self::assertSame(['once', 'reject'], $asked['options']);
        self::assertSame(\strtotime($asked['requestedAt']), $asked['askedAt'], 'stamped like a question of a hosted session');
        foreach ($client->events() as $event) {
            self::assertSame([], \SugarCraft\Code\Protocol\Schema\ProtocolSchema::errors(
                $event,
                \SugarCraft\Code\Protocol\Schema\Schema::ref(\SugarCraft\Code\Protocol\Schema\Definitions::ENVELOPE),
            ), $event['type'] . ' envelope');
        }
        self::assertSame(0, $events->pollAsks(), 'a second poll sees the same ask and announces nothing twice');
    }

    public function testPermissionPendingListsRelayedAsksBesideHostedOnes(): void
    {
        [$fixture, $id] = $this->serveWithAskedQuestion('sess_20261017000000_aaaa0002', $this->askRow('b1b2c3d4e5f60718', 'Edit'));
        $client = $fixture->client();

        $all = $this->checked($client, 'permission.pending');
        $items = \array_values(\array_filter($all['items'], static fn (array $row): bool => ($row['bgId'] ?? null) === $id));
        self::assertCount(1, $items);
        self::assertSame('b1b2c3d4e5f60718', $items[0]['askId']);
        self::assertSame($id, $items[0]['sessionId']);

        $mine = $this->checked($client, 'permission.pending', ['sessionId' => $id]);
        self::assertCount(1, $mine['items'], 'filtering by the background id keeps only its question');

        $sessionId = $fixture->session($client);
        $theirs = $this->checked($client, 'permission.pending', ['sessionId' => $sessionId]);
        self::assertSame([], $theirs['items'], 'a hosted session does not inherit the daemon\'s question');
    }

    public function testAnsweringOverTheWireWritesTheLineTheDaemonReadsAndEmitsSettled(): void
    {
        [$fixture, $id] = $this->serveWithAskedQuestion('sess_20261017000000_aaaa0003', $this->askRow('c1b2c3d4e5f60718', 'Bash'));
        $client = $fixture->client();
        $fixture->context->background()?->poll();

        $answered = $this->checked($client, 'permission.respond', [
            'sessionId' => $id,
            'askId' => 'c1b2c3d4e5f60718', 'askToken' => self::token('c1b2c3d4e5f60718'),
            'reply' => 'once',
            'note' => 'fine',
        ]);
        self::assertSame(['applied' => true, 'askId' => 'c1b2c3d4e5f60718', 'reply' => 'once', 'cascaded' => [], 'saved' => null, 'granted' => null], $answered);

        $settled = $client->events('permission.settled');
        self::assertCount(1, $settled);
        self::assertSame($id, $settled[0]['data']['sessionId']);
        self::assertSame('once', $settled[0]['data']['reply']);

        $answerLine = $this->answerRows($fixture, 'sess_20261017000000_aaaa0003');
        self::assertCount(1, $answerLine);
        self::assertSame('c1b2c3d4e5f60718', $answerLine[0]['askId']);
        self::assertSame('once', $answerLine[0]['reply']);
        self::assertSame('fine', $answerLine[0]['note']);
    }

    public function testAnAnswerMustNameTheAskingItWasGivenFor(): void
    {
        $id = 'sess_20261017000000_aaaa000a';
        $askId = '3a0b0c0d0e0f1014';
        [$fixture] = $this->serveWithAskedQuestion($id, $this->askRow($askId, 'Bash'));
        $client = $fixture->client();
        $events = $fixture->context->background();
        self::assertNotNull($events);
        $events->poll();
        $asked = $client->events('permission.asked');
        self::assertSame(self::token($askId), $asked[0]['data']['askToken'] ?? null, 'the event hands the client the asking it is');

        $bare = $client->request('permission.respond', ['sessionId' => $id, 'askId' => $askId, 'reply' => 'once']);
        self::assertSame('ask_token_required', $bare['error']['data']['kind'] ?? null);
        self::assertSame([], $this->answerRows($fixture, $id), 'an answer that names no asking writes nothing');

        // The daemon re-issues the call under the same id with a fresh token
        // before the client's click lands.
        $fresh = \substr(\hash('sha256', 'reissued'), 0, 32);
        \file_put_contents($this->plantedDirs[$id] . '/' . $id . '.ask', (string) \json_encode([
            ...\json_decode($this->askRow($askId, 'Bash'), true),
            'askToken' => $fresh,
        ]) . "\n", FILE_APPEND);

        $stale = $client->request('permission.respond', ['sessionId' => $id, 'askId' => $askId, 'askToken' => self::token($askId), 'reply' => 'once']);
        self::assertSame(-32009, $stale['error']['code'] ?? null);
        self::assertSame('ask_reissued', $stale['error']['data']['kind'] ?? null, 'the answer was given for the earlier asking');
        self::assertSame([], $this->answerRows($fixture, $id), 'and never lands on the new one');

        $this->checked($client, 'permission.respond', ['sessionId' => $id, 'askId' => $askId, 'askToken' => $fresh, 'reply' => 'reject']);
        $rows = $this->answerRows($fixture, $id);
        self::assertCount(1, $rows);
        self::assertSame($fresh, $rows[0]['askToken'] ?? null, 'the answer for the new asking names it');
    }

    public function testARefusalCarriesWhoRefusedAndWhyToTheDaemon(): void
    {
        foreach (['c2b2c3d4e5f60718' => true, 'c3b2c3d4e5f60718' => null] as $askId => $byUser) {
            [$fixture, $id] = $this->serveWithAskedQuestion('sess_20261017000000_' . \substr($askId, 0, 8), $this->askRow($askId, 'Bash'));
            $client = $fixture->client();
            $fixture->context->background()?->poll();

            $this->checked($client, 'permission.respond', [
                'sessionId' => $id, 'askId' => $askId, 'askToken' => self::token($askId), 'reply' => 'reject', 'note' => 'not on Fridays',
                ...($byUser === null ? [] : ['byUser' => $byUser]),
            ]);

            $rows = $this->answerRows($fixture, $id);
            self::assertCount(1, $rows);
            self::assertSame('not on Fridays', $rows[0]['note']);
            self::assertSame($byUser, $rows[0]['byUser'] ?? null, 'a client that does not say who answered claims no user');
        }
    }

    public function testASecondAnswerIsRefusedTheSameWayAnAnsweredHostedQuestionIs(): void
    {
        [$fixture, $id] = $this->serveWithAskedQuestion('sess_20261017000000_aaaa0004', $this->askRow('d1b2c3d4e5f60718', 'Bash'));
        $client = $fixture->client();
        $fixture->context->background()?->poll();
        $this->checked($client, 'permission.respond', ['sessionId' => $id, 'askId' => 'd1b2c3d4e5f60718', 'askToken' => self::token('d1b2c3d4e5f60718'), 'reply' => 'reject']);

        $again = $client->request('permission.respond', ['sessionId' => $id, 'askId' => 'd1b2c3d4e5f60718', 'askToken' => self::token('d1b2c3d4e5f60718'), 'reply' => 'once']);
        self::assertSame(-32009, $again['error']['code']);
        self::assertSame('already_resolved', $again['error']['data']['kind']);
        self::assertSame('reject', $again['error']['data']['resolved']['reply']);
        self::assertCount(1, $this->answerRows($fixture, 'sess_20261017000000_aaaa0004'), 'the first answer stands');
    }

    public function testCascadeOnARelayedQuestionIsRefusedAndAnUnknownQuestionLooksUnknown(): void
    {
        [$fixture, $id] = $this->serveWithAskedQuestion('sess_20261017000000_aaaa0005', $this->askRow('e1b2c3d4e5f60718', 'Bash'));
        $client = $fixture->client();
        $fixture->context->background()?->poll();

        $cascade = $client->request('permission.respond', ['sessionId' => $id, 'askId' => 'e1b2c3d4e5f60718', 'askToken' => self::token('e1b2c3d4e5f60718'), 'reply' => 'reject', 'cascade' => true]);
        self::assertSame('cascade_unavailable', $cascade['error']['data']['kind']);
        self::assertSame([], $this->answerRows($fixture, 'sess_20261017000000_aaaa0005'), 'a refused cascade answers nothing');

        $ghost = $client->request('permission.respond', ['sessionId' => $id, 'askId' => 'ffffffffffffffff', 'askToken' => self::token('ffffffffffffffff'), 'reply' => 'once']);
        self::assertSame('ask_not_found', $ghost['error']['data']['kind']);

        $elsewhere = $client->request('permission.respond', ['sessionId' => 'sess_20261017000000_99999999', 'askId' => 'e1b2c3d4e5f60718', 'askToken' => self::token('e1b2c3d4e5f60718'), 'reply' => 'once']);
        self::assertSame('ask_not_found', $elsewhere['error']['data']['kind']);
    }

    public function testAQuestionWhoseSessionSettlesIsCancelledNotAnswerable(): void
    {
        [$fixture, $id, $supervisor] = $this->serveWithAskedQuestion('sess_20261017000000_aaaa0006', $this->askRow('f1b2c3d4e5f60718', 'Bash'));
        $client = $fixture->client();
        $events = $fixture->context->background();
        self::assertNotNull($events);
        $events->poll();
        self::assertCount(1, $client->events('permission.asked'));
        self::assertSame(1, $client->call('server.health')['backgroundRunning'], 'the server is not at rest while it runs');

        // A dead daemon's reap looks exactly like this to the event pump.
        $supervisor->addSession(new BackgroundSession(
            id: $id,
            name: 'ask relay job',
            agent: $this->agent(),
            task: 'hold a question',
            workingDirectory: $fixture->root,
            status: BackgroundSessionStatus::Completed,
        ));
        $events->poll();
        self::assertSame(0, $client->call('server.health')['backgroundRunning']);

        $settled = $client->events('permission.settled');
        self::assertCount(1, $settled);
        self::assertTrue($settled[0]['data']['cancelled']);
        self::assertSame('f1b2c3d4e5f60718', $settled[0]['data']['askId']);

        $late = $client->request('permission.respond', ['sessionId' => $id, 'askId' => 'f1b2c3d4e5f60718', 'askToken' => self::token('f1b2c3d4e5f60718'), 'reply' => 'once']);
        self::assertSame('ask_not_found', $late['error']['data']['kind'], 'a cancelled question is not answerable');
        self::assertSame([], $events->pendingAsks());
    }

    public function testARestartedServerDoesNotReAnnounceAnAnsweredQuestion(): void
    {
        // F3 (ISS-004 rv5): a server that boots onto a question its
        // predecessor already saw answered must treat the answer FILE as
        // its memory. Without that read the ask re-broadcasts as fresh,
        // `permission.pending` lies, and a second respond appends a
        // duplicate row to a question nobody is polling any more.
        $id = 'sess_20261017000000_aaaa0007';
        $askId = '0a0b0c0d0e0f1011';
        [$fixture] = $this->serveWithAskedQuestion($id, $this->askRow($askId, 'Bash'));
        $dir = $this->plantedDirs[$id];
        \file_put_contents($dir . '/' . $id . '.answer', (string) json_encode([
            'askId' => $askId,
            'askToken' => self::token($askId),
            'reply' => 'once',
            'note' => '',
            'answeredAt' => date('c'),
        ]) . "\n", FILE_APPEND);
        $client = $fixture->client();
        $events = $fixture->context->background();
        self::assertNotNull($events);

        self::assertSame(0, $events->pollAsks(), 'the answered question announces nothing');
        self::assertSame([], $client->events('permission.asked'));
        self::assertSame([], \array_values(\array_filter(
            $events->pendingAsks(),
            static fn (array $row): bool => ($row['bgId'] ?? null) === $id,
        )), 'and lists as nothing pending');

        $late = $client->request('permission.respond', ['sessionId' => $id, 'askId' => $askId, 'askToken' => self::token($askId), 'reply' => 'reject']);
        self::assertSame(-32009, $late['error']['code'], 'it reports the record, not a new answer');
        self::assertSame('already_resolved', $late['error']['data']['kind']);
        self::assertSame('once', $late['error']['data']['resolved']['reply']);
        self::assertCount(1, $this->answerRows($fixture, $id), 'the duplicate row is never appended');
    }

    public function testAQuestionTheDaemonTimedOutOnSettlesLeavesPendingAndRefusesLateAnswers(): void
    {
        // F4 (ISS-004 rv5): the daemon's settle line is the server's notice
        // that the window closed without an answer. A client that saw the
        // announcement gets exactly one settled event; a client that asks
        // the files afterwards never sees the question at all.
        $id = 'sess_20261017000000_aaaa0008';
        $askId = '1a0b0c0d0e0f1012';
        [$fixture] = $this->serveWithAskedQuestion($id, $this->askRow($askId, 'Bash'));
        $client = $fixture->client();
        $events = $fixture->context->background();
        self::assertNotNull($events);
        $events->poll();
        self::assertCount(1, $client->events('permission.asked'), 'announced while open');

        $dir = $this->plantedDirs[$id];
        \file_put_contents($dir . '/' . $id . '.ask', (string) json_encode([
            'askId' => $askId,
            'settled' => 'timeout',
            'settledAt' => date('c'),
        ]) . "\n", FILE_APPEND);
        self::assertSame(1, $events->poll(), 'the closure is the one event this earns');

        $settled = $client->events('permission.settled');
        self::assertCount(1, $settled);
        self::assertTrue($settled[0]['data']['cancelled'], 'a closed window is a settled-without-answer');
        self::assertSame($askId, $settled[0]['data']['askId']);
        self::assertArrayNotHasKey('reply', $settled[0]['data'], 'no reply word was ever spoken');
        self::assertSame([], $events->pendingAsks(), 'the phantom left pending');

        $late = $client->request('permission.respond', ['sessionId' => $id, 'askId' => $askId, 'askToken' => self::token($askId), 'reply' => 'once']);
        self::assertSame('ask_not_found', $late['error']['data']['kind'], 'nobody is polling an expired window');
        self::assertSame([], $this->answerRows($fixture, $id), 'and no row is written for it');
    }

    public function testARelayedAlwaysAnswersAndEchoesAtTheStrengthThatLanded(): void
    {
        // `always` to a relayed question that offers none lands once, and
        // every surface — the row, the settled event, the respond
        // result — says `once`. Including the shape where `remember:
        // "session"` coerced the client's own `once` up to `always` on the
        // way in: the echo tells what the daemon applied, not what the
        // client asked to be remembered.
        $id = 'sess_20261017000000_aaaa0009';
        $askId = '2a0b0c0d0e0f1013';
        [$fixture] = $this->serveWithAskedQuestion($id, $this->askRow($askId, 'Bash'));
        $client = $fixture->client();
        $fixture->context->background()?->poll();

        $answered = $this->checked($client, 'permission.respond', [
            'sessionId' => $id,
            'askId' => $askId, 'askToken' => self::token($askId),
            'reply' => 'always',
            'remember' => 'session',
            'note' => 'sure',
        ]);
        self::assertSame(['applied' => true, 'askId' => $askId, 'reply' => 'once', 'cascaded' => [], 'saved' => null, 'granted' => null], $answered, 'the result echoes the applied strength');

        $settled = $client->events('permission.settled');
        self::assertCount(1, $settled);
        self::assertSame('once', $settled[0]['data']['reply'], 'the event echoes it too');
        $rows = $this->answerRows($fixture, $id);
        self::assertCount(1, $rows);
        self::assertSame('once', $rows[0]['reply'], 'the daemon is handed the word it honours as once natively');
    }

    /** The question offers what the same one offers in the turn, and the answer holds for the session that started the run. */
    public function testAnAlwaysHoldsForTheRunAndTheSessionThatStartedIt(): void
    {
        foreach (['its own directory' => true, 'another directory' => false] as $case => $same) {
            $id = $same ? 'sess_20261017000000_aaaa0011' : 'sess_20261017000000_aaaa0012';
            $first = '4a0b0c0d0e0f1015';
            $second = '4a0b0c0d0e0f1016';
            $offering = static fn (string $line): string => (string) json_encode([
                ...(array) json_decode($line, true),
                'options' => ['once', 'always', 'reject'],
                'alwaysScope' => \SugarCraft\Code\Backend\PendingAsk::alwaysScopeOf('Bash', ['command' => 'make -j4'], null),
            ]) . "\n";
            [$fixture, , $supervisor] = $this->serveWithAskedQuestion($id, $offering($this->askRow($first, 'Bash')));
            $client = $fixture->client();
            $supervisor->addSession(new BackgroundSession(
                id: $id,
                name: 'ask relay job',
                agent: $this->agent(),
                task: 'hold a question',
                workingDirectory: $same ? $fixture->root : $this->tempRoot,
                status: BackgroundSessionStatus::Running,
                tags: ['parent:' . $fixture->session($client)],
            ));
            $events = $fixture->context->background();
            self::assertNotNull($events);
            $events->poll();
            $question = $client->events('permission.asked')[0]['data'] ?? [];
            self::assertSame(['once', 'always', 'reject'], $question['options'] ?? null, $case);
            self::assertSame($same ? null : true, $question['runOnly'] ?? null, 'and it says where the run alone would remember: ' . $case);
            self::assertSame($same ? null : true, $events->pendingAsks()[0]['runOnly'] ?? null, $case);

            $answered = $this->checked($client, 'permission.respond', ['sessionId' => $id, 'askId' => $first, 'askToken' => self::token($first), 'reply' => 'always']);
            self::assertSame('always', $answered['reply'], $case);
            self::assertStringContainsString('make', (string) $answered['granted'], $case);
            self::assertSame('always', $this->answerRows($fixture, $id)[0]['reply'] ?? null, 'the run remembers it: ' . $case);

            // The next run of the session, or this one, asks the same.
            \file_put_contents($this->plantedDirs[$id] . '/' . $id . '.ask', $offering($this->askRow($second, 'Bash')), FILE_APPEND);
            $events->poll();
            $replies = array_column($this->answerRows($fixture, $id), 'reply', 'askId');
            self::assertSame($same ? [$first => 'always', $second => 'once'] : [$first => 'always'], $replies, $case);
            self::assertSame($same ? [] : [$second], array_column($events->pendingAsks(), 'askId'), $case);
        }
    }

    /** A run belongs to no person, so in a conversation people are authorized in no chat answers for it. */
    public function testNoChatAnswersForARunOfAGuardedConversation(): void
    {
        $id = 'sess_20261017000000_aaaa0013';
        $askId = '4a0b0c0d0e0f1017';
        [$fixture, , $supervisor] = $this->serveWithAskedQuestion($id, $this->askRow($askId, 'Bash'));
        $client = $fixture->client();
        $parent = $fixture->session($client);
        $supervisor->addSession(new BackgroundSession(
            id: $id,
            name: 'ask relay job',
            agent: $this->agent(),
            task: 'hold a question',
            workingDirectory: $this->tempRoot,
            status: BackgroundSessionStatus::Running,
            tags: ['parent:' . $parent],
        ));
        $fixture->context->background()?->poll();
        $chat = WireClient::open($fixture->dispatcher, 'chat', ChatApproval::GATEWAY_PRINCIPAL);
        $chat->hello();
        $answer = ['sessionId' => $id, 'askId' => $askId, 'askToken' => self::token($askId), 'reply' => 'once'];

        self::assertTrue($fixture->hub->open($parent)->access()->guard(), 'it was not guarded before');
        self::assertSame('authorization_required', $chat->request('permission.respond', $answer)['error']['data']['kind'] ?? null);
        $fixture->hub->close($parent, force: true);
        self::assertSame('authorization_required', $chat->request('permission.respond', $answer)['error']['data']['kind'] ?? null, 'nor when it is not open');
        self::assertSame([], $this->answerRows($fixture, $id));

        self::assertTrue($this->checked($client, 'permission.respond', $answer)['applied'], 'the owner of the machine does');
    }

    /** `remember: "user"` saves the rule the question offers, as it does for one of an open session. */
    public function testAnAlwaysThatIsToBeSavedWritesTheOfferedRule(): void
    {
        $id = 'sess_20261017000000_aaaa0013';
        $askId = '5a0b0c0d0e0f1017';
        $line = (string) json_encode([
            ...(array) json_decode($this->askRow($askId, 'Bash'), true),
            'options' => ['once', 'always', 'reject'],
            'alwaysScope' => \SugarCraft\Code\Backend\PendingAsk::alwaysScopeOf('Bash', ['command' => 'make -j4'], null),
        ]) . "\n";
        [$fixture] = $this->serveWithAskedQuestion($id, $line);
        $client = $fixture->client();
        $fixture->context->background()?->poll();

        $answered = $this->checked($client, 'permission.respond', ['sessionId' => $id, 'askId' => $askId, 'askToken' => self::token($askId), 'reply' => 'always', 'remember' => 'user', 'pattern' => 'make -j4']);
        self::assertNotNull($answered['saved']);
        $config = (array) json_decode((string) \file_get_contents($fixture->dir . '/config.json'), true);
        self::assertSame([['pattern' => 'Bash(make -j4)', 'action' => 'allow', 'saved' => true]], $config['permissionRules'] ?? null);
        self::assertSame('make -j4', $this->answerRows($fixture, $id)[0]['pattern'] ?? null, 'and the run remembers that scope');
    }

    /** @return iterable<string, array{string, array<string, string>, list<string>, bool}> */
    public static function questionsToSave(): iterable
    {
        $always = ['once', 'always', 'reject'];
        yield 'a file, in a worktree' => ['Edit', ['file_path' => 'src/a.php'], $always, true];
        yield 'a command' => ['Bash', ['command' => 'make -j4'], $always, true];
        yield 'a line no rule can say' => ['Bash', ['command' => 'make -j4 | tail -3'], $always, false];
        yield 'a question that offers no always' => ['Bash', ['command' => 'make -j4'], ['once', 'reject'], false];
    }

    /**
     * What `remember: "user"` writes is the rule the question showed, read
     * against the directory the run works in; where it showed none, nothing.
     *
     * @param array<string, string> $arguments
     * @param list<string>          $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('questionsToSave')]
    public function testOnlyTheRuleTheQuestionShowedIsSaved(string $tool, array $arguments, array $options, bool $savable): void
    {
        $id = 'sess_20261017000000_aaaa0014';
        $askId = '5a0b0c0d0e0f1018';
        $worktree = $this->tempRoot . '/worktree';
        mkdir($worktree);
        if (isset($arguments['file_path'])) {
            $arguments['file_path'] = $worktree . '/' . $arguments['file_path'];
        }
        $shown = \SugarCraft\Code\Backend\PendingAsk::alwaysScopeOf($tool, $arguments, $worktree);
        self::assertSame($savable || $options === ['once', 'reject'], isset($shown['saves']), 'fixture');
        [$fixture, , $supervisor] = $this->serveWithAskedQuestion($id, (string) json_encode([
            ...(array) json_decode($this->askRow($askId, $tool), true),
            'arguments' => $arguments,
            'options' => $options,
            ...($options === ['once', 'reject'] ? [] : ['alwaysScope' => $shown]),
        ]) . "\n");
        $client = $fixture->client();
        $supervisor->addSession(new BackgroundSession(
            id: $id,
            name: 'ask relay job',
            agent: $this->agent(),
            task: 'hold a question',
            workingDirectory: $worktree,
            status: BackgroundSessionStatus::Running,
        ));
        $fixture->context->background()?->poll();

        $answered = $this->checked($client, 'permission.respond', ['sessionId' => $id, 'askId' => $askId, 'askToken' => self::token($askId), 'reply' => 'always', 'remember' => 'user']);

        self::assertNotNull($answered['saved'], 'and what became of it is said');
        $config = \is_file($fixture->dir . '/config.json') ? (array) json_decode((string) \file_get_contents($fixture->dir . '/config.json'), true) : [];
        $rules = array_column($config['permissionRules'] ?? [], 'pattern');
        self::assertSame($savable ? \SugarCraft\Code\Permissions\SessionPermissionMemo::savablePatterns($tool, $arguments, $worktree) : [], $rules);
        if ($savable) {
            self::assertContains($shown['saves'], $rules);
        }
    }

    /** The worktree of a Task is made in the daemon: until then the run's directory is the project. */
    public function testAnAlwaysToARunInAWorktreeHoldsForThatRunAlone(): void
    {
        $id = 'sess_20261017000000_aaaa0015';
        $askId = '5a0b0c0d0e0f1019';
        [$fixture, , $supervisor] = $this->serveWithAskedQuestion($id, (string) json_encode([
            ...(array) json_decode($this->askRow($askId, 'Bash'), true),
            'arguments' => ['command' => 'make -j4'],
            'options' => ['once', 'always', 'reject'],
            'alwaysScope' => \SugarCraft\Code\Backend\PendingAsk::alwaysScopeOf('Bash', ['command' => 'make -j4'], null),
        ]) . "\n");
        $client = $fixture->client();
        $parent = $fixture->session($client);
        $supervisor->addSession(new BackgroundSession(
            id: $id,
            name: 'ask relay job',
            agent: $this->agent(),
            task: 'hold a question',
            workingDirectory: (string) $fixture->context->hub()->workspace()->root,
            status: BackgroundSessionStatus::Running,
            tags: [BackgroundSession::PARENT_TAG_PREFIX . $parent, BackgroundSession::WORKTREE_TAG],
        ));
        $fixture->context->background()?->poll();

        $shown = array_values(array_filter($this->checked($client, 'permission.pending', [])['items'], static fn (array $item): bool => ($item['askId'] ?? null) === $askId))[0];
        self::assertTrue($shown['runOnly'] ?? null);
        self::assertArrayNotHasKey('saves', $shown['alwaysScope']);

        $answered = $this->checked($client, 'permission.respond', ['sessionId' => $id, 'askId' => $askId, 'askToken' => self::token($askId), 'reply' => 'always', 'remember' => 'user']);
        self::assertSame('always', $answered['reply']);
        self::assertStringContainsString('not saved: it works in a worktree of its own', (string) $answered['saved']);
        self::assertFileDoesNotExist($fixture->dir . '/config.json');
        self::assertSame([], $fixture->context->hub()->get($parent)?->grants()->grants());
    }

    public function testWithoutASupervisorTheLegacyAskNotFoundIsByteForByteWhatItAlwaysWas(): void
    {
        $fixture = $this->fixture = ProtocolFixture::new();
        $client = $fixture->client();

        $error = $client->request('permission.respond', ['sessionId' => 'sess_20261017000000_00000000', 'askId' => 'a1b2c3d4e5f60718', 'askToken' => self::token('a1b2c3d4e5f60718'), 'reply' => 'once']);
        self::assertSame('ask_not_found', $error['error']['data']['kind']);
        self::assertStringContainsString('is not open, so no question of it is open', $error['error']['message']);
    }

    public function testTheSpawnPathCarriesTheAskWindowIntoTheDaemonConfigAndTheRunnerHonorsIt(): void
    {
        $supervisor = new BackgroundSupervisor(tempRoot: $this->tempRoot);
        $code = $supervisor->buildSessionDaemonCode(
            socketPath: '/s.sock',
            bufferPath: '/s.buffer',
            tokenPath: '/s.token',
            sessionId: 'sess_20261017000000_aaaa00aa',
            task: 't',
            workingDirectory: '/w',
            provider: 'p',
            model: 'm',
            timeoutSeconds: 60,
            permissionAskTimeout: 30.0,
        );
        self::assertStringContainsString('permissionAskTimeout', $code);
        $without = $supervisor->buildSessionDaemonCode(
            socketPath: '/s.sock',
            bufferPath: '/s.buffer',
            tokenPath: '/s.token',
            sessionId: 'sess_20261017000000_aaaa00aa',
            task: 't',
            workingDirectory: '/w',
            provider: 'p',
            model: 'm',
            timeoutSeconds: 60,
        );
        self::assertStringNotContainsString('permissionAskTimeout', $without, 'a /bg spawn without a server window is byte-identical to what it was');

        self::assertSame(30.0, (float) $this->configFromDaemonCode($code)['permissionAskTimeout']);
        self::assertArrayNotHasKey('permissionAskTimeout', $this->configFromDaemonCode($without));
    }

    public function testTheRunnerReadsTheAskWindowFromItsConfigAndDefaultsToOff(): void
    {
        $reflected = new \ReflectionClass(BackgroundSessionRunner::class);
        $params = $reflected->getConstructor()?->getParameters() ?? [];
        $last = $params[count($params) - 1] ?? null;
        $window = $params[count($params) - 2] ?? null;
        self::assertNotNull($last);
        self::assertNotNull($window);
        // F1: the window used to be last; the minted answer path now rides
        // after it, so a config naming neither is the pre-F1 shape verbatim.
        self::assertSame('permissionAnswerPath', $last->getName());
        self::assertSame('', $last->getDefaultValue(), 'no mint key means the derived channel: the pre-F1 daemon stays');
        self::assertSame('permissionAskTimeout', $window->getName());
        self::assertSame(-1.0, $window->getDefaultValue(), 'no config key means no relay: the pre-ISS-004 approver stays');

        $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Background/BackgroundSessionRunner.php');
        self::assertSame(1, preg_match('/permissionAskTimeout[^\n]*is_numeric/s', $source), 'fromConfig parses the window before trusting it');
        // Split-concat, not a glued literal: the corpus census harvests every
        // glob-shaped string tree-wide, and only the pre-existing bare '*'
        // wildcard may be admitted here (a fresh glued needle would drift its
        // pinned pair-count).
        self::assertSame(1, preg_match('/permissionAnswerPath[^\n]' . '*' . 'is_string/s', $source), 'fromConfig parses the mint before trusting it');
        self::assertSame(1, preg_match('/isMintedAnswerPath\(/s', $source), 'the mint door is the only way an argv path is honoured');
        self::assertSame(1, preg_match('/withPermissionApprover\(\s*\(new BackgroundPermissionRelay\(/s', (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Background/BackgroundSessionRunner.php')));

        $methods = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Protocol/Methods/BgMethods.php');
        self::assertSame(1, preg_match('/permissionAskTimeout:\s*\$call->server->config\(\)->askTimeoutSeconds/', $methods), 'bg.spawn hands every spawned daemon the server ask window');
    }

    // ── fixtures ───────────────────────────────────────────────────────

    /**
     * A server whose workspace adopted a live session (daemon = this process)
     * that has one relayed question open, already written to the ask channel.
     *
     * @return array{0: ProtocolFixture, 1: string, 2: BackgroundSupervisor}
     */
    private function serveWithAskedQuestion(string $id, string $askLine): array
    {
        // tearDown() closes one server, and a test may start two.
        $this->fixture?->tearDown();
        $supervisor = new BackgroundSupervisor(tempRoot: $this->tempRoot);
        $fixture = $this->fixture = ProtocolFixture::new(supervisor: $supervisor);
        $files = $this->plantRecord($id, (int) getmypid(), $this->deadOwner(), $fixture->root);
        \file_put_contents($files['dir'] . '/' . $id . '.ask', $askLine);
        $fixture->dispatcher->start();

        return [$fixture, $id, $supervisor];
    }

    /** @return array<string, mixed> one line of the ask protocol, as the relay writes it */
    private function askRow(string $askId, string $tool): string
    {
        return (string) json_encode([
            'askId' => $askId,
            'askToken' => self::token($askId),
            'toolCallId' => 'call-7',
            'tool' => $tool,
            'arguments' => ['command' => 'make -j4'],
            'reason' => 'Run make -j4?',
            'source' => 'gate',
            'mode' => 'auto',
            'options' => ['once', 'reject'],
            'requestedAt' => date('c'),
        ]) . "\n";
    }

    /** The asking token the planted daemon wrote for $askId. */
    private static function token(string $askId): string
    {
        return \substr(\hash('sha256', $askId), 0, 32);
    }

    /** @return list<array<string, mixed>> */
    private function answerRows(ProtocolFixture $fixture, string $id): array
    {
        $rows = [];
        $dir = $this->plantedDirs[$id] ?? null;
        self::assertNotNull($dir, 'the session was planted by this test');
        $path = $dir . '/' . $id . '.answer';
        if (!\is_file($path)) {
            return [];
        }
        foreach (explode("\n", (string) \file_get_contents($path)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = json_decode($line, true);
            self::assertIsArray($row);
            $rows[] = $row;
        }

        return $rows;
    }

    /** @var array<string, string> */
    private array $plantedDirs = [];

    /**
     * @return array{record: string, socket: string, buffer: string, log: string, token: string, dir: string}
     */
    private function plantRecord(string $id, int $daemonPid, array $owner, string $workingDirectory, array $tags = []): array
    {
        $dir = $this->tempRoot . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . posix_getuid() . '_' . \bin2hex(\random_bytes(8));
        \mkdir($dir, 0o700);
        $this->plantedDirs[$id] = $dir;
        $files = [
            'socket' => $dir . '/' . $id . '.sock',
            'buffer' => $dir . '/' . $id . '.buffer',
            'log' => $dir . '/' . $id . '.buffer.log',
            'token' => $dir . '/' . $id . '.token',
        ];
        \file_put_contents($files['socket'], '');
        \file_put_contents($files['buffer'], "[session:heartbeat]\n");
        \file_put_contents($files['log'], '');
        \file_put_contents($files['token'], 'token');

        $index = $this->tempRoot . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . posix_getuid() . BackgroundSupervisor::INDEX_DIR_SUFFIX;
        if (!\is_dir($index)) {
            \mkdir($index, 0o700);
        }
        $record = $index . '/' . $id . '.json';
        \file_put_contents($record, (string) json_encode([
            'id' => $id,
            'name' => 'ask relay job',
            'task' => 'hold a question',
            'workingDirectory' => $workingDirectory,
            'timeoutSeconds' => 120,
            'tags' => $tags,
            'createdAt' => time() - 60,
            'agent' => $this->agent()->toArray(),
            'socketPath' => $files['socket'],
            'bufferPath' => $files['buffer'],
            'tokenPath' => $files['token'],
            'pid' => $daemonPid,
            'startTime' => BackgroundSupervisor::procStartTime($daemonPid),
            'owner' => $owner,
        ]));
        \chmod($record, 0o600);

        return ['record' => $record] + $files + ['dir' => $dir];
    }

    /** @return array{pid: int, startTime: ?int} */
    private function deadOwner(): array
    {
        $proc = \proc_open([PHP_BINARY, '-r', 'exit(0);'], [['file', HostProc::devNull(), 'r'], ['file', HostProc::devNull(), 'a'], ['file', HostProc::devNull(), 'a']], $pipes);
        self::assertIsResource($proc);
        $pid = (int) \proc_get_status($proc)['pid'];
        \proc_close($proc);

        return ['pid' => $pid, 'startTime' => 1];
    }

    private function agent(): Agent
    {
        return new Agent(
            name: 'bg-agent',
            description: 'Background agent',
            prompt: '',
            model: '',
            provider: '',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true,
        );
    }

    /** @return array<string, mixed> */
    private function configFromDaemonCode(string $code): array
    {
        // The daemon code embeds its config as one var_export'ed JSON literal.
        self::assertSame(1, preg_match("/json_decode\('((?:[^'\\\\]|\\\\.)*)', true\)/", $code, $match), 'the daemon code embeds one config literal');
        $config = json_decode(str_replace(["\\'", '\\\\'], ["'", '\\'], $match[1]), true);
        self::assertIsArray($config);

        return $config;
    }

    /** @return array<string, mixed> */
    private function checked(WireClient $client, string $method, array $params = []): array
    {
        $reply = $client->request($method, $params);
        self::assertArrayHasKey('result', $reply, $method . ': ' . json_encode($reply['error'] ?? null));

        return $reply['result'];
    }
}
