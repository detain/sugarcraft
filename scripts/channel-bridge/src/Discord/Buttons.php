<?php

declare(strict_types=1);

namespace ChannelBridge\Discord;

use SugarCraft\Plugins\Bridge\ApprovalPrompt;

/**
 * Approval UI (§7.5). A `permission.requested` becomes a message whose
 * components-v2 buttons answer the ask: **Approve once**, **Always** (the
 * `alwaysScope` is what the server cascades), **Deny**.
 *
 * Single-use discipline: the DURABLE answer is on the serve side —
 * `permission.respond` is first-valid-answer-wins, so a pressed-twice button
 * is harmless (the second press gets `-32009 already_resolved`, surfaced as
 * the "already answered" edit that retires the components). The approver
 * identity is bound by the INTERACTION itself (Discord authenticates who
 * pressed); the bridge filters that id against the configured approver
 * roster (§9.6's binding law) before answering at all.
 *
 * TTL (§7.5): the ask lives 30 min server-side (`permission.pending` after
 * a restart re-presents the open ones); a stale button answers nothing —
 * the reply lands as `already_resolved` or a not-found — and the edit
 * retires it with a "question expired" line.
 */
final class Buttons
{
    // Numbers, fields and limits as documented at
    // https://docs.discord.com/developers/components/reference
    // One wrong number or unknown field and Discord refuses the whole message.
    public const COMPONENT_ACTION_ROW = 1;
    public const COMPONENT_BUTTON = 2;
    public const COMPONENT_TEXT_DISPLAY = 10;
    public const COMPONENT_CONTAINER = 17;

    public const BUTTON_STYLE_PRIMARY = 1;
    public const BUTTON_STYLE_SUCCESS = 3;
    public const BUTTON_STYLE_DANGER = 4;

    /** What all text displays of one message may hold together. */
    public const TEXT_CHARS = 4000;

    public const INTERACTION_TYPE_BUTTON = 3;
    public const INTERACTION_TYPE_SLASH = 2;

    public const RESPONSE_TYPE_MESSAGE = 4;
    public const RESPONSE_TYPE_UPDATE_MESSAGE = 7;

    public const FLAG_EPHEMERAL = 64;
    public const FLAG_COMPONENTS_V2 = 32768;

    public const PREFIX = 'ap';

    /** Verdict words (Discord side) → the `permission.respond` reply enum. */
    public const VERDICTS = [
        'once' => 'once',
        'always' => 'always',
        'deny' => 'reject',
    ];

    /**
     * The message that asks for an approval. With the components-v2 flag Discord takes no
     * `content`; all text is in text displays, which are markdown, so what comes from the ask is
     * escaped there and the call is in a code block it cannot close.
     *
     * @return array<string,mixed>
     */
    public static function approvalPayload(string $askId, ApprovalPrompt $prompt): array
    {
        $buttons = [];
        foreach (['once' => ['Approve once', self::BUTTON_STYLE_SUCCESS], 'always' => ['Always allow', self::BUTTON_STYLE_PRIMARY], 'deny' => ['Deny', self::BUTTON_STYLE_DANGER]] as $verdict => [$label, $style]) {
            if ($prompt->allows(self::VERDICTS[$verdict])) {
                $buttons[] = [
                    'type' => self::COMPONENT_BUTTON,
                    'style' => $style,
                    'label' => $label,
                    'custom_id' => self::PREFIX . ':' . $askId . ':' . $verdict,
                ];
            }
        }
        $texts = \array_map(self::text(...), self::approvalTexts($prompt));

        return [
            'components' => [[
                'type' => self::COMPONENT_CONTAINER,
                'components' => [...$texts, ['type' => self::COMPONENT_ACTION_ROW, 'components' => $buttons]],
            ]],
            'flags' => self::FLAG_COMPONENTS_V2,
            'allowed_mentions' => ['parse' => []],
        ];
    }

    /** Whether Discord takes all of $prompt in one message. */
    public static function approvalFits(ApprovalPrompt $prompt): bool
    {
        // Counted like a message text, in UTF-16 units.
        return \strlen((string) \mb_convert_encoding(\implode('', self::approvalTexts($prompt)), 'UTF-16LE', 'UTF-8')) / 2 <= self::TEXT_CHARS;
    }

    /** The edit that retires an answered (or expired) approval message, whose components-v2 flag stays for good. */
    public static function retiredPayload(string $line): array
    {
        return [
            'components' => [self::text($line)],
            'flags' => self::FLAG_COMPONENTS_V2,
            'allowed_mentions' => ['parse' => []],
        ];
    }

    /** $text with nothing in it live. A backslash takes the meaning from the character behind it and is not shown. */
    public static function literal(string $text): string
    {
        return (string) \preg_replace('/[\\\\`*_~|<>#@\[\]():.+-]/', '\\\\$0', $text);
    }

    /** @return list<string> */
    private static function approvalTexts(ApprovalPrompt $prompt): array
    {
        $literal = static fn (string ...$lines): string => self::literal(\implode("\n", \array_filter($lines, static fn (string $line): bool => $line !== '')));

        return \array_values(\array_filter([
            $literal($prompt->headline, $prompt->reason),
            "```\n" . $prompt->call . "\n```",
            $literal($prompt->scope, $prompt->note),
        ], static fn (string $text): bool => $text !== ''));
    }

    /** @return array{type: int, content: string} */
    private static function text(string $content): array
    {
        return ['type' => self::COMPONENT_TEXT_DISPLAY, 'content' => $content];
    }

    /**
     * @param array<string,mixed> $interaction an INTERACTION_CREATE dispatch
     *
     * @return array{askId: string, verdict: string}|null
     */
    public static function parseButton(array $interaction): ?array
    {
        if ((int) ($interaction['type'] ?? 0) !== self::INTERACTION_TYPE_BUTTON) {
            return null;
        }
        $customId = (string) ($interaction['data']['custom_id'] ?? '');
        $parts = \explode(':', $customId, 3);
        if (\count($parts) !== 3 || $parts[0] !== self::PREFIX) {
            return null;
        }
        $verdict = self::VERDICTS[$parts[2]] ?? null;
        if ($verdict === null || $parts[1] === '') {
            return null;
        }

        return ['askId' => $parts[1], 'verdict' => $verdict];
    }

    /**
     * Same-chat text fallback (§7.5): `/approve <askId> <once|always|deny>`.
     * Owner ruling D-3(b) (candy-discord-STEP-31): the verdict word is
     * REQUIRED — a bare `/approve <askId>` is not an answer, so this mirror
     * refuses the shape exactly like the shipped bundle instead of defaulting
     * the missing verdict to `once`.
     */
    public static function parseTextApprove(string $text): ?array
    {
        if (\preg_match('#^/approve\s+(\S+)\s+(once|always|deny)$#i', \trim($text), $m) !== 1) {
            return null;
        }
        $verdict = self::VERDICTS[\strtolower($m[2])] ?? null;

        return $verdict === null ? null : ['askId' => $m[1], 'verdict' => $verdict];
    }
}
