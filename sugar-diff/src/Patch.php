<?php

declare(strict_types=1);

namespace SugarCraft\Diff;

use OutOfRangeException;
use SugarCraft\Diff\Reader\UnifiedScan;

/**
 * A parsed unified diff, selectable per hunk.
 *
 * Splits a raw unified diff into hunks with the file-header section each
 * hunk belongs to, so a caller can produce a standalone, git-applyable
 * patch for one hunk at a time — the per-hunk staging shape the candy-git
 * viewer drove by hand (its hunk cursor over a pre-split line list). The
 * hunk-header grammar is the one {@see Reader\UnifiedScan} declares, and
 * a hunk closes exactly when its declared old/new counts are spent; a
 * hunk that closes early (truncated capture, beheaded tail) is flagged by
 * {@see self::truncated()} so staging callers can refuse it.
 *
 * Contract (candy-git-073): a patch with no hunks renders the EMPTY
 * string — a header-only diff has nothing to apply, and emitting the
 * header alone would hand git-apply a two-line no-op at best.
 *
 * {@see self::toPatch()} on the full object rebuilds the input bytes;
 * selection via {@see self::hunk()} carries the section header with it,
 * so every selection is self-contained.
 *
 * The parse also numbers the rows it consumed, so
 * {@see self::hunkRanges()} and {@see self::sectionRanges()} answer "which
 * rows is hunk 2?" from the structure that is already stored — no second
 * pass over the text (sugar-diff-014).
 */
final class Patch
{
    /**
     * Row windows of the hunks, in parse order — derived in the constructor
     * from the stored counts, never from a re-scan of the text.
     *
     * @var list<array{from: int, to: int}>
     */
    private readonly array $hunkRanges;

    /**
     * Row windows of the file-header sections, indexed by section.
     *
     * @var list<array{from: int, to: int}>
     */
    private readonly array $sectionRanges;

    /**
     * @param list<list<string>> $sections file-header sections (preamble first)
     * @param list<array{section: int, body: list<string>, incomplete: bool}> $hunks
     */
    private function __construct(
        private readonly array $sections,
        private readonly array $hunks,
    ) {
        [$this->hunkRanges, $this->sectionRanges] = self::walkRanges($sections, $hunks);
    }

    /**
     * Parse a raw unified diff (string or pre-split list of lines).
     *
     * A list is guarded at the door by {@see BoundaryGuard}: a keyed array
     * is refused instead of being silently index-ignored, and a non-string
     * element names the patch input and its row index instead of crashing
     * deep inside {@see Reader\UnifiedScan::isHunkHeader()}.
     *
     * A single trailing newline is not a line of the diff, and at most
     * one trailing empty element is dropped — the same exactly-one pop
     * {@see Reader\UnifiedScan::rowsOf()} applies — so both shapes of the
     * same bytes parse identically and an empty elided-context row at EOF
     * survives. Content rows are the unified
     * prefixes (' ', '+', '-' and the blank-line shorthand for elided
     * context); a '\' row is the no-newline annotation and consumes no
     * budget, matching what {@see Reader\UnifiedScan} declares.
     */
    public static function fromRaw(string|array $lines): self
    {
        $rows = \is_string($lines)
            ? \explode("\n", $lines)
            : BoundaryGuard::strings($lines, 'patch rows', 'patch input');
        // At most one trailing '' is dropped: the artifact of the final
        // newline, exactly the single pop Reader\UnifiedScan::rowsOf()
        // does. An empty row before it is real elided context (the
        // blank-line shorthand) and must survive.
        if ($rows !== [] && $rows[\count($rows) - 1] === '') {
            \array_pop($rows);
        }

        /** @var list<list<string>> $sections */
        $sections = [[]];
        /** @var list<array{section: int, body: list<string>, incomplete: bool}> $hunks */
        $hunks = [];

        $pending = [];
        $current = null;
        $oldLeft = 0;
        $newLeft = 0;
        /** @var array<int, string>|null $headerGroups capture set of the current header row */
        $headerGroups = null;

        foreach ($rows as $row) {
            // The 8.9 ms/14k-rows mostly-not-header win of the `@@` pre-gate
            // now covers this scanner too (sugar-diff-020): one grammar,
            // one gate, and each header row matches at most once per parse.
            if (UnifiedScan::isHunkHeader($row, $headerGroups)) {
                if ($current !== null) {
                    self::closeHunk($hunks, $current, $oldLeft, $newLeft);
                }
                if ($pending !== []) {
                    $sections[] = $pending;
                    $pending = [];
                }
                $current = ['section' => \count($sections) - 1, 'body' => [$row]];
                $oldLeft = self::declared($headerGroups, 2, 1);
                $newLeft = self::declared($headerGroups, 4, 1);

                continue;
            }

            if ($current === null) {
                if ($hunks === [] && $pending === []) {
                    // Before the first hunk: preamble bytes, kept verbatim.
                    $sections[0][] = $row;
                } else {
                    // Between hunks: these rows are the next section's file
                    // header (or trailing junk) and belong to $pending, not
                    // to the preamble — the next header flushes them.
                    $pending[] = $row;
                }

                continue;
            }

            $first = $row === '' ? ' ' : $row[0];
            if ($first === ' ' && $oldLeft > 0 && $newLeft > 0) {
                --$oldLeft;
                --$newLeft;
                $current['body'][] = $row;

                continue;
            }
            if ($first === '-' && $oldLeft > 0) {
                --$oldLeft;
                $current['body'][] = $row;

                continue;
            }
            if ($first === '+' && $newLeft > 0) {
                --$newLeft;
                $current['body'][] = $row;

                continue;
            }
            if ($first === '\\') {
                $current['body'][] = $row;

                continue;
            }

            // Anything else closes this hunk and starts a new section,
            // fail-closed exactly like Reader\UnifiedScan ends a hunk on
            // an unclaimed marker.
            self::closeHunk($hunks, $current, $oldLeft, $newLeft);
            $pending[] = $row;
        }

        if ($current !== null) {
            self::closeHunk($hunks, $current, $oldLeft, $newLeft);
        }

        if ($pending !== []) {
            $sections[] = $pending;
        }

        return new self($sections, $hunks);
    }

