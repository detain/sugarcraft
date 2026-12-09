<?php

declare(strict_types=1);

namespace SugarCraft\Ignore;

/**
 * Single-line gitignore matching: one pattern, one path, one answer.
 *
 * {@see IgnoreRules} is the ruleset walk — precedence, negation, ancestor
 * hiding, nested ignore files. This class answers the question underneath
 * it: does THIS line accept THIS path? A caller that already knows its rule
 * (a `--ignore-glob` argument, an editor showing *why* a line applies, a
 * test asserting one pattern's language) gets the same engine without
 * inventing a fake repository around a single line.
 *
 * The line is parsed exactly as gitignore(5) reads it, with three contracts
 * pinned by tests:
 *
 * - Polarity is the ruleset's business. A leading `!` marks a re-inclusion
 *   rule, so `matches()` answers for the pattern BODY — `!keep` returns true
 *   for `keep`. Turning polarity into a verdict is {@see IgnoreRules}' job,
 *   and this method never duplicates that authority.
 * - A line git itself would skip (blank, `# comment`, a bare `!`) is a rule
 *   that can never fire: false, not null. Absence of a rule is decidable.
 * - `null` means undecidable-within-budget, never "no match". The same duel
 *   the engine runs — PCRE for shapes proven cheap, the exact automaton
 *   otherwise ({@see Automaton}) — and a pattern whose automaton walk
 *   starves answers null instead of guessing.
 *
 * Cost note: a stateless call cannot share one compiled automaton across
 * repeated identical lines, so a walk of many paths should prefer
 * {@see IgnoreRules} or {@see IgnoreWalker}; this is the one-shot door,
 * priced for one-shot use.
 *
 * Mirrors git's gitignore(5) pattern language.
 */
final class Glob
{
    /**
     * Does $patternLine accept $path?
     *
     * @param string $patternLine one gitignore line, parsed as {@see Pattern}
     *                            parses it (anchors, `**`, classes, escapes,
     *                            trailing `/`, `!`-polarity stripped to the body)
     * @param string $path        repository-relative path, `/`-separated
     * @param bool   $isDir       whether the path names a directory — a
     *                            trailing-`/` rule only accepts directories,
     *                            and no path string can answer that alone
     *
     * @return bool|null true accepted, false rejected, null undecidable-in-budget
     */
    public static function matches(string $patternLine, string $path, bool $isDir = false): ?bool
    {
        $pattern = Pattern::parse($patternLine);
        if ($pattern === null) {
            // A line git skips is a rule that never fires: decidable no.
            return false;
        }

        if ($pattern->dirOnly && !$isDir) {
            return false;
        }

        if ($pattern->pcre) {
            $fast = $pattern->pcreMatch($path);
            if ($fast !== null) {
                return $fast;
            }
            // PCRE errored (limits, pathological input); the automaton below
            // re-answers from the same token stream — an error is not a verdict.
        }

        return Automaton::for($pattern)->match($path);
    }
}
