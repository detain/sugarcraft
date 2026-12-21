<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Reader;

use SugarCraft\Diff\Writer\UnifiedFormat;
use SugarCraft\Diff\BoundaryGuard;

/**
 * Walks an already-rendered unified diff and tells a viewer which line of
 * which file each row points at — the region/hunk model any renderer (or
 * patch tool) can use to number rows without owning the counting rules.
 * The candy-code gutter mirrors these rules and now delegates its scan
 * half here ({@see ScannedLine}): numbering, file-header verdicts and
 * hunk recognition ride {@see self::lines()} and
 * {@see self::isHunkHeader()}; only the fixed-width gutter formatting
 * stays app-side (D1a fold — landed on both sides).
 *
 * Counters come from each `@@ -a,b +c,d @@` header and advance the way
 * `diff -u` counts: context advances both sides, `-` advances old, `+`
 * advances new. The DECLARED counts are honoured, not just the starts: a
 * hunk closes when its `b`/`d` budgets run out, and a row that would
 * consume an exhausted side ends the hunk and is reported outside it
 * (fail-closed — guessing where the text resynchronised would renumber
 * every row below the corruption with confident wrong numbers, the exact
 * failure the gutter's docblock warns about). This is what keeps a
 * trailing `-- ` signature, an `Only in A:` note, or a second file's
 * header from being counted as context of the hunk that ended above them.
 *
 * A row before the first hunk header — and any file header, which is how a
 * second file starts inside a multi-file diff — resets the walk, otherwise
 * the leading `-`/`+` of a header would count as an edit and desynchronise
 * everything below it. File headers recognised: `diff ` (git's
 * `diff --git ` and recursive GNU `diff -ru ` output — a plain single-pair
 * `diff -u` prints no such line, so those files are keyed off the `--- `/
 * `+++ ` pair), `index `, and out-of-hunk `--- `/`+++ `.
 *
 * `--- `/`+++ ` are ambiguous — they are also exactly what a deleted
 * `-- users table` (SQL/Lua/Haskell line comment) or an added `++ i` row
 * reads as once the marker column is prepended. Inside an open hunk the
 * content reading wins; that is safe because every real header starts a
 * fresh file, which GNU/git place after the previous hunk's declared rows.
 *
 * Within an open hunk every row must carry a marker: `' '`, `''` (a context
 * row whose single trailing space was stripped in transit, common enough
 * that treating it as anything else desynchronises the hunk), `'-'`, `'+'`,
 * or `'\'`. Any other leading character is corruption — the hunk ends and
 * the row is reported outside it, rather than being silently numbered as
 * context.
 *
 * A hunk claiming to start past {@see MAX_LINE_NUMBER_DIGITS} is recognised
 * but left unnumbered. The cap is deliberately conservative: on 64-bit PHP a
 * 10-to-18-digit literal casts exactly and `(int)` only saturates to
 * PHP_INT_MAX at 19 digits — and a saturated counter then promotes to float
 * at the first `++` and dies downstream in any later formatting. Declining
 * beats printing a number the walk cannot vouch for, and stopping the walk
 * beats bleeding the previous hunk's counters through. The cap gates the two START fields only; the declared
 * COUNTS are safe without it because they are decremented toward zero and
 * never incremented, so even a clamped PHP_INT_MAX budget can only mean
 * "open until the next header" — it cannot print a number.
 *
 * Row input is `string` or `list<string>` with NO newline refusal: unlike a
 * `Diff::compute()` side (whose `parseSide()` rejects an embedded `"\n"`), a
 * passed row may carry a newline and is reported verbatim as that row's
 * text — a `--- a\n+++ forged` element reads as one ordinary row. This walk
 * has no re-emit path, so a host that prints scanned text owns sanitising
 * its own channel. The list shape is enforced at the door: a keyed array or
 * a non-string element is refused by {@see \SugarCraft\Diff\BoundaryGuard}
 * naming the scan input and the row index, instead of crashing mid-walk in
 * `str_starts_with`.
 *
 * This walk is what candy-code's `Tui\DiffGutter.php` used to carry as
 * `number()` / `isFileHeader()` / `numberable()` — the D1a fold deleted
 * that private copy and points the gutter here instead (see the
 * delegation note on {@see ScannedLine}).
 */
