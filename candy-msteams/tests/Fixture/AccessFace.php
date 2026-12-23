<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Fixture;

use CandyCode\Bundles\MsTeams\Access\AccessDoor;
use CandyCode\Bundles\MsTeams\Access\MemberLookup;
use CandyCode\Bundles\MsTeams\Bridge\ConversationRouter;
use CandyCode\Bundles\MsTeams\Candy\ServeError;
use CandyCode\Bundles\MsTeams\MsTeams\MsTeamsAccount;
use CandyCode\Bundles\MsTeams\MsTeams\Rest;
use CandyCode\Bundles\MsTeams\MsTeams\TokenBroker;
use CandyCode\Bundles\MsTeams\Support\CredentialStore;
use CandyCode\Bundles\MsTeams\Support\Log;
use CandyCode\Bundles\MsTeams\Support\PairingCodes;
use CandyCode\Bundles\MsTeams\Support\SessionMap;
use CandyCode\Bundles\MsTeams\Support\TextSafety;
use CandyCode\Bundles\MsTeams\Tests\Support\FileCredentialWriter;
use CandyCode\Bundles\MsTeams\Tests\Support\Settle;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Http\Browser;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AccountPins;
use SugarCraft\Plugins\Authorization\AuthorizationConfig;
use SugarCraft\Plugins\Authorization\AuthorizationGate;
use SugarCraft\Plugins\Bridge\PeopleServeClient;

use function React\Promise\resolve;

/**
 * One Teams account with access control on, between a fake Teams and a host that writes down
 * what was done for whom. The people:
 *
 *  - Alice may do everything
 *  - Bob may read, and use `/queue`
 *  - Carol is known to Teams and to nobody else
 *  - Dave is somebody the directory cannot be asked about
 *
 * Time stands still unless a test moves {@see $now}.
 */
trait AccessFace
{
    protected const APP_ID = 'app-guid-1';

    protected const ROOM = '19:room@thread.tacv2';

    protected LoopInterface $loop;
    protected FakeTeamsApi $api;
    protected FakeGuardedHost $host;

    /** Holds the timer that looks after running turns, and nothing else. */
    protected ManualLoop $watch;

    protected ScriptedAuthorizer $directory;
    protected AuthorizationGate $gate;
    protected PeopleServeClient $people;
    protected AccessDoor $door;
    protected ConversationRouter $router;
    protected MsTeamsAccount $face;
    protected Rest $wire;
    protected TokenBroker $tokens;
    protected PairingCodes $pairing;
    protected SessionMap $map;
    protected string $tempDir;
    protected string $logged = '';
    protected float $now = 1000.0;

    /**
     * @param array<string, mixed> $cfg           the face's settings
     * @param array<string, mixed> $authorization more of the section
     * @param list<array<mixed>>    $graph         the replies of any thread, as Microsoft Graph lists them
     */
    protected function boot(array $cfg = [], array $authorization = [], array $graph = []): void
    {
        $this->loop = Loop::get();
        $this->tempDir = \sys_get_temp_dir() . '/access-face-' . \getmypid() . '-' . \bin2hex(\random_bytes(4));
        \mkdir($this->tempDir, 0o700, true);
        $this->api = new FakeTeamsApi($this->loop);
        $this->api->listen();
        foreach (['alice' => Members::ALICE, 'bob' => Members::BOB, 'carol' => Members::CAROL, 'dave' => Members::DAVE] as $first => $id) {
            $this->api->setMember(Members::teamsId($id), Members::answer($id, $first));
        }
        $this->host = new FakeGuardedHost();
        $this->directory = new ScriptedAuthorizer([
            Members::ALICE => ['role:admin'],
            Members::BOB => ['role:reader'],
            Members::DAVE => null,
        ]);
        $config = AuthorizationConfig::fromArray($authorization + [
            'enabled' => true,
            'authorizer' => ['type' => 'static', 'people' => []],
            'cacheSeconds' => 100,
            'profiles' => [
                'admin' => ['tools' => ['Read', 'Bash'], 'modeCeiling' => 'auto', 'commands' => ['new', 'model', 'queue', 'cost', 'pair'], 'approve' => 'any'],
                'reader' => ['tools' => ['Read'], 'commands' => ['queue'], 'approve' => 'own'],
            ],
            'assign' => [
                ['grant' => 'role:admin', 'profile' => 'admin'],
                ['grant' => 'role:reader', 'profile' => 'reader'],
            ],
        ]);
        $clock = fn (): float => $this->now;
        $log = new Log(function (string $line): void {
            $this->logged .= $line . "\n";
        });
        $this->gate = new AuthorizationGate($config, $this->directory, AccountPins::open($this->tempDir . '/pins/account-pins.db'), $this->loop, $clock);
        $this->watch = new ManualLoop();
        $this->people = new PeopleServeClient($this->host, $this->gate, $log, $this->watch, $config->cacheSeconds, ServeError::fromHost(...));
        $safety = new TextSafety();
        $this->tokens = $tokens = new TokenBroker(['appId' => self::APP_ID, 'appPassword' => 'p', 'tenantId' => Members::TENANT], $log, $this->serviceUrl());
        $this->wire = $rest = new Rest($tokens, $log, true, $this->loop, $safety, $graph === [] ? null : $this->browser($graph), $tokens);
        $this->map = new SessionMap($this->tempDir . '/sessions.db');
        $this->router = new ConversationRouter($this->people, $this->map, $log, $safety, $this->loop, []);
        $this->door = new AccessDoor(
            $this->gate,
            $this->people,
            new MemberLookup($rest, Members::TENANT, $config->cacheSeconds, $this->loop, $clock),
            $config->replyWhenRefused,
            $log,
            $clock,
        );
        $this->pairing = new PairingCodes(new CredentialStore($this->tempDir . '/channels.json', new FileCredentialWriter($this->tempDir . '/channels.json')), $safety);
        $this->face = new MsTeamsAccount('default', self::APP_ID, $rest, $this->router, $cfg + [
            'dmPolicy' => MsTeamsAccount::DM_DIRECTORY,
            'groups' => [self::ROOM => []],
            'typing' => false,
        ], $log, $this->pairing, $safety, $this->loop, Members::TENANT, $clock, $this->door);
        $this->router->addChannel($this->face, 'default');
        // As the channel wires it.
        $this->router->setPairHandler(function (string $key, array $ref, array $args): void {
            $this->face->pairCommand($ref, $args, (string) ($ref['__actor']['userId'] ?? ''), \str_contains($key, ':dm:'));
        });
    }

