<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\PrivateFile;
use SugarCraft\Plugins\Authorization\PrivateFileException;
use SugarCraft\Plugins\Tests\Support\Scratch;

final class PrivateFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('File modes and owners are a POSIX matter.');
        }
        $this->dir = Scratch::dir('private-file');
    }

    protected function tearDown(): void
    {
        Scratch::remove($this->dir);
    }

    private function file(int $mode = 0600, string $contents = "hunter2\n"): string
    {
        $path = Scratch::put($this->dir . '/secret', $contents);
        \chmod($path, $mode);

        return $path;
    }

    public function testReadsAPrivateFile(): void
    {
        self::assertSame("hunter2\n", PrivateFile::read($this->file(), 'the file'));
        self::assertSame('hunter2', PrivateFile::secret($this->file(), 'the file'));
        self::assertSame('hunter2', PrivateFile::secret($this->file(0400), 'the file'));
    }

    #[DataProvider('looseModes')]
    public function testRefusesAFileOthersCanReach(int $mode): void
    {
        $this->assertRefused($this->file($mode), 'can be reached by other users');
    }

    /** @return iterable<string, array{int}> */
    public static function looseModes(): iterable
    {
        yield 'world-readable' => [0604];
        yield 'group-readable' => [0640];
        yield 'world-writable' => [0602];
        yield 'group-writable' => [0620];
        yield 'the usual 0644' => [0644];
    }

    public function testRefusesASymlinkEvenToAPrivateFile(): void
    {
        $this->file();
        \symlink($this->dir . '/secret', $this->dir . '/link');

        $this->assertRefused($this->dir . '/link', 'symbolic link');
    }

    public function testRefusesAnotherOwner(): void
    {
        $this->assertRefused($this->file(), 'belongs to another user', PrivateFile::processUid() + 1);
    }

    public function testRefusesADirectoryOthersCanWriteTo(): void
    {
        $path = $this->file();
        \chmod($this->dir, 0777);

        $this->assertRefused($path, 'the directory of the password file can be changed');
    }

    public function testRefusesWhatIsNotAFile(): void
    {
        $this->assertRefused($this->dir, 'not a regular file');
        $this->assertRefused($this->dir . '/missing', 'does not exist');
        $this->assertRefused('', 'does not exist');
        $this->assertRefused($this->dir . "/a\0b", 'does not exist');
    }

    public function testRefusesAFifoWithoutWaitingOnIt(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            self::markTestSkipped('needs ext-posix');
        }
        \posix_mkfifo($this->dir . '/pipe', 0600);

        $this->assertRefused($this->dir . '/pipe', 'not a regular file');
    }

    public function testRefusesAnEmptySecret(): void
    {
        $this->expectException(PrivateFileException::class);
        PrivateFile::secret($this->file(0600, "\n"), 'the password file');
    }

    private function assertRefused(string $path, string $why, ?int $uid = null): void
    {
        try {
            PrivateFile::read($path, 'the password file', $uid);
            self::fail('read a file that is not private');
        } catch (PrivateFileException $e) {
            self::assertStringContainsString($why, $e->getMessage());
            self::assertStringNotContainsString($this->dir, $e->getMessage());
            self::assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }
}
