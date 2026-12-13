<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Validator;

use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\Validator\AbsolutePath;

/**
 * Existence legs build real temp files/dirs in setUp; a neutered realpath or
 * is_file leg makes the refusal assertions fail because the path would pass.
 */
final class AbsolutePathTest extends TestCase
{
    private AbsolutePath $v;

    private string $file;

    private string $dir;

    protected function setUp(): void
    {
        $this->v = new AbsolutePath();
        $root = \sys_get_temp_dir() . '/bo-l2a-abs-' . \uniqid('', true);
        \mkdir($root, 0o777, true);
        $this->file = $root . '/note.txt';
        \file_put_contents($this->file, 'x');
        $this->dir = $root . '/nested';
        \mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        \unlink($this->file);
        @rmdir($this->dir);
        @rmdir(\dirname($this->file));
    }

    public function testExistingFileAndDirectoryPass(): void
    {
        $this->assertSame(true, $this->v->validate($this->file));
        $this->assertSame(true, $this->v->validate($this->dir));
        $this->assertSame(true, $this->v->validate('/'));
    }

    public function testEmptyRefusedWithOwnMessage(): void
    {
        // Deviation from the Required-leg convention, documented in src:
        // an empty path is never absolute, so silence would publish a bogus
        // settings value once Required is absent.
        $this->assertSame('Path must not be empty', $this->v->validate(''));
        $this->assertSame('Path must not be empty', $this->v->validate('   '));
    }

    public function testRelativeRefused(): void
    {
        $this->assertSame('Path must be absolute (start with /)', $this->v->validate('notes/2024.md'));
    }

    public function testDoubleSlashRootRefused(): void
    {
        // realpath silently normalizes '//tmp' on POSIX; the validator refuses
        // the doubled form outright.
        $this->assertSame('Path must not start with a double slash', $this->v->validate('//etc/passwd'));
    }

    public function testMissingPathRefused(): void
    {
        $ghost = $this->dir . '/ghost.txt';
        $this->assertSame('Path does not exist', $this->v->validate($ghost));
    }

    public function testDanglingSymlinkRefused(): void
    {
        $link = \dirname($this->file) . '/dangling';
        \symlink($this->dir . '/nothing-here', $link);
        try {
            $this->assertSame('Path does not exist', $this->v->validate($link));
        } finally {
            \unlink($link);
        }
    }

    public function testSymlinkToFileTargetPasses(): void
    {
        $link = \dirname($this->file) . '/to-note';
        \symlink($this->file, $link);
        try {
            $this->assertSame(true, $this->v->validate($link));
        } finally {
            \unlink($link);
        }
    }
}
