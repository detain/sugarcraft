<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\RunTranscripts;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Session\SessionRow;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRunCatalog;
use SugarCraft\Code\Workflows\WorkflowRunEntry;
use SugarCraft\Code\Workflows\WorkflowStepFeed;

/**
 * What a stored session started: its sub-agents, its background runs and its
 * workflows, for a list of sessions that can be unfolded.
 *
 * READS FILES AND ROWS ONLY. The session is never opened, so it answers for
 * one a terminal has open and for one whose project is served by another
 * process, and unfolding a session never takes its lock.
 *
 * THREE SOURCES, each run named once: the run cards ({@see AgentRunCards}),
 * which know who started whom and whether a run still works; the stored
 * `subagent` and `background` rows no card stands for; and the workflow runs
 * ({@see WorkflowRunCatalog}). A card names the row its run was stored as
 * (`childSessionId`); an older one does not, and is matched by what that row
 * was named after: "description (@agent)".
 */
final class SessionRuns
{
    public const KIND_SUBAGENT = 'subagent';
    public const KIND_BACKGROUND = 'background';
    public const KIND_WORKFLOW = 'workflow';

    /** Its log is on disk; it had one that is gone; a workflow, whose steps have theirs. */
    public const TRANSCRIPT_AVAILABLE = 'available';
    public const TRANSCRIPT_EXPIRED = 'expired';
    public const TRANSCRIPT_NONE = 'none';

    /** The status of a run nothing says the end of. */
    private const STATUS_UNKNOWN = 'unknown';

    /** A session whose newest run is older than this many seconds has none going. */
    private const RECENT_SECONDS = 86_400;

    /** Workflow runs whose journal is not read again while it stays as it is, the oldest read dropped first. */
    private const MAX_KEPT_WORKFLOWS = 1_024;

    /** @var array<string, array{stamp: string, ended: string, startedAt: float|null}> by journal path */
    private static array $workflows = [];

    private function __construct(
        private readonly SessionStore|EnhancedSessionStore|null $store,
        private readonly ?string $workflowDirectory,
        private readonly ?string $cardRoot,
        private readonly ?string $transcriptRoot,
    ) {
    }

    /**
     * @param string|null $workflowDirectory {@see WorkflowEngine::runRecordDirectory()}, or null for no workflows
     * @param string|null $cardRoot the mailbox root; this user's when null
     * @param string|null $transcriptRoot the transcript root; this user's when null
     */
    public static function new(
        SessionStore|EnhancedSessionStore|null $store,
        ?string $workflowDirectory = null,
        ?string $cardRoot = null,
        ?string $transcriptRoot = null,
    ): self {
        return new self($store, $workflowDirectory, $cardRoot, $transcriptRoot);
    }

    public static function of(WorkspaceContext $workspace): self
    {
        $engine = $workspace->workflowEngine;

        return self::new($workspace->sessionStore, $engine instanceof WorkflowEngine ? $engine->runRecordDirectory() : null);
    }

    /**
     * One page of the runs $parentRunId of session $sessionId started — null
     * for the session itself — the ones still going first, then the newest.
     *
     * $cursor is the place in that order where the page before ended, not a
     * run: one that finished in between has sunk below finished ones nobody
     * saw yet, and going on after it would skip them. A run can come twice;
     * the caller tells by its id.
     *
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string, total: int, running: int}
     */
    public function page(string $sessionId, ?string $parentRunId, int $limit, ?string $cursor): array
    {
        $cards = AgentRunCards::runs($sessionId, $this->cardRoot);
        $runs = $this->level($sessionId, $parentRunId, $cards);
        $from = 0;
        if ($cursor !== null) {
            $after = self::placeAt($cursor);
            while (isset($runs[$from]) && ($after === null || self::place($runs[$from]) >= $after)) {
                $from++;
            }
        }
        $page = \array_slice($runs, $from, $limit);

        return [
            'items' => $this->withTranscripts($sessionId, $page, $cards),
            'nextCursor' => $page !== [] && $from + \count($page) < \count($runs) ? \sprintf('%d:%d%s', ...self::place($page[\count($page) - 1])) : null,
            'total' => \count($runs),
            'running' => self::running($runs),
        ];
    }

    /**
     * Run $runId of session $sessionId alone, whoever started it, in the form
     * of a page: what a link to one run is opened by.
     *
     * @return array{items: list<array<string, mixed>>, nextCursor: ?string, total: int, running: int}
     */
    public function one(string $sessionId, string $runId): array
    {
        $cards = AgentRunCards::runs($sessionId, $this->cardRoot);
        $byId = array_column($cards, null, 'runId');
        $parent = $byId[$runId]['parent'] ?? '';
        $level = $this->level($sessionId, isset($byId[$parent]) ? $parent : null, $cards);
        $runs = array_values(array_filter($level, static fn (array $run): bool => $run['runId'] === $runId));

        return ['items' => $this->withTranscripts($sessionId, $runs, $cards), 'nextCursor' => null, 'total' => \count($runs), 'running' => self::running($runs)];
    }

