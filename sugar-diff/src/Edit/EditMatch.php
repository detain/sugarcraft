<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Edit;

/**
 * What {@see EditMatcher} found for one `old_string`: which stage matched, the
 * text to replace and what to replace it with (both as the FILE spells them,
 * so a re-indented match carries the file's indentation), and how many times
 * that text occurs.
 *
 * $note is a sentence for the success message when the match was not exact,
 * so the model learns what was adjusted instead of believing its `old_string`
 * was right; null for an exact match.
 *
 * $offset is where a FUZZY match sits in the file: a fuzzy stage proves one
 * place, so the edit is applied at that place rather than by value (the same
 * bytes may also occur elsewhere, unmatched by the stage's rule). Null for an
 * exact match, which is applied by value under `replace_all`. The offset
 * domain is the BODY of the bytes {@see EditMatcher::match()} was given: a
 * leading UTF-8 BOM is stripped before matching, so $offset never counts the
 * mark's three bytes — $bomPresent records that state and applyTo() enforces
 * it.
 *
 * $refusal, when set, is a complete error message: the chain found something
 * and declines to apply it — several candidates at a fuzzy stage
 * ($count > 1, $lines naming where), or one candidate out of all proportion to
 * `old_string` ({@see EditMatcher::isDisproportionateMatch()}). A refused
 * match is evidence for that message, never an edit: applyTo() throws rather
 * than str_replacing the model's `old_string` over EVERY occurrence the
 * matcher refused.
 *
 * $bomPresent (sugar-diff-011) is whether the bytes given to
 * {@see EditMatcher::match()} opened with the UTF-8 BOM. The offset domain is
 * bound to the match instead of being a caller convention: applyTo() throws a
 * LogicException when handed bytes whose BOM presence mismatches the state it
 * matched, because a fuzzy offset carried across the domain lands three bytes
 * off the proven position.
 */
final readonly class EditMatch
{
    /**
     * @param list<int> $lines 1-based first line of each candidate, for refusals
     */
    public function __construct(
        public string $stage,
        public string $oldString,
        public string $newString,
        public int $count,
        public ?string $note = null,
        public ?int $offset = null,
        public ?string $refusal = null,
        public array $lines = [],
        public bool $bomPresent = false,
    ) {}

    public function isExact(): bool
    {
        return $this->stage === EditMatcher::STAGE_EXACT;
    }

    public function isRefused(): bool
    {
        return $this->refusal !== null;
    }

    /**
     * $content with this match applied: by value for an exact match (every
     * occurrence — the caller has already enforced uniqueness or `replace_all`),
     * at $offset for a fuzzy one — in the BOM domain the match was made in, so
     * a fuzzy match made against BOM-prefixed bytes re-applies to the stripped
     * body and puts the mark back.
     *
     * @throws \LogicException when this match was refused — the message names
     *         the refusal kind and carries the refusal sentence — or when
     *         $content's BOM presence mismatches $bomPresent
     */
    public function applyTo(string $content): string
    {
        if ($this->refusal !== null) {
            throw new \LogicException(sprintf(
                'cannot apply a refused %s match: %s',
                $this->count > 1 ? 'ambiguity' : 'disproportion',
                $this->refusal,
            ));
        }

        if ($this->bomPresent !== IndentShift::hasBom($content)) {
            throw new \LogicException(sprintf(
                'cannot apply a match made against %s bytes to %s bytes: the offset domain is the stripped body, '
                . 'so this match lands three bytes off in the other domain',
                $this->bomPresent ? 'BOM-prefixed' : 'BOM-less',
                IndentShift::hasBom($content) ? 'BOM-prefixed' : 'BOM-less',
            ));
        }

        if ($this->offset === null) {
            return str_replace($this->oldString, $this->newString, $content);
        }

        if (!$this->bomPresent) {
            return substr_replace($content, $this->newString, $this->offset, strlen($this->oldString));
        }

        return IndentShift::BOM . substr_replace(
            IndentShift::stripBom($content),
            $this->newString,
            $this->offset,
            strlen($this->oldString),
        );
    }
}
