<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\MsTeams;

/**
 * The earlier replies of a channel thread, read from Microsoft Graph so that a
 * bot answering a reply sees the thread it is in, not only the one message.
 *
 * Needs the Graph application permission ChannelMessage.Read.All with admin
 * consent; without it the read is refused and the answer simply goes out
 * without the thread. Pure helpers only: the wire lives in {@see Rest::graphGet()}.
 */
final class GraphThread
{
    /** The Graph scope the read token is minted for. */
    public const SCOPE = 'https://graph.microsoft.com/.default';

    /** Replies carried into one prompt, newest kept. */
    public const MAX_REPLIES = 20;

    /** Characters kept from one reply. */
    public const MAX_CHARS = 500;

    /** Teams writes the thread's root message id into the conversation id: `…;messageid=<id>`. */
    public static function rootId(string $conversationId): string
    {
        return \preg_match('/;messageid=(\d+)/', $conversationId, $match) === 1 ? $match[1] : '';
    }

    public static function repliesUrl(string $teamId, string $channelId, string $rootId): string
    {
        return 'https://graph.microsoft.com/v1.0/teams/' . \rawurlencode($teamId)
            . '/channels/' . \rawurlencode($channelId)
            . '/messages/' . \rawurlencode($rootId) . '/replies?$top=50';
    }

    /**
     * The replies in a Graph collection, oldest first, without the message being
     * answered and without empty or non-text bodies. `authorId` is '' for a reply no
     * person wrote, such as the bot's own.
     *
     * @param array<mixed> $collection the decoded Graph response
     *
     * @return list<array{author: string, authorId: string, text: string}>
     */
    public static function replies(array $collection, string $currentMessageId): array
    {
        $items = \is_array($collection['value'] ?? null) ? $collection['value'] : [];
        $rows = [];
        foreach ($items as $item) {
            if (!\is_array($item) || (string) ($item['id'] ?? '') === $currentMessageId) {
                continue;
            }
            $body = \is_array($item['body'] ?? null) ? $item['body'] : [];
            $text = \trim(\html_entity_decode(\strip_tags((string) ($body['content'] ?? '')), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
            if ($text === '') {
                continue;
            }
            $from = \is_array($item['from'] ?? null) ? $item['from'] : [];
            $user = \is_array($from['user'] ?? null) ? $from['user'] : [];
            $rows[] = [
                'at' => (string) ($item['createdDateTime'] ?? ''),
                'author' => (string) ($user['displayName'] ?? $user['id'] ?? ''),
                'authorId' => (string) ($user['id'] ?? ''),
                'text' => \mb_substr($text, 0, self::MAX_CHARS, 'UTF-8'),
            ];
        }
        \usort($rows, static fn (array $a, array $b): int => \strcmp($a['at'], $b['at']));

        return \array_map(
            static fn (array $row): array => ['author' => $row['author'], 'authorId' => $row['authorId'], 'text' => $row['text']],
            \array_slice($rows, -self::MAX_REPLIES),
        );
    }
}
