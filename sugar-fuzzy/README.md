# SugarFuzzy

> Formerly published as `sugarcraft/candy-fuzzy` (renamed 2026-10). <!-- @rename-keep -->

Fuzzy string matching library that returns matched character indices plus the match score — enables filter-highlighting UIs across the SugarCraft ecosystem.

## Installation

```bash
composer require sugarcraft/sugar-fuzzy:@dev
```

Releases: pre-1.0 — consume `dev-master` (the `:@dev` form above).

Requires PHP 8.3+ and the `ext-mbstring` extension (declared in
composer.json — `mb_*` functions carry the case folding and the code-point
counting on every match path).

## Role

Extracts the canonical Smith-Waterman fuzzy matcher from `sugar-forms` and adds the key feature that was previously impossible: **ranked matches WITH scored matched character indices**, enabling UI filter highlighting.

Provides two algorithms:
- **SmithWatermanMatcher** — Smith-Waterman local alignment with adjacency bonus. Bit-equivalent to the original `sugar-forms` implementation for ASCII input within the default length caps; the legacy empty-candidate score and the per-codepoint case-fold deviations are documented under "Canonical matcher & consumer migration".
- **SahilmMatcher** — Greedy first-occurrence matcher in the shape of the `sahilm/fuzzy` bonus model: separator bonus, camelCase bonus, first-character bonus (`firstCharBonus`), and lower-case bonus (`lowerCaseBonus`). The BONUS FAMILIES follow that design — upstream's leading/trailing penalties are not modeled — and the canonical weight VALUES are this port's own (see "Sahilm weights"). This port pins the FIRST occurrence of each query character where upstream peeks ahead for the best-scoring occurrence; every deliberate divergence is listed under "Parity divergences (sahilm/fuzzy)".

## Quickstart

```php
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Fuzzy\Highlighter;

$matcher = new SmithWatermanMatcher();

// Match a single candidate (full traceback → matched indices for highlighting)
$result = $matcher->match('foo', 'foobar');
// MatchResult(needle: 'foo', haystack: 'foobar', score: 19, matchedIndices: [0, 1, 2])

// Score-only fast path — plain mode runs the two-row DP, full-query mode runs
// alignFullQuery's covering DP without the trace table; either way no traceback
// is allocated and the score equals match($query, $candidate)?->score ?? 0
$score = $matcher->score('foo', 'foobar'); // 19

// Match against multiple candidates (sorted by score desc)
$candidates = ['apple', 'applet', 'application', 'apricot'];
$results = $matcher->matchAll('app', $candidates);
// Returns array of MatchResult sorted by score; with an array input every
// result also carries ->candidateKey, the key its candidate had in the input
// (null for single matches and non-array iterables)

// The generator form yields the same ranked output — note it drains and sorts
// the whole candidate list before the first yield (ranking is global), so it
// streams results, it does not skip or stagger scoring
foreach ($matcher->matchAllGenerator('app', $candidates) as $result) {
    // ...
}

// Limit results to top N with optional minScore threshold
$top5 = $matcher->matchAll('app', $candidates, limit: 5);
$highQuality = $matcher->matchAll('app', $candidates, minScore: 10);

// Highlight matched runs
$highlighter = new Highlighter();
$styled = $highlighter->highlight($result, fn($matched) => "\033[1m$matched\033[0m");
// Returns 'foobar' with matched chars styled

// Structure without styling: presentation-neutral matched/unmatched segments
$segments = $highlighter->segments($result);
// [['text' => 'foo', 'matched' => true], ['text' => 'bar', 'matched' => false]]
// The styler is any callable — 'strtoupper' works as well as a closure.
```

Both construction idioms below build the same object: `new SmithWatermanMatcher(...)`
passes constructor arguments explicitly, while `SmithWatermanMatcher::new()` is
the house factory accepting the same options as the constructor (a zero-argument
call is just all-defaults). Each example sticks to one idiom.

