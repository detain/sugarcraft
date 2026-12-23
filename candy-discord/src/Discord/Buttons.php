<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Discord;

use CandyCode\Bundles\Discord\Lang;
use CandyCode\Bundles\Discord\Support\LiteralText;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;

/**
 * Approval UI (docs/SPEC.md §7.5). A `permission.requested` becomes a message whose
 * components-v2 buttons answer the ask: **Approve once**, **Always** (the
 * `alwaysScope` is what the server cascades), **Deny**.
 *
 * Single-use discipline: the DURABLE answer is on the serve side —
 * `permission.respond` is first-valid-answer-wins, so a pressed-twice button
 * is harmless (the second press gets `-32009 already_resolved`, surfaced as
 * the "already answered" edit that retires the components). The approver
 * identity is bound by the INTERACTION itself (Discord authenticates who
 * pressed); the bridge filters that id against the configured approver
 * roster (docs/SPEC.md §9.6's binding law) before answering at all.
 *
 * TTL (docs/SPEC.md §7.9 + §11.6's co-TTL pair): there is no fixed "30 min server-side"
 * life — the core refuses an open ask at `AskExpiry::ASK_EXPIRY_SECONDS` (1800 s)
 * from `askedAt`, and the card's advertised window follows that ceiling:
 * `approvalTtlSeconds()` is min(ttlMinutes×60, ceiling), so a configured window
 * ABOVE the ceiling is loudly refused (it would lie) and a shorter one self-clamps
 * to early expiry. A stale button answers nothing — the reply lands as
 * `already_resolved` or a not-found — and the edit retires it with a
 * "question expired" line.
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

    // Interaction callback types (candy-discord-STEP-20): this roster is
    // the single source for the wire ints. Discord defines 4 =
    // CHANNEL_MESSAGE_WITH_SOURCE, 5 = DEFERRED_CHANNEL_MESSAGE_WITH_SOURCE,
    // 6 = DEFERRED_UPDATE_MESSAGE, 7 = UPDATE_MESSAGE (the r1 fix: a first
    // pass rotated 6/7 the wrong way against both the plan body and the
    // real enum). The live button ACK stops the spinner and leaves the
    // message to the permission.resolved event — that is the deferred
    // form, so it names the 6 below; the original UPDATE_MESSAGE = 7 was
    // correctly named but dead (zero callers), and a bare 6 used to sit at
    // the call site. 5 is unrostered until some leg defers a channel
    // message (body: named constants 4/6/7 at the live sites).
    public const RESPONSE_TYPE_MESSAGE = 4;
    public const RESPONSE_TYPE_DEFERRED_UPDATE_MESSAGE = 6;
    public const RESPONSE_TYPE_UPDATE_MESSAGE = 7;

    public const FLAG_EPHEMERAL = 64;
    public const FLAG_COMPONENTS_V2 = 32768;
    public const FLAG_SUPPRESS_EMBEDS = 4;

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
     * A button cannot be limited to some users; who may answer is checked when an answer comes
     * ({@see ConversationRouter::answerApproval()}).
     *
     * @param string $nonce per-ask secret from the router's presentApproval;
     *                      the button face of the answer gate requires it
     *                      (C-1) — a copied or guessed custom_id without it
     *                      is refused
     *
     * @return array<string,mixed>
     */
    public static function approvalPayload(string $askId, ApprovalPrompt $prompt, string $nonce = ''): array
    {
        $buttons = [];
        foreach (['once' => ['channels.discord.button.approve_once', self::BUTTON_STYLE_SUCCESS], 'always' => ['channels.discord.button.always_allow', self::BUTTON_STYLE_PRIMARY], 'deny' => ['channels.discord.button.deny', self::BUTTON_STYLE_DANGER]] as $verdict => [$labelKey, $style]) {
            if (!$prompt->allows(self::VERDICTS[$verdict])) {
                continue;
            }
            $buttons[] = [
                'type' => self::COMPONENT_BUTTON,
                'style' => $style,
                'label' => Lang::t($labelKey),
                'custom_id' => self::PREFIX . ':' . $askId . ':' . $verdict . ($nonce === '' ? '' : ':' . $nonce),
            ];
        }
        $texts = \array_map(self::text(...), self::approvalTexts($prompt));

        return [
            'components' => [[
                'type' => self::COMPONENT_CONTAINER,
                // Discord refuses a row without a button.
                'components' => $buttons === [] ? $texts : [...$texts, ['type' => self::COMPONENT_ACTION_ROW, 'components' => $buttons]],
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

    /** @return list<string> */
    private static function approvalTexts(ApprovalPrompt $prompt): array
    {
        $literal = static fn (string ...$lines): string => LiteralText::of(\implode("\n", \array_filter($lines, static fn (string $line): bool => $line !== '')));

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
     * The per-ask nonce (C-1) rides as a fourth segment; a three-segment
     * custom id (a card presented before the nonce law, or a hand-rolled
     * forgery) parses with an EMPTY nonce and the router's button face
     * refuses it fail-closed — old cards answer only through /approve.
     *
     * @param array<string,mixed> $interaction an INTERACTION_CREATE dispatch
     *
     * @return array{askId: string, verdict: string, nonce: string}|null
     */
    public static function parseButton(array $interaction): ?array
    {
        if ((int) ($interaction['type'] ?? 0) !== self::INTERACTION_TYPE_BUTTON) {
            return null;
        }
        $customId = (string) ($interaction['data']['custom_id'] ?? '');
        $parts = \explode(':', $customId, 4);
        if (\count($parts) < 3 || $parts[0] !== self::PREFIX) {
            return null;
        }
        $verdict = self::VERDICTS[$parts[2]] ?? null;
        if ($verdict === null || $parts[1] === '') {
            return null;
        }

        return ['askId' => $parts[1], 'verdict' => $verdict, 'nonce' => $parts[3] ?? ''];
    }

    /**
     * Same-chat text fallback (docs/SPEC.md §7.5): `/approve <askId> <once|always|deny>`.
     * D-3(b) (candy-discord-031): the verdict word is REQUIRED — a bare
     * `/approve <askId>` is not an answer, so this parser refuses the shape
     * and the router announces the usage line instead of defaulting to `once`.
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
