<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\SessionDirectory;

/** Which directory a stored session belongs to, and so which process may run it. */
final class SessionDirectoryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = (string) \realpath(\sys_get_temp_dir()) . '/crush-session-directory-' . \bin2hex(\random_bytes(6));
        \mkdir($this->dir . '/project', 0o700, true);
        \symlink($this->dir . '/project', $this->dir . '/link');
        \touch($this->dir . '/file');
    }

    protected function tearDown(): void
    {
        \unlink($this->dir . '/link');
        \unlink($this->dir . '/file');
        \rmdir($this->dir . '/project');
        \rmdir($this->dir);
    }

    public function testARowBelongsToTheDirectoryItNamesHoweverEitherSideIsSpelled(): void
    {
        foreach (['/project', '/link', '/project/../project/'] as $spelling) {
            $directory = SessionDirectory::of(['cwd' => $this->dir . $spelling]);
            self::assertSame($this->dir . '/project', $directory->path);
            self::assertTrue($directory->belongsTo($this->dir . '/link'), $spelling);
            self::assertFalse($directory->belongsTo($this->dir), $spelling);
            self::assertFalse($directory->isMissing());
        }
    }

    public function testARowThatNamesNoDirectoryBelongsToWhoeverIsAsked(): void
    {
        foreach ([null, [], ['cwd' => null], ['cwd' => '']] as $row) {
            self::assertTrue(SessionDirectory::of($row)->belongsTo($this->dir));
            self::assertFalse(SessionDirectory::of($row)->isMissing());
        }
        self::assertTrue(SessionDirectory::of(['cwd' => $this->dir])->belongsTo(null), 'a process with no root serves any');
    }

    public function testADirectoryThatIsGoneBelongsToNobody(): void
    {
        foreach (['/gone', '/file'] as $path) {
            $directory = SessionDirectory::of(['cwd' => $this->dir . $path]);
            self::assertTrue($directory->isMissing());
            self::assertSame($this->dir . $path, $directory->recorded);
            self::assertFalse($directory->belongsTo($this->dir));
            self::assertFalse($directory->belongsTo($this->dir . $path));
        }
    }
}