    /** @param list<array<string, mixed>> $runs */
    private static function running(array $runs): int
    {
        return \count(array_filter($runs, static fn (array $run): bool => $run['status'] === AgentRunCards::STATUS_RUNNING));
    }

    /**
     * Every run $parentRunId started, in the order of the list.
     *
     * @param list<array<string, mixed>> $cards the session's cards, read once for one answer
     *
     * @return list<array<string, mixed>>
     */
    private function level(string $sessionId, ?string $parentRunId, array $cards): array
    {
        $parent = $parentRunId ?? AgentRunCards::MAIN;
        $children = array_count_values(array_column($cards, 'parent'));
        $known = array_fill_keys(array_column($cards, 'runId'), true);

        $runs = [];
        foreach ($cards as $card) {
            // A run whose parent left no card would be out of reach.
            $above = isset($known[$card['parent']]) && $card['parent'] !== $card['runId'] ? $card['parent'] : AgentRunCards::MAIN;
            if ($above === $parent) {
                $runs[] = self::fromCard($card, $children[$card['runId']] ?? 0);
            }
        }
        if ($parentRunId === null) {
            $runs = [...$runs, ...$this->storedOnly($sessionId, $cards), ...$this->workflows($sessionId)];
        }
        usort($runs, static fn (array $a, array $b): int => self::place($b) <=> self::place($a));

        return $runs;
    }

    /**
     * Where $run stands in the list, which goes from the greatest down. The
     * colon keeps PHP from comparing two ids of digits as numbers.
     *
     * @param array<string, mixed> $run
     *
     * @return array{int, int, string}
     */
    private static function place(array $run): array
    {
        return [(int) ($run['status'] === AgentRunCards::STATUS_RUNNING), $run['startedAt'] ?? 0, ':' . $run['runId']];
    }

    /** @return array{int, int, string}|null the place $cursor names; null when it is none of ours */
    private static function placeAt(string $cursor): ?array
    {
        return preg_match('/^([01]):(\d{1,18})(:.+)$/sD', $cursor, $part) === 1 ? [(int) $part[1], (int) $part[2], $part[3]] : null;
    }

    /** The card of run $runId of session $sessionId, or null when it has none. */
    public function card(string $sessionId, string $runId): ?array
    {
        return array_column(AgentRunCards::runs($sessionId, $this->cardRoot), null, 'runId')[$runId] ?? null;
    }

