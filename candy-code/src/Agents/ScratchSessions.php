<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Support\AtomicFileWriter;
use SugarCraft\Code\Support\Daemonize;

/**
 * Which sessions a run's scratch directory belongs to, so its files do not
 * expire under the session that started the run and may still read them.
 *
 * A session is known by the process it lives in. A run often happens in
 * another one: a forked child, which takes {@see $processes} along, or a
 * background daemon, which is handed them ({@see inherit()}).
 */
final class ScratchSessions
{
    /** The directory, under the scratch base, of the records; a dot name, so no run's. */
    public const DIRECTORY = '.sessions';

    /** @var list<array{pid: int, start: ?int}> */
    private static array $processes = [];

    private function __construct()
    {
    }

    /**
     * The processes of the session this one works for. The first caller of a
     * process is taken as the session itself, so it has to be asked before
     * anything is forked.
     *
     * @return list<array{pid: int, start: ?int}>
     */
    public static function current(): array
    {
        if (self::$processes === []) {
            $pid = (int) getmypid();
            self::$processes = [['pid' => $pid, 'start' => Daemonize::startTime($pid)]];
        }

        return self::$processes;
    }

    /** Take over $processes, which came with a daemon's spawn config, beside this process itself. */
    public static function inherit(mixed $processes): void
    {
        self::$processes = [...self::live($processes), ...self::current()];
    }

    /** Record that this session started, or went on with, the run whose record is $file. */
    public static function note(string $file): void
    {
        $sessions = self::open($file);
        foreach (self::current() as $process) {
            if (!\in_array($process, $sessions, true)) {
                $sessions[] = $process;
            }
        }
        try {
            AtomicFileWriter::write($file, (string) json_encode($sessions));
        } catch (\RuntimeException) {
            // The files then expire by age alone.
        }
    }

    /**
     * The recorded sessions that are still open.
     *
     * @return list<array{pid: int, start: ?int}>
     */
    public static function open(string $file): array
    {
        return is_file($file) ? self::live(json_decode((string) @file_get_contents($file), true)) : [];
    }

    /** @return list<array{pid: int, start: ?int}> */
    private static function live(mixed $processes): array
    {
        $live = [];
        foreach (\is_array($processes) ? $processes : [] as $process) {
            if (!\is_array($process) || !\is_int($process['pid'] ?? null)) {
                continue;
            }
            $start = \is_int($process['start'] ?? null) ? $process['start'] : null;
            if (Daemonize::isSameProcess($process['pid'], $start)) {
                $live[] = ['pid' => $process['pid'], 'start' => $start];
            }
        }

        return $live;
    }
}
