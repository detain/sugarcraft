<?php

declare(strict_types=1);

namespace SugarCraft\Readline;

/**
 * The line editor's whole state: the text and the caret inside it.
 *
 * This is the single owner of single-line editing law in SugarCraft. Every
 * edit a readline-style prompt performs — insert, backspace, delete, kill,
 * word motion — is an operation here, so the echo/backspace/word-motion
 * rules live once instead of inlined across prompts and modes. Value-object
 * style like the rest of the library: operations return a NEW LineBuffer
 * (or, for no-ops, the same instance) and never mutate a handed-out one, so
 * immutable prompts can keep one as their state field safely through
 * clone-on-write.
 *
 * The rules mirror GNU readline's line-state behavior (cf. the readline(3)
 * editing vocabulary): the caret counts CHARACTERS (UTF-8 codepoints via
 * mbstring), never bytes; deletions clamp to the text edges; a kill-at-edge
 * or delete-under-an-empty-spot is a no-op that hands back the same value.
 * Word motion follows the `C-w` family's word definition: a character is a
 * word character when it matches `[a-zA-Z0-9_\p{L}]` — the ASCII fast path
 * plus \p{L} so Latin-1 and other Unicode letters count as words. Modes and
 * prompts layer history, completion, search, undo, and rendering on top;
 * none of that lives here.
 *
 * Original to SugarCraft: upstream Go (charmbracelet) keeps this state as
 * unexported fields of its prompt types rather than a named class; the
 * library-first plan (P2-11L, decision D7) makes it an owned, consumable
 * surface so text fields in sugar-forms and beyond share one editor.
 */
final class LineBuffer
{
    /**
     * @param string $text  the line's content
     * @param int    $caret caret offset in characters, already clamped
     */
    private function __construct(
        private readonly string $text,
        private readonly int $caret,
    ) {
    }

    /** An empty line with the caret at home. */
    public static function empty(): self
    {
        return new self('', 0);
    }

    /**
     * Wrap a text/caret pair, clamping the caret into the text. A null caret
     * parks at the end of the line (the "append" convention prompts use
     * when they replace content wholesale).
     */
    public static function of(string $text, ?int $caret = null): self
    {
        $length = self::charCount($text);
        $position = $caret ?? $length;

        return new self($text, max(0, min($position, $length)));
    }

    public function text(): string
    {
        return $this->text;
    }

    /** @return int caret offset in characters, not bytes */
    public function caret(): int
    {
        return $this->caret;
    }

    public function length(): int
    {
        return self::charCount($this->text);
    }

    public function isEmpty(): bool
    {
        return $this->text === '';
    }

    /** Splice characters in at the caret and advance past them. */
    public function insert(string $chars): self
    {
        return new self(
            self::sliceChars($this->text, 0, $this->caret) . $chars . self::sliceChars($this->text, $this->caret),
            $this->caret + self::charCount($chars),
        );
    }

    /** Alias used by paste paths: the splice law is identical. */
    public function insertText(string $chars): self
    {
        return $this->insert($chars);
    }

    /** Backspace: delete the character left of the caret; at 0 it is a no-op. */
    public function backspace(): self
    {
        if ($this->caret === 0) {
            return $this;
        }

        return new self(
            self::sliceChars($this->text, 0, $this->caret - 1) . self::sliceChars($this->text, $this->caret),
            $this->caret - 1,
        );
    }

    /** Delete: remove the character under the caret; at end-of-line a no-op. */
    public function deleteUnder(): self
    {
        if ($this->caret >= $this->length()) {
            return $this;
        }

        return new self(
            self::sliceChars($this->text, 0, $this->caret) . self::sliceChars($this->text, $this->caret + 1),
            $this->caret,
        );
    }

    /** Kill backwards (Ctrl-U): everything before the caret, caret to 0. */
    public function killBefore(): self
    {
        if ($this->caret === 0) {
            return $this;
        }

        return new self(self::sliceChars($this->text, $this->caret), 0);
    }