**Rank contract.** `matchAll()` (and `matchAllGenerator()`, same output) order
results by score descending, then by haystack ascending as the tiebreak — both
compared with `<=>`, so digit-only candidates order numerically (`"10"` lands
after `"9"`, not lexicographically before it). Perfect ties — equal score and
equal haystack — keep their input order (`usort` is stable as of PHP 8.0).
`limit: 0` yields no results; a negative `limit` is treated as unlimited.

**Empty-query contract.** An empty query matches NOTHING: `match('', $x)` →
`null`, `matchAll('', $xs)` → `[]` in both matchers (PARITY-verified upstream
nil semantics — the contract is deliberate, not an omission). Filter UIs that
show all candidates when the box is empty must guard the empty string
themselves; the recipe is one branch — when the query is `''`, pass the
candidate list through unchanged, and where a per-candidate `MatchResult` is
needed anyway, `MatchResult::noMatch($query, $candidate)` is the named
zero-score, zero-indices carrier (`isEmpty()` true, `isMatched()` false)
instead of a hand-rolled `new MatchResult($q, $c, 0, [])`. For whole-query
filtering on non-empty input, `SmithWatermanMatcher::forFiltering()` is the
canonical spelling of `requireFullQuery: true` — stated honestly: the six
candy-code filter sites hand-write that construction today, and migrating them
to the preset is routed to the candy-code seat, not claimed as done here.

## Scoring profiles

The Smith-Waterman scoring weights are injectable via an immutable `ScoringProfile`.
Every weight is an `int`: passing a float raises a `TypeError` for `strict_types`
callers and silently truncates (with a deprecation notice) for the rest.
The **default** profile is bit-equivalent to the historical hard-coded constants
for ASCII input, so passing no profile (or `ScoringProfile::canonical()`) preserves existing ASCII output byte-for-byte — the two
documented deviations are listed under "Canonical matcher & consumer migration":

```php
use SugarCraft\Fuzzy\ScoringProfile;

$default = new SmithWatermanMatcher();                          // canonical scores
$strict  = new SmithWatermanMatcher(ScoringProfile::strict());  // higher rewards, harsher penalties
$lenient = new SmithWatermanMatcher(ScoringProfile::lenient()); // lower rewards, gentler penalties
$custom  = new SmithWatermanMatcher(
    ScoringProfile::canonical()->withAdjacentBonus(8)
);
// Or name exactly the weights you care about; omitted slots keep the defaults
// (matchScore 3, mismatchPenalty −3, gapOpen −5, gapExtend −1, adjacentBonus 5):
$flat    = new SmithWatermanMatcher(
    ScoringProfile::new(matchScore: 5, gapOpen: -4, gapExtend: -1, adjacentBonus: 8)
);
```

| Weight            | canonical | strict | lenient |
|-------------------|----------:|-------:|--------:|
| `matchScore`      |       3 |      4 |       2 |
| `mismatchPenalty` |      −3 |     −4 |      −2 |
| `gapOpen`         |      −5 |     −6 |      −3 |
| `gapExtend`       |      −1 |     −2 |      −1 |
| `adjacentBonus`   |       5 |      6 |       3 |

All five weights are integers.

**Accepted weights.** The constructor takes any five integers with no shape
guard. The matcher self-defends around most unsound shapes (the ceiling prune
and the shared-char pre-screen switch off when the step signs break their
bounds), but ONE interaction is accepted rather than defended: a POSITIVE
`gapOpen` turns gap steps into score producers while the traceback emits
indices only for genuine diagonal matches — the EMPTY-HIT shape, `score > 0`
with `matchedIndices === []`, `isMatched()` true while `isEmpty()` true
(measured: profile `matchScore 1, mismatchPenalty 0, gapOpen 5, gapExtend 1,
adjacentBonus 0` on `match('a', 'bc')` → score 6, zero indices). Callers who
build exotic weights must gate highlighting on `matchedIndices !== []` (or
`!isEmpty()`), never on `isMatched()` alone — or keep `gapOpen <= 0`, which
canonical/strict/lenient all do. `SahilmScoring` is likewise unguarded, but
this shape cannot arise from its weights: it adds to the score and appends the
matched index in the same branch.

