<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Core\Util\PathJail;

/**
 * Where a path a command is about to open really is, symbolic links followed.
 *
 * {@see ReadTargets} judges the text of a path, and `cat docs/x` reads like a
 * file of the project while `docs` is a link to `/etc`: a repository can ship
 * such a link. This class asks the file system, for the paths of a line that is
 * otherwise read-only, just before it runs.
 *
 * It answers "does this lead out", and says yes to whatever it cannot follow to
 * the end: more files than {@see MAX_ENTRIES} is a question to the user, not a
 * reason to keep the screen waiting.
 */
final class ProjectLinks
{
    /** Directory entries one judgement may look at. */
    public const MAX_ENTRIES = 20_000;

    /**
     * The key of the first directory when the shell surely went there, so that
     * nothing of the line but that `cd` runs in the project's root.
     */
    public const LEFT_ROOT = 'left-root';

    private int $entries = 0;

    /**
     * @param string                   $root        the project, and where the line starts
     * @param array<int|string, string> $directories where a `cd` of the line may have led since
     */
    private function __construct(
        private readonly string $root,
        private readonly array $directories,
    ) {}

    /** @param array<int|string, string> $directories */
    public static function in(?string $root, array $directories): self
    {
        // PHP remembers where a link led for two minutes; the shell does not.
        clearstatcache(true);

        // Without a known project the shell starts where this process is.
        return new self($root === null || $root === '' ? (string) getcwd() : $root, $directories);
    }

