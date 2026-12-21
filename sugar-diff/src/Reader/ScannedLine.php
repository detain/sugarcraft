<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Reader;

use InvalidArgumentException;

/**
 * One scanned row of an existing unified diff: the old-file and new-file line
 * numbers it lands on — either null when that side has no line there (`+`
 * rows have no old line, `-` rows no new line, headers neither) — whether
 * the row was read as a file header, and what KIND of row the walk decided
 * it was.
 *
 * The `$kind` is the one encoding of what the row is (sugar-diff-033):
 * `fileHeader` is DERIVED in the constructor from `kind === ScanRowKind::FileHeader`
 * and stays a public readonly field so existing readers (`candy-code`'s
 * `Workspace\CheckpointDiff`) keep working unchanged. The constructor
 * argument is a consistency claim, not the stored value: a hand-built pair
 * whose flag contradicts its kind (`true` with `OutsideHunk`, or `false`
 * with `FileHeader`) throws rather than storing two answers to one question
 * — a desynced row is unconstructible.
 *
 * The view half (fixed-width gutter prefixes, colour) deliberately stays
 * downstream; this is only the region model.
 *
 * The `$kind` default exists for hand-built fixtures; the scanner always
 * passes the derived kind, so a row scanned from real text never reports
 * the default it does not mean.
 *
 * The `[$old, $new, $isFileHeader]` shape mirrors what candy-code's
 * `Tui\DiffGutter.php` used to compute with its private `number()` — the
 * D1a fold deleted that copy, so the gutter consumes {@see UnifiedScan::lines()}
 * directly now; the row kind carries what the tuples never could (the
 * gutter adds no kind of its own, it reads these).
 */
final class ScannedLine
{
    /** Whether this row starts a new file — always `kind === ScanRowKind::FileHeader`, never independently settable. */
    public readonly bool $fileHeader;

    /**
     * @throws InvalidArgumentException when $fileHeader contradicts $kind
     */
    public function __construct(
        public readonly ?int $old,
        public readonly ?int $new,
        bool $fileHeader,
        public readonly ScanRowKind $kind = ScanRowKind::OutsideHunk,
    ) {
        $derived = $kind === ScanRowKind::FileHeader;

        if ($fileHeader !== $derived) {
            throw new InvalidArgumentException(
                'ScannedLine fileHeader flag ' . ($fileHeader ? 'true' : 'false')
                . ' contradicts kind ' . $kind->name
                . '; the kind is the source of truth — a file-header row is ScanRowKind::FileHeader',
            );
        }

        $this->fileHeader = $derived;
    }
}
