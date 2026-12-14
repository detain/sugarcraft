<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Support;

/**
 * An output stream whose reader never reads, for tests that need a writer's
 * backlog to build up.
 *
 * POSIX: the stdin pipe of a `sleep 30` child. A unix socket pair would not
 * do there: it accepts far more than the writer's saturation threshold
 * before it blocks.
 *
 * Windows: a socket peer nobody reads. A Windows pipe write blocks until its
 * reader drains or exits, and PHP cannot make it non-blocking, so no backlog
 * could ever build behind a stalled pipe. A loopback socket stops accepting
 * at a few hundred KiB, well under the threshold.
 */
final class StalledReader
{
    /**
     * @param resource $stream the write end to hand the program as output
     * @param resource|null $process the stalled child, POSIX only
     * @param list<resource> $handles everything to close afterwards
     */
    private function __construct(
        public readonly mixed $stream,
        private readonly mixed $process,
        private readonly array $handles,
    ) {
    }

    public static function open(): self
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $pair = \stream_socket_pair(LocalSocketPair::DOMAIN, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
            if ($pair === false) {
                throw new \RuntimeException('stream_socket_pair() failed');
            }

            return new self($pair[0], null, $pair);
        }

        $process = \proc_open(['sleep', '30'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!\is_resource($process)) {
            throw new \RuntimeException('proc_open(sleep 30) failed');
        }

        return new self($pipes[0], $process, \array_values($pipes));
    }

    public function close(): void
    {
        if (\is_resource($this->process)) {
            \proc_terminate($this->process);
        }
        foreach ($this->handles as $handle) {
            if (\is_resource($handle)) {
                @\fclose($handle);
            }
        }
        if (\is_resource($this->process)) {
            \proc_close($this->process);
        }
    }
}
