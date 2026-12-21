<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Edit;

/**
 * Finds where an Edit's `old_string` lands in a file, one stage at a time,
 * stopping at the first stage that finds it in exactly one place. The chain,
 * strictest first:
 *
 *  1. `exact` — the bytes as given. Any number of occurrences is returned;
 *     uniqueness is the caller's rule ({@see \SugarCraft\Code\Tools\BuiltIn\Edit}
 *     honours `replace_all`).
 *  2. `uniform-indent` — the roadmap's "indentation-flexible" stage: the same
 *     lines shifted by ONE indentation delta, `new_string` shifted alike
 *     ({@see IndentFlexibleMatcher}).
 *  3. `line-trimmed` — every line equal once leading and trailing whitespace
 *     is ignored ({@see LineTrimmedMatcher}).
 *  4. `whitespace-normalised` — runs of spaces and tabs inside a line treated
 *     as one space ({@see WhitespaceNormalisedMatcher}).
 *  5. `block-anchor` — first and last lines exact, the lines between at least
 *     {@see BlockAnchorMatcher::THRESHOLD} alike ({@see BlockAnchorMatcher}).
 *  6. `unicode-normalised` — curly quotes, dashes, odd spaces and NFKC
 *     compatibility forms folded ({@see UnicodeNormalisedMatcher}).
 *
 * The roadmap lists line-trimmed BEFORE indentation-flexible; it runs after it
 * here because every uniform shift is also a line-trimmed match, and the
 * stricter stage must get first refusal or its stronger promise — relative
 * indentation intact, `new_string` moved by the proven delta — is never the
 * one reported. That argument is about the shipped chain:
 * {@see self::withStages()} hands the order to its caller, and the matcher runs
 * a supplied chain exactly as given.
 *
 * EVERY STAGE AFTER `exact` IS UNIQUE-ONLY, even under `replace_all`: a
 * forgiving stage that picked one of several candidates would edit a place the
 * model never named. A stage with several candidates does not end the chain —
 * a later stage can be stricter along a different axis — but if nothing after
 * it is unique, the FIRST ambiguity is what the model is told, with the line of
 * every candidate. A unique fuzzy match that is out of all proportion to
 * `old_string` is refused ({@see isDisproportionateMatch()}). The rule lives in
 * the chain, not in a stage, so it holds for a stage this library never
 * shipped: {@see self::withStages()} composes foreign stages under the same
 * re-checks.
 *
 * Null means no stage matched; the consumer's failure hints (candy-code's
 * EditFailureHints::notFound()) explain why in terms of the file.
 */
final class EditMatcher
{
    public const STAGE_EXACT = 'exact';
    public const STAGE_UNIFORM_INDENT = 'uniform-indent';
    public const STAGE_LINE_TRIMMED = 'line-trimmed';
    public const STAGE_WHITESPACE = 'whitespace-normalised';
    public const STAGE_BLOCK_ANCHOR = 'block-anchor';
    public const STAGE_UNICODE = 'unicode-normalised';

    /** How each fuzzy stage's leniency reads inside a refusal sentence. */
    private const LENIENCY = [
        self::STAGE_UNIFORM_INDENT => 'with its indentation shifted',
        self::STAGE_LINE_TRIMMED => 'with each line\'s leading and trailing whitespace ignored',
        self::STAGE_WHITESPACE => 'with runs of spaces and tabs treated as one',
        self::STAGE_BLOCK_ANCHOR => 'by its first and last lines',
        self::STAGE_UNICODE => 'with quotes, dashes and Unicode forms normalized',
    ];

    /** Candidate lines a refusal lists before it says "and N more". */
    private const MAX_LISTED = 8;

    /**
     * @param list<MatchStage> $stages
     */
    private function __construct(private array $stages)
    {
    }

    public static function new(): self
    {
        return new self([
            new ExactMatcher(),
            new IndentFlexibleMatcher(),
            new LineTrimmedMatcher(),
            new WhitespaceNormalisedMatcher(),
            new BlockAnchorMatcher(),
            new UnicodeNormalisedMatcher(),
        ]);
    }

