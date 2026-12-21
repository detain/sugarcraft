<?php

declare(strict_types=1);

namespace SugarCraft\Diff;

use InvalidArgumentException;
use SugarCraft\Diff\Writer\UnifiedFormat;

/**
 * A computed unified diff between a "before" and an "after" side.
 *
 * `diff -u`/`git diff --no-color`-compatible engine: common-prefix/suffix
 * trimming followed by a classic O(n*m) LCS of whatever is left in the
 * middle — or, with {@see DiffOptions::withAlgorithm(DiffAlgorithm::Myers)},
 * the exact Myers walk, bounded by its own frontier-cell budget
 * ({@see DiffOptions::$maxMyersCells}) and falling back to the bounded LCS
 * path when that budget stops it ({@see Myers}) — grouped into context hunks
 * with `diff -u`'s hunk-joining rule
 * (two changed regions merge whenever their context windows touch, i.e. they
 * are separated by no more than `2 * contextLines + 1` op positions). The
 * cell budget of the LCS table is capped ({@see DiffOptions::$maxLcsCells})
 * and the Myers trace in frontier cells ({@see DiffOptions::$maxMyersCells}),
 * so a pathological scattered edit degrades to a valid — if non-minimal —
 * answer served by the bounded path instead of exhausting memory;
 * {@see self::degraded} reports when either bound fired. In practice, with the default budget an ordinary
 * few-hundred-line file whose edits sit far apart can still degrade, and the
 * caller — not the engine — decides whether to re-run with a bigger
 * {@see DiffOptions::withMaxLcsCells()}; {@see self::recomputed()} runs that
 * decision over the same inputs. Window sizing reads
 * {@see DiffOptions::$contextLines}, whose default
 * {@see DiffOptions::DEFAULT_CONTEXT_LINES} is THE constant consumers size
 * their context windows against — never a locally re-declared copy of it.
 *
 * Immutable value object: computed once, read many times. {@see self::$hunks}
 * is the RETAINED row model — numbered `Line` rows for the changed regions
 * plus context only; the op sequence survives as one packed byte per row, so
 * a one-line change in a huge file keeps hunk-sized state instead of one
 * `Line` per input row (sugar-diff-021). {@see self::lines()} materializes
 * the full raw line-mode sequence on demand (memoized after the first call),
 * and {@see self::unified()} renders the whole patch from the retained hunks
 * — like lines(), the render is memoized after its first call, so a TUI
 * re-reading the patch per frame pays the rebuild once (sugar-diff-019). A
 * LIST side is retained as passed and imploded only when a text-reading
 * surface is touched (sugar-diff-022).
 *
 * Mirrors candy-code/src/Tools/Concerns/BuildsUnifiedDiff.php — the trait
 * this library was extracted from, with the hardcoded constants widened
 * into {@see DiffOptions}.
 */
final class Diff
{
    /** Packed op-sequence byte codes: one byte per row of the line-mode walk. */
    private const K_EQUAL = "\x00";
    private const K_DELETE = "\x01";
    private const K_INSERT = "\x02";

    /**
     * @param list<Hunk>   $hunks  context-grouped rows for the changed regions
     * @param int          $beforeCount rows on the before side
     * @param int          $afterCount rows on the after side
     * @param string       $kinds  packed line-mode op sequence, one byte per row
     * @param string|list<string> $beforeSource before side kept AS PASSED: a raw
     *        string re-walked by lines() verbatim, or the validated list joined
     *        by materialize() at most once — never a second retained full copy
     *        for pure-array consumers (sugar-diff-022)
     * @param string|list<string> $afterSource after side, same lazy-join rule
     */
    private function __construct(
        public readonly array $hunks,
        public readonly DiffOptions $options,
        public readonly int $beforeCount,
        public readonly int $afterCount,
        public readonly bool $beforeHasFinalNewline,
        public readonly bool $afterHasFinalNewline,
        public readonly bool $degraded,
        private readonly string $kinds,
        private readonly string|array $beforeSource,
        private readonly string|array $afterSource,
    ) {}

    /** @var ?list<Line> memoized full row sequence for the lazy lines() accessor */
    private ?array $lineCache = null;

    /** @var ?string memoized hunk-only patch text for the lazy hunkText() accessor */
    private ?string $hunkTextCache = null;