## Full-query mode

Smith-Waterman is a LOCAL alignment: by default a candidate matches as soon as
any run of the query aligns with it, so `match('bxz', 'abcdef')` scores 3 on the
`b` alone. A type-to-filter picker usually wants every typed character to land —
opt in and a candidate survives exactly when it contains the query as an
in-order subsequence (case-folded), with one matched index per query character:

```php
$picker = SmithWatermanMatcher::new()->withRequireFullQuery();
$picker->match('bxz', 'abcdef');     // null — "x" and "z" never land
$picker->match('app', 'apple');      // indices [0, 1, 2], score as in plain mode
$picker->match('gst', 'git status'); // indices [0, 4, 5] — plain mode only finds "st"
```

Every option is also fluent: `$picker->withProfile($profile)->withMaxQueryLength(256)`
returns a copy with only those slots replaced (the constructor's cap guard applies
through `with*()` too). The same doors exist on `SahilmMatcher`
(`withCaseSensitive()`, `withScoring()`).

When plain mode's best alignment already covers the whole query, full-query mode
returns exactly that same alignment — nothing is forced. Otherwise (initials-style
queries such as `gst`, where a short adjacent run outscores the spread-out path)
the matcher scores the best
alignment forced to cover every query character: the highest-scoring in-order
placement, with the same weights and no restart inside the path. It runs from
the first matched character to the last, and every candidate character skipped
between two matches costs `gapExtend` (what plain mode charges any skip inside
an alignment; `gapOpen` only applies when an alignment starts from nothing).
That score is floored at 1, so a gap-heavy in-order match ranks last rather
than disappearing.

## Smith-Waterman length caps

An alignment costs time proportional to the query length times the candidate
length. To bound worst-case cost,
only the first `maxQueryLength` query characters (default 128) and the first
`maxCandidateLength` candidate characters (default 1000) take part in it:

```php
$matcher = SmithWatermanMatcher::new(maxQueryLength: 64, maxCandidateLength: 4000);
```

Over-cap input is **truncated**, never handed to a different algorithm, so the
match contract and score scale are the same on both sides of the cap and the
reported indices stay valid in the original haystack. The trade-off: text past
the candidate cap is not searched — a candidate whose only match lies beyond it
does not match. Under full-query mode the query cap is harsher than truncation:
a query longer than it can never cover all its characters, so it matches
NOTHING — not even its own exact copy (`forFiltering()->match(str_repeat('x', 129),
str_repeat('x', 129))` is `null`, measured). `exceedsQueryCap()` and
`exceedsCandidateCap()` answer both doors before the call, counting UTF-8 code
points exactly as the truncation does, so a caller indexing long paths gets a
cheap pre-check instead of a silent miss. The traceback keeps one byte per cell,
so it costs ≈1 KB per query row
at the 1000-character candidate cap: ≈128 KB at the default caps, reaching
≈1 MB only if you raise `maxQueryLength` to 1000.

These caps belong to `SmithWatermanMatcher` alone. `SahilmMatcher` is
**uncapped** — it is one linear pass per candidate (`O(candidateLen)`), a single
forward scan in which the candidate index advances every iteration, so no
quadratic alignment and no traceback exists to bound. Bound hostile-size
candidates host-side if the input source is untrusted.

## Sahilm weights

`SahilmMatcher`'s bonuses are injectable via the immutable `SahilmScoring`; the
canonical weights (the default) are the constants this port has always
used — the bonus families follow sahilm/fuzzy's shape (with the divergences
listed below and under "Parity divergences (sahilm/fuzzy)"), the values are
pinned by the characterization suites, and all six weights are integers:

