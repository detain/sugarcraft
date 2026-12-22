<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Tools\Sandbox\JailPaths;

/**
 * The names of the files git tracks, read from the index of a repository: what
 * `git ls-files` prints, without starting git while the user waits for a
 * permission decision.
 *
 * Only the names are read. An index in a form this class does not know (a split
 * or sparse one, a version after 4) is null, never a shorter list.
 */
final class GitIndex
{
    /** The largest index worth reading; some 300,000 files. */
    private const MAX_BYTES = 1 << 25;

    /** Bytes in front of an entry's object name: times, device, inode, mode, owner, size. */
    private const STAT_BYTES = 40;

    private function __construct()
    {
    }

    /**
     * The repository $directory is in and the names tracked in it, relative to
     * its top. No repository, or one without an index, tracks nothing.
     *
     * @return array{top: string, names: list<string>}|null null when the index cannot be read
     */
    public static function above(string $directory): ?array
    {
        $top = rtrim($directory, '/');
        while (!file_exists($top . '/.git')) {
            $parent = \dirname($top === '' ? '/' : $top);
            if ($top === '' || $parent === $top) {
                return ['top' => $directory, 'names' => []];
            }
            $top = $parent === '/' ? '' : $parent;
        }
        $gitDir = array_key_first(JailPaths::gitDirs($top));
        if ($gitDir === null) {
            return null;
        }
        if (!file_exists($gitDir . '/index')) {
            return ['top' => $top, 'names' => []];
        }
        $bytes = @file_get_contents($gitDir . '/index', length: self::MAX_BYTES + 1);
        if ($bytes === false || \strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $names = self::parse($bytes, 20) ?? self::parse($bytes, 32);

        return $names === null ? null : ['top' => $top, 'names' => $names];
    }

    /**
     * @param int $hash bytes of an object name: 20 for SHA-1, 32 for SHA-256
     *
     * @return list<string>|null
     */
    private static function parse(string $bytes, int $hash): ?array
    {
        $end = \strlen($bytes) - $hash;
        if ($end < 12 || !str_starts_with($bytes, 'DIRC')) {
            return null;
        }
        /** @var array{version: int, count: int} $header */
        $header = unpack('Nversion/Ncount', $bytes, 4);
        if ($header['version'] < 2 || $header['version'] > 4) {
            return null;
        }
        $names = [];
        $name = '';
        $at = 12;
        for ($i = 0; $i < $header['count']; ++$i) {
            $start = $at;
            $at += self::STAT_BYTES + $hash;
            if ($at + 2 > $end) {
                return null;
            }
            $flags = \ord($bytes[$at]) << 8 | \ord($bytes[$at + 1]);
            $at += ($flags & 0x4000) !== 0 ? 4 : 2;
            $keep = '';
            if ($header['version'] === 4) {
                // The name starts like the one before it, less $drop bytes.
                $drop = -1;
                do {
                    if ($at >= $end) {
                        return null;
                    }
                    $byte = \ord($bytes[$at++]);
                    $drop = ($drop + 1) << 7 | ($byte & 0x7F);
                } while (($byte & 0x80) !== 0 && $drop < self::MAX_BYTES);
                if ($drop > \strlen($name)) {
                    return null;
                }
                $keep = substr($name, 0, \strlen($name) - $drop);
            }
            $stop = strpos($bytes, "\0", min($at, $end));
            if ($stop === false || $stop > $end) {
                return null;
            }
            $name = $keep . substr($bytes, $at, $stop - $at);
            // The flags repeat the length: a wrong guess of $hash ends here.
            if ($name === '' || min(\strlen($name), 0xFFF) !== ($flags & 0xFFF)) {
                return null;
            }
            $names[] = $name;
            $at = $header['version'] === 4 ? $stop + 1 : $start + (($stop - $start + 8) & ~7);
        }
        // An extension in lower case changes what the entries mean.
        while ($at + 8 <= $end) {
            /** @var array{size: int} $extension */
            $extension = unpack('Nsize', $bytes, $at + 4);
            if (!ctype_upper($bytes[$at])) {
                return null;
            }
            $at += 8 + $extension['size'];
        }

        return $at === $end ? array_values(array_unique($names)) : null;
    }
}