    /** @var ?string memoized full patch text for the lazy unified() accessor */
    private ?string $unifiedCache = null;

    /** @var ?string the oldPath $unifiedCache was rendered for */
    private ?string $unifiedCacheOld = null;

    /** @var ?string the newPath $unifiedCache was rendered for (null stays distinct from empty) */
    private ?string $unifiedCacheNew = null;

    /** @var ?list<string> memoized row split for the lazy unifiedRows() accessor */
    private ?array $unifiedRowsCache = null;

    /** @var ?string the oldPath $unifiedRowsCache was split for */
    private ?string $unifiedRowsCacheOld = null;

    /** @var ?string the newPath $unifiedRowsCache was split for (null stays distinct from empty) */
    private ?string $unifiedRowsCacheNew = null;

    /**
     * Diff two sides. A `string` input is counted the way `git diff` counts
     * lines — a trailing newline terminates the last line rather than adding
     * an empty one; a `list<string>` input is read as pre-split lines, each
     * one exactly one line: an element carrying an interior `"\n"` (what
     * `file($path)` returns without FILE_IGNORE_NEW_LINES) is refused
     * fail-fast, because emitting it would produce a marker-less row that
     * breaks the patch for every reader. List sides are therefore always read
     * as terminated, and {@see DiffOptions::withNoNewlineAnnotation()} can only
     * annotate an unterminated end on STRING sides.
     *
     * @param string|list<string> $before
     * @param string|list<string> $after
     */
    public static function compute(string|array $before, string|array $after, ?DiffOptions $options = null): self
    {
        $options ??= DiffOptions::new();

        [$beforeLines, $beforeNewline] = self::parseSide($before, 'before');
        [$afterLines, $afterNewline] = self::parseSide($after, 'after');

        [$kinds, $degraded] = self::diffLines(
            $beforeLines,
            $afterLines,
            $options,
            // sugar-diff-022: with the annotation ON, a differing final-line
            // terminator is a change GNU renders as a delete/insert pair —
            // fold it into equality only while the annotation option is off
            // (byte-identical legacy path below).
            $options->noNewlineAnnotation && $beforeNewline !== $afterNewline,
        );
        $hunks = self::assemble($kinds, $beforeLines, $afterLines, $options);

        return new self(
            hunks: $hunks,
            options: $options,
            beforeCount: count($beforeLines),
            afterCount: count($afterLines),
            beforeHasFinalNewline: $beforeNewline,
            afterHasFinalNewline: $afterNewline,
            degraded: $degraded,
            kinds: $kinds,
            // sugar-diff-022: the side is retained as passed — a list is not
            // imploded here; joinSide runs inside materialize() at most once,
            // when a text-reading surface is first touched.
            beforeSource: $before,
            afterSource: $after,
        );
    }

    /**
     * Diff two raw texts — {@see self::compute()} on the `string` channel,
     * spelled at the call site: a trailing newline TERMINATES the last line
     * rather than adding an empty one, so `"a\nb\n"` is 2 lines here where
     * handing its bare `explode("\n")` result to the list channel counts 3.
     */
    public static function fromText(string $before, string $after, ?DiffOptions $options = null): self
    {
        return self::compute($before, $after, $options);
    }

    /**
     * Diff two pre-split line lists — {@see self::compute()} on the
     * `list<string>` channel, spelled at the call site: every element is
     * EXACTLY one line, so the trailing `''` a bare `explode("\n", "a\nb\n")`
     * leaves behind would be counted as a real third line where the text
     * channel counts 2 — hand in `file($p, FILE_IGNORE_NEW_LINES)` or
     * `explode($s, -1)` output, never the raw explode.
     *
     * @param list<string> $before
     * @param list<string> $after
     */
    public static function fromLines(array $before, array $after, ?DiffOptions $options = null): self
    {
        return self::compute($before, $after, $options);
    }

    /**
     * Re-run the engine over the SAME inputs under different options — the
     * offer behind {@see self::$degraded}: when the LCS cell budget fell
     * back to the delete-all/insert-all block, a widened
     * {@see DiffOptions::withMaxLcsCells()} — or, for a Myers walk stopped
     * on its frontier budget, a widened
     * {@see DiffOptions::withMaxMyersCells()} — re-computes through this
     * helper with no input re-plumbing. The fresh run carries its own `degraded`
     * fact (false once the budget suffices); null re-runs under the options
     * already in force.
     */
    public function recomputed(?DiffOptions $with = null): self
    {
        return self::compute($this->beforeSource, $this->afterSource, $with ?? $this->options);
    }