    /**
     * Answers every read from Microsoft Graph with $replies, and sends the rest out as usual.
     *
     * @param list<array<mixed>> $replies
     */
    private function browser(array $replies): Browser
    {
        return new class ($replies, $this->loop) extends Browser {
            /** @param list<array<mixed>> $replies */
            public function __construct(private readonly array $replies, LoopInterface $loop)
            {
                parent::__construct(null, $loop);
            }

            public function request($method, $url, array $headers = [], $body = ''): PromiseInterface
            {
                return \str_starts_with($url, 'https://graph.microsoft.com/')
                    ? resolve(new Response(200, [], (string) \json_encode(['value' => $this->replies])))
                    : parent::request($method, $url, $headers, $body);
            }
        };
    }

    protected function shutDown(): void
    {
        $this->door->close();
        $this->people->close();
        $this->gate->close();
        $this->face->cancelAllTimers();
        $this->api->stop();
        foreach ([...(\glob($this->tempDir . '/pins/*') ?: []), ...(\glob($this->tempDir . '/*.*') ?: [])] as $file) {
            @\unlink($file);
        }
        @\rmdir($this->tempDir . '/pins');
        @\rmdir($this->tempDir);
    }

    protected function serviceUrl(): string
    {
        return 'http://127.0.0.1:' . $this->api->port;
    }

    /**
     * A direct message.
     *
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    protected function dm(string $who, string $text, array $changes = []): array
    {
        return Members::activity($who, $this->serviceUrl(), $changes + ['text' => $text]);
    }

    /**
     * A message in the room, which mentions the bot unless told otherwise.
     *
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    protected function room(string $who, string $text, bool $mentions = true, array $changes = []): array
    {
        return Members::activity($who, $this->serviceUrl(), $changes + [
            'conversation' => ['id' => self::ROOM, 'conversationType' => 'channel', 'tenantId' => Members::TENANT],
            'channelData' => ['team' => ['id' => '19:team@thread.tacv2'], 'channel' => ['id' => self::ROOM]],
            'text' => $mentions ? "<at>bot</at> {$text}" : $text,
            'entities' => $mentions ? [['type' => 'mention', 'mentioned' => ['user' => ['id' => '28:' . self::APP_ID]]]] : [],
        ]);
    }

    /** Hands activities over and waits until nothing about them is under way any more. */
    protected function take(array ...$activities): void
    {
        foreach ($activities as $activity) {
            $this->face->handleActivity($activity);
        }
        $this->rest();
    }

    /**
     * Runs the loop until nothing is on its way to Teams or back, but for the lookups a test
     * holds. The directory and the host answer at once, so then everything is done: what has
     * not happened by now does not happen, however slow the machine is.
     */
    protected function rest(): void
    {
        $inFlight = new \ReflectionProperty($this->wire, 'inFlight');
        $token = new \ReflectionProperty($this->tokens, 'pending');
        self::assertTrue(Settle::await(
            $this->loop,
            20_000,
            fn (): bool => $inFlight->getValue($this->wire) === $this->api->heldMembers() && $token->getValue($this->tokens) === null,
        ), 'something is on its way for too long');
    }

    /** @return list<string> what was done for somebody, without the authorizations and the fences around their words */
    protected function done(): array
    {
        return \array_values(\array_filter(
            (array) \preg_replace('/<[^>]*untrusted[^>]*>\s*|\s*<\/[^>]*>/', '', $this->host->calls),
            static fn (string $call): bool => !\str_starts_with($call, 'authorize'),
        ));
    }

    /** @return list<string> what the bot wrote into chats */
    protected function said(): array
    {
        $texts = [];
        foreach ($this->api->calls as $call) {
            if ($call['method'] === 'POST' && \str_ends_with($call['path'], '/activities')) {
                $body = (array) \json_decode($call['body'], true);
                $texts[] = (string) ($body['text'] ?? 'card');
            }
        }

        return $texts;
    }

    protected function memberLookups(): int
    {
        return \count(\array_filter($this->api->calls, static fn (array $call): bool => \str_contains($call['path'], '/members/')));
    }
}
