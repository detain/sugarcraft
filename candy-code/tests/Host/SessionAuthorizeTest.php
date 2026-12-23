<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\CommandBackend;
use SugarCraft\Code\Host\InProcessHostServices;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Protocol\Methods\AuthorizationMethods;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\Principal;
use SugarCraft\Plugins\Host\AuthorizesSessions;

/** A session somebody was authorized in does nothing any more for a caller who names nobody it knows. */
final class SessionAuthorizeTest extends TestCase
{
    private GuardedSession $chat;

    protected function setUp(): void
    {
        $this->chat = GuardedSession::open(static fn (string $root): array => [new Bash($root)]);
    }

    protected function tearDown(): void
    {
        $this->chat->close();
    }

    /** @return iterable<string, array{\Closure(GuardedSession, ?string): mixed}> */
    public static function calls(): iterable
    {
        yield 'session.send' => [static fn (GuardedSession $chat, ?string $as): mixed => $chat->send('hello', $as, 'named')];
        yield 'command.exec' => [static fn (GuardedSession $chat, ?string $as): mixed => $chat->exec('status', '', $as, 'named')];
        yield 'permission.respond' => [static fn (GuardedSession $chat, ?string $as): mixed => $chat->respond('none-such', 'once', $as)];
        yield 'session.cancel' => [static fn (GuardedSession $chat, ?string $as): mixed => $chat->cancel($as)];
    }

    /** @param \Closure(GuardedSession, ?string): mixed $ask */
    #[DataProvider('calls')]
    public function testAGuardedSessionWantsToKnowForWhom(\Closure $ask): void
    {
        $jane = $this->chat->authorize('Jane', GuardedSession::policy(['*'], commands: ['status']));

        self::assertSame(AuthorizesSessions::REQUIRED, $this->kind($ask($this->chat, null)));
        self::assertSame(AuthorizesSessions::UNKNOWN, $this->kind($ask($this->chat, str_repeat('0', 32))));
        self::assertSame('invalid_params', $this->kind($ask($this->chat, '')));
        self::assertNotContains($this->kind($ask($this->chat, $jane)), [AuthorizesSessions::REQUIRED, AuthorizesSessions::UNKNOWN]);
    }

    /** @param \Closure(GuardedSession, ?string): mixed $ask */
    #[DataProvider('calls')]
    public function testAnIdIsCheckedInASessionNobodyGuards(\Closure $ask): void
    {
        self::assertSame(AuthorizesSessions::UNKNOWN, $this->kind($ask($this->chat, str_repeat('0', 32))));
        self::assertNotContains($this->kind($ask($this->chat, null)), [AuthorizesSessions::REQUIRED, AuthorizesSessions::UNKNOWN]);
        self::assertFalse($this->chat->fixture->store->isGuarded($this->chat->id));
    }

    public function testAnIdIsGoodInItsOwnSessionOnly(): void
    {
        $elsewhere = $this->chat->call($this->chat->host->createSession(null, null))['id'];
        $foreign = $this->chat->call($this->chat->host->authorizeSession($elsewhere, GuardedSession::person('Jane'), GuardedSession::policy(['*'])));
        $this->chat->authorize('Jane', GuardedSession::policy());

        self::assertSame(AuthorizesSessions::UNKNOWN, $this->kind($this->chat->send('hello', $foreign)));
    }

    public function testTheSamePersonKeepsTheirIdAndAnotherAccountGetsItsOwn(): void
    {
        $jane = $this->chat->authorize('Jane', GuardedSession::policy());
        self::assertSame($jane, $this->chat->authorize('Jane', GuardedSession::policy(['Bash'])));
        self::assertNotSame($jane, $this->chat->authorize('John', GuardedSession::policy()));

        $other = $this->chat->authorize('Jane', GuardedSession::policy(), account: 'account-other');
        self::assertNotSame($jane, $other);
        self::assertSame(AuthorizesSessions::UNKNOWN, $this->kind($this->chat->send('hello', $jane)));
        self::assertIsArray($this->chat->send('hello', $other));
    }

    public function testTheGuardOutlivesTheHostAndNoPersonDoes(): void
    {
        $jane = $this->chat->authorize('Jane', GuardedSession::policy(['*']));
        $this->chat->forget();

        self::assertSame(AuthorizesSessions::REQUIRED, $this->kind($this->chat->send('hello', null, 'named')));
        self::assertSame(AuthorizesSessions::UNKNOWN, $this->kind($this->chat->send('hello', $jane)));
        self::assertIsArray($this->chat->send('hello', $this->chat->authorize('Jane', GuardedSession::policy(['*']))));
    }

    public function testWhatIsLeftOfAClosedSessionMayDoNothing(): void
    {
        $scope = $this->chat->session()->access()->scope($this->chat->authorize('Jane', GuardedSession::policy(['Read'])));
        $read = new ToolCall('Read', ['file_path' => 'a']);
        self::assertNull($scope?->refusal($read));

        $this->chat->forget();

        self::assertNotNull($scope->refusal($read));
    }

