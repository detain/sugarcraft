<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\UndoManager;

final class UndoManagerTest extends TestCase
{
    public function testNewManagerHasNoUndoOrRedo(): void
    {
        $um = new UndoManager();
        $this->assertFalse($um->canUndo());
        $this->assertFalse($um->canRedo());
    }

    public function testPushAddsToUndoStack(): void
    {
        $um = new UndoManager();
        $um = $um->push('state1');
        $this->assertTrue($um->canUndo());
        $this->assertFalse($um->canRedo());
    }

    public function testPushClearsRedoStack(): void
    {
        $um = new UndoManager();
        $um = $um->push('s1');
        $um = $um->undo('s1')[0];
        $this->assertTrue($um->canRedo());
        $um = $um->push('s2'); // Push after undo clears redo
        $this->assertFalse($um->canRedo());
    }

    public function testUndoRestoresState(): void
    {
        $um = new UndoManager();
        $um = $um->push('state1');
        [$newUm, $restored, $ok] = $um->undo('current');
        $this->assertTrue($ok);
        $this->assertSame('state1', $restored);
        $this->assertFalse($newUm->canUndo()); // Undo stack now empty
        $this->assertTrue($newUm->canRedo());  // Redo stack has 'current'
    }

    public function testUndoFailsWhenEmpty(): void
    {
        $um = new UndoManager();
        [$newUm, $restored, $ok] = $um->undo('current');
        $this->assertFalse($ok);
        $this->assertSame('current', $restored);
    }

    public function testRedoRestoresState(): void
    {
        $um = new UndoManager();
        $um = $um->push('state1');
        $um = $um->undo('current')[0];
        $this->assertTrue($um->canRedo());

        [$newUm, $restored, $ok] = $um->redo('current');
        $this->assertTrue($ok);
        $this->assertSame('current', $restored); // 'current' was pushed to undo
        $this->assertTrue($newUm->canUndo());
        $this->assertFalse($newUm->canRedo());
    }

    public function testRedoFailsWhenEmpty(): void
    {
        $um = new UndoManager();
        [$newUm, $restored, $ok] = $um->redo('current');
        $this->assertFalse($ok);
        $this->assertSame('current', $restored);
    }

    public function testMultipleUndoRedo(): void
    {
        $um = new UndoManager();
        $um = $um->push('s1');
        $um = $um->push('s2');
        $um = $um->push('s3');

        // Undo: restore s3, undoStack=['s2', 's1'], redoStack=['s3']
        [$um, $restored, $ok] = $um->undo('s3');
        $this->assertTrue($ok);
        $this->assertSame('s3', $restored);

        // Undo: restore s2, undoStack=['s1'], redoStack=['s3', 's2']
        [$um, $restored, $ok] = $um->undo('s2');
        $this->assertTrue($ok);
        $this->assertSame('s2', $restored);

        // Undo: restore s1, undoStack=[], redoStack=['s3', 's2', 's1']
        [$um, $restored, $ok] = $um->undo('s1');
        $this->assertTrue($ok);
        $this->assertSame('s1', $restored);

        // No more undo
        [$um, $restored, $ok] = $um->undo('s1');
        $this->assertFalse($ok);

        // Redo s1 (from redoStack=['s3', 's2', 's1'])
        [$um, $restored, $ok] = $um->redo('s1');
        $this->assertTrue($ok);
        $this->assertSame('s1', $restored);

        // Redo s2 (from redoStack=['s3', 's2'])
        [$um, $restored, $ok] = $um->redo('s2');
        $this->assertTrue($ok);
        $this->assertSame('s2', $restored);

        // Redo s3 (from redoStack=['s3']) — succeeds, empties redoStack
        [$um, $restored, $ok] = $um->redo('s3');
        $this->assertTrue($ok);
        $this->assertSame('s3', $restored);

        // No more redo (redoStack is now empty)
        [$um, $restored, $ok] = $um->redo('s3');
        $this->assertFalse($ok);
    }

    public function testUndoStackIsBoundedAtTheCapEvictingOldest(): void
    {
        $um = new UndoManager();

        for ($i = 0; $i <= UndoManager::MAX_STATES; $i++) {
            $um = $um->push('s' . $i);
        }

        $undone = 0;
        $current = 'live';
        while (true) {
            [$um, $current, $ok] = $um->undo($current);

            if (!$ok) {
                break;
            }

            $undone++;
        }

        // One MORE state than the cap was pushed; exactly the cap survives,
        // so the oldest entry fell off the tail.
        $this->assertSame(UndoManager::MAX_STATES, $undone);
        // Walked back to s1 and stopped: s0 was evicted by the cap.
        $this->assertSame('s1', $current, 'the deepest surviving undo state');
    }

    public function testSeedStackIsTrimmedToTheCapKeepingNewest(): void
    {
        // 513 seeded states, newest first: s0 is the newest, s512 the oldest.
        // The ctor must trim at the boundary so the deep past falls off at
        // construction, not invisibly at the first push (finding 037).
        $seeds = [];
        for ($i = 0; $i <= UndoManager::MAX_STATES; $i++) {
            $seeds[] = 's' . $i;
        }

        $um = new UndoManager($seeds);

        $undone = 0;
        $current = 'live';
        while (true) {
            [$um, $current, $ok] = $um->undo($current);

            if (!$ok) {
                break;
            }

            $undone++;
        }

        // Post-trim count is the cap, not 513, and the deepest surviving
        // seeded state is s511: s512 vanished at the boundary.
        $this->assertSame(UndoManager::MAX_STATES, $undone);
        $this->assertSame('s' . (UndoManager::MAX_STATES - 1), $current, 'the deepest surviving seeded state');
    }

    public function testRedoSeedStackIsTrimmedToTheCap(): void
    {
        $seeds = [];
        for ($i = 0; $i <= UndoManager::MAX_STATES; $i++) {
            $seeds[] = 'r' . $i;
        }

        $um = new UndoManager([], $seeds);

        $redone = 0;
        $current = 'live';
        while (true) {
            [$um, $current, $ok] = $um->redo($current);

            if (!$ok) {
                break;
            }

            $redone++;
        }

        $this->assertSame(UndoManager::MAX_STATES, $redone);
        $this->assertSame('r' . (UndoManager::MAX_STATES - 1), $current, 'the deepest surviving seeded state');
    }

    public function testImmutability(): void
    {
        $um1 = new UndoManager();
        $um2 = $um1->push('state1');
        $this->assertNotSame($um1, $um2);
        $this->assertFalse($um1->canUndo());
        $this->assertTrue($um2->canUndo());
    }
}
