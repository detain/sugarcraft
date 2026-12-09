<?php

declare(strict_types=1);

namespace SugarCraft\Diff;

/**
 * Immutable knob-set for {@see Diff::compute()} and the unified writer.
 *
 * Every `with*()` returns a new instance; the receiver never changes. Defaults
 * reproduce the ported candy-code engine: three context lines, exact
 * comparison, no `\ No newline at end of file` markers, real path labels
 * (never `/dev/null`) on both header rows, and the {@see DiffAlgorithm::Lcs}
 * middle alignment.
 *
 * One deliberate divergence from the ported engine: hunk headers are
 * GNU-faithful — zero-length sides anchor at the preceding line and
 * single-line ranges drop their `,1` count — so a hunk that IS triggered
 * is `patch`-tool-compatible. Hunk BODIES and grouping remain
 * byte-for-byte, which (by default, annotation OFF) includes the ported
 * blindness to a final-line terminator difference: enable
 * {@see self::withNoNewlineAnnotation()} for the GNU pair rendering that makes
 * such a change visible and applicable.
 *
 * Mirrors the hardcoded behaviour of
 * candy-code/src/Tools/Concerns/BuildsUnifiedDiff.php
 * (`CONTEXT_LINES = 3`, `MAX_LCS_CELLS = 250_000`, exact `===` line
 * comparison, annotation-free output) widened from constants into options.
 */
final class DiffOptions
{
    /** Lines of unchanged context shown around each hunk, matching `diff -u`'s default. */
    public const DEFAULT_CONTEXT_LINES = 3;

    /**
     * Guard against the O(n*m) LCS table on a huge scattered edit —
     * common-prefix/suffix trimming only shrinks the middle region for a
     * *localized* change — past this many cells the engine falls back to a
     * non-minimal but still-valid delete-all/insert-all block instead of
     * hanging (the computed {@see Diff::$degraded} flag reports when). The
     * budget counts the table's real footprint — (n+1)*(m+1) cells, padding
     * row and column included. This default is part of the memory contract
     * of every consumer that diffs interactively; widening it is a
     * breaking change for them, narrowing it trades minimality for time.
     */
    public const DEFAULT_MAX_LCS_CELLS = 250_000;

    private function __construct(
        public readonly int $contextLines,
        public readonly int $maxLcsCells,
        public readonly bool $ignoreWhitespace,
        public readonly bool $ignoreCase,
        public readonly bool $noNewlineAnnotation,
        public readonly bool $devNullOnEmptySide,
        public readonly int $oldOffset,
        public readonly int $newOffset,
        public readonly DiffAlgorithm $algorithm,
    ) {}

    /** The faithful-port defaults: 3 context lines, exact comparison, plain headers, the bounded LCS table. */
    public static function new(): self
    {
        return new self(
            contextLines: self::DEFAULT_CONTEXT_LINES,
            maxLcsCells: self::DEFAULT_MAX_LCS_CELLS,
            ignoreWhitespace: false,
            ignoreCase: false,
            noNewlineAnnotation: false,
            devNullOnEmptySide: false,
            oldOffset: 0,
            newOffset: 0,
            algorithm: DiffAlgorithm::Lcs,
        );
    }

    /** Unchanged-context window per hunk; negative requests clamp to 0. */
    public function withContextLines(int $lines): self
    {
        return $this->mutate(['contextLines' => max(0, $lines)]);
    }

    /** LCS-table cell budget; negative requests clamp to 0 (always fall back). */
    public function withMaxLcsCells(int $cells): self
    {
        return $this->mutate(['maxLcsCells' => max(0, $cells)]);
    }

    /**
     * Which engine aligns the trimmed middle. {@see DiffAlgorithm::Lcs}
     * (the default) keeps the ported bounded-table contract, degraded block
     * included; {@see DiffAlgorithm::Myers} always returns a shortest edit
     * script and never sets {@see Diff::$degraded}, at the trace-memory
     * cost documented on {@see DiffAlgorithm}. The choice changes nothing
     * outside the middle alignment: trimming, grouping, headers, and
     * annotation remain the shared machinery.
     */
    public function withAlgorithm(DiffAlgorithm $algorithm): self
    {
        return $this->mutate(['algorithm' => $algorithm]);
    }

