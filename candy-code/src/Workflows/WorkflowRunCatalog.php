<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The runs a record directory holds, of both kinds: the model's plans and the
 * saved workflows somebody ran. It answers "which runs did this session
 * start", for a view that lists them, and "which runs are there", for
 * {@see WorkflowRunRetention}.
 *
 * A plan run is known by its stored plan, which it has from its claim on, by
 * its record or by its journal. A saved workflow's run is known by its journal
 * alone, since its record may be named for the workflow and goes when the run
 * has done all it had to; one from before runs had journals is not listed. What a run is doing
 * is not read here; {@see WorkflowStepFeed::at()} on
 * {@see WorkflowRunEntry::$journal} says it.
 */
final class WorkflowRunCatalog
{
    /** The first line of a journal is its `run` line; no stage list makes it longer than this. */
    private const HEAD_BYTES = 65_536;

    /** Runs whose files are not opened again while they stay as they are, the oldest read dropped first. */
    private const MAX_KEPT = 4_096;

    /** @var array<string, array{stamp: string, run: WorkflowRunEntry}> by the path its files begin with */
    private static array $kept = [];

    private function __construct(private readonly string $recordDirectory)
    {
    }

    /** @param string $recordDirectory {@see WorkflowEngine::runRecordDirectory()} */
    public static function in(string $recordDirectory): self
    {
        return new self(rtrim($recordDirectory, '/'));
    }

    /** @return list<WorkflowRunEntry> the latest active first */
    public function runs(): array
    {
        $files = [];
        foreach (is_dir($this->recordDirectory) ? (scandir($this->recordDirectory) ?: []) : [] as $entry) {
            foreach (['.plan', '.json', WorkflowProgressJournal::SUFFIX] as $suffix) {
                $id = str_ends_with($entry, $suffix) ? substr($entry, 0, -\strlen($suffix)) : '';
                if (WorkflowRunId::isRun($id) && ($suffix === WorkflowProgressJournal::SUFFIX || WorkflowRunId::isValid($id))) {
                    $files[$id] = true;
                }
            }
        }

        $runs = array_map($this->run(...), array_map('strval', array_keys($files)));
        usort($runs, static fn (WorkflowRunEntry $a, WorkflowRunEntry $b): int => [$b->activeAt, $b->id] <=> [$a->activeAt, $a->id]);

        return $runs;
    }

    /** @return list<WorkflowRunEntry> the runs session $sessionId started, the latest active first */
    public function ofSession(string $sessionId): array
    {
        return array_values(array_filter($this->runs(), static fn (WorkflowRunEntry $run): bool => $run->session === $sessionId));
    }

    /** Run $id as its files stand now; {@see runs()} says which ids there are. */
    public function run(string $id): WorkflowRunEntry
    {
        $base = $this->recordDirectory . '/' . $id;
        [$stamp, $activeAt] = self::stamp($base);
        $kept = self::$kept[$base] ?? null;
        if ($stamp !== '' && $kept !== null && $kept['stamp'] === $stamp) {
            return $kept['run'];
        }
        $run = $this->read($id, $base, $activeAt);
        unset(self::$kept[$base]);
        // What could not be read may be readable next time, with the files as they are.
        if ($stamp !== '' && $run->sessionKnown) {
            self::$kept[$base] = ['stamp' => $stamp, 'run' => $run];
            if (\count(self::$kept) > self::MAX_KEPT) {
                self::$kept = \array_slice(self::$kept, -self::MAX_KEPT, null, true);
            }
        }

        return $run;
    }

    /**
     * What tells one state of a run's files from another, and when the latest
     * was written. Empty — keep nothing — while one is so young that another
     * write could leave it with the same time and size.
     *
     * @return array{string, int}
     */
    private static function stamp(string $base): array
    {
        $stamp = '';
        $activeAt = 0;
        $changedAt = 0;
        foreach (['.plan', '.json', WorkflowProgressJournal::SUFFIX] as $suffix) {
            clearstatcache(true, $base . $suffix);
            $stat = is_file($base . $suffix) ? @stat($base . $suffix) : false;
            $stamp .= $stat === false ? '-;' : $stat['ino'] . ':' . $stat['mtime'] . ':' . $stat['ctime'] . ':' . $stat['size'] . ';';
            $activeAt = max($activeAt, $stat === false ? 0 : $stat['mtime']);
            $changedAt = max($changedAt, $stat === false ? 0 : $stat['ctime']);
        }

        return [$changedAt >= time() - 1 ? '' : $stamp, $activeAt];
    }

    private function read(string $id, string $base, int $activeAt): WorkflowRunEntry
    {
        $journal = $base . WorkflowProgressJournal::SUFFIX;
        $head = self::head($journal);
        $known = $head !== null;
        $session = $head['session'] ?? null;
        if ($session === null && is_file($base . '.plan')) {
            // Claimed, and not started yet.
            $plan = json_decode((string) @file_get_contents($base . '.plan'), true);
            $known = $known && is_array($plan);
            $session = $plan['session'] ?? null;
        } elseif ($session === null && !is_file($journal)) {
            $record = WorkflowRecordFacts::of($base . '.json');
            $known = $record !== [];
            $session = $record['session'] ?? null;
        }
        $session = is_string($session) && $session !== '' ? $session : null;

        return new WorkflowRunEntry(
            id: $id,
            name: is_string($head['name'] ?? null) ? $head['name'] : '',
            session: $session,
            journal: $journal,
            activeAt: $activeAt,
            sessionKnown: $known || $session !== null,
            startedAt: is_numeric($head['t'] ?? null) ? (float) $head['t'] : 0.0,
            directory: is_string($head['dir'] ?? null) && $head['dir'] !== '' ? $head['dir'] : null,
            stages: is_array($head['stages'] ?? null) ? \count($head['stages']) : 0,
        );
    }

    /**
     * @return ?array<string, mixed> the journal's `run` line; [] when there is no journal, or it begins with another
     *     line, as one an older version rotated does; null when its first line cannot be read
     */
    private static function head(string $journal): ?array
    {
        if (!is_file($journal)) {
            return [];
        }
        $handle = @fopen($journal, 'rb');
        if ($handle === false) {
            return null;
        }
        $line = fgets($handle, self::HEAD_BYTES);
        fclose($handle);
        $event = is_string($line) ? json_decode($line, true) : null;

        if (!is_array($event)) {
            return null;
        }

        return ($event['e'] ?? null) === WorkflowProgressJournal::E_RUN ? $event : [];
    }
}
