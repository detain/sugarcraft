<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Support\PrivateRetainedDir;
use SugarCraft\Code\Support\ToolOutputSpill;

/**
 * A suite run must not write into the developer's own store of large tool
 * results: `tests/bootstrap.php` pins the default into the suite's sandbox.
 */
final class ToolOutputSpillProductionPathIsolationTest extends TestCase
{
    protected function tearDown(): void
    {
        ToolOutputSpill::useDirectoryForTesting(null);
    }

    public function testASpillWithNoDirectoryNamedStaysInTheSandbox(): void
    {
        $production = PrivateRetainedDir::forCurrentUser(ToolOutputSpill::DIR_NAME);
        $pin = ToolOutputSpill::defaultDirectoryPin();
        self::assertIsString($pin, 'tests/bootstrap.php stopped pinning the store');
        self::assertNotSame($production, $pin);

        $path = ToolOutputSpill::store('isolation ' . bin2hex(random_bytes(8)));

        self::assertIsString($path);
        self::assertFileExists($path);
        self::assertSame($pin, \dirname($path));
        self::assertFileDoesNotExist($production . '/' . basename($path));
        unlink($path);
    }

    public function testATestThatLetsGoOfItsOwnDirectoryComesBackToThePin(): void
    {
        ToolOutputSpill::useDirectoryForTesting('/elsewhere');
        self::assertSame('/elsewhere', ToolOutputSpill::directory());

        ToolOutputSpill::useDirectoryForTesting(null);
        self::assertSame(ToolOutputSpill::defaultDirectoryPin(), ToolOutputSpill::directory());
    }

    public function testWithoutThePinItIsTheStoreOfTheUser(): void
    {
        $pin = ToolOutputSpill::defaultDirectoryPin();
        ToolOutputSpill::pinDefaultDirectory(null);
        try {
            self::assertSame(PrivateRetainedDir::forCurrentUser(ToolOutputSpill::DIR_NAME), ToolOutputSpill::directory());
        } finally {
            ToolOutputSpill::pinDefaultDirectory($pin);
        }
    }
}
