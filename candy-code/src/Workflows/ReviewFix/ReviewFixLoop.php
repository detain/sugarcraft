<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\ReviewFix;

use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Workflows\WorkflowTask;

/**
 * Runs the rounds of a `type: review-fix` loop: reviewers in parallel, the
 * judge if one is declared, the engine's own verdict, and the fixer when the
 * round is not clean. The loop exits BETWEEN review and fix, so a clean round
 * never runs the fixer and the last fix is always reviewed: `max` counts
 * reviews (max 6 is at most 6 reviews and 5 fixes).
 *
 * It holds no engine state. The engine hands it narrow closures for the
 * dispatches, the round record and the narration, so the same loop runs as a
 * top-level stage and inside a map item's chain.
 */
final class ReviewFixLoop
{
    /** The tokens the loop sets on its own copy of the context; they never leak out of it. */
    public const TOKENS = ['round', 'findings', 'reviews', 'history', 'lastFix'];

    /**
     * @param \Closure(array<int, WorkflowTask>, array<array-key, mixed>): list<array{0: string, 1: ?AgentResult}> $reviewWave
     *        the reviewers, keyed by their place in the declaration, run as one concurrent wave; each pair is
     *        the reviewer's name and its result
     * @param \Closure(WorkflowTask, array<array-key, mixed>, string): array{0: AgentResult, 1: array<array-key, mixed>, 2: ?array{key: string, output: string, schema: bool}} $dispatch
     *        one task (judge or fixer) under a fallback result name: its result, the context with its result row added, and that row
     * @param \Closure(array<array-key, mixed>, array{key: string, output: string, schema: bool}): array<array-key, mixed> $restoreFix
     *        a context with a recorded fixer row put back, so a resumed loop still reads `{{<fixer>.<pointer>}}`
     * @param ?\Closure(ReviewFixState): void $onRound called once per settled round, for the run record
     * @param ?\Closure(string): void $announce one narration line per round
     * @param ?\Closure(): ?string $shouldStop why the loop must stop before its next dispatch, or null
     */
    public function __construct(
        private readonly \Closure $reviewWave,
        private readonly \Closure $dispatch,
        private readonly \Closure $restoreFix,
        private readonly ?\Closure $onRound = null,
        private readonly ?\Closure $announce = null,
        private readonly ?\Closure $shouldStop = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $context the caller's context; never changed
     * @return array{completed: bool, verdict: string, document: array<string, mixed>, error: ?string}
     */
    public function run(string $label, ReviewFixSpec $spec, array $context, ?ReviewFixState $state = null): array
    {
        $state ??= new ReviewFixState();
        if ($state->fixRecord !== null) {
            $context = ($this->restoreFix)($context, $state->fixRecord);
        }

        while (true) {
            $round = $state->rounds + 1;
            $stop = $this->shouldStop !== null ? ($this->shouldStop)() : null;
            if ($stop !== null) {
                return self::ended(false, 'failed', $state, [], [], "review-fix '{$label}' stopped before round {$round}: {$stop}");
            }

            $roundContext = $context;
            $roundContext['round'] = $round;
            $roundContext['history'] = self::json($state->promptHistory());
            $roundContext['lastFix'] = $state->lastFix;
            $roundTokens = 0;

            [$verdicts, $refusal, $spent] = $this->review($label, $round, $spec->reviewers, $roundContext);
            $roundTokens += $spent;
            if ($refusal !== null) {
                return self::ended(false, 'failed', $state, [], [], "review-fix '{$label}' round {$round}: {$refusal}");
            }
            $ruling = ReviewVerdict::merge($verdicts);

            if ($spec->judge !== null) {
                $roundContext['reviews'] = self::json(array_map(static fn (ReviewVerdict $v): array => $v->toArray(), $verdicts));
                [$judged] = ($this->dispatch)($spec->judge, $roundContext, "{$label}_judge");
                $roundTokens += $judged->tokensUsed;
                $verdict = self::verdictOf($judged, 'the judge');
                if (is_string($verdict)) {
                    return self::ended(false, 'failed', $state, [], [], "review-fix '{$label}' round {$round}: {$verdict}");
                }
                // The judge's verdict rules the round: it may drop a reviewer's
                // finding or raise one nobody else saw.
                $ruling = $verdict;
            }

            $blocking = $ruling->blocking($spec->blocking);
            $deferred = $ruling->deferred($spec->blocking);
            $fingerprints = array_values(array_unique(array_map(ReviewVerdict::fingerprint(...), $blocking)));
            sort($fingerprints);
            $stallRun = $blocking !== [] && $fingerprints === $state->fingerprints ? $state->stallRun + 1 : 1;
            $tokens = $state->tokens + $roundTokens;
            $entry = ['round' => $round, 'counts' => $ruling->counts(), 'findings' => $blocking, 'tokens' => $roundTokens];
            $counts = self::countsLine($ruling->counts());

            if ($blocking === []) {
                $this->say("{$label} review round {$round}: {$counts} → clean");

                return self::ended(true, 'clean', $state->withSettledRound($entry, $state->lastFix, $state->fixRecord, $tokens, [], 0), [], $deferred, null);
            }

            $ending = match (true) {
                $spec->stall !== null && $stallRun >= $spec->stall => 'stalled',
                $spec->max !== null && $round >= $spec->max => 'exhausted',
                $spec->budgetTokens !== null && $tokens >= $spec->budgetTokens => 'budget-item',
                default => null,
            };
            if ($ending !== null) {
                $this->say("{$label} review round {$round}: {$counts} → {$ending}");
                $settled = $state->withSettledRound($entry, $state->lastFix, $state->fixRecord, $tokens, $fingerprints, $stallRun);
                $complete = $spec->onExhausted === 'complete';

                return self::ended($complete, $ending, $settled, $blocking, $deferred, $complete ? null : sprintf(
                    "review-fix '%s' ended %s after %d round%s with %d blocking finding%s left",
                    $label,
                    $ending,
                    $round,
                    $round === 1 ? '' : 's',
                    count($blocking),
                    count($blocking) === 1 ? '' : 's',
                ));
            }

            $this->say("{$label} review round {$round}: {$counts} → fixing");
            $roundContext['findings'] = self::json($blocking);
            [$fixed, , $record] = ($this->dispatch)($spec->fixer, $roundContext, "{$label}_fix");
            $tokens += $fixed->tokensUsed;
            $entry['tokens'] += $fixed->tokensUsed;
            $fix = ['status' => $fixed->status->value];
            $decoded = $record !== null && $record['schema'] ? json_decode($record['output'], true) : null;
            if (is_array($decoded)) {
                $fix['data'] = $decoded;
            }
            $entry['fix'] = $fix;
            if ($fixed->status !== AgentStatus::Completed) {
                $failed = $state->withSettledRound($entry, $state->lastFix, $state->fixRecord, $tokens, $fingerprints, $stallRun);

                return self::ended(false, 'failed', $failed, $blocking, $deferred, "review-fix '{$label}' round {$round}: the fixer " . self::failure($fixed));
            }

            if ($record !== null) {
                $context = ($this->restoreFix)($context, $record);
            }
            $state = $state->withSettledRound($entry, (string) ($fixed->output ?? ''), $record ?? $state->fixRecord, $tokens, $fingerprints, $stallRun);
            if ($this->onRound !== null) {
                ($this->onRound)($state);
            }
        }
    }

    /**
     * One round's reviews. A reviewer that failed, or answered no verdict, is
     * asked once more, alone: the round's other reviews are kept, and one
     * provider error does not end a loop whose earlier rounds are paid for. A
     * cancelled or stopped reviewer is not: somebody stopped it.
     *
     * @param list<WorkflowTask> $reviewers
     * @param array<array-key, mixed> $context
     * @return array{0: array<string, ReviewVerdict>, 1: ?string, 2: int} the verdicts by reviewer, why there is none, and the tokens spent
     */
    private function review(string $label, int $round, array $reviewers, array $context): array
    {
        $verdicts = [];
        $tokens = 0;
        foreach (($this->reviewWave)($reviewers, $context) as $i => [$name, $result]) {
            $tokens += $result->tokensUsed ?? 0;
            $who = "reviewer '{$name}'";
            $verdict = self::verdictOf($result, $who);
            if (is_string($verdict) && $result !== null && $result->status !== AgentStatus::Stopped && isset($reviewers[$i]) && ($this->shouldStop === null || ($this->shouldStop)() === null)) {
                $this->say("{$label} review round {$round}: {$verdict}; asking once more");
                // Under its own index: that is what its agent is labeled by.
                $again = ($this->reviewWave)([$i => $reviewers[$i]], $context)[0][1] ?? null;
                $tokens += $again->tokensUsed ?? 0;
                $verdict = self::verdictOf($again, $who);
            }
            if (is_string($verdict)) {
                return [[], $verdict, $tokens];
            }
            $verdicts[$name] = $verdict;
        }

        return [$verdicts, null, $tokens];
    }

    /**
     * Whether a loop's result $document says it reached a verdict of its own
     * (clean, exhausted, stalled, over its item budget). One that failed was
     * stopped by something else, so its settled rounds are still to be resumed.
     */
    public static function reachedVerdict(?string $document): bool
    {
        $verdict = json_decode($document ?? '', true)['verdict'] ?? null;

        return is_string($verdict) && $verdict !== 'failed';
    }

    /**
     * The loop's result document: pointer-addressable, so a later step reads
     * `{{review.clean}}` or `when: {step: review, pointer: /clean, equals: "true"}`.
     *
     * @param list<array<string, mixed>> $findings remaining blocking findings
     * @param list<array<string, mixed>> $deferred the last review's non-blocking findings
     * @return array{completed: bool, verdict: string, document: array<string, mixed>, error: ?string}
     */
    private static function ended(bool $completed, string $verdict, ReviewFixState $state, array $findings, array $deferred, ?string $error): array
    {
        return [
            'completed' => $completed,
            'verdict' => $verdict,
            'document' => [
                'verdict' => $verdict,
                'clean' => $verdict === 'clean',
                'rounds' => $state->rounds,
                'findings' => $findings,
                'deferred' => $deferred,
                'history' => $state->history,
                'tokens' => $state->tokens,
            ],
            'error' => $error,
        ];
    }

    /** The verdict a completed answer carries, or the sentence saying why there is none. */
    private static function verdictOf(?AgentResult $result, string $who): ReviewVerdict|string
    {
        if ($result === null) {
            return "{$who} was cancelled before it answered";
        }
        if ($result->status !== AgentStatus::Completed) {
            return "{$who} " . self::failure($result);
        }
        try {
            return ReviewVerdict::parse($result->output);
        } catch (\InvalidArgumentException $e) {
            return "{$who} answered no review verdict: {$e->getMessage()}";
        }
    }

    private static function failure(AgentResult $result): string
    {
        $reason = $result->error !== null ? ': ' . trim((string) preg_replace('/\s+/', ' ', $result->error->getMessage())) : '';

        return match ($result->status) {
            AgentStatus::TimedOut => 'timed out',
            AgentStatus::Stopped => 'was stopped',
            default => 'failed',
        } . $reason;
    }

    /** @param array<string, int> $counts */
    private static function countsLine(array $counts): string
    {
        return implode(', ', array_map(static fn (string $s, int $n): string => "{$n} {$s}", array_keys($counts), $counts));
    }

    private function say(string $line): void
    {
        if ($this->announce !== null) {
            ($this->announce)($line);
        }
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
