<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support\Directories;

/**
 * Which children of a directory are network shares, told by the kernel's list
 * of mounts and so without asking the share, which would not answer once its
 * server is gone.
 *
 * Linux only; elsewhere nothing is known to be one.
 */
final class NetworkMounts
{
    /** Filesystems another machine, or a program, has to answer for. */
    private const TYPES = ['nfs', 'nfs4', 'cifs', 'smb3', 'smbfs', 'ceph', 'glusterfs', 'afs', 'lustre', '9p', 'autofs', 'fuse'];

    private function __construct()
    {
    }

    /**
     * The names in $directory, a real path, that such a share is mounted at.
     *
     * @param string|null $mountInfo the content of `/proc/self/mountinfo`; the system's when null
     * @return array<string, true>
     */
    public static function in(string $directory, ?string $mountInfo = null): array
    {
        if ($mountInfo === null) {
            $mountInfo = \PHP_OS_FAMILY === 'Linux' ? (string) @\file_get_contents('/proc/self/mountinfo') : '';
        }
        $prefix = \rtrim($directory, '/') . '/';
        $names = [];
        foreach (\explode("\n", $mountInfo) as $line) {
            // "id parent dev root MOUNT-POINT options [tags] - TYPE source options"
            [$mount, $kind] = \explode(' - ', $line, 2) + [1 => ''];
            $type = \explode(' ', $kind, 2)[0];
            if (!\in_array($type, self::TYPES, true) && !\str_starts_with($type, 'fuse.')) {
                continue;
            }
            $point = \stripcslashes(\explode(' ', $mount)[4] ?? '');
            $name = \str_starts_with($point, $prefix) ? \substr($point, \strlen($prefix)) : '';
            if ($name !== '' && !\str_contains($name, '/')) {
                $names[$name] = true;
            }
        }

        return $names;
    }
}
