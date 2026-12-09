<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Support;

use SugarCraft\Releases\PharVersion;

/**
 * The version string this tool reports on `--version`.
 *
 * The stamp grammar now lives once, in sugar-releases' PharVersion (P3-8c
 * retired this file's copy of it): {@see self::CURRENT} is the checkout
 * fallback and the ONE override is the build stamp of the phar this process
 * was launched from. candy-flappy ships no `self-update`, so nothing here
 * orders versions — this class names the two app-side constants and answers
 * the user-facing line.
 *
 * WHY THE ARCHIVE ARM EXISTS AT ALL (DST-1): the frozen `vendor/` baked
 * into a release archive reports the BUILD ROOT's dev guess, so a `--version`
 * that trusted anything but the archive's own manifest would lie about the
 * artifact it is running from. The build stamps `metadata['version']` in
 * tools/build-phar.php; the vendored PharVersion is the reader, and
 * tools/build-phar.php validates every stamp through that same class before
 * it bakes one.
 *
 * The strict grammar is the family change this migration brings (P3-8c,
 * landed for candy-gifview first): a dev-built archive carrying the
 * `dev-build` sentinel now REPORTS `dev-build` instead of quietly falling
 * through to {@see self::CURRENT} — an honest identity for the artifact it
 * is running from — and any stamped value that is neither a release version
 * nor a dev identity falls back to CURRENT instead of being printed as a
 * version. The build refuses to bake such a value in the first place.
 */
final class Version
{
    /**
     * The release namespace whose tags name a candy-flappy version: the phar
     * build stamps the full tag, the reader strips the prefix — one
     * spelling, both ends (pinned against tools/build-phar.php's own filter
     * by tests/VersionTest).
     */
    public const TAG_PREFIX = 'candy-flappy/';

    /** Fallback for non-phar installs: a source checkout has no fixed version. */
    public const CURRENT = 'dev-master';

    /**
     * The `--version` line: plain text, newline-terminated, produced by no
     * state and no host probe — the flag must answer anywhere.
     */
    public static function line(): string
    {
        return 'candy-flappy ' . self::current() . "\n";
    }

    /**
     * The version this process reports: the archive stamp when running from
     * a stamped phar, {@see self::CURRENT} everywhere else. The '' the
     * class_exists arm answers is exactly what PharVersion::withPharPath()
     * treats as "no host archive".
     */
    public static function current(): string
    {
        $running = \class_exists('Phar') ? \Phar::running(false) : '';

        return PharVersion::new(self::TAG_PREFIX, self::CURRENT)
            ->withPharPath($running !== '' ? $running : '')
            ->current();
    }
}
