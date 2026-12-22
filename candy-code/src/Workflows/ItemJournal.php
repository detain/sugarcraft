<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * What the items of a stage in flight have done since the run record was last
 * written: one line per change, appended to `<run>.items.jsonl` beside it.
 *
 * WHY BESIDE THE RECORD. The record holds the whole run, so rewriting it for
 * each settled item cost as much as everything before that item: a thousand
 * cheap items wrote gigabytes. A line costs what the item itself produced. The
 * record is written again once the journal has outgrown it, so all writes
 * together stay a small multiple of what the run produced.
 *
 * ONE LINE says which item, its row without its steps, and only the steps that
 * are new since the item's last line (all of them, marked `whole`, when an
 * earlier one went away). `dispatched`, `tokens` and `cost` are the run's agent
 * count and spend at that moment. They also stand alone, for what an agent
 * inside a `uses:` stage used ({@see spent()}). `claim` marks an item inside
 * such a stage: of a queue map its ledger is the `progress` of the wave the
 * record keeps under that claim id ({@see Queue\QueueWave}), of any other one
 * ({@see INCLUDED}) the `mapProgress` of the innermost `included` run.
 *
 * WHAT SURVIVES A KILL. A line is written with one call, before the caller goes
 * on, so an outcome is here before the plan board or the next item can depend
 * on it. A line cut short is ignored, and it is the last one: the run that
 * wrote it is dead. The journal continues ONE write of the record, named in
 * both (`base` here, `itemJournal` there). Killed between writing the record and
 * dropping the journal it replaces, the two names differ, and what the journal
 * says is already in the record. A crash of the machine takes the lines the disk
 * did not have yet: {@see sync()} waits for it, and {@see LedgerWriter} says when.
 *
 * NOT ALONE. A version that names every record of a saved workflow for the
 * workflow can run beside this one; two runs then share the record and this
 * file, and each write or end of one takes both from the other. A line in a file that is gone, or that continues a record
 * that is no longer there, saves nothing: {@see append()} then asks for the
 * record, and the latest of the runs to get further is the one on the disk.
 */
final class ItemJournal
{
    public const SUFFIX = '.items.jsonl';

    /** The `claim` of an item of the map or parallel stage in flight inside a `uses:` stage, which no claim id can be. */
    public const INCLUDED = 'included';

    /** The record is written again when the journal is larger than it and than this. */
    public const MIN_BYTES = 262_144;

    private ?string $base = null;

    /** @var ?resource */
    private $handle = null;

    private int $bytes = 0;

    private int $limit = self::MIN_BYTES;

    /** @var ?array<string, int> which file the record was when {@see rebase()} was told of it */
    private ?array $record = null;

    /** @var array<array-key, array<int, array<string, mixed>>> by claim id, '' for none: what a reader of the record and this file knows of each item */
    private array $known = [];

    private readonly string $path;

    /** @var \Closure(resource): bool */
    private readonly \Closure $waitForDisk;

    /** Whether the disk knows the file by its name. */
    private bool $placed = false;

    /** @param ?\Closure(resource): bool $waitForDisk returns once the disk has what was written to a file; null for the system's own */
    public function __construct(private readonly string $recordFile, ?\Closure $waitForDisk = null)
    {
        $this->path = self::pathFor($recordFile);
        $this->waitForDisk = $waitForDisk ?? static fn ($file): bool => @fdatasync($file);
    }

    public static function pathFor(string $recordFile): string
    {
        return (str_ends_with($recordFile, '.json') ? substr($recordFile, 0, -5) : $recordFile) . self::SUFFIX;
    }