    /** Whether the two sides are equal under the active comparison options. */
    public function isEmpty(): bool
    {
        return $this->hunks === [];
    }

    /**
     * The full line-mode op sequence, in order, with 1-based old/new line
     * numbers per side — the derived half of the model. compute() retains
     * the hunk bodies, the packed op bytes and the sides as passed (a list
     * side stays a list); this walk joins a list side into raw text and
     * materializes one `Line` per input row on first call, returning the
     * memoized list thereafter. Consumers that render changed regions should read
     * {@see self::$hunks}; calling this on a huge diff costs what the old
     * eager model always cost.
     *
     * @return list<Line>
     */
    public function lines(): array
    {
        if ($this->lineCache === null) {
            $this->lineCache = $this->materialize();
        }

        return $this->lineCache;
    }

    /** Total added rows — counted on the packed op bytes, no materialization. */
    public function addedLines(): int
    {
        return substr_count($this->kinds, self::K_INSERT);
    }

    /** Total removed rows — counted on the packed op bytes, no materialization. */
    public function removedLines(): int
    {
        return substr_count($this->kinds, self::K_DELETE);
    }

    /**
     * The full `diff -u` text for this change: two header rows plus every
     * hunk. Returns '' when the sides are equal, exactly like the ported
     * `unifiedDiff()` — a caller can trust "no output" to mean "no change",
     * except under `devNullOnEmptySide`, where equal EMPTY sides emit the
     * creation label-pair envelope instead of '' (sugar-diff-003). The render
     * is memoized after its first call (sugar-diff-019); the memo
     * is keyed by its arguments, so a different label re-renders instead of
     * serving a stale header.
     */
    public function unified(string $oldPath, ?string $newPath = null): string
    {
        if ($this->unifiedCache === null || $this->unifiedCacheOld !== $oldPath || $this->unifiedCacheNew !== $newPath) {
            $this->unifiedCache = UnifiedFormat::write($this, $oldPath, $newPath);
            $this->unifiedCacheOld = $oldPath;
            $this->unifiedCacheNew = $newPath;
        }

        return $this->unifiedCache;
    }

    /**
     * {@see self::unified()} as rows: the patch text split on the newlines
     * it emitted — one entry per physical row, no trailing-'' phantom, []
     * for equal sides except under `devNullOnEmptySide`, where equal EMPTY
     * sides emit the creation label-pair rows — memoized per label pair on
     * top of the unified() render cache (sugar-diff-036).
     *
     * @return list<string>
     */
    public function unifiedRows(string $oldPath, ?string $newPath = null): array
    {
        if ($this->unifiedRowsCache === null || $this->unifiedRowsCacheOld !== $oldPath || $this->unifiedRowsCacheNew !== $newPath) {
            $text = $this->unified($oldPath, $newPath);
            $this->unifiedRowsCache = $text === '' ? [] : explode("\n", rtrim($text, "\n"));
            $this->unifiedRowsCacheOld = $oldPath;
            $this->unifiedRowsCacheNew = $newPath;
        }

        return $this->unifiedRowsCache;
    }

    /**
     * The patch text with caller-supplied header labels (no `a/`/`b/`
     * prefix, no `/dev/null` substitution) — every label still passes the
     * row-forgery guard. See {@see UnifiedFormat::writeWithLabels()}.
     */
    public function unifiedWithLabels(string $oldLabel, string $newLabel): string
    {
        return UnifiedFormat::writeWithLabels($this, $oldLabel, $newLabel);
    }

    /**
     * Every hunk's `@@` header and body without the `--- +++` file headers.
     * Memoized after the first call, exactly like {@see self::lines()}
     * (sugar-diff-019): the text is a pure function of the immutable model.
     */
    public function hunkText(): string
    {
        if ($this->hunkTextCache === null) {
            $this->hunkTextCache = UnifiedFormat::hunksOnly($this);
        }

        return $this->hunkTextCache;
    }