final class UnifiedScan
{
    /**
     * Largest `@@` start line this will number; bigger hunks are left
     * unnumbered. A digit CAP on the value with leading zeros stripped
     * (`strlen(ltrim($raw, '0'))`) — not a threshold: `000000001` is the
     * number 1 and is numbered normally.
     */
    public const MAX_LINE_NUMBER_DIGITS = 9;

    /**
     * The one `@@ -a,b +c,d @@` hunk-header pattern the walk matches — and
     * the single source behind {@see self::isHunkHeader()}, so a consumer
     * can recognise the boundary the walk recognises without owning a
     * second, drift-prone copy of the regex. Since sugar-diff-020 the
     * claim is total inside this package: `Patch`'s byte-duplicate copy
     * was deleted and its parse loop gates through
     * {@see self::isHunkHeader()}.
     */
    private const HUNK_HEADER_PATTERN = '/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/';

    private function __construct()
    {
    }

    /**
     * @param string|list<string> $diff raw unified-diff text or its rows
     * @return list<ScannedLine> one per input row
     */
    public static function lines(string|array $diff): array
    {
        return self::classify($diff, true);
    }

    /**
     * Which rows are file headers rather than diff content, under exactly the
     * rule {@see isFileHeader()} documents — and exactly the rule
     * {@see self::lines()} walks. One pass over the rows, no `ScannedLine`
     * allocated (sugar-diff-025 leg B: this used to re-invocate the whole
     * scan and map it).
     *
     * @param string|list<string> $diff
     * @return list<bool>
     */
    public static function fileHeaders(string|array $diff): array
    {
        return self::classify($diff, false);
    }

    /**
     * The raw label pair of the file header the row at `$index` belongs to
     * — the text the walk already classifies but never handed back
     * (sugar-diff-012): `['old' => ..., 'new' => ...]`, each side the text
     * after its `--- `/`+++ ` marker exactly as emitted — still prefixed,
     * still C-quoted. `$index` may be either member of the pair; the
     * answer is the pair.
     *
     * The pairing honours the walk's own verdicts: only two consecutive
     * rows the classifier saw as FileHeader — a `--- ` at `$i` and a `+++ `
     * at `$i + 1` — make a pair. Inside an open hunk the content reading
     * wins (class docblock), so an `--- users table` delete carries no
     * label; a `diff `/`index ` header row carries no pair either; and a
     * half pair recovers nothing rather than fabricating the missing side.
     *
     * Consumers hold the answer to "which file is this row in?" without
     * hand-parsing the marker column (the `substr($row, 6)` shape
     * `candy-code`'s `CheckpointDiff` carries today). Feed each side to
     * {@see self::labelPath()} for the path it names.
     *
     * One full classification pass per call, header bools only — the same
     * one-pass door {@see self::fileHeaders()} publishes (sugar-diff-025
     * leg B); no `ScannedLine` is allocated for it.
     *
     * @param string|list<string> $diff raw unified-diff text or its rows
     * @param int $index row index into the scan of $diff (rowsOf() alignment)
     * @return ?array{old: string, new: string} null when the row is not
     *              part of a `--- `/`+++ ` label pair
     */
    public static function fileLabel(string|array $diff, int $index): ?array
    {
        $rows = is_string($diff)
            ? self::rowsOf($diff)
            : BoundaryGuard::strings($diff, 'diff rows', 'unified scan input');

        if (!isset($rows[$index])) {
            return null;
        }

        $isHeader = self::fileHeaders($diff);

        // Try $index as the `--- ` row, then as the `+++ ` row of the pair.
        foreach ([$index, $index - 1] as $i) {
            if ($i < 0 || !isset($rows[$i], $rows[$i + 1])) {
                continue;
            }

            if (
                ($isHeader[$i] ?? false)
                && ($isHeader[$i + 1] ?? false)
                && str_starts_with($rows[$i], '--- ')
                && str_starts_with($rows[$i + 1], '+++ ')
            ) {
                return [
                    'old' => substr($rows[$i], 4),
                    'new' => substr($rows[$i + 1], 4),
                ];
            }
        }

        return null;
    }

