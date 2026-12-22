<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PDO;

/**
 * Every stored row of a session database, to show that a refused write
 * changed nothing. The using test keeps its store in `$this->store`.
 */
trait ReadsStoredSessionRowsTrait
{
    /** @return list<list<array<string, mixed>>> */
    private function contents(): array
    {
        return array_map(
            fn (string $table): array => $this->store->pdo()->query("SELECT * FROM {$table}")->fetchAll(PDO::FETCH_ASSOC),
            ['sessions', 'session_transcripts', 'checkpoints', 'context_ledgers', 'checkpoint_blobs'],
        );
    }
}