    /**
     * Rebuild the full numbered row sequence from the packed op bytes and the
     * raw sides. A list side is joined here — the only text-reading surface,
     * reached at most once because lines() memoizes this result — so the
     * joined string is a temporary and never a second retained copy
     * (sugar-diff-022).
     */
    private function materialize(): array
    {
        $beforeSource = is_string($this->beforeSource) ? $this->beforeSource : self::joinSide($this->beforeSource);
        $afterSource = is_string($this->afterSource) ? $this->afterSource : self::joinSide($this->afterSource);

        $lines = [];
        $oldPos = 0;
        $newPos = 0;
        $oldNumber = 0;
        $newNumber = 0;
        $count = strlen($this->kinds);

        for ($i = 0; $i < $count; $i++) {
            $code = $this->kinds[$i];

            if ($code === self::K_EQUAL) {
                $oldNumber++;
                $newNumber++;
                [$text, $oldPos] = self::sourceLine($beforeSource, $oldPos);
                // The row stands on both sides: the after-side cursor skips
                // it too (the fold may make the bytes differ — only the old
                // side's verbatim text is ever emitted).
                $newPos += strcspn($afterSource, "\n", $newPos) + 1;
                $lines[] = new Line(kind: LineKind::Equal, text: $text, oldNumber: $oldNumber, newNumber: $newNumber);
                continue;
            }

            if ($code === self::K_DELETE) {
                $oldNumber++;
                [$text, $oldPos] = self::sourceLine($beforeSource, $oldPos);
                $lines[] = new Line(kind: LineKind::Delete, text: $text, oldNumber: $oldNumber, newNumber: null);
                continue;
            }

            $newNumber++;
            [$text, $newPos] = self::sourceLine($afterSource, $newPos);
            $lines[] = new Line(kind: LineKind::Insert, text: $text, oldNumber: null, newNumber: $newNumber);
        }

        return $lines;
    }

    /**
     * One verbatim line of a raw side starting at $pos, plus the byte offset
     * after it. The newline is a separator, never part of the text — the
     * same reading parseSide's explode gives.
     *
     * @return array{0:string,1:int}
     */
    private static function sourceLine(string $source, int $pos): array
    {
        $length = strcspn($source, "\n", $pos);

        return [substr($source, $pos, $length), $pos + $length + 1];
    }

