<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Util;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\FileMode;

final class FileModeTest extends TestCase
{
    protected function tearDown(): void
    {
        FileMode::overrideForTests(null);
    }

    public function testHostDetectionFollowsTheDirectorySeparator(): void
    {
        self::assertSame(\DIRECTORY_SEPARATOR !== '\\', FileMode::enforced());
    }

    public function testTheTestSeamPinsBothAnswersAndNullRestoresDetection(): void
    {
        FileMode::overrideForTests(false);
        self::assertFalse(FileMode::enforced());

        FileMode::overrideForTests(true);
        self::assertTrue(FileMode::enforced());

        FileMode::overrideForTests(null);
        self::assertSame(\DIRECTORY_SEPARATOR !== '\\', FileMode::enforced());
    }

    public function testAnOrdinaryDirectoryIsSearchableAndAMissingOneIsNot(): void
    {
        $dir = sys_get_temp_dir() . '/filemode-searchable-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o700);

        try {
            self::assertTrue(FileMode::searchable($dir), 'a directory this process made is searchable on every host');
            self::assertFalse(FileMode::searchable($dir . '/missing'));
            touch($dir . '/file');
            self::assertFalse(FileMode::searchable($dir . '/file'), 'a regular file is no directory');
        } finally {
            @unlink($dir . '/file');
            rmdir($dir);
        }
    }

    public function testWithModeBitsEnforcedTheSearchBitDecides(): void
    {
        if (!FileMode::enforced() || (\function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            // Windows has no search bit to clear, and root searches regardless.
            self::assertTrue(FileMode::searchable(sys_get_temp_dir()));

            return;
        }

        $dir = sys_get_temp_dir() . '/filemode-unsearchable-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o700);
        chmod($dir, 0o600);

        try {
            self::assertFalse(FileMode::searchable($dir), 'a directory without its x bit cannot be looked into');
        } finally {
            chmod($dir, 0o700);
            rmdir($dir);
        }
    }
}
