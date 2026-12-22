<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\Queue;

/**
 * One row of a plan queue: the identity, the status cell split into its
 * state and preserved note, the scheduling inputs (prereqs, locks, est_min,
 * priority) and whatever extra columns the board carries. Extras ride
 * through untouched — a wave's {{item.<column>}} pointers read them, and a
 * compare-and-swap write never rewrites them.
 */
final class PlanQueueRow
{
    /**
     * @param list<string> $prereqs
     * @param list<string> $locks
     * @param array<string, string> $extra
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly string $note = '',
        public readonly ?int $estMin = null,
        public readonly ?int $priority = null,
        public readonly array $prereqs = [],
        public readonly array $locks = [],
        public readonly ?string $target = null,
        public readonly array $extra = [],
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        $id = trim((string) ($row['id'] ?? $row['step_id'] ?? ''));
        [$status, $note] = self::splitStatus((string) ($row['status'] ?? 'pending'));

        return new self(
            id: $id,
            status: $status,
            note: $note,
            estMin: is_numeric($row['est_min'] ?? null) ? (int) $row['est_min'] : null,
            priority: is_numeric($row['priority'] ?? null) ? (int) $row['priority'] : null,
            prereqs: self::stringList($row['prereqs'] ?? []),
            locks: self::stringList($row['locks'] ?? $row['lock'] ?? []),
            target: isset($row['target']) && $row['target'] !== '' ? (string) $row['target'] : (isset($row['pkg']) && $row['pkg'] !== '' ? (string) $row['pkg'] : null),
            extra: self::extraColumns($row),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'est_min' => $this->estMin,
            'prereqs' => $this->prereqs,
            'locks' => $this->locks,
            'status' => $this->status,
            'note' => $this->note,
        ]
            + ($this->priority !== null ? ['priority' => $this->priority] : [])
            + ($this->target !== null ? ['target' => $this->target] : [])
            + $this->extra;
    }

    /** Whether the row is running under $runId's claim. */
    public function isHeldBy(string $runId): bool
    {
        return $this->status === PlanQueue::RUNNING && $this->note === 'run ' . $runId;
    }

    /** The claim id a running row carries; null when it is not running or names nobody. */
    public function holder(): ?string
    {
        return $this->status === PlanQueue::RUNNING && str_starts_with($this->note, 'run ') ? substr($this->note, 4) : null;
    }

    /** The status cell as the board writes it: the state word and its note. */
    public static function joinStatus(string $status, string $note): string
    {
        return $note === '' ? $status : $status . ' ' . $note;
    }

    /**
     * @return array{0:string,1:string}
     */
    public static function splitStatus(string $cell): array
    {
        $cell = trim($cell);
        if ($cell === '') {
            return ['pending', ''];
        }
        $space = strpos($cell, ' ');
        if ($space === false) {
            return [$cell, ''];
        }

        return [substr($cell, 0, $space), trim(substr($cell, $space + 1))];
    }

    /**
     * @param mixed $value
     *
     * @return list<string>
     */
    public static function stringList(mixed $value): array
    {
        if (is_string($value)) {
            $parts = explode(';', $value);
        } elseif (is_array($value)) {
            $parts = array_values($value);
        } else {
            return [];
        }

        $kept = [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            // A dash is how boards spell "none": '-' and the em dash alike.
            if ($part === '' || $part === '-' || $part === '—') {
                continue;
            }
            $kept[] = $part;
        }

        return $kept;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, string>
     */
    private static function extraColumns(array $row): array
    {
        $known = ['id', 'step_id', 'est_min', 'prereqs', 'locks', 'lock', 'status', 'priority', 'target', 'pkg'];
        $extra = [];
        foreach ($row as $key => $value) {
            if (in_array((string) $key, $known, true) || !is_scalar($value)) {
                continue;
            }
            $extra[(string) $key] = (string) $value;
        }

        return $extra;
    }
}
