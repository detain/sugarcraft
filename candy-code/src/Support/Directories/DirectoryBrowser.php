<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support\Directories;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Core\Util\FileMode;
use SugarCraft\Core\Util\WindowsPath;

/**
 * "Which directories are under this one?" — the one directory listing behind
 * both the server's `fs.listDirs` (the web UI's new-session picker) and the
 * TUI's `/new` folder picker, so the two cannot drift on what they show or on
 * where they stop.
 *
 * DIRECTORIES ONLY. A listing names child directories and nothing else: no
 * file name, no size, no content. Hidden (dot) directories are left out unless
 * asked for; the list is sorted (natural, case-insensitive) and cut at
 * {@see $maxEntries}, saying so. A child that is a link is followed and then
 * re-checked, so a link pointing out of the browse root is not listed; one
 * this process cannot read is listed but marked unreadable, and listing an
 * unreadable directory reports it rather than failing.
 *
 * BOUNDED, because somebody waits for the answer: reading names and looking at
 * what was found each stop after {@see TIME_LIMIT_SECONDS}, and names are read
 * in the order the disk has them, so in a huge directory the ones left out are
 * arbitrary. That is what a filter is for: it is matched on the bare name
 * before anything is asked of the disk, so it reaches names a plain listing
 * never gets to.
 *
 * A DISK THAT DOES NOT ANSWER is outside that bound: the clock is looked at
 * between two questions, and one question about a dead network share may never
 * end. So a share mounted right in the listed directory is named without
 * asking about it ({@see NetworkMounts}), and the server lists in a child
 * process that it does not wait for ({@see DirectoryReads}).
 *
 * ROOTED OR NOT. With a root (the server's `--browse-root`) every path is
 * resolved and must stay inside it: `..` is collapsed first, a path outside
 * the root is refused with one answer whether or not it exists, and the real
 * path (links followed) is checked again with
 * {@see \SugarCraft\Core\Util\PathJail::within()}. Without one (the local TUI — the user's own
 * machine) any directory this process can reach may be listed.
 */
final class DirectoryBrowser
{
    /** Child directories one listing names at most. */
    public const MAX_ENTRIES = 500;

    /** Names read from one directory at most, before the listing is cut. */
    public const MAX_SCANNED = 20_000;

    /** The same with a filter, which costs no more than the name itself. */
    public const MAX_SCANNED_FILTERED = 200_000;

    /** Longest filter taken, in characters. */
    public const MAX_FILTER_LENGTH = 128;

    /** Seconds a scan may take, and again the look at what it found. */
    public const TIME_LIMIT_SECONDS = 0.1;

    /** A child holding one of these looks like a project root. */
    public const PROJECT_MARKERS = ['.git', 'composer.json', 'package.json', '.candy-code'];

    /**
     * @param \Closure(): float $clock monotonic seconds
     * @param \Closure(string): array<string, true> $mounts {@see NetworkMounts::in()}
     */
    private function __construct(
        private readonly ?string $root,
        private readonly int $maxEntries,
        private readonly \Closure $clock,
        private readonly \Closure $mounts,
    ) {
    }

    /**
     * A browser confined to $root (resolved now), or unconfined when null.
     *
     * @param (\Closure(): float)|null $clock monotonic seconds; the system's when null
     * @param (\Closure(string): array<string, true>)|null $mounts the network shares mounted right in a directory, by name; the system's when null
     *
     * @throws DirectoryBrowserException when $root is not a directory
     */
    public static function new(?string $root = null, int $maxEntries = self::MAX_ENTRIES, ?\Closure $clock = null, ?\Closure $mounts = null): self
    {
        $clock ??= static fn (): float => \hrtime(true) / 1e9;
        $mounts ??= static fn (string $directory): array => NetworkMounts::in($directory);
        if ($root === null) {
            return new self(null, \max(1, $maxEntries), $clock, $mounts);
        }
        $real = self::realDirectory(self::expandHome($root));

        return new self($real, \max(1, $maxEntries), $clock, $mounts);
    }

    /** The resolved browse root, or null when unconfined. */
    public function root(): ?string
    {
        return $this->root;
    }