    /** Does $path, or a file its glob matches, exist outside the project? */
    public function leadOut(string $path): bool
    {
        if (str_contains($path, "\0")) {
            return false; // a placeholder; its values are judged where they are bound
        }
        $names = $this->matches($path);
        if ($names === null) {
            return true;
        }
        foreach ($names as $name) {
            foreach ($this->places($name) as $place) {
                if ($this->isOutside($place)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * $word and the names its glob matches now, in the spelling bash gives the
     * command, or null when there are too many to look at.
     *
     * @return non-empty-list<string>|null
     */
    public function matches(string $word): ?array
    {
        $names = [$word];
        if (strpbrk($word, '*?[') === false) {
            return $names;
        }
        foreach ($this->bases($word) as $base) {
            $open = [''];
            foreach (explode('/', $word) as $index => $segment) {
                $next = [];
                foreach ($open as $before) {
                    $prefix = $index === 0 ? '' : $before . '/';
                    if (strpbrk($segment, '*?[') === false) {
                        $next[] = $prefix . $segment;
                        continue;
                    }
                    foreach ($this->entriesOf($base . $prefix) as $entry) {
                        if (++$this->entries > self::MAX_ENTRIES) {
                            return null;
                        }
                        // Whether `[a-z]` takes capitals is up to the shell's locale.
                        if (fnmatch($segment, $entry, FNM_PERIOD) || fnmatch($segment, $entry, FNM_PERIOD | FNM_CASEFOLD)) {
                            $next[] = $prefix . $entry;
                        }
                    }
                }
                $open = $next;
            }
            array_push($names, ...$open);
        }

        return array_values(array_unique($names));
    }

    /** Is there a link out of the project anywhere below $directory, or below a link in it? */
    public function anyBelow(string $directory): bool
    {
        $names = str_contains($directory, "\0") ? null : $this->matches($directory);
        if ($names === null) {
            return true;
        }
        $open = array_merge(...array_map($this->places(...), $names));
        $seen = [];
        while ($open !== []) {
            $real = @realpath((string) array_pop($open));
            if ($real === false || isset($seen[$real]) || !is_dir($real)) {
                continue;
            }
            if ($this->isOutside($real)) {
                return true;
            }
            $seen[$real] = true;
            foreach ($this->entriesOf($real . '/') as $entry) {
                if (++$this->entries > self::MAX_ENTRIES) {
                    return true;
                }
                $path = $real . '/' . $entry;
                if (is_link($path)) {
                    if ($this->isOutside($path)) {
                        return true;
                    }
                    $open[] = $path;
                } elseif (is_dir($path)) {
                    $open[] = $path;
                }
            }
        }

        return false;
    }

    /**
     * Do any of $names lead out? For names that hold no glob, and more of them
     * than {@see leadOut()} is meant for: each directory is followed once.
     *
     * @param iterable<string> $names
     * @param bool             $links whether a name can itself be a link, not only its directory
     */
    public function anyLeadsOut(iterable $names, bool $links): bool
    {
        $directories = [];
        foreach ($names as $name) {
            foreach ($this->places($name) as $place) {
                $directory = \dirname($place);
                $directories[$directory] ??= $this->isOutside($directory);
                // A `/` at the end follows a link that `is_link()` then does not see.
                if ($directories[$directory] || ($links && is_link(rtrim($place, '/')) && $this->isOutside($place))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The names of everything below $operand, in the spelling a command that
     * walks it prints, or null when there are too many. Links are among them,
     * and gone into only with $follow; $links takes them out.
     *
     * @param string $operand a file or directory; '' is the current directory, whose name is not printed
     * @param ?int   $depth   how many levels to go down
     *
     * @return list<string>|null
     */
    public function below(string $operand, bool $follow, bool $links, ?int $depth): ?array
    {
        $names = [];
        foreach ($this->bases($operand) as $base) {
            $open = [[$operand, 0]];
            $seen = [];
            while ($open !== []) {
                [$name, $level] = array_pop($open);
                if (($depth !== null && $level >= $depth) || !is_dir($base . $name)) {
                    continue;
                }
                if ($follow) {
                    $real = (string) @realpath($base . $name);
                    if (isset($seen[$real])) {
                        continue;
                    }
                    $seen[$real] = true;
                }
                $prefix = $name === '' || str_ends_with($name, '/') ? $name : $name . '/';
                foreach ($this->entriesOf($base . $prefix) as $entry) {
                    if (++$this->entries > self::MAX_ENTRIES) {
                        return null;
                    }
                    $isLink = is_link($base . $prefix . $entry);
                    if (!$isLink || $links || $follow) {
                        $names[] = $prefix . $entry;
                    }
                    if (!$isLink || $follow) {
                        $open[] = [$prefix . $entry, $level + 1];
                    }
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @return non-empty-list<string> the directories the shell may be in, without a `/` at the end */
    public function starts(): array
    {
        $starts = array_map(static fn (string $directory): string => rtrim($directory, '/'), array_values($this->directories));
        if (!isset($this->directories[self::LEFT_ROOT])) {
            array_unshift($starts, rtrim($this->root, '/'));
        }

        return array_values(array_unique($starts));
    }

    /** A path that does not exist, or that this user cannot reach, is not read by the command either. */
    private function isOutside(string $path): bool
    {
        return @realpath($path) !== false && !PathJail::within($path, $this->root);
    }

    /** @return list<string> every absolute path $name can be */
    private function places(string $name): array
    {
        return array_map(static fn (string $base): string => $base . $name, $this->bases($name));
    }

    /** @return list<string> what is put before $name to open it from here: nothing, for an absolute one */
    private function bases(string $name): array
    {
        if (str_starts_with($name, '/') || (\DIRECTORY_SEPARATOR === '\\' && preg_match('#^(?:[A-Za-z]:|\\\\)#', $name) === 1)) {
            return [''];
        }

        return array_map(static fn (string $directory): string => $directory . '/', $this->starts());
    }

    /** @return list<string> */
    private function entriesOf(string $directory): array
    {
        $handle = @opendir($directory === '' ? '/' : $directory);
        if ($handle === false) {
            return [];
        }
        $entries = [];
        // One more than the bound is enough to pass it.
        while (\count($entries) <= self::MAX_ENTRIES && ($entry = readdir($handle)) !== false) {
            if ($entry !== '.' && $entry !== '..') {
                $entries[] = $entry;
            }
        }
        closedir($handle);

        return $entries;
    }
}
