<?php

declare(strict_types=1);

namespace SugarCraft\Code\Memory;

/**
 * Finds the note a new one would repeat, before it is saved.
 *
 * Two writers cover the same work (the model's own `Memory` calls and the
 * automatic passes), and each rewords what it saves, so comparing whole texts
 * let the same fact in several times. Here two notes are compared by the
 * content words they share.
 *
 * - The threshold is high on purpose. A false match refuses a fact that is new;
 *   a missed one costs a line. Pairs that say one thing in different words sit
 *   well below it, and are left to a writer that can read them.
 * - A short note is compared by its whole text only: "lint with composer lint"
 *   and "test with composer test" share most of their few words.
 * - A standing intent is never compared: the same text under another trigger is
 *   another intent.
 *
 * The word sets are kept, so checking several notes reads the store once.
 */
final readonly class NoteSimilarity
{
    /** The share of all their content words two notes have in common to count as one. */
    public const THRESHOLD = 0.5;

    /** Fewer distinct content words than this in either note: whole text only. */
    public const MIN_WORDS = 6;

    /**
     * @param array<string, array{entry: MemoryEntry, text: string, words: array<string, true>}> $notes by id
     */
    private function __construct(private array $notes)
    {
    }

    /** @param iterable<MemoryEntry> $entries the notes to compare with */
    public static function over(iterable $entries): self
    {
        $notes = [];
        foreach ($entries as $entry) {
            $notes[$entry->id()] ??= self::prepared($entry);
        }

        return new self($notes);
    }

    /** The same notes and $entry, in place of the one with its id. */
    public function with(MemoryEntry $entry): self
    {
        return new self([$entry->id() => self::prepared($entry)] + $this->notes);
    }

    /** The note of $scope that $content repeats, the closest one, or null. */
    public function closest(string $content, string $scope): ?MemoryEntry
    {
        $text = self::normalized($content);
        $words = self::wordsOf($content);
        $closest = null;
        $best = 0.0;
        foreach ($this->notes as $note) {
            if ($note['entry']->scope() !== $scope || $note['entry']->type() === 'intent') {
                continue;
            }
            if ($note['text'] === $text) {
                return $note['entry'];
            }
            if (min(\count($words), \count($note['words'])) < self::MIN_WORDS) {
                continue;
            }
            $overlap = \count(array_intersect_key($words, $note['words'])) / \count($words + $note['words']);
            if ($overlap >= self::THRESHOLD && $overlap > $best) {
                $best = $overlap;
                $closest = $note['entry'];
            }
        }

        return $closest;
    }

    /** @return array{entry: MemoryEntry, text: string, words: array<string, true>} */
    private static function prepared(MemoryEntry $entry): array
    {
        return ['entry' => $entry, 'text' => self::normalized($entry->content()), 'words' => self::wordsOf($entry->content())];
    }

    /** @return array<string, true> */
    private static function wordsOf(string $content): array
    {
        return array_fill_keys(HybridMemoryRanker::queryTerms($content), true);
    }

    private static function normalized(string $content): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($content)) ?? $content);
    }
}
