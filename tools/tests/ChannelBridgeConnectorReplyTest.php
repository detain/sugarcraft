<?php

declare(strict_types=1);

/**
 * tooling-STEP-08 witness for ConnectorApi::replyBody(): the reply payload
 * must carry the bot account's id out of the referenceOf-shaped array, never
 * the literal 'Array' the old ?? precedence produced. The bridge source file
 * is required directly — its src/autoload.php expects a candy-code vendor
 * this harness runs without, and replyBody is a pure array builder needing
 * no connector round-trip or event loop.
 */

namespace SugarCraft\Tools\Tests;

use ChannelBridge\Teams\ConnectorApi;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../scripts/channel-bridge/src/Teams/ConnectorApi.php';

final class ChannelBridgeConnectorReplyTest extends TestCase
{
    /**
     * @param array<string,mixed> $reference
     * @param array<string,mixed> $activity
     *
     * @return array<string,mixed>
     */
    private static function buildBody(array $reference, array $activity): array
    {
        $method = new \ReflectionMethod(ConnectorApi::class, 'replyBody');

        /** @var array<string,mixed> $body */
        $body = $method->invoke(null, $reference, $activity);

        return $body;
    }

    public function testReplyBodyCarriesTheBotAccountIdFromTheReferenceArray(): void
    {
        $reference = [
            'serviceUrl' => 'https://smb.example.invalid',
            'conversation' => ['id' => 'conv-1'],
            'user' => ['id' => 'u-1', 'name' => 'User One'],
            'bot' => ['id' => '28:0:bot-app-1', 'name' => 'Approval Bot'],
        ];
        $body = self::buildBody($reference, ['type' => 'message', 'text' => 'hi']);

        self::assertSame('28:0:bot-app-1', $body['from']['id']);
        self::assertSame('candy-code', $body['from']['name']);
        self::assertSame('message', $body['type']);
        self::assertSame('hi', $body['text']);
        self::assertSame('text', $body['textType']);
        self::assertSame($reference['user'], $body['recipient']);
        self::assertSame(['id' => 'conv-1'], $body['conversation']);
        self::assertSame('en-US', $body['locale']);
    }

    public function testReplyBodyEmitsNoArrayConversionWarning(): void
    {
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $warning === null ? $message : $warning . "\n" . $message;

            return true;
        });

        try {
            $body = self::buildBody(
                [
                    'serviceUrl' => 'https://smb.example.invalid',
                    'conversation' => ['id' => 'conv-1'],
                    'user' => ['id' => 'u-1', 'name' => 'User One'],
                    'bot' => ['id' => '28:0:bot-app-1', 'name' => 'Approval Bot'],
                ],
                ['type' => 'message', 'text' => 'hi'],
            );
        } finally {
            restore_error_handler();
        }

        self::assertNull($warning, 'building the reply payload must emit no PHP warnings');
        self::assertSame('28:0:bot-app-1', $body['from']['id']);
        self::assertStringNotContainsString('Array', (string) json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function testReplyBodyShapesWithoutRecipientTextOrBot(): void
    {
        $body = self::buildBody(
            ['serviceUrl' => 'https://smb.example.invalid', 'conversation' => ['id' => 'conv-2']],
            ['type' => 'invoke', 'name' => 'cardAction.execute'],
        );

        self::assertArrayNotHasKey('recipient', $body);
        self::assertArrayNotHasKey('textType', $body);
        self::assertSame('invoke', $body['type']);
        self::assertSame('cardAction.execute', $body['name']);
        self::assertSame('', $body['from']['id']);
    }
}
