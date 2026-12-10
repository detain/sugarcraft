<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use SugarCraft\Core\Undo\UndoStack;

/**
 * Manages undo/redo stacks for command history.
 *
 * Tracks operations and their inverses so the user can undo mistakes.
 * Immutable: all mutation methods return a NEW HistoryManager.
 *
 * The lanes themselves run on one engine — sugar-core's {@see UndoStack}
 * (P4-6a). Cap, oldest-first eviction, redo clearing and the lane moves
 * live in the shared primitive; the two public arrays are that engine's
 * lane VIEWS read back, so peek-before-pop callers like
 * {@see App::executeUndo()} keep working: what they read and what the
 * transitions move are the same source of truth, by construction.
 *
 * @readonly
 */
final readonly class HistoryManager
{
    /**
     * Longest undo lane kept. Each entry holds plain strings (paths, refs,
     * messages), but a session that stages and switches for eight hours must
     * still cost bounded memory — the oldest operation is also the one least
     * likely to be undone, so eviction bites the FRONT of the lane (candy-git-
     * 060 retired the other reading of the word). The number below is a label
     * only; the enforcement is the shared cap on {@see UndoStack}, which this
     * lane rides.
     */
    public const MAX_HISTORY = 100;

    /** The single engine behind both lanes. */
    private UndoStack $lane;

    /** The undo lane, oldest first; the last entry is undone next. */
    public array $undoStack;

    /** The redo lane, oldest first; the last entry is redone next. */
    public array $redoStack;

    /**
     * @param list<HistoryEntry> $undoEntries
     * @param list<HistoryEntry> $redoEntries
     */
    public function __construct(
        array $undoEntries = [],
        array $redoEntries = [],
    ) {
        $this->lane = UndoStack::seeded($undoEntries, $redoEntries, self::MAX_HISTORY);
        $this->undoStack = $this->lane->undo;
        $this->redoStack = $this->lane->redo;
    }

    /**
     * Push a new entry onto the history. Clears the redo stack.
     * Returns a NEW HistoryManager with the entry added, oldest-dropped
     * once the lane exceeds MAX_HISTORY.
     */
    public function push(HistoryEntry $entry): self
    {
        return self::wrapping($this->lane->push($entry));
    }

    /**
     * Pop and return the most recent entry for undo, or null if empty.
     * The popped entry is moved to the redo stack.
     * Returns BOTH the popped entry AND the new manager.
     *
     * @return array{entry: ?HistoryEntry, manager: self}
     */
    public function undo(): array
    {
        $result = $this->lane->undo();

        return [
            'entry' => $result['entry'],
            'manager' => $result['stack'] === $this->lane ? $this : self::wrapping($result['stack']),
        ];
    }

    /**
     * Pop and return the most recent entry for redo, or null if empty.
     * The popped entry is moved back to the undo stack.
     * Returns BOTH the popped entry AND the new manager.
     *
     * @return array{entry: ?HistoryEntry, manager: self}
     */
    public function redo(): array
    {
        $result = $this->lane->redo();

        return [
            'entry' => $result['entry'],
            'manager' => $result['stack'] === $this->lane ? $this : self::wrapping($result['stack']),
        ];
    }

    /**
     * Returns true if there is at least one entry on the undo stack.
     */
    public function canUndo(): bool
    {
        return $this->lane->canUndo();
    }

    /**
     * Returns true if there is at least one entry on the redo stack.
     */
    public function canRedo(): bool
    {
        return $this->lane->canRedo();
    }

    /**
     * Rebuilds the adapter around a freshly moved engine. The engine's
     * lanes are already within the cap, so the re-seed through seeded()
     * is an identity here; it exists so no other entry path into the
     * adapter skips the shared law.
     */
    private static function wrapping(UndoStack $lane): self
    {
        return new self($lane->undo, $lane->redo);
    }
}
