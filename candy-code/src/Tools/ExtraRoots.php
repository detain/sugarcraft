<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools;

use SugarCraft\Code\Agents\PathJailConfig;
use SugarCraft\Code\Support\HomeDirectory;

/**
 * The places outside the workspace root that the file tools of a run WITHOUT
 * a worktree may still reach: the directories of the user's
 * `additionalDirectories` setting, and the paths the running agent's preset
 * names in `jailAllow`.
 *
 * REACH, NOT APPROVAL. A path answered here is one the tool will open; whether
 * the call is allowed is still the permission gate's and the hooks' decision,
 * and both judge the path by the workspace root. A write out here therefore
 * asks wherever a write outside the root asks.
 *
 * THE DIRECTORIES are absolute paths or wildcard patterns (`/tmp/rp*`), looked
 * up on every call, because the directories such a pattern is written for are
 * created during the session. Containment is checked on the real path by
 * {@see PathJail}, so a link inside one of them that points elsewhere is
 * refused. An entry a WILDCARD found, or one that did not exist yet when the
 * setting was read, must also be this user's own and be no link: a shared
 * `/tmp` lets anyone create that name first. A directory that holds the home directory or the workspace is never
 * admitted — it would not add a place, it would remove the boundary.
 *
 * THE GRANTS are the same `{path, mode}` patterns, read by the same matcher,
 * that a worktree jail takes ({@see PathJailConfig::resolveAllowed()}).
 *
 * A worktree-isolated run never consults this object: its jail states its
 * whole reach, and a user's setting for the main session must not widen it.
 */
final class ExtraRoots
{
    /**
     * @param string $root the workspace root the directories are added to
     * @param list<string> $directories absolute paths or wildcard patterns
     * @param list<string> $absent the plain paths among them that named no
     *        directory when the setting was read
     */
    private function __construct(
        private readonly string $root,
        private readonly array $directories,
        private readonly PathJailConfig $grants,
        private readonly array $absent,
    ) {
    }

    /**
     * @param list<string> $directories absolute paths or wildcard patterns;
     *        {@see spelled()} makes them of what a user wrote
     */
    public static function new(string $root, array $directories = []): self
    {
        return new self($root, $directories, new PathJailConfig(), array_values(array_filter(
            $directories,
            static fn (string $entry): bool => !is_dir($entry) && !self::isPattern($entry),
        )));
    }

    /** These roots with $grants as the running agent's, replacing any before. */
    public function withGrants(PathJailConfig $grants): self
    {
        return $this->mutate(['grants' => $grants]);
    }

    /**
     * What a user wrote as an entry, in the form this class takes: `~/x`
     * under the home directory this user owns, an absolute path unchanged.
     * Null for anything else — a relative name has no one directory to be
     * relative to in a setting every project reads.
     */
    public static function spelled(string $entry): ?string
    {
        $entry = trim($entry);
        if (str_contains($entry, "\0")) {
            return null;
        }
        if (str_starts_with($entry, '~/')) {
            $home = HomeDirectory::owned();

            return $home === null ? null : rtrim($home, '/') . '/' . substr($entry, 2);
        }

        return str_starts_with($entry, '/') || (\DIRECTORY_SEPARATOR === '\\' && \SugarCraft\Core\Util\WindowsPath::isAbsolute($entry))
            ? $entry
            : null;
    }

    /** Whether $entry names directories by pattern rather than one directory. */
    public static function isPattern(string $entry): bool
    {
        return strpbrk($entry, '*?[') !== false && !is_dir($entry);
    }

    /**
     * Whether the canonical directory $real may not be admitted: it is, or
     * holds, the filesystem root, the home directory or the workspace root.
     */
    public static function tooBroad(string $real, string $root): bool
    {
        foreach ([HomeDirectory::owned(), $root] as $kept) {
            $keptReal = $kept === null ? false : realpath($kept);
            if ($keptReal !== false && self::holds($real, $keptReal)) {
                return true;
            }
        }

        return \dirname($real) === $real;
    }

