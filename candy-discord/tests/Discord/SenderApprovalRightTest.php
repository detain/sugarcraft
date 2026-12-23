<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Discord;

use CandyCode\Bundles\Discord\Bridge\ConversationRouter;
use CandyCode\Bundles\Discord\Discord\DiscordAccount;
use CandyCode\Bundles\Discord\Discord\Gateway;
use CandyCode\Bundles\Discord\Discord\Rest;
use CandyCode\Bundles\Discord\Support\CredentialStore;
use CandyCode\Bundles\Discord\Support\Log;
use CandyCode\Bundles\Discord\Support\PairingCodes;
use CandyCode\Bundles\Discord\Support\SessionMap;
use CandyCode\Bundles\Discord\Support\TextSafety;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeDiscordApi;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeServe;
use CandyCode\Bundles\Discord\Tests\Support\FileCredentialWriter;
use CandyCode\Bundles\Discord\Tests\Support\Settle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;

/**
 * The Discord face tells the router who wrote a message or used a slash command, so the host
 * hears whether that person may answer approvals.
 */
final class SenderApprovalRightTest extends TestCase
{
    private LoopInterface $loop;

    private FakeDiscordApi $api;

    private FakeServe $serve;

    private DiscordAccount $face;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->loop = Loop::get();
        $this->tempDir = \sys_get_temp_dir() . '/sender-right-' . \getmypid() . '-' . \uniqid('', true);
        \mkdir($this->tempDir, 0o700, true);
        $this->api = new FakeDiscordApi($this->loop);
        $this->api->listen();
    }

    protected function tearDown(): void
    {
        $this->face->cancelAllTimers();
        $this->api->stop();
        foreach (\glob($this->tempDir . '/*') ?: [] as $file) {
            @\unlink($file);
        }
        @\rmdir($this->tempDir);
    }

    /** @return iterable<string, array{array<string,mixed>, string, string}> */
    public static function senders(): iterable
    {
        yield 'an approver' => [['approvers' => ['u1']], 'u1', 'named'];
        yield 'somebody else' => [['approvers' => ['u1']], 'u2', 'none'];
        yield 'anybody while approvals are open' => [['open' => true], 'u2', 'open'];
        // Nobody can answer an approval in this posture, so nobody has a right to pass on.
        yield 'anybody while nobody is named' => [[], 'u2', 'none'];
    }

    /** @param array<string,mixed> $approvals */
    #[DataProvider('senders')]
    public function testTheHostHearsTheRightOfTheSender(array $approvals, string $user, string $right): void
    {
        $this->build($approvals);
        $this->message($user, 'hello');
        $this->sends(1);
        $this->message($user, '/model fast');
        $this->slash($user, 'model', ['slow']);

        self::assertSame([$right], \array_column($this->serve->sends, 'approval'));
        self::assertSame([$right, $right], \array_column($this->serve->execs, 'approval'), 'typed and as a slash command');
    }

    /** An attachment takes another way to the router, also when all of it was skipped. */
    public function testAMessageWithAnAttachmentCarriesTheRightOfItsSender(): void
    {
        $this->build(['approvers' => ['u1']]);
        $this->message('u1', 'look', [['filename' => 'data.zip', 'content_type' => 'application/zip', 'size' => 10, 'url' => 'https://cdn.discordapp.com/data.zip']]);
        $this->sends(1);

        Settle::await($this->loop, 2000, fn (): bool => $this->api->lastCallFor('/messages') !== null);
        self::assertStringContainsString('data\\.zip', (string) ($this->api->lastCallFor('/messages')['body']['content'] ?? ''), 'the attachment path was taken');
        self::assertSame(['named'], \array_column($this->serve->sends, 'approval'));
    }

    /** The message may be an old or a forged one, so the line goes to the channel it was pressed in. */
    public function testAPersonOutsideTheRosterIsToldWhereTheyPressedTheButton(): void
    {
        $this->build(['approvers' => ['u1']]);
        (new \ReflectionMethod(DiscordAccount::class, 'onInteraction'))->invoke($this->face, [
            'id' => 'i-1',
            'token' => 'tk-1',
            'type' => 3,
            'channel_id' => 'c7',
            'user' => ['id' => 'u2', 'username' => 'U'],
            'data' => ['custom_id' => 'ap:ask_9:once:cafebabe01'],
        ]);
        Settle::await($this->loop, 2000, fn (): bool => $this->api->lastCallFor('/channels/c7/messages') !== null);

        self::assertSame(0, $this->serve->respondSeen);
        self::assertStringContainsString('not yours to answer', (string) ($this->api->lastCallFor('/channels/c7/messages')['body']['content'] ?? ''));
    }

    /** @param array<string,mixed> $approvals */
    private function build(array $approvals): void
    {
        $store = new CredentialStore($this->tempDir . '/channels.json', new FileCredentialWriter($this->tempDir . '/channels.json'));
        $store->writeDiscordPairing('default', [], ['u1', 'u2']);
        $server = new \ReflectionProperty(FakeDiscordApi::class, 'server');
        $parts = \parse_url((string) $server->getValue($this->api)?->getAddress());
        $this->serve = new FakeServe($this->loop);
        $router = new ConversationRouter(
            $this->serve->client(),
            new SessionMap($this->tempDir . '/sessions.db'),
            Log::silent(),
            new TextSafety(),
            $this->loop,
            ['approvals' => $approvals],
        );
        $this->face = new DiscordAccount(
            'default',
            new Rest('tok', Log::silent(), 'http://127.0.0.1:' . (int) ($parts['port'] ?? 0)),
            new Gateway('tok', Log::silent(), $this->loop, 'ws://127.0.0.1:1/never'),
            $router,
            ['dmPolicy' => 'pairing'],
            Log::silent(),
            new PairingCodes($store, new TextSafety()),
            new TextSafety(),
            $this->loop,
        );
        $router->addChannel($this->face, 'default');
        (new \ReflectionProperty(DiscordAccount::class, 'ownUserId'))->setValue($this->face, 'bot-9');
    }

    /** @param list<array<string,mixed>> $attachments */
    private function message(string $userId, string $content, array $attachments = []): void
    {
        (new \ReflectionMethod(DiscordAccount::class, 'onMessage'))->invoke($this->face, [
            'id' => 'm-' . \md5($userId . $content),
            'channel_id' => 'c1',
            'author' => ['id' => $userId],
            'content' => $content,
            'mentions' => [],
            'attachments' => $attachments,
        ]);
    }

    /** @param list<string> $args */
    private function slash(string $userId, string $name, array $args): void
    {
        (new \ReflectionMethod(DiscordAccount::class, 'onInteraction'))->invoke($this->face, [
            'id' => 'i-1',
            'token' => 'tk-1',
            'type' => 2,
            'channel_id' => 'c1',
            'user' => ['id' => $userId, 'username' => 'U'],
            'data' => ['name' => $name, 'options' => \array_map(static fn (string $value): array => ['value' => $value], $args)],
        ]);
    }

    private function sends(int $count): void
    {
        Settle::await($this->loop, 2000, fn (): bool => $this->serve->sendSeen >= $count);
        self::assertSame($count, $this->serve->sendSeen);
    }
}
