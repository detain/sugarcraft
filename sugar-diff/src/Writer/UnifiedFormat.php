<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Writer;

use InvalidArgumentException;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\Hunk;
use SugarCraft\Diff\Line;
use SugarCraft\Diff\LineKind;

/**
 * Renders a computed {@see Diff} in the GNU `diff -u` / `git diff --no-color`
 * text shape: two `--- ` / `+++ ` header rows (no timestamp — the git form,
 * since the engine diffs content, not files on disk) followed by
 * `@@ -a,b +c,d @@` hunks with `' '`/`-`/`+` marker columns.
 *
 * GNU affordances stay opt-in through {@see \SugarCraft\Diff\DiffOptions} so
 * the default output stays byte-identical to the ported engine:
 * `withDevNullOnEmptySide()` labels an empty side `/dev/null` (git's
 * new/deleted-file header), `withNoNewlineAnnotation()` annotates rows that sit
 * at an unterminated end-of-file with `\ No newline at end of file`, and
 * `withLabelPrefix(false)` switches the baked `a/`/`b/` pair OFF so the header
 * carries the bare paths the caller passed (sugar-diff-037).
 * {@see \SugarCraft\Diff\DiffOptions::gitStyle()} bundles the label knobs into
 * the shape `git apply` and `/usr/bin/patch` accept (sugar-diff-003).
 *
 * Mirrors the string assembly of
 * candy-code/src/Tools/Concerns/BuildsUnifiedDiff.php (`unifiedDiff()` +
 * `buildHunks()`' body loop).
 *
 * The path labels of the header rows are sanitised (see {@see quotePath()})
 * because they are interpolated into a line-oriented protocol; hunk row
 * bodies ship as the engine computed them — content bytes are the caller's
 * payload, not this writer's injection surface.
 */
final class UnifiedFormat
{
    /** The annotation row GNU emits after an end-of-file line without a newline. */
    public const NO_NEWLINE_ANNOTATION = "\\ No newline at end of file\n";

    private function __construct()
    {
    }

    /**
     * The full patch text — `--- +++` headers plus every hunk. '' when the
     * sides are equal, so callers can treat empty output as "no change" —
     * except under `devNullOnEmptySide`, where equal EMPTY sides are the
     * creation shape and get the `--- /dev/null` / `+++ b/<path>` label pair
     * on their own instead of '' (sugar-diff-003).
     *
     * The narrowing is the shape candy-git hand-forges around: an empty OLD
     * side is a creation, and the creation of an EMPTY file carries no hunk
     * to hang the claim on, so the label pair is all it has. Measured against
     * git 2.43 for disclosure: git prints no `--- /dev/null` pair at all for a
     * zero-line creation (only its `diff --git`/`new file mode` envelope) and
     * `git apply` refuses a patch with no hunk, so this pair is the label
     * envelope a viewer or staging list consumes — the APPLYable creation is
     * the one that carries its `@@ -0,0 +1,N @@` hunk, pinned by the oracle
     * legs in tests/Writer/UnifiedFormatGitApplyTest.php.
     */
    public static function write(Diff $diff, string $oldPath, ?string $newPath = null): string
    {
        $options = $diff->options;
        // An empty side is `/dev/null` only once the caller asked for git's
        // new/deleted-file vocabulary, and an empty OLD side wins the tie: a
        // zero-line pair cannot claim the path was both created and deleted,
        // and the creation is the reading the label-consuming consumers hold.
        $creation = $options->devNullOnEmptySide && $diff->beforeCount === 0;
        $deletion = $options->devNullOnEmptySide && !$creation && $diff->afterCount === 0;
        // The prefix never rides on `/dev/null` — git labels the absent side by
        // that path alone — and with `withLabelPrefix(false)` the caller's bare
        // path is the label (sugar-diff-037).
        $oldLabel = $creation
            ? '/dev/null'
            : ($options->labelPrefix ? "a/{$oldPath}" : $oldPath);
        $newLabel = $deletion
            ? '/dev/null'
            : ($options->labelPrefix
                ? 'b/' . ($newPath ?? $oldPath)
                : ($newPath ?? $oldPath));

        if ($diff->hunks === [] && !$creation) {
            return '';
        }

        return self::headerPair($oldLabel, $newLabel) . self::hunksOnly($diff);
    }

