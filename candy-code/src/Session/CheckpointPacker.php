<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use PDO;
use SugarCraft\Code\Session\Gc\GcInventory;

/**
 * Finds, and on request removes, the message bodies a session stores more
 * often than it needs to.
 *
 * Two kinds. A DUPLICATE is a body that differs from another one only in the
 * flags {@see RowFlags} now keeps beside it: until then, a row that was
 * hidden by a compaction or given its id was stored again in full. An
 * UNREACHABLE body is one no checkpoint and no transcript names: they were
 * only collected by a rewind, or once a session passed its checkpoint cap.
 *
 * NOTHING HERE RUNS ON ITS OWN. Rows already in a database are rewritten only
 * by `gc purge --clean-duplicate-blobs`; both the old and the packed form are
 * read, so a session that is never packed keeps working as it is. Packing
 * changes how the rows of an envelope are spelled and never what they say:
 * the bodies are compared by the hash of their exact bytes, and the flags
 * taken out of a body go into the envelope at every position that named it.
 */
final class CheckpointPacker
{
    private function __construct(private readonly PDO $pdo)
    {
    }

    public static function new(PDO $pdo): self
    {
        return new self($pdo);
    }

    /**
     * What packing would remove, over every session: how many bodies, and
     * their bytes. Reads the bodies, so it takes a moment on a large store.
     *
     * @return array{count: int, bytes: int}
     */
    public function census(): array
    {
        $found = ['count' => 0, 'bytes' => 0];
        foreach ($this->sessions() as $sessionId) {
            $kept = [];
            $live = $this->liveIds($sessionId);
            foreach ($this->bodies($sessionId) as [$id, $hash, $payload]) {
                $hash = self::split($payload)[0] ?? $hash;
                if (isset($live[$id]) && !isset($kept[$hash])) {
                    $kept[$hash] = true;
                    continue;
                }
                $found['count']++;
                $found['bytes'] += \strlen($payload);
            }
        }

        return $found;
    }

    /**
     * The sessions that hold any body, but for those a newer build saved.
     *
     * @return list<string>
     */
    public function sessions(): array
    {
        if (!GcInventory::tablePresent($this->pdo, 'checkpoint_blobs')) {
            return [];
        }

        $newerFormat = NewerFormatGuard::new($this->pdo);

        return array_values(array_filter(
            array_map('strval', $this->pdo->query('SELECT DISTINCT session_id FROM checkpoint_blobs')->fetchAll(PDO::FETCH_COLUMN)),
            static fn (string $id): bool => !$newerFormat->holds($id),
        ));
    }