    /**
     * Treat lines equal when their whitespace-stripped forms match (emitted
     * text keeps original bytes). "Whitespace" is every `\s` match —
     * Unicode-aware on valid UTF-8 (NBSP and U+2028 fold away alongside CR),
     * byte-wise ASCII whitespace only on the malformed-UTF-8 failover — so
     * this is deliberately stronger than git's `--strip-trailing-cr`: a CRLF
     * file compares equal to its LF form line by line, and interior runs of
     * tabs/spaces vanish from the comparison (not from the output).
     */
    public function withIgnoreWhitespace(bool $ignore = true): self
    {
        return $this->mutate(['ignoreWhitespace' => $ignore]);
    }

    /** Compare lines case-insensitively (emitted text keeps the old-side bytes). */
    public function withIgnoreCase(bool $ignore = true): self
    {
        return $this->mutate(['ignoreCase' => $ignore]);
    }

    /**
     * Annotate rows that sit at an unterminated end-of-file with
     * `\ No newline at end of file`, and — with it on — treat a differing
     * final-line terminator as a change: the boundary line renders GNU's
     * `-c` / `+c` pair with the annotation under the unterminated side,
     * `patch`-faithful (sugar-diff-022). Only meaningful for STRING sides of
     * {@see Diff::compute()} — a `list<string>` side is always read as
     * terminated (elements may not carry newlines at all), so no row on it
     * can ever sit at an unterminated end and this annotation stays inert.
     */
    public function withNoNewlineAnnotation(bool $on = true): self
    {
        return $this->mutate(['noNewlineAnnotation' => $on]);
    }

    /** Label an empty side's header row `/dev/null` (git's new/deleted-file shape). */
    public function withDevNullOnEmptySide(bool $on = true): self
    {
        return $this->mutate(['devNullOnEmptySide' => $on]);
    }

    /**
     * Shift every old-side number (hunk headers and row line numbers alike)
     * by this many lines; negative requests clamp to 0. Lets a consumer
     * present a hunk as living further down a file — the relocation the
     * candy-code diff window used to do by regexing the private `@@` grammar
     * — without the grammar ever leaving the library (sugar-diff-001).
     */
    public function withOldOffset(int $lines): self
    {
        return $this->mutate(['oldOffset' => max(0, $lines)]);
    }

    /** Shift every new-side number by this many lines; negative requests clamp to 0. */
    public function withNewOffset(int $lines): self
    {
        return $this->mutate(['newOffset' => max(0, $lines)]);
    }

    /** @param array{contextLines?:int,maxLcsCells?:int,ignoreWhitespace?:bool,ignoreCase?:bool,noNewlineAnnotation?:bool,devNullOnEmptySide?:bool,oldOffset?:int,newOffset?:int,algorithm?:DiffAlgorithm} $changes */
    private function mutate(array $changes = []): self
    {
        return new self(
            contextLines: $changes['contextLines'] ?? $this->contextLines,
            maxLcsCells: $changes['maxLcsCells'] ?? $this->maxLcsCells,
            ignoreWhitespace: $changes['ignoreWhitespace'] ?? $this->ignoreWhitespace,
            ignoreCase: $changes['ignoreCase'] ?? $this->ignoreCase,
            noNewlineAnnotation: $changes['noNewlineAnnotation'] ?? $this->noNewlineAnnotation,
            devNullOnEmptySide: $changes['devNullOnEmptySide'] ?? $this->devNullOnEmptySide,
            oldOffset: $changes['oldOffset'] ?? $this->oldOffset,
            newOffset: $changes['newOffset'] ?? $this->newOffset,
            algorithm: $changes['algorithm'] ?? $this->algorithm,
        );
    }
}