    /**
     * The full patch as ROWS — {@see self::write()} split on the newlines it
     * emitted: one entry per physical row, no trailing-'' phantom row, and
     * [] for equal sides (the writer's "no change" shape) — except under
     * `devNullOnEmptySide`, where equal EMPTY sides emit the creation
     * label-pair rows instead of [], the envelope {@see self::write()} gives
     * them. Line-oriented consumers get the row vocabulary the readers
     * already speak without re-exploding the string themselves
     * (sugar-diff-036).
     *
     * @return list<string>
     */
    public static function writeRows(Diff $diff, string $oldPath, ?string $newPath = null): array
    {
        $text = self::write($diff, $oldPath, $newPath);

        return $text === '' ? [] : explode("\n", rtrim($text, "\n"));
    }

    /**
     * The same full patch text with CALLER-SUPPLIED header labels — the
     * additive entry for consumers (candy-code's diff window) that hand the
     * header their own file-ish names and must not go back to string
     * building for it: the labels ship through `quotePath()` verbatim, so a
     * hostile name can never forge a `+++ ` row (sugar-diff-003). No `a/`
     * or `b/` prefix is forced and no `/dev/null` substitution happens —
     * what you pass is what is quoted and emitted, and no label policy knob
     * reads it. Equal sides emit '' like {@see self::write()}, which adds only
     * the empty-old-side creation envelope described there.
     */
    public static function writeWithLabels(Diff $diff, string $oldLabel, string $newLabel): string
    {
        if ($diff->hunks === []) {
            return '';
        }

        return self::headerPair($oldLabel, $newLabel) . self::hunksOnly($diff);
    }

    /**
     * The two header rows, each label passed through {@see self::quotePath()}
     * — the one door every emitted header goes through, whether the labels
     * came from the option-driven {@see self::write()} or from a caller.
     */
    private static function headerPair(string $oldLabel, string $newLabel): string
    {
        return '--- ' . self::quotePath($oldLabel) . "\n+++ " . self::quotePath($newLabel) . "\n";
    }

    /** Every hunk's header and body, without the file-header rows. */
    public static function hunksOnly(Diff $diff): string
    {
        $out = '';
        foreach ($diff->hunks as $hunk) {
            $out .= self::renderHunk($diff, $hunk);
        }

        return $out;
    }

    /**
     * core.quotePath-style treatment for the path tokens (one deliberate
     * deviation from git — bytes ≥ 0x80 pass raw; the `a/`/`b/` prefix
     * riding inside the quoted string is exactly what live git does
     * — see the README Fidelity notes). Labels
     * are raw interpolation targets of a line-oriented protocol, so a path carrying a
     * control byte could otherwise forge its own `+++ ` row, drop a raw CSI
     * sequence into the terminal, or desynchronise a counter-tracking
     * {@see \SugarCraft\Diff\Reader\UnifiedScan}. Clean paths pass through
     * byte-identical (the common case, and the pinned contract); anything
     * else ships C-quoted, `\n`-style, so every emitted row is one physical
     * line no matter what a hostile filename contains. Bytes ≥ 0x80 are left
     * raw — none of them can forge a row boundary (no newline, quote or
     * backslash lives above 0x7E); the residual C1 passthrough is the one
     * declared deviation, pending the OG-4 ruling on widening the escape arm
     * (sugar-diff-006).
     */
    private static function quotePath(string $label): string
    {
        if (preg_match('/[\x00-\x1F\x7F"\\\\]/', $label) !== 1) {
            return $label;
        }

        $escaped = '';
        $length = strlen($label);
        for ($i = 0; $i < $length; $i++) {
            $byte = $label[$i];
            $escaped .= match ($byte) {
                "\x08" => '\\b',
                "\x09" => '\\t',
                "\x0A" => '\\n',
                "\x0B" => '\\v',
                "\x0C" => '\\f',
                "\x0D" => '\\r',
                '"' => '\\"',
                '\\' => '\\\\',
                default => $byte < "\x20" || $byte === "\x7F"
                    ? sprintf('\\%03o', ord($byte))
                    : $byte,
            };
        }

        return '"' . $escaped . '"';
    }