    /**
     * A matcher running a caller-supplied chain, in the order the list gives.
     *
     * The door is additive: {@see self::new()}'s six-stage default stays the
     * shipped chain, and this is how a host wires a stage of its own — a
     * project-specific normalization, a comment-tolerant pass — without forking
     * the matcher. Nothing of the chain's discipline is relaxed for a foreign
     * stage: its candidates go through the same duplicate-span collapse, the
     * same unique-only rule (more than one is the ambiguity refusal, never a
     * pick), and the same proportionality test, so a stage that returns several
     * places is refused exactly as {@see IndentFlexibleMatcher} would be. What
     * the caller DOES own is the order: a chain that puts a forgiving stage
     * first reports that stage's match.
     *
     * Both name-keyed rules travel with the name, so a foreign stage called
     * `exact` takes the counting path and one called `uniform-indent` the
     * proportionality exemption — borrowing a shipped name means borrowing its
     * rules, which is why a host stage should ship a name of its own.
     *
     * @param list<MatchStage> $stages
     *
     * @throws \InvalidArgumentException if the list is empty or holds anything
     *         that is not a {@see MatchStage}. Fail-fast at the wiring site: a
     *         matcher with no stages can only answer `null`, and that reads to
     *         its caller as "the file has no such text", not as "nobody wired a
     *         stage".
     */
    public static function withStages(array $stages): self
    {
        if ($stages === []) {
            throw new \InvalidArgumentException('EditMatcher::withStages() needs at least one stage; an empty chain matches nothing.');
        }

        foreach ($stages as $stage) {
            if (!$stage instanceof MatchStage) {
                throw new \InvalidArgumentException(sprintf(
                    'EditMatcher::withStages() takes MatchStage implementations, %s given.',
                    get_debug_type($stage),
                ));
            }
        }

        return new self(array_values($stages));
    }

    /**
     * The stage names in the order they run.
     *
     * @return list<string>
     */
    public function stages(): array
    {
        return array_map(static fn (MatchStage $stage): string => $stage->name(), $this->stages);
    }

    public function match(string $content, string $old, string $new): ?EditMatch
    {
        if ($old === '') {
            return null;
        }

        // sugar-diff-011: the state the offsets are computed against is bound
        // to the match, so applyTo() enforces the domain instead of trusting
        // the caller to have stripped the same way match() did.
        $bomPresent = IndentShift::hasBom($content);

        // Dated 2026-12-13: the BOM is stripped on both sides so matching is
        // always computed against the BODY — a model that echoes the U+FEFF
        // it saw on line 1 of a Read still matches, and a fuzzy stage's
        // offsets stay meaningful to a caller that stripped its file bytes
        // the same way (defense-in-depth: an unstripped caller would place
        // an offset match three bytes early, and an exact str_replace would
        // see the mark in the text but not in the model's `old_string`).
        $content = IndentShift::stripBom($content);
        $old = IndentShift::stripBom($old);
        $new = IndentShift::stripBom($new);
        if ($old === '') {
            return null;
        }

        $ambiguous = null;
        foreach ($this->stages as $stage) {
            if ($stage->name() === self::STAGE_EXACT) {
                // -010: the exact stage's whole decision is the occurrence
                // count, and the early return below consumes no candidates
                // and no positions (an exact match is applied by value, see
                // EditMatch::$offset), so substr_count() answers it without
                // boxing one MatchCandidate per hit or sorting an
                // already-ascending list.
                $count = substr_count($content, $old);
                if ($count === 0) {
                    continue;
                }

                // ISS-062: an exact match still owes the file its line
                // endings. The fuzzy stages learn this from the matched
                // block inside adapt(); a one-line old_string never shows
                // them a `\r\n`, so the file itself is asked.
                return new EditMatch(self::STAGE_EXACT, $old, IndentShift::inheritEndings($content, $new), $count, bomPresent: $bomPresent);
            }

            $found = self::distinct($stage->find($content, $old, $new));
            if ($found === []) {
                continue;
            }

            if (\count($found) > 1) {
                $ambiguous ??= [$stage->name(), $found];
                continue;
            }

            $candidate = $found[0];
            $matched = $candidate->matchedIn($content);
            if ($stage->name() !== self::STAGE_UNIFORM_INDENT && self::isDisproportionateMatch($old, $matched)) {
                return self::disproportionate($stage->name(), $content, $old, $matched, $candidate, $new, $bomPresent);
            }

            return new EditMatch(
                $stage->name(),
                $matched,
                $candidate->newString,
                1,
                $stage->name() . ' match: ' . ($candidate->detail ?? 'old_string matched only after normalization'),
                $candidate->offset,
                bomPresent: $bomPresent,
            );
        }

        if ($ambiguous !== null) {
            [$name, $found] = $ambiguous;
            // -002: a refusal shows at most MAX_LISTED line numbers, so that
            // is how many it computes. $found is in ascending offset order
            // (distinct()), so one forward substr_count() pass from the file
            // head to the last listed candidate replaces the old per-candidate
            // lineAt() map: O(N + 8) instead of O(candidates x N), and the
            // EditMatch boxes only the listed lines, never the full list.
            $total = \count($found);
            $lines = [];
            $scan = 0;
            $line = 1;
            foreach (\array_slice($found, 0, self::MAX_LISTED) as $candidate) {
                $line += substr_count($content, "\n", $scan, $candidate->offset - $scan);
                $scan = $candidate->offset;
                $lines[] = $line;
            }

            return new EditMatch(
                $name,
                $old,
                $new,
                $total,
                null,
                null,
                sprintf(
                    '%s, it matches %d places (starting at lines %s). Include more of the surrounding lines so it '
                    . 'matches exactly one; a forgiving match is never applied to more than one place, replace_all '
                    . 'included',
                    self::LENIENCY[$name] ?? 'loosely',
                    $total,
                    self::listLines($lines, $total),
                ),
                $lines,
                bomPresent: $bomPresent,
            );
        }

        return null;
    }