    public function testARenameKeepsTheGuardAndACopyHasIt(): void
    {
        $this->chat->authorize('Jane', GuardedSession::policy());
        $wire = $this->chat->fixture->client();
        $wire->call('session.rename', ['sessionId' => $this->chat->id, 'name' => 'another name']);
        $fork = $wire->call('session.fork', ['sessionId' => $this->chat->id])['id'];

        self::assertTrue($this->chat->fixture->store->isGuarded($this->chat->id));
        self::assertTrue($this->chat->fixture->store->isGuarded($fork));
    }

    public function testTheOwnersOwnClientsAreNobodyInAGuardedSession(): void
    {
        $wire = $this->chat->fixture->client();
        $refused = $wire->request(AuthorizationMethods::METHOD, ['sessionId' => $this->chat->id, 'principal' => GuardedSession::person('Jane')->toArray(), 'policy' => GuardedSession::policy()->toArray()]);
        self::assertSame('plugin_only', $refused['error']['data']['kind'] ?? null);

        $jane = $this->chat->authorize('Jane', GuardedSession::policy(['*']));
        foreach ([[], ['authorizationId' => $jane]] as $named) {
            $refused = $wire->request('session.send', ['sessionId' => $this->chat->id, 'text' => 'hello', ...$named]);
            self::assertSame(AuthorizesSessions::REQUIRED, $refused['error']['data']['kind'] ?? null);
        }
    }

    public function testAnotherPluginNeedsAnIdAsWell(): void
    {
        $this->chat->authorize('Jane', GuardedSession::policy(['*']));
        $second = InProcessHostServices::new($this->chat->fixture->dispatcher, \React\EventLoop\Loop::get());
        $this->chat->call($second->connect());

        self::assertSame(AuthorizesSessions::REQUIRED, $this->kind($this->chat->call($second->sendTurn($this->chat->id, 'hello', 'queue', null, [], [], 'named'))));
        $this->chat->call($second->disconnect());
    }

    public function testWhatRanForNobodyEndsWhenTheSessionBecomesGuarded(): void
    {
        $this->chat->hold();
        self::assertSame('started', $this->chat->send("WAIT\nCALL Bash {\"command\":\"touch late\"}", null)['admitted']);
        self::assertSame('queued', $this->chat->send('!touch queued', null, 'named')['admitted']);

        $this->chat->authorize('Jane', GuardedSession::policy(['*']));
        self::assertFalse($this->chat->session()->isBusy());
        self::assertSame([], $this->chat->session()->queued());
        self::assertSame(['removed'], array_column($this->chat->events(SessionEvent::TURN_DEQUEUED), 'reason'));
        $this->chat->reap();
        $this->chat->release();
        $this->chat->settle();
        $this->chat->reap();

        self::assertFalse($this->chat->has('late'));
        self::assertFalse($this->chat->has('queued'));
    }

    /** Whoever comes next finds the session guarded, so nothing of nobody's may be left in it by then. */
    public function testWhatRanForNobodyEndsAlsoWhenThePersonCannotBeTakenIn(): void
    {
        $this->chat->hold();
        $this->chat->send("WAIT\nCALL Bash {\"command\":\"touch late\"}", null);
        $this->chat->send('!touch queued', null, 'named');
        $session = $this->chat->session();

        self::assertInstanceOf(\RuntimeException::class, $this->withNoRoomForAFile(static fn (): ?string => $session->authorize(GuardedSession::person('Jane'), GuardedSession::policy(['*']))));
        self::assertTrue($session->access()->isGuarded());
        self::assertFalse($session->isBusy());
        self::assertSame([], $session->queued());
        $this->chat->reap();
        $this->chat->release();
        $this->chat->authorize('Jane', GuardedSession::policy(['*']));
        $this->chat->settle();
        $this->chat->reap();

        self::assertFalse($this->chat->has('late'));
        self::assertFalse($this->chat->has('queued'));
    }

    /** A person of whom nothing can be said any more has not kept what was said before. */
    public function testRightsThatCannotBeReplacedAreOver(): void
    {
        $session = $this->chat->session();
        $jane = $this->chat->authorize('Jane', GuardedSession::policy(['Read']));
        $kept = $session->access()->scope($jane);
        $read = new ToolCall('Read', ['file_path' => 'a']);
        self::assertNull($kept?->refusal($read));

        self::assertInstanceOf(\RuntimeException::class, $this->withNoRoomForAFile(static fn (): ?string => $session->authorize(GuardedSession::person('Jane'), GuardedSession::policy())));
        self::assertNotNull($kept?->refusal($read));
        self::assertNull($session->access()->person($jane));
    }

    /**
     * What $do does while this process may open no more files.
     *
     * @param \Closure(): mixed $do
     */
    private function withNoRoomForAFile(\Closure $do): mixed
    {
        if (!\function_exists('posix_setrlimit')) {
            self::markTestSkipped('needs posix_setrlimit()');
        }
        [$soft, $hard] = array_map(static fn (int|string $limit): int => \is_int($limit) ? $limit : \POSIX_RLIMIT_INFINITY, posix_getrlimit(\POSIX_RLIMIT_NOFILE) ?: self::fail('no limits'));
        $full = [];
        self::assertTrue(posix_setrlimit(\POSIX_RLIMIT_NOFILE, 256, $hard));
        try {
            while (($one = @fopen('/dev/null', 'r')) !== false) {
                $full[] = $one;
            }

            return $do();
        } catch (\Throwable $e) {
            return $e;
        } finally {
            foreach ($full as $one) {
                fclose($one);
            }
            posix_setrlimit(\POSIX_RLIMIT_NOFILE, $soft, $hard);
        }
    }

