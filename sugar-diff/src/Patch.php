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
 */
final class Patch
{
    /**
     * @param list<list<string>> $sections file-header sections (preamble first)
     * @param list<array{section: int, body: list<string>, incomplete: bool}> $hunks
     */
    private function __construct(
        private readonly array $sections,
        private readonly array $hunks,
    ) {
    }

    /**
     * Parse a raw unified diff (string or pre-split list of lines).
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
        $rows = \is_string($lines) ? \explode("\n", $lines) : $lines;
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
