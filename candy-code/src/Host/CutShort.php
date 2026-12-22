<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Support\MessageIdAllocator;

/**
 * What a process that was killed left at the end of a transcript: a message
 * nobody answered, or the row that says a `!` command runs, whose output never
 * came. Neither says so by itself, and both stand there for good.
 *
 * Opening the session names it with one notice at the end, which the next save
 * keeps; from then on the transcript ends with that notice, so it is never
 * named twice. Only what is known to be cut off is named: a session another
 * process holds or a sub-agent still works in is under way, a turn the user
 * stopped has ended, a copy of a session never ran anything itself, and a
 * transcript of an older build, which recorded none of this, is left as it is.
 */
final class CutShort
{
    private function __construct()
    {
    }

    /**
     * $history, $sessionId's transcript as it was read, with the notice when
     * its end is cut off.
     *
     * @param list<Message> $history
     *
     * @return list<Message>
     */
    public static function named(array $history, EnhancedSessionStore $store, string $sessionId): array
    {
        $last = $history === [] ? null : $history[\count($history) - 1];
        $said = match (true) {
            $last === null => null,
            $last->origin === RowOrigin::Underway => 'host.turn.cut_command',
            $last->origin === RowOrigin::Person && $last->role === Role::User && !$last->uiOnly
                && self::unanswered($last, $store, $sessionId) => 'host.turn.cut_message',
            default => null,
        };

        // A copy of a session ends where the original stood, which may go on.
        $own = $last !== null && $last->ref !== null && MessageIdAllocator::new($sessionId)->idFor($last->ref) === $last->id;

        return $said === null || !$own || self::underWay($store, $sessionId)
            ? $history
            : [...$history, Message::notice(Lang::t($said))->withOrigin(RowOrigin::Cut)];
    }

    /**
     * Whether $history ends with that notice.
     *
     * @param list<Message> $history
     */
    public static function ends(array $history): bool
    {
        return $history !== [] && $history[\count($history) - 1]->origin === RowOrigin::Cut;
    }

    /** Whether another process, or a sub-agent, may still be at work in $sessionId. */
    public static function underWay(EnhancedSessionStore $store, string $sessionId): bool
    {
        if (($store->session($sessionId)['status'] ?? null) === 'running') {
            return true;
        }
        $lock = $store->lockSession($sessionId);
        if ($lock !== null) {
            $lock->release();

            return false;
        }

        return $store->sessionLockHolder($sessionId) !== getmypid();
    }

    /**
     * Whether no turn that had $row, the last one, came to its end. A turn
     * writes that it ends, whatever ends it but the death of its process, and
     * a message is announced before its turn begins.
     */
    private static function unanswered(Message $row, EnhancedSessionStore $store, string $sessionId): bool
    {
        $turn = $store->newestSessionEvent($sessionId, [SessionEvent::TURN_STARTED, SessionEvent::TURN_COMPLETED]);
        $announced = $store->newestSessionEvent($sessionId, [SessionEvent::MESSAGE_CREATED]);
        if ($announced === null) {
            // Its first message, stored and not announced; or nothing was ever recorded here.
            return $store->hasReceivedSends($sessionId);
        }
        $ref = $announced['payload']['ref'] ?? null;
        if (!\is_int($ref) || $row->ref === null || $ref > $row->ref) {
            // What came after it was taken out again, so it was answered or stopped.
            return false;
        }

        return $ref < $row->ref || ($turn['type'] ?? null) !== SessionEvent::TURN_COMPLETED || $turn['seq'] < $announced['seq'];
    }
}
