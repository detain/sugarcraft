<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\ReviewFix;

/**
 * One reviewer's (or judge's) parsed verdict: its findings and a summary.
 *
 * "Clean" is never read from the model: it is computed from the findings'
 * severities against the loop's `blocking` list ({@see blocking()}).
 */
final readonly class ReviewVerdict
{
    /**
     * @param list<array<string, mixed>> $findings each with a severity, title and detail
     */
    public function __construct(
        public array $findings,
        public string $summary,
    ) {
    }

    /**
     * Decode and check one answer. Throws on anything the engine cannot rank,
     * so a malformed verdict fails the round instead of reading as clean.
     *
     * @throws \InvalidArgumentException
     */
    public static function parse(?string $json): self
    {
        $decoded = json_decode((string) $json, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new \InvalidArgumentException('the answer is not a JSON object');
        }
        $findings = $decoded['findings'] ?? null;
        if (!is_array($findings) || !array_is_list($findings)) {
            throw new \InvalidArgumentException('"findings" is not a list');
        }
        foreach ($findings as $i => $finding) {
            $at = 'finding #' . ($i + 1);
            if (!is_array($finding) || array_is_list($finding) && $finding !== []) {
                throw new \InvalidArgumentException("{$at} is not an object");
            }
            if (!in_array($finding['severity'] ?? null, ReviewVerdictSchema::SEVERITIES, true)) {
                throw new \InvalidArgumentException("{$at} has no severity of " . implode(', ', ReviewVerdictSchema::SEVERITIES));
            }
            if (!is_string($finding['title'] ?? null)) {
                throw new \InvalidArgumentException("{$at} has no title");
            }
        }
        $summary = $decoded['summary'] ?? '';

        return new self($findings, is_string($summary) ? $summary : '');
    }

    /**
     * The reviewers' verdicts as one: every finding, tagged with the reviewer
     * that raised it first, in reviewer order. Two reviewers raising the same
     * finding (the same {@see fingerprint()}) count once, at the more severe
     * of their two severities, so the fixer is not handed it twice.
     *
     * @param array<string, self> $byReviewer
     */
    public static function merge(array $byReviewer): self
    {
        $findings = [];
        $at = [];
        $summaries = [];
        foreach ($byReviewer as $name => $verdict) {
            foreach ($verdict->findings as $finding) {
                $print = self::fingerprint($finding);
                if (isset($at[$print])) {
                    $kept = &$findings[$at[$print]];
                    $rank = array_flip(ReviewVerdictSchema::SEVERITIES);
                    if ($rank[$finding['severity']] < $rank[$kept['severity']]) {
                        $kept['severity'] = $finding['severity'];
                    }
                    unset($kept);

                    continue;
                }
                $at[$print] = count($findings);
                $findings[] = $finding + ['reviewer' => (string) $name];
            }
            if ($verdict->summary !== '') {
                $summaries[] = "{$name}: {$verdict->summary}";
            }
        }

        return new self($findings, implode("\n", $summaries));
    }

    /**
     * A finding's identity across rounds: its `id` when it has one, else a
     * hash of what it says and where.
     *
     * @param array<string, mixed> $finding
     */
    public static function fingerprint(array $finding): string
    {
        $id = $finding['id'] ?? null;
        if (is_string($id) && trim($id) !== '') {
            return trim($id);
        }

        return substr(hash('sha256', implode('|', [
            (string) ($finding['severity'] ?? ''),
            is_scalar($finding['file'] ?? null) ? (string) $finding['file'] : '',
            (string) ($finding['title'] ?? ''),
        ])), 0, 16);
    }

    /**
     * @param list<string> $severities the loop's blocking list
     * @return list<array<string, mixed>>
     */
    public function blocking(array $severities): array
    {
        return array_values(array_filter($this->findings, static fn (array $f): bool => in_array($f['severity'], $severities, true)));
    }

    /**
     * @param list<string> $severities the loop's blocking list
     * @return list<array<string, mixed>>
     */
    public function deferred(array $severities): array
    {
        return array_values(array_filter($this->findings, static fn (array $f): bool => !in_array($f['severity'], $severities, true)));
    }

    /** @return array<string, int> severity => how many findings carry it */
    public function counts(): array
    {
        $counts = array_fill_keys(ReviewVerdictSchema::SEVERITIES, 0);
        foreach ($this->findings as $finding) {
            $counts[$finding['severity']]++;
        }

        return $counts;
    }

    /** @return array{findings: list<array<string, mixed>>, summary: string} */
    public function toArray(): array
    {
        return ['findings' => $this->findings, 'summary' => $this->summary];
    }
}
