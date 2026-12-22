<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use PDO;

/**
 * The context ledger each checkpoint was taken with, stored in pieces the
 * checkpoints of a session share.
 *
 * WHY PIECES. A ledger only grows, by a few entries a turn, and each
 * checkpoint keeps the whole of it, so its bytes grew with the square of the
 * turn count: 22 MB over the 75 checkpoints of one real session. No two of
 * those ledgers were equal, so storing each distinct one once would have
 * saved nothing. Almost all of any two of them is.
 *
 * WHY THE CUTS ARE SAFE. The ledger's JSON is cut as text and joined back as
 * text, so what a rewind restores is byte for byte what was saved, whatever
 * the ledger holds. Where the cuts fall only decides how much is shared: they
 * restart at each of the lists that grow, so adding to one list leaves the
 * pieces of the others, and all but its own last piece, as they were.
 *
 * A short ledger stays in the row, as every ledger did before; both forms are
 * read, always.
 */
final class CheckpointLedgers
{
    public const TABLE = 'checkpoint_ledger_pieces';

    /** Bytes per piece, and the length up to which a ledger stays in its row. */
    private const PIECE_BYTES = 4096;

    /** What a row that names pieces starts with. No ledger's own JSON does. */
    private const REFERENCE_KEY = '__clp';

    public const REFERENCE_PREFIX = '{"' . self::REFERENCE_KEY . '"';

    /** The keys of a ledger's JSON at which the cuts start over, in the order it writes them. */
    private const SECTIONS = ['"droppedContextRows":', '"blocks":', '"nextBlockId":', '"refs":', '"nextRef":', '"nudges":'];

    private function __construct(private readonly PDO $pdo)
    {
    }

    public static function new(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function createTable(): void
    {
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id TEXT NOT NULL,
                hash TEXT NOT NULL,
                payload TEXT NOT NULL,
                UNIQUE (session_id, hash),
                FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
            )
        ');
    }

    /**
     * Inside a write: store $ledger for a checkpoint of $sessionId and return
     * what its row holds — the ledger itself when it is short, else the list
     * of its pieces.
     */
    public function store(string $sessionId, string $ledger): string
    {
        if (\strlen($ledger) <= self::PIECE_BYTES) {
            return $ledger;
        }

        $pieces = self::cut($ledger);
        $hashes = array_map(static fn (string $piece): string => hash('sha256', $piece), $pieces);
        $known = $this->ids($sessionId, $hashes);
        $insert = $this->pdo->prepare('INSERT OR IGNORE INTO ' . self::TABLE . ' (session_id, hash, payload) VALUES (?, ?, ?)');
        foreach ($pieces as $i => $piece) {
            if (!isset($known[$hashes[$i]])) {
                $insert->execute([$sessionId, $hashes[$i], $piece]);
                $known[$hashes[$i]] = (int) $this->pdo->lastInsertId();
            }
        }

        return self::reference(array_map(static fn (string $hash): int => $known[$hash], $hashes));
    }

