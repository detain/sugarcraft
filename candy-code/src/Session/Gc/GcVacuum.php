<?php

/**
 * Rewrite paths for `candy-code gc vacuum`.
 *
 * A rewrite (full VACUUM or the one-time auto_vacuum flip, which only takes
 * effect through a full rewrite) runs on a freshly opened read-write
 * connection that never sits inside a transaction — VACUUM refuses one. The
 * incremental drain path (PRAGMA incremental_vacuum) is rewrite-free and is
 * the mode a flipped store settles into. Lock contention surfaces as a
 * PDOException whose advice the caller grounds in flock truth, never pgrep.
 */

declare(strict_types=1);

namespace SugarCraft\Code\Session\Gc;

use PDO;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Support\SqliteConnect;

final class GcVacuum
{
    public function __construct(private readonly string $dbPath)
    {
    }

    /**
     * @return array{
     *     performed:bool,
     *     mode:string,
     *     flipped:bool,
     *     auto_vacuum_before:int,
     *     auto_vacuum_after:int,
     *     freelist_before:int,
     *     freelist_after:int,
     *     pages_released:int,
     *     before:array{db:int,wal:int,shm:int,total:int,present:bool},
     *     after:array{db:int,wal:int,shm:int,total:int,present:bool},
     *     free_bytes:int
     * }
     */
    public function run(bool $incremental): array
    {
        $before = GcStoreFiles::sizes($this->dbPath);
        $connection = SqliteConnect::open($this->dbPath);

        $autoVacuumBefore = $this->autoVacuum($connection);
        $freelistBefore = $this->freelist($connection);
        $flipped = false;
        $mode = 'full';

        if ($incremental && $autoVacuumBefore === GcInventory::AUTO_VACUUM_INCREMENTAL) {
            $mode = 'drain';
            $connection->exec('PRAGMA incremental_vacuum');
        } elseif ($incremental) {
            $mode = 'flip';
            $flipped = true;
            $connection->exec('PRAGMA auto_vacuum = ' . (string) GcInventory::AUTO_VACUUM_INCREMENTAL);
            $connection->exec('VACUUM');
        } else {
            $connection->exec('VACUUM');
        }

        $freelistAfter = $this->freelist($connection);
        $this->bumpBlobEpoch($connection);
        // A rewrite goes through the log, and only a checkpoint cuts the file:
        // sizes read before it would count the old file and the log.
        $connection->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();

        return [
            'performed' => true,
            'mode' => $mode,
            'flipped' => $flipped,
            'auto_vacuum_before' => $autoVacuumBefore,
            'auto_vacuum_after' => $this->autoVacuum($connection),
            'freelist_before' => $freelistBefore,
            'freelist_after' => $freelistAfter,
            'pages_released' => max(0, $freelistBefore - $freelistAfter),
            'before' => $before,
            'after' => GcStoreFiles::sizes($this->dbPath),
            'free_bytes' => GcStoreFiles::freeSpace($this->dbPath),
        ];
    }

    /**
     * Tell every live store its interned blob ids may be stale. A rewrite
     * keeps `checkpoint_blobs.id` (an INTEGER PRIMARY KEY) as it is, but that
     * holds by a schema detail, and a store that trusts its cached ids
     * across other processes' commits must never be the one to find out it
     * stopped holding — so a rewrite moves the same epoch a blob deletion
     * does ({@see EnhancedSessionStore::BLOB_EPOCH}). A store file that never
     * met a build with the epoch has no table to move and needs none.
     */
    private function bumpBlobEpoch(PDO $connection): void
    {
        try {
            $connection->prepare('INSERT INTO store_epochs (name, value) VALUES (?, 1) ON CONFLICT (name) DO UPDATE SET value = value + 1')
                ->execute([EnhancedSessionStore::BLOB_EPOCH]);
        } catch (\PDOException) {
            // No store_epochs table: nothing caches ids against it.
        }
    }

    private function autoVacuum(PDO $connection): int
    {
        return (int) $connection->query('PRAGMA auto_vacuum')->fetchColumn();
    }

    private function freelist(PDO $connection): int
    {
        return (int) $connection->query('PRAGMA freelist_count')->fetchColumn();
    }
}
