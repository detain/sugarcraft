<?php

declare(strict_types=1);

namespace SugarCraft\Diff;

use InvalidArgumentException;

/**
 * The one `list<string>` boundary guard behind every public
 * `string|list<string>` entry point in this package: `Diff::compute()`
 * (through `parseSide()`), `Patch::fromRaw()`, `UnifiedScan::lines()` /
 * `fileHeaders()` and `SideBySideFormat::fromUnified()`.
 *
 * Before this existed only `parseSide()` refused a malformed array side;
 * the other three doors silently index-ignored keyed arrays and crashed
 * deep inside `preg_match`/`str_starts_with` on a non-string element —
 * exactly the failure mode `parseSide()` was written to avoid. One guard
 * means one message family governs all four doors, so a caller learns the
 * same contract wherever they cross it.
 *
 * The guard is type-only: an embedded `"\n"` is NOT refused here. Only
 * `Diff::compute()` sides carry that extra refusal (`parseSide()` keeps it
 * — a scan row may legitimately carry a newline and is reported verbatim);
 * see the input contract in the `UnifiedScan` class docblock.
 *
 * @internal Implementation detail of this package's entry points; not part
 *           of the public API.
 */
final class BoundaryGuard
{
    private function __construct()
    {
    }

    /**
     * Validate the array branch of a `string|list<string>` input and hand
     * back the same rows, typed as a clean list.
     *
     * @param array<array-key, mixed> $rows the array the caller passed
     * @param string $subject noun phrase for what is being checked, e.g.
     *                       "diff sides" — the head of both messages
     * @param string $boundary which door/window was crossed, e.g.
     *                        "before side" or "patch input" — named in both
     *                        messages, and the row index in the element
     *                        refusal, so one glance says where and what
     * @return list<string> $rows, unchanged, once every row is a string
     *
     * @throws InvalidArgumentException when $rows is keyed, or when any
     *                                  element is not a string
     */
    public static function strings(array $rows, string $subject, string $boundary): array
    {
        if (!array_is_list($rows)) {
            throw new InvalidArgumentException("{$subject} must be a string or a list of strings ({$boundary})");
        }

        foreach ($rows as $index => $row) {
            if (!is_string($row)) {
                throw new InvalidArgumentException(
                    "{$subject} must contain only strings; element {$index} of the {$boundary} is not a string",
                );
            }
        }

        return $rows;
    }
}
