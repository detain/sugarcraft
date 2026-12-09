<?php

declare(strict_types=1);

namespace SugarCraft\Ignore;

/**
 * A directory walk that never re-asks about what an ignored directory hides.
 *
 * gitignore(5) law: 'It is not possible to re-include a file if a parent
 * directory of that file is excluded' — once a directory is hidden, every
 * path under it is hidden by that same verdict, whatever any deeper rule
 * says. IgnoreRules already honors this per call; the walker makes it O(1)
 * and lets IO-owning callers (status walkers, file searches, sync trees)
 * skip the directory itself: {@see enters()} answers before the first
 * readdir(), and {@see visible()} filters a prepared stream for callers who
 * enumerate first and ask later.
 *
 * A directory's verdict is recorded as it is paid for. From then on, every
 * path beneath it is answered from the recorded rule — no rule scan, no
 * ancestor re-walk. The recording is bounded ({@see PRUNED_CAP}) and
 * eviction is O(1) at the oldest end, so a flood of distinct ignored trees
 * cannot grow memory; correctness stays with the engine's ancestor-first
 * law. Evicting a recorded directory loses speed only: the path falls back
 * to the full engine and is given the same answer — the lattice is a cache,
 * never a second authority.
 *
 * @see IgnoreRules for the 'memos are caches, not state' discipline this
 * mirrors: the walker is final, its one with*() returns a FRESH instance,
 * and its verdicts are a pure function of its ruleset.
 *
 * Mirrors git's own walk discipline — gitstatus never opens excluded
 * directories, and it never re-includes a file from beneath one.
 */
final class IgnoreWalker
{
    /**
     * Ceiling on recorded directories. Every entry stands for a whole
     * subtree, so this covers any real repository; the bound is what keeps a
     * hostile flood of ignored trees from growing memory.
     */
    public const PRUNED_CAP = 4096;

    public readonly IgnoreRules $rules;

    /**
     * Recorded directories: `path => deciding rule`, stored oldest-first so
     * the freshest entry sits at the end. Bounded by {@see PRUNED_CAP}; the
     * value, not a recomputed verdict, is what a pruned path answers with.
     *
     * @var array<string, string>
     */
    private array $pruned = [];

    /** Engine verdicts actually paid for. */
    private int $verdicts = 0;

    /** Paths answered from the recorded lattice, engine untouched. */
    private int $prunedHits = 0;

    private function __construct(IgnoreRules $rules)
    {
        $this->rules = $rules;
    }

    public static function over(IgnoreRules $rules): self
    {
        return new self($rules);
    }

    /**
     * A walker over $rules, starting CLEAN. The pruned lattice recorded the
     * OLD ruleset's verdicts, and those are the only memo entries in this
     * library that could produce a WRONG answer under a changed ruleset:
     * a directory hidden before may be visible now, and replaying the stale
     * record would hide files the new rules reveal. Everything else here is
     * a pure-function cache; this one is reset, not inherited.
     */
    public function withRules(IgnoreRules $rules): self
    {
        return new self($rules);
    }

    /**
     * Should the walk descend into $dirPath? Null says yes (it is visible);
     * a non-null answer is the deciding rule hiding it — and the whole
     * subtree with it, so the caller never has to open the directory at all.
     */
    public function enters(string $dirPath): ?string
    {
        return $this->ignores($dirPath, true);
    }

    /**
     * The deciding rule hiding $path, or null when it is visible — the same
     * answer {@see IgnoreRules::ignores()} gives, served from the recorded
     * lattice when a known-hidden directory covers the path.
     */
    public function ignores(string $path, bool $isDir): ?string
    {
        $covered = $this->underPrune($path, $isDir);
        if ($covered !== null) {
            $this->prunedHits++;

            return $covered;
        }

        $this->verdicts++;
        $verdict = $this->rules->ignores($path, $isDir);
        if ($isDir && $verdict !== null) {
            $this->rememberPrune($path, $verdict);
        }

        return $verdict;
    }

    /**
     * The visible slice of a stream of `[path, isDir]` entries — a
     * generator, so a caller that enumerates lazily never asks about more
     * than it consumes. Exactly the flat filter over $this->rules, plus the
     * recording that makes repeat walks cheap.
     *
     * @param iterable<array{0: string, 1: bool}> $entries
     *
     * @return \Generator<array{0: string, 1: bool}>
     */
    public function visible(iterable $entries): \Generator
    {
        foreach ($entries as $entry) {
            if ($this->ignores($entry[0], $entry[1]) === null) {
                yield $entry;
            }
        }
    }

    /** Engine verdicts paid for so far. */
    public function verdicts(): int
    {
        return $this->verdicts;
    }

    /** Paths answered from the recorded lattice so far. */
    public function prunedHits(): int
    {
        return $this->prunedHits;
    }

    /**
     * The deciding rule if a RECORDED directory covers $path, else null.
     * The caller's kind decides whether the path's own name may match a
     * record: a directory asked about itself is covered (that is the
     * 'do not open it' contract); a file under a same-named record is not
     * (a file is not beneath a directory it merely shares a name with).
     */
    private function underPrune(string $path, bool $isDir): ?string
    {
        if ($this->pruned === []) {
            return null;
        }

        $segments = explode('/', $path);
        $last = count($segments) - 1;
        for ($i = 0; $i <= $last; $i++) {
            if ($i === $last && !$isDir) {
                continue;
            }
            $prefix = implode('/', array_slice($segments, 0, $i + 1));
            if (isset($this->pruned[$prefix])) {
                $rule = $this->pruned[$prefix];
                // Freshness touch: re-append so the hottest trees stay
                // inside the ceiling. Unset first keeps insertion order.
                unset($this->pruned[$prefix]);
                $this->pruned[$prefix] = $rule;

                return $rule;
            }
        }

        return null;
    }

    /**
     * Record a directory whose verdict is now owed to every path beneath
     * it. reset()/key() eviction is O(1) — a shift that walks the array is
     * the quadratic trap this replaces; the same discipline as IgnoreRules'
     * verdict memo.
     */
    private function rememberPrune(string $dirPath, string $rule): void
    {
        unset($this->pruned[$dirPath]);
        $this->pruned[$dirPath] = $rule;
        while (count($this->pruned) > self::PRUNED_CAP) {
            reset($this->pruned);
            unset($this->pruned[key($this->pruned)]);
        }
    }
}
