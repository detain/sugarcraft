<?php

declare(strict_types=1);

namespace CandyGitServer\Tests;

use CandyGitServer\Support\PublishStream;
use PHPUnit\Framework\TestCase;

/**
 * Pins for the bounded publish writer wired into the upload-pack send legs.
 *
 * The writer must: report honest byte counts, never fake success on a short
 * or failed write, give up inside its deadline on a full pipe (stalled), and
 * map a closed reader to a broken outcome that the caller answers with 500.
 */
final class PublishStreamTest extends TestCase
{
    public function testWritesTheWholeStreamToAFileAndReportsOk(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cgspub');
        self::assertIsString($path);
        $fh = fopen($path, 'wb');
        self::assertIsResource($fh);
        $bytes = random_bytes(4096);
        $res = PublishStream::send($fh, $bytes, 2.0);
        fclose($fh);
        unlink($path);
        self::assertSame(['written' => 4096, 'outcome' => PublishStream::OK], $res);
    }

    public function testEmptyStreamReportsZeroBytesOk(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cgspub');
        self::assertIsString($path);
        $fh = fopen($path, 'wb');
        self::assertIsResource($fh);
        $res = PublishStream::send($fh, '', 2.0);
        fclose($fh);
        unlink($path);
        self::assertSame(['written' => 0, 'outcome' => PublishStream::OK], $res);
    }

    public function testFullUnreadPipeStallsWithinItsDeadline(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        [$writer, $reader] = $pair;
        stream_set_blocking($writer, false);
        // 1 MiB into a unix socket pair nobody drains: the buffers fill and
        // the zero-write loop must run out of budget, never spin forever.
        $start = microtime(true);
        $res = PublishStream::send($writer, random_bytes(1048576), 0.25);
        $elapsed = microtime(true) - $start;
        fclose($writer);
        fclose($reader);
        self::assertSame(PublishStream::STALLED, $res['outcome']);
        self::assertLessThan(2.0, $elapsed);
        self::assertGreaterThan(0, $res['written']);
    }

    public function testClosedPipeReportsBrokenNotPartialSuccess(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        [$writer, $reader] = $pair;
        stream_set_blocking($writer, false);
        // Fill so fwrite returns 0, then close the reader: every further
        // write is EPIPE, which must surface as broken (never as ok).
        $big = random_bytes(1048576);
        $before = PublishStream::send($writer, $big, 0.05);
        fclose($reader);
        $res = PublishStream::send($writer, $before['written'] > 0 ? $big : $big, 0.5);
        fclose($writer);
        self::assertSame(PublishStream::BROKEN, $res['outcome']);
    }

    public function testIncompleteWritesAreNeverCountedAsComplete(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        [$writer, $reader] = $pair;
        stream_set_blocking($writer, false);
        // A 256 KiB payload into an undrained pipe cannot land whole; the
        // reported count must be what actually went, not the payload size.
        $payload = random_bytes(262144);
        $res = PublishStream::send($writer, $payload, 0.25);
        $read = stream_get_contents($reader);
        fclose($writer);
        fclose($reader);
        self::assertSame(PublishStream::STALLED, $res['outcome']);
        self::assertSame(strlen($read), $res['written']);
        self::assertNotSame(strlen($payload), $res['written']);
    }

    public function testPktLineFragmentationIsReassembledByteForByte(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cgspub');
        self::assertIsString($path);
        $fh = fopen($path, 'wb');
        self::assertIsResource($fh);
        // 4000-byte payload forces 401+ chunks against the 10KiB window
        // boundary (CHUNK_BYTES math): the reassembly must be exact.
        $bytes = random_bytes(4013);
        $written = 0;
        $off = 0;
        while ($off < strlen($bytes)) {
            $chunk = substr($bytes, $off, 10);
            $res = PublishStream::send($fh, $chunk, 2.0);
            self::assertSame(PublishStream::OK, $res['outcome']);
            $written += $res['written'];
            $off += $chunk;
            if ($off >= strlen($bytes)) {
                break;
            }
        }
        $content = (string) file_get_contents($path);
        fclose($fh);
        unlink($path);
        self::assertSame($bytes, $content);
        self::assertSame(strlen($bytes), $written);
    }
}