    /**
     * The path a {@see self::fileLabel()} side names — unquote first (the
     * writer bakes the `a/`/`b/` prefix INSIDE the quotes, so quoting
     * wraps the whole label), then drop one leading `a/` or `b/`, the
     * prefix-on shape {@see \SugarCraft\Diff\Writer\UnifiedFormat::write()}
     * emits by default (sugar-diff-012).
     *
     * `/dev/null` comes back unchanged: it is not a path but git's token
     * for "this side has no file" — the creation/deletion envelope the
     * writer emits under `withDevNullOnEmptySide()`. There is no path
     * behind it to recover; a consumer that must tell the token from a
     * path compares against it.
     *
     * Two limits inherited from the label grammar, not invented here:
     *  - the default prefix-on policy renders an absolute path with a
     *    doubled slash (`a/` + `/etc/passwd` = `a//etc/passwd`); the
     *    recovery is still exact (`/etc/passwd`), and the artifact lives
     *    in what the writer bakes — {@see \SugarCraft\Diff\DiffOptions::withLabelPrefix()}
     *    is the knob that never emits it (sugar-diff-037).
     *  - stripping is by shape, so a label written with the prefix OFF
     *    whose path genuinely starts with `a/` or `b/` is
     *    indistinguishable from a prefixed one. Callers who emit bare
     *    paths under their own policy recover with
     *    {@see \SugarCraft\Diff\Writer\UnifiedFormat::unquotePath()} alone.
     *
     * @throws InvalidArgumentException (through unquotePath) when the label
     *                                  is not a shape the writer can emit
     */
    public static function labelPath(string $label): string
    {
        $path = UnifiedFormat::unquotePath($label);

        if ($path === '/dev/null') {
            return $path;
        }

        foreach (['a/', 'b/'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return substr($path, 2);
            }
        }

        return $path;
    }

