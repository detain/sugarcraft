<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Channels\Support;

use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeTeamsApi;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Assert;
use React\EventLoop\Loop;
use SugarCraft\Code\Channels\ChannelsStore;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Support\OpenSslConfig;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * {@see ChatChain} behind Teams: signed activities go in through the webhook
 * route, and the bot answers to the loopback stand-in of the Teams API. Alice
 * is the approver, Bob is not.
 */
final class TeamsChain extends ChatChain
{
    public const ROOM = '19:room@thread.tacv2';

    public const DM = ['alice' => 'a:dm-alice', 'bob' => 'a:dm-bob'];

    private const APP = 'app-chain';

    private const TENANT = '00000000-0000-4000-8000-000000000a1d';

    private int $activities = 0;

    /** @var array<string, string> who → their object id, for those who do not have the made-up one */
    private array $objectIds = [];

    private function __construct(
        private readonly FakeTeamsApi $api,
        private readonly \OpenSSLAsymmetricKey $key,
        PermissionGate $gate,
        array $files,
    ) {
        parent::__construct('candy-msteams', $gate, $files);
    }

    /**
     * @param array<string, string> $files under the project root
     * @param array<string, mixed> $settings of `channels.msteams`, beside those the chain needs
     */
    public static function open(PermissionGate $gate, array $files = [], array $settings = []): self
    {
        require_once InstalledBundle::dir('candy-msteams') . '/tests/Fixture/FakeTeamsApi.php';
        $api = new FakeTeamsApi(Loop::get());
        $url = 'http://127.0.0.1:' . $api->listen();

        $key = openssl_pkey_new(OpenSslConfig::options(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]));
        Assert::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $public = openssl_pkey_get_details($key)['rsa'] ?? [];
        $configDir = Bootstrap::trustedConfigDirPath();
        if (!is_dir($configDir)) {
            mkdir($configDir, 0o700, true);
        }
        $keys = $configDir . '/keys.json';
        file_put_contents($keys, json_encode(['keys' => [[
            'kty' => 'RSA', 'use' => 'sig', 'kid' => 'kid-chain', 'n' => self::base64url($public['n']), 'e' => self::base64url($public['e']),
        ]]], JSON_THROW_ON_ERROR));
        ChannelsStore::new()->mutate(static fn (array $store): array => ['platforms' => ['msteams' => ['accounts' => ['default' => [
            'appId' => self::APP, 'appPassword' => 'chain-app-password', 'tenantId' => self::TENANT,
        ]]]]] + $store);
        file_put_contents($configDir . '/config.json', json_encode(['channels.msteams' => $settings + [
            'enabled' => true,
            'transport' => [
                'authBaseUrl' => $url,
                // A drive path is not a URL path: Windows spells file:///F:/...
                'jwksUrl' => 'file://' . (\DIRECTORY_SEPARATOR === '\\' ? '/' . HostFs::slashed($keys) : $keys),
                'insecureLoopbackProxy' => true,
            ],
            'access' => ['dmPolicy' => 'allowlist', 'allowFrom' => ['u-alice', 'u-bob'], 'botName' => 'candy'],
            'groups' => ['rows' => [self::ROOM => ['policy' => 'allowlist']]],
            'approvals' => ['approvers' => ['u-alice']],
        ]], JSON_THROW_ON_ERROR));