**Bonus family inventory (mirrored vs. port-invented).** First-char, separator
and camelCase bonuses mirror families `sahilm/fuzzy` has. The adjacent-match
leg is FLAT here — one `consecutiveBonus` per matched character after the first
— where upstream compounds the run (fuzzy.go:272-277: 5, 15, 35 for runs of
1/2/3; this port scores `a`/`ab`/`abc` against `abc` at 17/24/31, a constant +7
delta). Two terms are PORT-INVENTED with no upstream counterpart: the
`matchScore: 1` per-character floor and `lowerCaseBonus` keyed on the
CANDIDATE's case. The camelCase PREDICATE is also inverted vs upstream: this
port fires the bonus when the matched candidate character is lowercase and the
PREVIOUS candidate character was uppercase (so the bonus lands on the lowercase
`a` of the `ar` match in `match('ar', 'fooBar')` → 19, indices `[4, 5]`), where
upstream rewards matching the UPPERCASE head itself (fuzzy.go:180). Upstream's
leading-character penalty (−5 per character capped at −15, fuzzy.go:29-35) and
trailing penalty (−1 per character, fuzzy.go:233-235) are NOT modeled — this
port's scoring is purely additive. The separator roster is a deliberate
SUPERSET of upstream's six: it adds `':'` (so `ssh:config` earns the separator
bonus on the `c` precisely because of that extra entry), and dropping it would
be a live ranking change for path-like strings, so it stays as shipped.
`SahilmScoring` ships `canonical()` only — no strict/lenient presets — because
inventing Sahilm presets would dress historical constants up as tuning points
upstream never had; `ScoringProfile`'s three presets stay Smith-Waterman's.

```php
use SugarCraft\Fuzzy\Matcher\SahilmMatcher;
use SugarCraft\Fuzzy\SahilmScoring;

$gum   = new SahilmMatcher();                                                  // canonical
$tuned = new SahilmMatcher(scoring: SahilmScoring::canonical()->withFirstCharBonus(0));
```

| Weight             | canonical |
|--------------------|----------:|
| `matchScore`       |         1 |
| `consecutiveBonus` |         5 |
| `separatorBonus`   |        10 |
| `camelBonus`       |        10 |
| `firstCharBonus`   |        15 |
| `lowerCaseBonus`   |         1 |

**Case sensitivity.** Matching folds case by default; `new SahilmMatcher(caseSensitive: true)`
compares the original characters — `match('g', 'GHI')` scores 16 by default and is `null`
case-sensitively. Either mode computes the bonuses from the CANDIDATE's original character
case — never the folded comparison text, and never the query's case: `match('g', 'GHI')`
earns 16 (the `G` gets no lower-case bonus) while `match('G', 'ghi')` earns 17 (the lowercase
`g` does). `caseSensitive()` and `scoring()` read the configuration in effect;
`withCaseSensitive()` and `withScoring()` return copies with one slot replaced.

**Note on thresholds (SahilmMatcher).** In `SahilmMatcher`, `match()` treats a
non-positive score as no match and returns `null`, while `matchAll()` filters
only by `$minScore` (default 1). Under the canonical weights the two agree;
passing `minScore: 0` with zeroed weights ranks score-0 rows through
`matchAll()` that `match()` refuses (measured: all-zero `SahilmScoring`,
`match('a', 'a')` → `null` while `matchAll('a', ['a', 'ab'], minScore: 0)`
returns 2 rows). `SmithWatermanMatcher` closes that gap from the other side:
its alignment core refuses a non-positive best score before the batch filter
runs, so even `minScore: 0` with a negative or zeroed `ScoringProfile` returns
0 rows there (runtime-verified) — the two matchers are not interchangeable
here, which is also why `DerivesBatching`'s derived `matchAll()` documents its
minScore asymmetry rather than reproducing it.

## Parity divergences (sahilm/fuzzy)

