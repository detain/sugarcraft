<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use SugarCraft\Code\Message;

/**
 * The parts of a transcript row that change while its body stays the same —
 * `uiOnly`, `userVisible`, `stepId`, `id` and `ref` — kept per position,
 * beside the list of stored bodies.
 *
 * WHY THEY ARE NOT PART OF THE BODY. A body is stored once and found again by
 * the hash of its bytes. With the flags inside, a compaction that hides
 * a hundred rows from the model, or a resume that hands every row its `id`,
 * stored each of those messages a second time in full: on real long sessions
 * that was more than half of all the message bytes in the database.
 *
 * HOW THEY ARE STORED. As runs of positions, one list per flag, because rows
 * that share a flag come in runs — a compacted stretch, the rows of one step,
 * the numbers an allocator hands out in order. A resumed 30,000-row history
 * whose every row has an id is one run, not 30,000 entries.
 *
 * A row this class cannot split and join back exactly (an embedder's own
 * object, or an array whose flags are not the types a {@see Message} writes)
 * is marked `raw`: its stored body is the whole row. Every row of an envelope
 * written before the flags were split out is raw too.
 *
 * MUTABLE, ON PURPOSE: it is one save's working record, extended and cut back
 * in place so that a save costs the rows that changed and not the history.
 */
final class RowFlags
{
    /** The row keys this class owns, in the order {@see apply()} writes them. */
    public const KEYS = ['uiOnly', 'id', 'ref', 'stepId', 'userVisible'];

    private int $count = 0;

    /** @var list<array{0: int, 1: int}> runs of rows shown to the user only: [first position, length] */
    private array $uiOnly = [];

    /** @var list<array{0: int, 1: int}> runs of rows hidden from the user */
    private array $hidden = [];

    /** @var list<array{0: int, 1: int}> runs of rows whose stored body is the whole row */
    private array $raw = [];

    /**
     * Runs of rows that each belong to a step. A step id is a turn's prefix
     * and a number that counts up (`s_ab12cd34_7`), so a run keeps the
     * prefix, the first row's number, and one digit per row saying how far
     * its number is past the row before. Spelled out, the ids of a long
     * history weighed several times what the list of its bodies does, in
     * every checkpoint. A number of -1 marks an id of some other form, which
     * the prefix then holds whole.
     *
     * @var list<array{0: int, 1: int, 2: string, 3: int, 4: string}> [first, length, prefix, number, digits]
     */
    private array $steps = [];

    /** The step number of the last row of the last run in {@see $steps}. */
    private int $stepNumber = -1;

    /** The step id of the row before, null when it had none. */
    private ?string $lastStep = null;

    /**
     * Runs of consecutive identities: row `first + n` has ref `ref + n` and
     * the id `prefix` followed by that ref.
     *
     * @var list<array{0: int, 1: int, 2: string, 3: int}> [first, length, prefix, ref]
     */
    private array $identities = [];

    /** @var list<array{0: int, 1: string}> ids that do not end in their row's ref: [position, id] */
    private array $ids = [];

    /** @var list<array{0: int, 1: int}> refs of rows whose id does not end in it: [position, ref] */
    private array $refs = [];

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    /**
     * The flags of $count rows whose stored bodies are the whole rows.
     */
    public static function rawRows(int $count): self
    {
        $flags = new self();
        $flags->count = max(0, $count);
        if ($count > 0) {
            $flags->raw = [[0, $count]];
        }

        return $flags;
    }

    /**
     * What {@see encoded()} wrote for $count rows, or null when it is not
     * that shape — in which case nothing can be said about the rows.
     *
     * @param array<array-key, mixed> $encoded
     */
    public static function fromEncoded(array $encoded, int $count): ?self
    {
        $flags = new self();
        $flags->count = $count;
        $runs = [
            'uiOnly' => ['int'],
            'hidden' => ['int'],
            'raw' => ['int'],
            'steps' => ['int', 'string', 'int', 'string'],
            'identities' => ['int', 'string', 'int'],
            'ids' => ['string'],
            'refs' => ['int'],
        ];
        foreach ($encoded as $name => $list) {
            if (!isset($runs[$name]) || !\is_array($list) || !array_is_list($list)) {
                return null;
            }
            foreach ($list as $run) {
                if (!\is_array($run) || !\is_int($run[0] ?? null) || \count($run) !== 1 + \count($runs[$name])) {
                    return null;
                }
                foreach ($runs[$name] as $i => $type) {
                    if (get_debug_type($run[$i + 1] ?? null) !== $type) {
                        return null;
                    }
                }
                $length = $name === 'ids' || $name === 'refs' ? 1 : $run[1];
                if ($run[0] < 0 || $length < 1 || $length > $count - $run[0]) {
                    return null;
                }
                if ($name === 'steps' && (\strlen($run[4]) !== $length || !ctype_digit($run[4]))) {
                    return null;
                }
            }
            $flags->{$name} = $list;
        }
        $flags->recallLastStep();

        return $flags;
    }

