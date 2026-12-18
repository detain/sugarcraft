<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Tools\PathJail as PathContainment;
use SugarCraft\Code\Tools\PathJailInterface;

/**
 * Path isolation layer that constrains file operations to an agent's worktree.
 *
 * This is the BOUND half of candy-code's two-part path-containment design: it
 * holds one root (the sub-agent's git worktree) plus its {@see PathJailConfig},
 * and delegates every containment decision to the stateless algorithm in
 * {@see PathContainment} (`SugarCraft\Code\Tools\PathJail`). It deliberately
 * carries no containment logic of its own, so the worktree jail and the
 * workspace jail can never drift apart — see {@see PathJailInterface} for the
 * full rationale on why the two types stay separate, and for which method to
 * reach for.
 *
 * Prefer {@see resolve()}/{@see resolveForCreate()}/{@see resolveDir()}: one
 * call, and a non-null result is already proven to be inside the worktree.
 * {@see expandPath()} only joins — it proves nothing; {@see jailPath()}, its
 * former alias, now enforces the jail its name promises.
 */
final class PathJail implements PathJailInterface
{
    public function __construct(
        private readonly string $agentWorktreePath,
        private readonly PathJailConfig $config,
    ) {}

    public function root(): string
    {
        return $this->agentWorktreePath;
    }

    /**
     * The jail's per-agent policy: the read-only roots the read tools also
     * answer from (the parent checkout) and the private scratch directory —
     * the knobs that vary per sub-agent and so cannot live in the stateless
     * {@see PathContainment}. The read tools consult
     * {@see PathJailConfig::readableRoots()} behind the jail; the scratch
     * directory is also honored by {@see resolve()} and its siblings, so
     * every jailed writer accepts it without a change of its own.
     */
    public function config(): PathJailConfig
    {
        return $this->config;
    }

    /**
     * Prepend the worktree path if the given path is relative — UNCHECKED.
     *
     * Absolute paths are returned unchanged and `..` segments are left intact,
     * so the result is a candidate path and not a permission. Pair it with
     * {@see isAllowed()}, or skip both and call {@see resolve()} instead.
     */
    public function expandPath(string $path): string
    {
        if ($path === '') {
            return $this->agentWorktreePath;
        }
        if (str_starts_with($path, '/')) {
            return $path;
        }

        return $this->agentWorktreePath . '/' . $path;
    }

    /**
     * The historical name, now doing what it says: the canonical path of
     * $path inside the worktree, or an exception.
     *
     * It used to be an alias of {@see expandPath()}, which returns an
     * absolute path unchanged and leaves `..` intact — so `jailPath('/etc/passwd')`
     * answered `/etc/passwd`, a name promising containment the method never
     * provided (P8.14, audit F-J5). No in-tree caller is left
     * (Read/Edit/Write moved to {@see resolve()}/{@see resolveForCreate()},
     * Bash to {@see root()}), so the next consumer is an out-of-tree one, and
     * the one thing it must not get is the old unchecked join under a name
     * that reads as a check. It is kept rather than deleted so such a caller
     * fails loudly instead of fatally.
     *
     * Judged by {@see resolveForCreate()}: a path that does not exist yet is
     * accepted when its nearest existing ancestor is inside the worktree, as
     * the old join accepted any path; `''` means the worktree root itself.
     *
     * @throws \InvalidArgumentException when $path resolves outside the
     *         worktree (absolute elsewhere, `..` past the root, a symlink out)
     *
     * @deprecated Use {@see resolve()}/{@see resolveForCreate()}/{@see resolveDir()},
     *             which answer null instead of throwing, or {@see expandPath()}
     *             for the unchecked join.
     */
    public function jailPath(string $path): string
    {
        $resolved = $this->resolveForCreate($path === '' ? '.' : $path);
        if ($resolved === null) {
            throw new \InvalidArgumentException(
                "Path is outside the agent worktree {$this->agentWorktreePath}: {$path}",
            );
        }

        return $resolved;
    }

