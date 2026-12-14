<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools;

use SugarCraft\Code\Support\ToolOutputSpill;
use SugarCraft\Core\Util\WindowsPath;

/**
 * The path-containment ALGORITHM — the one place that decides whether a path
 * is inside a given root.
 *
 * Stateless and static: the root is a parameter, because the callers that use
 * it (Read/Edit/Write/Glob/Grep, jailed to the workspace `--root`) receive
 * that root per invocation rather than holding a jail object.
 *
 * Its counterpart is {@see \SugarCraft\Code\Agents\PathJail}, a jail BOUND to
 * a sub-agent's git worktree, which implements {@see PathJailInterface} and
 * delegates every one of its decisions back here. Read `PathJailInterface`'s
 * class doc-comment before adding a third path check anywhere: it records why
 * the two types exist, which method to call for which intent, and the parity
 * test that keeps them from diverging.
 *
 * Every method here is fail-closed and returns an absolute path proven to be
 * inside `$root`, or `null` for "rejected". `null` is never "unknown" — a
 * caller may treat it as a hard denial.
 *
 * ## The spill allow-list (the one path outside `$root`)
 *
 * {@see resolve()} — and only it — also accepts a SAVED TOOL OUTPUT file
 * (roadmap 2.8, {@see ToolOutputSpill}): a result over its budget is shown as a
 * preview plus the path of a file holding the rest, and that file lives in a
 * per-user temp store, not in the workspace. The exception is deliberately
 * narrow: the file must already exist, be a regular file, carry a spill file's
 * name, and sit directly in the store (or one session directory of it) while
 * the store passes the same owner-only `lstat()` verdict that guards writing
 * into it. `resolveForCreate()` and `resolveDir()` do not consult it, so
 * nothing can be created there and no directory there can be walked; `Edit`,
 * the one writer that goes through `resolve()`, refuses a spill path by name.
 *
 * ## On PHP's realpath cache (deliberately NOT flushed here)
 *
 * `realpath()` answers out of a process-wide cache with a 120s default TTL, so
 * in a long-lived session it can describe a symlink as it was up to two minutes
 * ago. Every entry point below could open with `clearstatcache(true)`; none
 * does, and that is a decision rather than an oversight:
 *
 * 1. A stale answer cannot break containment of the RETURNED string. Each
 *    method hands back a path derived from what `realpath()` said, and a cached
 *    answer was inside the root at the moment it was computed — so staleness
 *    yields a stale but still-contained path, or a spurious denial. Never an
 *    escape.
 * 2. Nothing on the jailed surface can go stale in the first place. The five
 *    tools this guards (Read/Edit/Write/Glob/Grep) cannot create or retarget a
 *    symlink. The tool that can is `Bash`, which `PathJail` does not confine at
 *    all — it is handed a working directory, not a boundary — so an agent able
 *    to invalidate the cache can already read anything the process can.
 * 3. It is not free. `clearstatcache(true)` flushes the cache for the WHOLE
 *    process, not just for this call. Measured on this repo: the flush itself
 *    is ~0.8us, but it also costs Glob's own follow-up `realpath()` pass over
 *    its match list ~2.4ms per call at the 1,000-match cap (0.35ms warm vs
 *    2.78ms cold) — for a threat item 2 says is not reachable from here.
 *
 * If a future caller CAN retarget a component (a sandbox that shells out, a
 * jail handed to untrusted plugin code), revisit this: the cheap fix is a
 * `clearstatcache(true)` at the top of the three entry points, and the numbers
 * above are what it costs.
 */
final class PathJail
{
    /**
     * Whether a root/path pair is unusable as a filesystem path at all.
     *
     * A NUL byte can never appear in a real path, and `realpath()`/`is_dir()`
     * THROW a `ValueError` on one instead of returning false — so an unguarded
     * NUL turned a containment question into an uncaught crash inside whichever
     * tool asked it. Screening here keeps the algorithm fail-closed for every
     * caller, present and future, rather than making each one remember to
     * pre-validate. `null` here means the same as everywhere else in this
     * class: rejected, do not touch this path.
     */
    private static function unusable(string $root, string $path): bool
    {
        return str_contains($root, "\0") || str_contains($path, "\0");
    }