    /** Kill forwards (Ctrl-K): everything from the caret on, caret stays. */
    public function killAfter(): self
    {
        if ($this->caret >= $this->length()) {
            return $this;
        }

        return new self(self::sliceChars($this->text, 0, $this->caret), $this->caret);
    }

    /**
     * Delete [from, to) in one atomic cut, clamping to the line edges. An
     * empty or inverted range hands back the same instance; the caret lands
     * at the cut's start (readline's `C-w` family convention, which keeps a
     * single undo snapshot per call).
     */
    public function deleteRange(int $from, int $to): self
    {
        $length = $this->length();
        $start = max(0, min($from, $length));
        $end = max(0, min($to, $length));
        if ($end <= $start) {
            return $this;
        }

        return new self(
            self::sliceChars($this->text, 0, $start) . self::sliceChars($this->text, $end),
            $start,
        );
    }

    /** Move the caret to a position, clamped into the line. */
    public function caretTo(int $position): self
    {
        $clamped = max(0, min($position, $this->length()));
        if ($clamped === $this->caret) {
            return $this;
        }

        return new self($this->text, $clamped);
    }

    /** Move the caret by a signed delta, clamped into the line. */
    public function move(int $delta): self
    {
        return $this->caretTo($this->caret + $delta);
    }

    /**
     * Walk the `w`/`W`/`D`-family forward motion: skip the word (or run of
     * non-word characters) the caret starts inside, then land on the first
     * character of the next token. At end-of-line the position is unchanged.
     */
    public function wordForwardTarget(): int
    {
        return self::wordForwardTargetFrom($this->text, $this->caret);
    }

    /**
     * Walk the `b`/`B` backward motion: from the caret, step back over any
     * non-word run, then over the word characters that remain, landing on
     * the first character of the previous token.
     */
    public function wordBackwardTarget(): int
    {
        return self::wordBackwardTargetFrom($this->text, $this->caret);
    }

    /**
     * The `C-w` cut boundary: walk left from the caret over non-word
     * characters, then over the word characters ahead of them. Deleting
     * [killWordStart, caret) removes exactly one "word" under readline's
     * definition.
     */
    public function killWordStart(): int
    {
        return self::wordBackwardTargetFrom($this->text, $this->caret);
    }

    /** The caret-inclusive end bound of a forward word cut. */
    public function wordForwardEnd(): int
    {
        return self::wordForwardTargetFrom($this->text, $this->caret);
    }

    public static function charCount(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    public static function sliceChars(string $text, int $start, ?int $length = null): string
    {
        return $length === null
            ? mb_substr($text, $start, null, 'UTF-8')
            : mb_substr($text, $start, $length, 'UTF-8');
    }

    /**
     * The single word-character law (see class docblock). An out-of-range
     * position is NOT a word character — the walkers rely on the caller's
     * bounds checks, exactly as the per-copy edits they replace did.
     */
    public static function isWordChar(string $text, int $position): bool
    {
        $char = mb_substr($text, $position, 1, 'UTF-8');

        return $char !== '' && preg_match('/[a-zA-Z0-9_\p{L}]/u', $char) === 1;
    }

    /** Pure walker form for hosts that hold text/caret loosely (modes). */
    public static function wordForwardTargetFrom(string $text, int $caret): int
    {
        $length = self::charCount($text);
        if ($caret >= $length) {
            return $caret;
        }

        $position = $caret;
        while ($position < $length && self::isWordChar($text, $position)) {
            $position++;
        }
        while ($position < $length && !self::isWordChar($text, $position)) {
            $position++;
        }

        return $position;
    }

    /** Pure backward walker form (also the `C-w` cut boundary). */
    public static function wordBackwardTargetFrom(string $text, int $caret): int
    {
        if ($caret <= 0) {
            return 0;
        }

        $position = $caret;
        while ($position > 0 && !self::isWordChar($text, $position - 1)) {
            $position--;
        }
        while ($position > 0 && self::isWordChar($text, $position - 1)) {
            $position--;
        }

        return $position;
    }
}
