<?php

declare(strict_types=1);

namespace SugarCraft\Releases\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Releases\RetryPolicy;
use SugarCraft\Releases\StreamedHash;

/**
 * The bounded-memory digest pair. The pins answer the only two questions the
 * swap asks of a multi-hundred-MB phar: does the streaming digest agree with
 * the whole-file digest it replaced (identical bytes, identical answer), and
 * does a broken input refuse instead of answering (null, never a confident
 * wrong digest)? No test here can pass on an implementation that loads the
 * payload into memory and hashes the string — updateFromStream feeds the
 * caller's context through hash_update_stream, one fixed buffer at a time.
 */
final class StreamedHashTest extends TestCase
{
    /** @var string */
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/p38-sh-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            @\unlink($file);
        }
        @\rmdir($this->dir);
    }

    public function testTheStreamedDigestEqualsTheWholeFileDigest(): void
    {
        $path = $this->dir . '/payload.bin';
        \file_put_contents($path, \random_bytes(64 * 1024));

        $stream = \fopen($path, 'rb');
        self::assertNotFalse($stream);
        $streamed = StreamedHash::hashFromStream($stream);
        \fclose($stream);

        self::assertSame(\hash_file('sha256', $path), $streamed);
    }

    public function testUpdateFromStreamFeedsTheCallersContextAndCountsBytes(): void
    {
        $path = $this->dir . '/counted.bin';
        $body = \str_repeat('sugar-releases', 512);
        \file_put_contents($path, $body);

        $context = \hash_init(StreamedHash::ALGORITHM);
        $stream = \fopen($path, 'rb');
        self::assertNotFalse($stream);
        $fed = StreamedHash::updateFromStream($context, $stream);
        \fclose($stream);

        self::assertSame(\strlen($body), $fed);
        self::assertSame(\hash('sha256', $body), \hash_final($context));
    }

    public function testAnExhaustedStreamFeedsZeroBytesAndStillCompletes(): void
    {
        $stream = \fopen('php://memory', 'rb');
        self::assertNotFalse($stream);
        $context = \hash_init(StreamedHash::ALGORITHM);

        self::assertSame(0, StreamedHash::updateFromStream($context, $stream));
        self::assertSame(\hash('sha256', ''), \hash_final($context));
        \fclose($stream);
    }

    public function testANonResourceRefusesInsteadOfAnswering(): void
    {
        self::assertFalse(StreamedHash::updateFromStream(\hash_init('sha256'), 'not a stream'));
        self::assertNull(StreamedHash::hashFromStream('not a stream'));
        self::assertNull(StreamedHash::hashFromStream(null));
    }

    public function testHashFromFileMirrorsHashFileAndRefusesMissingPaths(): void
    {
        $path = $this->dir . '/named.bin';
        \file_put_contents($path, 'signed payload');

        self::assertSame(\hash('sha256', 'signed payload'), StreamedHash::hashFromFile($path));
        self::assertNull(StreamedHash::hashFromFile($this->dir . '/never-existed.bin'));
    }
}