    /**
     * $path as the real directory it names: `~` expanded, relative to $base
     * (default the root, else the process directory), `.`/`..` collapsed,
     * links followed, and — with a root — inside it.
     *
     * @throws DirectoryBrowserException
     */
    public function resolve(string $path, ?string $base = null): string
    {
        $path = \trim($path);
        if ($path === '') {
            $path = $base ?? $this->root ?? (\getcwd() ?: '/');
        }
        $lexical = self::spelled($path, $base ?? $this->root ?? (\getcwd() ?: '/'));
        if ($this->root !== null && !self::lexicallyWithin($lexical, $this->root)) {
            // Outside as spelled — but a link spelling may still land inside
            // (a home reached through a symlink). Either way a refusal reads
            // the same, so it says nothing about what exists out there.
            $real = \realpath($lexical);
            if ($real === false || !\is_dir($real) || !\SugarCraft\Core\Util\PathJail::within($real, $this->root)) {
                throw $this->outside($lexical);
            }

            return $real;
        }

        $real = self::realDirectory($lexical);
        if ($this->root !== null && !\SugarCraft\Core\Util\PathJail::within($real, $this->root)) {
            throw $this->outside($lexical);
        }

        return $real;
    }

    /**
     * The child directories of $path ({@see resolve()}d first), those whose
     * name contains $filter (in any case) when one is given.
     *
     * @throws DirectoryBrowserException when $path does not resolve
     */
    public function list(string $path, bool $showHidden = false, ?string $base = null, string $filter = ''): DirectoryListing
    {
        $real = $this->resolve($path, $base);
        $parent = $this->parentOf($real);
        $project = self::isProjectRoot($real);

        $handle = \is_readable($real) && FileMode::searchable($real) ? @\opendir($real) : false;
        if ($handle === false) {
            return new DirectoryListing($real, $parent, [], false, false, $project);
        }

        $names = [];
        $scanned = 0;
        $cut = false;
        $mounts = ($this->mounts)($real);
        $matches = self::matcher($filter);
        $most = $filter === '' ? self::MAX_SCANNED : self::MAX_SCANNED_FILTERED;
        $deadline = ($this->clock)() + self::TIME_LIMIT_SECONDS;
        while (($name = \readdir($handle)) !== false) {
            if (++$scanned > $most || ($this->clock)() > $deadline) {
                $cut = true;
                break;
            }
            if ($name === '.' || $name === '..' || (!$showHidden && \str_starts_with($name, '.')) || !$matches($name)) {
                continue;
            }
            $full = self::child($real, $name);
            if (!isset($mounts[$name]) && !\is_dir($full)) {
                continue;
            }
            $names[] = $name;
        }
        \closedir($handle);
        \usort($names, static fn (string $a, string $b): int => \strnatcasecmp($a, $b) ?: \strcmp($a, $b));

        $entries = [];
        $deadline = ($this->clock)() + self::TIME_LIMIT_SECONDS;
        foreach ($names as $name) {
            if (\count($entries) >= $this->maxEntries || ($this->clock)() > $deadline) {
                $cut = true;
                break;
            }
            $full = self::child($real, $name);
            if (isset($mounts[$name])) {
                $entries[] = new DirectoryEntry($name, $full, false, true);
                continue;
            }
            $target = \realpath($full);
            if ($target === false || ($this->root !== null && !\SugarCraft\Core\Util\PathJail::within($target, $this->root))) {
                // A dangling link, or one that leads out of the browse root.
                continue;
            }
            $readable = \is_readable($target) && FileMode::searchable($target);
            $entries[] = new DirectoryEntry($name, $target, $readable && self::isProjectRoot($target), $readable);
        }

        return new DirectoryListing($real, $parent, $entries, $cut, true, $project);
    }

    /** @return \Closure(string): bool whether a name contains $filter, in any case */
    private static function matcher(string $filter): \Closure
    {
        return match (true) {
            $filter === '' => static fn (string $name): bool => true,
            // stripos() folds ASCII only, and is several times faster.
            \preg_match('/[^\x00-\x7f]/', $filter) !== 1 => static fn (string $name): bool => \stripos($name, $filter) !== false,
            default => static fn (string $name): bool => \mb_stripos($name, $filter, 0, 'UTF-8') !== false,
        };
    }