    /**
     * Re-join a validated list side into raw text so lines() can re-walk it
     * from one string (list sides are always read as newline-terminated).
     * Called from materialize() only — compute() no longer joins eagerly
     * (sugar-diff-022).
     *
     * @param list<string> $lines
     */
    private static function joinSide(array $lines): string
    {
        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * Parse one side into lines plus whether its last line was
     * newline-terminated. Fail-fast on anything that is not a clean string
     * list: a half-accepted array would corrupt the LCS input silently, and
     * an element carrying an interior newline would emit a row that breaks
     * the patch format for every reader downstream. The list-shape and
     * element-type refusals delegate to {@see BoundaryGuard} — the one
     * message family shared by every public entry point, messages kept
     * byte-identical here; only the embedded-newline refusal is side-
     * specific and stays below.
     *
     * @param string|list<string> $side
     * @param string $name which side this is, for the refusal message
     * @return array{0:list<string>,1:bool}
     */
    private static function parseSide(string|array $side, string $name): array
    {
        if (is_string($side)) {
            if ($side === '') {
                return [[], true];
            }

            $lines = explode("\n", $side);
            if (end($lines) === '') {
                array_pop($lines);

                return [$lines, true];
            }

            return [$lines, false];
        }

        $side = BoundaryGuard::strings($side, 'diff sides', "{$name} side");

        foreach ($side as $index => $line) {
            if (str_contains($line, "\n")) {
                // file()/explode() residue without FILE_IGNORE_NEW_LINES:
                // one element must mean one line. Accepting it would emit a
                // marker-less multi-line row the scan walk cannot re-count.
                throw new InvalidArgumentException(
                    "diff sides must contain only strings without an embedded newline;"
                    . " element {$index} of the {$name} side carries one"
                    . ' — one element must be one line: read with'
                    . ' file($path, FILE_IGNORE_NEW_LINES), or split with'
                    . ' explode($s, -1) / preg_split(..., PREG_SPLIT_NO_EMPTY)',
                );
            }
        }

        return [$side, true];
    }

    /**
     * Line-level diff: common-prefix/common-suffix trimming (cheap, and exact
     * for the localized edits this engine exists for) followed by an LCS
     * number-and-annotate pass. Returns the packed op-byte sequence (text is
     * never carried through the ops — numbering and hunk grouping happen in
     * {@see self::assemble()}, and the lazy rows come from the raw sides)
     * plus whether a bound fired: the middle too large for the LCS table
     * (delete-all/insert-all fallback), or — under the Myers algorithm —
     * the walk stopped on its frontier budget and fell back to the bounded
     * LCS path (sugar-diff-005).
     *
     * @param list<string> $old
     * @param list<string> $new
     * @param bool $terminatorMismatch the sides end with different newline
     *        facts under the no-newline-annotation option: the final row of the
     *        old side carries an unreachable comparison flag below, so every
     *        fold path (prefix, suffix, LCS) treats the EOF pair as an
     *        explicit delete/insert — GNU's `-c`/`+c` pair — while emitted
     *        text stays verbatim (sugar-diff-022).
     * @return array{0:string,1:bool}
     */
    private static function diffLines(array $old, array $new, DiffOptions $options, bool $terminatorMismatch = false): array
    {
        // The flag begins with "\n": no engine row can contain one (string
        // sides are split on it, list sides refuse it), so the marked row can
        // NEVER accidentally equal a row of the other side — and the "\x01"
        // anchor survives whitespace folding. Emission reads the raw sides,
        // never these copies.
        if ($terminatorMismatch && $old !== [] && $new !== []) {
            $old[count($old) - 1] .= "\n\x01";
        }

        $oldCount = count($old);
        $newCount = count($new);

        $prefix = 0;
        while ($prefix < $oldCount && $prefix < $newCount && self::linesMatch($old[$prefix], $new[$prefix], $options)) {
            $prefix++;
        }

        $suffix = 0;
        $maxSuffix = min($oldCount - $prefix, $newCount - $prefix);
        while (
            $suffix < $maxSuffix
            && self::linesMatch($old[$oldCount - 1 - $suffix], $new[$newCount - 1 - $suffix], $options)
        ) {
            $suffix++;
        }

        $oldMid = array_slice($old, $prefix, $oldCount - $prefix - $suffix);
        $newMid = array_slice($new, $prefix, $newCount - $prefix - $suffix);

        // Only a MIDDLE with rows on both sides is quadratic work; with one
        // side empty the table is linear, there is nothing to fall back to,
        // and a zero budget must not label untouched input "degraded". The
        // Myers engine carries its own frontier-cell bound ({@see Myers},
        // sugar-diff-005): a walk the budget stops falls through to the same
        // bounded LCS path below and reports the run degraded.
        $overLcsBudget = $oldMid !== []
            && $newMid !== []
            && (count($oldMid) + 1) * (count($newMid) + 1) > $options->maxLcsCells;

        $middle = null;
        $degraded = false;

        if ($options->algorithm === DiffAlgorithm::Myers) {
            $middle = Myers::kinds(
                self::fingerprints($oldMid, $options),
                self::fingerprints($newMid, $options),
                $options->maxMyersCells,
            );
            $degraded = $middle === null;
        }

        if ($middle === null) {
            // Pathological case (a scattered replace across a huge file, or
            // the walk the Myers budget just stopped): when the middle also
            // overflows the LCS table's budget, skip the O(n*m) table and
            // emit a correct, if non-minimal, delete-all/insert-all block
            // for the middle. The bound is the table lcsKinds actually
            // allocates — (n+1)*(m+1) cells, the padding row and column
            // included — not n*m. Within it the table answers exactly, so a
            // stopped Myers walk still gets a minimal script — from the
            // fallback engine, which is what `degraded` records.
            $degraded = $degraded || $overLcsBudget;
            $middle = $overLcsBudget
                ? str_repeat(self::K_DELETE, count($oldMid)) . str_repeat(self::K_INSERT, count($newMid))
                : self::lcsKinds($oldMid, $newMid, $options);
        }

        return [
            str_repeat(self::K_EQUAL, $prefix) . $middle . str_repeat(self::K_EQUAL, $suffix),
            $degraded,
        ];
    }

    /**
     * Classic O(n*m) longest-common-subsequence backtrack, turned into packed
     * equal/delete/insert op bytes. Ties break toward deleting the old side
     * first (`>=`), exactly as the ported implementation does, so
     * insertion-after-context shapes stay byte-identical.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @return string one op byte per emitted row
     */
    private static function lcsKinds(array $a, array $b, DiffOptions $options): string
    {
        $n = count($a);
        $m = count($b);

        if ($n === 0 && $m === 0) {
            return '';
        }

        $aKeys = self::fingerprints($a, $options);
        $bKeys = self::fingerprints($b, $options);

        // Flat cell array (stride m+1) instead of a list of rows: one fill,
        // integer indexing, the per-row `max()` and repeated $aKeys[$i] lookups
        // gone from the inner loop (sugar-diff-026). Cells and tie-break
        // semantics are the classic table's — `$down >= $right` prints the same
        // winner as max(), including on the equal tie that keeps deletes first.
        $stride = $m + 1;
        $dp = array_fill(0, ($n + 1) * $stride, 0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $row = $i * $stride;
            $below = $row + $stride;
            $aKey = $aKeys[$i];
            for ($j = $m - 1; $j >= 0; $j--) {
                if ($aKey === $bKeys[$j]) {
                    $dp[$row + $j] = $dp[$below + $j + 1] + 1;
                } else {
                    $down = $dp[$below + $j];
                    $right = $dp[$row + $j + 1];
                    $dp[$row + $j] = $down >= $right ? $down : $right;
                }
            }
        }

        $kinds = '';
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($aKeys[$i] === $bKeys[$j]) {
                $kinds .= self::K_EQUAL;
                $i++;
                $j++;
            } else {
                $down = $dp[($i + 1) * $stride + $j];
                $right = $dp[$i * $stride + $j + 1];
                if ($down >= $right) {
                    $kinds .= self::K_DELETE;
                    $i++;
                } else {
                    $kinds .= self::K_INSERT;
                    $j++;
                }
            }
        }

        return $kinds . str_repeat(self::K_DELETE, $n - $i) . str_repeat(self::K_INSERT, $m - $j);
    }

