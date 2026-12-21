<?php

declare(strict_types=1);

namespace SugarCraft\Top\Collect;

/**
 * Race-tolerant file primitives shared by the collectors.
 *
 * WHY every read is suppressed and folded to null: /proc and /sys entries
 * vanish between a directory listing and the open (a pid exits, a USB
 * battery is pulled), and some sysfs attributes exist but fail on read
 * (EINVAL from `carrier` on a downed link). btop wraps each of these in
 * try/catch and moves on; here the same tolerance is one null check at the
 * call site. The suppression covers diagnostics, not every fault: an
 * unreadable, vanished or over-cap entry returns null (an empty list from
 * {@see entries()}), while a TypeError, a ValueError or a throwing stream
 * wrapper still surfaces — these helpers throw only on programmer error.
 *
 * WHY the read is capped: these helpers are the choke point for every
 * procfs/sysfs parse, and a pathological node (huge, or one that reports no
 * size and streams without bound) would otherwise be read whole every
 * sample. file() reads at most one byte past {@see MAX_BYTES} and refuses
 * anything larger with the same null the race folds already produce, so a
 * cap breach is indistinguishable from a vanished entry at the call site
 * and the null-folding promise above stands unchanged.
 *
 * @internal collectors only — not part of candy-top's public surface.
 */
final class Read
{
    /**
     * Read ceiling, the house 1 MiB cap shared by {@see VmFleet::XML_MAX_BYTES},
     * ContainerEngine's private read and the ConfigFile/TreeStateFile gates:
     * no legitimate /proc or /sys node a collector parses comes close, so
     * anything larger is exactly the pathological case the cap exists for.
     */
    public const MAX_BYTES = 1 << 20;

    private function __construct()
    {
    }

    public static function file(string $path): ?string
    {
        // The max-length arg (the ContainerEngine idiom) is what bounds the
        // read itself: filesize() cannot answer for procfs nodes, which
        // report st_size 0 while streaming. One byte past the cap is all a
        // refusal needs to see.
        $contents = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($contents === false || \strlen($contents) > self::MAX_BYTES) {
            return null;
        }

        return $contents;
    }

    /** First line, trimmed; null when unreadable or empty. */
    public static function line(string $path): ?string
    {
        $contents = self::file($path);
        if ($contents === null) {
            return null;
        }
        // Not strtok(...) ?: '' — a sysfs flag reading "0" is falsy.
        $line = trim(explode("\n", $contents, 2)[0]);

        return $line === '' ? null : $line;
    }

    public static function int(string $path): ?int
    {
        $line = self::line($path);

        return $line !== null && preg_match('/^-?\d+$/', $line) === 1 ? (int) $line : null;
    }

    public static function float(string $path): ?float
    {
        $line = self::line($path);

        return $line !== null && is_numeric($line) ? (float) $line : null;
    }

    /**
     * Directory entries without dot entries, natural-sorted so hwmon10
     * follows hwmon9 and output order is deterministic across hosts.
     *
     * @return list<string>
     */
    public static function entries(string $dir): array
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            return [];
        }
        $entries = array_values(array_filter($entries, static fn (string $e): bool => $e !== '.' && $e !== '..'));
        natsort($entries);

        return array_values($entries);
    }
}