    /**
     * On Windows realpath() answers backslashes and a drive anchor, so every
     * `$rootReal . '/'` prefix test refused every in-project path (fail-closed,
     * but Read/Edit/Write/Glob/Grep/Ls were unusable). These four helpers carry
     * the separator; the POSIX arm of each is the exact expression it replaced.
     */
    private static function windows(): bool
    {
        return \DIRECTORY_SEPARATOR === '\\';
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || (self::windows() && WindowsPath::isAbsolute($path));
    }

    private static function join(string $rootReal, string $path): string
    {
        return self::windows()
            ? rtrim($rootReal, '\\/') . '\\' . ltrim($path, '\\/')
            : $rootReal . '/' . ltrim($path, '/');
    }

    /** The root itself, or anything strictly below it (both already realpath()ed). */
    private static function inside(string $candidate, string $rootReal): bool
    {
        if ($candidate === $rootReal) {
            return true;
        }

        return self::windows()
            ? str_starts_with($candidate, rtrim($rootReal, '\\') . '\\')
            : str_starts_with($candidate, $rootReal . '/');
    }

    /**
     * Resolve a path for reading or modifying, or null if it escapes `$root`.
     *
     * A file that does not exist yet is accepted only when its immediate parent
     * already does; that parent is the containment anchor. For paths whose
     * parents may also be missing, use {@see resolveForCreate()}.
     */
    public static function resolve(string $root, string $path): ?string
    {
        if (self::unusable($root, $path)) {
            return null;
        }

        $rootReal = realpath($root);
        if ($rootReal === false) {
            return null;
        }

        $fullPath = self::isAbsolute($path) ? $path : self::join($rootReal, $path);
        $resolved = realpath($fullPath);

        if ($resolved === false) {
            // A DANGLING leaf link is invisible to realpath(), so the parent check
            // below would vouch for `<root>/link` merely because its parent is in
            // the jail, while a write through it lands wherever the link points
            // once the target appears. Refuse it, as confine() and resolveForCreate()
            // already do.
            if (is_link($fullPath)) {
                return null;
            }
            $resolvedDir = realpath(dirname($fullPath));
            if ($resolvedDir !== false && self::inside($resolvedDir, $rootReal)) {
                return $fullPath;
            }
            return null;
        }

        // The jail root itself is a valid in-jail path — accept an exact match
        // as well as any descendant. Requiring only the `$rootReal . '/'` prefix
        // rejected the root, which is an off-by-one against the jail boundary.
        if (!self::inside($resolved, $rootReal)) {
            // THE ONE EXCEPTION (roadmap 2.8): a tool result over its budget
            // names the file its overflow was saved to, outside every root, and
            // the model reads it back through this method. See
            // {@see \SugarCraft\Code\Support\ToolOutputSpill::readablePath()}
            // for exactly which paths qualify — an EXISTING regular file named
            // like a spill file, directly in this user's verified owner-only
            // store or one of its session directories — and the class doc
            // above for why only reads may reach it: resolveForCreate() and
            // resolveDir() do not consult it, so Write and Glob never can, and
            // Edit refuses the path itself.
            return ToolOutputSpill::readablePath($resolved);
        }

        return $resolved;
    }

