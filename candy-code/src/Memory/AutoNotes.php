<?php

declare(strict_types=1);

namespace SugarCraft\Code\Memory;

use SugarCraft\Code\Support\AtomicFileWriter;

/**
 * Which notes an automatic pass may change, and the copy it keeps first.
 *
 * A pass runs with nobody watching, so it changes only what a pass wrote and
 * nobody touched since. The `auto-memory` tag alone does not say that: a note
 * keeps its tags when a person corrects it.
 *
 * - {@see mayChange()} asks for the tag and for a file still as the pass left
 *   it. An edit in an editor leaves the file newer than the time written in it,
 *   and an edit through the `Memory` tool leaves that time later than the note's
 *   creation without {@see UPDATED_TAG}. A clone or a copy looks edited too, and
 *   is left alone: being wrong that way costs a stale note, being wrong the other
 *   way costs the user's words.
 * - {@see keep()} writes the note's file, byte for byte, under `replaced/` in
 *   the home store before it changes. The home directory is versioned
 *   ({@see MemoryHistory}); a repository's store is not, and is often ignored by
 *   the checkout's own git as well.
 */
final class AutoNotes
{
    /** Says a pass rewrote the note, so its later time is not a person's edit. */
    public const UPDATED_TAG = 'auto-updated';

    /** The directory in the home store that holds the copies. */
    public const COPIES = 'replaced';

    /** Seconds two times of one write may lie apart. */
    private const SLACK = 5;

    private function __construct()
    {
    }

    /** Whether a pass wrote $entry and nobody changed it since. */
    public static function mayChange(MemoryEntry $entry, MemoryStore $store): bool
    {
        if (!\in_array(AutoMemoryConsolidator::TAG, $entry->tags(), true)) {
            return false;
        }
        $modified = $entry->modifiedAt()->getTimestamp();
        if ($modified - $entry->createdAt()->getTimestamp() > self::SLACK && !\in_array(self::UPDATED_TAG, $entry->tags(), true)) {
            return false;
        }
        $path = $store->notePath($entry->id());
        if ($path === null) {
            return false;
        }
        clearstatcache(true, $path);
        $written = @filemtime($path);

        return $written !== false && $written - $modified <= self::SLACK;
    }

    /** $entry as a pass rewrites it. */
    public static function rewritten(MemoryEntry $entry, string $content): MemoryEntry
    {
        return $entry->withContent($content)
            ->withTags(array_values(array_unique([...$entry->tags(), self::UPDATED_TAG])))
            ->withModifiedAt(new \DateTimeImmutable());
    }

    /** $entry after a person or the session's agent edited it: no pass may change it again. */
    public static function takenOver(MemoryEntry $entry): MemoryEntry
    {
        return $entry->withTags(array_values(array_diff($entry->tags(), [AutoMemoryConsolidator::TAG, DreamPass::TAG, self::UPDATED_TAG])));
    }

    /**
     * Keep a copy of $entry's file in $home; false when that failed, and then
     * the note must not be changed. The name carries a hash of the bytes, so one
     * copy never replaces another.
     */
    public static function keep(MemoryEntry $entry, MemoryStore $store, MemoryStore $home): bool
    {
        $path = $store->notePath($entry->id());
        $bytes = $path === null ? false : @file_get_contents($path);
        if ($bytes === false) {
            return false;
        }
        $directory = $home->path() . '/' . self::COPIES . '/' . ($home->projectKey() ?? 'shared');
        $copy = $directory . '/' . $entry->id() . '.' . substr(hash('sha256', $bytes), 0, 12) . '.md';
        try {
            if (!is_dir($directory) && !@mkdir($directory, 0o700, true) && !is_dir($directory)) {
                return false;
            }
            AtomicFileWriter::write($copy, $bytes, 0o600);
        } catch (\Throwable) {
            return false;
        }

        return @file_get_contents($copy) === $bytes;
    }
}