    /**
     * The ledger a checkpoint row holds as $stored, or null when it names a
     * piece that is gone — which leaves the caller with no ledger rather than
     * with a broken one.
     */
    public function load(string $stored): ?string
    {
        $ids = self::piecesOf($stored);
        if ($ids === null) {
            return $stored;
        }

        $payloads = [];
        foreach (array_chunk(array_unique($ids), 400) as $chunk) {
            $stmt = $this->pdo->prepare('SELECT id, payload FROM ' . self::TABLE . ' WHERE id IN (' . implode(',', array_fill(0, \count($chunk), '?')) . ')');
            $stmt->execute($chunk);
            $payloads += $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $ledger = '';
        foreach ($ids as $id) {
            if (!isset($payloads[$id])) {
                return null;
            }
            $ledger .= $payloads[$id];
        }

        return $ledger;
    }

    /**
     * Inside a write: give $toId copies of $fromId's pieces, and return what
     * translates a row of the one into a row of the other.
     *
     * @return \Closure(?string): ?string
     */
    public function copy(string $fromId, string $toId): \Closure
    {
        $this->pdo->prepare('
            INSERT INTO ' . self::TABLE . ' (session_id, hash, payload)
            SELECT ?, hash, payload FROM ' . self::TABLE . ' WHERE session_id = ? ORDER BY id
        ')->execute([$toId, $fromId]);
        $stmt = $this->pdo->prepare('
            SELECT o.id, n.id FROM ' . self::TABLE . ' o
            JOIN ' . self::TABLE . ' n ON n.session_id = ? AND n.hash = o.hash
            WHERE o.session_id = ?
        ');
        $stmt->execute([$toId, $fromId]);
        /** @var array<int, int> $idMap */
        $idMap = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        return static function (?string $stored) use ($idMap): ?string {
            $ids = $stored === null ? null : self::piecesOf($stored);

            // 0 names no piece: a ledger already unreadable stays so.
            return $ids === null ? $stored : self::reference(array_map(static fn (int $id): int => (int) ($idMap[$id] ?? 0), $ids));
        };
    }

    /** Inside a write: drop the pieces no checkpoint of $sessionId names any more. */
    public function collect(string $sessionId): void
    {
        $held = $this->pdo->prepare('SELECT 1 FROM ' . self::TABLE . ' WHERE session_id = ? LIMIT 1');
        $held->execute([$sessionId]);
        $any = $held->fetchColumn() !== false;
        $held->closeCursor();
        if (!$any) {
            return;
        }

        $stmt = $this->pdo->prepare('SELECT context_ledger FROM checkpoints WHERE session_id = ? AND context_ledger LIKE ?');
        $stmt->execute([$sessionId, self::REFERENCE_PREFIX . '%']);
        $live = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $stored) {
            foreach (self::piecesOf((string) $stored) ?? [] as $id) {
                $live[$id] = true;
            }
        }
        // Ids are ints out of piecesOf(), never user text.
        $this->pdo->prepare(
            'DELETE FROM ' . self::TABLE . ' WHERE session_id = ?'
            . ($live === [] ? '' : ' AND id NOT IN (' . implode(',', array_keys($live)) . ')'),
        )->execute([$sessionId]);
    }

    /** Whether a row holds a list of pieces rather than the ledger itself. */
    public static function isReference(string $stored): bool
    {
        return str_starts_with($stored, self::REFERENCE_PREFIX);
    }

    /**
     * The piece ids a row names, or null when the row holds the ledger itself.
     *
     * @return list<int>|null
     */
    private static function piecesOf(string $stored): ?array
    {
        if (!self::isReference($stored)) {
            return null;
        }
        $ids = json_decode($stored, true)[self::REFERENCE_KEY] ?? null;

        return \is_array($ids) ? array_values(array_map('intval', $ids)) : null;
    }

    /** @param list<int> $ids */
    private static function reference(array $ids): string
    {
        return (string) json_encode([self::REFERENCE_KEY => $ids]);
    }

    /**
     * $ledger in pieces that join back to it exactly. A section name that
     * also occurs inside a value only moves a cut.
     *
     * @return non-empty-list<string>
     */
    private static function cut(string $ledger): array
    {
        $pieces = [];
        $from = 0;
        foreach (self::SECTIONS as $section) {
            $at = strpos($ledger, $section, $from);
            if ($at !== false && $at > $from) {
                array_push($pieces, ...str_split(substr($ledger, $from, $at - $from), self::PIECE_BYTES));
                $from = $at;
            }
        }
        array_push($pieces, ...str_split(substr($ledger, $from), self::PIECE_BYTES));

        return $pieces;
    }

    /**
     * @param list<string> $hashes
     *
     * @return array<string, int> hash => id, for the pieces $sessionId holds
     */
    private function ids(string $sessionId, array $hashes): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($hashes)), 400) as $chunk) {
            $stmt = $this->pdo->prepare('
                SELECT hash, id FROM ' . self::TABLE . '
                WHERE session_id = ? AND hash IN (' . implode(',', array_fill(0, \count($chunk), '?')) . ')
            ');
            $stmt->execute([$sessionId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $hash => $id) {
                $found[(string) $hash] = (int) $id;
            }
        }

        return $found;
    }
}
