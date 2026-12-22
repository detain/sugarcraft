<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

/**
 * The part of a session's index record that holds its settled result until
 * that result has been announced.
 *
 * WHY. A reap reads the daemon's buffer, settles the session and deletes the
 * buffer. Its result then lives only in memory until the host hands it to the
 * agent: at once as a turn, in the running turn's inbox, or on the prompt
 * queue behind a turn. A host that died in that gap lost the result for good,
 * because the record that would let a later launch re-adopt the session was
 * dropped at the reap. The reap now writes the result into the record instead,
 * and the record is dropped only once the host says the result was announced
 * ({@see BackgroundSupervisor::markAnnounced()}). A later launch of the same
 * project adopts a record whose host is gone ({@see BackgroundSupervisor::reconnect()})
 * as the settled session it was, and announces it then.
 *
 * Exactly once: the record is dropped right after the hand-off, so only a host
 * that dies between those two adjacent steps announces a result twice.
 */
final class SettledRecord
{
    /** The record key this payload is kept under. */
    public const KEY = 'settled';

    /**
     * The most of the output kept: several times what an announcement quotes
     * ({@see BackgroundSession::ANNOUNCE_OUTPUT_MAX_CHARS}), so a clipped
     * answer still reads as one, without copying a runaway buffer to the index.
     */
    public const OUTPUT_MAX_CHARS = 65_536;

    private function __construct()
    {
    }

    /**
     * The payload for settled $session.
     *
     * @return array{status: string, output: string, error: ?string, tokens: int, cost: float, unpriced: bool, completedAt: ?int, tail: ?string, unread: int}
     */
    public static function of(BackgroundSession $session): array
    {
        return [
            'status' => $session->status->value,
            'output' => mb_substr($session->output, 0, self::OUTPUT_MAX_CHARS, 'UTF-8'),
            'error' => $session->error,
            'tokens' => $session->tokensUsed,
            'cost' => $session->costUsd,
            'unpriced' => $session->spendUnpriced,
            'completedAt' => $session->completedAt?->getTimestamp(),
            'tail' => $session->laneTail,
            'unread' => $session->unreadMessages,
        ];
    }

    /**
     * $session settled as $payload describes, or null when $payload is not a
     * settled result. A status that is not a settled one reads as failed: the
     * run is over either way, and its answer is still worth reading.
     *
     * @param array<mixed> $payload
     */
    public static function restore(BackgroundSession $session, array $payload): ?BackgroundSession
    {
        if (!is_string($payload['status'] ?? null)) {
            return null;
        }
        $status = BackgroundSessionStatus::tryFrom($payload['status']);
        $restored = $session
            ->withOutput(is_string($payload['output'] ?? null) ? $payload['output'] : '')
            ->withStatus($status !== null && $session->withStatus($status)->isSettled() ? $status : BackgroundSessionStatus::Failed);
        if (is_string($payload['error'] ?? null) && $payload['error'] !== '') {
            $restored = $restored->withError($payload['error']);
        }
        $tokens = is_int($payload['tokens'] ?? null) ? $payload['tokens'] : 0;
        $cost = is_int($payload['cost'] ?? null) || is_float($payload['cost'] ?? null) ? (float) $payload['cost'] : 0.0;
        $unpriced = ($payload['unpriced'] ?? false) === true;
        if ($tokens > 0 || $cost > 0.0 || $unpriced) {
            $restored = $restored->withUsage($tokens, $cost, $unpriced);
        }
        if (is_string($payload['tail'] ?? null) && $payload['tail'] !== '') {
            $restored = $restored->withLaneTail($payload['tail']);
        }
        if (is_int($payload['unread'] ?? null) && $payload['unread'] > 0) {
            $restored = $restored->withUnreadMessages($payload['unread']);
        }
        if (is_int($payload['completedAt'] ?? null)) {
            // The run ended then, not now: the announcement's runtime is measured to it.
            $restored->completedAt = (new \DateTimeImmutable())->setTimestamp($payload['completedAt']);
        }

        return $restored;
    }
}
