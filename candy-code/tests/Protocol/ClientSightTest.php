<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Config\Trust\TrustTarget;
use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\EventEnvelope;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Protocol\Schema\Definitions;
use SugarCraft\Code\Protocol\Schema\EventSchemas;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Protocol\Schema\Schema;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\TrustAsks;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\McpLaunchEnabledTrait;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * What a client without the right to approve, and a viewer token, are not
 * sent: what a question holds, the note of its answer, and the directories of
 * the server. The answers and events are the real ones of a real server.
 */
final class ClientSightTest extends TestCase
{
    use HomeSandboxTrait;
    use McpLaunchEnabledTrait;

    private const SECRET = 'sk-test-0123456789';

    private ProtocolFixture $fixture;

    private WireClient $owner;

    private WireClient $viewer;

    private string $sessionId = '';

    private string $root = '';

    private string $home = '';

    protected function setUp(): void
    {
        TrustAsks::resetForTesting();
        $this->armMcpLaunchEnabled();
        $this->home = \sys_get_temp_dir() . '/client-sight-' . \bin2hex(\random_bytes(6));
        $this->useHomeSandbox($this->home);
        \mkdir($this->home . '/.candy-code', 0o700, true);
        $this->fixture = ProtocolFixture::new();
        $this->root = (string) \realpath($this->fixture->root);
        $this->owner = $this->fixture->client('owner');
        $this->sessionId = $this->fixture->session($this->owner);
        $this->owner->call('session.subscribe', ['sessionId' => $this->sessionId]);
        $this->viewer = WireClient::open($this->fixture->dispatcher, 'viewer', 'viewer', ['read'], 'tok-v');
        $this->viewer->hello();
        $this->viewer->call('session.subscribe', ['sessionId' => $this->sessionId]);
        $this->owner->call('session.send', ['sessionId' => $this->sessionId, 'text' => 'go']);
        $this->fixture->run();
    }

    protected function tearDown(): void
    {
        TrustAsks::resetForTesting();
        $this->restoreMcpLaunchEnabled();
        $this->fixture->tearDown();
        $this->restoreHomeSandbox();
        ProtocolFixture::removeTree($this->home);
    }

    public function testAViewerIsToldThatAQuestionIsOpenAndNothingItHolds(): void
    {
        $ask = $this->ask();

        self::assertSame(self::SECRET, $this->owner->events('permission.requested')[0]['data']['arguments']['key'], 'who may answer reads all of it');
        $late = WireClient::open($this->fixture->dispatcher, 'late', 'viewer', ['read'], 'tok-late');
        $late->hello();
        $resumed = WireClient::open($this->fixture->dispatcher, 'back', 'viewer', ['read'], 'tok-back');
        $hello = $resumed->hello(['resume' => [$this->sessionId => 0]]);
        $subscribed = $late->call('session.subscribe', ['sessionId' => $this->sessionId]);
        $this->fixture->run(0.05);

        $rows = [
            'permission.requested' => $this->viewer->events('permission.requested')[0]['data'],
            'permission.asked' => $this->viewer->events('permission.asked')[0]['data'],
            'permission.pending' => $this->viewer->call('permission.pending', ['sessionId' => $this->sessionId])['items'][0],
            'session.get' => $this->viewer->call('session.get', ['sessionId' => $this->sessionId])['pendingAsks'][0],
            'session.subscribe' => $subscribed['pendingAsks'][0],
            'its snapshot' => $subscribed['snapshot']['pendingAsks'][0],
            'server.hello' => $hello['resumed'][$this->sessionId]['pendingAsks'][0],
            'the replay' => $resumed->events('permission.requested')[0]['data'],
        ];
        foreach ($rows as $surface => $row) {
            self::assertSame($ask->askId, $row['askId'], $surface);
            self::assertSame('Bash', $row['tool'], $surface);
            self::assertTrue($row['withheld'], $surface);
            self::assertSame([], $row['options'], $surface);
            self::assertSame([], $row['arguments'], $surface);
            self::assertSame([], \array_diff(\array_keys($row), ['sessionId', 'askId', 'toolCallId', 'tool', 'arguments', 'options', 'askedAt', 'expiresAt', 'withheld']), $surface);
            self::assertSame([], ProtocolSchema::errors(['arguments' => new \stdClass()] + \array_diff_key($row, ['sessionId' => true]), Schema::ref(Definitions::PENDING_ASK)), $surface);
        }
        foreach ([$this->viewer, $late, $resumed] as $client) {
            self::assertStringNotContainsString(self::SECRET, (string) \json_encode($client->received()));
        }
    }

