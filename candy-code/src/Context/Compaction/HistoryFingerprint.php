<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context\Compaction;

/**
 * What a model-written compaction summary was written ABOUT (roadmap 2.10):
 * the exchanges it condensed, in conversation order, and the prior summaries
 * it merged. Taken when the summarization request is built and again when the
 * result is about to be used, so a summary fetched ahead of need is spliced in
 * only while it still describes the history it would replace.
 *
 * WHY "STILL A PREFIX" AND NOT "EQUAL". The background summary is requested at
 * the 70% reminder tier and used at the 85% tier, and the history grows in
 * between: every turn sent pushes the oldest preserved exchange out of the
 * verbatim tail and into the condensed set. So the set a compaction condenses at
 * 85% is the set it would have condensed at 70% PLUS the exchanges that slid out
 * of the tail since — never equal, always extended at the END. A summary still
 * describes that history when (a) the exchanges it covers are the leading run of
 * the ones now condensed, in the same order, and (b) the prior summaries it
 * merged are the ones the history still carries. Each exchange key is a hash of
 * the exchange's own text ({@see \SugarCraft\Code\Context\ContextCompactor::exchangeKey()}),
 * so a `/rewind`, a `/clear`, a session switch or a compaction that landed in
 * between all break (a) or (b), and the summary is discarded rather than spliced.
 * The exchanges past the covered run fall to the heuristic one-liner, which is
 * the same per-exchange fallback a model reply that omitted a record gets.
 *
 * MATCHING IS NOT ENOUGH TO BE CURRENT. A summary asked for hours ago still
 * matches, since exchanges are only ever added after the ones it covers, and
 * its account of the work in hand is then hours old: it named runs as live
 * that had long settled. So a summary is used only while few exchanges came
 * after it ({@see describes()}), and the fingerprint keeps when it was taken
 * so the text spliced in can say so.
 */
final class HistoryFingerprint
{
    /** The most condensed exchanges a summary may leave uncovered and still be used. */
    public const MAX_UNCOVERED = 3;

    /** …and the largest share of the condensed text, in percent, those may be. */
    public const MAX_UNCOVERED_PERCENT = 50;

    /**
     * @param list<string> $exchangeKeys
     * @param list<int>    $exchangeChars each exchange's length, in the same order
     */
    private function __construct(
        private readonly array $exchangeKeys,
        private readonly string $priorDigest,
        private readonly array $exchangeChars,
        private readonly int $takenAt,
    ) {
    }

    /**
     * The fingerprint of a compaction that would condense $exchanges (as
     * {@see \SugarCraft\Code\Context\ContextCompactor::exchangesToSummarize()}
     * returns them) and merge $priorSummaries.
     *
     * @param list<array{key:string,user?:string,assistant?:string}> $exchanges
     * @param list<string> $priorSummaries
     * @param int|null $takenAt Unix time; null is now
     */
    public static function of(array $exchanges, array $priorSummaries, ?int $takenAt = null): self
    {
        return new self(
            array_values(array_map(static fn (array $e): string => (string) $e['key'], $exchanges)),
            hash('sha256', implode("\0", $priorSummaries)),
            array_values(array_map(static fn (array $e): int => mb_strlen(($e['user'] ?? '') . ($e['assistant'] ?? '')), $exchanges)),
            $takenAt ?? time(),
        );
    }

    /** When it was taken, as Unix time: how old a summary written for it is. */
    public function takenAt(): int
    {
        return $this->takenAt;
    }

    /** @return list<string> the condensed exchanges' keys, oldest first */
    public function exchangeKeys(): array
    {
        return $this->exchangeKeys;
    }

    /** A digest of the prior summaries the compaction merges. */
    public function priorDigest(): string
    {
        return $this->priorDigest;
    }

    /** One stable digest of the whole fingerprint, for logs and equality. */
    public function digest(): string
    {
        return hash('sha256', $this->priorDigest . "\0" . implode("\0", $this->exchangeKeys));
    }

    /** True when there is no exchange to condense. */
    public function isEmpty(): bool
    {
        return $this->exchangeKeys === [];
    }

    /**
     * Whether a summary written for this fingerprint still describes a history
     * whose fingerprint is now $current: same prior summaries, and this one's
     * exchanges the leading run of $current's (see the class docblock). An empty
     * fingerprint matches nothing — it summarised nothing.
     */
    public function matches(self $current): bool
    {
        if ($this->exchangeKeys === [] || $this->priorDigest !== $current->priorDigest) {
            return false;
        }

        return \array_slice($current->exchangeKeys, 0, \count($this->exchangeKeys)) === $this->exchangeKeys;
    }

    /**
     * How many of $current's exchanges came after the ones this covers. Only
     * meaningful when it {@see matches()}.
     */
    public function uncovered(self $current): int
    {
        return max(0, \count($current->exchangeKeys) - \count($this->exchangeKeys));
    }

    /**
     * Whether a summary written for this fingerprint is still a fair account
     * of $current: it {@see matches()}, and what it leaves uncovered is within
     * {@see MAX_UNCOVERED} exchanges and {@see MAX_UNCOVERED_PERCENT} of the text.
     */
    public function describes(self $current): bool
    {
        if (!$this->matches($current)) {
            return false;
        }
        $uncovered = $this->uncovered($current);
        $total = array_sum($current->exchangeChars);

        return $uncovered <= self::MAX_UNCOVERED
            && ($uncovered === 0 || $total === 0
                || array_sum(\array_slice($current->exchangeChars, -$uncovered)) * 100 <= $total * self::MAX_UNCOVERED_PERCENT);
    }
}