    /**
     * Compare two lines under the active options: exact byte equality by
     * default; whitespace-blind and/or case-folded when asked. The fold only
     * ever gates equality — emitted text stays verbatim.
     */
    private static function linesMatch(string $old, string $new, DiffOptions $options): bool
    {
        // Raw equality is fold equality under every option — pay the fold only
        // on a miss (sugar-diff-029).
        if ($old === $new) {
            return true;
        }

        if (!$options->ignoreWhitespace && !$options->ignoreCase) {
            return false;
        }

        return self::fingerprint($old, $options) === self::fingerprint($new, $options);
    }

    /** @param list<string> $lines @return list<string> */
    private static function fingerprints(array $lines, DiffOptions $options): array
    {
        if (!$options->ignoreWhitespace && !$options->ignoreCase) {
            return $lines;
        }

        return array_map(static fn (string $line): string => self::fingerprint($line, $options), $lines);
    }

    private static function fingerprint(string $line, DiffOptions $options): string
    {
        $folded = $line;

        if ($options->ignoreWhitespace) {
            // preg_replace with /u returns NULL on a subject that is not valid
            // UTF-8 (a binary-diff line, a Latin-1 file read as UTF-8). Casting
            // that NULL to '' would fold EVERY malformed line to the same
            // fingerprint and silently judge distinct content Equal — a diff
            // that hides real changes. Fail over to the byte-wise pattern,
            // which cannot fail: it folds ASCII whitespace and leaves the
            // malformed bytes intact, so distinct lines stay distinct.
            $stripped = preg_replace('/\s+/u', '', $folded);
            $folded = $stripped ?? (string) preg_replace('/\s+/', '', $folded);
        }

        if ($options->ignoreCase) {
            // Same failure class as the whitespace leg: mb_strtolower maps
            // every byte it cannot decode to '?', so two lines differing only
            // in WHICH invalid byte they carry (b"\xFF" vs b"\xFE") would fold
            // to one fingerprint and a real change would vanish. Fold with
            // Unicode casing only when the subject is valid UTF-8; otherwise
            // fall back to the byte-wise ASCII fold, which leaves every
            // undecodable byte intact and distinct.
            $folded = mb_check_encoding($folded, 'UTF-8')
                ? mb_strtolower($folded, 'UTF-8')
                : strtolower($folded);
        }

        return $folded;
    }