    /**
     * The value to store as the body of $row: the row without its flags, or
     * $row itself when it cannot be split.
     */
    public static function bodyOf(mixed $row): mixed
    {
        if ($row instanceof Message) {
            $row = $row->jsonSerialize();
        } elseif (!\is_array($row) || !self::splits($row)) {
            return $row;
        }
        foreach (self::KEYS as $key) {
            unset($row[$key]);
        }

        return $row;
    }

    /** Record the flags of $row at the next position. */
    public function append(mixed $row): void
    {
        $at = $this->count++;
        if ($row instanceof Message) {
            // One statement each: an array of the five, built and taken apart
            // per row, was a third of the cost of a long history's first save.
            $uiOnly = $row->uiOnly;
            $hidden = !$row->userVisible;
            $step = $row->stepId;
            $id = $row->id;
            $ref = $row->ref;
        } elseif (\is_array($row) && self::splits($row)) {
            $uiOnly = isset($row['uiOnly']);
            $hidden = isset($row['userVisible']);
            $step = $row['stepId'] ?? null;
            $id = $row['id'] ?? null;
            $ref = $row['ref'] ?? null;
        } else {
            self::extend($this->raw, $at);
            $this->lastStep = null;

            return;
        }

        if ($uiOnly) {
            self::extend($this->uiOnly, $at);
        }
        if ($hidden) {
            self::extend($this->hidden, $at);
        }
        if ($step !== null) {
            $this->appendStep($at, $step);
        }
        $this->lastStep = $step;
        if ($id !== null && $ref !== null && $ref >= 0) {
            $last = \count($this->identities) - 1;
            if ($last >= 0
                && $this->identities[$last][0] + $this->identities[$last][1] === $at
                && $this->identities[$last][3] + $this->identities[$last][1] === $ref
                && $this->identities[$last][2] . $ref === $id) {
                $this->identities[$last][1]++;

                return;
            }
            if (str_ends_with($id, (string) $ref)) {
                $this->identities[] = [$at, 1, substr($id, 0, -\strlen((string) $ref)), $ref];

                return;
            }
        }
        if ($id !== null) {
            $this->ids[] = [$at, $id];
        }
        if ($ref !== null) {
            $this->refs[] = [$at, $ref];
        }
    }

    /** Forget every row from position $count on. */
    public function truncate(int $count): void
    {
        if ($count >= $this->count) {
            return;
        }
        $this->count = max(0, $count);
        foreach ([&$this->uiOnly, &$this->hidden, &$this->raw, &$this->steps, &$this->identities] as &$runs) {
            for ($last = \count($runs) - 1; $last >= 0 && $runs[$last][0] >= $count; $last--) {
                array_pop($runs);
            }
            if ($last >= 0 && $runs[$last][0] + $runs[$last][1] > $count) {
                $runs[$last][1] = $count - $runs[$last][0];
            }
        }
        unset($runs);
        foreach ([&$this->ids, &$this->refs] as &$singles) {
            for ($last = \count($singles) - 1; $last >= 0 && $singles[$last][0] >= $count; $last--) {
                array_pop($singles);
            }
        }
        unset($singles);
        $last = array_key_last($this->steps);
        if ($last !== null) {
            $this->steps[$last][4] = substr($this->steps[$last][4], 0, $this->steps[$last][1]);
        }
        $this->recallLastStep();
    }

    /**
     * The flags as they are stored, or null when every stored body is
     * already the whole row, so there is nothing to put back.
     *
     * @return array<string, list<array<int, int|string>>>|null
     */
    public function encoded(): ?array
    {
        $flags = array_filter([
            'uiOnly' => $this->uiOnly,
            'hidden' => $this->hidden,
            'steps' => $this->steps,
            'identities' => $this->identities,
            'ids' => $this->ids,
            'refs' => $this->refs,
        ]);
        if ($flags === []) {
            return null;
        }

        return $this->raw === [] ? $flags : $flags + ['raw' => $this->raw];
    }