This is a port in sahilm/fuzzy's shape, not a byte-for-byte behavioral clone.
Every deliberate divergence, with the upstream seat (upstream HEAD
89d593d2aa):

1. **Greedy first occurrence, not lookahead.** This port advances on the FIRST
   occurrence of each query character and never backtracks; upstream peeks
   ahead for the best-scoring occurrence (fuzzy.go:212-229). Measured witness,
   pinned byte-exact by `SahilmMatcherTest`: `match('tk', 'The Black Knight')`
   scores 18 with indices `[0, 8]` — the `k` of "Black", not the `k` of
   "Knight" upstream's lookahead would select. Callers expecting gum/fzf-style
   hit sets get different selections; the lookahead-vs-greedy ruling rides the
   Phase-5 decision.
2. **Tie-break order.** Ranked output orders equal scores by haystack
   ascending (the Rank contract above); upstream keeps input order via
   `sort.Stable` (fuzzy.go:44, :112).
3. **Score ≤ 0 refuses.** A non-positive score is no match here — `match()`
   returns `null`; upstream hands back negative-score `Match`es whenever all
   pattern characters are placed (attested by the PARITY review's full read of
   fuzzy.go at HEAD 89d593d2aa; no upstream line cite is attested for this
   leg). See the threshold note above for the per-matcher shape.
4. **Code-point indices, not byte indices.** `MatchResult::$matchedIndices`
   are 0-based CODE-POINT offsets into the original haystack; upstream's
   `MatchedIndexes` are BYTE offsets into the string (fuzzy.go:17-26).
   Measured: `match('x', "a😀x")` reports `[2]` here, where upstream would
   report `5`.
5. **No NUL truncation.** Upstream truncates the candidate at the first NUL
   byte (fuzzy.go:149-155); this port has no such handling and matches across
   NUL bytes (measured: `match('b', "a\x00b")` scores in both matchers).
   Consumers that treat NUL as a string terminator must cut input themselves.
6. **Bonus model.** The camelCase predicate is inverted (fuzzy.go:180), the
   adjacent-run bonus is flat where upstream compounds (fuzzy.go:272-277),
   the leading (−5/char capped at −15, fuzzy.go:29-35) and trailing (−1/char,
   fuzzy.go:233-235) penalties are not modeled, the separator roster is a
   superset that adds `':'` (fuzzy.go:37), and the `matchScore: 1` floor and
   `lowerCaseBonus` are port-invented — all enumerated under "Sahilm weights".

## Selecting a matcher by name

```php
use SugarCraft\Fuzzy\Matcher\FuzzyMatcherFactory;

$matcher = FuzzyMatcherFactory::named('smith-waterman', ScoringProfile::strict());
$gum     = FuzzyMatcherFactory::named('sahilm', SahilmScoring::canonical());

$matcher->matchAll('app', ['apple', 'apricot']); // list<MatchResult>, ranked
```

Each matcher takes its own weight type; passing the other one (or an unknown
name) throws `InvalidArgumentException`.

## MatchResult

```php
final class MatchResult
{
    public readonly string $needle;         // Search query
    public readonly string $haystack;       // Matched candidate
    public readonly int $score;             // Higher = better match
    public readonly array $matchedIndices;  // @deprecated read via indices() — 0-based CODE-POINT indices into the original haystack (not byte offsets)
    public readonly int|string|null $candidateKey; // The key this candidate had in an ARRAY batch input (matchAll()/matchAllGenerator()); null on single-pair and non-array routes

    public static function noMatch(string $needle, string $haystack): self; // named zero-score, zero-indices carrier — isEmpty() true, isMatched() false, candidateKey null
    public function indices(): array;       // canonical accessor: the same list<int> — quickpick-style consumers use this spelling
    public function isMatched(): bool;      // score > 0
    public function isEmpty(): bool;        // no characters matched
    public function withHaystack(string $haystack): self; // immutable copies with one slot replaced (house mutate() shape — no positional rebuild needed)
    public function withIndices(array $matchedIndices): self;
    public function withScore(int $score): self;
}
```

