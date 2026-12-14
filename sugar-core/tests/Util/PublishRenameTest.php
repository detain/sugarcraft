<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Util;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\PublishRename;

final class PublishRenameTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'publish-rename-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0o700);
    }

    protected function tearDown(): void
    {
        foreach ((array) \glob($this->dir . \DIRECTORY_SEPARATOR . '*') as $file) {
            @\unlink((string) $file);
        }
        @\rmdir($this->dir);
    }

    public function testPosixNeverRetries(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('The retry is the Windows arm.');
        }
        $from = $this->dir . '/a';
        \file_put_contents($from, 'x');

        self::assertFalse(PublishRename::retry($from, $this->dir . '/b'), 'a POSIX rename failure is never transient');
        self::assertFileExists($from);
    }

    public function testAMissingSourceIsNotRetried(): void
    {
        self::assertFalse(PublishRename::retry($this->dir . '/gone', $this->dir . '/b'));
    }

    public function testWindowsRetryPublishesOnceTheTargetIsFree(): void
    {
        if (\DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('The retry is the Windows arm.');
        }
        $from = $this->dir . '\\new';
        $to = $this->dir . '\\target';
        \file_put_contents($from, 'new');
        \file_put_contents($to, 'old');

        self::assertTrue(PublishRename::retry($from, $to));
        self::assertSame('new', \file_get_contents($to));
    }
}
