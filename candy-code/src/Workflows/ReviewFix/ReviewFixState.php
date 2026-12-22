<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\ReviewFix;

use SugarCraft\Core\Concerns\Mutable;

/**
 * A review-fix loop's settled rounds, as the run record keeps them: a
 * resume continues at the round after {@see $rounds} with the history the
 * next fixer reads, instead of re-reviewing and re-fixing from round 1.
 *
 * A round is "settled" once its fix has run; a clean or final round ends the
 * loop, and the loop's result (not this state) is what is recorded then.
 *
 * WHAT SURVIVES A KILL, by where it lands:
 *
 * - Inside a round (its reviews, its judge or its fix): every round before it.
 *   The round runs again from its reviews, on the tree the interrupted fix may
 *   already have changed.
 * - After a round's fix, before the round is on the record: the same.
 * - After the record is written, which is before the next review starts: the
 *   round.
 * - After the loop ended with a verdict, before its stage or item is on the
 *   record: the settled rounds, so its last review runs again.
 *
 * A loop that FAILED (a reviewer, the judge, the fixer, a budget or a cancel
 * stopped it) keeps its settled rounds the same way: nothing about them is in
 * doubt. One that reached a verdict does not; running it again is a new loop.
 */
final class ReviewFixState
{
    use Mutable;

    /**
     * @param list<array<string, mixed>> $history one entry per settled round
     * @param ?array{key: string, output: string, schema: bool} $fixRecord the latest fixer's result row
     * @param list<string> $fingerprints the last round's blocking-finding fingerprints, sorted
     */
    public function __construct(
        public readonly int $rounds = 0,
        public readonly array $history = [],
        public readonly string $lastFix = '',
        public readonly ?array $fixRecord = null,
        public readonly int $tokens = 0,
        public readonly array $fingerprints = [],
        public readonly int $stallRun = 0,
    ) {
    }

    /** The state after one more settled round. */
    public function withSettledRound(array $entry, string $lastFix, ?array $fixRecord, int $tokens, array $fingerprints, int $stallRun): self
    {
        return $this->mutate([
            'rounds' => $this->rounds + 1,
            'history' => [...$this->history, $entry],
            'lastFix' => $lastFix,
            'fixRecord' => $fixRecord,
            'tokens' => $tokens,
            'fingerprints' => $fingerprints,
            'stallRun' => $stallRun,
        ]);
    }

    /**
     * `{{history}}`: one compact row per settled round — counts, the blocking
     * ids and how the fix went. Whole findings are left out on purpose: the
     * prompt grows by rounds, not by findings.
     *
     * @return list<array{round: int, counts: mixed, findingIds: list<string>, fixStatus: mixed}>
     */
    public function promptHistory(): array
    {
        return array_map(static fn (array $entry): array => [
            'round' => (int) ($entry['round'] ?? 0),
            'counts' => $entry['counts'] ?? [],
            'findingIds' => array_map(
                static fn (mixed $f): string => is_array($f) ? ReviewVerdict::fingerprint($f) : '',
                is_array($entry['findings'] ?? null) ? $entry['findings'] : [],
            ),
            'fixStatus' => is_array($entry['fix'] ?? null) ? ($entry['fix']['status'] ?? null) : null,
        ], $this->history);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'rounds' => $this->rounds,
            'history' => $this->history,
            'lastFix' => $this->lastFix,
            'fixRecord' => $this->fixRecord,
            'tokens' => $this->tokens,
            'fingerprints' => $this->fingerprints,
            'stallRun' => $this->stallRun,
        ];
    }

    /** A recorded state, or null when $data is not one (an old or foreign record starts at round 1). */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data)
            || !is_int($data['rounds'] ?? null) || $data['rounds'] < 1
            || !is_array($data['history'] ?? null) || !array_is_list($data['history']) || count($data['history']) !== $data['rounds']
            || !is_string($data['lastFix'] ?? null)
            || !is_int($data['tokens'] ?? null)
            || !is_array($data['fingerprints'] ?? null)
            || !is_int($data['stallRun'] ?? null)
        ) {
            return null;
        }
        $record = $data['fixRecord'] ?? null;
        if ($record !== null && (!is_array($record) || !is_string($record['key'] ?? null) || !is_string($record['output'] ?? null) || !is_bool($record['schema'] ?? null))) {
            return null;
        }

        return new self(
            rounds: $data['rounds'],
            history: $data['history'],
            lastFix: $data['lastFix'],
            fixRecord: $record,
            tokens: $data['tokens'],
            fingerprints: array_values(array_map('strval', $data['fingerprints'])),
            stallRun: $data['stallRun'],
        );
    }
}