    /**
     * The one state machine behind both public shapes: hunk accounting and
     * the header verdicts are identical by construction, and header-only
     * hosts pay bools, not boxed rows.
     *
     * @return list<ScannedLine>|list<bool>
     */
    private static function classify(string|array $diff, bool $materialize): array
    {
        $rows = is_string($diff)
            ? self::rowsOf($diff)
            : BoundaryGuard::strings($diff, 'diff rows', 'unified scan input');

        $inHunk = false;
        $old = 0;
        $new = 0;
        $oldLeft = 0;
        $newLeft = 0;
        $out = [];

        foreach ($rows as $line) {
            // Cheap two-char gate before the regex: the pattern can only hit
            // rows starting '@@', and real patches are overwhelmingly content
            // rows (sugar-diff-025 leg A — exact same verdict, less preg work).
            if ($line !== '' && $line[0] === '@' && ($line[1] ?? '') === '@'
                && preg_match(self::HUNK_HEADER_PATTERN, $line, $m) === 1
            ) {
                // Matched with an unbounded \d+ on purpose: the header has to
                // be RECOGNISED even when its numbers are absurd, or the rows
                // after it get counted as context. Only the numbering opts
                // out. See MAX_LINE_NUMBER_DIGITS.
                $numberable = self::numberable($m[1]) && self::numberable($m[3]);
                $inHunk = $numberable;
                $old = $numberable ? (int) $m[1] : 0;
                $new = $numberable ? (int) $m[3] : 0;
                // An elided count is the number 1: GNU omits `,1` from
                // headers, so `@@ -1 +1 @@` declares one line per side.
                // (`preg_match` leaves a skipped interior group as '', which
                // `?? '1'` would NOT catch — hence the explicit empty test.)
                $oldLeft = $numberable ? self::declaredCount($m[2] ?? '') : 0;
                $newLeft = $numberable ? self::declaredCount($m[4] ?? '') : 0;
                $out[] = $materialize
                    ? new ScannedLine(null, null, false, ScanRowKind::HunkHeader)
                    : false;
                continue;
            }

            if (self::isFileHeader($line, $inHunk)) {
                $inHunk = false;
                $out[] = $materialize
                    ? new ScannedLine(null, null, true, ScanRowKind::FileHeader)
                    : true;
                continue;
            }

            // "\ No newline at end of file" annotates the line above it and
            // occupies no line of either file — checked BEFORE the
            // outside-hunk bail, because GNU's final marker lands exactly
            // where the last declared row spent the budget: just after the
            // hunk. A content row can never begin with `\` (the marker
            // column is `' '`, `-` or `+`), so this shape stays unclaimed.
            if (str_starts_with($line, '\\')) {
                $out[] = $materialize
                    ? new ScannedLine(null, null, false, ScanRowKind::NoNewlineAnnotation)
                    : false;
                continue;
            }

            if (!$inHunk) {
                $out[] = $materialize
                    ? new ScannedLine(null, null, false, ScanRowKind::OutsideHunk)
                    : false;
                continue;
            }

            $marker = $line === '' ? ' ' : $line[0];

            if ($marker === '+') {
                if ($newLeft <= 0) {
                    $inHunk = false; // the hunk's declared new side is spent
                    $out[] = $materialize
                        ? new ScannedLine(null, null, false, ScanRowKind::OutsideHunk)
                        : false;
                    continue;
                }

                $out[] = $materialize
                    ? new ScannedLine(null, $new, false, ScanRowKind::Insert)
                    : false;
                $new++;
                $newLeft--;
                $inHunk = !self::hunkSpent($oldLeft, $newLeft);
                continue;
            }

            if ($marker === '-') {
                if ($oldLeft <= 0) {
                    $inHunk = false; // the hunk's declared old side is spent
                    $out[] = $materialize
                        ? new ScannedLine(null, null, false, ScanRowKind::OutsideHunk)
                        : false;
                    continue;
                }

                $out[] = $materialize
                    ? new ScannedLine($old, null, false, ScanRowKind::Delete)
                    : false;
                $old++;
                $oldLeft--;
                $inHunk = !self::hunkSpent($oldLeft, $newLeft);
                continue;
            }

            if ($marker !== ' ') {
                // Any other leading character cannot be a unified row.
                // Ending the hunk here keeps every later real header
                // working and refuses to number the corruption.
                $inHunk = false;
                $out[] = $materialize
                    ? new ScannedLine(null, null, false, ScanRowKind::OutsideHunk)
                    : false;
                continue;
            }

            // ' ' is context (an empty row reads as stripped context — see
            // the class docblock); it advances both sides at once, so BOTH
            // budgets must still have room.
            if ($oldLeft <= 0 || $newLeft <= 0) {
                $inHunk = false;
                $out[] = $materialize
                    ? new ScannedLine(null, null, false, ScanRowKind::OutsideHunk)
                    : false;
                continue;
            }

            $out[] = $materialize
                ? new ScannedLine($old, $new, false, ScanRowKind::Context)
                : false;
            $old++;
            $new++;
            $oldLeft--;
            $newLeft--;
            $inHunk = !self::hunkSpent($oldLeft, $newLeft);
        }

        return $out;
    }

    /**
     * Count lines the way the writer's parser does — a trailing newline
     * terminates, it does not add an empty final row — so a raw diff string
     * scans row-for-row with what was written. Public so renderers pairing
     * rows against {@see self::lines()} output split text exactly once.
     *
     * @return list<string>
     */
    public static function rowsOf(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $rows = explode("\n", $text);
        if (end($rows) === '') {
            array_pop($rows);
        }

        return $rows;
    }

    /** Both declared budgets consumed: the hunk is complete. */
    private static function hunkSpent(int $oldLeft, int $newLeft): bool
    {
        return $oldLeft <= 0 && $newLeft <= 0;
    }

