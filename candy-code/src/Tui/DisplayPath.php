<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Core\Util\Width;

/**
 * File paths as a one-line row shows them: relative to the session's
 * directory, or with the home directory as `~`, and cut so that the file name
 * is the last thing to go.
 *
 * The rows of one session mostly name files under one long prefix, and a row
 * that spends its width on the prefix reads the same as the row above it. For
 * display only: a permission prompt, which asks about the exact path, never
 * goes through here.
 */
final class DisplayPath
{
    /** The most bytes of a path a row looks at: the longest path Linux takes. */
    private const MAX_BYTES = 4096;

    private function __construct(
        private readonly string $root,
        private readonly string $home,
    ) {
    }

    /** Paths as a session rooted at $root shows them; '' for either leaves that prefix in place. */
    public static function new(string $root, ?string $home = null): self
    {
        return new self(
            rtrim($root, '/\\'),
            rtrim($home ?? HomeDirectory::resolved() ?? '', '/\\'),
        );
    }

    /** What two instances that shorten alike have in common, for a cache key. */
    public function key(): string
    {
        return $this->root . "\0" . $this->home;
    }

    /** $path without the prefix the reader knows. */
    public function short(string $path): string
    {
        $inProject = self::below($path, $this->root);
        if ($inProject !== null) {
            $short = $inProject === '' ? '.' : $inProject;
        } else {
            $inHome = self::below($path, $this->home);
            $short = match ($inHome) {
                null => $path,
                '' => '~',
                default => '~/' . $inHome,
            };
        }

        // The end, because that is where the file name is.
        return \strlen($short) <= self::MAX_BYTES
            ? $short
            : Width::ELLIPSIS . mb_strcut($short, \strlen($short) - self::MAX_BYTES, null, 'UTF-8');
    }

    /**
     * $path in at most $cells cells. A path that is too long loses the end of
     * its directory part first (`src/Tui/…/ToolsPane.php`); only a file name
     * too long by itself is cut, in its middle, so its extension stays.
     */
    public static function fit(string $path, int $cells): string
    {
        if ($cells < 1) {
            return '';
        }
        if (Width::of($path) <= $cells) {
            return $path;
        }

        $slash = strrpos(rtrim($path, '/'), '/');
        if ($slash === false) {
            return Width::truncateMiddle($path, $cells);
        }
        $name = substr($path, $slash + 1);
        $tail = Width::ELLIPSIS . '/' . $name;
        $room = $cells - Width::of($tail);

        return $room < 0
            ? Width::truncateMiddle($name, $cells)
            : Width::truncate(substr($path, 0, $slash), $room) . $tail;
    }

    /** The part of $path below $directory, '' for the directory itself, null when it is elsewhere. */
    private static function below(string $path, string $directory): ?string
    {
        if ($directory === '' || !str_starts_with($path, $directory)) {
            return null;
        }
        $rest = substr($path, \strlen($directory));
        if ($rest === '') {
            return '';
        }

        return $rest[0] === '/' || (\DIRECTORY_SEPARATOR === '\\' && $rest[0] === '\\')
            ? ltrim($rest, '/\\')
            : null;
    }
}
