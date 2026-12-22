<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support\Directories;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Support\Directories\NetworkMounts;

final class NetworkMountsTest extends TestCase
{
    private const MOUNTS = <<<'TXT'
        28 1 252:1 / / rw,relatime shared:1 - ext4 /dev/vda1 rw
        40 28 0:33 / /mnt/photos rw,relatime shared:20 - nfs4 nas:/photos rw,hard
        41 28 0:34 / /mnt/my\040share rw,relatime - cifs //nas/share rw
        42 28 0:35 / /mnt/laptop rw,nosuid master:3 shared:22 - fuse.sshfs me@laptop: rw
        43 28 8:17 / /mnt/disk rw,relatime - ext4 /dev/sdb1 rw
        44 40 0:36 / /mnt/photos/deep rw,relatime - nfs4 nas:/deep rw
        45 28 0:37 / /mnt2 rw,relatime - nfs4 nas:/other rw
        TXT;

    public function testSharesMountedRightInADirectoryAreNamed(): void
    {
        self::assertSame(['photos' => true, 'my share' => true, 'laptop' => true], NetworkMounts::in('/mnt', self::MOUNTS));
        self::assertSame(['deep' => true], NetworkMounts::in('/mnt/photos', self::MOUNTS));
        self::assertSame(['mnt2' => true], NetworkMounts::in('/', self::MOUNTS));
        self::assertSame([], NetworkMounts::in('/home', self::MOUNTS));
        self::assertSame([], NetworkMounts::in('/mnt', ''));
    }
}