    /** A name for the next write of the record, for its `itemJournal`. */
    public static function newBase(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * The record was written as $base, holding $items: start over from there.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<array-key, array<int, array<string, mixed>>> $claimed the items of its included queue maps, by claim id
     */
    public function rebase(string $base, array $items, array $claimed = []): void
    {
        $this->drop();
        $this->base = $base;
        $this->known = ['' => $items] + $claimed;
        $this->record = $this->identity();
        $this->limit = max(self::MIN_BYTES, $this->record['size'] ?? 0);
    }

    /** Remove the file, for a record that says it all; nothing is written until the next {@see rebase()}. */
    public function drop(): void
    {
        $this->detach();
        @unlink($this->path);
    }

    /**
     * Write no more until the next {@see rebase()}, and leave the file: with
     * the record it continues, it is all there is of a killed run until the
     * resumed one has written its own.
     */
    public function detach(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
        $this->base = null;
        $this->known = [];
        $this->bytes = 0;
    }

    /**
     * Put down item $index as it now stands. False asks the caller to write the
     * record instead: there is none to continue, another run replaced or removed
     * it, the journal has outgrown it, or the line could not be written.
     *
     * @param array<string, mixed> $row its ledger row ({@see MapItemLedger})
     * @param array{dispatched: int, tokens: int, cost: float} $spent the whole run's, so far
     * @param string $claim the claim id of the included queue map it is an item of, {@see INCLUDED} for another
     *        included map, '' for the record's own
     */
    public function append(int $index, array $row, array $spent, string $claim = ''): bool
    {
        $line = self::change($this->known[$claim][$index] ?? null, $row) + ['i' => $index] + ($claim === '' ? [] : ['claim' => $claim]);
        if (!$this->write($line + $spent)) {
            return false;
        }
        $this->known[$claim][$index] = $row;

        return true;
    }

    /**
     * Put down what the run has used; false as for {@see append()}.
     *
     * @param array{dispatched: int, tokens: int, cost: float} $spent the whole run's, so far
     */
    public function spent(array $spent): bool
    {
        return $this->write($spent);
    }

    /**
     * Wait until the disk has every line written so far. Best effort: a file
     * system that cannot say so keeps the lines as safe as it can.
     */
    public function sync(): void
    {
        if ($this->handle === null) {
            return;
        }
        ($this->waitForDisk)($this->handle);
        if ($this->placed) {
            return;
        }
        // The first time: a new file is only found again once its directory is there too.
        $this->placed = true;
        $directory = @fopen(\dirname($this->path), 'r');
        if ($directory !== false) {
            @fsync($directory);
            fclose($directory);
        }
    }

    /** @param array<string, mixed> $change */
    private function write(array $change): bool
    {
        if ($this->base === null || $this->bytes >= $this->limit || !$this->continuesTheRecord()) {
            return false;
        }
        $line = $this->encode($change);
        if ($line === null || !$this->open()) {
            return false;
        }
        if (@fwrite($this->handle, $line) !== \strlen($line) || !fflush($this->handle)) {
            // Half a line would swallow the next one.
            $this->detach();

            return false;
        }
        $this->bytes += \strlen($line);

        return true;
    }

    /**
     * $record with what its journal adds; as it is when there is none, or the
     * journal continues another write of it.
     *
     * @param array<string, mixed> $record the decoded record
     * @return array<string, mixed>
     */
    public static function fold(string $recordFile, array $record): array
    {
        $path = self::pathFor($recordFile);
        if (!\is_string($record['itemJournal'] ?? null) || is_link($path) || !is_file($path)) {
            return $record;
        }
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return $record;
        }
        try {
            if ((self::decode(fgets($handle))['base'] ?? null) !== $record['itemJournal']) {
                return $record;
            }
            $ledgers = ['' => \is_array($record['mapProgress']['items'] ?? null) ? $record['mapProgress']['items'] : []] + self::claimedItems($record);
            while (($line = fgets($handle)) !== false) {
                $change = self::decode($line);
                if (\is_int($change['i'] ?? null) && \is_array($change['row'] ?? null) && \is_array($change['steps'] ?? null)) {
                    $claim = \is_string($change['claim'] ?? null) ? $change['claim'] : '';
                    $before = ($change['whole'] ?? false) === true ? [] : ($ledgers[$claim][$change['i']]['steps'] ?? []);
                    $ledgers[$claim][$change['i']] = $change['row'] + ['steps' => array_replace(\is_array($before) ? $before : [], $change['steps'])];
                }
                if (\is_int($change['dispatched'] ?? null)) {
                    $record['agentsDispatched'] = $change['dispatched'];
                }
                foreach (['tokens' => 'totalTokens', 'cost' => 'totalCost'] as $spent => $total) {
                    if (\is_int($change[$spent] ?? null) || \is_float($change[$spent] ?? null)) {
                        $record[$total] = max(is_numeric($record[$total] ?? null) ? $record[$total] : 0, $change[$spent]);
                    }
                }
            }
            foreach ($ledgers as $claim => $items) {
                if ($items === []) {
                    continue;
                }
                if ($claim === '') {
                    $record['mapProgress']['items'] = $items;
                } elseif ($claim === self::INCLUDED) {
                    $record = self::withIncludedItems($record, $items);
                } elseif (\is_array($record['dynamicWaves'][$claim]['progress'] ?? null)) {
                    $record['dynamicWaves'][$claim]['progress']['items'] = $items;
                }
            }
        } finally {
            fclose($handle);
        }

        return $record;
    }

