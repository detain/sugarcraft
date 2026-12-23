<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Channels\Support;

use CandyCode\Bundles\Discord\Tests\Fixture\FakeDiscordApi;
use CandyCode\Bundles\Discord\Tests\Fixture\FakeGateway;
use PHPUnit\Framework\Assert;
use React\EventLoop\Loop;
use SugarCraft\Code\Channels\ChannelsStore;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Permissions\PermissionGate;

/**
 * {@see ChatChain} behind Discord: messages and button presses come through
 * the loopback stand-in of the gateway, and the bot answers to the one of the
 * REST API. Alice is the approver, Bob is not.
 */
final class DiscordChain extends ChatChain
{
    public const CHANNEL = 'room-1';

    private int $events = 1;

    private function __construct(
        private readonly FakeDiscordApi $api,
        private readonly FakeGateway $gateway,
        PermissionGate $gate,
    ) {
        parent::__construct('candy-discord', $gate, []);
        $this->until(fn (): bool => $this->gateway->identifyCount > 0, 'the bot to sign in');
    }

    public static function open(PermissionGate $gate): self
    {
        foreach (['FakeDiscordApi', 'FakeGateway'] as $fixture) {
            require_once InstalledBundle::dir('candy-discord') . "/tests/Fixture/{$fixture}.php";
        }
        $api = new FakeDiscordApi(Loop::get());
        $gateway = new FakeGateway(Loop::get());
        $url = 'http://127.0.0.1:' . $api->listen();
        $gateway->listen();

        $configDir = Bootstrap::trustedConfigDirPath();
        if (!is_dir($configDir)) {
            mkdir($configDir, 0o700, true);
        }
        ChannelsStore::new()->mutate(static fn (array $store): array => ['platforms' => ['discord' => ['accounts' => ['default' => [
            'token' => 'chain-bot-token',
        ]]]]] + $store);
        file_put_contents($configDir . '/config.json', json_encode(['channels.discord' => [
            'enabled' => true,
            'transport' => ['apiBaseUrl' => $url, 'gatewayUrl' => $gateway->wsUrl(), 'insecureLoopbackProxy' => true],
            'guilds' => ['rows' => ['guild-1' => new \stdClass()]],
            'approvals' => ['approvers' => ['u-alice']],
        ]], JSON_THROW_ON_ERROR));

        return new self($api, $gateway, $gate);
    }

    public function say(string $who, string $text, string $where = self::CHANNEL): void
    {
        $this->push('MESSAGE_CREATE', $where, [
            'content' => $text,
            'author' => self::person($who),
            'mentions' => [['id' => 'app-9']],
        ]);
    }

    /** Press the button that carries $id. */
    public function click(string $who, string $id, string $where = self::CHANNEL): void
    {
        $this->push('INTERACTION_CREATE', $where, [
            'type' => 3,
            'token' => 'interaction-token',
            'application_id' => 'app-9',
            'member' => ['user' => self::person($who)],
            'data' => ['custom_id' => $id, 'component_type' => 2],
        ]);
    }

    public function texts(string $where = self::CHANNEL): array
    {
        return array_values(array_filter(array_map(static fn (array $body): string => $body['content'] ?? '', $this->sent($where))));
    }

    /** The id of the button that answers $word, once there is an approval to press it on. */
    public function button(string $word, string $where = self::CHANNEL): string
    {
        return $this->until(function () use ($word, $where): ?string {
            $ids = [];
            $sent = $this->sent($where);
            array_walk_recursive($sent, static function (mixed $value, string|int $name) use (&$ids): void {
                if ($name === 'custom_id') {
                    $ids[] = $value;
                }
            });
            foreach ($ids as $id) {
                if (str_contains($id, ':' . $word . ':')) {
                    return $id;
                }
            }

            return null;
        }, "a button for \"{$word}\"");
    }

    /** Everything of the approvals as they were sent. */
    public function approvals(string $where = self::CHANNEL): string
    {
        $shown = array_filter($this->sent($where), static fn (array $body): bool => isset($body['components']));

        return json_encode(array_values($shown), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** What the first answered approval was changed into. */
    public function outcome(): string
    {
        return $this->until(function (): ?string {
            foreach ($this->api->calls as $call) {
                if ($call['method'] === 'PATCH') {
                    return stripslashes(json_encode($call['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                }
            }

            return null;
        }, 'an answered approval');
    }

    public function close(): void
    {
        parent::close();
        $this->gateway->stop();
        $this->api->stop();
    }

    protected function report(): string
    {
        return implode("\n", [...array_map(static fn (array $call): string => json_encode($call, JSON_UNESCAPED_SLASHES) ?: '', $this->api->calls), ...$this->log()]);
    }

    /** @return list<array<string, mixed>> */
    private function sent(string $where): array
    {
        $calls = array_filter($this->api->calls, static fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['path'], "/channels/{$where}/messages"));

        return array_values(array_column($calls, 'body'));
    }

    /** @param array<string, mixed> $event */
    private function push(string $type, string $where, array $event): void
    {
        $number = ++$this->events;
        $this->gateway->pushRaw(json_encode(['op' => 0, 't' => $type, 's' => $number, 'd' => $event + [
            'id' => 'event-' . $number, 'channel_id' => $where, 'guild_id' => 'guild-1',
        ]], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private static function person(string $who): array
    {
        return ['id' => 'u-' . $who, 'username' => $who, 'global_name' => ucfirst($who)];
    }
}
