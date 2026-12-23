<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\MsTeams;

use CandyCode\Bundles\MsTeams\Lang;

/**
 * Approval cards — the Teams dialect of docs/SPEC.md §8.4. An adaptive card carries the
 * ask (tool, command summary, session) and one Action.Submit per verdict;
 * Teams delivers the action's `data` back inside the `value` of a message
 * activity addressed to the bot, which the webhook unpacks and answers
 * through the router's C-1 answer gate. The roster riding the card is a
 * COURTESY display only — enforcement lives in ConversationRouter's
 * approver check PLUS the per-ask nonce and conversation binding, because
 * a hand-crafted activity can name anyone (the nonce is what a crafted
 * `value` cannot forge).
 *
 * Retiring a card REPLACES it with a plain one-line card (docs/SPEC.md §8.4's
 * answered-elsewhere posture): no dead buttons that would only collect a
 * refused second answer.
 *
 * The text fallback — `/approve <askId> [once|always|deny]` — is parsed
 * here too, so both answer paths share one verdict vocabulary, and the
 * fallback parser is the same one the router's `approve` command uses.
 *
 * Pure payload builders; no I/O, so the docs/SPEC.md §8.5 shape law is testable offline.
 */
final class Cards
{
    /** Text/command vocabulary → serve verdict (docs/SPEC.md §9.6: once|always|deny; deny maps to the internal reject verdict). */
    public const VERDICTS = ['once' => 'once', 'always' => 'always', 'deny' => 'reject'];

    /** Action.Submit data key that marks an approval answer. */
    public const DATA_KEY = 'candyApproval';

    public const CARD_SCHEMA = 'http://adaptivecards.io/schemas/adaptive-card.json';

    /**
     * The approval card for one ask. $ask is the permission.requested
     * payload; $summary is the pre-truncated single-line command digest the
     * caller built; $roster lists the configured approvers (courtesy text);
     * $nonce is the per-ask secret from the router's presentApproval — the
     * card face of the C-1 answer gate requires it back on submit.
     *
     * @param array<string, mixed> $ask
     * @param list<string>         $roster
     *
     * @return array<string, mixed> the adaptive-card content object
     */
    public static function approvalCard(array $ask, string $summary, array $roster, string $nonce = ''): array
    {
        $askId = (string) ($ask['askId'] ?? $ask['id'] ?? '');
        $body = [
            ['type' => 'TextBlock', 'weight' => 'Bolder', 'size' => 'Medium', 'text' => Lang::t('channels.msteams.card.title')],
            ['type' => 'TextBlock', 'wrap' => true, 'text' => $summary],
        ];
        if ($roster !== []) {
            $body[] = ['type' => 'TextBlock', 'isSubtle' => true, 'wrap' => true, 'text' => Lang::t('channels.msteams.card.approvers', ['roster' => implode(', ', $roster)])];
        }

        $actions = [];
        foreach (['once' => 'channels.msteams.card.allow_once', 'always' => 'channels.msteams.card.allow_always', 'deny' => 'channels.msteams.card.deny'] as $word => $titleKey) {
            $data = [self::DATA_KEY => $askId, 'verdict' => $word];
            if ($nonce !== '') {
                $data['nonce'] = $nonce;
            }
            $actions[] = [
                'type' => 'Action.Submit',
                'title' => Lang::t($titleKey),
                'data' => $data,
            ];
        }

        return [
            '$schema' => self::CARD_SCHEMA,
            'type' => 'AdaptiveCard',
            'version' => '1.4',
            'body' => $body,
            'actions' => $actions,
        ];
    }

    /** Wrap a card into the message-activity attachment envelope (docs/SPEC.md §8.4). */
    public static function cardActivity(string $fromId, array $card): array
    {
        return [
            'type' => 'message',
            'from' => ['id' => $fromId],
            'attachmentLayout' => 'robust',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content' => $card,
            ]],
        ];
    }

    /**
     * Parse a same-chat approval answer. Returns null when the message is
     * not an approval line at all; on a hit, the ask id and the serve-side
     * verdict (default `once` on a bare /approve, same as the Discord
     * bundle's text fallback).
     *
     * @return array{askId: string, verdict: string}|null
     */
    public static function parseTextApprove(string $text): ?array
    {
        if (preg_match('#^/approve\s+(\S+)(?:\s+(once|always|deny))?$#i', trim($text), $m) !== 1) {
            return null;
        }

        return ['askId' => $m[1], 'verdict' => self::VERDICTS[strtolower($m[2] ?? 'once')] ?? 'once'];
    }

    /**
     * Extract an approval answer from a message activity's `value` object
     * (the Action.Submit data Teams echoes back). Null for ordinary posts.
     *
     * SEC-8 (candy-msteams-STEP-25): the verdict fails CLOSED. A submit
     * that carries the ask id but no usable verdict word — missing, empty,
     * or outside VERDICTS — is not an approval answer at all: the ask stays
     * pending and the caller logs the unhandled invoke. approvalCard is the
     * only minter of verdict-bearing data, so anything else is a client
     * render failure or a crafted value; defaulting it to `once` would hand
     * an absent grant. The bare `/approve <id>` text line keeps its `once`
     * default by contrast — that is an explicit typed act, not an echoed
     * payload.
     *
     * @param array<string, mixed> $value
     *
     * @return array{askId: string, verdict: string, nonce: string}|null
     */
    public static function parseSubmitValue(array $value): ?array
    {
        $askId = $value[self::DATA_KEY] ?? null;
        if (!\is_string($askId) || $askId === '') {
            return null;
        }
        $word = \strtolower(\trim((string) ($value['verdict'] ?? '')));
        $verdict = self::VERDICTS[$word] ?? null;
        if ($verdict === null) {
            return null;
        }
        $nonce = $value['nonce'] ?? '';

        return ['askId' => $askId, 'verdict' => $verdict, 'nonce' => \is_string($nonce) ? $nonce : ''];
    }

    /**
     * The retired one-line card replacing a resolved ask; no actions remain,
     * so the answered card cannot collect a second click. The line names the
     * person who answered, and a text run, unlike a text block, reads no
     * markdown out of a name.
     */
    public static function retiredCard(string $line): array
    {
        return [
            '$schema' => self::CARD_SCHEMA,
            'type' => 'AdaptiveCard',
            'version' => '1.4',
            'body' => [['type' => 'RichTextBlock', 'inlines' => [['type' => 'TextRun', 'isSubtle' => true, 'text' => $line]]]],
        ];
    }
}