**Case folding.** Both matchers fold case per code point (`CharFold::foldSplit()`) instead of lowercasing the whole string: `mb_strtolower` expands U+0130 (İ → i + combining dot) and context-maps Greek final sigma, which shifts every later code-point index; per-codepoint folding keeps exactly one fold element per original character, so `matchedIndices` stay truthful. Malformed UTF-8 bytes fold to `?` without desync (see Security note).

The fold is lowercasing ONLY — there is no diacritic decomposition, so a base letter never reaches its accented form: `match('cafe', 'Café')` covers `c`/`a`/`f` only (SmithWaterman scores 19 with indices `[0, 1, 2]`; Sahilm answers `null`, its all-query contract refusing the unmatched final `e`), and `match('e', 'xÉy')` is `null` in both. And the `?` that malformed bytes fold to is matchable ONLY by a literal `?` in the query: `match('a?b', "a\xffb")` scores (19 SmithWaterman, 30 Sahilm), while `match('a b', "a\xffb")` is `null` for Sahilm (SmithWaterman's local mode can still bank a run on the surrounding letters) — `?` is never a wildcard for "any character".

## Interface

Swap matchers without touching call-sites — type-hint the `FuzzyMatcher` interface, implemented by both `SmithWatermanMatcher` and `SahilmMatcher`:

```php
use SugarCraft\Fuzzy\FuzzyMatcher;

function filter(FuzzyMatcher $matcher, string $query, array $candidates): array
{
    return $matcher->matchAll($query, $candidates);
}
```

The interface is shared, the **behavior is not interchangeable**: Sahilm matches
only when the whole query appears in order — equivalent to Smith-Waterman
full-query mode permanently on — so a call-site swap silently changes scattered
partial queries from a scored hit to `null`. Construction is not interchangeable
either: the constructors take OPPOSITE shapes — `new SahilmMatcher(bool
$caseSensitive, ?SahilmScoring $scoring)` is bool-first, while
`new SmithWatermanMatcher(?ScoringProfile $profile, int $maxQueryLength, ...)`
is object-first — and a positional `new $class(...)` under a variable class
name has tripped this lib's own tests; pass named arguments when the class is
chosen at runtime. The preset surface is asymmetric on purpose:
`ScoringProfile` ships canonical/strict/lenient, `SahilmScoring` ships
`canonical()` only.

**Writing a custom ranker:** implement `match()` alone and consume the
`Concerns\DerivesBatching` trait — it derives `score()`, `matchAll()` and
`matchAllGenerator()` with behavior pinned byte-exact against both shipped
matchers, so the three derivation recipes that used to live only as interface
prose cannot drift per consumer (the `rank()`→`matchAll()` and `score()`
promotion BC-breaks are what hand-rolling cost).

## Inspection

Each matcher exposes the configuration it is running with, so UI chrome and
diagnostics can read state instead of recomputing it. `SmithWatermanMatcher`:
`profile()`, `maxQueryLength()`, `maxCandidateLength()`, `requiresFullQuery()`.
`SahilmMatcher`: `caseSensitive()`, `scoring()`. All are bare getters; the
configuration itself is immutable and changes only through the constructor or
the `with*()` copy doors. Matching itself is reached uniformly through
`FuzzyMatcher`: `match()`, `score()` (the same number
`match($query, $candidate)?->score ?? 0` would give; for `SmithWatermanMatcher`
this skips the traceback entirely — plain mode runs the two-row DP, full-query
mode runs `alignFullQuery`'s covering DP without its trace table — while
`SahilmMatcher` has no traceback to skip, so its `score()` is the same single
linear pass as `match()`, the value and not a cheaper route),
`matchAll()` and `matchAllGenerator()`. `matchAllGenerator()` is honestly
named only about its OUTPUT: ranking is a global property, so the generator
drains and sorts the WHOLE candidate list before its first yield (verified:
every input element is pulled at `rewind()`). It streams the ranked rows; it
does not stagger scoring. A lazy variant is contingent on the standing
ranking-semantics ruling, not scheduled here — callers wanting true
per-candidate streaming iterate their own list and call `match()` directly.

`MatchResultSorter::sort()` and `MatchResultSorter::sortAndSlice()` are the
ranking engine behind `matchAll()` — **supported public API**, reusable by
callers who rank their own `MatchResult` lists. The contract they implement is
the Rank contract above (score descending, haystack ascending as tiebreak,
ties stable; a negative or `null` limit means unlimited).

## Algorithm Differences

| Feature | SmithWaterman | Sahilm |
|---------|---------------|--------|
| Local alignment | ✅ | ❌ |
| Adjacent bonus | ✅ (5) | ✅ (consecutive: 5) |
| Separator bonus | ❌ | ✅ (10) |
| CamelCase bonus | ❌ | ✅ (10) |
| First-char bonus | ❌ | ✅ (15) |
| Whole query must land | ❌ (opt-in via `withRequireFullQuery()`) | ✅ (always) |
| Case sensitivity | none (always folded) | optional |
| Matching style | Best-alignment | Greedy first-occurrence |

## Canonical matcher & consumer migration

`sugar-fuzzy` is the single source of truth for fuzzy matching across the
ecosystem. Consumer migration is **complete** — no duplicate scoring core
remains outside this library:

- **`sugar-forms`** — `SugarCraft\Forms\Fuzzy\FuzzyMatcher` is a
  `@deprecated` shim whose former hand-rolled DP core was removed; every score
  now delegates to `SmithWatermanMatcher` with the default `ScoringProfile`
  (bit-equivalent to the historical constants for ASCII input). One legacy
  quirk stays shim-only: an empty candidate scores negative through the shim,
  while this library returns 0.
- **`sugar-treelist`** — `SugarCraft\TreeList\ScoringProfile` is a `class_alias` to
  this library's `ScoringProfile`, and `SugarCraft\TreeList\FuzzyMatch` is a thin
  delegating shim over `SmithWatermanMatcher` (keeping sugar-treelist's own
  `\Stringable`-item contract and input-order tiebreak). Scores are preserved
  within the length caps apart from `CharFold`'s intentional per-codepoint case
  folds (U+0130 and final sigma), where the old whole-string fold desynced
  match indices.

New code should depend on `SugarCraft\Fuzzy\*` directly.

## Security note

The highlighter is presentation-neutral and forwards unmatched haystack segments verbatim. Callers **must** sanitize candidate text (strip `\x1b`/control bytes) before display — the styler callback receives raw matched substrings only and does not sanitize. This is the correct responsibility division: sanitization belongs to the TUI render layer.

## Accessibility note

Highlighting conveys the match through color alone, which fails color-blind
users — pair it with shape cues (bold/underline) in the styler callback. ANSI
styling is never announced to screen readers: the accessible channels are the
`indices()` list on each result and `matchAll()`'s deterministic ranking
(ordering is reproducible at equal scores), and carrying that rank into
non-visual channels (plain-text listings, ARIA live regions in web UIs) is
the consumer's responsibility.

## Links

- [Smith-Waterman algorithm](https://en.wikipedia.org/wiki/Smith%E2%80%93Waterman_algorithm)
- [sahilm/fuzzy (Go)](https://github.com/sahilm/fuzzy)

[![codecov](https://codecov.io/gh/sugarcraft/sugar-fuzzy/branch/master/graph/badge.svg?flag=sugar-fuzzy)](https://codecov.io/gh/sugarcraft/sugar-fuzzy)

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.

Design antecedent: the `sahilm/fuzzy` Go matcher (see Links) — a port in its
shape with the deliberate divergences enumerated under "Parity divergences
(sahilm/fuzzy)".