        return new self($api, $key, $gate, $files);
    }

    /**
     * Change `channels.msteams` as an operator does. It counts from the next {@see ChatChain::restart()}.
     *
     * @param array<string, mixed> $settings each in the place of the one there
     */
    public function configure(array $settings): void
    {
        $file = Bootstrap::trustedConfigDirPath() . '/config.json';
        $config = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $config['channels.msteams'] = $settings + $config['channels.msteams'];
        file_put_contents($file, json_encode($config, JSON_THROW_ON_ERROR));
    }

    /**
     * Make somebody a member of everywhere, with an object id and an address, as access
     * control looks them up. Without $email Teams is down whenever it is asked about them.
     */
    public function enroll(string $who, string $objectId, ?string $email): void
    {
        $this->objectIds[$who] = $objectId;
        $this->api->setMember('29:' . $who, $email === null ? ['error' => ['code' => 'Throttled']] : [
            'id' => '29:' . $who, 'objectId' => $objectId, 'name' => ucfirst($who), 'email' => $email,
            'userPrincipalName' => $email, 'tenantId' => self::TENANT, 'userRole' => 'user',
        ], $email === null ? 429 : 200, '0');
    }

    /** @param string|null $name the name Teams shows for $who */
    public function say(string $who, string $text, string $where = self::ROOM, ?string $name = null): void
    {
        $this->receive($who, $where, $name, ['type' => 'message'] + ($where !== self::ROOM ? ['text' => $text] : [
            'text' => '<at>candy</at> ' . $text,
            'entities' => [['type' => 'mention', 'text' => '<at>candy</at>', 'mentioned' => ['id' => '28:' . self::APP, 'user' => ['id' => '28:' . self::APP]]]],
        ]));
    }

    /** What $who writes in the room to the others, not to the bot. */
    public function chat(string $who, string $text): void
    {
        $this->receive($who, self::ROOM, null, ['type' => 'message', 'text' => $text]);
    }

    /**
     * Press the button of $card that answers $word.
     *
     * @param array<string, mixed> $card as {@see card()} returns it
     */
    public function click(string $who, array $card, string $word, string $where = self::ROOM, ?string $name = null): void
    {
        foreach ($card['actions'] as $action) {
            if ($action['data']['verdict'] === $word) {
                $this->receive($who, $where, $name, ['type' => 'invoke', 'name' => 'adaptiveCard/action', 'value' => $action['data']]);

                return;
            }
        }
        Assert::fail("The card has no button for \"{$word}\".");
    }

    /** @return list<array{text: string, format: string}> the texts of the bot in $where, oldest first */
    public function messages(string $where = self::ROOM): array
    {
        $messages = [];
        foreach ($this->sent($where) as $activity) {
            if (isset($activity['text'])) {
                $messages[] = ['text' => $activity['text'], 'format' => $activity['textFormat']];
            }
        }

        return $messages;
    }

    public function texts(string $where = self::ROOM): array
    {
        return array_column($this->messages($where), 'text');
    }

    public function hear(string $part, string $where = self::ROOM, int $skip = 0): string
    {
        return parent::hear($part, $where, $skip);
    }

    public function settle(string $where = self::ROOM): void
    {
        parent::settle($where);
    }

    /** @return list<array<string, mixed>> the cards in $where as they look now, oldest first */
    public function cards(string $where = self::ROOM): array
    {
        $cards = array_filter(array_map(static fn (array $activity): ?array => $activity['attachments'][0]['content'] ?? null, $this->sent($where)));

        return array_values($cards);
    }

    /** Wait for the $nth card in $where, from 1. */
    public function card(string $where = self::ROOM, int $nth = 1): array
    {
        return $this->until(fn (): ?array => $this->cards($where)[$nth - 1] ?? null, "card {$nth} in {$where}");
    }

    /** All a card shows, a line for each block. */
    public static function shown(array $card): string
    {
        return implode("\n", array_map(
            static fn (array $block): string => $block['text'] ?? implode('', array_column($block['inlines'], 'text')),
            $card['body'],
        ));
    }

    /** @return list<string> the words the buttons of $card answer */
    public static function offers(array $card): array
    {
        return array_map(static fn (array $action): string => $action['data']['verdict'], $card['actions'] ?? []);
    }

    public function close(): void
    {
        parent::close();
        $this->api->stop();
    }

    protected function report(): string
    {
        $calls = array_filter($this->api->calls, static fn (array $call): bool => !str_contains($call['body'], '"type":"typing"') && !str_contains($call['path'], '/token'));

        return implode("\n", [...array_map(static fn (array $call): string => $call['method'] . ' ' . urldecode($call['path']) . ' ' . $call['body'], $calls), ...$this->log()]);
    }

    /** @return array<string, array<string, mixed>> what is to be seen in $where now, by activity id */
    private function sent(string $where): array
    {
        $sent = [];
        $posts = 0;
        foreach ($this->api->calls as $call) {
            if (preg_match('~/v3/conversations/([^/]+)/activities(?:/(.+))?$~', $call['path'], $match) !== 1) {
                continue;
            }
            $activity = json_decode($call['body'], true, flags: JSON_THROW_ON_ERROR);
            if ($activity['type'] === 'typing') {
                continue;
            }
            // The stand-in numbers what it is posted; an edit names the number.
            $id = $call['method'] === 'POST' ? 'act_out_' . ++$posts : rawurldecode($match[2] ?? '');
            if (rawurldecode($match[1]) === $where) {
                $sent[$id] = $activity;
            }
        }

        return $sent;
    }

    /** @param array<string, mixed> $activity */
    private function receive(string $who, string $where, ?string $name, array $activity): void
    {
        $number = ++$this->activities;
        $request = new ServerRequest(
            'POST',
            '/channels/msteams/api/messages',
            ['Authorization' => 'Bearer ' . $this->token()],
            json_encode($activity + [
                'id' => 'act-in-' . $number,
                'channelId' => 'msteams',
                'serviceUrl' => 'http://127.0.0.1:' . $this->api->port,
                'from' => ['id' => '29:' . $who, 'aadObjectId' => $this->objectIds[$who] ?? 'u-' . $who, 'name' => $name ?? ucfirst($who)],
                'conversation' => ['id' => $where, 'conversationType' => $where === self::ROOM ? 'channel' : 'personal', 'tenantId' => self::TENANT],
            ], JSON_THROW_ON_ERROR),
            serverParams: ['REMOTE_ADDR' => '192.0.2.' . $number], // the door counts the requests of an address
        );
        $response = ($this->registry->httpRouter())($request);
        Assert::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    private function token(): string
    {
        $signed = self::base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'kid-chain'], JSON_THROW_ON_ERROR)) . '.'
            . self::base64url(json_encode(['aud' => self::APP, 'iss' => 'https://api.botframework.com', 'nbf' => time() - 5, 'exp' => time() + 600, 'serviceurl' => 'http://127.0.0.1:' . $this->api->port], JSON_THROW_ON_ERROR));
        Assert::assertTrue(openssl_sign($signed, $signature, $this->key, OPENSSL_ALGO_SHA256));

        return $signed . '.' . self::base64url($signature);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
