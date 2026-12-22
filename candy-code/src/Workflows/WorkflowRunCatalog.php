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
 * alone, since its record may be named for the workflow and goes when the run is
 * over; one from before runs had journals is not listed. What a run is doing
 * is not read here; {@see WorkflowStepFeed::at()} on
 * {@see WorkflowRunEntry::$journal} says it.
 */
final class WorkflowRunCatalog
{
    /** The first line of a journal is its `run` line; no stage list makes it longer than this. */
    private const HEAD_BYTES = 65_536;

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
            activeAt: max(0, ...array_map(
                static fn (string $file): int => is_file($file) ? (int) @filemtime($file) : 0,
                [$base . '.plan', $base . '.json', $journal],
            )),
            sessionKnown: $known || $session !== null,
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