    /**
     * Whether a fuzzy match is too far from `old_string` to apply.
     *
     * A forgiving stage proves that the ENDS or the SHAPE of a block agree, not
     * that the block is the one the model meant. When the matched text differs
     * from `old_string` by more than a quarter of its lines (at least two), or
     * carries more than twice — or less than half — of its non-whitespace bytes
     * (with 32 bytes of slack for short strings), the edit would replace a block
     * the model has evidently not read, so it is refused instead.
     */
    public static function isDisproportionateMatch(string $old, string $matched): bool
    {
        $oldLines = substr_count(rtrim($old, "\n"), "\n") + 1;
        $matchedLines = substr_count(rtrim($matched, "\n"), "\n") + 1;
        if (abs($matchedLines - $oldLines) > max(2, intdiv($oldLines, 4))) {
            return true;
        }

        $oldBytes = strlen((string) preg_replace('/\s+/', '', $old));
        $matchedBytes = strlen((string) preg_replace('/\s+/', '', $matched));

        return $matchedBytes > 2 * $oldBytes + 32 || $oldBytes > 2 * $matchedBytes + 32;
    }

    private static function disproportionate(
        string $stage,
        string $content,
        string $old,
        string $matched,
        MatchCandidate $candidate,
        string $new,
        bool $bomPresent,
    ): EditMatch {
        $first = self::lineAt($content, $candidate->offset);
        $last = $first + substr_count(rtrim($matched, "\n"), "\n");

        return new EditMatch(
            $stage,
            $old,
            $new,
            1,
            null,
            null,
            sprintf(
                '%s, the only near match (lines %d-%d) is %d line(s) and %d non-whitespace bytes against '
                . 'old_string\'s %d line(s) and %d — too different to apply without guessing. Read those lines and '
                . 'copy the block exactly',
                self::LENIENCY[$stage] ?? 'loosely',
                $first,
                $last,
                $last - $first + 1,
                strlen((string) preg_replace('/\s+/', '', $matched)),
                substr_count(rtrim($old, "\n"), "\n") + 1,
                strlen((string) preg_replace('/\s+/', '', $old)),
            ),
            [$first],
            bomPresent: $bomPresent,
        );
    }

    /**
     * Candidates with duplicate spans removed, in file order.
     *
     * @param list<MatchCandidate> $found
     * @return list<MatchCandidate>
     */
    private static function distinct(array $found): array
    {
        $seen = [];
        $out = [];
        $ascending = true;
        $previous = null;
        foreach ($found as $candidate) {
            if ($previous !== null && $candidate->offset < $previous) {
                $ascending = false;
            }
            $previous = $candidate->offset;

            $key = $candidate->offset . ':' . $candidate->length;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $candidate;
            }
        }

        // -010: every stage emits its candidates in ascending offset order —
        // pinned per stage in the chain test — so the sort only runs for a
        // stage that breaks that promise, not against every match.
        if (!$ascending) {
            usort($out, static fn (MatchCandidate $a, MatchCandidate $b): int => $a->offset <=> $b->offset);
        }

        return $out;
    }

    /**
     * @param list<int> $lines the listed candidates' lines, at most MAX_LISTED
     * @param int       $total every candidate the ambiguous stage found
     */
    private static function listLines(array $lines, int $total): string
    {
        $text = implode(', ', $lines);

        return $total > \count($lines) ? $text . ' and ' . ($total - \count($lines)) . ' more' : $text;
    }

    /**
     * 1-based line containing $offset. The lib keeps this arithmetic private
     * because the refusal copy it feeds lives with the consumer, not here.
     */
    private static function lineAt(string $content, int $offset): int
    {
        return substr_count($content, "\n", 0, $offset) + 1;
    }
}
