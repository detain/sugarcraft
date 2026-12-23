<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Channels\Support;

use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;

/**
 * A channel bundle of this repository, installed the way a user's is: copied
 * into a directory of its own, without what only its developers have.
 *
 * One copy serves the whole process. The entrypoint is a named class, and a
 * second copy of it would be refused as a collision, whichever test file
 * loaded the first; the classes behind it are read from the copy on first use,
 * so it stays until the process ends.
 */
final class InstalledBundle
{
    private static ?string $home = null;

    /** The directory $name is installed in. */
    public static function dir(string $name): string
    {
        if (self::$home === null) {
            self::$home = sys_get_temp_dir() . '/candy-code-installed-' . bin2hex(random_bytes(6));
            mkdir(self::$home, 0o700);
            register_shutdown_function(self::remove(...), self::$home, (int) getmypid());
        }
        $target = self::$home . '/' . $name;
        if (!is_dir($target)) {
            self::copy(\dirname(__DIR__, 4) . '/' . $name, $target);
        }

        return $target;
    }

    /** A forked child inherits the call, and the copy is not its to remove. */
    private static function remove(string $home, int $owner): void
    {
        if ($owner === getmypid()) {
            ProtocolFixture::removeTree($home);
        }
    }

    private static function copy(string $source, string $target): void
    {
        mkdir($target);
        chmod($target, 0o755); // mkdir is umask-filtered, and the loader refuses what others may write
        foreach (scandir($source) ?: [] as $entry) {
            // vendor/ is a developer's gitignored install (100+ MB), never part of the shipped bytes.
            if (\in_array($entry, ['.', '..', '.phpunit.cache', 'vendor'], true)) {
                continue;
            }
            if (is_dir($source . '/' . $entry)) {
                self::copy($source . '/' . $entry, $target . '/' . $entry);
                continue;
            }
            copy($source . '/' . $entry, $target . '/' . $entry);
            chmod($target . '/' . $entry, 0o644);
        }
    }
}