    /** $real's parent; null at the browse root and at `/` (or a Windows drive root). */
    public function parentOf(string $real): ?string
    {
        if ($real === '/' || $real === $this->root || \dirname($real) === $real) {
            return null;
        }

        return \dirname($real);
    }

    /** Whether $dir holds one of {@see PROJECT_MARKERS}. */
    public static function isProjectRoot(string $dir): bool
    {
        foreach (self::PROJECT_MARKERS as $marker) {
            if (\file_exists(\rtrim($dir, '/') . '/' . $marker)) {
                return true;
            }
        }

        return false;
    }

    /** `~` and `~/…` as this user's home; anything else unchanged. */
    private static function expandHome(string $path): string
    {
        if ($path !== '~' && !\str_starts_with($path, '~/')) {
            return $path;
        }
        $home = HomeDirectory::resolved();

        return $home === null ? $path : \rtrim($home, '/') . \substr($path, 1);
    }

    /**
     * Windows paths are drive- or UNC-anchored and may be spelled with either
     * separator; the POSIX arms below would read `C:\x` as relative and
     * collapse it to `/C:\x`, so every Windows listing failed.
     */
    private static function windows(): bool
    {
        return \DIRECTORY_SEPARATOR === '\\';
    }

    private static function isAbsolute(string $path): bool
    {
        return self::windows() ? WindowsPath::isAbsolute($path) : \str_starts_with($path, '/');
    }

    /** $real's child entry $name, joined in the host's spelling. */
    private static function child(string $real, string $name): string
    {
        if (self::windows()) {
            return \rtrim($real, '/\\') . '\\' . $name;
        }

        return ($real === '/' ? '' : $real) . '/' . $name;
    }

    /** An absolute path with `.`, `..` and repeated `/` collapsed, without touching the disk. */
    private static function collapse(string $path): string
    {
        if (self::windows()) {
            // A path this cannot collapse (`..` above the drive, a reserved
            // name) is left to realpath(), which refuses or settles it.
            return WindowsPath::collapse($path) ?? $path;
        }
        $parts = [];
        foreach (\explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                \array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return '/' . \implode('/', $parts);
    }

    /** $path as an absolute one, seen from $base, without `.`, `..` and `//`; asks nothing of the disk. */
    public static function spelled(string $path, string $base): string
    {
        $path = self::expandHome($path);
        if (!self::isAbsolute($path)) {
            $path = \rtrim($base, self::windows() ? '/\\' : '/') . '/' . $path;
        }

        return self::collapse($path);
    }

    /** Whether $path, an absolute one, is inside $root as it is spelled; asks nothing of the disk. */
    public static function isSpelledWithin(string $path, string $root): bool
    {
        return self::isAbsolute($path) && self::lexicallyWithin(self::collapse($path), $root);
    }

    private static function lexicallyWithin(string $path, string $root): bool
    {
        if (self::windows()) {
            return \SugarCraft\Core\Util\PathJail::windowsLexical($root, $path) !== null;
        }

        return $path === $root || \str_starts_with($path . '/', \rtrim($root, '/') . '/');
    }

    /** @throws DirectoryBrowserException */
    private static function realDirectory(string $path): string
    {
        $real = \realpath($path);
        if ($real === false) {
            throw new DirectoryBrowserException(DirectoryBrowserException::REASON_NOT_FOUND, Lang::t('dirs.not_found', ['path' => $path]));
        }
        if (!\is_dir($real)) {
            throw new DirectoryBrowserException(DirectoryBrowserException::REASON_NOT_DIRECTORY, Lang::t('dirs.not_directory', ['path' => $path]));
        }

        return $real;
    }

    private function outside(string $path): DirectoryBrowserException
    {
        return new DirectoryBrowserException(
            DirectoryBrowserException::REASON_OUTSIDE_ROOT,
            Lang::t('dirs.outside_root', ['path' => $path, 'root' => (string) $this->root]),
        );
    }
}