    /** A header's `,N` count field: absent (elided) means 1. */
    private static function declaredCount(string $raw): int
    {
        return $raw === '' ? 1 : (int) $raw;
    }

    /**
     * Whether a row is a `@@ ... @@` hunk header — recognition, not
     * numbering.
     *
     * A header whose start lines are too large to count from safely is
     * still a header ({@see self::MAX_LINE_NUMBER_DIGITS} governs only the
     * numbering): it must close the hunk above it, or the rows below would
     * be numbered off the previous counters. The walk matches the same
     * pattern this method exposes, so a consumer that gates rows on this
     * predicate cannot drift from what `lines()` reports. candy-code's
     * `Tui\DiffGutter` delegates here — the D1a consumer leg is
     * landed; the gutter's own pattern copy was deleted at the fold.
     *
     * The `@@` prefix is a pre-gate (sugar-diff-021): the pattern is
     * anchored on it, so skipping the regex for every other leading
     * byte answers exactly the same verdict while real patches —
     * overwhelmingly content rows — never pay the preg cost.
     *
     * @param array<int, string>|null $groups out-param carrying the
     *                                      first-match capture set on a
     *                                      true verdict, null otherwise
     *                                      (sugar-diff-020: `Patch` rides
     *                                      this gate and reads its declared
     *                                      counts from these groups, so a
     *                                      header row matches at most once
     *                                      per parse instead of twice)
     */
    public static function isHunkHeader(string $row, ?array &$groups = null): bool
    {
        $groups = null;

        if (!str_starts_with($row, '@@')) {
            return false;
        }

        if (preg_match(self::HUNK_HEADER_PATTERN, $row, $matches) !== 1) {
            return false;
        }

        $groups = $matches;

        return true;
    }

    /**
     * Whether the rows under a `@@` header get line numbers at all — the
     * walk's numbering decision (9-digit start gate + numberability, the
     * same {@see self::numberable()} test `classify()` applies), published
     * so a consumer never re-invents it (sugar-diff-016). candy-code's
     * `Tui\DiffGutter::isNumberableHunk()` currently derives this answer
     * by probing the walk with a synthetic `+ probe` row; that copy's
     * collapse onto this method is the candy-code-side reviewer seat;
     * UnifiedScanTest pins the two answers equal on every header the GNU
     * parity fixture carries.
     *
     * Recognition is NOT numbering: an oversized header is still a header
     * ({@see self::isHunkHeader()} says true) yet numbers nothing — the
     * walk leaves its rows unnumbered and stops counting rather than
     * saturating a counter it cannot format. A row that is no header at
     * all numbers nothing either.
     */
    public static function numbersRows(string $hunkHeader): bool
    {
        if (!self::isHunkHeader($hunkHeader, $groups)) {
            return false;
        }

        return self::numberable($groups[1]) && self::numberable($groups[3]);
    }

    /**
     * Whether this row starts a new file rather than carrying diff content.
     *
     * `diff `/`index ` are unambiguous — a content row can never start with
     * them, because every in-hunk row carries a marker column first.
     * `--- `/`+++ ` are not: inside an open hunk they are content
     * ({@see UnifiedScan} class docblock); outside one they are headers.
     * That is a deliberate asymmetry: an unmarked `diff `/`index ` row seen
     * mid-hunk means the stream lost its markers, and re-arming the walk
     * there beats consuming the next file's header as hunk content.
     */
    private static function isFileHeader(string $line, bool $inHunk): bool
    {
        if (str_starts_with($line, 'diff ') || str_starts_with($line, 'index ')) {
            return true;
        }

        return !$inHunk
            && (str_starts_with($line, '--- ') || str_starts_with($line, '+++ '));
    }

    /** Whether a `@@` header's start line is small enough to count from safely. */
    private static function numberable(string $raw): bool
    {
        return strlen(ltrim($raw, '0')) <= self::MAX_LINE_NUMBER_DIGITS;
    }
}