    /**
     * The byte-inverse of {@see self::quotePath()} — the reader-side door
     * that recovers the original path from an emitted header label
     * (sugar-diff-012). Two shapes are accepted, exactly the two quotePath
     * can emit:
     *
     *  - the clean form: a label carrying no control byte, `"` or `\` —
     *    the same predicate quotePath tests to pass a label through — is
     *    returned byte-identical;
     *  - the quoted form: `"` + body + `"`, whose body decodes the escapes
     *    quotePath emits — `\b \t \n \v \f \r \" \\`, plus exactly three
     *    octal digits `\NNN` for the remaining control bytes. Any
     *    three-digit octal decodes (this writer only emits them for
     *    bytes ≤ 0x1F and 0x7F; live git also escapes high bytes as
     *    octals, and this door reads those too).
     *
     * Anything else is refused loudly: a label that opens a quote but
     * never closes it, closes it early, ends on a dangling backslash, or
     * carries an unknown or truncated escape is not a shape this writer
     * produced, and guessing (the naive "trim the quotes" reading) hands
     * the consumer a confidently wrong path. The lib's fail-closed floor
     * is to refuse at the door rather than propagate a fabricated value.
     *
     * `unquotePath(quotePath($label)) === $label` for every label; the
     * converse holds only on the clean arm, since a clean label is its own
     * quoted form.
     *
     * @throws InvalidArgumentException when $label is neither shape
     */
    public static function unquotePath(string $label): string
    {
        if (preg_match('/[\x00-\x1F\x7F"\\\\]/', $label) !== 1) {
            return $label;
        }

        $length = strlen($label);
        if ($length < 2 || $label[0] !== '"' || $label[$length - 1] !== '"') {
            throw new InvalidArgumentException(
                'path label carries a quoting trigger but is not a well-formed quoted label;'
                . ' the quoted form is an opening double quote, an escaped body, and a'
                . ' closing double quote — refusing to guess a path from the remainder',
            );
        }

        $out = '';
        $i = 1;
        $end = $length - 1;
        while ($i < $end) {
            $byte = $label[$i];

            if ($byte === '"') {
                throw new InvalidArgumentException(
                    "path label closes its quote at byte {$i} but does not end there;"
                    . ' an unescaped double quote cannot ride inside the quoted form',
                );
            }

            if ($byte !== '\\') {
                $out .= $byte;
                $i++;
                continue;
            }

            if ($i + 1 >= $end) {
                throw new InvalidArgumentException(
                    "path label ends on a dangling backslash at byte {$i}; every escape needs its body",
                );
            }

            $next = $label[$i + 1];
            $decoded = match ($next) {
                'b' => "\x08",
                't' => "\x09",
                'n' => "\x0A",
                'v' => "\x0B",
                'f' => "\x0C",
                'r' => "\x0D",
                '"' => '"',
                '\\' => '\\',
                default => null,
            };

            if ($decoded !== null) {
                $out .= $decoded;
                $i += 2;
                continue;
            }

            // Three octal digits, the only numeric escape shape — a short
            // one is a corrupt remainder, not a truncatable number.
            if (
                $next >= '0' && $next <= '7'
                && $i + 4 <= $end
                && preg_match('/^[0-7]{3}$/', substr($label, $i + 1, 3)) === 1
            ) {
                $out .= chr(octdec(substr($label, $i + 1, 3)));
                $i += 4;
                continue;
            }

            throw new InvalidArgumentException(
                "path label carries an unknown escape at byte {$i}; only \\b \\t \\n \\v \\f \\r"
                . ' \\" \\\\ and three-digit octals are decodable',
            );
        }

        return $out;
    }

    private static function renderHunk(Diff $diff, Hunk $hunk): string
    {
        $out = $hunk->header() . "\n";
        foreach ($hunk->lines() as $line) {
            $out .= $line->toUnifiedRow();
            if (self::sitsAtUnterminatedEof($diff, $line)) {
                $out .= self::NO_NEWLINE_ANNOTATION;
            }
        }

        return $out;
    }

    /**
     * Whether this row is the last line of a side whose file ends without a
     * newline — the position the `\ No newline at end of file` annotation
     * attaches to. Emitted once even when a context row closes both sides.
     *
     * The row numbers arrive shifted by {@see \SugarCraft\Diff\DiffOptions}'s
     * presentation offsets (sugar-diff-001), while `beforeCount`/`afterCount`
     * are raw line counts, so the shift is subtracted back out before the
     * comparison: un-shifted, the last row of a 4-line side is 4 whatever the
     * offset, and compared raw any non-zero offset silently drops the
     * annotation — the patch then applies with a fabricated trailing newline
     * (sugar-diff-008). The offsets ride the options this writer already
     * holds, so no new carrier is needed on {@see Line}.
     */
    private static function sitsAtUnterminatedEof(Diff $diff, Line $line): bool
    {
        if (!$diff->options->noNewlineAnnotation) {
            return false;
        }

        // The kind guard is what proves the number column non-null: an `ins`
        // row has no old line, a `del` row no new line (see {@see Line}).
        $closesOld = $line->kind !== LineKind::Insert
            && $diff->beforeCount > 0
            && $line->oldNumber - $diff->options->oldOffset === $diff->beforeCount
            && !$diff->beforeHasFinalNewline;

        $closesNew = $line->kind !== LineKind::Delete
            && $diff->afterCount > 0
            && $line->newNumber - $diff->options->newOffset === $diff->afterCount
            && !$diff->afterHasFinalNewline;

        return $closesOld || $closesNew;
    }
}
