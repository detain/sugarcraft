<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The few fields of a run record that say whose it is and how it stands,
 * remembered for as long as the file is the same.
 *
 * WHY. A record holds every stage's output and can be megabytes long, while
 * whoever asks whether a run still has a process ({@see WorkflowEngine::isDriven()})
 * wants its status and a pid, and may ask several times a second. Only what the
 * file says is remembered, never the answer: whether that pid is alive is the
 * caller's to ask again.
 */
final class WorkflowRecordFacts
{
    private const FIELDS = ['workflowId' => 1, 'workflowPath' => 1, 'planRun' => 1, 'savedAs' => 1, 'startedAt' => 1, 'stagesCompleted' => 1, 'status' => 1, 'pausedCleanly' => 1, 'pid' => 1, 'pidStartedAt' => 1, 'session' => 1];

    /** @var array<string, array{0: list<int>, 1: array<string, mixed>}> by path: the file's identity and its facts */
    private static array $known = [];

    private static int $decoded = 0;

    private function __construct()
    {
    }

    /**
     * @param ?int $now the time in Unix seconds; null asks the clock
     * @return ?array<string, mixed> null when there is no such file, [] for one that is not a readable record
     */
    public static function of(string $file, ?int $now = null): ?array
    {
        clearstatcache(true, $file);
        $stat = is_file($file) ? @stat($file) : false;
        if ($stat === false) {
            unset(self::$known[$file]);

            return null;
        }
        $identity = [$stat['mtime'], $stat['ctime'], $stat['size'], $stat['ino']];
        if ((self::$known[$file][0] ?? null) === $identity) {
            return self::$known[$file][1];
        }

        self::$decoded++;
        $record = json_decode((string) @file_get_contents($file), true);
        $facts = is_array($record) ? array_intersect_key($record, self::FIELDS) : [];
        // File times are whole seconds: one written in this one may be
        // written again without looking any different.
        if ($stat['ctime'] < ($now ?? time()) - 1) {
            self::$known[$file] = [$identity, $facts];
        } else {
            unset(self::$known[$file]);
        }

        return $facts;
    }

    /** Records read and decoded by this process so far. */
    public static function decoded(): int
    {
        return self::$decoded;
    }
}
