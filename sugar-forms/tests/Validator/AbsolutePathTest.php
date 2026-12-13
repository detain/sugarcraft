<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Validator;

use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\Validator\AbsolutePath;

/**
 * Existence legs build real temp files/dirs in setUp; a neutered realpath or
 * is_file leg makes the refusal assertions fail because the path would pass.
 *
 * Portability law: every fixture joins with DIRECTORY_SEPARATOR so the temp
 * root is drive-lettered on Windows and slash-rooted on POSIX, and each
 * Windows-form pin asserts the message the validator answers AFTER the
 * absolute leg — the existence refusal 'Path does not exist' — which holds
 * identically on both platforms without pretending C:\ or a UNC share is
 * reachable from Linux. The pre-fix behavior was the absolute refusal
 * ('Path must be absolute (start with /)'), so each pin is red against the
 * old logic on every OS.
 */
final class AbsolutePathTest extends TestCase
{
    private AbsolutePath $v;

    private string $file;

    private string $dir;

    protected function setUp(): void
    {
        $this->v = new AbsolutePath();
        $root = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'bo-l2a-abs-' . \uniqid('', true);
        \mkdir($root, 0o777, true);
        $this->file = $root . \DIRECTORY_SEPARATOR . 'note.txt';
        \file_put_contents($this->file, 'x');
        $this->dir = $root . \DIRECTORY_SEPARATOR . 'nested';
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
        // On Windows the temp root carries a drive letter; on POSIX it starts
        // with '/'. Both must be accepted by the absolute leg and pass.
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
        $ghost = $this->dir . \DIRECTORY_SEPARATOR . 'ghost.txt';
        $this->assertSame('Path does not exist', $this->v->validate($ghost));
    }

    public function testDanglingSymlinkRefused(): void
    {
        $link = \dirname($this->file) . \DIRECTORY_SEPARATOR . 'dangling';
        if (!@\symlink($this->dir . \DIRECTORY_SEPARATOR . 'nothing-here', $link)) {
            $this->markTestSkipped('This platform/session does not permit creating symlinks.');
        }
        try {
            $this->assertSame('Path does not exist', $this->v->validate($link));
        } finally {
            \unlink($link);
        }
    }

    public function testSymlinkToFileTargetPasses(): void
    {
        $link = \dirname($this->file) . \DIRECTORY_SEPARATOR . 'to-note';
        if (!@\symlink($this->file, $link)) {
            $this->markTestSkipped('This platform/session does not permit creating symlinks.');
        }
        try {
            $this->assertSame(true, $this->v->validate($link));
        } finally {
            \unlink($link);
        }
    }

    public function testWindowsDriveRootsAreAbsoluteEverywhere(): void
    {
        // Pure-logic acceptance: recognized as absolute, refused at the
        // existence leg (these ghosts exist on no platform). Pre-patch the
        // answer was 'Path must be absolute (start with /)' on every OS.
        foreach ([
            'C:\\bo-l2a-no-such\\ghost.txt',
            'C:/bo-l2a-no-such/ghost.txt',
            'd:\\bo-l2a-no-such\\ghost.txt',
        ] as $ghost) {
            $this->assertSame('Path does not exist', $this->v->validate($ghost));
        }
    }

    public function testWindowsUncRootIsAbsoluteEverywhere(): void
    {
        // '.invalid' is RFC 2606 reserved — the share can never resolve, so
        // the existence refusal is deterministic on both platforms.
        $this->assertSame('Path does not exist', $this->v->validate('\\\\bo-l2a.invalid\\share\\note.txt'));
    }

    public function testDriveRelativeFormRefused(): void
    {
        // 'C:file' is drive-relative on Windows (the current directory on
        // that drive) — the separator after the colon is load-bearing.
        $this->assertSame('Path must be absolute (start with /)', $this->v->validate('C:notes.txt'));
    }

    public function testSingleBackslashRootRefused(): void
    {
        // A single leading backslash is drive-root-relative on Windows and
        // meaningless on POSIX; widening acceptance past UNC would wrongly
        // let realpath resolve it against the current drive.
        $this->assertSame('Path must be absolute (start with /)', $this->v->validate('\\Windows'));
    }
}
