<?php

declare(strict_types=1);

namespace ChannelBridge\Teams;

use ChannelBridge\Log;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;

/**
 * The Bot Connector REST reply path (§8.2): replies are NOT HTTP responses
 * to the webhook when the activity was a notification — the durable answer
 * rides `POST {serviceUrl}/v3/conversations/{conversationId}/activities`
 * with the bot's bearer token, addressed by the inbound activity's
 * `conversationReference`. (The webhook MAY answer 200 with an activity
 * inline; the REST path is the one that works for proactive sends and
 * after-the-fact approvals, so the bridge uses it uniformly.)
 */
final class ConnectorApi
{
    /**
     * Domains the connector dial may target (tooling-006): Microsoft's Bot
     * Framework service endpoints live under these. The serviceUrl is INBOUND
     * activity data — TeamsAdapter::referenceOf() copies it verbatim — so
     * without a send-side gate any requestor aims
     * `POST {serviceUrl}/v3/conversations/...` at an arbitrary host, and that
     * dial carries `Authorization: Bearer <bot token>` plus the full activity
     * body (approval summaries quote tool names and arguments).
     */
    private const TRUSTED_SERVICE_HOSTS = ['botframework.com', 'skype.com'];

    /**
     * Pure send-path gate: https scheme + apex-or-subdomain of a trusted
     * host. The match is on parse_url's HOST component, never a substring of
     * the raw URL, so userinfo/path look-alikes
     * ("https://smb.botframework.com@evil.example") cannot satisfy it.
     * Consulted by sendActivity() BEFORE the token fetch, so a refusal dials
     * nothing, and being on the send path it holds regardless of the
     * allowUnsignedEmulator door shape. Disclosed consequence: a local
     * emulator serviceUrl (http://localhost:...) is now refused too —
     * proactive replies need a real (or tunnelled https) Bot Framework host.
     */
    public static function isTrustedServiceUrl(string $serviceUrl): bool
    {
        $parts = \parse_url($serviceUrl);
        if (!\is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
            return false;
        }
        $host = \strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }
        foreach (self::TRUSTED_SERVICE_HOSTS as $trusted) {
            if ($host === $trusted || \str_ends_with($host, '.' . $trusted)) {
                return true;
            }
        }

        return false;
    }

    public function __construct(
        private readonly BotToken $tokens,
        private readonly Log $log,
    ) {
    }

    /**
     * @param array<string,mixed> $reference the inbound conversationReference
     * @param array<string,mixed> $activity  the activity to send
     *
     * @return PromiseInterface<array<string,mixed>>
     */
    public function sendActivity(array $reference, array $activity): PromiseInterface
    {
        $serviceUrl = (string) ($reference['serviceUrl'] ?? '');
        $conversationId = (string) ($reference['conversation']['id'] ?? '');
        if ($serviceUrl === '' || $conversationId === '') {
            return \React\Promise\reject(new \RuntimeException('incomplete conversationReference'));
        }
        // tooling-006: refuse before the token fetch — an off-allowlist host
        // must cost zero dials and never see the bearer token (or the body).
        if (!self::isTrustedServiceUrl($serviceUrl)) {
            return \React\Promise\reject(new \RuntimeException('connector send refused: untrusted serviceUrl host'));
        }

        return $this->tokens->token()->then(function (string $token) use ($serviceUrl, $conversationId, $activity, $reference): PromiseInterface {
            $body = self::replyBody($reference, $activity);

            return $this->post(
                \rtrim($serviceUrl, '/') . '/v3/conversations/' . \rawurlencode($conversationId) . '/activities',
                $token,
                $body,
            );
        });
    }

    /**
     * Build the reply payload sent to the connector for one activity.
     *
     * tooling-STEP-08: TeamsAdapter::referenceOf() always stores the bot
     * ACCOUNT ARRAY under $reference['bot'], so the previous
     * `$reference['bot'] ?? $reference['bot']['id']` precedence reached the
     * cast with an array — every reply shipped from.id = 'Array' (plus an
     * Array-to-string warning). The id lives one level deeper. Extracted as
     * a static helper so the payload shape is testable without a connector
     * round-trip.
     *
     * @param array<string,mixed> $reference
     * @param array<string,mixed> $activity
     *
     * @return array<string,mixed>
     */
    private static function replyBody(array $reference, array $activity): array
    {
        $body = [
            'type' => $activity['type'] ?? 'message',
            'from' => ['id' => (string) ($reference['bot']['id'] ?? ''), 'name' => 'candy-code'],
            'recipient' => $reference['user'] ?? null,
            'conversation' => $reference['conversation'] ?? [],
            'locale' => 'en-US',
        ] + $activity;
        if (($activity['type'] ?? 'message') === 'message' && isset($body['text']) && \is_string($body['text']) && $body['text'] !== '') {
            $body['textType'] = 'text';
        }

        return \array_filter($body, static fn (mixed $v): bool => $v !== null);
    }

    /**
     * An adaptive card asking a permission question (§8.3). The Submit
     * actions carry `data` that comes back inside an invoke activity, so
     * the answer is bound to the card that showed it.
     *
     * @param array<string,mixed> $ask
     */
    public static function approvalCard(array $ask, string $summary): array
    {
        $askId = (string) ($ask['askId'] ?? '');
        $button = static fn (string $verdict, string $label, string $color): array => [
            'type' => 'Action.Submit',
            'title' => $label,
            'data' => ['askId' => $askId, 'verdict' => $verdict],
            'style' => $color,
        ];

        return [
            'type' => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.5',
                    'body' => [
                        ['type' => 'TextBlock', 'size' => 'Medium', 'weight' => 'Bolder', 'text' => 'candy-code needs approval'],
                        ['type' => 'TextBlock', 'wrap' => true, 'text' => $summary],
                    ],
                    'actions' => [
                        $button('once', 'Approve once', 'good'),
                        $button('always', 'Always allow', 'default'),
                        $button('reject', 'Deny', 'destructive'),
                    ],
                ],
            ]],
        ];
    }

    /** @param array<string,mixed> $body */
    private function post(string $url, string $token, array $body): PromiseInterface
    {
        return (new Browser())->withBase(null)->post($url, [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
        ], (string) \json_encode($body, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR))->then(
            function (ResponseInterface $response): array {
                $status = $response->getStatusCode();
                $raw = (string) $response->getBody();
                if ($status >= 400) {
                    throw new \RuntimeException('connector answered ' . $status);
                }
                $decoded = \json_decode($raw, true);

                return \is_array($decoded) ? $decoded : [];
            },
            function (\Throwable $e): never {
                $this->log->warn('connector_send_failed', ['error' => $e->getMessage()]);
                throw new \RuntimeException('connector send failed: ' . $e->getMessage(), 0, $e);
            },
        );
    }
}
