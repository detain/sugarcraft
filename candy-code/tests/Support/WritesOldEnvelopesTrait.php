<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use SugarCraft\Code\Message;
use SugarCraft\Code\Session\EnhancedSessionStore;

/**
 * Checkpoints and transcripts as they were written before a row's flags moved
 * out of its stored body: version 1, each body the whole encoded row.
 */
trait WritesOldEnvelopesTrait
{
    /**
     * @param list<mixed> $messages
     *
     * @return list<int> the ids of their stored bodies
     */
    private static function storeOldBodies(EnhancedSessionStore $store, string $sessionId, array $messages): array
    {
        $ids = [];
        $insert = $store->pdo()->prepare('INSERT OR IGNORE INTO checkpoint_blobs (session_id, hash, payload) VALUES (?, ?, ?)');
        $find = $store->pdo()->prepare('SELECT id FROM checkpoint_blobs WHERE session_id = ? AND hash = ?');
        foreach ($messages as $message) {
            $payload = EnhancedSessionStore::encodeJson($message);
            $insert->execute([$sessionId, hash('sha256', $payload), $payload]);
            $find->execute([$sessionId, hash('sha256', $payload)]);
            $ids[] = (int) $find->fetchColumn();
            $find->closeCursor();
        }

        return $ids;
    }

    /**
     * @param list<mixed>          $messages
     * @param array<string, mixed> $state
     */
    private static function writeOldCheckpoint(EnhancedSessionStore $store, string $sessionId, int $index, array $messages, array $state = [], ?string $ledger = null): void
    {
        $store->pdo()->prepare('INSERT INTO checkpoints (session_id, "index", state_data, created_at, context_ledger) VALUES (?, ?, ?, ?, ?)')->execute([
            $sessionId,
            $index,
            EnhancedSessionStore::encodeJson(['__cpv' => 1, '__cpm' => self::storeOldBodies($store, $sessionId, $messages), '__cps' => ['messages' => null] + $state]),
            '2026-01-01 00:00:00',
            $ledger,
        ]);
    }

    /**
     * A transcript whose rows without an identity of their own get one from
     * the envelope's map, as every save has written them.
     *
     * @param list<Message> $messages
     */
    private static function writeOldTranscript(EnhancedSessionStore $store, string $sessionId, array $messages): void
    {
        $identities = [];
        foreach ($messages as $i => $message) {
            if ($message->id === null) {
                $identities[$i] = ["m_{$sessionId}_" . (1000 + $i), 1000 + $i];
            }
        }
        $store->pdo()->prepare('INSERT INTO session_transcripts (session_id, state_data) VALUES (?, ?)')->execute([
            $sessionId,
            EnhancedSessionStore::encodeJson([
                '__cpv' => 1,
                '__cpm' => self::storeOldBodies($store, $sessionId, $messages),
                '__cps' => ['v' => 2, 'nextRef' => 5000, 'identities' => $identities, 'messages' => null],
            ]),
        ]);
    }
}