    /** A program that runs tools of its own cannot be held to anybody's. */
    public function testAModelWithToolsOfItsOwnAnswersNobody(): void
    {
        $this->chat->close();
        $this->chat = GuardedSession::open(static fn (): array => [], workspace: ['backend' => new CommandBackend(['touch', sys_get_temp_dir() . '/never'])]);
        $jane = $this->chat->authorize('Jane', GuardedSession::policy(['*'], commands: ['status']));

        $refused = $this->chat->send('hello', $jane);
        self::assertInstanceOf(RpcError::class, $refused);
        self::assertSame(Lang::t('host.access.backend'), $refused->getMessage());
        self::assertFalse($this->chat->session()->isBusy());
    }

    public function testASessionWhoseRowCannotBeReadIsNobodysToAct(): void
    {
        self::assertIsArray($this->chat->send('hello', null, 'named'));
        $this->chat->settle();
        $this->chat->forget();
        (new \PDO('sqlite:' . $this->chat->fixture->store->path()))
            ->prepare('UPDATE sessions SET metadata = ? WHERE id = ?')->execute(['{damaged', $this->chat->id]);

        self::assertSame(AuthorizesSessions::REQUIRED, $this->kind($this->chat->send('hello', null, 'named')));
        $refused = $this->chat->call($this->chat->host->authorizeSession($this->chat->id, GuardedSession::person('Jane'), GuardedSession::policy()));
        self::assertSame('session_not_guarded', $this->kind($refused));
    }

    /** That a store does not answer is no sign that the guard is there, or that it is not. */
    public function testNobodyIsAuthorizedWhileTheStoreDoesNotAnswer(): void
    {
        $id = $this->chat->id;
        $store = new \PDO('sqlite:' . $this->chat->fixture->store->path());
        $this->chat->forget();
        $session = $this->chat->session();
        (new \ReflectionProperty($session->access(), 'guarded'))->setValue($session->access(), null);
        $store->exec('ALTER TABLE sessions RENAME TO away');
        self::assertTrue($session->access()->isGuarded(), 'who asks what they may do is told to name a person');
        $authorized = $session->authorize(GuardedSession::person('Jane'), GuardedSession::policy(['*']));
        $store->exec('ALTER TABLE away RENAME TO sessions');

        self::assertNull($authorized);
        self::assertFalse($session->access()->isGuarded());
        self::assertFalse($this->chat->fixture->store->isGuarded($id));

        self::assertNotNull($session->authorize(GuardedSession::person('Jane'), GuardedSession::policy(['*'])));
        self::assertTrue($this->chat->fixture->store->isGuarded($id));
    }

    /** A session that is open keeps its guard even if somebody takes its row away. */
    public function testTheGuardIsKeptWithoutTheRow(): void
    {
        $this->chat->authorize('Jane', GuardedSession::policy());
        $this->chat->forget();
        self::assertTrue($this->chat->session()->access()->isGuarded());

        (new \PDO('sqlite:' . $this->chat->fixture->store->path()))->exec('UPDATE sessions SET metadata = NULL');

        self::assertTrue($this->chat->session()->access()->isGuarded());
    }

    public function testAShapeThatIsNotExactIsRefusedAndGuardsNothing(): void
    {
        $dispatch = fn (array $params): mixed => $this->chat->call((new \ReflectionMethod($this->chat->host, 'answer'))->invoke(
            $this->chat->host,
            fn (): mixed => (new \ReflectionMethod($this->chat->host, 'bySession'))->invoke($this->chat->host, AuthorizationMethods::METHOD, $this->chat->id, ['sessionId' => $this->chat->id, ...$params]),
        ));
        $principal = GuardedSession::person('Jane')->toArray();
        $policy = GuardedSession::policy()->toArray();

        self::assertInstanceOf(RpcError::class, $dispatch(['principal' => $principal]));
        self::assertInstanceOf(RpcError::class, $dispatch(['principal' => $principal, 'policy' => [...$policy, 'more' => true]]));
        self::assertInstanceOf(RpcError::class, $dispatch(['principal' => $principal, 'policy' => [...$policy, 'modeCeiling' => 'bypass-permissions']]));
        self::assertInstanceOf(RpcError::class, $dispatch(['principal' => [...$principal, 'id' => ''], 'policy' => $policy]));
        self::assertFalse($this->chat->fixture->store->isGuarded($this->chat->id));
        self::assertIsArray($dispatch(['principal' => $principal, 'policy' => $policy]));
    }

    private function kind(mixed $answer): ?string
    {
        return $answer instanceof RpcError ? $answer->kind : null;
    }
}
