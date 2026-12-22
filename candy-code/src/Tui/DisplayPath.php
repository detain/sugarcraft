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
     * its directory part first (`src/Tui/…/ToolsPane.php`), and after it the
     * middle of the file name, so its extension stays.
     *
     * Two things are never dropped silently, because a bare name reads as a
     * file in the project's root: that there was a directory leaves a `…`, and
     * a path outside the project keeps the `/`, `~/` or `../` that says so.
     */
    public static function fit(string $path, int $cells): string
    {
        if ($cells < 1) {
            return '';
        }
        if (Width::of($path) <= $cells) {
            return $path;
        }

        $outside = preg_match('#^(?:~?/|\.\./)#', $path, $lead) === 1 ? $lead[0] : '';
        $inside = substr($path, \strlen($outside));
        $slash = strrpos(rtrim($inside, '/'), '/');
        if ($slash === false) {
            return self::afterMark($outside, $inside, $cells);
        }
        $name = substr($inside, $slash + 1);
        $tail = Width::ELLIPSIS . '/' . $name;
        $room = $cells - Width::of($outside) - Width::of($tail);

        return $room < 0
            ? self::afterMark($outside . Width::ELLIPSIS, $name, $cells)
            : $outside . Width::truncate(substr($inside, 0, $slash), $room) . $tail;
    }

    /** $name behind $mark in at most $cells cells, the name cut in its middle and the mark last. */
    private static function afterMark(string $mark, string $name, int $cells): string
    {
        return Width::truncate($mark, $cells) . Width::truncateMiddle($name, $cells - Width::of($mark));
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
