<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Context\Pruning\PruneAuthor;
use SugarCraft\Code\Context\Pruning\PruneEntry;
use SugarCraft\Code\Context\Pruning\PruneKind;
use SugarCraft\Code\Context\Pruning\PruneReason;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Workspace\WorkspaceCheckpointer;

/**
 * Roadmap 2.2-2: a session's context ledger is stored beside its transcript
 * (`context_ledgers`), goes with it when it is branched, is snapshotted by
 * every checkpoint and put back by `/rewind` and `/redo`, and is deleted with
 * it (DCP #557).
 *
 * @see EnhancedSessionStore::saveContextLedger()
 * @see EnhancedSessionStore::loadContextLedger()
 * @see \SugarCraft\Code\Session\CheckpointLedgers
 */
final class ContextLedgerPersistenceTest extends TestCase
{
    private string $dir;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/sc_ledger_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700, true);
        $this->store = new EnhancedSessionStore($this->dir . '/session.db');
        $this->store->createSession('s', 'p', 'm');
    }

    protected function tearDown(): void
    {
        // Windows refuses to delete a database a live PDO still holds open:
        // drop the store (and anything cycling back to it) before the unlink.
        unset($this->store);
        \gc_collect_cycles();
        EnhancedSessionStore::forgetAnnouncedSnapshots();
        WorkspaceCheckpointer::forgetDisabled();
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        @rmdir($this->dir);
    }

    public function testALedgerIsSavedAndReadBackAndReplacedWholesale(): void
    {
        $this->assertNull($this->store->loadContextLedger('s'), 'no ledger until one is saved');

        $this->assertTrue($this->store->saveContextLedger('s', self::ledger('a')));
        $this->assertEquals(self::ledger('a'), $this->store->loadContextLedger('s'));

        $this->store->saveContextLedger('s', self::ledger('b'));
        $this->assertSame(['b'], array_keys($this->store->loadContextLedger('s')?->prunes ?? []), 'one row per session, replaced');

        // A second handle on the same file reads the same ledger: it is in
        // the database, not in this instance.
        $this->assertEquals(self::ledger('b'), (new EnhancedSessionStore($this->dir . '/session.db'))->loadContextLedger('s'));
    }

    public function testAnUnknownSessionIsRefusedQuietly(): void
    {
        $this->assertFalse($this->store->saveContextLedger('no-such-session', self::ledger('a')));
        $this->assertNull($this->store->loadContextLedger('no-such-session'));
    }

    public function testABranchStartsWithItsParentsLedger(): void
    {
        $this->store->saveContextLedger('s', self::ledger('a'));
        $this->store->saveCheckpoint('s', ['messages' => ['m0'], 'inputBuf' => '']);

        $branch = $this->store->forkSession('s');

        $this->assertEquals(self::ledger('a'), $this->store->loadContextLedger($branch));
        $this->store->saveContextLedger($branch, self::ledger('b'));
        $this->assertEquals(self::ledger('a'), $this->store->loadContextLedger('s'), 'the copy is the branch\'s own');

        // The copied checkpoint kept the ledger it was taken with.
        $this->store->restoreCheckpoint($branch, 0);
        $this->assertEquals(self::ledger('a'), $this->store->loadContextLedger($branch));
    }

    public function testARewindPutsBackTheLedgerItsCheckpointWasTakenWithAndRedoReturns(): void
    {
        $this->store->saveContextLedger('s', self::ledger('first'));
        $this->store->saveCheckpoint('s', ['messages' => ['m0'], 'inputBuf' => '']);
        $this->store->saveContextLedger('s', self::ledger('second'));
        $this->store->saveCheckpoint('s', ['messages' => ['m0', 'm1'], 'inputBuf' => '']);
        $this->store->saveContextLedger('s', self::ledger('current'));

        $this->store->restoreCheckpoint('s', 0, ['messages' => ['m0', 'm1', 'm2'], 'inputBuf' => '']);
        $this->assertEquals(self::ledger('first'), $this->store->loadContextLedger('s'));

        $this->store->redoCheckpoint('s');
        $this->assertEquals(self::ledger('second'), $this->store->loadContextLedger('s'));

        $this->store->redoCheckpoint('s');
        $this->assertEquals(self::ledger('current'), $this->store->loadContextLedger('s'), 'the redo tip snapshotted the ledger the rewind left');
    }

    public function testACheckpointTakenBeforeAnyLedgerKeepsTheCurrentOne(): void
    {
        $this->store->saveCheckpoint('s', ['messages' => ['m0'], 'inputBuf' => '']);
        $this->store->saveContextLedger('s', self::ledger('later'));

        $this->store->restoreCheckpoint('s', 0);

        $this->assertEquals(self::ledger('later'), $this->store->loadContextLedger('s'), 'nothing to put back; the next turn syncs it');
    }

    public function testDeletingTheSessionDeletesItsLedger(): void
    {
        $this->store->saveContextLedger('s', self::ledger('a'));

        $this->store->deleteSession('s');

        $this->assertNull($this->store->loadContextLedger('s'));
    }

    public function testATranscriptStoreWithNoDatabaseSavesNothingAndReadsNothing(): void
    {
        $none = TranscriptStore::new(null);

        $this->assertFalse($none->saveLedger('s', self::ledger('a')));
        $this->assertNull($none->loadLedger('s'));

        $this->assertTrue(TranscriptStore::new($this->store)->saveLedger('s', self::ledger('a')));
        $this->assertEquals(self::ledger('a'), TranscriptStore::new($this->store)->loadLedger('s'));
    }

    /**
     * Each checkpoint keeps the ledger it was taken with, and a ledger only
     * grows: stored whole, fifty of them took fifty times the last one. The
     * second half of a session may add about what the first half did.
     */
    public function testLedgersStoredWithCheckpointsGrowWithTheSessionNotItsSquare(): void
    {
        $ledger = ContextLedger::new();
        $sizes = [];
        $at = [];
        for ($turn = 0; $turn < 50; $turn++) {
            for ($n = 0; $n < 8; $n++) {
                $id = "call-{$turn}-{$n}-" . str_repeat('x', 20);
                $ledger = $ledger->withPrune(new PruneEntry($id, PruneKind::Output, PruneReason::Aged, PruneAuthor::Strategy, 321))
                    ->withDroppedContextRow(ContextLedger::contextRowKey($id), 12)
                    ->withRefsAssigned([new \SugarCraft\Code\Messages\ToolResultMessage($id, 'x')]);
            }
            $this->store->saveContextLedger('s', $ledger);
            $index = $this->store->saveCheckpoint('s', ['messages' => ['m' . $turn]]);
            $at[$index] = $ledger;
            $sizes[$turn] = $this->ledgerBytes();
        }

        $whole = \strlen((string) json_encode($ledger->toArray()));
        self::assertGreaterThan(40_000, $whole);
        self::assertLessThan(8 * $whole, $sizes[49], 'fifty ledgers cost a few times the last one');
        self::assertLessThan(2.0 * $sizes[24], $sizes[49] - $sizes[24], 'and the cost per turn does not climb with the turns');

        // Every one of them comes back as it was, on a branch too.
        $branch = $this->store->forkSession('s');
        foreach ([$branch, 's'] as $session) {
            foreach ([49, 30, 2] as $index) {
                $this->store->restoreCheckpoint($session, $index);
                $this->assertEquals($at[$index], $this->store->loadContextLedger($session), "{$session} at {$index}");
            }
        }

        // The next turn drops the undone checkpoints, and with them the
        // pieces only they named.
        $this->store->saveCheckpoint('s', ['messages' => ['again']]);
        self::assertLessThan($sizes[4], $this->ledgerBytes());
        $this->store->deleteSession($branch);
        $this->store->deleteSession('s');
        self::assertSame(0, (int) $this->store->pdo()->query('SELECT COUNT(*) FROM checkpoint_ledger_pieces')->fetchColumn());
    }

    /** Bytes the checkpoints of session `s` hold ledgers in. */
    private function ledgerBytes(): int
    {
        return (int) $this->store->pdo()->query("SELECT COALESCE(SUM(LENGTH(context_ledger)), 0) FROM checkpoints WHERE session_id = 's'")->fetchColumn()
            + (int) $this->store->pdo()->query("SELECT COALESCE(SUM(LENGTH(payload)), 0) FROM checkpoint_ledger_pieces WHERE session_id = 's'")->fetchColumn();
    }

    private static function ledger(string $pruned): ContextLedger
    {
        return ContextLedger::new()
            ->withPrune(new PruneEntry($pruned, PruneKind::Output, PruneReason::Aged, PruneAuthor::Strategy, 321))
            ->withDroppedContextRow(ContextLedger::contextRowKey($pruned), 12)
            ->withRefsAssigned([new \SugarCraft\Code\Messages\ToolResultMessage($pruned, 'x')]);
    }
}