    /**
     * Check whether the given EXISTING path resolves to a location inside the
     * worktree.
     *
     * Existence-strict: a path that does not exist answers false, because
     * `realpath()` has nothing to resolve and containment therefore cannot be
     * proven. For file creation use {@see resolveForCreate()}, which anchors on
     * the nearest ancestor that does exist instead of probing by hand.
     *
     * The containment test itself is {@see PathContainment::resolve()}, which
     * also canonicalises the worktree root — so a worktree reached through a
     * symlinked temp directory is judged correctly, where the previous raw
     * string prefix comparison would have rejected everything inside it.
     *
     * ## What "equivalent to the old check" is scoped to
     *
     * Replayed against the hand-rolled `realpath()`-vs-raw-prefix predicate
     * this replaced, the pair `resolve() !== null && file_exists()` gives
     * IDENTICAL verdicts on every path of a 44-path corpus — but only when the
     * configured root is ALREADY CANONICAL. Read that number as scoped, not as
     * unconditional: with a root reached through a symlink, or one carrying a
     * trailing slash, the same corpus diverges on 17 paths each, every one of
     * them OLD=DENY → NEW=ALLOW, and every newly-allowed target canonicalising
     * inside `realpath($root)`. That is the strengthening, not a loosening: the
     * old predicate compared against the raw configured string, so a jail
     * spelled `/tmp/link` (→ `/tmp/real`) denied every file inside its OWN
     * worktree. Nothing outside `realpath($root)` was newly allowed in either
     * direction.
     */
    public function isAllowed(string $path): bool
    {
        $resolved = PathContainment::resolve($this->agentWorktreePath, $path);

        // resolve() lets a not-yet-existing file through when its parent is in
        // the jail; isAllowed()'s older, narrower contract does not, and Write
        // depends on that distinction to route creation at resolveForCreate().
        return $resolved !== null && file_exists($resolved);
    }

    /**
     * The canonical path of $path inside the worktree — or, for an ABSOLUTE
     * path the worktree refuses, inside the agent's scratch directory
     * ({@see PathJailConfig::$scratchDir}), or under an allow-glob the agent
     * was granted ({@see PathJailConfig::$allowGlobs}). A relative name
     * always belongs to the worktree, so neither widening answers one.
     */
    public function resolve(string $path): ?string
    {
        return PathContainment::resolve($this->agentWorktreePath, $path)
            ?? $this->inScratch($path, PathContainment::resolve(...))
            ?? $this->inAllowedGlob($path, PathContainment::resolve(...), needsWrite: false);
    }

    public function resolveForCreate(string $path): ?string
    {
        return PathContainment::resolveForCreate($this->agentWorktreePath, $path)
            ?? $this->inScratch($path, PathContainment::resolveForCreate(...))
            ?? $this->inAllowedGlob($path, PathContainment::resolveForCreate(...), needsWrite: true);
    }

    public function resolveDir(string $path): ?string
    {
        return PathContainment::resolveDir($this->agentWorktreePath, $path)
            ?? $this->inScratch($path, PathContainment::resolveDir(...))
            ?? $this->inAllowedGlob($path, PathContainment::resolveDir(...), needsWrite: false);
    }

    /**
     * The named-path widening: an absolute candidate is answered when it
     * containment-resolves under some allow-glob's base directory AND matches
     * that glob's pattern — a base merely being listed is never a permission.
     * Creation asks ($needsWrite) only `rw` patterns; reads answer under `r`
     * or `rw`. A hidden root swallows both, always: widening one agent never
     * uncovers a sibling run's tree.
     *
     * @param \Closure(string, string): ?string $resolver
     */
    private function inAllowedGlob(string $path, \Closure $resolver, bool $needsWrite): ?string
    {
        if ($path === '' || !($path[0] === '/' || (strlen($path) >= 2 && ctype_alpha($path[0]) && $path[1] === ':'))) {
            return null;
        }

        foreach ($this->config->allowGlobs as $entry) {
            if ($needsWrite && $entry['mode'] !== 'rw') {
                continue;
            }

            // Containment is anchored on the pattern's literal base; the
            // pattern itself decides whether the hit is inside the grant.
            $hit = $resolver(PathJailConfig::baseOf($entry['path']), $path);
            if ($hit !== null && PathJailConfig::globMatch($entry['path'], $hit) && !$this->config->hides($hit)) {
                return $hit;
            }
        }

        return null;
    }

    /**
     * @param \Closure(string, string): ?string $resolver
     */
    private function inScratch(string $path, \Closure $resolver): ?string
    {
        $scratch = $this->config->scratchDir;
        if ($scratch === null || $path === '' || !($path[0] === '/' || (strlen($path) >= 2 && ctype_alpha($path[0]) && $path[1] === ':'))) {
            return null;
        }

        return $resolver($scratch, $path);
    }
}
