<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Support;

use PHPUnit\Framework\TestCase;

final class ScratchTest extends TestCase
{
    public function testRemovingALinkLeavesItsTargetAlone(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('File modes are a POSIX matter.');
        }
        $target = Scratch::dir('target');
        $tree = Scratch::dir('tree');
        try {
            \chmod($target, 0700);
            \symlink($target, $tree . '/link');
            Scratch::remove($tree);
            \clearstatcache();

            self::assertDirectoryDoesNotExist($tree);
            self::assertSame(0700, \fileperms($target) & 0777);
        } finally {
            Scratch::remove($target);
        }
    }

    public function testANamedPipeDoesNotKeepTheTreeAlive(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            self::markTestSkipped('needs ext-posix');
        }
        $tree = Scratch::dir('tree');
        \posix_mkfifo($tree . '/pipe', 0600);
        Scratch::remove($tree);
        \clearstatcache();

        self::assertDirectoryDoesNotExist($tree);
    }
}
