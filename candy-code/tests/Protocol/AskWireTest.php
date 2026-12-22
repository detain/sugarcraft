<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Protocol\AskWire;
use SugarCraft\Code\Protocol\Schema\Definitions;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Protocol\Schema\Schema;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * What a client needs to draw a question's card reaches it the same way from
 * the live event, the server-scope one, `permission.pending` and a snapshot:
 * which run asked, which paths an `always` is given for, why there is no
 * `always`, and until when an answer counts.
 */
final class AskWireTest extends TestCase
{
    private ProtocolFixture $fixture;

    private WireClient $client;

    private string $sessionId = '';

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
        $this->client = $this->fixture->client();
        $this->sessionId = $this->fixture->session($this->client);
        $this->client->call('session.subscribe', ['sessionId' => $this->sessionId]);
        $this->client->call('session.send', ['sessionId' => $this->sessionId, 'text' => 'go']);
        $this->fixture->run();
    }

    protected function tearDown(): void
    {
        $this->fixture->tearDown();
    }

    public function testEverySurfaceCarriesTheSameQuestion(): void
    {
        $askedAt = \time() - 60;
        $scope = ['files' => ['/p/AGENTS.md'], 'dirs' => ['/p/.candy-code'], 'globs' => ['/p/.candy-code/agents']];
        $this->put(['origin' => ['agentId' => 'a7', 'agentName' => 'reviewer', 'parentCallId' => 'task-1'], 'policyScope' => $scope, 'askedAt' => $askedAt]);

        $rows = $this->surfaces();
        self::assertCount(5, $rows);
        foreach ($rows as $surface => $row) {
            self::assertSame('reviewer', $row['origin']['agentName'] ?? null, $surface);
            self::assertSame($scope, $row['policyScope'] ?? null, $surface);
            self::assertSame($askedAt, $row['askedAt'] ?? null, $surface);
            self::assertSame($askedAt + PendingAsk::EXPIRY_SECONDS, $row['expiresAt'] ?? null, $surface);
            self::assertArrayNotHasKey('alwaysAsks', $row, $surface);
            self::assertSame([], ProtocolSchema::errors(\array_diff_key($row, ['sessionId' => true]), Schema::ref(Definitions::PENDING_ASK)), $surface);
        }
    }

    public function testAQuestionWithoutAnAlwaysSaysWhy(): void
    {
        $this->put(['source' => 'hook:deploy', 'alwaysAsks' => 'asked by hook deploy']);

        foreach ($this->surfaces() as $surface => $row) {
            self::assertSame('asked by hook deploy', $row['alwaysAsks'] ?? null, $surface);
            self::assertNotContains('always', $row['options'], $surface);
            self::assertArrayNotHasKey('policyScope', $row, $surface);
            self::assertArrayNotHasKey('origin', $row, $surface);
        }
    }

    public function testAQuestionWithNoStampNamesNoExpiry(): void
    {
        $ask = new PendingAsk('0123456789abcdef', 'c', 'Bash', [], '', 'gate', 'default', ['once', 'reject'], [], static function (): void {
        });

        self::assertArrayNotHasKey('askedAt', AskWire::data($ask));
        self::assertArrayNotHasKey('expiresAt', AskWire::data($ask));
        self::assertSame([], AskWire::data($ask)['arguments']);
        self::assertEquals(new \stdClass(), AskWire::row($ask)['arguments'], 'an empty map is not encoded as a list');
    }

    /** A terminal attached to the server rebuilds the question it is sent, so it offers the same grant. */
    public function testAnAttachedTerminalReadsTheQuestionBack(): void
    {
        $this->put(['policyScope' => ['files' => ['/p/AGENTS.md'], 'dirs' => ['/p'], 'globs' => []]]);
        $row = $this->surfaces()['permission.requested'];

        $back = PendingAsk::fromFrame([...$row, 'suggestions' => $row['options']], static function (): void {
        });

        self::assertTrue($back?->isPolicyAsk());
        self::assertTrue($back->offers(PermissionReply::Always));
        self::assertFalse($back->hasExpired());
    }

    /** @param array<string, mixed> $over */
    private function put(array $over): void
    {
        $arguments = ['command' => 'sed -i s/a/b/ AGENTS.md'];
        $ask = PendingAsk::fromFrame([
            'askId' => PendingAsk::askId('call-1', 'Bash', $arguments),
            'toolCallId' => 'call-1',
            'tool' => 'Bash',
            'arguments' => $arguments,
            'reason' => 'may change a policy file',
            'source' => 'hook:protect-files',
            'mode' => 'default',
            'suggestions' => ['once', 'always', 'reject'],
            'alwaysScope' => [],
            'askedAt' => \time(),
            ...$over,
        ], static function (PermissionResolved $resolution): void {
        });
        self::assertNotNull($ask);
        $this->fixture->backend->emit(new PermissionAsked($ask));
        $this->fixture->run(0.08);
    }

    /** @return array<string, array<string, mixed>> the question as each surface sends it */
    private function surfaces(): array
    {
        $follower = $this->fixture->client('late');

        return [
            'permission.requested' => $this->client->events('permission.requested')[0]['data'],
            'permission.asked' => $this->client->events('permission.asked')[0]['data'],
            'permission.pending' => $this->client->call('permission.pending', ['sessionId' => $this->sessionId])['items'][0],
            'session.get' => $this->client->call('session.get', ['sessionId' => $this->sessionId])['pendingAsks'][0],
            'session.subscribe' => $follower->call('session.subscribe', ['sessionId' => $this->sessionId])['pendingAsks'][0],
        ];
    }
}
