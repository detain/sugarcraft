<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

use SugarCraft\Code\Cli\LaunchNotices;
use SugarCraft\Code\Host\TitleService;

/**
 * Says once per install that some default settings make small paid model calls.
 *
 * These rows are a disclosure, not a warning: nothing is wrong and nothing has
 * to be done. Raised as warnings on every launch they stood where the welcome
 * summary belongs and taught the user to skip the warning count. So they are
 * notes ({@see LaunchNotices::note()}), and a stamp under the owned home
 * remembers for which settings they were shown. The stamp holds the state of
 * those settings, so switching one of them, back on as well, shows the rows
 * again. `/notices` lists them on every launch.
 *
 * The stamp is written when a transcript carries the rows, not when they are
 * raised: a headless run must not use up the one showing. Without an owned
 * home or a readable stamp the rows show again, because a repeated disclosure
 * is better than a missing one.
 */
final class PaidDefaultsNotice
{
    /** File name of the stamp inside `~/.candy-code/cache/`. */
    public const STAMP_FILE = 'paid-defaults-notice';

    /** The settings the latest launch raised its notes for; null before the first. */
    private static ?string $raisedFor = null;

    /**
     * Put this launch's rows on the notes shelf.
     *
     * @return list<string> the rows still to be said, empty once they were shown
     */
    public static function raise(bool $autoReviewImplicit): array
    {
        self::$raisedFor = TitleService::paidSideState($autoReviewImplicit);
        $rows = TitleService::launchPaidSideNotices($autoReviewImplicit);
        foreach ($rows as $row) {
            LaunchNotices::note($row);
        }

        return self::isDue() ? $rows : [];
    }

    /**
     * The notes the transcript being built carries, which counts as showing them.
     *
     * @return list<string>
     */
    public static function rowsToShow(): array
    {
        if (!self::isDue()) {
            return [];
        }
        self::stamp((string) self::$raisedFor);

        return LaunchNotices::noteRows();
    }

    private static function isDue(): bool
    {
        if (self::$raisedFor === null) {
            return false;
        }
        $path = self::stampPath();

        return $path === null || !\is_file($path) || trim((string) @file_get_contents($path)) !== self::$raisedFor;
    }

    private static function stamp(string $state): void
    {
        $path = self::stampPath();
        if ($path === null) {
            return;
        }
        $dir = \dirname($path);
        if (\is_dir($dir) || @mkdir($dir, 0700, true) || \is_dir($dir)) {
            @file_put_contents($path, $state);
        }
    }

    private static function stampPath(): ?string
    {
        $home = HomeDirectory::owned();

        return $home === null ? null : rtrim($home, '/') . '/.candy-code/cache/' . self::STAMP_FILE;
    }
}