    /**
     * Number of hunks this patch carries.
     */
    public function hunks(): int
    {
        return \count($this->hunks);
    }

    /**
     * Select one hunk, carried with the file-header section it was parsed under.
     *
     * @throws OutOfRangeException when the index is outside the parsed hunks
     */
    public function hunk(int $index): self
    {
        if ($index < 0 || $index >= \count($this->hunks)) {
            throw new OutOfRangeException("Patch has {$this->hunks()} hunk(s); index {$index} is out of range");
        }

        return new self($this->sections, [$this->hunks[$index]]);
    }

    /**
     * The row window each hunk occupies in this patch's own rows.
     *
     * `from` is the `@@` header row and `to` the last row the parser claimed
     * into that hunk — both 0-based and inclusive, one entry per hunk in
     * parse order. For a patch straight off {@see self::fromRaw()} the row
     * space is the raw input, the same rows
     * {@see Reader\UnifiedScan::rowsOf()} produces, so a viewer can put a
     * cursor on a hunk without re-running the header grammar over the text.
     * A {@see self::hunk()} selection runs the same walk over what IT holds
     * — every section it carried out of the parent, then its one hunk — so
     * the numbers describe this object's own structure and never an offset
     * into bytes it no longer has; read the parent for the raw-input answer.
     *
     * A hunk closed by a row it could not claim ends its window BEFORE that
     * row, so a {@see self::truncated()} hunk still reports exactly the rows
     * it carries: the window is where the bytes are, not where the header
     * promised they would be.
     *
     * @return list<array{from: int, to: int}>
     */
    public function hunkRanges(): array
    {
        return $this->hunkRanges;
    }

    /**
     * The row window of each file-header section, in section order (the
     * preamble first) — the same indexing {@see self::toPatch()} reads.
     *
     * A section carrying no rows (the empty preamble of a patch whose first
     * row is already a `@@` header, or trailing junk that never reached a
     * header) reports the zero-width span `to = from - 1` at the position it
     * holds in the row space.
     *
     * @return list<array{from: int, to: int}>
     */
    public function sectionRanges(): array
    {
        return $this->sectionRanges;
    }