    /**
     * $bodies with their flags put back. A flag key inside a body that is not
     * raw is dropped first: such a body was stored whole by an older version
     * and is reused for a row whose flags have changed since.
     *
     * @param list<mixed> $bodies
     *
     * @return list<mixed>
     */
    public function apply(array $bodies): array
    {
        $raw = self::positions($this->raw);
        foreach ($bodies as $i => $body) {
            if (\is_array($body) && !isset($raw[$i])) {
                unset($bodies[$i]['uiOnly'], $bodies[$i]['id'], $bodies[$i]['ref'], $bodies[$i]['stepId'], $bodies[$i]['userVisible']);
            }
        }
        $put = static function (int $i, string $key, mixed $value) use (&$bodies, $raw): void {
            if (\is_array($bodies[$i] ?? null) && !isset($raw[$i])) {
                $bodies[$i][$key] = $value;
            }
        };
        foreach (self::positions($this->uiOnly) as $i => $_) {
            $put($i, 'uiOnly', true);
        }
        foreach ($this->identities as [$first, $length, $prefix, $ref]) {
            for ($n = 0; $n < $length; $n++) {
                $put($first + $n, 'id', $prefix . ($ref + $n));
                $put($first + $n, 'ref', $ref + $n);
            }
        }
        foreach ($this->ids as [$i, $id]) {
            $put($i, 'id', $id);
        }
        foreach ($this->refs as [$i, $ref]) {
            $put($i, 'ref', $ref);
        }
        foreach ($this->steps as [$first, $length, $prefix, $number, $digits]) {
            for ($n = 0; $n < $length; $n++) {
                $number += (int) $digits[$n];
                $put($first + $n, 'stepId', $number < 0 ? $prefix : $prefix . $number);
            }
        }
        foreach (self::positions($this->hidden) as $i => $_) {
            $put($i, 'userVisible', false);
        }

        return $bodies;
    }

    /** Record that row $at belongs to $step, in the open run when it continues it. */
    private function appendStep(int $at, string $step): void
    {
        $last = array_key_last($this->steps);
        if ($last !== null && $this->lastStep !== null) {
            if ($step === $this->lastStep) {
                $this->steps[$last][1]++;
                $this->steps[$last][4] .= '0';

                return;
            }
            if ($this->stepNumber >= 0 && $step === $this->steps[$last][2] . ($this->stepNumber + 1)) {
                $this->steps[$last][1]++;
                $this->steps[$last][4] .= '1';
                $this->stepNumber++;

                return;
            }
            [$prefix, $number] = self::splitStep($step);
            $ahead = $number - $this->stepNumber;
            if ($this->stepNumber >= 0 && $ahead > 0 && $ahead < 10 && $this->steps[$last][2] === $prefix) {
                $this->steps[$last][1]++;
                $this->steps[$last][4] .= $ahead;
                $this->stepNumber = $number;

                return;
            }
        }
        [$prefix, $this->stepNumber] = self::splitStep($step);
        $this->steps[] = [$at, 1, $prefix, $this->stepNumber, '0'];
    }

    /**
     * $step as its prefix and its number, or whole with the number -1 when
     * joining the two would not give back the same bytes.
     *
     * @return array{0: string, 1: int}
     */
    private static function splitStep(string $step): array
    {
        $prefix = rtrim($step, '0123456789');
        $number = (int) substr($step, \strlen($prefix));

        return $prefix . $number === $step ? [$prefix, $number] : [$step, -1];
    }

    /** Work out {@see $stepNumber} and {@see $lastStep} from the runs. */
    private function recallLastStep(): void
    {
        $run = $this->steps === [] ? null : $this->steps[array_key_last($this->steps)];
        $this->lastStep = null;
        $this->stepNumber = -1;
        if ($run === null) {
            return;
        }
        $this->stepNumber = $run[3] + (int) array_sum(str_split($run[4]));
        if ($run[0] + $run[1] === $this->count) {
            $this->lastStep = $this->stepNumber < 0 ? $run[2] : $run[2] . $this->stepNumber;
        }
    }

    /** Whether the stored body of row $i is the whole row. */
    public function isRaw(int $i): bool
    {
        foreach ($this->raw as [$first, $length]) {
            if ($i >= $first && $i < $first + $length) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every flag $row carries has the one form {@see append()}
     * records and {@see apply()} writes back.
     *
     * @param array<array-key, mixed> $row
     */
    public static function splits(array $row): bool
    {
        return (!\array_key_exists('uiOnly', $row) || $row['uiOnly'] === true)
            && (!\array_key_exists('userVisible', $row) || $row['userVisible'] === false)
            && (!\array_key_exists('stepId', $row) || \is_string($row['stepId']))
            && (!\array_key_exists('id', $row) || \is_string($row['id']))
            && (!\array_key_exists('ref', $row) || \is_int($row['ref']));
    }

    /**
     * @param list<array{0: int, 1: int}> $runs
     */
    private static function extend(array &$runs, int $at): void
    {
        $last = array_key_last($runs);
        if ($last !== null && $runs[$last][0] + $runs[$last][1] === $at) {
            $runs[$last][1]++;
        } else {
            $runs[] = [$at, 1];
        }
    }

    /**
     * @param list<array{0: int, 1: int}> $runs
     *
     * @return array<int, true>
     */
    private static function positions(array $runs): array
    {
        $positions = [];
        foreach ($runs as [$first, $length]) {
            for ($i = $first; $i < $first + $length; $i++) {
                $positions[$i] = true;
            }
        }

        return $positions;
    }
}
