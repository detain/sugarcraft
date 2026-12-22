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
 * - WHEN IT IS NOT SURE, THEY ARE TWO NOTES. A correction uses nearly all the
 *   words of the note it corrects, so two notes are never one when their
 *   numbers, their names (paths, identifiers) or the words that turn or limit a
 *   statement differ ({@see marksOf()}): "never push", "limited to 32", "after
 *   the suite". The words are English; a note in another language is protected
 *   by its numbers, names and the threshold alone.
 * - A MATCH IS A QUESTION, NEVER A REASON TO OVERWRITE. Another subject, a
 *   number spelled out or the opposite verb pass that test as well. So a match
 *   only makes the `Memory` tool name the note and ask for a forced save; an
 *   automatic pass asks for the very text alone ({@see holds()}).
 * - The threshold is high on purpose. A false match costs the model a second
 *   call; a missed one costs a line. Pairs that say one thing in different words sit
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

    /** Words that turn a statement around or say how far it goes. */
    private const LIMITS = [
        'no', 'not', 'never', 'none', 'nor', 'neither', 'without', 'except', 'unless', 'until', 'instead', 'rather',
        'always', 'only', 'just', 'solely', 'some', 'any', 'most', 'least', 'more', 'less', 'over', 'under', 'than',
        'before', 'after', 'during', 'while', 'when', 'if', 'on', 'off', 'from', 'longer', 'still', 'yet', 'already',
        'first', 'last', 'may', 'might', 'can', 'should', 'optional', 'optionally', 'prefer', 'avoid',
        'enable', 'enabled', 'disable', 'disabled', 'allow', 'allowed', 'deny', 'denied', 'forbid', 'forbidden',
        'true', 'false', 'on-demand', 'opt-in', 'opt-out',
    ];

    /**
     * @param array<string, array{entry: MemoryEntry, text: string, words: array<string, true>, marks: array{list<string>, list<string>, list<string>}}> $notes by id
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

    /** Whether a note of $scope has the very text of $content, letter case and spacing aside. */
    public function holds(string $content, string $scope): bool
    {
        return $this->exact($content, $scope) !== null;
    }

    /** The note of $scope that $content repeats, the closest one, or null. */
    public function closest(string $content, string $scope): ?MemoryEntry
    {
        $exact = $this->exact($content, $scope);
        if ($exact !== null) {
            return $exact;
        }
        $words = self::wordsOf($content);
        $marks = self::marksOf($content);
        $closest = null;
        $best = 0.0;
        foreach ($this->notes as $note) {
            if ($note['entry']->scope() !== $scope || $note['entry']->type() === 'intent') {
                continue;
            }
            if ($note['marks'] !== $marks || min(\count($words), \count($note['words'])) < self::MIN_WORDS) {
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

    private function exact(string $content, string $scope): ?MemoryEntry
    {
        $text = self::normalized($content);
        foreach ($this->notes as $note) {
            if ($note['text'] === $text && $note['entry']->scope() === $scope && $note['entry']->type() !== 'intent') {
                return $note['entry'];
            }
        }

        return null;
    }

    /** @return array{entry: MemoryEntry, text: string, words: array<string, true>, marks: array{list<string>, list<string>, list<string>}} */
    private static function prepared(MemoryEntry $entry): array
    {
        $content = $entry->content();

        return ['entry' => $entry, 'text' => self::normalized($content), 'words' => self::wordsOf($content), 'marks' => self::marksOf($content)];
    }

    /**
     * What must agree for two notes to say the same: the numbers in order, the
     * names, and each turning or limiting word with the word after it, in order,
     * so "tabs, not spaces" and "spaces, not tabs" are two notes.
     *
     * @return array{list<string>, list<string>, list<string>}
     */
    private static function marksOf(string $content): array
    {
        $plain = preg_replace(['/[’ʼ]/u', '/\bcannot\b/iu', "/n't\\b/iu"], ["'", 'can not', ' not'], $content) ?? $content;
        preg_match_all('~[\p{L}\p{N}_]+(?:[-./:,\\\\][\p{L}\p{N}_]+)*~u', $plain, $m);
        $tokens = $m[0];
        $numbers = $names = $limits = [];
        foreach ($tokens as $i => $token) {
            $word = mb_strtolower($token);
            if (preg_match('/\p{N}/u', $token) === 1) {
                $numbers[] = $word;
            } elseif (preg_match('~[-_./:\\\\]|\p{Ll}\p{Lu}~u', $token) === 1) {
                $names[$word] = $word;
            }
            if (\in_array($word, self::LIMITS, true)) {
                $limits[] = $word . ' ' . mb_strtolower($tokens[$i + 1] ?? '');
            }
        }
        sort($names, \SORT_STRING);

        return [$numbers, $names, $limits];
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