    public function testAViewerCannotAnswerAndIsNotToldTheNoteOfWhoDid(): void
    {
        $ask = $this->ask();
        $refused = $this->viewer->request('permission.respond', ['sessionId' => $this->sessionId, 'askId' => $ask->askId, 'reply' => 'once']);
        self::assertSame(ErrorCode::Forbidden->value, $refused['error']['code']);
        self::assertSame(ErrorCode::Forbidden->value, $this->viewer->request('context.trust', ['sessionId' => $this->sessionId, 'askId' => 'trust-0', 'decision' => 'grant'])['error']['code']);
        self::assertFalse($ask->isSettled());

        $this->owner->call('permission.respond', ['sessionId' => $this->sessionId, 'askId' => $ask->askId, 'reply' => 'reject', 'note' => 'use the vault']);
        $this->fixture->run(0.08);

        self::assertSame('use the vault', $this->owner->events('permission.resolved')[0]['data']['note']);
        self::assertSame('reject', $this->viewer->events('permission.resolved')[0]['data']['reply']);
        self::assertStringNotContainsString('use the vault', (string) \json_encode($this->viewer->received()));
    }

    /** `resume` names sessions by the keys of a map: a pinned client gets no other than its own there either. */
    public function testAPinnedViewerResumesItsOwnSessionOnly(): void
    {
        $other = $this->fixture->session($this->owner);
        $this->owner->call('session.subscribe', ['sessionId' => $other]);
        $this->owner->call('session.send', ['sessionId' => $other, 'text' => 'told before']);
        $this->fixture->run();
        $denied = ['error' => 'viewer_session_denied'];

        $all = WireClient::open($this->fixture->dispatcher, 'all', 'viewer', ['read'], 'tok-all');
        self::assertArrayHasKey('throughSeq', $all->hello(['resume' => [$other => 0]])['resumed'][$other], 'a viewer of every session does');

        foreach ([0, 1, \PHP_INT_MAX] as $n => $after) {
            $pinned = WireClient::open($this->fixture->dispatcher, "pinned-{$n}", 'viewer', ['read'], 'tok-p', [$this->sessionId]);
            $resumed = $pinned->hello(['resume' => [$other => $after, $this->sessionId => 0, 'sess_never_was' => $after], 'snapshotLimit' => 5])['resumed'];

            self::assertSame($denied, $resumed[$other]);
            self::assertSame($denied, $resumed['sess_never_was'], 'and is not told which others there are');
            self::assertArrayHasKey('throughSeq', $resumed[$this->sessionId]);
            $this->fixture->run(0.05);
            self::assertNotSame([], $pinned->events('message.created'), 'its own arrives');
            $this->owner->call('session.send', ['sessionId' => $other, 'text' => 'told later']);
            $this->fixture->run(0.05);
            self::assertDoesNotMatchRegularExpression('/told (before|later)/', (string) \json_encode($pinned->received()));
        }
    }

    /** The scope decides, whatever door the client came through. */
    public function testAClientWithoutTheApproveScopeReadsNoQuestionEither(): void
    {
        $reader = WireClient::open($this->fixture->dispatcher, 'reader', 'bearer', [Scope::Read->value, Scope::Write->value], 'tok-r');
        $reader->hello();
        $this->ask();
        $this->fixture->run(0.05);

        self::assertTrue($reader->events('permission.asked')[0]['data']['withheld']);
        self::assertSame($this->root, $reader->call('server.info')['root'], 'it is no viewer token, so directories are its to read');
    }