    /**
     * The existing directories the setting admits right now, canonical.
     *
     * @return list<string>
     */
    public function directories(): array
    {
        $found = [];
        foreach ($this->directories as $entry) {
            $hits = match (true) {
                \in_array($entry, $this->absent, true) => self::isOwn($entry, \dirname($entry)) ? [$entry] : [],
                self::isPattern($entry) => self::matches($entry),
                default => [$entry],
            };
            foreach ($hits as $dir) {
                $real = realpath($dir);
                if ($real !== false && is_dir($real) && !self::tooBroad($real, $this->root)) {
                    $found[] = $real;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /** {@see PathJail::resolve()} for these places; null when none holds $path. */
    public function resolve(string $path): ?string
    {
        return $this->first($path, PathJail::resolve(...), needsWrite: false);
    }

    /**
     * {@see resolve()} for a tool that changes the file it opens: a grant
     * must be `rw` here, where a read is content with `r`.
     */
    public function resolveForEdit(string $path): ?string
    {
        return $this->first($path, PathJail::resolve(...), needsWrite: true);
    }

    /** {@see PathJail::resolveForCreate()} for these places. */
    public function resolveForCreate(string $path): ?string
    {
        return $this->first($path, PathJail::resolveForCreate(...), needsWrite: true);
    }

    /**
     * The directory a listing or search may walk, with the directory its
     * containment and ignore rules anchor at, or null.
     *
     * @return array{0: string, 1: string}|null
     */
    public function resolveDir(string $path): ?array
    {
        if (!self::isAbsolute($path)) {
            return null;
        }
        foreach ($this->directories() as $root) {
            $hit = PathJail::resolveDir($root, $path);
            if ($hit !== null) {
                return [$hit, $root];
            }
        }
        $granted = $this->grants->resolveAllowedTree($path);

        return $granted === null ? null : [$granted, $granted];
    }

    /** The running agent's grants, which a walk's results are held to. */
    public function grants(): PathJailConfig
    {
        return $this->grants;
    }

    /**
     * The places as a refusal or the prompt names them: the entries as
     * written, not what they match today, so the text is the same all session.
     *
     * @return list<string>
     */
    public function places(): array
    {
        return [
            ...$this->directories,
            ...array_map(
                static fn (array $entry): string => $entry['path'] . ($entry['mode'] === 'r' ? ' (read-only)' : ''),
                $this->grants->allowGlobs,
            ),
        ];
    }

    /**
     * @param \Closure(string, string): ?string $resolver
     */
    private function first(string $path, \Closure $resolver, bool $needsWrite): ?string
    {
        // A relative name is a place in the workspace, and its refusal there
        // stands: re-basing it here would answer a different question.
        if (!self::isAbsolute($path)) {
            return null;
        }
        foreach ($this->directories() as $root) {
            $hit = $resolver($root, $path);
            if ($hit !== null) {
                return $hit;
            }
        }

        return $this->grants->resolveAllowed($path, $resolver, $needsWrite);
    }

    /**
     * The directories a wildcard entry names, without the ones somebody else
     * put there ({@see isOwn()}).
     *
     * @return list<string>
     */
    private static function matches(string $pattern): array
    {
        $literal = substr($pattern, 0, (int) strrpos(substr($pattern, 0, strcspn($pattern, '*?[')), '/'));

        return array_values(array_filter(
            glob(rtrim($pattern, '/'), GLOB_ONLYDIR | GLOB_NOSORT) ?: [],
            static fn (string $dir): bool => self::isOwn($dir, $literal),
        ));
    }

    /**
     * Whether $dir belongs to this user and is the very directory its spelling
     * says, with no link followed below $above, the part the user vouched for.
     */
    private static function isOwn(string $dir, string $above): bool
    {
        $above = rtrim($above, '/');
        $base = realpath($above === '' ? '/' : $above);
        $dir = rtrim($dir, '/');

        return $base !== false
            && realpath($dir) === rtrim($base, '/') . substr($dir, \strlen($above))
            && (!\function_exists('posix_geteuid') || @fileowner($dir) === posix_geteuid());
    }

    /** Whether canonical $dir is $path or a directory above it. */
    private static function holds(string $dir, string $path): bool
    {
        return $path === $dir || str_starts_with($path, rtrim($dir, \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR);
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || (\DIRECTORY_SEPARATOR === '\\' && \SugarCraft\Core\Util\WindowsPath::isAbsolute($path));
    }

    /** @param array<string, mixed> $changes */
    private function mutate(array $changes): self
    {
        return new self(...array_replace(get_object_vars($this), $changes));
    }
}
