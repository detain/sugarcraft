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
}
