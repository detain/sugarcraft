<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

/**
 * Which messages of a session its transcript has taken in, by the key their
 * sender gave them (`session.send {idempotencyKey}`).
 *
 * A sender whose connection breaks before the answer cannot tell a message the
 * server has from one that never arrived. While the server runs, the key's
 * remembered answer settles that; this table does over a restart. A key is
 * therefore written in the transaction that saves the message, never before it
 * and never after: a key without its message would lose the message, a message
 * without its key would let it run a second time.
 *
 * Beside the transcript and not on its row, since rows are folded away by a
 * compaction and taken back by a rewind, and the message was sent all the same.
 */
final class ReceivedSends
{
    /** No sender asks about a message older than this. */
    public const KEEP_SECONDS = 7 * 86400;

    /** @param \Closure(): int $now */
    private function __construct(private readonly \PDO $pdo, private readonly \Closure $now)
    {
    }

    /** @param (\Closure(): int)|null $now seconds */
    public static function new(\PDO $pdo, ?\Closure $now = null): self
    {
        return new self($pdo, $now ?? static fn (): int => \time());
    }

    public function createTable(): void
    {
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS received_sends (
                session_id TEXT NOT NULL,
                send_key TEXT NOT NULL,
                received_at INTEGER NOT NULL,
                PRIMARY KEY (session_id, send_key),
                FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            )
        ');
    }

    /** @param list<string> $keys */
    public function record(string $sessionId, array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $now = ($this->now)();
        $this->pdo->prepare('DELETE FROM received_sends WHERE session_id = ? AND received_at < ?')->execute([$sessionId, $now - self::KEEP_SECONDS]);
        $insert = $this->pdo->prepare('INSERT OR IGNORE INTO received_sends (session_id, send_key, received_at) VALUES (?, ?, ?)');
        foreach ($keys as $key) {
            $insert->execute([$sessionId, $key, $now]);
        }
    }

    /**
     * Those of $keys the session's transcript has taken in.
     *
     * @param list<string> $keys
     *
     * @return list<string>
     */
    public function among(string $sessionId, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = $this->pdo->prepare('SELECT send_key FROM received_sends WHERE session_id = ? AND send_key IN (' . \implode(',', \array_fill(0, \count($keys), '?')) . ')');
        $rows->execute([$sessionId, ...$keys]);
        $found = $rows->fetchAll(\PDO::FETCH_COLUMN);

        return \array_values(\array_filter($keys, static fn (string $key): bool => \in_array($key, $found, true)));
    }

    public function any(string $sessionId): bool
    {
        $rows = $this->pdo->prepare('SELECT 1 FROM received_sends WHERE session_id = ? LIMIT 1');
        $rows->execute([$sessionId]);

        return $rows->fetchColumn() !== false;
    }
}