    /**
     * Inside a write: rewrite $sessionId's envelopes to name one body per
     * message, with the flags beside them, and store its ledgers in pieces.
     * The bodies nothing names afterwards are left for the caller's own
     * collection ({@see EnhancedSessionStore::packSession()}).
     */
    public function rewrite(string $sessionId): void
    {
        // Per body: the id of the one to name instead, and its flags — null
        // for a body that cannot be split, which is kept whole.
        /** @var array<int, array{0: int, 1: array<string, mixed>|null}> $packed */
        $packed = [];
        $insert = $this->pdo->prepare('INSERT OR IGNORE INTO checkpoint_blobs (session_id, hash, payload) VALUES (?, ?, ?)');
        $find = $this->pdo->prepare('SELECT id FROM checkpoint_blobs WHERE session_id = ? AND hash = ?');
        foreach ($this->bodies($sessionId) as [$id, , $payload]) {
            $split = self::split($payload);
            if ($split === null) {
                $packed[$id] = [$id, null];
                continue;
            }
            [$hash, $body, $flags] = $split;
            if ($flags === []) {
                $packed[$id] = [$id, []];
                continue;
            }
            // A new row rather than the old one edited: a process that has
            // this session open may still name the old id by its old hash,
            // and learns it is gone from the deletion.
            $insert->execute([$sessionId, $hash, $body]);
            $find->execute([$sessionId, $hash]);
            $packed[$id] = [(int) $find->fetchColumn(), $flags];
            $find->closeCursor();
        }

        $ledgers = CheckpointLedgers::new($this->pdo);
        $update = $this->pdo->prepare('UPDATE checkpoints SET state_data = ?, context_ledger = ? WHERE id = ?');
        foreach ($this->pdo->query('SELECT id FROM checkpoints WHERE session_id = ' . $this->pdo->quote($sessionId))->fetchAll(PDO::FETCH_COLUMN) as $rowId) {
            $stmt = $this->pdo->prepare('SELECT state_data, context_ledger FROM checkpoints WHERE id = ?');
            $stmt->execute([$rowId]);
            [$stateData, $ledger] = $stmt->fetch(PDO::FETCH_NUM);
            $stmt->closeCursor();
            $ledger = $ledger === null ? null : (string) $ledger;
            $update->execute([
                self::repack((string) $stateData, $packed),
                $ledger === null || CheckpointLedgers::isReference($ledger) ? $ledger : $ledgers->store($sessionId, $ledger),
                $rowId,
            ]);
        }

        $stmt = $this->pdo->prepare('SELECT state_data FROM session_transcripts WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        $stateData = $stmt->fetchColumn();
        $stmt->closeCursor();
        if (\is_string($stateData)) {
            $this->pdo->prepare('UPDATE session_transcripts SET state_data = ? WHERE session_id = ?')
                ->execute([self::repack($stateData, $packed), $sessionId]);
        }
    }

    /**
     * $stateData naming the packed bodies. Returned as it is when it is not
     * an envelope, or names a body that is missing: such a list is not
     * readable, and stays the same unreadable list.
     *
     * @param array<int, array{0: int, 1: array<string, mixed>|null}> $packed
     */
    private static function repack(string $stateData, array $packed): string
    {
        // Through stdClass, so every byte outside the list round-trips.
        $envelope = json_decode($stateData, false);
        $ids = $envelope instanceof \stdClass ? ($envelope->{EnhancedSessionStore::CHECKPOINT_ENVELOPE_MESSAGES} ?? null) : null;
        if (!\is_array($ids)) {
            return $stateData;
        }
        $flags = EnhancedSessionStore::flagsOf((array) json_decode($stateData, true), \count($ids));
        if ($flags === null) {
            return $stateData;
        }

        $rows = [];
        foreach ($ids as $i => $id) {
            if (!\is_int($id) || !isset($packed[$id])) {
                return $stateData;
            }
            [$ids[$i], $rows[$i]] = $packed[$id];
            if ($rows[$i] === null && !$flags->isRaw($i)) {
                // A body with flags of its own that cannot be read, under an
                // envelope that says to ignore them. No list spells that
                // better than this one does.
                return $stateData;
            }
        }
        // Each row reduced to its flags: put the envelope's own over those of
        // the body, then record the outcome afresh.
        $rows = $flags->apply($rows);
        $repacked = RowFlags::new();
        foreach ($rows as $row) {
            $repacked->append($row);
        }

        return EnhancedSessionStore::encodeEnvelope($ids, $repacked, $envelope->{EnhancedSessionStore::CHECKPOINT_ENVELOPE_STATE} ?? null);
    }

    /**
     * The hash and bytes of $payload without its flags, and the flags; null
     * when it is not a row whose flags can be told apart from it.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>}|null
     */
    private static function split(string $payload): ?array
    {
        // As an object: an empty `{}` in a tool call's arguments must not
        // come back as `[]`, or the body would be another one.
        $row = json_decode($payload, false);
        if (!$row instanceof \stdClass) {
            return null;
        }
        $flags = [];
        foreach (RowFlags::KEYS as $key) {
            if (property_exists($row, $key)) {
                $flags[$key] = $row->{$key};
                unset($row->{$key});
            }
        }
        if (!RowFlags::splits($flags)) {
            return null;
        }
        $body = $flags === [] ? $payload : EnhancedSessionStore::encodeJson($row);

        return [hash('sha256', $body), $body, $flags];
    }

    /**
     * @return array<int, true> every body id a checkpoint or the transcript of $sessionId names
     */
    private function liveIds(string $sessionId): array
    {
        $live = [];
        foreach (['checkpoints', 'session_transcripts'] as $table) {
            if (!GcInventory::tablePresent($this->pdo, $table)) {
                continue;
            }
            $stmt = $this->pdo->prepare("SELECT state_data FROM {$table} WHERE session_id = ?");
            $stmt->execute([$sessionId]);
            while (($stateData = $stmt->fetchColumn()) !== false) {
                $ids = json_decode((string) $stateData, true)[EnhancedSessionStore::CHECKPOINT_ENVELOPE_MESSAGES] ?? null;
                foreach (\is_array($ids) ? $ids : [] as $id) {
                    $live[(int) $id] = true;
                }
            }
        }

        return $live;
    }

    /**
     * $sessionId's bodies one at a time, oldest first: a long session holds
     * hundreds of megabytes of them.
     *
     * @return \Generator<int, array{0: int, 1: string, 2: string}> [id, hash, payload]
     */
    private function bodies(string $sessionId): \Generator
    {
        $ids = $this->pdo->prepare('SELECT id FROM checkpoint_blobs WHERE session_id = ? ORDER BY id');
        $ids->execute([$sessionId]);
        $read = $this->pdo->prepare('SELECT hash, payload FROM checkpoint_blobs WHERE id = ?');
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $read->execute([$id]);
            $row = $read->fetch(PDO::FETCH_NUM);
            $read->closeCursor();
            if (\is_array($row)) {
                yield [(int) $id, (string) $row[0], (string) $row[1]];
            }
        }
    }
}