    /**
     * The items $record keeps of the maps inside its `uses:` stage, by claim.
     *
     * @param array<string, mixed> $record
     * @return array<array-key, array<int, array<string, mixed>>>
     */
    public static function claimedItems(array $record): array
    {
        $waves = \is_array($record['dynamicWaves'] ?? null) ? $record['dynamicWaves'] : [];
        $claimed = array_filter(array_map(static fn (mixed $wave): mixed => \is_array($wave) ? ($wave['progress']['items'] ?? null) : null, $waves), \is_array(...));
        while (\is_array($record['included']['record'] ?? null)) {
            $record = $record['included']['record'];
            if (!isset($record['included']) && \is_array($record['mapProgress']['items'] ?? null)) {
                $claimed[self::INCLUDED] = $record['mapProgress']['items'];
            }
        }

        return $claimed;
    }

    /**
     * $record with $items as those of the map in flight in its innermost
     * included run; as it is when there is none.
     *
     * @param array<string, mixed> $record
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function withIncludedItems(array $record, array $items): array
    {
        if (\is_array($record['included']['record'] ?? null)) {
            $record['included']['record'] = isset($record['included']['record']['included'])
                ? self::withIncludedItems($record['included']['record'], $items)
                : self::withItsItems($record['included']['record'], $items);
        }

        return $record;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function withItsItems(array $record, array $items): array
    {
        if (\is_array($record['mapProgress'] ?? null)) {
            $record['mapProgress']['items'] = $items;
        }

        return $record;
    }

    /**
     * What a line says of $row to a reader who knows $before.
     *
     * @param ?array<string, mixed> $before
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function change(?array $before, array $row): array
    {
        $steps = (array) ($row['steps'] ?? []);
        $had = (array) ($before['steps'] ?? []);
        unset($row['steps']);
        // Compared by position too: the order of the steps is part of what a
        // resume reads.
        $whole = $before === null || \array_slice(array_keys($steps), 0, \count($had)) !== array_keys($had);
        $new = $whole ? $steps : array_filter(
            $steps,
            static fn (mixed $step, int|string $name): bool => !\array_key_exists($name, $had) || $had[$name] !== $step,
            ARRAY_FILTER_USE_BOTH,
        );

        return ['row' => $row, 'steps' => $new] + ($whole ? ['whole' => true] : []);
    }

    private function continuesTheRecord(): bool
    {
        return $this->record !== null
            && $this->record === $this->identity()
            && ($this->handle === null || (fstat($this->handle)['nlink'] ?? 1) > 0);
    }

    /** @return ?array<string, int> null when there is no record */
    private function identity(): ?array
    {
        clearstatcache(true, $this->recordFile);
        $stat = @stat($this->recordFile);

        return $stat === false ? null : array_intersect_key($stat, ['ino' => 1, 'size' => 1, 'mtime' => 1, 'ctime' => 1]);
    }

    private function open(): bool
    {
        if ($this->handle !== null) {
            return true;
        }
        // Made new under a private mask: it holds what the record holds.
        @unlink($this->path);
        $previous = umask(0o077);
        try {
            $handle = @fopen($this->path, 'x');
        } finally {
            umask($previous);
        }
        if ($handle === false) {
            return false;
        }
        $header = (string) $this->encode(['base' => $this->base]);
        if (@fwrite($handle, $header) !== \strlen($header)) {
            fclose($handle);

            return false;
        }
        $this->handle = $handle;
        $this->placed = false;
        $this->bytes = \strlen($header);

        return true;
    }

    /** @param array<string, mixed> $line */
    private function encode(array $line): ?string
    {
        $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? null : $json . "\n";
    }

    /** @return ?array<string, mixed> */
    private static function decode(string|false $line): ?array
    {
        $data = $line === false ? null : json_decode($line, true);

        return \is_array($data) ? $data : null;
    }
}
