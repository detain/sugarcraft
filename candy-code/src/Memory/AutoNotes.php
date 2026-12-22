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
 * - {@see sealed()} records a hash of what the pass wrote in the note's
 *   frontmatter, and {@see mayChange()} compares it with the note as it reads
 *   now, so any other change shows, whoever made it and with whatever. An older
 *   version drops the hash when it edits the note.
 * - A note without a hash was written before hashes were kept, or changed by
 *   such a version. It is a pass's own only when nothing hints at a change: its
 *   two times are equal and its file is no newer. A clone or a copy of such a
 *   note looks edited too: being wrong that way costs a stale note, being wrong
 *   the other way costs the user's words.
 * - {@see keep()} writes the note's file, byte for byte, under `replaced/` in
 *   the home store before it changes. The home directory is versioned
 *   ({@see MemoryHistory}); a repository's store is not, and is often ignored by
 *   the checkout's own git as well.
 */
final class AutoNotes
{
    /** The directory in the home store that holds the copies. */
    public const COPIES = 'replaced';

    private function __construct()
    {
    }

    /** Whether a pass wrote $entry and nobody changed it since. */
    public static function mayChange(MemoryEntry $entry, MemoryStore $store): bool
    {
        if (!\in_array(AutoMemoryConsolidator::TAG, $entry->tags(), true)) {
            return false;
        }
        if ($entry->autoHash() !== '') {
            return hash_equals(self::hashOf($entry), $entry->autoHash());
        }
        $modified = $entry->modifiedAt()->getTimestamp();
        if ($modified !== $entry->createdAt()->getTimestamp()) {
            return false;
        }
        $path = $store->notePath($entry->id());
        if ($path === null) {
            return false;
        }
        clearstatcache(true, $path);
        $written = @filemtime($path);

        // One write can cross a second between the time it records and the file's.
        return $written !== false && $written - $modified <= 1;
    }

    /** $entry as a pass writes it: tagged, with the hash {@see mayChange()} compares. */
    public static function sealed(MemoryEntry $entry): MemoryEntry
    {
        $entry = $entry->withTags(array_values(array_unique([...$entry->tags(), AutoMemoryConsolidator::TAG])));

        return $entry->withAutoHash(self::hashOf($entry));
    }

    /**
     * {@see sealed()} for the note $id a pass has just saved, off the file, so
     * the hash is of what a later read finds. A note this fails for is kept
     * without one.
     */
    public static function seal(string $id, MemoryWriter $writer): void
    {
        try {
            $located = $writer->locate($id);
            $located === null || $located[1]->update($id, self::sealed($located[0]));
        } catch (\Throwable) {
            // The note itself is saved. Without a hash it only stays harder to
            // change: {@see mayChange()} then wants proof that nobody touched it.
        }
    }

    /** $entry as a pass rewrites it. */
    public static function rewritten(MemoryEntry $entry, string $content): MemoryEntry
    {
        return self::sealed($entry->withContent($content)->withModifiedAt(new \DateTimeImmutable()));
    }

    /** All a person can change of a note: its text, and what the frontmatter says of it. */
    private static function hashOf(MemoryEntry $entry): string
    {
        return hash('sha256', serialize([trim($entry->content()), $entry->type(), $entry->scope(), $entry->when(), $entry->tags()]));
    }

    /** $entry after a person or the session's agent edited it: no pass may change it again. */
    public static function takenOver(MemoryEntry $entry): MemoryEntry
    {
        return $entry->withTags(array_values(array_diff($entry->tags(), [AutoMemoryConsolidator::TAG, DreamPass::TAG])))->withAutoHash('');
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
