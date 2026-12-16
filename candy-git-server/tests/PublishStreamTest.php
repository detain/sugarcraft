<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests;

use SugarCraft\GitServer\Support\PublishStream;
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
        $res = PublishStream::send($fh, $bytes, microtime(true) + 2.0);
        fclose($fh);
        unlink($path);
        self::assertSame(['written' => 4096, 'outcome' => 'ok'], $res);
    }

    public function testEmptyStreamReportsZeroBytesOk(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cgspub');
        self::assertIsString($path);
        $fh = fopen($path, 'wb');
        self::assertIsResource($fh);
        $res = PublishStream::send($fh, '', microtime(true) + 2.0);
        fclose($fh);
        unlink($path);
        self::assertSame(['written' => 0, 'outcome' => 'ok'], $res);
    }

    public function testFullUnreadPipeStallsWithinItsDeadline(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        [$writer, $reader] = $pair;
        stream_set_blocking($writer, false);
        if (!self::clampSendBuffer($writer)) {
            $this->markTestSkipped('the stall pins need ext-sockets to clamp the send buffer');
        }
        // 1 MiB into a clamped socket pair nobody drains: the buffers fill
        // and the zero-write loop must run out of budget, never spin
        // forever.
        $start = microtime(true);
        $res = PublishStream::send($writer, random_bytes(1048576), $start + 0.25);
        $elapsed = microtime(true) - $start;
        fclose($writer);
        fclose($reader);
        self::assertSame('stalled', $res['outcome']);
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
        $before = PublishStream::send($writer, $big, microtime(true) + 0.05);
        fclose($reader);
        $res = PublishStream::send($writer, $big, microtime(true) + 0.5);
        fclose($writer);
        self::assertSame('broken', $res['outcome']);
    }

    public function testIncompleteWritesAreNeverCountedAsComplete(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        [$writer, $reader] = $pair;
        stream_set_blocking($writer, false);
        if (!self::clampSendBuffer($writer)) {
            $this->markTestSkipped('the stall pins need ext-sockets to clamp the send buffer');
        }
        // A 256 KiB payload into a clamped, undrained pipe cannot land
        // whole; the reported count must be what actually went, not the
        // payload size.
        $payload = random_bytes(262144);
        $res = PublishStream::send($writer, $payload, microtime(true) + 0.25);
        // Close the writer BEFORE the read-back: the blocking reader needs
        // the writer's EOF to terminate, and the clamp guarantees send()
        // stopped short of the whole payload.
        fclose($writer);
        $read = stream_get_contents($reader);
        fclose($reader);
        self::assertSame('stalled', $res['outcome']);
        self::assertSame(strlen($read), $res['written']);
        self::assertNotSame(strlen($payload), $res['written']);
    }

    public function testPktLineFragmentationIsReassembledByteForByte(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cgspub');
        self::assertIsString($path);
        $fh = fopen($path, 'wb');
        self::assertIsResource($fh);
        // 4013-byte payload split into 10-byte fragments: each send() call
        // lands well inside the CHUNK_BYTES window, and the reassembly on
        // the other side must be byte-exact.
        $bytes = random_bytes(4013);
        $written = 0;
        $off = 0;
        while ($off < strlen($bytes)) {
            $chunk = substr($bytes, $off, 10);
            $res = PublishStream::send($fh, $chunk, microtime(true) + 2.0);
            self::assertSame('ok', $res['outcome']);
            $written += $res['written'];
            $off += strlen($chunk);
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

    /**
     * Clamp the writer's kernel send buffer so a non-blocking fwrite on an
     * undrained pair actually fills at kilobyte scale. This host's default
     * wmem is 16 MiB (measured: /proc/sys/net/core/wmem_default), at which
     * a 1 MiB payload lands whole and the stall pins would report `ok`
     * instead of `stalled`. SO_SNDBUF 8192 doubles to an effective 16384
     * and the first 1 MiB write accepts 16256, the next returns 0 — the
     * full-queue answer the loop is written for.
     *
     * @param resource $writer
     */
    private static function clampSendBuffer($writer): bool
    {
        if (!\function_exists('socket_import_stream')) {
            return false;
        }
        $socket = \socket_import_stream($writer);
        if ($socket === false) {
            return false;
        }

        return \socket_set_option($socket, \SOL_SOCKET, \SO_SNDBUF, 8192);
    }
}
