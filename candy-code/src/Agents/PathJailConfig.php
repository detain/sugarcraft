<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * Configuration for {@see PathJail} path isolation: the per-agent policy that
 * sits on the bound jail rather than in the stateless containment algorithm
 * ({@see \SugarCraft\Code\Tools\PathJail}), whose answer ("is this path inside
 * that root?") is the same for everyone.
 *
 * Four knobs, all for a sub-agent jailed to its own git worktree:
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
 * - {@see $allowGlobs}: named PATHS, not roots — the jail was all-or-nothing:
 *   reads widened by root and writes had exactly one scratch directory, so an
 *   agent confined to a worktree could not deliver a verdict file to the one
 *   place the operator reads it (a directory under the run tree is a root,
 *   and a root is all of it). Each entry is a glob pattern and a mode: `r`
 *   lets the read tools answer under it, `rw` also lets a writer create in
 *   it. A hidden root still beats an allow-glob — widening never unhides a
 *   sibling run — and a relative pattern anchors at the run root the jail was
 *   built with, so a preset can spell `./reviews/exec/**` or `~/notes/**`
 *   instead of an operator's absolute path.
 *
 * - {@see $ceiling}: the config of the worktree run that launched this one.
 *   A pattern here answers only what that run reaches too, so a preset cannot
 *   carry a delegation past the run it was launched from ({@see narrowedTo()},
 *   {@see boundedBy()}).
 *
 * - {@see $ownTree}: set on a ceiling only, the tree its run works in, which
 *   that run may write to without any pattern saying so.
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
     * @param list<array{path:string,mode:string,within?:string}> $allowGlobs absolute glob
     *                         patterns with mode `r` (reads) or `rw` (reads and writes); one
     *                         `within` a directory never opens a place outside it
     * @param ?self $ceiling the config whose patterns bound these, or null for no bound
     * @param ?string $ownTree the canonical tree of the run a ceiling speaks for
     */
    public function __construct(
        public readonly array $readRoots = [],
        public readonly ?string $scratchDir = null,
        public readonly array $hiddenRoots = [],
        public readonly array $allowGlobs = [],
        public readonly ?self $ceiling = null,
        public readonly ?string $ownTree = null,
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

        return new self($kept, $this->scratchDir, $this->hiddenRoots, $this->allowGlobs, $this->ceiling, $this->ownTree);
    }

    /** This config with $dir (or none) as the agent's private scratch directory. */
    public function withScratchDir(?string $dir): self
    {
        return new self($this->readRoots, $dir === '' ? null : $dir, $this->hiddenRoots, $this->allowGlobs, $this->ceiling, $this->ownTree);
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

        return new self($this->readRoots, $this->scratchDir, array_values(array_unique($kept)), $this->allowGlobs, $this->ceiling, $this->ownTree);
    }

    /**
     * This config widened along $globs — each `['path' => glob, 'mode' =>
     * 'r'|'rw']`. Patterns are normalized against $anchor here, once: `~/`
     * anchors at the home directory, a bare or `./`-relative pattern at the
     * anchor root (the run root the jail was built with), and an absolute
     * pattern is kept as written. A malformed entry is refused loudly rather
     * than silently dropped: a jailAllow the operator believes is working is
     * load-bearing for a verdict the run must deliver.
     *
     * @param list<array{path?:mixed,mode?:mixed,within?:mixed}> $globs
     */
    public function withAllowGlobs(array $globs, string $anchor = ''): self
    {
        $kept = [];
        foreach ($globs as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException(
                    'jailAllow entries must be maps of {path, mode}, got ' . get_debug_type($entry) . '.',
                );
            }

            $path = is_string($entry['path'] ?? null) ? trim($entry['path']) : '';
            if ($path === '') {
                throw new \InvalidArgumentException('jailAllow entry carries no path pattern.');
            }

            $mode = is_string($entry['mode'] ?? null) ? strtolower(trim($entry['mode'])) : 'rw';
            if ($mode !== 'r' && $mode !== 'rw') {
                throw new \InvalidArgumentException(
                    "jailAllow mode for {$path} must be 'r' or 'rw', got {$entry['mode']}.",
                );
            }

            $kept[] = ['path' => self::anchorPattern($path, $anchor), 'mode' => $mode]
                + (\is_string($entry['within'] ?? null) ? ['within' => $entry['within']] : []);
        }

        return new self($this->readRoots, $this->scratchDir, $this->hiddenRoots, $kept, $this->ceiling, $this->ownTree);
    }

    /**
     * This config for a run nested in the one it belongs to: the same roots,
     * with $globs in place of this config's patterns and bounded by them.
     *
     * @param list<array{path?:mixed,mode?:mixed,within?:mixed}> $globs
     */
    public function narrowedTo(array $globs, string $anchor = ''): self
    {
        return $this->boundedBy($this, $globs, $anchor);
    }

    /**
     * This config as the bound of a run launched from its own run into another
     * tree: beside the patterns it answers for $tree, which its run works in,
     * for the scratch directory and, to a read, for the read roots.
     */
    public function asCeiling(string $tree): self
    {
        $real = realpath($tree);

        return new self($this->readRoots, $this->scratchDir, $this->hiddenRoots, $this->allowGlobs, $this->ceiling, $real === false ? $tree : $real);
    }

    /**
     * This config with $globs as its patterns, none of them reaching further
     * than $ceiling does. A pattern that shares no directory with what is
     * reached there can answer nothing and is left out, so what is listed is
     * what may be reached.
     *
     * @param list<array{path?:mixed,mode?:mixed,within?:mixed}> $globs
     */
    public function boundedBy(self $ceiling, array $globs, string $anchor = ''): self
    {
        $bounds = array_map(static fn (array $bound): array => [self::anchorOf($bound['path']), $bound['mode']], $ceiling->allowGlobs);
        if ($ceiling->ownTree !== null) {
            foreach (['rw' => $ceiling->ownPlaces(), 'r' => $ceiling->readRoots] as $mode => $roots) {
                foreach ($roots as $root) {
                    $bounds[] = [$root, $mode];
                }
            }
        }
        $kept = [];
        foreach ($this->withAllowGlobs($globs, $anchor)->allowGlobs as $entry) {
            $modes = [];
            foreach ($bounds as [$theirs, $mode]) {
                $mine = self::anchorOf($entry['path']);
                if (self::underneath($mine, $theirs) || self::underneath($theirs, $mine)) {
                    $modes[] = $mode;
                }
            }
            if ($modes !== []) {
                $kept[] = ['mode' => \in_array('rw', $modes, true) ? $entry['mode'] : 'r'] + $entry;
            }
        }

        return new self($this->readRoots, $this->scratchDir, $this->hiddenRoots, $kept, $ceiling, $this->ownTree);
    }

    /**
     * The places a ceiling's run may write to without a pattern, which no
     * hidden root and no bound of its own takes away.
     *
     * @return list<string>
     */
    private function ownPlaces(): array
    {
        return $this->ownTree === null ? [] : array_values(array_filter([$this->ownTree, $this->scratchDir], static fn (?string $place): bool => $place !== null));
    }

    private function isOwnPlace(string $path): bool
    {
        return array_filter($this->ownPlaces(), static fn (string $place): bool => self::underneath($path, $place)) !== [];
    }

    /**
     * Normalize a declared pattern to absolute form: `~/...` at the owned
     * home directory (refused when there is none), an absolute path as
     * written, and anything else (bare or `./`-prefixed) at $anchor, falling
     * back to the process working directory when no anchor was threaded.
     */
    public static function anchorPattern(string $path, string $anchor = ''): string
    {
        if (str_starts_with($path, '~/')) {
            // owned(), not path(): a `~/` pattern widens what a confined agent
            // may write, and path()'s temp-directory stand-in would let a
            // missing HOME widen it into a directory other local users share.
            $home = \SugarCraft\Code\Support\HomeDirectory::owned();
            if ($home === null) {
                throw new \InvalidArgumentException(
                    "jailAllow pattern {$path} names the home directory, and this user has no home directory it owns.",
                );
            }

            return rtrim($home, '/') . '/' . substr($path, 2);
        }

        if ($path[0] === '/') {
            return $path;
        }

        $root = $anchor !== '' ? $anchor : (string) getcwd();

        return rtrim($root, '/') . '/' . (str_starts_with($path, './') ? substr($path, 2) : $path);
    }

    /**
     * Whether a WRITES-flavored resolution of the canonical $path may land:
     * an `rw` glob matches it and no hidden root swallows it. Reads never
     * consult this — they go through {@see readAllowed()}.
     */
    public function writeAllowed(string $path): bool
    {
        return $this->matches($path, true);
    }

    /**
     * Whether a READ of the canonical $path may answer: any matching glob
     * (`r` or `rw`) that is not swallowed by a hidden root.
     */
    public function readAllowed(string $path): bool
    {
        return $this->matches($path, false);
    }

    /**
     * The existing directories behind the `rw` patterns — the bind list the
     * Bash sandbox and its escape hook need so a command writing to an
     * allowed verdict path is not refused as an escape. Missing bases are
     * dropped: bwrap cannot bind a directory that is not there (and
     * {@see writeAllowed()} never answers inside one either, because the
     * create-side containment anchors below an existing directory).
     *
     * ASK EACH TIME, never keep the answer: Bash is let into the whole
     * directory, by name, so a link put in its place after the launch would
     * open whatever it points at. A base that has left the directory its
     * pattern is bound to is not listed.
     *
     * @return list<string>
     */
    public function writableBases(): array
    {
        $bases = $this->ownPlaces();
        foreach ($this->allowGlobs as $entry) {
            if ($entry['mode'] !== 'rw') {
                continue;
            }
            $base = self::baseOf($entry['path']);
            if (!is_dir($base) || $this->hides($base . '/placeholder')
                || (isset($entry['within']) && !self::staysInside($entry['path'], $entry['within']))) {
                continue;
            }
            if ($this->ceiling === null) {
                $bases[] = $base;

                continue;
            }
            // The narrower of the two directories, where one holds the other,
            // by where they are: a base may be spelled through a link.
            foreach ($this->ceiling->writableBases() as $bound) {
                [$here, $there] = [(string) realpath($base), (string) realpath($bound)];
                if (self::underneath($here, $there)) {
                    $bases[] = $base;
                } elseif (self::underneath($there, $here)) {
                    $bases[] = $bound;
                }
            }
        }

        return array_values(array_unique($bases));
    }

    /**
     * The canonical path an ABSOLUTE $path resolves to under some allow-glob,
     * or null: it must be contained by the pattern's literal directory, match
     * the pattern and not lie under a hidden root. $needsWrite asks the `rw`
     * patterns only; a read answers under either mode.
     *
     * @param \Closure(string, string): ?string $resolver the containment
     *        check for the intent (read, create or directory)
     */
    public function resolveAllowed(string $path, \Closure $resolver, bool $needsWrite): ?string
    {
        foreach ($this->allowGlobs as $entry) {
            if ($needsWrite && $entry['mode'] !== 'rw') {
                continue;
            }

            // Containment is anchored on the pattern's literal directory; the
            // pattern itself decides whether the hit is inside the grant.
            $hit = $resolver(self::anchorOf($entry['path']), $path);
            if ($hit === null) {
                continue;
            }
            // A missing leaf comes back as it was spelled; settle its parent,
            // so a `..` or a link cannot match the pattern and land elsewhere.
            $parent = file_exists($hit) ? false : realpath(\dirname($hit));
            $hit = $parent === false ? $hit : rtrim($parent, '/') . '/' . basename($hit);
            if (self::globMatch($entry['path'], $hit) && !$this->hides($hit) && ($this->ceiling?->matches($hit, $needsWrite) ?? true)) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * The canonical directory $path names, when an allow-glob grants its whole
     * tree (a `**` ending) — the only kind a listing or search may walk, since
     * a walk shows everything below it. `/notes/*.md` answers a read of each
     * such file and no walk of `/notes`.
     */
    public function resolveAllowedTree(string $path): ?string
    {
        if ($path === '' || $path[0] !== '/') {
            return null;
        }
        if ($this->ownTree !== null) {
            if ($this->isOwnPlace($path)) {
                return $path;
            }
            // The run this speaks for skips its hidden roots on a walk; the
            // run it bounds does not know them.
            if (array_filter($this->hiddenRoots, static fn (string $root): bool => self::underneath($root, $path)) !== []) {
                return null;
            }
            if ($this->isReadRoot($path)) {
                return $path;
            }
        }
        foreach ($this->allowGlobs as $entry) {
            if (!str_ends_with($entry['path'], '**')) {
                continue;
            }
            $hit = \SugarCraft\Code\Tools\PathJail::resolveDir(self::anchorOf($entry['path']), $path);
            // The probe stands for any name at all in the directory: a byte no
            // pattern spells, so only a wildcard can match it.
            if ($hit !== null && self::globMatch($entry['path'], rtrim($hit, '/') . "/\x01") && !$this->hides($hit)
                && ($this->ceiling === null || $this->ceiling->resolveAllowedTree($hit) !== null)) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * Whether a read of the canonical $path is refused although a read root
     * covers it: it lies under a hidden root and not in the scratch directory.
     * The test is prefix-based rather than an existence-resolving containment
     * check, because the creation paths it now also guards are exactly the
     * ones that do not exist yet — a dangling leaf must still be hidden when
     * its directory is.
     */
    public function hides(string $path): bool
    {
        if ($this->scratchDir !== null && self::underneath($path, $this->scratchDir)) {
            return false;
        }
        foreach ($this->hiddenRoots as $root) {
            if (self::underneath($path, $root)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the canonicalized $path is $boundary itself or below it. Both
     * sides are canonical text by contract: hidden roots and the scratch
     * directory are realpathed at entry, and every resolver hands back a
     * settled path, so a plain prefix test cannot be fooled by traversal.
     */
    private static function underneath(string $path, string $boundary): bool
    {
        return $path === $boundary || str_starts_with($path, rtrim($boundary, '/') . '/');
    }

    /**
     * Every directory a READ may resolve under beside the jail's own root:
     * the read roots, then the scratch directory. The allow-globs are not
     * among them: a root is readable in full, and a pattern grants only what
     * it matches ({@see resolveAllowed()}, {@see resolveAllowedTree()}).
     *
     * @return list<string>
     */
    public function readableRoots(): array
    {
        $roots = $this->readRoots;
        if ($this->scratchDir !== null) {
            $roots[] = $this->scratchDir;
        }

        return $roots;
    }

    private function isReadRoot(string $path): bool
    {
        return !$this->hides($path)
            && array_filter($this->readRoots, static fn (string $root): bool => self::underneath($path, (string) realpath($root))) !== [];
    }

    /**
     * @param bool $needsWrite true to require an `rw` pattern
     */
    private function matches(string $path, bool $needsWrite): bool
    {
        if ($path === '') {
            return false;
        }
        if ($this->ownTree !== null && ($this->isOwnPlace($path) || (!$needsWrite && $this->isReadRoot($path)))) {
            return true;
        }

        foreach ($this->allowGlobs as $entry) {
            if ($needsWrite && $entry['mode'] !== 'rw') {
                continue;
            }
            if (self::globMatch($entry['path'], $path) && !$this->hides($path) && ($this->ceiling?->matches($path, $needsWrite) ?? true)) {
                return true;
            }
        }

        return false;
    }

    /** The directory part of a pattern: everything before its first wildcard. */
    public static function baseOf(string $pattern): string
    {
        $cut = strcspn($pattern, '*?');
        $base = rtrim(substr($pattern, 0, $cut), '/');

        return $base === '' ? '/' : $base;
    }

    /**
     * The deepest directory a pattern spells out in full. Unlike
     * {@see baseOf()}, a wildcard in the middle of a name does not leave half
     * a name behind: `/tmp/rp-?/x` anchors at `/tmp`, not at `/tmp/rp-`,
     * which no directory answers to. Wider than the grant by design, so it is
     * only ever paired with {@see globMatch()} and never bound or listed.
     */
    private static function anchorOf(string $pattern): string
    {
        $literal = substr($pattern, 0, strcspn($pattern, '*?'));
        $cut = strrpos($literal, '/');

        return $cut === false || $cut === 0 ? '/' : substr($literal, 0, $cut);
    }

    /**
     * Whether the pattern $path can only ever name places inside $root as the
     * disk stands: no `..` in it, and what it spells out before its first
     * wildcard, or the nearest directory of that which exists, inside $root
     * with every link followed. The last name counts too: `./link` is a
     * pattern whose directory is the project and whose target need not be.
     */
    public static function staysInside(string $path, string $root): bool
    {
        $real = $root === '' ? false : realpath($root);
        if ($real === false || \in_array('..', explode('/', $path), true)) {
            return false;
        }
        try {
            $pattern = self::anchorPattern($path, $root);
        } catch (\InvalidArgumentException) {
            return false;
        }
        // PHP remembers what a path resolved to for two minutes, and a command
        // that puts a link there does not tell it.
        clearstatcache(true);
        foreach ([self::anchorOf($pattern), self::baseOf($pattern)] as $base) {
            while (!file_exists($base) && !is_link($base) && $base !== \dirname($base)) {
                $base = \dirname($base);
            }
            $base = realpath($base);
            if ($base === false || !self::underneath($base, $real)) {
                return false;
            }
        }

        return true;
    }

    /**
     * fnmatch-shaped matching in the jail's own dialect: `**` crosses path
     * separators, `*` does not, `?` stands for one character. Written out
     * rather than delegated so `/**` means "this directory and everything in
     * it" — the spelling the preset examples carry.
     */
    public static function globMatch(string $pattern, string $path): bool
    {
        $regex = '#^';
        $i = 0;
        $length = strlen($pattern);
        while ($i < $length) {
            if (str_starts_with(substr($pattern, $i), '**')) {
                $regex .= '.*';
                $i += 2;
                // 'a/**' also names the directory itself being addressed
                // through a child; a trailing '/**' after text keeps its
                // separator literal, so '/x/**' never matches '/x' alone.
                continue;
            }
            $char = $pattern[$i];
            if ($char === '*') {
                $regex .= '[^/]*';
            } elseif ($char === '?') {
                $regex .= '[^/]';
            } else {
                $regex .= preg_quote($char, '#');
            }
            $i++;
        }
        $regex .= '$#';

        return preg_match($regex, $path) === 1;
    }
}
