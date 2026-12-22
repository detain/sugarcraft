<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Runs;

use SugarCraft\Code\App\AgentMessageSentMsg;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Core\Util\Sanitize;

/**
 * The `you → <agent> · …` rows an open run's view draws below the run's own
 * transcript, for the messages its log does not show as read yet.
 *
 * Every frame asks for them, so both answers are kept: the row of a message
 * is one object for as long as the message stands as it is, and the whole
 * list is put together again only when one of its two halves changed. The
 * renderer knows an unchanged transcript by that.
 */
final class SentRows
{
    /** @var \WeakMap<AgentMessageSentMsg, array{badge: string, row: Message}>|null */
    private static ?\WeakMap $rows = null;

    /** @var array{rows: list<Message>, sent: list<Message>, all: list<Message>} */
    private static array $last = ['rows' => [], 'sent' => [], 'all' => []];

    private function __construct()
    {
    }

    public static function of(AgentMessageSentMsg $sent): Message
    {
        $badge = self::badge($sent);
        self::$rows ??= new \WeakMap();
        $kept = self::$rows[$sent] ?? null;
        if ($kept === null || $kept['badge'] !== $badge) {
            $kept = ['badge' => $badge, 'row' => Message::toAgent(Sanitize::untrustedForMarkedFrames($sent->name), Sanitize::untrustedForMarkedFrames($sent->text), $badge)];
            self::$rows[$sent] = $kept;
        }

        return $kept['row'];
    }

    /** What became of the message, the end of its row. */
    public static function badge(AgentMessageSentMsg $sent): string
    {
        $detail = (string) $sent->detail;

        return match ($sent->status) {
            // What the send had to say beside its state (an interrupt, a message
            // read as the parent agent's) stands in place of the plain badge.
            AgentMessageSentMsg::QUEUED => $detail !== '' ? $detail : Lang::t('tui.agent_view.sent.queued'),
            AgentMessageSentMsg::RESUMING => Lang::t('tui.agent_view.sent.resuming'),
            AgentMessageSentMsg::REPLIED => Lang::t('tui.agent_view.sent.replied'),
            default => '✗ ' . ($detail !== '' ? $detail : Lang::t('tui.agent_view.sent.failed')),
        };
    }

    /**
     * $rows with the rows of $sent below them.
     *
     * @param list<Message>             $rows
     * @param list<AgentMessageSentMsg> $sent
     *
     * @return list<Message>
     */
    public static function below(array $rows, array $sent): array
    {
        if ($sent === []) {
            return $rows;
        }
        $below = array_map(self::of(...), $sent);
        // The same array compares at once; only one that changed is walked.
        if (self::$last['sent'] !== $below || self::$last['rows'] !== $rows) {
            self::$last = ['rows' => $rows, 'sent' => $below, 'all' => [...$rows, ...$below]];
        }

        return self::$last['all'];
    }
}