    /**
     * Resolve a path that is allowed NOT TO EXIST YET, including any number of
     * missing parent directories (Phase 8 item 12).
     *
     * {@see resolve()} accepts a missing FILE, but only when its immediate
     * parent already exists — `realpath(dirname($fullPath))` is its containment
     * anchor. That is exactly right for {@see \SugarCraft\Code\Tools\BuiltIn\Edit},
     * which can only ever touch a file that is already there, and exactly wrong
     * for {@see \SugarCraft\Code\Tools\BuiltIn\Write}: creating `docs/new/x.md`
     * would be reported as "outside workspace root" when it is plainly inside it.
     *
     * Containment is settled by normalizing `.`/`..` LEXICALLY first (so
     * `../../etc/passwd` cannot be laundered through a directory that does not
     * exist) and then realpath()ing the nearest ancestor that DOES exist. The
     * segments below that ancestor are safe to trust unresolved for the simple
     * reason that they do not exist, and a path that does not exist cannot be a
     * symlink pointing out of the jail — with one exception the walk itself has
     * to rule out, a DANGLING symlink, which does exist but is invisible to
     * is_dir() and realpath(). See the walk's own comment below.
     *
     * ## The walk starts at the LEAF, not at its parent
     *
     * That is a second, independent behaviour change from the version this
     * method replaced, and it is worth naming because the dangling-symlink
     * story above does not explain it. Starting at `dirname($normalized)`
     * skipped the leaf entirely, so the leaf was never examined by is_dir() or
     * is_link() at all. Starting AT the leaf denies five extra shapes, measured
     * against the same corpus (0 extra allows — the change is strictly
     * fail-closed):
     *
     * - `broke` — the dangling symlink named as the creation target itself,
     *   rather than as a component of a longer path.
     * - `nope/../sub`, `nope/../dir2`, `nope/../insym` — an EXISTING in-jail
     *   directory reached through a directory that does not exist. Lexical
     *   normalization lands the walk on the directory, which then anchors on
     *   itself and leaves an empty tail, and an empty tail is rejected. These
     *   were never legitimate Write targets anyway: the target is a directory.
     * - `nope/../broke` — the same route onto a dangling symlink.
     *
     * @return string|null The absolute path to write, or null if it escapes $root.
     */
    public static function resolveForCreate(string $root, string $path): ?string
    {
        if (self::unusable($root, $path)) {
            return null;
        }

        $rootReal = realpath($root);
        if ($rootReal === false || $path === '') {
            return null;
        }

        $fullPath = self::isAbsolute($path) ? $path : self::join($rootReal, $path);

        $resolved = realpath($fullPath);
        if ($resolved !== false) {
            // Already exists: settle it with the strict, fully-resolved check.
            return self::inside($resolved, $rootReal) ? $resolved : null;
        }

        $normalized = self::normalizeLexically($fullPath);
        if ($normalized === null) {
            return null;
        }

        // Walk up to the nearest ancestor that really is a directory; that is
        // the containment anchor, and everything below it is trusted only
        // because it does not exist (see the doc-comment above).
        //
        // "Does not exist" and "is a DANGLING symlink" are not the same thing,
        // and only the first is safe to trust. A broken link is invisible to
        // both is_dir() and realpath(), so the walk used to step straight over
        // it, anchor on a parent that is legitimately in the jail, and hand
        // back `<root>/dangling/x.txt` — a path whose write follows the link
        // clean out of the jail the moment the link's target is created.
        // is_link() is true for a broken link, which is precisely why it is
        // the check that sees this. is_dir() is tested FIRST so a symlink to
        // an EXISTING directory still stops the walk and is settled the honest
        // way, by realpath()ing through it and checking the result against the
        // root — an in-jail symlinked directory stays usable.
        //
        // The clause is about BROKEN links, not about ESCAPING ones: a link
        // whose target is missing but would land INSIDE the jail (`<root>/link
        // -> <root>/notyet.txt`) is denied too. That is deliberate and
        // fail-closed — nothing here can prove where a missing target will end
        // up once something creates it, and the honest move for a path that
        // cannot be settled is to refuse it. Callers that want the file simply
        // name it directly.
        $ancestor = $normalized;
        while ($ancestor !== \dirname($ancestor)) {
            if (is_dir($ancestor)) {
                break;
            }
            if (is_link($ancestor)) {
                return null;
            }
            $ancestor = \dirname($ancestor);
        }

        $ancestorReal = realpath($ancestor);
        if ($ancestorReal === false) {
            return null;
        }
        if (!self::inside($ancestorReal, $rootReal)) {
            return null;
        }

        $separators = self::windows() ? '\\/' : '/';
        $tail = ltrim(substr($normalized, strlen(rtrim($ancestor, $separators))), $separators);
        if ($tail === '') {
            return null;
        }

        return rtrim($ancestorReal, $separators) . (self::windows() ? '\\' : '/') . $tail;
    }