    /**
     * How many runs, at any depth, each of $sessionIds has and how many are
     * still going — cheap enough for every row of a session list: cards are
     * counted, and read only where one changed lately.
     *
     * @param list<string> $sessionIds
     *
     * @return array<string, array{total: int, running: int}>
     */
    public function counts(array $sessionIds): array
    {
        $since = time() - self::RECENT_SECONDS;
        $rows = $this->store?->runCount($sessionIds) ?? [];
        $counts = [];
        foreach ($sessionIds as $id) {
            $tally = AgentRunCards::tally($id, $this->cardRoot);
            $counts[$id] = [
                // Nearly every stored run has a card too.
                'total' => max($tally['count'], $rows[$id] ?? 0),
                'running' => $tally['changedAt'] < $since ? 0
                    : \count(array_filter(AgentRunCards::runs($id, $this->cardRoot), AgentRunCards::isLive(...))),
            ];
        }
        foreach ($this->workflowDirectory === null ? [] : WorkflowRunCatalog::in($this->workflowDirectory)->runs() as $entry) {
            if ($entry->session !== null && isset($counts[$entry->session])) {
                $counts[$entry->session]['total']++;
                if ($entry->activeAt >= $since && $this->workflow($entry)['status'] === AgentRunCards::STATUS_RUNNING) {
                    $counts[$entry->session]['running']++;
                }
            }
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $card
     *
     * @return array<string, mixed>
     */
    private static function fromCard(array $card, int $children): array
    {
        $status = AgentRunCards::statusOf($card);

        return [
            'runId' => $card['runId'],
            'kind' => $card['background'] !== '' ? self::KIND_BACKGROUND : self::KIND_SUBAGENT,
            'agent' => $card['agent'],
            'description' => $card['description'] !== '' ? $card['description'] : $card['task'],
            'status' => $status,
            'startedAt' => $card['startedAt'] > 0 ? $card['startedAt'] : null,
            'finishedAt' => $status !== AgentRunCards::STATUS_RUNNING && $card['finishedAt'] > 0 ? $card['finishedAt'] : null,
            'childSessionId' => $card['childSessionId'] !== '' ? $card['childSessionId'] : null,
            'children' => $children,
        ];
    }

    /**
     * The stored runs of the session no card stands for: one whose card was
     * swept, a `/fork`.
     *
     * @param list<array<string, mixed>> $cards
     *
     * @return list<array<string, mixed>>
     */
    private function storedOnly(string $sessionId, array $cards): array
    {
        $taken = [];
        $unnamed = [];
        foreach ($cards as $card) {
            $taken[$card['childSessionId']] = $taken[$card['background']] = true;
            if ($card['childSessionId'] === '') {
                $label = $card['description'] !== '' ? $card['description'] : $card['agent'];
                $unnamed[] = ['label' => $label, 'agent' => $card['agent']];
            }
        }

        $runs = [];
        foreach (array_reverse($this->store?->childrenOf($sessionId) ?? []) as $row) {
            if (($row->kind !== SessionKind::Subagent && $row->kind !== SessionKind::Background) || isset($taken[$row->id])) {
                continue;
            }
            $at = self::cardNamedLike($row, $unnamed);
            if ($at !== null) {
                unset($unnamed[$at]);
                continue;
            }
            $started = strtotime($row->createdAt . ' UTC');
            $runs[] = [
                'runId' => $row->id,
                'kind' => $row->kind === SessionKind::Background ? self::KIND_BACKGROUND : self::KIND_SUBAGENT,
                'agent' => $row->agent ?? '',
                'description' => $row->name ?? '',
                // Only a card can say that a run still works.
                'status' => match ($row->status) {
                    null, '' => self::STATUS_UNKNOWN,
                    AgentRunCards::STATUS_RUNNING => AgentRunCards::STATUS_LOST,
                    default => $row->status,
                },
                'startedAt' => $started === false ? null : $started * 1000,
                'finishedAt' => null,
                'childSessionId' => $row->id,
                'children' => 0,
            ];
        }

        return $runs;
    }

    /** @param array<int, array{label: string, agent: string}> $cards */
    private static function cardNamedLike(SessionRow $row, array $cards): ?int
    {
        $name = (string) preg_replace('/\s+/u', ' ', trim($row->name ?? ''));
        foreach ($cards as $at => $card) {
            $cut = str_ends_with($card['label'], '…');
            if ($name === $card['label'] . ' (@' . $card['agent'] . ')'
                || ($cut && str_starts_with($name, substr($card['label'], 0, -\strlen('…'))) && str_ends_with($name, ' (@' . $card['agent'] . ')'))) {
                return $at;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function workflows(string $sessionId): array
    {
        return $this->workflowDirectory === null ? []
            : array_map($this->workflow(...), WorkflowRunCatalog::in($this->workflowDirectory)->ofSession($sessionId));
    }

    /** @return array<string, mixed> */
    private function workflow(WorkflowRunEntry $entry): array
    {
        clearstatcache(true, $entry->journal);
        $stamp = $entry->activeAt . ':' . (int) @filesize($entry->journal);
        $kept = self::$workflows[$entry->journal] ?? null;
        if ($kept === null || $kept['stamp'] !== $stamp) {
            $feed = WorkflowStepFeed::at($entry->journal)->drain();
            $kept = ['stamp' => $stamp, 'ended' => $feed->ended(), 'startedAt' => $feed->steps()[0]->startedAt ?? null];
            self::$workflows[$entry->journal] = $kept;
            self::$workflows = \array_slice(self::$workflows, -self::MAX_KEPT_WORKFLOWS, null, true);
        }
        ['ended' => $ended, 'startedAt' => $started] = $kept;
        // Asked every time: a run can lose its process without writing a word.
        $driven = $ended === '' && WorkflowEngine::isDriven((string) $this->workflowDirectory, $entry->id, $entry->isPlanRun() ? '' : $entry->name);

        return [
            'runId' => $entry->id,
            'kind' => self::KIND_WORKFLOW,
            'agent' => '',
            'description' => $entry->name !== '' ? $entry->name : $entry->id,
            'status' => match (true) {
                $driven => AgentRunCards::STATUS_RUNNING,
                $ended === '' => AgentRunCards::STATUS_LOST,
                default => $ended,
            },
            'startedAt' => $started !== null ? (int) floor($started * 1000) : ($entry->activeAt > 0 ? $entry->activeAt * 1000 : null),
            'finishedAt' => $ended !== '' && $entry->activeAt > 0 ? $entry->activeAt * 1000 : null,
            'childSessionId' => null,
            'children' => 0,
        ];
    }

    /**
     * @param list<array<string, mixed>> $runs
     * @param list<array<string, mixed>> $cards the session's
     *
     * @return list<array<string, mixed>>
     */
    private function withTranscripts(string $sessionId, array $runs, array $cards): array
    {
        $cards = array_column($cards, null, 'runId');

        return array_map(fn (array $run): array => [...$run, 'transcript' => match (true) {
            $run['kind'] === self::KIND_WORKFLOW => self::TRANSCRIPT_NONE,
            RunTranscripts::find($sessionId, $run['runId'], $cards[$run['runId']] ?? null, $this->transcriptRoot) !== null => self::TRANSCRIPT_AVAILABLE,
            default => self::TRANSCRIPT_EXPIRED,
        }], $runs);
    }
}
