<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * Configuration for {@see PathJail} path isolation: the per-agent policy that
 * sits on the bound jail rather than in the stateless containment algorithm
 * ({@see \SugarCraft\Code\Tools\PathJail}), whose answer ("is this path inside
 * that root?") is the same for everyone.
 *
 * Three knobs, all for a sub-agent jailed to its own git worktree:
 *
 * - {@see $readRoots}: absolute directories the read-only file tools (Read,
 *   Grep, Glob, Ls) also answer from — the parent checkout the worktree was
 *   cut from. A reviewer briefed to read `reviews/plan.md` in the main tree
 *   used to get "path outside worktree" and fall back to Bash, which the
 *   escape hook then denied too. Writes never consult this list.
 * - {@see $scratchDir}: one private directory OUTSIDE the worktree that the
 *   agent may write to and read from, exported to its Bash as `TMPDIR`. Notes
 *   and verdicts written there survive the worktree being removed when the
 *   run made no commits, which is where reviewer verdicts used to be lost.
 *
 * - {@see $hiddenRoots}: directories under a read root that the read tools
 *   still refuse — the worktrees directory, where the sibling runs' trees and
 *   scratch directories sit when it lies inside the parent checkout. The
 *   agent's own scratch directory is the one place under them it reads.
 *
 * S-X06 (2026-12-17): this class's with*() methods hand-carry their
 * constructor inputs (fewer than seven, so exempt from the mutate() sweep);
 * the ruling and its guard live in tests/Support/MutateDriftGuardTest.php.
 */
final class PathJailConfig
{
    /**
     * @param list<string> $readRoots absolute directories read beside the root
     * @param ?string $scratchDir an absolute, existing private scratch directory
     * @param list<string> $hiddenRoots absolute directories the read roots do not reach into
     */
    public function __construct(
        public readonly array $readRoots = [],
        public readonly ?string $scratchDir = null,
        public readonly array $hiddenRoots = [],
    ) {}

    /**
     * This config reading also from $roots (absolute directories; an entry
     * that is not one is dropped, so a misconfigured root cannot widen the
     * jail to a relative name).
     *
     * @param list<string> $roots
     */
    public function withReadRoots(array $roots): self
    {
        $kept = array_values(array_filter(
            $roots,
            static fn(string $root): bool => $root !== '' && is_dir($root),
        ));

        return new self($kept, $this->scratchDir, $this->hiddenRoots);
    }

    /** This config with $dir (or none) as the agent's private scratch directory. */
    public function withScratchDir(?string $dir): self
    {
        return new self($this->readRoots, $dir === '' ? null : $dir, $this->hiddenRoots);
    }

    /**
     * This config refusing reads under $roots even where a read root covers
     * them (canonicalized; an entry that is not a directory is dropped).
     *
     * @param list<string> $roots
     */
    public function withHiddenRoots(array $roots): self
    {
        $kept = [];
        foreach ($roots as $root) {
            $real = $root === '' ? false : realpath($root);
            if ($real !== false && is_dir($real)) {
                $kept[] = $real;
            }
        }

        return new self($this->readRoots, $this->scratchDir, array_values(array_unique($kept)));
    }

    /**
     * Whether a read of the canonical $path is refused although a read root
     * covers it: it lies under a hidden root and not in the scratch directory.
     */
    public function hides(string $path): bool
    {
        if ($this->scratchDir !== null && \SugarCraft\Core\Util\PathJail::within($path, $this->scratchDir)) {
            return false;
        }
        foreach ($this->hiddenRoots as $root) {
            if (\SugarCraft\Core\Util\PathJail::within($path, $root)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every directory a READ may resolve under beside the jail's own root:
     * the read roots, then the scratch directory.
     *
     * @return list<string>
     */
    public function readableRoots(): array
    {
        return $this->scratchDir === null ? $this->readRoots : [...$this->readRoots, $this->scratchDir];
    }
}