    /**
     * Whether a WRITE of $path belongs under $root — the containment question
     * a caller that previews a write must answer, composed from the two
     * existing verdicts without a third copy of the algorithm.
     *
     * {@see resolve()} answers for a path that exists (or whose immediate
     * parent does); {@see resolveForCreate()} covers the rest. Either verdict
     * is accepted only when the path it vouched for really sits under the real
     * root — the one exception {@see resolve()} carries, a spill file outside
     * every root, is readable overflow, never a legitimate write target, and a
     * preview whose write would land outside the root is exactly what this
     * check exists to refuse. Fail-closed like every method here: null is a
     * hard denial.
     */
    public static function confine(string $root, string $path): ?string
    {
        $rootReal = realpath($root);
        if ($rootReal === false || self::unusable($root, $path)) {
            return null;
        }

        $inside = static fn (string $candidate): bool => self::inside($candidate, $rootReal);

        // A DANGLING leaf link is invisible to realpath(), so resolve() below
        // would vouch for `<root>/link` merely because its parent is in the
        // jail — while a write through it lands wherever the link points once
        // the target appears. Refuse it first, as resolveForCreate()'s walk
        // does (fail-closed even for a link whose raw target is in-jail).
        $full = self::isAbsolute($path) ? $path : self::join($rootReal, $path);
        $leaf = self::normalizeLexically($full);
        if ($leaf === null || (is_link($leaf) && realpath($leaf) === false)) {
            return null;
        }

        $existing = self::resolve($root, $path);
        if ($existing !== null && $inside($existing)) {
            return $existing;
        }

        $fresh = self::resolveForCreate($root, $path);
        return $fresh !== null && $inside($fresh) ? $fresh : null;
    }

    /**
     * Collapse `.` and `..` segments without touching the filesystem, so a
     * traversal through a not-yet-existing directory still lands where it
     * really points. `..` at the top is dropped rather than escaping `/`,
     * matching how the kernel treats `/..`.
     *
     * On Windows the drive or UNC anchor must survive, so the walk is
     * {@see WindowsPath::collapse()}, which refuses (null) a `..` above the
     * anchor and every name Windows would open as something else (reserved
     * device names, alternate data streams, trailing dots).
     */
    private static function normalizeLexically(string $absolutePath): ?string
    {
        if (self::windows()) {
            return WindowsPath::collapse($absolutePath);
        }

        $out = [];
        foreach (explode('/', $absolutePath) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $segment;
        }

        return '/' . implode('/', $out);
    }

    /**
     * Resolve an EXISTING directory, or null if it escapes `$root`.
     *
     * Unlike {@see resolve()} this never accepts a missing path: the callers
     * (Glob/Grep) are about to walk the result, and there is nothing to walk.
     */
    public static function resolveDir(string $root, string $path): ?string
    {
        if (self::unusable($root, $path)) {
            return null;
        }

        $rootReal = realpath($root);
        if ($rootReal === false) {
            return null;
        }

        $fullPath = self::isAbsolute($path) ? $path : self::join($rootReal, $path);
        $resolved = realpath($fullPath);

        if ($resolved === false) {
            return null;
        }

        // Same jail-boundary rule as resolve(): the root itself is in-jail.
        if (!self::inside($resolved, $rootReal)) {
            return null;
        }

        return $resolved;
    }
}