    /**
     * Whether ANY hunk closed with declared counts still unspent.
     *
     * A beheaded tail (truncated capture) reads exactly like one whose
     * body never arrived; either way the hunk is not a complete change
     * and a staging caller must not treat it as one. The flag is an
     * ANY-hunk aggregate, not a last-hunk verdict: a mid-patch
     * under-spent hunk stays reported even when the tail closed whole.
     *
     * {@see self::toPatch()} keeps the declared header over the short
     * body of a truncated hunk, so shipping a flagged patch republishes
     * an inflated `@@ -1,5 +1,3 @@`; {@see self::truncatedHunks()} names
     * the offenders, and per-hunk {@see self::hunk()} reports its own.
     */
    public function truncated(): bool
    {
        return $this->truncatedHunks() !== [];
    }

    /**
     * Indices of the hunks that closed with declared counts still unspent.
     *
     * @return list<int>
     */
    public function truncatedHunks(): array
    {
        $indices = [];
        foreach ($this->hunks as $index => $hunk) {
            if ($hunk['incomplete']) {
                $indices[] = $index;
            }
        }

        return $indices;
    }

    /**
     * Render the (selected) hunks as a standalone patch.
     *
     * Each section header appears at most once and only before a hunk
     * that lives under it; hunks with no hunks at all render '' (the
     * candy-git-073 law). Output always ends with a newline.
     */
    public function toPatch(): string
    {
        if ($this->hunks === []) {
            return '';
        }

        $out = '';
        $emitted = -1;
        foreach ($this->hunks as $hunk) {
            if ($hunk['section'] !== $emitted) {
                $emitted = $hunk['section'];
                if ($this->sections[$emitted] !== []) {
                    $out .= \implode("\n", $this->sections[$emitted]) . "\n";
                }
            }
            $out .= \implode("\n", $hunk['body']) . "\n";
        }

        return $out;
    }

    /**
     * Number the stored structure's row windows in one pass over its counts.
     *
     * The parse lays rows out as `section, the hunks under it, next section,
     * its hunks, ...`: a section is flushed at the header that opens the
     * first hunk under it, and a hunk's section index never runs backwards
     * along the hunk list. Walking the hunks in order and emitting each
     * section the moment a hunk needs it therefore reproduces the input
     * order exactly, and touches nothing but the counts of arrays the
     * object already holds.
     *
     * @param list<list<string>> $sections
     * @param list<array{section: int, body: list<string>, incomplete: bool}> $hunks
     * @return array{list<array{from: int, to: int}>, list<array{from: int, to: int}>}
     */
    private static function walkRanges(array $sections, array $hunks): array
    {
        $hunkRanges = [];
        $sectionRanges = [];
        $pos = 0;
        $emitted = -1;

        foreach ($hunks as $hunk) {
            while ($emitted < $hunk['section']) {
                $emitted++;
                $len = \count($sections[$emitted]);
                $sectionRanges[$emitted] = ['from' => $pos, 'to' => $pos + $len - 1];
                $pos += $len;
            }

            $len = \count($hunk['body']);
            $hunkRanges[] = ['from' => $pos, 'to' => $pos + $len - 1];
            $pos += $len;
        }

        // A hunk-less section is always the last one: trailing rows flushed
        // after the final hunk closed.
        while ($emitted < \count($sections) - 1) {
            $emitted++;
            $len = \count($sections[$emitted]);
            $sectionRanges[$emitted] = ['from' => $pos, 'to' => $pos + $len - 1];
            $pos += $len;
        }

        return [$hunkRanges, $sectionRanges];
    }

    /**
     * Declared count from a header row's capture set: elided ",N" means
     * one line. The groups ride in from the single
     * {@see UnifiedScan::isHunkHeader()} gate match (sugar-diff-020) — a
     * trailing non-participating group is absent, not empty, hence the
     * `?? ''`.
     *
     * @param array<int, string>|null $groups
     */
    private static function declared(?array $groups, int $group, int $fallback): int
    {
        return ($groups[$group] ?? '') === '' ? $fallback : (int) $groups[$group];
    }

    /**
     * @param list<array{section: int, body: list<string>, incomplete: bool}> $hunks
     * @param array{section: int, body: list<string>}|null $current
     */
    private static function closeHunk(array &$hunks, ?array &$current, int $oldLeft, int $newLeft): void
    {
        if ($current === null) {
            return;
        }

        $hunks[] = [
            'section' => $current['section'],
            'body' => $current['body'],
            'incomplete' => $oldLeft > 0 || $newLeft > 0,
        ];
        $current = null;
    }
}