    /** No answer and no event names the project's directory, nor the home, to a viewer. */
    public function testNoReadMethodTellsAViewerADirectory(): void
    {
        \file_put_contents($this->root . '/.mcp.json', '{"mcpServers":{"probe":{"command":"probe"}}}');
        \file_put_contents($this->root . '/a.txt', 'x');
        $this->ask();

        $told = [];
        foreach (Dispatcher::methods()->all() as $spec) {
            if ($spec->scope !== Scope::Read) {
                continue;
            }
            $answer = (string) \json_encode($this->viewer->request($spec->name, $spec->name === 'fs.search' ? ['query' => 'a'] : ['sessionId' => $this->sessionId]), \JSON_UNESCAPED_SLASHES);
            foreach ([$this->root, $this->fixture->root, $this->home] as $directory) {
                if (\str_contains($answer, $directory)) {
                    $told[$spec->name] = \substr($answer, \max(0, (int) \strpos($answer, $directory) - 80), 200);
                }
            }
        }
        self::assertSame([], $told);

        $this->owner->call('context.sources', ['sessionId' => $this->sessionId]);
        $this->fixture->run(0.05);
        $heard = (string) \json_encode($this->viewer->received(), \JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString($this->root, $heard);

        self::assertStringContainsString('"trusts":[{', $heard, 'the project asked to be trusted');
        $new = WireClient::open($this->fixture->dispatcher, 'new', 'viewer', ['read'], 'tok-new');
        $hello = $new->hello();
        self::assertNull($hello['server']['root']);
        self::assertSame($this->fixture->context->config()->askTimeoutSeconds, (float) $hello['limits']['askTimeoutSeconds']);
        self::assertSame($this->root, $this->owner->call('fs.search', ['query' => 'a'])['root'], 'the owner is told');
        self::assertArrayNotHasKey('root', $this->viewer->call('fs.search', ['query' => 'a']));
    }

    public function testATrustPromptNamesTheProjectToTheOwnerAlone(): void
    {
        TrustAsks::discover($this->root, TrustTarget::Mcp, function (array $record): void {
            $this->fixture->context->broadcast(EventEnvelope::server(EventType::PERMISSION_ASKED, ['sessionId' => $this->sessionId, ...$record]));
        });
        $this->fixture->run(0.05);

        $owner = $this->owner->events('permission.asked')[0]['data'];
        $viewer = $this->viewer->events('permission.asked')[0]['data'];
        self::assertSame($this->root, $owner['root']);
        self::assertStringContainsString($this->root, $owner['reason']);
        self::assertSame('.', $viewer['root']);
        self::assertStringNotContainsString($this->root, $viewer['reason']);
        self::assertSame($owner['askId'], $viewer['askId']);
        self::assertSame([], ProtocolSchema::errors($viewer, EventSchemas::data(EventType::PERMISSION_ASKED) ?? self::fail('no schema')));
    }

    public function testADirectoryIsCutOnlyWhereItsWholeNameStands(): void
    {
        self::assertSame('a.txt', ClientSight::relative('/srv/app', '/srv/app/a.txt'));
        self::assertSame('.', ClientSight::relative('/srv/app', '/srv/app'));
        self::assertSame('trust .?', ClientSight::relative('/srv/app', 'trust /srv/app?'));
        self::assertSame('in .. Then', ClientSight::relative('/srv/app', 'in /srv/app. Then'));
        self::assertSame('/srv/app-old/a', ClientSight::relative('/srv/app', '/srv/app-old/a'));
        self::assertSame('/srv/app.bak', ClientSight::relative('/srv/app', '/srv/app.bak'));
        self::assertSame('/mnt/srv/app/a', ClientSight::relative('/srv/app', '/mnt/srv/app/a'));
        self::assertSame(['a' => ['b' => 'c']], ClientSight::relative('/p', ['a' => ['b' => '/p/c']]));
        self::assertEquals((object) ['a' => ['c', 1, null]], ClientSight::relative('/p', (object) ['a' => ['/p/c', 1, null]]));
        self::assertSame('/etc/x', ClientSight::relative('/', '/etc/x'));
    }

    private function ask(): PendingAsk
    {
        $ask = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'login', 'key' => self::SECRET]);
        $this->fixture->run(0.08);

        return $ask;
    }
}