    /**
     * Group the changed op runs into hunks and materialize their rows: two
     * changed regions join whenever their context windows touch — separated by
     * no more than `2 * contextLines + 1` positions — matching `diff -u`'s
     * hunk merging. Each window's anchor is the walk's own counter state at
     * its first row (what the old full-size $oldAnchors/$newAnchors arrays
     * held), derived on the fly — only the group starts are ever read, and
     * the groups are walked in order.
     *
     * @param string       $kinds packed op bytes, one per row
     * @param list<string> $beforeLines
     * @param list<string> $afterLines
     * @return list<Hunk>
     */
    private static function assemble(string $kinds, array $beforeLines, array $afterLines, DiffOptions $options): array
    {
        $n = strlen($kinds);
        $changed = [];
        for ($i = 0; $i < $n; $i++) {
            if ($kinds[$i] !== self::K_EQUAL) {
                $changed[] = $i;
            }
        }

        if ($changed === []) {
            return [];
        }

        $context = $options->contextLines;
        $groups = [];
        $groupStart = $changed[0];
        $groupEnd = $changed[0];
        for ($k = 1, $count = count($changed); $k < $count; $k++) {
            if ($changed[$k] - $groupEnd <= $context * 2 + 1) {
                $groupEnd = $changed[$k];
            } else {
                $groups[] = [$groupStart, $groupEnd];
                $groupStart = $changed[$k];
                $groupEnd = $changed[$k];
            }
        }
        $groups[] = [$groupStart, $groupEnd];

        $hunks = [];
        $walk = 0;
        $oldIdx = 0;
        $newIdx = 0;
        // sugar-diff-001: presentation shift for both number columns; 0 keeps
        // every header and row number byte-identical to the ported engine.
        $oldOff = $options->oldOffset;
        $newOff = $options->newOffset;

        foreach ($groups as [$groupStart, $groupEnd]) {
            $start = max(0, $groupStart - $context);
            $end = min($n - 1, $groupEnd + $context);

            while ($walk < $start) {
                if ($kinds[$walk] !== self::K_INSERT) {
                    $oldIdx++;
                }
                if ($kinds[$walk] !== self::K_DELETE) {
                    $newIdx++;
                }
                $walk++;
            }
            $oldAnchor = $oldIdx + 1;
            $newAnchor = $newIdx + 1;

            $oldLen = 0;
            $newLen = 0;
            $body = [];
            while ($walk <= $end) {
                $code = $kinds[$walk];
                if ($code === self::K_DELETE) {
                    $body[] = new Line(
                        kind: LineKind::Delete,
                        text: $beforeLines[$oldIdx],
                        oldNumber: $oldIdx + 1 + $oldOff,
                        newNumber: null,
                    );
                    $oldIdx++;
                    $oldLen++;
                } elseif ($code === self::K_INSERT) {
                    $body[] = new Line(
                        kind: LineKind::Insert,
                        text: $afterLines[$newIdx],
                        oldNumber: null,
                        newNumber: $newIdx + 1 + $newOff,
                    );
                    $newIdx++;
                    $newLen++;
                } else {
                    $body[] = new Line(
                        kind: LineKind::Equal,
                        text: $beforeLines[$oldIdx],
                        oldNumber: $oldIdx + 1 + $oldOff,
                        newNumber: $newIdx + 1 + $newOff,
                    );
                    $oldIdx++;
                    $newIdx++;
                    $oldLen++;
                    $newLen++;
                }
                $walk++;
            }

            // A zero-length side anchors at the line the hunk sits AFTER
            // (line 0 before the first line), the GNU `diff -U0` rule —
            // verified against the /usr/bin/diff oracle 2026-10-07 and pinned
            // by tests/GnuHunkHeaderParityTest.php. The anchors above hold the
            // counter STATE at the first row, i.e. one past the preceding line
            // when the hunk opens on an insertion, hence the -1.
            $hunks[] = new Hunk(
                oldStart: $oldLen === 0 ? max(0, $oldAnchor + $oldOff - 1) : $oldAnchor + $oldOff,
                oldLines: $oldLen,
                newStart: $newLen === 0 ? max(0, $newAnchor + $newOff - 1) : $newAnchor + $newOff,
                newLines: $newLen,
                lines: $body,
            );
        }

        return $hunks;
    }
}
