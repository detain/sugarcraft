<?php

declare(strict_types=1);

namespace SugarCraft\Diff;

/**
 * Immutable knob-set for {@see Diff::compute()} and the unified writer.
 *
 * Every `with*()` returns a new instance; the receiver never changes. Defaults
 * reproduce the ported candy-code engine: three context lines, exact
 * comparison, no `\ No newline at end of file` markers, a real path label on
 * both header rows, and the {@see DiffAlgorithm::Lcs} middle alignment.
 *
 * "Faithful" there means faithful to the PORTED ENGINE, not to GNU: `diff -u`
 * and `git diff` never emit a dev-null-free creation header — they label the
 * absent side `/dev/null` — so the default `--- a/f` over an all-inserts hunk
 * asserts an old file that never existed. Measured on git 2.43 the apply
 * binaries still RESCUE that shape (a `@@ -0,0` range makes `git apply`
 * create the target, and GNU patch takes an absent target as empty), so the
 * divergence is in the header's claim, not in every tool's acceptance of it.
 * {@see self::gitStyle()} is the bundle that emits git's own bytes;
 * {@see self::new()} keeps the ported ones, because re-cutting a published
 * default breaks every consumer that parses today's output — an owner call,
 * not a bug fix (sugar-diff-003).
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

    /**
     * Frontier-cell budget for the {@see DiffAlgorithm::Myers} walk — the
     * Myers companion of {@see self::DEFAULT_MAX_LCS_CELLS}
     * (sugar-diff-005). The walk retains one frontier cell per diagonal
     * touched per edit step, so its trace grows with the square of the edit
     * distance; past this many retained cells the walk stops and
     * {@see Diff::compute()} answers the run through the bounded LCS path
     * with {@see Diff::$degraded} set. The number is a measured sweep point:
     * a disjoint 2000-vs-2000-line middle — the largest input the suite's
     * correctness probes keep on the exact Myers path — completes at edit
     * distance D = 4000 and retains (D+1)(D+2)/2 = 8,006,001 cells
     * (measured 440 MiB peak), while a disjoint 3000-vs-3000 middle would
     * retain 18,007,001 cells and exhausts PHP's 1 GiB limit (the
     * sugar-diff-005 fatal). The default sits between the two: every corpus
     * input that passes today still walks exact, and the 3000-vs-3000 class
     * degrades instead of dying, capping the trace near 10M cells
     * (measured ~570 MiB peak) — under the fatal threshold.
     */
    public const DEFAULT_MAX_MYERS_CELLS = 10_000_000;

    private function __construct(
        public readonly int $contextLines,
        public readonly int $maxLcsCells,
        public readonly int $maxMyersCells,
        public readonly bool $ignoreWhitespace,
        public readonly bool $ignoreCase,
        public readonly bool $noNewlineAnnotation,
        public readonly bool $devNullOnEmptySide,
        public readonly bool $labelPrefix,
        public readonly int $oldOffset,
        public readonly int $newOffset,
        public readonly DiffAlgorithm $algorithm,
    ) {}

    /**
     * The ported engine's defaults: 3 context lines, exact comparison, plain
     * `a/`/`b/` labels on both header rows, the bounded LCS table. Faithful to
     * candy-code, not to GNU — a creation header that omits `/dev/null` is a
     * shape `diff -u` never prints; see {@see self::gitStyle()}
     * (sugar-diff-003).
     */
    public static function new(): self
    {
        return new self(
            contextLines: self::DEFAULT_CONTEXT_LINES,
            maxLcsCells: self::DEFAULT_MAX_LCS_CELLS,
            maxMyersCells: self::DEFAULT_MAX_MYERS_CELLS,
            ignoreWhitespace: false,
            ignoreCase: false,
            noNewlineAnnotation: false,
            devNullOnEmptySide: false,
            labelPrefix: true,
            oldOffset: 0,
            newOffset: 0,
            algorithm: DiffAlgorithm::Lcs,
        );
    }

    /**
     * The git-apply-shaped bundle: `/dev/null` on an empty side, the `a/`/`b/`
     * label prefix, and the 3 context lines `diff -u` defaults to — the label
     * knobs a consumer needs set to emit a patch `git apply` and
     * `/usr/bin/patch` accept for a created or deleted file (sugar-diff-003).
     * Everything else rides the ported defaults on purpose: the bundle is
     * about HEADER LABELS, so it leaves the alignment engine, the cell
     * budgets and the offsets alone — and it leaves the `\ No newline at end
     * of file` annotation off, because that one changes hunk BODIES; a patch
     * of an unterminated file chains
     * {@see self::withNoNewlineAnnotation()} onto this.
     *
     * This factory is ADDITIVE: {@see self::new()} still answers the ported
     * bytes. Flipping the published default would rewrite the header rows of
     * every consumer that parses today's output; the finding's dated-README
     * alternative (flip it and note the date) is the owner's BC call and stays
     * parked as the Phase-5 decision row it is.
     */
    public static function gitStyle(): self
    {
        return new self(
            contextLines: self::DEFAULT_CONTEXT_LINES,
            maxLcsCells: self::DEFAULT_MAX_LCS_CELLS,
            maxMyersCells: self::DEFAULT_MAX_MYERS_CELLS,
            ignoreWhitespace: false,
            ignoreCase: false,
            noNewlineAnnotation: false,
            devNullOnEmptySide: true,
            labelPrefix: true,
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

    /**
     * Cell budget for the {@see DiffAlgorithm::Lcs} table — the default
     * engine, whose quadratic table this caps (negative requests clamp to 0:
     * always fall back to the delete-all/insert-all block). It is NOT inert
     * under {@see DiffAlgorithm::Myers}: since sugar-diff-005 a Myers walk
     * stopped by {@see self::$maxMyersCells} answers through this bounded
     * LCS path, so under Myers the knob decides the SHAPE of that fallback —
     * the real table when the middle fits within it, the
     * delete-all/insert-all block when it does not. The Myers walk's own
     * frontier bound is {@see self::withMaxMyersCells()}.
     */
    public function withMaxLcsCells(int $cells): self
    {
        return $this->mutate(['maxLcsCells' => max(0, $cells)]);
    }

    /**
     * Myers frontier-cell budget (the companion of
     * {@see self::withMaxLcsCells()}: that one bounds the LCS table, this
     * one bounds the Myers trace). Past the budget the walk stops and the
     * run falls back to the bounded LCS path, reported degraded
     * (sugar-diff-005); negative requests clamp to 0 (a middle with rows on
     * both sides always falls back).
     */
    public function withMaxMyersCells(int $cells): self
    {
        return $this->mutate(['maxMyersCells' => max(0, $cells)]);
    }

    /**
     * Which engine aligns the trimmed middle. {@see DiffAlgorithm::Lcs}
     * (the default) keeps the ported bounded-table contract, degraded block
     * included; {@see DiffAlgorithm::Myers} returns a shortest edit script
     * while its frontier trace stays inside
     * {@see self::$maxMyersCells} — once the budget stops the walk, the run
     * falls back to the bounded LCS path and sets {@see Diff::$degraded}
     * (sugar-diff-005), at the trace-memory cost documented on
     * {@see DiffAlgorithm}. The choice changes nothing outside the middle
     * alignment: trimming, grouping, headers, and annotation remain the
     * shared machinery.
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

    /**
     * Label an empty side's header row `/dev/null` (git's new/deleted-file
     * shape). Off — the default — BOTH rows carry a real path, the ported
     * engine's behavior, so a creation patch names an old file that never
     * existed. A `/dev/null` row never takes the `a/`/`b/` prefix either way.
     */
    public function withDevNullOnEmptySide(bool $on = true): self
    {
        return $this->mutate(['devNullOnEmptySide' => $on]);
    }

    /**
     * Bake git's `a/` / `b/` prefix into the header labels (on: the default,
     * and what every consumer parsing today's bytes expects). Off, the writer
     * emits the bare paths it was handed — the missing middle setting between
     * the baked pair and
     * {@see \SugarCraft\Diff\Writer\UnifiedFormat::writeWithLabels()}'s
     * fully-formed labels, so a caller that must NOT dress a path up (an
     * absolute path outside its jail) configures the policy instead of
     * re-implementing it (sugar-diff-037). Labels only: the `/dev/null`
     * substitution, the quoting and every hunk byte stay put.
     */
    public function withLabelPrefix(bool $on = true): self
    {
        return $this->mutate(['labelPrefix' => $on]);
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

    /** @param array{contextLines?:int,maxLcsCells?:int,maxMyersCells?:int,ignoreWhitespace?:bool,ignoreCase?:bool,noNewlineAnnotation?:bool,devNullOnEmptySide?:bool,labelPrefix?:bool,oldOffset?:int,newOffset?:int,algorithm?:DiffAlgorithm} $changes */
    private function mutate(array $changes = []): self
    {
        return new self(
            contextLines: $changes['contextLines'] ?? $this->contextLines,
            maxLcsCells: $changes['maxLcsCells'] ?? $this->maxLcsCells,
            maxMyersCells: $changes['maxMyersCells'] ?? $this->maxMyersCells,
            ignoreWhitespace: $changes['ignoreWhitespace'] ?? $this->ignoreWhitespace,
            ignoreCase: $changes['ignoreCase'] ?? $this->ignoreCase,
            noNewlineAnnotation: $changes['noNewlineAnnotation'] ?? $this->noNewlineAnnotation,
            devNullOnEmptySide: $changes['devNullOnEmptySide'] ?? $this->devNullOnEmptySide,
            labelPrefix: $changes['labelPrefix'] ?? $this->labelPrefix,
            oldOffset: $changes['oldOffset'] ?? $this->oldOffset,
            newOffset: $changes['newOffset'] ?? $this->newOffset,
            algorithm: $changes['algorithm'] ?? $this->algorithm,
        );
    }
}
